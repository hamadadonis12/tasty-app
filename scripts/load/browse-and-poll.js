/*
 * Load test: customers browsing and drivers polling.
 *
 * The two kinds of traffic that grow with users rather than with orders:
 * guests opening the app and looking at restaurants and menus, and every
 * online driver polling for events and offers every few seconds.
 *
 *   k6 run scripts/load/browse-and-poll.js
 *   k6 run -e BASE_URL=https://staging.example/api/v1 -e BROWSERS=50 -e DRIVERS=200 scripts/load/browse-and-poll.js
 *
 * Point it at a staging API seeded with `php artisan db:seed --class=DemoSeeder`,
 * never at production. The API's per-IP limits apply to a load generator
 * too, which is one IP: on the target, raise RATE_LIMIT_API_PER_MINUTE and
 * RATE_LIMIT_DISCOVERY_PER_MINUTE, or the browse scenario measures the rate
 * limiter instead of the API. 429s are counted separately (rate_limited) so
 * that case is obvious.
 *
 * Fails (non-zero exit) when the thresholds at the bottom are missed.
 */
import http from "k6/http";
import { check, sleep } from "k6";
import { Counter } from "k6/metrics";

const BASE = __ENV.BASE_URL || "http://127.0.0.1:8000/api/v1";
const DURATION = __ENV.DURATION || "1m";
// Gombe, Kinshasa - inside the demo delivery zone.
const LAT = __ENV.LAT || "-4.3167";
const LNG = __ENV.LNG || "15.3000";
// One account per simulated driver: the API limits each account, so many
// VUs sharing one token would measure that limit, not the API. The demo
// seed has three; seed more for a bigger run and list them here.
const DRIVER_PHONES = (__ENV.DRIVER_PHONES || "+243900000001,+243900000002,+243900000003").split(",");
const DRIVER_PASSWORD = __ENV.DRIVER_PASSWORD || "tastylife-demo-only";

const rateLimited = new Counter("rate_limited");

export const options = {
  scenarios: {
    browse: {
      executor: "constant-vus",
      vus: Number(__ENV.BROWSERS || 20),
      duration: DURATION,
      exec: "browse",
      tags: { kind: "browse" },
    },
    poll: {
      executor: "constant-vus",
      vus: Number(__ENV.DRIVERS || DRIVER_PHONES.length),
      duration: DURATION,
      exec: "poll",
      tags: { kind: "poll" },
    },
  },
  thresholds: {
    // Server errors are never acceptable; 429s are tracked apart from them.
    "http_req_failed{expected:true}": ["rate<0.01"],
    "http_req_duration{kind:browse}": ["p(95)<800"],
    "http_req_duration{kind:poll}": ["p(95)<300"],
    checks: ["rate>0.99"],
  },
};

const json = { headers: { Accept: "application/json", "Accept-Language": "fr" } };

function expectOk(res, name) {
  if (res.status === 429) {
    rateLimited.add(1);
    return;
  }
  const ok = check(res, { [`${name} is 200`]: (r) => r.status === 200 });
  if (!ok && __ENV.VERBOSE) console.warn(`${name}: ${res.status} ${String(res.body).slice(0, 200)}`);
}

export function setup() {
  const tokens = DRIVER_PHONES.map((phone) => {
    const res = http.post(
      `${BASE}/auth/login`,
      JSON.stringify({ identifier: phone, password: DRIVER_PASSWORD, device_name: "k6-load-test" }),
      { headers: { ...json.headers, "Content-Type": "application/json" } },
    );
    if (res.status !== 200) {
      throw new Error(`Driver ${phone} could not sign in (${res.status}). Is the target seeded with DemoSeeder?`);
    }
    return res.json("data.token");
  });

  const restaurants = http.get(`${BASE}/customer/restaurants?lat=${LAT}&lng=${LNG}`, json);
  const branches = (restaurants.json("data.restaurants") || []).map((r) => r.branch_id).filter(Boolean);

  return { tokens, branches };
}

export function browse(data) {
  expectOk(http.get(`${BASE}/customer/serviceability?lat=${LAT}&lng=${LNG}`, json), "serviceability");
  expectOk(http.get(`${BASE}/customer/restaurants?lat=${LAT}&lng=${LNG}`, json), "restaurants");

  if (data.branches.length > 0) {
    const branch = data.branches[Math.floor(Math.random() * data.branches.length)];
    expectOk(http.get(`${BASE}/customer/branches/${branch}/menu?lat=${LAT}&lng=${LNG}`, json), "menu");
  }

  // A person reads a menu before tapping again.
  sleep(1 + Math.random() * 2);
}

export function poll(data) {
  // Each VU is one driver, on its own account.
  const token = data.tokens[(__VU - 1) % data.tokens.length];
  const auth = { headers: { ...json.headers, Authorization: `Bearer ${token}` } };

  expectOk(http.get(`${BASE}/events`, auth), "events");
  expectOk(http.get(`${BASE}/driver/offers`, auth), "offers");

  // The driver app's polling interval.
  sleep(3);
}
