# Releases without downtime (audits G-63, G-94)

```bash
deploy/release.sh <name>          # production
deploy/rollback.sh                # back to the release before
TASTYLIFE_ENV=staging deploy/release.sh <name>
```

Staging releases itself from `main` ([staging.md](staging.md)).

## What a release does

1. **Images.** Built on the server, or - with `IMAGE_PREFIX=ghcr.io/<owner>/`
   in the settings - pulled from GitHub's registry, where
   `.github/workflows/images.yml` publishes one image per service for every
   version tag (`v1.4.0`) and for every commit deployed to staging
   (`sha-<12>`). Pulling is faster and means production runs byte-for-byte
   what CI built and staging tested.
2. **Databases and Kafka** are started if missing, never restarted.
3. **Migrations run first, with the new code, while the old code is still
   serving.** A failed migration stops the release; nothing else changed.
4. **Each stateless service is replaced one at a time** - `app`, `web`,
   `reverb`, `owner`, `admin`, `push-notifications`, `worker`,
   `worker-notifications`, `push-results`: the new container starts beside
   the old one; only when its health check passes is the old one stopped,
   gracefully (requests and jobs in hand finish: `stop_grace_period`). Caddy
   retries a request on the other container if one disappears mid-switch
   (`lb_try_duration`), and nginx re-reads the API's address every 10 s, so
   no request finds nobody home.
5. **The scheduler**, which must never run twice, is stopped and then
   started (a gap of seconds; its jobs run every minute).
6. **Caddy** reloads its configuration in place (connections stay open), or
   restarts in a second or two when its image itself changed.
7. **The release is watched for a minute.** If any service is unhealthy -
   in step 4 or here - **the previous release is put back automatically**,
   the same careful way, and the failed one is marked so a later plain
   `deploy/rollback.sh` does not go "back" to it.

One release at a time (a lock). `deploy/.state/<env>/history` records every
release and rollback with its time.

CI runs both scripts for real on every deploy change (tracker G-165):
`deploy/tests/rollback-test.sh` puts a stand-in for Docker on the path and
checks a first release, a healthy release, a release whose API never becomes
healthy (undone by itself, the old containers never stopped), one that falls
over while watched (undone and marked), and manual rollbacks. It needs no
Docker daemon, so it also runs on a laptop.

## Migrations: expand, then contract

Because the old code runs on the new schema for a while - during the
release, and for good after an automatic rollback - **every migration must
work with the code before it.** Change the schema in two releases:

| Change | Release 1 (expand) | Release 2 (contract), once release 1 is live everywhere |
|---|---|---|
| Add a column | Add it **nullable** or with a default. New code writes it | Make it required, if needed |
| Rename a column | Add the new column; code writes both and reads the new one, falling back to the old | Stop writing the old; drop it |
| Remove a column | Code stops reading and writing it | Drop it |
| Change a type | Add a new column of the new type; copy in batches | Switch reads; drop the old |
| Add a table | Freely | - |
| Remove a table | Code stops using it | Drop it |
| Add an index on a big table | `CREATE INDEX CONCURRENTLY` (in its own migration, `withinTransaction = false`) | - |
| Add a `NOT NULL` / check rule | Add it `NOT VALID`, then `VALIDATE CONSTRAINT` | - |
| Rename a route or response field | Add the new one; keep the old for the apps already installed | Remove when the forced-update minimum passes the version that used it |

Also:

- New columns are `timestampTz`, never `timestamp`.
- A migration that rewrites a big table locks it: write it in batches
  (`chunkById`) instead.
- Never edit a migration that has run anywhere; add a new one.
- The phone apps live for weeks on old versions: an API change must keep
  old app versions working until `CUSTOMER_APP_MINIMUM_VERSION` /
  `DRIVER_APP_MINIMUM_VERSION` force them up.
- The review checklist for a migration: "does the release before this one
  still work after it runs?".

Rollback only takes the code back. A release whose migration cannot be
undone, and whose code is wrong, is fixed forward.

## Infrastructure changes

PostgreSQL, Redis and Kafka are not restarted by a release. Changing their
settings or version is a planned change: announce it, then
`deploy/tl up -d postgres` (a minute of downtime for that part). Kafka keeps
notifications while it is down; Redis keeps queued jobs on disk.

## Requirements

- Docker Engine 25 or later (health checks answer every few seconds while a
  container starts); the Ansible playbook installs a current one.
- The settings file readable by root only (`chmod 600`); the scripts refuse
  otherwise ([secrets.md](secrets.md)).
