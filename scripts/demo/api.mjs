/**
 * Signing in to the API, once per account, and respecting its throttle.
 *
 * Shared because every part of the proof needs it and each of them signing in
 * on its own terms is how one run manages thirty logins in a minute - at which
 * point the backend's rate limit refuses, correctly, and the proof reports its
 * own impatience as a broken platform.
 */

export const API_URL = process.env.TASTYLIFE_API_URL ?? "http://127.0.0.1:8000/api/v1";
export const PASSWORD = process.env.DEMO_PASSWORD ?? "tastylife-demo-only";

const tokens = new Map();

export async function tokenFor(email, attempt = 0) {
  if (tokens.has(email)) return tokens.get(email);

  const response = await fetch(`${API_URL}/auth/login`, {
    method: "POST",
    headers: { "Content-Type": "application/json", Accept: "application/json" },
    body: JSON.stringify({ identifier: email, password: PASSWORD, device_name: "proof" }),
  });

  const payload = await response.json();

  if (payload.error?.code === "RATE_LIMITED") {
    if (attempt >= 6) {
      throw new Error(`Still rate limited signing in as ${email} after six attempts.`);
    }

    // The server says how long. Waiting that long is the correct response to
    // being told to wait that long.
    const wait = (payload.error.details?.retry_after_seconds ?? 15) + 1;
    await new Promise((resolve) => setTimeout(resolve, wait * 1000));

    return tokenFor(email, attempt + 1);
  }

  if (payload.data?.token === undefined) {
    throw new Error(`Could not sign in as ${email}: ${JSON.stringify(payload.error ?? payload)}`);
  }

  tokens.set(email, payload.data.token);

  return payload.data.token;
}

export async function apiAs(email, path) {
  const response = await fetch(`${API_URL}${path}`, {
    headers: { Accept: "application/json", Authorization: `Bearer ${await tokenFor(email)}` },
  });

  return response.json();
}

/** The Gombe branch, which everything in the demo runs through. */
let cachedBranch;

export async function gombeBranchId() {
  if (cachedBranch) return cachedBranch;

  const restaurants = await apiAs("owner@burgerlab.test", "/owner/restaurants");
  cachedBranch = restaurants.data[0].branches.find((b) => b.name === "Gombe").id;

  return cachedBranch;
}

export async function branchOrders() {
  const orders = await apiAs(
    "owner@burgerlab.test",
    `/owner/branches/${await gombeBranchId()}/orders?per_page=50`,
  );

  return orders.data ?? [];
}
