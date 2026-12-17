# Secrets (audit G-64)

Where TastyLife's secrets live, how they are protected, and how to change
each one. Never commit a real secret; CI's secret scan (gitleaks, and
Trivy's) fails a pull request that contains one.

## Where they live

| Secret | Where on the server | Read by |
|---|---|---|
| `APP_KEY`, `BLIND_INDEX_KEY`, database passwords, `REDIS_PASSWORD`, Reverb key and secret, `METRICS_TOKEN`, SMS, mail, Sentry, bucket keys, the public halves of the backup keys | The settings file: `deploy/.env` (staging: `deploy/.env.staging`), **or** its encrypted form `deploy/.env.sops` | `deploy/lib.sh` hands it to `docker compose` |
| Firebase service account | `deploy/secrets/firebase.json` | Mounted read-only into the push service only |
| Huawei Push Kit client id and secret | The settings file (`HMS_*`) | Push service only |
| Backup private key | **Not on the server**: password manager and safe ([disaster-recovery.md](disaster-recovery.md)) | A person, for a restore |
| SOPS age key (decrypts `deploy/.env.sops`) | `/root/.config/sops/age/keys.txt`, mode 600 | `deploy/lib.sh`, as root |
| Android upload key, Apple certificates | GitHub Actions secrets | `mobile-release.yml` ([mobile-release.md](mobile-release.md)) |
| Staging deploy key | secret `STAGING_SSH_KEY` of the GitHub `staging` environment (main only); its public half may only run `deploy/ci-release.sh`, which releases only commits on main | `deploy-staging.yml` |

Protection:

- `deploy/` and the backup folder are owned by root, mode 700 (Ansible); the
  settings file must be mode 600 - **every deploy script refuses to run if
  anyone else can read it**. `deploy/secrets/` is root and group 1000, mode
  750, its files 640: the push service runs as its node user (uid and gid
  1000) and must read them. `deploy/release.sh` sets this on every release.
- Each container receives only what it needs: the API gets no Firebase or
  Huawei keys; the push service gets no database password; the monitoring
  containers get only their own read-only database account.
- The running API uses a database account that owns no table
  (`APP_DB_PASSWORD`); only migrations use the owner (`DB_PASSWORD`).

## Option: the settings encrypted with SOPS

Instead of a plain `deploy/.env`, keep `deploy/.env.sops`: the same file,
every value encrypted with [SOPS](https://github.com/getsops/sops) and an
[age](https://age-encryption.org) key. The plain file then never exists on
disk: `deploy/lib.sh` decrypts it into memory (`/run`, a RAM disk) for the
length of one command and removes it after. The encrypted file can be kept
in a private repository or the password manager, and changes to it show who
changed which setting.

```bash
# once, on the server (Ansible installs sops and age)
age-keygen -o /root/.config/sops/age/keys.txt && chmod 600 /root/.config/sops/age/keys.txt
grep 'public key' /root/.config/sops/age/keys.txt        # age1...

# encrypt the existing settings, then remove the plain file
sops --encrypt --age age1... --input-type dotenv --output-type dotenv deploy/.env > deploy/.env.sops
shred -u deploy/.env

# change a setting later
sops --input-type dotenv --output-type dotenv deploy/.env.sops
```

Keep a copy of `/root/.config/sops/age/keys.txt` in the password manager:
without it the settings cannot be read (the nightly backup holds the
encrypted file, not the plain one).

## Rotation

Rotate on a schedule (yearly), when a person with access leaves, and at once
after a suspected leak. Each change is a settings edit followed by a release
(`deploy/release.sh <name>`), unless noted.

### APP_KEY

Encrypts sessions, two-step secrets, phone numbers and addresses, the
personal values in audit entries, driver document paths and files, and
webhook secrets (the full list: [encryption.md](../security/encryption.md)).
Laravel can read data under old keys while writing with the new one:

1. Generate: `echo "base64:$(openssl rand -base64 32)"`.
2. Set `APP_PREVIOUS_KEYS=<the current key>` and `APP_KEY=<the new key>`.
3. Release. Everything keeps working; new data uses the new key.
4. Re-encrypt what is stored under the old key (G-71):
   `deploy/tl exec app php artisan privacy:encrypt-contacts --rotate`.
   Without this step, removing the old key makes those values unreadable
   for good.
5. Remove `APP_PREVIOUS_KEYS` once the last backup made with the old key
   has expired (35 days) and the audit entries' personal values written
   under it are gone (90 days) - until then a restore or an investigation
   needs it. Signed-in portal users stay signed in throughout.
5. The audit archive's daily files are signed with the key of their day
   (`audit:verify` checks with the current key). Keep each retired key in
   the password manager, labelled with the dates it was in use, to verify
   older archive files; the IP fingerprints in the archive also change at
   the rotation date.

### BLIND_INDEX_KEY

The key of the phone number fingerprints (G-71). Created by
`deploy/release.sh` when missing; it must never be `APP_KEY`. Lose it and
nobody can be found by phone until a new one is set and the rotation below
is run - it is in every settings backup.

1. Generate: `openssl rand -hex 32`.
2. Set `BLIND_INDEX_PREVIOUS_KEY=<the current key>` and
   `BLIND_INDEX_KEY=<the new key>`; release. Sign-in looks under both.
3. `deploy/tl exec app php artisan privacy:encrypt-contacts --rotate`.
4. Remove `BLIND_INDEX_PREVIOUS_KEY`; release.

### Database (DB_PASSWORD, APP_DB_PASSWORD, MONITOR_DB_PASSWORD)

- `APP_DB_PASSWORD` and `MONITOR_DB_PASSWORD`: change the value and release;
  the migrate step and `deploy/monitoring/postgres-monitor-role.sh` set the
  new password on the account in the same release. A few seconds of failed
  queries are possible between the two steps; do it outside meal times.
- `DB_PASSWORD` (the owner): change it in PostgreSQL first, then the setting:

  ```bash
  deploy/tl exec postgres psql -U tastylife -c "alter role tastylife password '<new>'"
  # then edit DB_PASSWORD and release
  ```

### REDIS_PASSWORD

Redis takes its password at start, so this restarts it (sessions and queued
jobs are kept on disk): edit the setting, `deploy/tl up -d redis`, then
release so every service reconnects. About a minute of failed requests:
plan it.

### Reverb (REVERB_APP_KEY, REVERB_APP_SECRET)

The phone apps do not embed these (they ask the API), so: generate, edit,
release. Live connections reconnect.

### Firebase (deploy/secrets/firebase.json)

Firebase console > Project settings > Service accounts > Generate new private
key; replace the file (`chown root:1000`, mode 640), `deploy/tl restart push-notifications`, then
delete the old key in the Google Cloud console (IAM > Service accounts > Keys).

### Huawei Push Kit (HMS_CLIENT_SECRET)

AppGallery Connect > Project settings > the OAuth client > reset the secret;
edit `HMS_CLIENT_SECRET`; `deploy/tl up -d push-notifications`.

### Others

SMS (`AFRICASTALKING_API_KEY`), mail, Sentry, bucket keys, `METRICS_TOKEN`:
create the new one at the provider, edit, release, then revoke the old one.
`METRICS_TOKEN` is read by Prometheus too: `deploy/tl up -d prometheus`.

### After a person leaves

Remove them from `tastylife_admins` and add them to
`tastylife_removed_admins` in the Ansible inventory and run the playbook;
rotate every secret they could read (above), the GitHub deploy secrets, and
the SOPS age key if they had root.
