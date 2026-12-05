# Architecture decisions

Tracker G-85, G-179, G-180, G-183, G-98, G-89, G-91, G-94, G-81, G-82,
G-124, G-126. Written 2026-12-05, before launch in Kinshasa.

Each decision says what we do, why that is right now, what reopens it (a
number we can watch, or an event), and the first change to make when it
does. Reopening one means changing this page in the same pull request as
that first step. Module names and table owners are those of
[service-boundaries.md](service-boundaries.md).

## G-85 One database for every module (kept)

- **Decision.** All modules share one PostgreSQL database. Each table has
  one owning module, but foreign keys and joins across owners are allowed.
- **Why now.** One city, one host, one team that ships everything together.
  Checkout needs prices, stock, loyalty and the order in one transaction
  (G-179). A second database adds partial failures and relieves no load we
  have measured.
- **Reopen when** a module is about to leave the monolith (strangler step 2
  onwards), or the primary is still short after the replica (G-81) has taken
  the reads: `DatabaseConnectionsHigh` firing in most weeks, or the database
  host above 70% CPU at the evening peak for a week.
- **First step.** Give the leaving module its own schema and database login,
  allowed only on its own tables, and drop that module's rows from
  `CrossModuleForeignKeysTest::KNOWN`. A separate server comes after.
- **Where.** `apps/api/config/database.php` (`pgsql`, `pgsql_read`),
  `deploy/compose.yml` (`postgres`),
  `apps/api/tests/Feature/Architecture/CrossModuleForeignKeysTest.php`
  (keys across modules can only go down).

## G-179 Transactions that span modules (kept until strangler step 1)

- **Decision.** A few writes change several modules' tables in one
  transaction: placing an order (the order, branch stock, loyalty points,
  risk flags) and cancelling one (the order, its live delivery and offers,
  the driver's idle time).
- **Why now.** With one database, one transaction is the simplest correct
  answer: no order without its stock, no stock taken for an order that does
  not exist. The events a later split needs are already written in the same
  transaction, through the outbox.
- **Reopen when** strangler step 1 starts (our own events consumed
  in-process), or a module taking part in one of these transactions is to
  move out.
- **First step.** Replace `OrderStateMachine::closeLiveDeliveries` with a
  Fulfilment consumer of `order.status_changed` (to `cancelled`). Checkout
  goes last (G-89).
- **Where.** `apps/api/app/Application/Customers/OrderPlacement.php`
  (`DB::transaction` around `BranchStock::take`, `LoyaltyLedger`,
  `RiskRules`), `apps/api/app/Application/Orders/OrderStateMachine.php`
  (`closeLiveDeliveries`), `apps/api/app/Application/Events/OutboxRelay.php`.

## G-180 Dispatch and delivery are one module, Fulfilment (kept)

- **Decision.** Dispatch (offers, ranking, acceptance) and the delivery after
  it (stages, handover, failed deliveries, driver earnings) stay one module
  with one set of tables.
- **Why now.** Accepting an offer assigns the driver and moves the delivery
  in one transaction under one lock order (`locking.md`). Split, the busiest
  write path becomes a two-step protocol with races between "offer accepted"
  and "delivery reassigned".
- **Reopen when** dispatch has to run apart from the API, for example a
  dispatcher that batches orders (G-124).
- **First step.** Move "who is free for dispatch" into a Fulfilment table fed
  by driver locations and `delivery.*` events, so dispatch stops writing
  `drivers` (service-boundaries.md, cross-module writes).
- **Where.** `apps/api/app/Application/Dispatch/`,
  `apps/api/app/Application/Deliveries/`, `docs/architecture/locking.md`,
  `docs/architecture/h3-dispatch.md`.

## G-183, G-98 Dashboards read across modules (replica now, read models later)

- **Decision.** Reporting (owner reports, the branch dashboard, the admin
  dashboard) reads every module's tables directly, read-only, from the read
  replica once one runs.
- **Why now.** Reports are SQL over a few months of one city's orders. A read
  model fed by events would be a second copy to keep right, for no measured
  gain.
- **Reopen when** a module whose tables a report joins leaves the database
  (G-85), or the replica itself runs above 70% CPU at the evening peak.
- **First step.** A Reporting consumer of `order.placed` and
  `order.status_changed` that keeps one row per branch, day and currency; the
  owner report reads that instead of `orders`.
- **Where.** `apps/api/app/Application/Reporting/BranchDashboard.php`,
  `apps/api/app/Http/Api/V1/Owner/ReportController.php`,
  `apps/api/app/Http/Api/V1/Admin/DashboardController.php`,
  `apps/api/app/Http/Middleware/UseReadReplica.php` (the `read-replica`
  route middleware in `apps/api/routes/api.php`); `ModuleBoundariesTest`
  lets Reporting read every module.

## G-89 Sagas (not needed while one transaction does; needed at the first split)

- **Decision.** No saga or process manager. Each multi-step flow is one
  database transaction (G-179) plus events from the outbox.
- **Why now.** A saga exists to undo steps that committed in different
  databases. With one database, rolling back the transaction is the undo.
- **Reopen when** the first module in a multi-module transaction moves to its
  own database (G-85).
- **The first flow.** Order placement: take stock (Catalogue), redeem loyalty
  points (Customers), create the order (Ordering), start the payment
  (Payments). Its undo steps exist already: `BranchStock::giveBack` and
  `LoyaltyLedger::reverse`.
- **First step.** Make stock an explicit reservation (reserve, confirm,
  release) inside today's transaction, as strangler step 6 asks, so each
  step has its own state before any of them moves.
- **Where.** `apps/api/app/Application/Customers/OrderPlacement.php`,
  `apps/api/app/Application/Menus/BranchStock.php`,
  `apps/api/app/Application/Customers/LoyaltyLedger.php`.

## G-91 Security between services (one host, private network)

- **Decision.** Services talk over the private Docker network of one host.
  Only Caddy publishes ports (80, 443). Redis needs a password
  (`REDIS_PASSWORD`). The metrics endpoint needs its own token
  (`METRICS_TOKEN`) and Caddy answers 404 for it on the public hosts.
  PostgreSQL needs a password. **Kafka has no authentication and no TLS**
  (a `PLAINTEXT` listener): anything on that network can read and write the
  topics.
- **Why now.** Nothing outside the Docker network can reach Kafka, and SASL
  means configuration in three clients (API, outbox relay, push service) for
  no exposure we have.
- **Reopen when** a second host appears (a separate database server, a
  second API node, Kubernetes through the Helm chart, which has no
  NetworkPolicy yet), or a broker or consumer runs outside this private
  network (a managed Kafka, a partner's consumer).
- **First step.** SASL/SCRAM on the Kafka listener, one user each for the
  API, the outbox relay and the push service, with ACLs on the `tastylife.*`
  topics; then TLS on the listener. On Kubernetes, a NetworkPolicy per
  component.
- **Where.** `deploy/compose.yml` (`caddy` ports, `redis --requirepass`,
  `KAFKA_LISTENER_SECURITY_PROTOCOL_MAP`), `deploy/Caddyfile` (`@metrics`),
  `apps/api/app/Http/Api/V1/System/MetricsController.php`,
  `apps/api/config/monitoring.php`.

## G-94 One release ships every service (kept)

- **Decision.** A release builds every image (api, api-web, push, both
  portals, caddy) from one commit under one tag and deploys them together:
  migrations first, then each stateless service replaced one at a time.
- **Why now.** One team and one repository; what runs together is what CI
  tested together, including the event schema and OpenAPI contract tests.
- **Reopen when** a service needs its own schedule: the push service or a
  portal waits on an unrelated API change more than once a month, or a
  second team owns a service.
- **First step.** Per-image tags in `images.yml`, built only when that
  image's paths change (the path filters in `ci.yml` already list them), and
  `release.sh` taking a service and a tag; the contract tests then check each
  release against what is already running.
- **Where.** `.github/workflows/images.yml` (one tag, a matrix of images),
  `deploy/release.sh`, `docs/ops/deploys.md`, `.github/workflows/ci.yml`.

## G-81 Read replica (wired, not running)

- **Decision.** Reports, dashboards and the admin lists read `pgsql_read`
  when `DB_READ_HOST` is set. The replica service itself is commented out in
  compose and does not run.
- **Why now.** Before launch the primary is idle, and a replica is one more
  thing to watch and to keep in step with backups.
- **Reopen when** report queries load the primary: the database host above
  70% CPU, `1 - avg(rate(node_cpu_seconds_total{mode="idle"}[5m]))` on the
  System dashboard, for 15 minutes while reports are being used; or
  `DatabaseConnectionsHigh` (`pg_stat_activity_count` over 80% of
  `max_connections`) firing. Both are on the "TastyLife - System" Grafana
  dashboard or in `deploy/monitoring/prometheus/alerts.yml`.
- **First step.** The "Read replica" runbook: create the replication role,
  uncomment `postgres-replica`, set `DB_READ_HOST`. No code changes.
- **Where.** `apps/api/config/database.php` (`pgsql_read`),
  `apps/api/app/Http/Middleware/UseReadReplica.php`, `deploy/compose.yml`
  (`postgres-replica`, commented out), `docs/ops/runbooks.md`
  ("Read replica").

## G-82 Analytics store (not before launch)

- **Decision.** No warehouse or analytics database. Numbers come from the
  reports and from the business metrics the Postgres exporter computes
  (`tastylife_business_*`).
- **Why now.** Before launch there is no history to analyse; today's
  questions are about today and this week, which the reports answer.
- **Reopen when** a question needs months of history the reports do not
  give (cohorts, retention, demand by district), or such queries are being
  run by hand against the database.
- **First step.** A consumer that copies the `tastylife.*` topics into a
  column store, one table per event type. The outbox already publishes every
  order, delivery and payment change, so nothing reads the production
  database.
- **Where.** `deploy/monitoring/postgres-exporter/queries.yml`,
  `docs/events/README.md`.

## G-124 Batching, delivery slots and surge pricing (after launch)

- **Decision.** One order per driver at a time, delivered as soon as
  possible, at the fee the delivery fee rules give. No batching, no slots,
  no surge.
- **Why now.** There is no data yet on demand against drivers. Each of these
  changes what customers pay or wait, so it needs real peaks to tune.
- **Reopen when** peaks run short of drivers:
  `tastylife_business_deliveries_in_progress` above
  `tastylife_business_drivers_online` for 30 minutes on several evenings a
  week, or orders cancelled `no_driver` above 2% of a week's orders, or
  `SlowDeliveries` firing at peaks.
- **First step.** Batching first, since it uses drivers better without
  charging more: offer a second ready order from the same branch to a driver
  already carrying one when the drop-offs are close in H3 cells. Measure with
  the same numbers before slots or surge.
- **Where.** `apps/api/app/Application/Dispatch/` (offers and ranking),
  `apps/api/app/Application/Pricing/DeliveryPricing.php`,
  `deploy/monitoring/postgres-exporter/queries.yml`.

## G-126 Partner API and webhooks (after launch)

- **Decision.** No API for partners (restaurant till systems, aggregators,
  company accounts) and no outgoing webhooks. The only webhooks are
  incoming, from the payment providers.
- **Why now.** No partner has signed, and a public contract is expensive to
  change once someone depends on it.
- **Reopen when** the first partner agreement is signed, most likely a
  restaurant chain wanting orders in its own till system.
- **First step.** Outgoing webhooks fed from the outbox (the same `order.*`
  events, limited to the partner's restaurants), signed with a secret per
  partner and retried with backoff. A read-only partner API with its own
  tokens and rate limit comes after.
- **Where.** `apps/api/app/Http/Api/V1/Payments/PaymentWebhookController.php`
  (incoming only), `apps/api/app/Application/Events/OutboxRelay.php`,
  `docs/events/`.
