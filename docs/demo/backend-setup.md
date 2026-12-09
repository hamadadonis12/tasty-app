# Running the TastyLife backend locally

Everything below has been run on macOS with Homebrew. The container path is
written but **not yet executed** — see "What is not verified".

## Requirements

| Tool | Version used | Why |
|---|---|---|
| PHP | 8.3+ (8.5.10 here) | the API |
| Composer | 2.x | dependencies |
| PostgreSQL | 17 | partial unique indexes and `SELECT … FOR UPDATE` |
| Redis | 8 | cache, queues, realtime pub/sub |
| H3 C library | 4.x | dispatch — see below |

PostgreSQL is not a preference. The guarantees the suite proves — one winner
under concurrent acceptance, one earnings row per delivery — rest on partial
unique indexes, which SQLite cannot enforce. On SQLite those tests would pass
without proving anything.

## The one thing that catches everyone

**`ffi.enable` must be `1`.** It defaults to `preload` in most PHP builds,
which permits FFI under the CLI and blocks it under *every* web SAPI. The
symptom is baffling: the whole test suite passes, `artisan` works, and the
running API answers `503 DISPATCH_H3_UNAVAILABLE` to every dispatch request.

```bash
php -i | grep 'ffi.enable'
# ffi.enable => preload => preload     <- dispatch will fail when served
```

Fix it in `php.ini`:

```ini
ffi.enable=1
```

`artisan serve` cannot be worked around with `-d`: it spawns a child `php -S`
that does not inherit ini flags. Either set it in `php.ini`, or serve directly:

```bash
php -d ffi.enable=1 -S 127.0.0.1:8000 -t public public/index.php
```

## Setup

```bash
brew install php composer postgresql@17 redis h3
brew services start postgresql@17
brew services start redis

psql -d postgres -h 127.0.0.1 <<'SQL'
create role tastylife with login password 'tastylife_local_dev' createdb;
create database tastylife owner tastylife;
create database tastylife_test owner tastylife;
SQL

cd apps/api
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
```

## Check before you start

```bash
php artisan dispatch:check
```

It verifies the FFI extension, the `ffi.enable` setting, H3 by converting a
known Kinshasa coordinate and counting a ring, the database, the session
timezone and Redis. **It fails when `ffi.enable` is not `1`, even though it is
running under CLI where FFI works** — because it is vouching for a web SAPI it
is not running under, and a check that trusted its own experience would hand a
container a false green.

Exit code 0 means dispatch will work when served.

## Run

```bash
php -d ffi.enable=1 -S 127.0.0.1:8000 -t public public/index.php
php artisan queue:work          # a second terminal
```

## Seed the demo

```bash
php artisan demo:seed --fresh   # drops everything and rebuilds
php artisan demo:seed           # refreshes in place; idempotent
```

It refuses to run outside `local` and `testing`, because it creates accounts
with a known shared password.

## Demo accounts

Password for all of them: `DEMO_PASSWORD` in `.env` (the local
`.env.example` sets `tastylife-demo-only`; the code has no default).

| Who | Sign in with |
|---|---|
| TastyLife administrator | `admin@tastylife.test` |
| Burger Lab owner | `owner@burgerlab.test` |
| Burger Lab kitchen — Gombe only | `kitchen@burgerlab.test` |
| Driver — approved, online, free, at the Gombe branch | `+243900000001` |
| Driver — approved, online, already on a delivery | `+243900000002` |
| Driver — approved, offline | `+243900000003` |
| Driver — awaiting KYC | `+243900000004` |

Every client sends `device_name` and receives a bearer token: the portals
name each browser sign-in (`owner-portal:<id>`, `admin-console:<id>`), the
Driver app names the phone. The API does not start cookie sessions.

## Seeded scenarios

| Reference | State |
|---|---|
| `TL-DEMO01` | Ready, waiting for dispatch — the walkthrough uses this one |
| `TL-DEMO02` | In flight, driver has collected it |
| `TL-DEMO03` | Delivered, with exactly one earnings row |

Also: Burger Lab with Gombe and Limete branches; Shawar'Mama, N'ice Cream and
Chocolate Sarayi; one item available, one out of stock until next opening, one
hidden, one low on stock; a live manual Explore promotion; audit entries.

Driver positions are chosen, not scattered. Gombe to Limete is eleven H3 rings
and `max_ring` is four, so a driver in Limete is correctly invisible to a Gombe
order. The demo drivers sit at rings 0, 1 and 2.

## The handover code

It is not printed, and no driver-reachable endpoint returns it. Retrieve it as
the administrator:

```
GET /api/v1/admin/demo/handover-code/{delivery}
```

This **re-issues** rather than reveals — the stored value is an Argon2id hash
and there is no way back from it — so the previous code stops working. The call
is audited, and the route answers 404 when `DEMO_ENDPOINTS_ENABLED` is off.

## Tests

```bash
php artisan test                                   # everything
php artisan test --filter=DemoWalkthroughTest      # the documented demo
php artisan test --filter=ConcurrentAcceptance     # the races
./vendor/bin/pint --test                           # formatting
```

Check the exit code, not the output. `php artisan test; echo $?`

## API documentation

- Generated document: `apps/api/api.json` (OpenAPI 3.1, 59 operations)
- Browsable UI: `/docs/api` while the server is running
- Regenerate: `php artisan scramble:export`

A test asserts every registered route appears in the document and that the
document describes no route that does not exist, so it cannot drift.

## Containers

```bash
docker compose up -d
```

Brings up PostgreSQL, Redis and the API. The image builds H3 from source and
sets `ffi.enable=1`; the entrypoint migrates and then runs `dispatch:check`,
so a container that cannot dispatch refuses to start rather than serving
traffic that fails one request at a time.

The image is Debian-based on purpose: the H3 bindings ship prebuilt libraries
linked against glibc, so an Alpine image starts cleanly and then fails at the
first dispatch call with an error that looks nothing like its cause.

## What is not verified

- **The container image has not been built or run.** No container runtime is
  installed on this machine. The Dockerfile and compose service are written
  from the same facts the local setup proved, but "it works in Docker" is not
  a claim this document makes.
- **The CI workflow has not executed.** It is written to install H3 from source
  and set `ffi.enable=1`, and to run `dispatch:check` before the tests so a
  configuration problem reports as itself rather than as forty confusing test
  failures. It needs a push to prove it.

## Troubleshooting

**`503 DISPATCH_H3_UNAVAILABLE` from a served request, tests fine.**
`ffi.enable` is not `1` for the SAPI serving requests. See above.

**Offers appear expired the moment they are created.**
The database session is not UTC. The schema stores naive UTC in `timestamp`
columns, so a connection on the host's zone is wrong by the offset — here that
was three hours. `DB_TIMEZONE=UTC`; `dispatch:check` verifies it.

**`dispatch:check` reports `library_unavailable`.**
The H3 native library is missing. `brew install h3`, or set `H3_LIBRARY_PATH`
to the file.

**A driver is online and approved but never offered anything.**
Check their last fix: `GET /api/v1/admin/drivers` reports
`location.is_fresh`. Older than 90 seconds and they are correctly excluded.
Then check the ring — a driver more than four rings from the branch is out of
range by design.

**"Why did nobody take this order?"**
`GET /api/v1/admin/deliveries/{id}` lists every dispatch attempt with the rule
that excluded each driver.
