# TastyLife — driver, backend and portals

Architecture for the four products built on the `driver-backend-portals-demo`
branch: the Laravel backend, the Driver Flutter app, the Restaurant Owner web
portal and the TastyLife Admin web portal.

Read the phase plans in order:

| # | Plan | Covers |
|---|---|---|
| 1 | [01-backend-foundation.md](01-backend-foundation.md) | Laravel modules, auth, data model, providers |
| 2 | [02-driver-app.md](02-driver-app.md) | Driver Flutter refactor and features |
| 3 | [03-owner-portal.md](03-owner-portal.md) | Restaurant Owner Next.js portal |
| 4 | [04-admin-portal.md](04-admin-portal.md) | TastyLife Admin Next.js portal |
| 5 | [05-integration-demo-verification.md](05-integration-demo-verification.md) | Seeding, realtime, the demo walkthrough, CI |

Cross-cutting references:

- [api-contracts.md](api-contracts.md) — the `/api/v1` surface every frontend binds to
- [h3-dispatch.md](h3-dispatch.md) — H3 resolution, eligibility, ranking, atomic acceptance
- [data-model.md](data-model.md) — tables, keys and state transitions

## What already exists

Establishing this honestly matters, because only one of the five apps is real.

| Path | State | Verdict |
|---|---|---|
| `apps/customer/` | 87 Dart files, ~27k lines, 117 passing tests | **Production-shaped, frozen.** Not touched by this work. |
| `apps/api/` | Stock Laravel 13 skeleton, 27 PHP files, no `vendor/` | **Greenfield.** Only the default web route exists. |
| `apps/driver/` | One 791-line `main.dart`, 1 smoke test | **Demo scaffold.** Rewritten, not extended. |
| `apps/admin/` | Next.js 16 scaffold, 90 lines across 3 files | **Greenfield.** Keep the scaffold, build the portal. |
| `apps/restaurant/` | 136-line Flutter "Kitchen OS" placeholder | **Removed** (tracker NF-118). Nothing used it; `apps/owner` is the restaurant portal. |
| `packages/design-tokens/` | Dart/Flutter tokens, complete and good | **Reused by Flutter. No web equivalent exists.** |
| `packages/types/` | A `package.json` and nothing else | **Empty.** Becomes the shared API types package. |

So apart from the Customer app this is a greenfield build, not a refactor. The
plans are written on that basis.

## Scope decisions

**The Restaurant Owner portal is a new `apps/owner` Next.js app.**
§3 of the brief says to create one in the workspace if no production owner web
app exists. None does. `apps/restaurant` was a Flutter placeholder and §3
forbids treating Flutter gallery screens as the final web portal, so it was
kept only as a visual reference, then removed once `apps/owner` replaced it
(tracker NF-118).

**A web design-token package is required and does not exist.**
`packages/design-tokens` is Dart. The two Next.js portals need the same brand
values, so `packages/design-tokens-web` publishes them as CSS custom
properties plus a Tailwind v4 theme, generated from the same source values as
the Dart tokens (logo orange `#FF9930`, ink `#0A0A0A`, the warm-grey ramp, the
4/8/12/24/9999 radius scale, the 8dp spacing unit). Neither portal may
hard-code a hex value.

**`packages/types` becomes the shared contract package.**
TypeScript types for the `/api/v1` envelopes, error codes, roles and
enumerations, consumed by both portals. Generated from the OpenAPI document so
the portals cannot drift from the backend.

**No business logic in any frontend.**
Delivery stages, eligibility, ranking, promotion ordering and handover
verification live in the backend only. The frontends render backend state and
call backend actions.

## Backend module map

`app/Domain/<Module>` for entities, value objects and rules;
`app/Application/<Module>` for use-case services;
`app/Http/Api/V1/<Module>` for thin controllers, form requests and resources.

| Module | Owns |
|---|---|
| `Accounts` | users, roles, permissions, sessions, tokens, suspension |
| `Restaurants` | restaurants, owners, branches, hours, closures |
| `Menus` | categories, items, modifiers, availability, inventory |
| `Orders` | orders, order items, order state machine |
| `Drivers` | driver profiles, vehicles, devices, locations, KYC |
| `Dispatch` | H3 indexing, eligibility, ranking, offers, attempts |
| `Deliveries` | delivery records, the stage machine, delivery events |
| `Handover` | code generation, verification, attempt limiting |
| `Promotions` | manual Explore placements, schedule, ordering |
| `Earnings` | the driver earnings ledger |
| `Notifications` | notification records and realtime event fan-out |
| `Reporting` | operational and financial read models |
| `Audit` | audit log writes and queries |

Controllers validate, authorize via a policy, call one application service and
return a resource. No query builders and no business branching in controllers.

## Provider ports

Every external dependency sits behind an interface in
`app/Domain/Providers`, with a local implementation for the demo. Each port
exposes `isConfigured(): bool` and every result carries `simulated: true` when
it did not reach a real provider.

| Port | Real adapter (later) | Demo adapter (now) |
|---|---|---|
| `PushNotifier` | FCM / APNs | `LoggingPushNotifier` — records, never claims delivery |
| `SmsSender` | Africa's Talking / Twilio | `LoggingSmsSender` — OTP readable only via an admin-authenticated endpoint |
| `RouteEstimator` | Mapbox / Google Directions | `H3GridRouteEstimator` — H3 grid distance × configured speed |
| `H3Index` | `foysal50x/h3-php` FFI over libh3 | same, with a guarded fallback — see [h3-dispatch.md](h3-dispatch.md) |
| `PhoneMasker` | provider-issued proxy numbers | `NullPhoneMasker` — reports "masking not configured", exposes nothing |
| `FileStorage` | S3 | local `storage/app/public` disk |
| `RealtimeTransport` | Redis pub/sub + WebSockets | Redis pub/sub with an HTTP long-poll fallback |

A simulated provider must never render as a real one. Any surface that shows
"notified", "SMS sent" or "call placed" must show the simulated marker instead
when `isConfigured()` is false.

## Phase order and gates

Each phase ends with its own tests green and its own commit. No phase starts
before the previous one is verified.

1. **Backend foundation** — install, config, schema, auth, roles, policies, audit.
   *Gate:* migrations run on PostgreSQL; auth and permission tests pass.
2. **Restaurants, menus, orders** — branch hours, availability, inventory, order machine.
   *Gate:* menu, inventory and next-opening tests pass.
3. **Dispatch and delivery** — H3, eligibility, ranking, atomic offers, stages, handover, earnings.
   *Gate:* concurrency, transition and handover tests pass.
4. **Driver app** — modular rewrite against the real API.
   *Gate:* driver tests pass at 320/390 px and 1.0/1.3/2.0 text scale.
5. **Owner portal** — `apps/owner`, branch selector, menus, orders.
   *Gate:* portal tests and type-check pass.
6. **Admin portal** — `apps/admin`, operations, KYC, dispatch, promotions, audit.
   *Gate:* portal tests and type-check pass.
7. **Integration, seeding, demo, CI** — one seed command, the §18 walkthrough, GitHub Actions.
   *Gate:* the full walkthrough runs end to end.

"Demo-ready" is claimed only after gate 7 passes in full, and never with the
word "production".

## Scaling (December 2026)

- [service-boundaries.md](service-boundaries.md) — modules, owned tables,
  allowed calls, today's exceptions and the plan to move to services.
- [decisions.md](decisions.md) — what we keep for now (one database, one
  release, no sagas...), why, and what reopens each decision.
- [locking.md](locking.md) — the one lock order dispatch and orders follow.
- [../events/README.md](../events/README.md) — domain events and push
  messages on Kafka, with their JSON Schemas.
- [../../loadtest/README.md](../../loadtest/README.md) — k6 load tests.

