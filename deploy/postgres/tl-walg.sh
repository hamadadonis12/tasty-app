#!/usr/bin/env bash
#
# WAL-G with TastyLife's settings (tracker G-68). Every use goes through here:
# the archive command, the base backups, the restore and the drill.
#
# Point-in-time recovery is OFF until PITR_ENABLED=true and the bucket and the
# public key are set - like deploy/offsite.sh, nothing is sent anywhere until
# the owner has made the bucket. It reuses the off-site bucket settings
# (BACKUP_S3_*), in a folder of its own: <prefix>/wal.
#
# Encryption: WAL-G encrypts each file to a PUBLIC OpenPGP key
# (PITR_PGP_PUBLIC_KEY: the armored key, base64-encoded on one line). The server can write backups but never read
# them; the private key lives off the server, beside the age key of the
# nightly backups, and is supplied only for a restore or a drill
# (PITR_PGP_PRIVATE_KEY_FILE, PITR_PGP_PASSPHRASE).
set -euo pipefail

pitr_on() {
    [ "${PITR_ENABLED:-false}" = "true" ] && [ -n "${BACKUP_S3_BUCKET:-}" ] && [ -n "${PITR_PGP_PUBLIC_KEY:-}${PITR_PGP_PRIVATE_KEY_FILE:-}" ]
}

if [ "${1:-}" = "--enabled" ]; then
    pitr_on && exit 0 || exit 1
fi

if ! pitr_on; then
    echo "tl-walg: point-in-time recovery is off (PITR_ENABLED, BACKUP_S3_BUCKET and PITR_PGP_PUBLIC_KEY)." >&2
    exit 3
fi

prefix="${BACKUP_S3_PREFIX:-tastylife/${TL_ENVIRONMENT:-production}}"
export WALG_S3_PREFIX="s3://${BACKUP_S3_BUCKET}/${prefix}/wal"
export AWS_ACCESS_KEY_ID="${BACKUP_S3_ACCESS_KEY_ID:-}"
export AWS_SECRET_ACCESS_KEY="${BACKUP_S3_SECRET_ACCESS_KEY:-}"
[ -n "${BACKUP_S3_ENDPOINT:-}" ] && export AWS_ENDPOINT="$BACKUP_S3_ENDPOINT" AWS_S3_FORCE_PATH_STYLE=true
export AWS_REGION="${BACKUP_S3_REGION:-us-east-1}"
export WALG_COMPRESSION_METHOD="${WALG_COMPRESSION_METHOD:-zstd}"
export PGHOST="${PGHOST:-/var/run/postgresql}" PGUSER="${PGUSER:-${POSTGRES_USER:-postgres}}" PGDATABASE="${PGDATABASE:-${POSTGRES_DB:-postgres}}"

if [ -n "${PITR_PGP_PRIVATE_KEY_FILE:-}" ]; then
    # Restore and drill: the private key, brought in for the occasion.
    export WALG_PGP_KEY_PATH="$PITR_PGP_PRIVATE_KEY_FILE"
    [ -n "${PITR_PGP_PASSPHRASE:-}" ] && export WALG_PGP_KEY_PASSPHRASE="$PITR_PGP_PASSPHRASE"
else
    # Kept in the settings as one line: the armored key, base64-encoded
    # (gpg --export --armor <id> | base64 -w0).
    WALG_PGP_KEY="$(printf '%s' "$PITR_PGP_PUBLIC_KEY" | base64 -d)"
    export WALG_PGP_KEY
fi

exec "${WALG_BIN:-wal-g}" "$@"
