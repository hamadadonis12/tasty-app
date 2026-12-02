# TastyLife

A food-delivery platform for Kinshasa, as a working demo: a customer app, a
driver app, a restaurant portal, an operations console, and one backend that
all four talk to.

**This is a private demo build.** The backend and both portals run on one
server for demos and testing ([deploy/README.md](deploy/README.md)), but it
charges nobody, has no real customers, and the apps are not on TestFlight,
the App Store or Play. See [What this is not](#what-this-is-not) before
reading anything else as a product claim.

## What is here

| Part | Where | What it is |
| --- | --- | --- |
| API | [apps/api](apps/api) | Laravel 13 on PHP 8.4, PostgreSQL 17, Redis. Orders, dispatch, deliveries, handover, loyalty, payments, audit |
| Customer | [apps/customer](apps/customer) | Flutter. Guest browsing, cart, checkout, tracking, history, rewards |
| Driver | [apps/driver](apps/driver) | Flutter. Shifts, offers, delivery stages, handover, earnings |
| TastyLife Restaurant Portal | [apps/owner](apps/owner) | Next.js. One branch's orders, menu, hours and takings |
| TastyLife Admin | [apps/admin](apps/admin) | Next.js. Dispatch, drivers, restaurants, promotions, audit |
| Restaurant (tablet) | [apps/restaurant](apps/restaurant) | Flutter. An early kitchen-screen prototype; the restaurant portal is what restaurants use |
| Design tokens | [packages/design-tokens](packages/design-tokens) | Shared Flutter theme |

Every number and every button in the two portals comes from the API. There is
no seeded content in either of them, nothing is recomputed in a browser, and a
failed call says which call failed rather than rendering a plausible zero.

## Proof that it works together

[docs/demo/end-to-end-proof.md](docs/demo/end-to-end-proof.md) follows one
order from a tap on a phone to a paid delivery. Each step records *how* it was
performed, because that is the only part worth trusting:

- **tapped** — on an iOS Simulator, in the shipped Customer app
- **clicked** — in Chrome, on the shipped portal's own page
- **app code** — the shipped app's own code against the real API, no device
- **backend** — the harness asking the API whether a click actually changed
  anything

Regenerate it with:

```bash
scripts/demo/end-to-end.sh          # needs a booted iOS Simulator
```

That script seeds a fresh database, serves the API, builds and starts both
portals, and runs the chain. It fails rather than reports success if any step
disagrees with the backend.

## Running it locally

### Once

```bash
# Backend — see docs/demo/backend-setup.md for PostgreSQL, Redis and H3
cd apps/api && composer install && cp .env.example .env && php artisan key:generate

# Portals
pnpm install                        # from the repository root

# Apps
cd apps/customer && flutter pub get
cd apps/driver   && flutter pub get
```

### Every time

```bash
# 1. A fresh demo database
cd apps/api && php artisan migrate:fresh --seed --seeder=DemoSeeder

# 2. The API, with FFI on — dispatch needs the H3 library, and ffi.enable
#    defaults to "preload", which allows it under the CLI and blocks it under
#    every web SAPI. Without this, dispatch answers 503 and nothing else
#    explains why.
php -d ffi.enable=1 artisan serve

#    ...and, in two more terminals, the queue worker and the scheduler.
#    Ready orders are dispatched by the worker; offers expire and stranded
#    orders are retried by the scheduler. Without them nothing moves on its own.
php -d ffi.enable=1 artisan queue:work
php -d ffi.enable=1 artisan schedule:work

# 3. The portals, each in its own terminal
cd apps/owner && pnpm dev           # http://127.0.0.1:3001
cd apps/admin && pnpm dev           # http://127.0.0.1:3002

# 4. The apps
cd apps/customer && flutter run --dart-define=API_BASE_URL=http://127.0.0.1:8000/api/v1
cd apps/driver   && flutter run --dart-define=API_BASE_URL=http://127.0.0.1:8000/api/v1
```

Check the API can actually dispatch before blaming anything else:

```bash
curl -s http://127.0.0.1:8000/api/v1/health
# {"data":{"status":"ready","dispatch_available":true, ...
```

### Who to sign in as

The seeder prints this table. Every account uses the same password, set by
`DEMO_PASSWORD` (the local `apps/api/.env.example` fills in a demo value; there
is no default in the code, and the seeder refuses to run on a live server).

| Role | Sign in with | Where |
| --- | --- | --- |
| TastyLife administrator | `admin@tastylife.test` | TastyLife Admin |
| Burger Lab owner | `owner@burgerlab.test` | Owner portal |
| Burger Lab kitchen, Gombe only | `kitchen@burgerlab.test` | Owner portal |
| Shawar'Mama owner | `owner@shawarmama.test` | Owner portal |
| Driver — approved, online | `+243900000001` | Driver app |
| Driver — approved, online | `+243900000002` | Driver app |
| Driver — approved, offline | `+243900000003` | Driver app |
| Driver — awaiting verification | `+243900000004` | Driver app |

The second owner exists so the scoping is visible by hand: sign in as them and
Burger Lab is not there, and asking the API for one of its branches answers
404 rather than 403, because a forbidden would confirm the branch exists.

Customers sign in with a phone and a one-time code. In a local build the API
echoes the code in its response, and only in a local build.

The seeder leaves three orders: `TL-DEMO01` ready and waiting for a driver,
`TL-DEMO02` in flight, `TL-DEMO03` delivered. It does not print any handover
code — see [below](#what-the-console-cannot-see).

## Screenshots

From the real portals, taken during the end-to-end run:
[docs/demo/screenshots](docs/demo/screenshots). The Customer app's own
screenshots, from an iOS Simulator, are in
[apps/customer/docs/screenshots](apps/customer/docs/screenshots).

## Verifying

```bash
scripts/demo/verify.sh
```

Runs every check in the repository and prints each exit code. It does not stop
at the first failure, because a report naming one broken thing and nothing
else leaves you guessing about the rest.

## What the console cannot see

An administrator can see that a delivery is stuck, who is carrying it and
where it is. They cannot see the customer's address and they cannot read the
handover code: the API does not return either to an administrator, and an
endpoint that did would turn every console session into a way to collect
somebody else's order. The audit trail records that a code was issued, never
its digits.

A driver is told the customer's address only once they have collected the
order, and is never told the code at all — they submit what the customer reads
out and the server decides.

## What this is not

These are limitations of this build, not things that happen to be untested.

- **No real payment, SMS, push or call-masking provider is connected.** The
  code for each exists and is tested against faked provider APIs — Africa's
  Talking SMS, FCM push, a mobile-money payment module with signed webhooks —
  but no accounts exist, so nothing has been sent or charged for real. Local
  builds use simulated senders and a simulated payment gateway; anywhere else
  they refuse rather than pretend. See `docs/demo/sms-provider.md` and
  `docs/demo/payments.md`. Drivers are never given a customer's own number.
- **No road routing.** Distances and ETAs come from H3 hexagon distance with a
  detour factor. They are a placeholder and are wrong wherever the traffic is.
  Nothing in the apps describes them as route estimates.
- **No background location.** The Driver app reports its position while it is
  in the foreground. Neither platform keeps that running once the app is
  suspended, and this build declares no background-location entitlement — so
  while a rider is in Google Maps their position may stop updating. The app
  says so on the screen, and sends a new position the moment it comes back.
- **Lingala and Kikongo are drafts.** French and English are complete across
  the API, portals and apps; the Lingala (and the API's Kikongo) phrases were
  written without a native speaker and fall back to French where missing.
- **One active order per customer.** A product rule for this version, enforced
  by the backend, and documented so it can be relaxed later.
- **The typefaces are downloaded, not bundled.** The shared theme asks
  google_fonts for them at run time, so a customer's first launch on a bad
  connection shows a fallback font. Bundling the two typefaces in
  `packages/design-tokens` would fix that.
- **The customer journey tests do not run in CI.** The two device tests in
  `apps/customer/integration_test` need a phone or emulator talking plain HTTP
  to a test server, which the app's Android build does not allow. Every other
  suite runs on every push, including the Driver app against a real, seeded
  API.

## Repository

```
apps/        the five applications
packages/    shared Flutter theme and types
scripts/demo end-to-end proof, verification, and a small Chrome driver
docs/demo    the generated proof, screenshots, and setup notes
```

`scripts/demo/browser.mjs` is a minimal Chrome driver over the DevTools
protocol, using Node's built-in WebSocket. It exists so the portals can be
driven and photographed the way a person drives them without this repository
growing a browser-automation dependency to take nine pictures.
