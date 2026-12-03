#!/usr/bin/env bash
#
# The off-site backup round trip, end to end, without a server or a bucket
# (audits G-68, RM-29): a database is dumped, the backup is encrypted to a
# public key and "uploaded" (rclone to a local folder standing in for the
# bucket), then downloaded, checked, decrypted with the private key and
# restored into a scratch database whose row counts must match.
#
#   PGHOST=127.0.0.1 PGUSER=... PGPASSWORD=... deploy/tests/offsite-backup-test.sh
#
# Needs psql, pg_dump, pg_restore, age and rclone. Run in CI (ops job).
set -euo pipefail

here="$(cd "$(dirname "$0")/.." && pwd)"
work="$(mktemp -d)"
trap 'rm -rf "$work"; psql -q -d postgres -c "drop database if exists offsite_src" -c "drop database if exists offsite_scratch" >/dev/null 2>&1 || true' EXIT

base="postgres://${PGUSER:-postgres}:${PGPASSWORD:-}@${PGHOST:-127.0.0.1}:${PGPORT:-5432}"

echo "==> A small database with rows to lose"
psql -q -d postgres -c "drop database if exists offsite_src" -c "create database offsite_src"
psql -q "$base/offsite_src" -c "create table drill_orders (id serial primary key, note text)" \
    -c "insert into drill_orders (note) select 'order ' || g from generate_series(1, 250) g"

echo "==> A backup like deploy/backup.sh makes"
stamp="$(date -u +%Y%m%dT%H%M%SZ)"
mkdir -p "$work/server" "$work/bucket" "$work/restore"
pg_dump --format=custom --no-owner --no-privileges "$base/offsite_src" > "$work/server/tastylife-$stamp.dump"
mkdir -p "$work/storage/public" && echo photo > "$work/storage/public/menu.jpg"
tar -czf "$work/server/tastylife-storage-$stamp.tar.gz" -C "$work/storage" .
printf 'APP_KEY=base64:%s\nDB_PASSWORD=secret\n' "$(head -c 32 /dev/urandom | base64)" > "$work/server/tastylife-env-$stamp.env"

echo "==> The key pair: the public half on the server, the private half elsewhere"
age-keygen -o "$work/private.key" 2>/dev/null
public="$(age-keygen -y "$work/private.key")"

export OFFSITE_NO_SETTINGS_FILE=1
export BACKUP_REMOTE="$work/bucket"
export BACKUP_AGE_RECIPIENTS="$public"

"$here/offsite.sh" push "$work/server/tastylife-$stamp.dump" "$work/server/tastylife-storage-$stamp.tar.gz" "$work/server/tastylife-env-$stamp.env"

echo "==> Nothing readable leaves the server"
ls "$work/bucket"
if grep -a -q 'DB_PASSWORD=secret' "$work/bucket"/*.age; then
    echo "FAIL: the uploaded backup contains the settings in clear text." >&2
    exit 1
fi
if age --decrypt -i <(age-keygen 2>/dev/null) "$work/bucket"/*.age >/dev/null 2>&1; then
    echo "FAIL: a different key decrypted the backup." >&2
    exit 1
fi

echo "==> A tampered download is refused"
cp -r "$work/bucket" "$work/bucket-tampered"
printf 'x' >> "$work/bucket-tampered/tastylife-backup-$stamp.tar.age"
if BACKUP_REMOTE="$work/bucket-tampered" AGE_IDENTITY_FILE="$work/private.key" \
    "$here/offsite.sh" pull latest "$work/tampered" >/dev/null 2>&1; then
    echo "FAIL: a damaged backup was accepted." >&2
    exit 1
fi

echo "==> Download, check, decrypt"
AGE_IDENTITY_FILE="$work/private.key" "$here/offsite.sh" pull latest "$work/restore"
grep -q '^APP_KEY=base64:' "$work/restore/tastylife-env-$stamp.env"

echo "==> Restore drill against the source"
DATABASE_URL="$base/offsite_src" SCRATCH_URL="$base/offsite_scratch" BACKUP_DIR="$work/restore" \
    DRILL_TABLES=drill_orders bash "$here/../scripts/ops/restore-drill.sh"

echo "Off-site backup round trip passed."
