# TastyLife API

Laravel 13 on PHP 8.4, PostgreSQL 17 and Redis. The one backend behind the
customer and driver apps, the restaurant portal and the admin console:
orders, dispatch (H3 cells through FFI), deliveries, handover codes,
payments, loyalty, promotions, the realtime feed and the audit trail.

## Run it locally

```bash
cp .env.example .env && php artisan key:generate
php artisan migrate --seed
php artisan demo:seed --fresh          # demo accounts; DEMO_PASSWORD must be set
composer dev                           # API, queue worker, scheduler and logs together
```

PostgreSQL and Redis come from Homebrew or from `docker compose up -d` at the
repository root. Dispatch needs the H3 library (`H3_LIBRARY_PATH`) and
`ffi.enable=1`; `php artisan dispatch:check` says whether both are in place.
See [docs/demo/backend-setup.md](../../docs/demo/backend-setup.md).

## Checks

```bash
php vendor/bin/phpunit                 # tests, against PostgreSQL (phpunit.xml)
php vendor/bin/pint --test             # formatting
php vendor/bin/phpstan analyse         # static analysis (Larastan, level 5)
php artisan scramble:export            # api.json, after any route or response change
php artisan schema:document            # docs/architecture/data-model.md, after any migration
```

CI runs all of these, plus the Driver app against this API.

## Where things are

| Path | What |
|---|---|
| `app/Domain` | Enums, value objects and the contracts for outside providers |
| `app/Application` | The services: order placement, dispatch, payments, monitoring |
| `app/Infrastructure` | Provider adapters: SMS, push, payments, realtime, H3 |
| `app/Http/Api/V1` | Controllers and resources, by audience (Customer, Driver, Owner, Admin) |
| `app/Console/Commands` | Scheduled and operator commands (`routes/console.php` has the schedule) |
| `config/queue.php` | The named queues and which job goes where |
| `config/retention.php`, `config/audit.php` | How long operational and audit records are kept |

Running it on a server: [deploy/README.md](../../deploy/README.md). API
versioning: [docs/api/versioning.md](../../docs/api/versioning.md).
