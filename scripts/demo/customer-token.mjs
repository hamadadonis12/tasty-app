/**
 * A session for the customer who placed the order.
 *
 * Through the shipped sign-in endpoints, not a back door: request a code,
 * read it back (the API echoes it in local builds and only there), verify it.
 * The chain needs this because the handover code belongs to the customer -
 * the honest way for a driver to get it is for the customer to read it out,
 * and that is the path this makes possible.
 *
 *   customer-token.mjs +243...
 */

import { API_URL } from "./api.mjs";

const phone = process.argv[2];

if (!phone) {
  console.error("usage: customer-token.mjs <phone>");
  process.exit(2);
}

async function post(path, body) {
  const response = await fetch(`${API_URL}${path}`, {
    method: "POST",
    headers: { "Content-Type": "application/json", Accept: "application/json" },
    body: JSON.stringify(body),
  });

  return response.json();
}

const requested = await post("/customer/auth/login/request", { phone });
const code = requested.data?.code;

if (!code) {
  console.error(
    "The API did not echo a sign-in code. That is correct everywhere but a local demo build.",
  );
  console.error(JSON.stringify(requested));
  process.exit(1);
}

const verified = await post("/customer/auth/login/verify", {
  phone,
  code,
  device_name: "demo-proof",
});

if (!verified.data?.token) {
  console.error(`Could not sign in as ${phone}: ${JSON.stringify(verified)}`);
  process.exit(1);
}

console.log(verified.data.token);
