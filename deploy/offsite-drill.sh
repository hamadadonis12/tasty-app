#!/usr/bin/env bash
#
# The off-site restore drill (audits G-68, RM-29): proves the newest backup in
# the bucket can be downloaded, decrypted with the private key kept off the
# server, and restored - without touching anything live.
#
#   AGE_IDENTITY_FILE=~/tastylife-backup.key deploy/offsite-drill.sh
#
# Run monthly (docs/ops/disaster-recovery.md), from an operator's machine or
# the server; the private key is supplied for the drill and deleted after.
#
# With DATABASE_URL (the live database, read-only use) and SCRATCH_URL (a
# database the drill may drop), it compares row counts through
# scripts/ops/restore-drill.sh. Without them it restores into a throwaway
# PostgreSQL container and reports what came back.
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
work="$(mktemp -d)"
container=""
cleanup() {
    rm -rf "$work"
    if [ -n "$container" ]; then docker rm -f "$container" >/dev/null 2>&1 || true; fi
}
trap cleanup EXIT

: "${AGE_IDENTITY_FILE:?Set AGE_IDENTITY_FILE to the backup private key file.}"

echo "==> Downloading and decrypting the newest off-site backup"
"$here/offsite.sh" pull "${DRILL_STAMP:-latest}" "$work/backup"

dump="$(find "$work/backup" -name 'tastylife-*.dump' | head -1)"
[ -n "$dump" ] || { echo "The backup holds no database dump." >&2; exit 1; }
settings="$(find "$work/backup" -name 'tastylife-env-*' | head -1)"
storage="$(find "$work/backup" -name 'tastylife-storage-*.tar.gz' | head -1)"

echo "==> Checking the parts are all there"
if [ -z "$storage" ] || ! tar -tzf "$storage" >/dev/null; then
    echo "The stored files archive is missing or unreadable." >&2
    exit 1
fi
if [ -n "$settings" ]; then
    if [[ "$settings" == *.sops ]] || grep -q '^APP_KEY=base64:' "$settings"; then
        echo "  settings: present (with APP_KEY)"
    else
        echo "The settings in the backup have no APP_KEY; encrypted columns could not be read." >&2
        exit 1
    fi
else
    echo "The backup holds no settings file." >&2
    exit 1
fi

if [ -n "${DATABASE_URL:-}" ] && [ -n "${SCRATCH_URL:-}" ]; then
    echo "==> Restoring and comparing with the live database"
    BACKUP_DIR="$work/backup" bash "$here/../scripts/ops/restore-drill.sh"
else
    echo "==> Restoring into a throwaway PostgreSQL"
    container="tastylife-drill-$$"
    docker run -d --name "$container" -e POSTGRES_PASSWORD=drill -e POSTGRES_DB=drill \
        -v "$work/backup:/backup:ro" postgres:17-bookworm >/dev/null
    for _ in $(seq 1 60); do
        docker exec "$container" pg_isready -U postgres -d drill >/dev/null 2>&1 && break
        sleep 1
    done
    docker exec "$container" pg_restore -U postgres --no-owner --no-privileges --exit-on-error \
        -d drill "/backup/$(basename "$dump")"
    for table in orders deliveries users customers audit_logs; do
        printf '  %-12s %s rows\n' "$table" "$(docker exec "$container" psql -U postgres -d drill -Atc "select count(*) from $table")"
    done
fi

echo "Off-site restore drill passed: $(basename "$dump")"
