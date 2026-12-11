#!/usr/bin/env bash
#
# Nightly backup on the TastyLife server: the database, the stored files
# (menu photos, driver documents) and the settings. Same rules as
# scripts/ops/backup.sh - custom-format dump, written under a temporary name
# and renamed when complete, 14 days kept on the server.
#
# Installed as a cron job by the Ansible playbook (deploy/ansible). Run by
# hand any time:
#   /opt/tastylife/deploy/backup.sh
#   TASTYLIFE_ENV=staging /opt/tastylife/deploy/backup.sh
#
# Then, when configured, the backup is encrypted with the team's PUBLIC age
# key and copied to an S3-compatible bucket by deploy/offsite.sh (audits N-06,
# G-45, RM-29). The private key that can read it is never on the server.
#
# A failure leaves LAST_FAILURE in the backup folder; the API's ops:monitor
# reads it and raises an alert (audit NF-071). The next good run removes it.
# The result is also written for Prometheus (BackupMissing alert).
set -euo pipefail

# shellcheck source=deploy/lib.sh
source "$(dirname "$0")/lib.sh"
cd "$TL_ROOT"
tl_compose_init

if [ "$TL_ENV" = "production" ]; then
    BACKUP_DIR="${BACKUP_DIR:-/var/backups/tastylife}"
else
    BACKUP_DIR="${BACKUP_DIR:-/var/backups/tastylife-$TL_ENV}"
fi
KEEP_DAYS="${KEEP_DAYS:-14}"
METRICS_DIR="${METRICS_DIR:-/var/lib/tastylife/metrics}"

mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"
stamp="$(date -u +%Y%m%dT%H%M%SZ)"

write_metric() {
    # For node-exporter's text-file collector; best effort.
    mkdir -p "$METRICS_DIR" 2>/dev/null || return 0
    local file="$METRICS_DIR/backup-$TL_ENV.prom" tmp
    tmp="$(mktemp "$METRICS_DIR/.backup.XXXXXX")" || return 0
    # Keep the other figures from the previous run.
    grep -v -E "^$1[{ ]" "$file" 2>/dev/null > "$tmp" || true
    echo "$1{environment=\"$TL_ENV\"} $2" >> "$tmp"
    chmod 644 "$tmp"
    mv "$tmp" "$file"
}

on_failure() {
    echo "$(date -u +%FT%TZ) backup FAILED at line $1" | tee "$BACKUP_DIR/LAST_FAILURE" >&2
    write_metric tastylife_backup_last_failure_timestamp_seconds "$(date +%s)"
    tl_cleanup
}
trap 'on_failure $LINENO' ERR
trap tl_cleanup EXIT

db="$BACKUP_DIR/tastylife-$stamp.dump"
"${TL_COMPOSE[@]}" exec -T postgres pg_dump -U tastylife --format=custom --no-owner --no-privileges tastylife > "$db.partial"
mv "$db.partial" "$db"

files="$BACKUP_DIR/tastylife-storage-$stamp.tar.gz"
docker run --rm -v "${TL_PROJECT}_api-storage:/data:ro" -v "$BACKUP_DIR":/backup debian:bookworm-slim \
    tar -czf "/backup/$(basename "$files").partial" -C /data .
mv "$files.partial" "$files"

# The settings, APP_KEY included (audit NF-064). Without that key the
# encrypted columns in the dump - two-factor secrets among them - cannot be
# read back, so a database backup alone does not restore the service. When
# the settings are SOPS-encrypted, the encrypted file is what is kept.
secrets="$BACKUP_DIR/tastylife-env-$stamp.env"
if [ -f "$TL_ENV_BASE.sops" ]; then
    install -m 600 "$TL_ENV_BASE.sops" "$secrets.sops"
    secrets="$secrets.sops"
else
    install -m 600 "$TL_ENV_BASE" "$secrets"
fi

# Who may use the admin VPN (public keys and addresses only;
# docs/ops/admin-vpn.md). Kept on the server with the other backups.
if [ -d "$TL_ROOT/deploy/vpn/peers" ]; then
    (umask 077 && tar -czf "$BACKUP_DIR/tastylife-vpn-peers-$stamp.tar.gz" -C "$TL_ROOT/deploy/vpn" peers)
fi

rm -f "$BACKUP_DIR/LAST_FAILURE"
write_metric tastylife_backup_last_success_timestamp_seconds "$(date +%s)"
write_metric tastylife_backup_size_bytes "$(stat -c %s "$db")"
echo "$(date -u +%FT%TZ) backup ok: $(basename "$db") ($(du -h "$db" | cut -f1)), $(basename "$files") ($(du -h "$files" | cut -f1))"

# Off the server, encrypted (audit N-06). A failure here is recorded and
# alerted on, but the backup on the server stands.
offsite_configured=0
if [ -n "$(tl_setting BACKUP_S3_BUCKET)$(tl_setting BACKUP_REMOTE)" ] && [ -n "$(tl_setting BACKUP_AGE_RECIPIENTS)" ]; then
    offsite_configured=1
fi
write_metric tastylife_backup_offsite_configured "$offsite_configured"

if TL_ENV_FILE="$TL_ENV_FILE" "$TL_ROOT/deploy/offsite.sh" push "$db" "$files" "$secrets"; then
    if (( offsite_configured )); then
        write_metric tastylife_backup_offsite_last_success_timestamp_seconds "$(date +%s)"
    fi
else
    echo "$(date -u +%FT%TZ) off-site copy FAILED" | tee "$BACKUP_DIR/LAST_OFFSITE_FAILURE" >&2
fi

find "$BACKUP_DIR" -name 'tastylife-*' -mtime +"$KEEP_DAYS" -print -delete | sed 's/^/expired: /'
