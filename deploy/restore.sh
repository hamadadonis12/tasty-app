#!/usr/bin/env bash
#
# Restore TastyLife on the server from a backup made by deploy/backup.sh
# (audit NF-080).
#
#   deploy/restore.sh                    # list the backups that can be restored
#   deploy/restore.sh <stamp>            # restore that one, e.g. 20261202T023000Z
#   deploy/restore.sh latest
#
# The live database is never overwritten in place. In order:
#
#   1. Check: the dump, the files archive and the settings copy for that
#      stamp all exist, and the backup's APP_KEY is the one in deploy/.env
#      (without the same key the encrypted columns - two-factor secrets among
#      them - cannot be read). Stops here if anything is missing.
#   2. Restore the dump into a NEW database, tastylife_restore_<stamp>, while
#      the service keeps running.
#   3. Verify it: the restore finished without error, the key tables are
#      there with their row counts, the audit log's protection is in place.
#      Nothing has been switched yet; stopping here changes nothing.
#   4. Ask for confirmation, then stop the API, workers, scheduler and
#      realtime server (Caddy and the portals stay up and show errors),
#      rename the live database to tastylife_before_<stamp> - kept, not
#      dropped - and rename the restored one to tastylife.
#   5. Set the current files aside (tastylife-storage-before-<stamp>.tar.gz)
#      and put back the backup's menu photos, driver ID documents and local
#      audit archive.
#   6. Run the migrate step (newer migrations, the app's database account),
#      clear the cache, start everything and wait for the health checks.
#
# To undo after step 4: stop the services as above, rename tastylife to
# something else and tastylife_before_<stamp> back to tastylife, extract the
# storage-before archive the same way, and start again. Drop the old database
# only once the restored service has been checked:
#   tl exec postgres dropdb -U tastylife tastylife_before_<stamp>
#
# Options (environment):
#   BACKUP_DIR=/var/backups/tastylife   where backup.sh writes
#   ASSUME_YES=1                        do not ask before switching (scripts)
#   VERIFY_ONLY=1                       stop after step 3; leaves the restored
#                                       database in place for inspection
set -euo pipefail

# The stack's files and settings (plain or SOPS-encrypted), and which
# environment (TASTYLIFE_ENV=staging restores staging) - deploy/lib.sh.
# shellcheck source=deploy/lib.sh
source "$(dirname "$0")/lib.sh"
cd "$TL_ROOT"
tl_compose_init
IMAGE_TAG="${IMAGE_TAG:-$(tl_current_release)}"
export IMAGE_TAG="${IMAGE_TAG:-prod}"
if [ "$TL_ENV" = "production" ]; then
    BACKUP_DIR="${BACKUP_DIR:-/var/backups/tastylife}"
else
    BACKUP_DIR="${BACKUP_DIR:-/var/backups/tastylife-$TL_ENV}"
fi
compose=("${TL_COMPOSE[@]}")
psql_admin=("${compose[@]}" exec -T postgres psql -U tastylife -d postgres -v ON_ERROR_STOP=1 -Atq)
app_services=(app web worker worker-notifications scheduler reverb)

say() { printf '\n== %s\n' "$*"; }
fail() { printf '\nRESTORE STOPPED: %s\n' "$*" >&2; exit 1; }

# --- Which backup ----------------------------------------------------------
if [ $# -eq 0 ]; then
    echo "Backups in $BACKUP_DIR (newest last):"
    ls -1 "$BACKUP_DIR"/tastylife-*.dump 2>/dev/null | sed -E 's#.*/tastylife-(.*)\.dump#  \1#' || echo "  none"
    echo
    echo "Restore one with: deploy/restore.sh <stamp>   (or: deploy/restore.sh latest)"
    exit 0
fi

stamp="$1"
if [ "$stamp" = "latest" ]; then
    latest="$(ls -1t "$BACKUP_DIR"/tastylife-*.dump 2>/dev/null | head -1 || true)"
    [ -n "$latest" ] || fail "no backup in $BACKUP_DIR"
    stamp="$(basename "$latest" .dump)"
    stamp="${stamp#tastylife-}"
fi
[[ "$stamp" =~ ^[0-9]{8}T[0-9]{6}Z$ ]] || fail "\"$stamp\" is not a backup stamp like 20261202T023000Z"

dump="$BACKUP_DIR/tastylife-$stamp.dump"
files="$BACKUP_DIR/tastylife-storage-$stamp.tar.gz"
secrets="$BACKUP_DIR/tastylife-env-$stamp.env"
restore_db="tastylife_restore_${stamp,,}"
before_db="tastylife_before_${stamp,,}"

# --- 1. Check --------------------------------------------------------------
say "1. Checking backup $stamp"
[ -s "$dump" ] || fail "database dump missing or empty: $dump"
[ -s "$files" ] || fail "files archive missing or empty: $files (menu photos, ID documents, audit archive)"
# Encrypted settings are backed up encrypted (deploy/backup.sh).
if [ ! -s "$secrets" ] && [ -s "$secrets.sops" ]; then
    secrets_plain="$(mktemp)"
    trap 'rm -f "$secrets_plain"; tl_cleanup' EXIT
    sops --decrypt --input-type dotenv --output-type dotenv "$secrets.sops" > "$secrets_plain" \
        || fail "cannot decrypt $secrets.sops (is the SOPS age key on this server?)"
    secrets_source="$secrets.sops"
    secrets="$secrets_plain"
fi
[ -s "$secrets" ] || fail "settings copy missing: $secrets"
tar -tzf "$files" >/dev/null || fail "files archive is unreadable: $files"

key_of() { grep -E '^APP_KEY=' "$1" | tail -1 | cut -d= -f2-; }
backup_key="$(key_of "$secrets")"
current_key="$(tl_setting APP_KEY)"
[ -n "$backup_key" ] || fail "the backup's settings copy has no APP_KEY"
if [ "$backup_key" != "$current_key" ]; then
    fail "APP_KEY in the settings differs from the backup's. Encrypted columns would be unreadable.
Restore the settings first:  install -m 600 ${secrets_source:-$secrets} $TL_ENV_BASE${secrets_source:+.sops}
(check the other values in it are still right), then run this again."
fi
echo "dump, files and settings present; APP_KEY matches"

# --- 2. Restore into a new database ---------------------------------------
say "2. Restoring into a new database, $restore_db (the service keeps running)"
[ "$("${psql_admin[@]}" -c "select count(*) from pg_database where datname = '$restore_db'")" = "0" ] \
    || fail "$restore_db already exists (an earlier attempt?). Inspect or drop it: tl exec postgres dropdb -U tastylife $restore_db"
"${psql_admin[@]}" -c "create database \"$restore_db\" owner tastylife"
"${compose[@]}" exec -T postgres pg_restore -U tastylife --dbname="$restore_db" \
    --no-owner --no-privileges --exit-on-error < "$dump" \
    || fail "pg_restore failed; the live database is untouched. Drop the partial copy: tl exec postgres dropdb -U tastylife $restore_db"

# --- 3. Verify ------------------------------------------------------------
say "3. Verifying the restored database"
q() { "${compose[@]}" exec -T postgres psql -U tastylife -d "$1" -v ON_ERROR_STOP=1 -Atq -c "$2"; }
for table in migrations users customers orders order_items deliveries driver_earnings payments audit_logs; do
    restored="$(q "$restore_db" "select count(*) from $table")" || fail "table $table is missing from the restore"
    live="$(q tastylife "select count(*) from $table" 2>/dev/null || echo '?')"
    printf '  %-16s restored %-9s live now %s\n' "$table" "$restored" "$live"
done
[ "$(q "$restore_db" "select count(*) from migrations")" -gt 0 ] || fail "the restore has no migrations recorded"
[ "$(q "$restore_db" "select count(*) from pg_trigger where tgname = 'audit_logs_append_only'")" = "1" ] \
    || fail "the audit log's protection trigger is missing from the restore"
newest="$(q "$restore_db" "select coalesce(max(created_at)::text, 'none') from orders")"
echo "  newest order in the backup: $newest"

if [ "${VERIFY_ONLY:-0}" = "1" ]; then
    echo
    echo "Verified. Nothing switched. $restore_db is left for inspection; drop it with:"
    echo "  tl exec postgres dropdb -U tastylife $restore_db"
    exit 0
fi

# --- 4. Switch ------------------------------------------------------------
if [ "${ASSUME_YES:-0}" != "1" ]; then
    echo
    echo "Everything written since the backup ($newest) will be replaced."
    echo "The current database is kept as $before_db."
    read -r -p "Type SWITCH to stop the API and switch to the restored database: " answer
    [ "$answer" = "SWITCH" ] || fail "not confirmed; nothing switched. $restore_db is left for inspection."
fi

say "4. Stopping the API, workers, scheduler and realtime server"
"${compose[@]}" stop "${app_services[@]}"

say "   Switching databases"
"${psql_admin[@]}" -c "select pg_terminate_backend(pid) from pg_stat_activity where datname in ('tastylife', '$restore_db') and pid <> pg_backend_pid()" >/dev/null
"${psql_admin[@]}" -c "alter database tastylife rename to \"$before_db\""
"${psql_admin[@]}" -c "alter database \"$restore_db\" rename to tastylife"
echo "  live database is now the restore; the previous one is $before_db"

# --- 5. Files -------------------------------------------------------------
say "5. Restoring files (menu photos, ID documents, local audit archive)"
docker run --rm -v "${TL_PROJECT}_api-storage:/data" -v "$BACKUP_DIR":/backup debian:bookworm-slim sh -euc "
    tar -czf /backup/tastylife-storage-before-$stamp.tar.gz -C /data .
    find /data -mindepth 1 -delete
    tar -xzf /backup/$(basename "$files") -C /data
"
echo "  previous files kept in $BACKUP_DIR/tastylife-storage-before-$stamp.tar.gz"

# --- 6. Start -------------------------------------------------------------
say "6. Migrations and the app's database account, then start"
"${compose[@]}" run --rm migrate
"${compose[@]}" run --rm -e SKIP_DISPATCH_CHECK=true migrate php artisan cache:clear
"${compose[@]}" up -d --wait

echo
echo "Restored from $stamp. Check the admin console and a test order, then drop the old database:"
echo "  tl exec postgres dropdb -U tastylife $before_db"
echo "Queued jobs in Redis that refer to orders newer than the backup do nothing and are discarded."
