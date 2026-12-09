// A small run against a local API with the demo data, for CI (audit G-76).
// Not a measure of capacity: it proves the scripts still match the API and
// that the hot paths answer, with loose limits that catch a path suddenly
// becoming very slow.
//
//   php artisan demo:seed && php artisan serve &
//   k6 run loadtest/smoke.js
import { check } from 'k6';
import { LAT, LNG, data, firstItem, getJson, ok, branchesNear, postJson, thresholdsFor } from './lib/common.js';

export const options = {
  vus: 2,
  iterations: Number(__ENV.ITERATIONS || 20),
  thresholds: thresholdsFor(
    ['health', 'discovery', 'menu', 'cart_quote'],
    { health: 1000, discovery: 2000, menu: 2000, cart_quote: 2000 },
    { health: 3000, discovery: 4000, menu: 4000, cart_quote: 4000 },
  ),
};

export default function () {
  ok(getJson('/health', 'health'), 'health');

  const list = getJson(`/customer/restaurants?lat=${LAT}&lng=${LNG}`, 'discovery');
  ok(list, 'discovery');
  const branches = branchesNear(list);
  check(branches, { 'demo restaurants are listed here': (b) => b.length > 0 });
  if (branches.length === 0) return;

  const menu = getJson(`/customer/branches/${branches[0].branch_id}/menu?lat=${LAT}&lng=${LNG}`, 'menu');
  ok(menu, 'menu');
  const item = firstItem(data(menu));
  check(item, { 'the menu has an item to order': (i) => i !== null });
  if (!item) return;

  const quote = postJson('/customer/cart/validate', { branch_id: branches[0].branch_id, lat: LAT, lng: LNG, lines: [{ item_id: item.id, quantity: 2 }] }, 'cart_quote');
  ok(quote, 'cart_quote');
  check(data(quote), { 'the cart is priced': (q) => q !== null && q.total_centimes > 0 });
}
