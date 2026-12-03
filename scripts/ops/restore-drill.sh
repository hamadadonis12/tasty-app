#!/usr/bin/env bash
#
# Restore the newest backup into a scratch database and check it.
#
# Proves three things a backup job's exit code does not: the dump is readable,
# it restores into an empty database without errors, and what comes back has
# the data the source has. It never touches the live database except to read
# row counts to compare against.
#
#   DATABASE_URL=postgres://... SCRATCH_URL=postgres://.../tastylife_drill \
#   BACKUP_DIR=/backups scripts/ops/restore-drill.sh
set -euo pipefail

: "${DATABASE_URL:?Set DATABASE_URL to the source database, for the comparison.}"
: "${SCRATCH_URL:?Set SCRATCH_URL to a database this drill may drop and recreate.}"
BACKUP_DIR="${BACKUP_DIR:-./backups}"

latest="$(ls -1t "$BACKUP_DIR"/tastylife-*.dump 2>/dev/null | head -1 || true)"

if [[ -z "$latest" ]]; then
    echo "No backup found in $BACKUP_DIR."
    exit 1
fi

scratch_db="${SCRATCH_URL##*/}"
admin_url="${SCRATCH_URL%/*}/postgres"

if [[ "$scratch_db" == "$(basename "${DATABASE_URL%%\?*}")" ]]; then
    echo "SCRATCH_URL names the same database as DATABASE_URL. Refusing."
    exit 1
fi

echo "Restoring $latest into $scratch_db"

psql "$admin_url" -q -c "drop database if exists \"$scratch_db\"" -c "create database \"$scratch_db\""
pg_restore --no-owner --no-privileges --exit-on-error --dbname="$SCRATCH_URL" "$latest"

# The tables that hold money and history. A mismatch means the dump is older
# than the source by that much - expected - or that something was lost, which
# is what this is here to catch. Counts in the restore must not exceed the
# source, and must not be zero where the source is not.
status=0
# DRILL_TABLES overrides the list (the off-site drill's CI test uses its own).
for table in ${DRILL_TABLES:-orders order_items deliveries driver_earnings loyalty_entries audit_logs users customers}; do
    source="$(psql "$DATABASE_URL" -Atc "select count(*) from $table")"
    restored="$(psql "$SCRATCH_URL" -Atc "select count(*) from $table")"
    flag="ok"
    if [[ "$restored" -gt "$source" ]] || { [[ "$source" -gt 0 ]] && [[ "$restored" -eq 0 ]]; }; then
        flag="WRONG"
        status=1
    fi
    printf '  %-18s source %-8s restored %-8s %s\n' "$table" "$source" "$restored" "$flag"
done

if [[ -z "${DRILL_TABLES:-}" ]]; then
    migrations="$(psql "$SCRATCH_URL" -Atc "select count(*) from migrations")"
    echo "  migrations applied in the restore: $migrations"
fi

if [[ $status -ne 0 ]]; then
    echo "The restore does not match. Do not trust this backup."
    exit 1
fi

echo "Restore drill passed."
