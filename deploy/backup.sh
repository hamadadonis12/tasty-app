#!/usr/bin/env bash
#
# Nightly backup on the TastyLife server: the database and the menu photos.
# Same rules as scripts/ops/backup.sh - custom-format dump, written under a
# temporary name and renamed when complete, 14 days kept.
#
# Installed by /etc/cron.d/tastylife-backup. Run by hand any time:
#   /opt/tastylife/deploy/backup.sh
#
# These copies are on the same disk as the database. Copy /var/backups/tastylife
# off the server (or turn on Hostinger's VPS snapshots) for protection against
# losing the machine itself.
set -euo pipefail

cd /opt/tastylife
BACKUP_DIR="${BACKUP_DIR:-/var/backups/tastylife}"
KEEP_DAYS="${KEEP_DAYS:-14}"
compose=(docker compose -f deploy/compose.yml --env-file deploy/.env)

mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"
stamp="$(date -u +%Y%m%dT%H%M%SZ)"

db="$BACKUP_DIR/tastylife-$stamp.dump"
"${compose[@]}" exec -T postgres pg_dump -U tastylife --format=custom --no-owner --no-privileges tastylife > "$db.partial"
mv "$db.partial" "$db"

files="$BACKUP_DIR/tastylife-storage-$stamp.tar.gz"
docker run --rm -v tastylife_api-storage:/data:ro -v "$BACKUP_DIR":/backup debian:bookworm-slim \
    tar -czf "/backup/$(basename "$files").partial" -C /data .
mv "$files.partial" "$files"

echo "$(date -u +%FT%TZ) backup ok: $(basename "$db") ($(du -h "$db" | cut -f1)), $(basename "$files") ($(du -h "$files" | cut -f1))"

find "$BACKUP_DIR" -name 'tastylife-*' -mtime +"$KEEP_DAYS" -print -delete | sed 's/^/expired: /'
