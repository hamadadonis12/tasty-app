// Signed-in customers placing an order, then cancelling it so the account can
// order again (one active order per customer) and the kitchen is not left
// with load-test orders (audit G-76). The write path: stock, prices,
// loyalty, the order, its history and its domain event in one transaction.
//
//   k6 run -e BASE_URL=... -e CUSTOMER_TOKENS="1|abc::<address id>,2|def::<address id>" loadtest/checkout.js
//
// One entry per test customer, each with a saved address inside the
// delivery zone; see the README for how to make them on staging.
import http from 'k6/http';
import { sleep } from 'k6';
import { LAT, LNG, accounts, data, firstItem, getJson, mine, ok, orderableBranches, postJson, thresholdsFor, uuid } from './lib/common.js';

const customers = accounts('CUSTOMER_TOKENS');

// A customer whose previous test order is still live gets 409; that is the
// API answering correctly, not an error.
http.setResponseCallback(http.expectedStatuses({ min: 200, max: 299 }, 409));

export const options = {
  scenarios: {
    checkout: {
      executor: 'constant-vus',
      vus: Math.min(customers.length, Number(__ENV.VUS || customers.length)),
      duration: __ENV.DURATION || '3m',
    },
  },
  thresholds: thresholdsFor(
    ['discovery', 'menu', 'cart_quote', 'place_order', 'cancel_order'],
    { place_order: 800, cancel_order: 600 },
    { place_order: 2000, cancel_order: 1500 },
  ),
};

export default function () {
  const me = mine(customers);

  const branches = orderableBranches(getJson(`/customer/restaurants?lat=${LAT}&lng=${LNG}`, 'discovery', me.token));
  if (branches.length === 0) return;
  const branch = branches[__VU % branches.length];

  const menu = data(getJson(`/customer/branches/${branch.branch_id}/menu?lat=${LAT}&lng=${LNG}`, 'menu', me.token));
  const item = firstItem(menu);
  if (!item) return;

  const lines = [{ item_id: item.id, quantity: 1 }];
  const quote = data(postJson('/customer/cart/validate', { branch_id: branch.branch_id, address_id: me.extra, lines }, 'cart_quote', me.token));
  if (!quote) return;

  // The total the customer was shown, as the app sends it.
  const placed = postJson('/customer/orders', {
    branch_id: branch.branch_id,
    address_id: me.extra,
    lines,
    client_subtotal_centimes: quote.subtotal_centimes,
    client_total_centimes: quote.total_centimes,
  }, 'place_order', me.token, { 'Idempotency-Key': uuid() });

  if (placed.status === 409 || !ok(placed, 'place_order')) {
    sleep(1);
    return;
  }

  sleep(1 + Math.random() * 2);
  const order = data(placed);
  const cancelled = postJson(`/customer/orders/${order.id}/cancel`, { reason: 'Load test' }, 'cancel_order', me.token, { 'Idempotency-Key': uuid() });
  ok(cancelled, 'cancel_order');
  sleep(1);
}
