# Disaster recovery (audits G-68, G-45, N-06, RM-29)

What to do when the server, its disk, or its data is lost, and how the
backups that make that possible are kept. Targets: [slo.md](slo.md).

## What is backed up, where

Every night (`deploy/backup.sh`, cron from the Ansible playbook):

| Part | File | Holds |
|---|---|---|
| Database | `tastylife-<stamp>.dump` | Everything: orders, people, menus, the audit log |
| Stored files | `tastylife-storage-<stamp>.tar.gz` | Menu photos, driver documents (encrypted files) |
| Settings | `tastylife-env-<stamp>.env` (or `.env.sops`) | Every secret, `APP_KEY` included. Without `APP_KEY` the encrypted columns cannot be read |

Kept in two places:

1. **On the server**, `/var/backups/tastylife`, 14 days. For quick restores
   after a mistake.
2. **Off the server**, in an S3-compatible bucket in another company's data
   centre, as one file per night: `tastylife-backup-<stamp>.tar.age`,
   **encrypted to the team's public age key** (`deploy/offsite.sh`).

### The backup key - kept OFF the server

The server only has the **public** key (`BACKUP_AGE_RECIPIENTS`). It can
encrypt backups but never read them. Somebody who takes the server, or the
bucket, or both, gets nothing readable.

The **private** key is the only way to read a backup. Keep it:

- in the team's password manager (an item "TastyLife backup key"), and
- printed on paper, in a sealed envelope, in the office safe.

Never on the server, never in git, never in the bucket. Create it once:

```bash
age-keygen -o tastylife-backup.key      # on a trusted laptop
grep 'public key' tastylife-backup.key  # -> age1...  goes in BACKUP_AGE_RECIPIENTS
# store tastylife-backup.key in the password manager, print it, then delete the file
```

Several recipients may be listed (space-separated): add a second key held by
another person, so one lost laptop or one person leaving does not lose every
backup.

### The bucket

Any S3-compatible storage works (Backblaze B2, Wasabi, Cloudflare R2, AWS
S3, Scaleway). Set it up so a stolen server key cannot delete history:

- a bucket only for TastyLife backups, in a different region from the VPS;
- an access key limited to that bucket, **write and list only** (no delete),
  in `BACKUP_S3_ACCESS_KEY_ID` / `BACKUP_S3_SECRET_ACCESS_KEY`;
- **object lock or versioning** with a 35-day lifecycle rule, so old copies
  expire by the bucket's own rule (then leave `OFFSITE_KEEP_DAYS` empty,
  since that key cannot delete).

Each backup run reports success or failure to Prometheus; the
`OffsiteBackupMissing` alert fires after 26 hours without one.

## Point-in-time recovery

The nightly dump can lose up to a day of orders. Point-in-time recovery
(tracker G-68) brings that down to about **5 minutes**: PostgreSQL hands
every finished WAL file (the record of each change) to **WAL-G**, which
encrypts it and puts it in the same bucket, in a folder of its own
(`<BACKUP_S3_PREFIX>/wal`). With a full copy taken each night (a *base
backup*) and every change since, the database can be rebuilt as it was at
any moment of the last `PITR_KEEP_FULL` (14) days.

| Part | Where |
|---|---|
| PostgreSQL with WAL-G (pinned version, checked download) and its certificate | `deploy/postgres.Dockerfile`, `deploy/postgres/` |
| Archiving every change: `archive_mode=on`, `archive_command=tl-wal-archive %p`, `archive_timeout=300` | `deploy/compose.yml` (and staging) |
| Base backup each night, one hour after the dump; older than the 14 newest deleted | `deploy/pitr.sh base-backup`, cron from Ansible |
| "Is archiving keeping up?", hourly | `deploy/pitr.sh check`, cron |
| Rebuild as it was at a time | `deploy/pitr.sh restore "<time>" [--dump] [--keep]` |
| Restore drill, monthly (3rd, 04:40) | `deploy/pitr.sh drill`, cron |
| Alerts | `PitrBaseBackupMissing` (26 h), `PitrArchiveFailing` (a failed upload, or nothing archived for 6 hours), `PitrDrillFailed` (failed, or no pass in 35 days) |
| Tests | `deploy/tests/pitr-test.sh` (CI): the archive command, the bucket settings, the choice of base backup, the recovery settings; `compose-test.sh`: the database settings |

**Off until the bucket exists**, like `deploy/offsite.sh`: until
`PITR_ENABLED=true`, `BACKUP_S3_*` and `PITR_PGP_PUBLIC_KEY` are set, the
archive command answers "archived" at once (PostgreSQL recycles the file as
with archiving off), and every cron job says "off" and succeeds; no alert
fires.

### The key - OpenPGP, kept off the server

WAL-G cannot use the age key of the nightly backups, so it encrypts to an
**OpenPGP public key**. Same rule: the server can write, never read.

```bash
# on a trusted laptop
gpg --quick-generate-key "TastyLife PITR" ed25519 sign never
gpg --quick-add-key <fingerprint> cv25519 encr never
gpg --export --armor <fingerprint> | base64 -w0     # -> PITR_PGP_PUBLIC_KEY
gpg --export-secret-keys --armor <fingerprint> > tastylife-pitr.key
# store tastylife-pitr.key (and its passphrase) in the password manager and
# on paper with the age key, then delete the file
```

### Switching it on

1. Create the key pair (above) and the bucket (as for the nightly backups;
   the same access key needs write, list and read; WAL-G's own `delete
   retain` keeps the 14 newest base backups, so either let that key delete
   inside `<prefix>/wal`, or leave a 35-day lifecycle rule to do it).
2. In `deploy/.env`: `PITR_ENABLED=true`, `PITR_PGP_PUBLIC_KEY=...`.
3. `deploy/release.sh <name>`: the database restarts once (about ten
   seconds) to take up the setting.
4. `deploy/pitr.sh base-backup` by hand, the first time.
5. Run the drill (below) and write the result in the table.

### Restoring to a moment

```bash
# on the server, with the private key brought in for the occasion
PITR_PGP_PRIVATE_KEY_FILE=/root/tastylife-pitr.key PITR_PGP_PASSPHRASE=... \
  deploy/pitr.sh restore "2026-12-10 14:05:00+01" --dump
shred -u /root/tastylife-pitr.key
```

It picks the newest base backup taken before that time, downloads and
decrypts it into a **new** container and volume beside the live database,
replays every change up to the time, opens it, prints the newest order it
holds, and with `--dump` writes a backup set in `/var/backups/tastylife`
(the rebuilt database, with today's stored files and settings) under a new
stamp. Nothing live is touched. Put it live the usual careful way:
`deploy/restore.sh <that stamp>` (restore beside, verify, then switch; see
"Data damaged by a mistake" below). `--keep` leaves the rebuilt database
running for a look first (remove the container and volume afterwards). The
rebuilt database never archives into the bucket (`archive_mode=off`).

### The drill

Monthly, by cron: `deploy/pitr.sh drill` rebuilds the database as it was
15 minutes ago and compares the number of orders placed up to then with the
live database; they must be equal. It needs the private key, so choose one:

- **By hand** (the private key never on the server): on the 3rd of each
  month, bring the key in as above and run `deploy/pitr.sh drill`, then
  delete the key. The cron job without a key fails and `PitrDrillFailed`
  reminds you.
- **Automatic**: keep the private key on the server, root-only
  (`install -m 400 tastylife-pitr.key /root/`), and set
  `PITR_PGP_PRIVATE_KEY_FILE=/root/tastylife-pitr.key` in `deploy/.env`.
  Weaker: whoever takes the server can then also read the history of
  changes in the bucket - not only the live database they already hold.

## Scenarios

### A bad release

Automatic: `deploy/release.sh` rolls back to the previous release when the
new one is unhealthy. By hand: `deploy/rollback.sh`. Data is not touched.
See [deploys.md](deploys.md).

### Data damaged by a mistake (a wrong bulk update, a bad migration)

With point-in-time recovery on: rebuild the database as it was a minute
before the mistake (`deploy/pitr.sh restore "<time>" --dump`, above), then
put it live with `deploy/restore.sh <stamp>`. Without it: restore the newest
good nightly backup **beside** the live database, compare, then switch -
`deploy/restore.sh` (see `deploy/README.md`, "Restore"). Either way, orders
placed after the restored moment are kept in `tastylife_before_<stamp>` for
manual recovery.

### The server is lost (disk failure, provider outage, compromise)

Target: back in 4 hours. With point-in-time recovery on, step 8 can bring
the database back to minutes before the loss instead of the last night: on
the new server, `deploy/pitr.sh restore "<just before the loss>" --dump`,
then `deploy/restore.sh` with the stamp it prints. Work through this list; tick each step in the
incident channel as it is done.

1. **Declare a SEV1** ([incident-response.md](incident-response.md)). Post a
   status message to restaurants: ordering is down, expected back by <time>.
2. **New server.** Any Ubuntu 24.04 VPS with at least 4 GB of memory, in a
   different provider region if the old one is the problem.
3. **Set it up**: add it to `deploy/ansible/inventory.yml`, then
   `ansible-playbook -i inventory.yml site.yml` (20 minutes;
   [server-setup.md](server-setup.md)).
4. **Code**: copy the repository to `/opt/tastylife` (the rsync in
   `deploy/README.md`, or `git clone` with the deploy key) at the commit that
   was live (the last `release` line of `deploy/.state/production/history`
   if the disk is readable, else the latest tag).
5. **Backup**: on a trusted laptop with the private key:

   ```bash
   AGE_IDENTITY_FILE=~/tastylife-backup.key deploy/offsite.sh pull latest ./restore
   scp -r ./restore/* newserver:/var/backups/tastylife/
   rm -rf ./restore    # it holds every secret
   ```

   Then on the server: `install -m 600 /var/backups/tastylife/tastylife-env-<stamp>.env /opt/tastylife/deploy/.env`.
6. **Point DNS** for the three host names at the new server (low TTLs, 300 s,
   make this quick - set them now if they are not).
7. **Start the stack without data**: `deploy/release.sh <name>`.
8. **Restore**: `deploy/restore.sh <stamp>` and type `SWITCH`.
9. **Check**: `deploy/tl ps` all healthy; `https://<API_HOST>/api/v1/health`;
   sign in to the admin console; place a test order on staging-like test
   data; `deploy/tl exec app php artisan audit:verify`.
10. **Tell restaurants** ordering is back, and that orders placed between
    the backup's time and the outage must be re-entered or refunded; the
    admin console's order list shows what came back.
11. **Rotate every secret** if the old server may have been compromised
    ([secrets.md](secrets.md), "Rotation"), and revoke the old server's
    bucket key.

### The bucket provider is lost

The server still has 14 days of backups. Create a new bucket elsewhere,
change `BACKUP_S3_*`, run `deploy/backup.sh` once by hand.

### The backup private key is lost

Backups already taken can no longer be read. Immediately: make a new key
pair, put the new public key in `BACKUP_AGE_RECIPIENTS`, run a backup by
hand, and run the drill below on it. Keep two recipients from then on.

## The drill (monthly)

A backup that has never been restored is a hope, not a backup. Monthly, and
after any change to the backup scripts:

```bash
# from a laptop with Docker and the private key (or on the server, briefly)
AGE_IDENTITY_FILE=~/tastylife-backup.key TASTYLIFE_ENV=production deploy/offsite-drill.sh
```

It downloads the newest off-site backup, checks it was not damaged on the
way, decrypts it, checks the stored files and the settings (with
`APP_KEY`) are there, and restores the database into a throwaway PostgreSQL,
reporting the row counts. With `DATABASE_URL` and `SCRATCH_URL` set it also
compares counts with the live database. Nothing live is touched. The same
round trip runs in CI on every change to `deploy/`
(`deploy/tests/offsite-backup-test.sh`).

Write each drill here:

| Date | Backup | Took | Result | By |
|---|---|---|---|---|
| 2026-12-05 | staging, `20261205T132619Z` (604 KB), on the server: `VERIFY_ONLY=1 deploy/restore.sh latest` | 1 s backup, 6 s restore and checks | Passed: 67 migrations, 984 orders, 1968 order items, 18 audit rows, all equal to the live database; audit-log protection present. Not the off-site path: no bucket yet. | Claude, for the team |

Rollback drills (`deploy/rollback.sh`, back one release and forward again):

| Date | Where | Back | Forward | Result | By |
|---|---|---|---|---|---|
| 2026-12-05 | staging, `sha-6e7196219735` → `staging` → `sha-6e7196219735` | 164 s | 164 s | Passed: healthy throughout, `/health` showed each version | Claude, for the team |

Point-in-time drills (`deploy/pitr.sh drill`):

| Date | Target | Took | Result | By |
|---|---|---|---|---|
| | | | Not run yet: no bucket. The scripts are tested in CI (`deploy/tests/pitr-test.sh`) | |

## Next steps

- **Point-in-time recovery switched on**: built (above), off until the owner
  creates the bucket and the OpenPGP key; then the first drill.
- **A warm standby**: a second small VPS restored from the off-site backup
  every night by the drill script, ready to take the DNS.
- **Managed PostgreSQL** (when moving to Kubernetes): the provider's
  point-in-time recovery replaces most of this file.
