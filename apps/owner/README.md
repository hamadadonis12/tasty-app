# Owner portal

What a restaurant owner uses to run a branch: the orders in front of the
kitchen now, what the menu says is available, when the branch is open, and
what the day took.

Every number and every button on these pages is the backend's. There is no
seeded demo data in this app and nothing is computed in the browser that the
API did not already decide — if the API is down, the page says so rather than
showing a plausible figure.

## Running it

```bash
cp .env.example .env.local      # point TASTYLIFE_API_URL at your API
pnpm install
pnpm dev                        # http://127.0.0.1:3001
```

The API must be served with FFI enabled, because dispatch uses the H3 library:

```bash
cd ../api && php -d ffi.enable=1 artisan serve
```

Sign in with the demo owner from `php artisan db:seed --class=DemoSeeder`:
`owner@burgerlab.test`, with the password the seeder prints.

## Pages

| Route | What it is |
| --- | --- |
| `/login` | Email and password, exchanged for a session the browser cannot read |
| `/` | Live orders, today's deliveries and revenue, low stock, orders waiting for a driver |
| `/orders` | The queue, filterable, with the stage buttons the backend currently allows |
| `/orders/[order]` | One order: lines, modifiers, totals, delivery, timeline |
| `/menu` | Availability and stock per item, saved explicitly |
| `/hours` | Weekly opening hours and a temporary closure |
| `/reports` | Counts and revenue over a chosen window |

## How the session works

Signing in posts to the API and keeps the returned token in an httpOnly,
SameSite=Lax cookie (`tastylife_owner_session`). It is read only in server
components and server actions, so the token never reaches client JavaScript
and an XSS cannot lift it. The selected branch lives in a second,
non-sensitive cookie.

Each sign-in also sends this browser's own random id, kept for a year in an
httpOnly cookie that only `/login` receives (`tastylife_owner_browser`). Once someone
has signed in from this browser, the API holds it to none of the per-account
limits that strangers' failed tries can use up (tracker NF-150).

An owner may hold several branches. `pickBranch` decides which one a request
acts on, and it refuses a saved branch that is no longer accessible rather
than falling through to a branch the owner does not hold.

## Checks

```bash
pnpm lint
pnpm typecheck
pnpm test        # pure helpers: branch selection, money, error shapes
pnpm build
```

The tests cover the logic that can be tested without a server. The pages
themselves are verified against a running API — a mocked page would prove
only that the mock renders.
