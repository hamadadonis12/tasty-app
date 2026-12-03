// Guests browsing: restaurants near them, a menu, a cart priced (audit G-76).
// The busiest paths at lunch and dinner, and open to anyone, so they must hold
// up under many more people than are ordering.
//
//   k6 run -e BASE_URL=https://api.staging.tastylife.cd loadtest/browse.js
import { group, sleep } from 'k6';
import { LAT, LNG, data, firstItem, getJson, ok, branchesNear, postJson, thresholdsFor } from './lib/common.js';

const RATE = Number(__ENV.RATE || 20); // journeys started per second at the peak

export const options = {
  scenarios: {
    browse: {
      executor: 'ramping-arrival-rate',
      startRate: 1,
      timeUnit: '1s',
      preAllocatedVUs: RATE * 4,
      maxVUs: RATE * 10,
      stages: [
        { duration: __ENV.RAMP || '1m', target: RATE },
        { duration: __ENV.HOLD || '3m', target: RATE },
        { duration: '30s', target: 0 },
      ],
    },
  },
  thresholds: thresholdsFor(
    ['discovery', 'menu', 'cart_quote'],
    { discovery: 400, menu: 400, cart_quote: 600 },
    { discovery: 1200, menu: 1200, cart_quote: 1500 },
  ),
};

export default function () {
  group('browse', () => {
    const list = getJson(`/customer/restaurants?lat=${LAT}&lng=${LNG}`, 'discovery');
    ok(list, 'discovery');
    const branches = branchesNear(list);
    if (branches.length === 0) return;

    const branch = branches[Math.floor(Math.random() * branches.length)];
    sleep(Math.random() * 2);

    const menuRes = getJson(`/customer/branches/${branch.branch_id}/menu?lat=${LAT}&lng=${LNG}`, 'menu');
    ok(menuRes, 'menu');
    const item = firstItem(data(menuRes));
    if (!item) return;
    sleep(Math.random() * 3);

    const quote = postJson('/customer/cart/validate', {
      branch_id: branch.branch_id,
      lat: LAT,
      lng: LNG,
      lines: [{ item_id: item.id, quantity: 1 + Math.floor(Math.random() * 3) }],
    }, 'cart_quote');
    ok(quote, 'cart_quote');
  });
}
