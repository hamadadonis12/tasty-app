// Drivers on shift: a position every few seconds and the offers poll
// (audit G-76). The steadiest write load the API has: every online driver,
// all day, whether or not anyone is ordering.
//
//   k6 run -e BASE_URL=... -e DRIVER_TOKENS="3|abc,4|def" loadtest/driver.js
import { sleep } from 'k6';
import { LAT, LNG, accounts, getJson, mine, ok, postJson, thresholdsFor } from './lib/common.js';

const drivers = accounts('DRIVER_TOKENS');
const EVERY = Number(__ENV.LOCATION_EVERY_SECONDS || 5);

export const options = {
  scenarios: {
    shift: {
      executor: 'constant-vus',
      vus: Math.min(drivers.length, Number(__ENV.VUS || drivers.length)),
      duration: __ENV.DURATION || '3m',
    },
  },
  thresholds: thresholdsFor(
    ['driver_location', 'driver_offers'],
    { driver_location: 300, driver_offers: 300 },
    { driver_location: 1000, driver_offers: 1000 },
  ),
};

export default function () {
  const me = mine(drivers);

  // A few hundred metres around the start, as a moving rider would report.
  const lat = LAT + (Math.random() - 0.5) * 0.01;
  const lng = LNG + (Math.random() - 0.5) * 0.01;

  ok(postJson('/driver/location', { lat, lng, accuracy_m: 12, recorded_at: new Date().toISOString() }, 'driver_location', me.token), 'driver_location');
  ok(getJson('/driver/offers', 'driver_offers', me.token), 'driver_offers');

  sleep(EVERY);
}
