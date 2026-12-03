# Load tests (audit G-76)

[k6](https://k6.io) scripts for the paths that carry TastyLife's traffic.
Each one fails (non-zero exit) when its limits are crossed, so a run is a
yes/no answer, not a graph to interpret.

| Script | What it does | Limits (95% / 99% of requests under) |
|---|---|---|
| `browse.js` | Guests: restaurants near them, a menu, a cart priced. Ramps to `RATE` journeys a second (default 20), holds, ramps down | discovery 400 / 1200 ms, menu 400 / 1200 ms, cart quote 600 / 1500 ms |
| `checkout.js` | Signed-in customers: price the cart, place the order, cancel it (so the account can order again and no kitchen is left with test orders) | place order 800 / 2000 ms, cancel 600 / 1500 ms |
| `driver.js` | Drivers on shift: a position every 5 s and the offers poll | location 300 / 1000 ms, offers 300 / 1000 ms |
| `smoke.js` | Two users, twenty journeys against a local API with the demo data. Runs in CI after the API tests | loose: 2 s / 4 s |

Every script also requires fewer than 1% failed requests and more than 99% of
its checks passing. Each request carries an `X-Request-Id` starting with
`k6-<RUN_ID>`, so a slow or failed request can be found in the API logs and
Sentry (audit G-73).

## Running against staging

Never against production: checkout places real orders (and cancels them),
and the drivers' positions move real drivers on the admin map.

1. **Install k6** (one binary): https://grafana.com/docs/k6/latest/set-up/install-k6/
2. **Raise the rate limits on staging for the run.** They are per address,
   and the load comes from one machine:
   `RATE_LIMIT_API_PER_MINUTE=100000` and
   `RATE_LIMIT_DISCOVERY_PER_MINUTE=100000` in staging's `deploy/.env`, then
   redeploy. Put them back afterwards.
3. **Test accounts.** On the staging server, `tl run --rm app php artisan tinker`:

   ```php
   // N test customers, each with an address in Gombe, and a token for each.
   collect(range(1, 50))->map(function ($i) {
       $user = App\Models\User::factory()->create(['phone' => sprintf('+2438199%05d', $i)]);
       $customer = App\Models\Customer::factory()->create(['user_id' => $user->id, 'phone' => $user->phone]);
       $address = App\Models\CustomerAddress::factory()->at(-4.3167, 15.3)->create(['customer_id' => $customer->id]);
       return $user->createToken('k6')->plainTextToken.'::'.$address->public_id;
   })->implode(',');
   ```

   Driver tokens: `App\Models\Driver::with('user')->take(50)->get()->map(fn ($d) => $d->user->createToken('k6')->plainTextToken)->implode(',')`.
   The factories are not installed in the production image; on staging use
   the image built with dev dependencies, or create the accounts through the
   sign-up endpoints.
4. **Run** (in opening hours, or `checkout.js` finds nothing orderable):

   ```sh
   export BASE_URL=https://api.staging.tastylife.cd RUN_ID=$(date +%Y%m%d%H%M)
   k6 run -e RATE=20 loadtest/browse.js
   k6 run -e CUSTOMER_TOKENS="$CUSTOMERS" -e DURATION=5m loadtest/checkout.js
   k6 run -e DRIVER_TOKENS="$DRIVERS" -e DURATION=5m loadtest/driver.js
   ```

   Run the three together (three terminals) for a realistic mix: many
   browsers, fewer buyers, every driver reporting.
5. **Afterwards:** revoke the test tokens
   (`App\Models\PersonalAccessToken::where('name', 'k6')->delete()`), put
   the rate limits back.

### Settings

| Variable | Default | |
|---|---|---|
| `BASE_URL` | `http://127.0.0.1:8000` | The API, without `/api/v1` |
| `LAT`, `LNG` | Gombe | Where the customers and drivers are |
| `RATE`, `RAMP`, `HOLD` | 20, 1m, 3m | `browse.js`: peak journeys a second and stage lengths |
| `VUS`, `DURATION` | one per account, 3m | `checkout.js`, `driver.js` |
| `LOCATION_EVERY_SECONDS` | 5 | `driver.js` |
| `RUN_ID` | `local` | Goes into every request id |

## Reading a failed run

k6 prints each limit with a tick or a cross; the crossed one names the path.
Then:

- `php artisan ops:monitor` and the slow-query log (`log_min_duration_statement`)
  on the database for the same minutes;
- the request ids of the slowest requests (`k6-<RUN_ID>-...`) in the API log;
- `php artisan outbox:status`: a growing backlog means Kafka or the relay is
  the bottleneck, not the API.

Set a limit tighter once the numbers on staging are known; loosening one
needs a reason written next to it.
