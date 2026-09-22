# Phase 1–3 — Backend foundation

`apps/api`, Laravel 13 on PHP 8.3, PostgreSQL 17, Redis. Starts from the stock
skeleton: 27 files, one default web route, no `vendor/`.

## Layout

```
app/
  Domain/<Module>/          entities, value objects, enums, rules, exceptions
  Domain/Providers/         the seven port interfaces
  Application/<Module>/     use-case services — one public method each
  Infrastructure/<Module>/  Eloquent models, repositories, provider adapters
  Http/Api/V1/<Module>/     controllers, form requests, API resources
  Policies/
```

Controllers do four things and nothing else: bind a form request, authorize
via policy, call one application service, return a resource. A controller
containing a query builder or an `if` on business state is a review failure.

## Packages

| Package | Why |
|---|---|
| `laravel/sanctum` | SPA cookie sessions for the portals, bearer tokens for the Driver app |
| `spatie/laravel-permission` | roles and permissions, already the Laravel default choice |
| `foysal50x/h3-php` | FFI bindings to Uber's libh3 (`brew install h3`) |
| `dedoc/scramble` or `vyuldashev/laravel-openapi` | OpenAPI generation from the code, not hand-maintained |
| `pestphp/pest` | keeps the existing PHPUnit 12 runner; better concurrency ergonomics |

## Sequence

### 1.1 Install and configure
`composer install`; `.env.example` with PostgreSQL and Redis and **no
secrets**; `config/dispatch.php`, `config/handover.php`, `config/demo.php`;
Redis for cache, queue, session and locks. Pint for formatting.
*Gate:* `php artisan migrate` succeeds against a real PostgreSQL database.

### 1.2 Accounts, roles, policies, audit
Users, roles, permissions, suspension middleware, login rate limiting, the
audit writer. Sanctum configured for both auth styles.
*Tests first:* login success and failure; logout revoking access; suspension
revoking a live token mid-session; each role's permitted and forbidden
endpoints; an owner denied another owner's restaurant; an owner denied a
branch outside their scope; a driver denied every admin route; audit rows
written for each sensitive action.

### 1.3 Restaurants, branches, hours
Restaurants, owner links, branches with `h3_cell`, weekly hours, temporary
closures, delivery zones as H3 cell sets.
*Tests first:* next-opening across a normal week, a split shift, a closure
covering the next slot, and a branch closed every day; branch scoping.

### 1.4 Menus, inventory, orders
Categories, items, modifier groups, per-branch availability and stock, the
order state machine with append-only `order_events`.
*Tests first:* kitchen stages allowed, driver-owned stages rejected for an
owner; out-of-stock-until-next-opening resolving to the right instant; hidden
items absent from customer-facing reads; stock decrement and low-stock
threshold.

### 1.5 Dispatch
Per [h3-dispatch.md](h3-dispatch.md): the `H3Index` port and FFI adapter, cell
derivation, ring expansion, the nine eligibility filters, deterministic
ranking, offer creation with a server-set `expires_at`, atomic acceptance.
*Tests first:* lat/lng → cell and adjacency against known H3 fixtures; ring
expansion stopping at `min_candidates`; each eligibility filter excluding in
isolation; stale location excluded at the TTL boundary; identical ranking
across repeated runs; expired offers unacceptable; **two concurrent real
connections accepting, one winner, one `OFFER_TAKEN_BY_ANOTHER_DRIVER`, one
delivery row**; a repeated accept from the winner returning the same delivery.

### 1.6 Deliveries, handover, earnings
The eleven-stage machine with a `delivery_events` row per accepted
transition; Argon2id handover codes; attempt limiting and locking; earnings
written once, guarded by the unique index on `delivery_id`.
*Tests first:* every legal transition accepted, illegal ones rejected with
`from`/`to`/`allowed`; cancellation and reassignment with a mandatory reason;
handover success and failure; the limit locking at 5; a log assertion that no
handover code and no order payload containing one is ever written to the log;
completion retried five times producing exactly one earnings row.

### 1.7 Promotions, notifications, reporting
Manual Explore promotions with schedule and priority; the notification record
carrying `simulated`; read models for both portals.
*Tests first:* a scheduled promotion inactive before `starts_at` and active
after; priority ordering and deterministic tie-breaking; expiry removing it
from results; a suspended restaurant rejected with `RESTAURANT_SUSPENDED`; a
closed branch never presented as orderable; every change audited.

## Security posture

- Authorization is a policy check on every endpoint. Hidden UI is not a
  control; each denial test calls the API directly with the wrong role.
- Handover codes are Argon2id, never returned to a driver, never logged.
  `docs/qa/backend-blockers.md` §4 closes only when this is true and proven by
  the log-assertion test.
- OTP and handover demo values are readable **only** through an
  admin-authenticated, audited endpoint.
- No `.env`, key, certificate or token is committed. `.env.example` carries
  empty placeholders and the seeded demo password comes from
  `DEMO_PASSWORD` in local env, with a clearly demo-only default.
