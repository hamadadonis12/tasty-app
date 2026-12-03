// Shared by the TastyLife k6 scripts (audit G-76). See ../README.md.
import http from 'k6/http';
import { check, fail } from 'k6';

export const BASE_URL = (__ENV.BASE_URL || 'http://127.0.0.1:8000').replace(/\/+$/, '');
export const API = `${BASE_URL}/api/v1`;

// Where the customers are. Default: Gombe, Kinshasa, where the demo
// restaurants deliver.
export const LAT = Number(__ENV.LAT || -4.3167);
export const LNG = Number(__ENV.LNG || 15.3);

/** Headers every request carries; a run id ties server logs to the run. */
export function headers(token, extra = {}) {
  const h = {
    Accept: 'application/json',
    'Content-Type': 'application/json',
    'Accept-Language': 'fr',
    'X-Request-Id': `k6-${__ENV.RUN_ID || 'local'}-${__VU}-${__ITER}-${Math.floor(Math.random() * 1e9)}`,
    ...extra,
  };
  if (token) h.Authorization = `Bearer ${token}`;
  return h;
}

export function uuid() {
  return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
    const r = (Math.random() * 16) | 0;
    return (c === 'x' ? r : (r & 0x3) | 0x8).toString(16);
  });
}

export function getJson(path, name, token) {
  return http.get(`${API}${path}`, { headers: headers(token), tags: { name } });
}

export function postJson(path, body, name, token, extra = {}) {
  return http.post(`${API}${path}`, JSON.stringify(body), { headers: headers(token, extra), tags: { name } });
}

/** The `data` of an API answer, or null. */
export function data(res) {
  try {
    return res.json('data');
  } catch (_) {
    return null;
  }
}

/** Restaurants near LAT/LNG, open or not, with their branch ids. */
export function branchesNear(res) {
  const d = data(res);
  return (d && d.restaurants) || [];
}

/** Those that take orders now. */
export function orderableBranches(res) {
  return branchesNear(res).filter((r) => r.orderable);
}

/** The first available item on a menu, or null. */
export function firstItem(menu) {
  for (const category of (menu && menu.categories) || []) {
    for (const item of category.items || []) {
      if (item.available !== false && (item.modifier_groups || []).every((g) => !g.min_select && !g.required)) return item;
    }
  }
  return null;
}

/**
 * Tokens from an environment variable: "token" or "token::extra" entries,
 * comma separated. Each VU uses its own entry, so two VUs never share an
 * account (one active order per customer).
 */
export function accounts(name) {
  const raw = (__ENV[name] || '').split(',').map((s) => s.trim()).filter(Boolean);
  if (raw.length === 0) fail(`${name} is not set. See loadtest/README.md.`);
  return raw.map((entry) => {
    const [token, extra] = entry.split('::');
    return { token, extra };
  });
}

export function mine(list) {
  return list[(__VU - 1) % list.length];
}

export const ok = (res, label) => check(res, { [`${label}: 2xx`]: (r) => r.status >= 200 && r.status < 300 });

/** Per-endpoint limits, so one slow path cannot hide behind fast ones. */
export function thresholdsFor(names, p95, p99) {
  const t = {
    http_req_failed: ['rate<0.01'],
    checks: ['rate>0.99'],
  };
  for (const n of names) {
    t[`http_req_duration{name:${n}}`] = [`p(95)<${p95[n] ?? 500}`, `p(99)<${p99[n] ?? 1500}`];
  }
  return t;
}
