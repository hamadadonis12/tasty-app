#!/usr/bin/env bash
#
# A daily backup of the TastyLife database.
#
# pg_dump's custom format: compressed, restorable table by table, and readable
# by pg_restore of the same or a later major version. Kept for 14 days; older
# dumps are removed by this script, so a schedule that runs it is the whole
# retention policy for backups.
#
# A backup nobody has restored is a hope, not a backup. restore-drill.sh
# restores the newest dump into a scratch database and checks it; run it at
# least monthly, and after any change to this script.
#
#   DATABASE_URL=postgres://user:pass@host:5432/tastylife BACKUP_DIR=/backups scripts/ops/backup.sh
#
# In production, BACKUP_DIR should be a mounted volume that is itself copied
# off the host (an S3 bucket with versioning, in a different region). A
# backup on the same disk as the database protects against nothing that
# takes the disk.
set -euo pipefail

: "${DATABASE_URL:?Set DATABASE_URL to the database to back up.}"
BACKUP_DIR="${BACKUP_DIR:-./backups}"
KEEP_DAYS="${KEEP_DAYS:-14}"

mkdir -p "$BACKUP_DIR"

stamp="$(date -u +%Y%m%dT%H%M%SZ)"
target="$BACKUP_DIR/tastylife-$stamp.dump"

# Written under a temporary name and renamed when complete, so a dump cut off
# halfway is never mistaken for a good one by the drill or by a tired person.
pg_dump --format=custom --no-owner --no-privileges --file="$target.partial" "$DATABASE_URL"
mv "$target.partial" "$target"

echo "Backup written: $target ($(du -h "$target" | cut -f1))"

find "$BACKUP_DIR" -name 'tastylife-*.dump' -mtime +"$KEEP_DAYS" -print -delete | sed 's/^/Expired: /'
