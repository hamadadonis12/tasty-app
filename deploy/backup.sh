#!/usr/bin/env bash
#
# Nightly backup on the TastyLife server: the database and the menu photos.
# Same rules as scripts/ops/backup.sh - custom-format dump, written under a
# temporary name and renamed when complete, 14 days kept.
#
# Installed by /etc/cron.d/tastylife-backup. Run by hand any time:
#   /opt/tastylife/deploy/backup.sh
#
# These copies are on the same disk as the database (audit N-06). Set
# BACKUP_REMOTE in deploy/.env to an rclone remote (for example
# "b2:tastylife-backups") and every backup is also copied off the server.
#
# A failure leaves LAST_FAILURE in the backup folder; the API's ops:monitor
# reads it and raises an alert (audit NF-071). The next good run removes it.
set -euo pipefail

cd /opt/tastylife
BACKUP_DIR="${BACKUP_DIR:-/var/backups/tastylife}"
KEEP_DAYS="${KEEP_DAYS:-14}"
compose=(docker compose -f deploy/compose.yml --env-file deploy/.env)

mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"
stamp="$(date -u +%Y%m%dT%H%M%SZ)"

# Read BACKUP_REMOTE without exporting the rest of the secrets.
BACKUP_REMOTE="${BACKUP_REMOTE:-$(grep -E '^BACKUP_REMOTE=' deploy/.env 2>/dev/null | cut -d= -f2- || true)}"

on_failure() {
    echo "$(date -u +%FT%TZ) backup FAILED at line $1" | tee "$BACKUP_DIR/LAST_FAILURE" >&2
}
trap 'on_failure $LINENO' ERR

db="$BACKUP_DIR/tastylife-$stamp.dump"
"${compose[@]}" exec -T postgres pg_dump -U tastylife --format=custom --no-owner --no-privileges tastylife > "$db.partial"
mv "$db.partial" "$db"

files="$BACKUP_DIR/tastylife-storage-$stamp.tar.gz"
docker run --rm -v tastylife_api-storage:/data:ro -v "$BACKUP_DIR":/backup debian:bookworm-slim \
    tar -czf "/backup/$(basename "$files").partial" -C /data .
mv "$files.partial" "$files"

# The secrets file, APP_KEY included (audit NF-064). Without that key the
# encrypted columns in the dump - two-factor secrets among them - cannot be
# read back, so a database backup alone does not restore the service.
secrets="$BACKUP_DIR/tastylife-env-$stamp.env"
install -m 600 deploy/.env "$secrets"

# Off the server, when configured (audit N-06).
if [ -n "$BACKUP_REMOTE" ]; then
    docker run --rm -v "$BACKUP_DIR":/backup:ro -v /root/.config/rclone:/config/rclone:ro rclone/rclone:1.68 \
        copy /backup "$BACKUP_REMOTE" --include "tastylife-*$stamp*"
    echo "$(date -u +%FT%TZ) copied off the server to $BACKUP_REMOTE"
fi

rm -f "$BACKUP_DIR/LAST_FAILURE"
echo "$(date -u +%FT%TZ) backup ok: $(basename "$db") ($(du -h "$db" | cut -f1)), $(basename "$files") ($(du -h "$files" | cut -f1))"

find "$BACKUP_DIR" -name 'tastylife-*' -mtime +"$KEEP_DAYS" -print -delete | sed 's/^/expired: /'
