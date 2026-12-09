# Admin console

What TastyLife operations uses to run the platform: what is happening now,
which deliveries are not moving, who may drive, which restaurants take orders,
what is promoted, and who did all of it.

Every figure and every button here is the backend's. There is no seeded data in
this app, nothing is recomputed in the browser, and a call that fails says so
instead of rendering a plausible zero — on this page a zero and an unreachable
API look identical, and only one of them is worth waking somebody up for.

## Running it

```bash
cp .env.example .env.local      # point TASTYLIFE_API_URL at your API
pnpm install
pnpm dev                        # http://127.0.0.1:3002
```

The API must be served with FFI enabled, because dispatch uses the H3 library:

```bash
cd ../api && php -d ffi.enable=1 artisan serve
```

Sign in with the demo administrator from `php artisan db:seed --class=DemoSeeder`:
`admin@tastylife.test`, with the password the seeder prints.

## Pages

| Route | What it is |
| --- | --- |
| `/login` | Email and password, exchanged for a session the browser cannot read |
| `/` | Orders, dispatch health, drivers, restaurants, promotions, payouts |
| `/deliveries` | Every delivery, filterable, including the ones that have stopped moving |
| `/deliveries/[id]` | One delivery: stages, timing, dispatch geography, cancel and reassign |
| `/drivers` | The roster, KYC state, and live reported positions |
| `/drivers/[id]` | One driver: vehicles, verification history, and the decision form |
| `/restaurants` | Every restaurant and whether it is taking orders |
| `/restaurants/[id]` | Branches, people, status changes, and adding an owner |
| `/promotions` | What is promoted on Explore, and placing something new |
| `/audit` | Who did what, filterable by action prefix |

## What this console cannot see

A delivery's page shows who is carrying it and whether it is stuck. It does not
show the customer's address and it does not show the handover code, because the
API does not return either to an administrator. An endpoint that did would make
every console session a way to collect somebody else's order. The audit trail
records that a code was issued, never its digits.

## How the session works

Signing in posts to the API and keeps the returned token in an httpOnly,
SameSite=Lax cookie (`tastylife_admin_session`), read only in server components
and server actions. It expires after four hours rather than the owner portal's
twelve: this token can suspend a restaurant and cancel a delivery already on
the road, and an unattended machine should stop being signed in sooner.

Each sign-in also sends this browser's own random id, kept for a year in an
httpOnly cookie that only `/login` receives (`tastylife_admin_browser`). Once someone
has signed in from this browser, the API holds it to none of the per-account
limits that strangers' failed tries can use up (tracker NF-150).

Every destructive action takes a mandatory reason and is recorded against the
administrator's name. The buttons offered are only the transitions the backend
will accept — `src/lib/rules.ts` holds those rules, and its tests are what keeps
them in step.

## Checks

```bash
pnpm lint
pnpm typecheck
pnpm test        # the pure rules: intervention, promotion states, reasons, money
pnpm build
```

The pages are verified against a running API, by signing in through the form in
a real browser and clicking the buttons — see `scripts/demo/`. A mocked page
would prove only that the mock renders.
