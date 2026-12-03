#!/usr/bin/env bash
#
# Encrypted backups off the server (audits G-45, G-68, N-06, RM-29).
#
#   deploy/offsite.sh push <file>...        encrypt and upload (backup.sh does this)
#   deploy/offsite.sh list                  what is in the bucket
#   deploy/offsite.sh pull <stamp|latest> <dir>
#                                           download, check and decrypt into <dir>
#                                           (needs AGE_IDENTITY_FILE: the private key)
#
# Encryption is with age, to a PUBLIC key (BACKUP_AGE_RECIPIENTS). The server
# can encrypt but never decrypt: the private key lives off the server, in the
# team's password manager and on paper in the safe (docs/ops/disaster-recovery.md).
# Someone who takes the server or the bucket gets nothing readable.
#
# The bucket is any S3-compatible storage (Backblaze B2, Wasabi, Cloudflare R2,
# AWS S3, Scaleway...), set by BACKUP_S3_* in the settings, or any rclone remote
# in BACKUP_REMOTE. Unset: the backups stay on this server only, and every
# backup run says so.
#
# Settings are read from the environment first, then from the settings file
# (deploy/.env, or deploy/.env.staging with TASTYLIFE_ENV=staging), so CI and
# an operator's laptop can run it without a server.
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"

if [ -z "${OFFSITE_NO_SETTINGS_FILE:-}" ]; then
    # shellcheck source=deploy/lib.sh
    source "$here/lib.sh"
    tl_resolve_env_file
fi

setting() {
    local name="$1" value="${!1:-}"
    if [ -z "$value" ] && [ -z "${OFFSITE_NO_SETTINGS_FILE:-}" ]; then
        value="$(tl_setting "$name")"
    fi
    printf '%s' "$value"
}

remote_for_env="$(setting BACKUP_REMOTE)"
bucket="$(setting BACKUP_S3_BUCKET)"
prefix="$(setting BACKUP_S3_PREFIX)"
prefix="${prefix:-tastylife/${TASTYLIFE_ENV:-production}}"
recipients="$(setting BACKUP_AGE_RECIPIENTS)"

if [ -n "$remote_for_env" ]; then
    remote="$remote_for_env"
elif [ -n "$bucket" ]; then
    remote="offsite:$bucket/$prefix"
    # rclone reads a remote's whole configuration from RCLONE_CONFIG_<NAME>_*:
    # no configuration file holding the keys is written anywhere.
    export RCLONE_CONFIG_OFFSITE_TYPE=s3
    RCLONE_CONFIG_OFFSITE_PROVIDER="$(setting BACKUP_S3_PROVIDER)"
    export RCLONE_CONFIG_OFFSITE_PROVIDER="${RCLONE_CONFIG_OFFSITE_PROVIDER:-Other}"
    RCLONE_CONFIG_OFFSITE_ENDPOINT="$(setting BACKUP_S3_ENDPOINT)"
    export RCLONE_CONFIG_OFFSITE_ENDPOINT
    RCLONE_CONFIG_OFFSITE_REGION="$(setting BACKUP_S3_REGION)"
    export RCLONE_CONFIG_OFFSITE_REGION
    RCLONE_CONFIG_OFFSITE_ACCESS_KEY_ID="$(setting BACKUP_S3_ACCESS_KEY_ID)"
    export RCLONE_CONFIG_OFFSITE_ACCESS_KEY_ID
    RCLONE_CONFIG_OFFSITE_SECRET_ACCESS_KEY="$(setting BACKUP_S3_SECRET_ACCESS_KEY)"
    export RCLONE_CONFIG_OFFSITE_SECRET_ACCESS_KEY
    export RCLONE_CONFIG_OFFSITE_NO_CHECK_BUCKET=true
else
    remote=""
fi

rclone_run() {
    if command -v rclone >/dev/null 2>&1; then
        rclone "$@"
    else
        # The same tool in a container, when the server has no rclone.
        local env_args=() var
        for var in $(compgen -e | grep '^RCLONE_' || true); do env_args+=(-e "$var"); done
        docker run --rm "${env_args[@]}" -v "${RCLONE_MOUNT:-/var/backups/tastylife}:${RCLONE_MOUNT:-/var/backups/tastylife}" \
            rclone/rclone:1.68 "$@"
    fi
}

configured() {
    if [ -z "$remote" ]; then
        echo "WARNING: no off-site storage is configured (BACKUP_S3_BUCKET or BACKUP_REMOTE). Backups exist on this server only." >&2
        return 1
    fi
    if [ -z "$recipients" ]; then
        echo "WARNING: BACKUP_AGE_RECIPIENTS is empty. Backups hold every secret and are never uploaded unencrypted; nothing was copied off the server." >&2
        return 1
    fi
    command -v age >/dev/null 2>&1 || { echo "ERROR: age is not installed (the Ansible playbook installs it)." >&2; return 2; }
    return 0
}

cmd="${1:-}"
shift || true

case "$cmd" in
    push)
        (( $# > 0 )) || { echo "Usage: deploy/offsite.sh push <file>..." >&2; exit 2; }
        rc=0
        configured || rc=$?
        if (( rc == 1 )); then exit 0; fi
        if (( rc != 0 )); then exit "$rc"; fi

        name="$(basename "$1")"
        stamp="$(sed -E 's/.*([0-9]{8}T[0-9]{6}Z).*/\1/' <<<"$name")"
        [[ "$stamp" =~ ^[0-9]{8}T[0-9]{6}Z$ ]] || { echo "Cannot find a backup stamp in $name." >&2; exit 2; }

        work="$(mktemp -d)"
        trap 'rm -rf "$work"; if declare -F tl_cleanup >/dev/null; then tl_cleanup; fi' EXIT
        bundle="$work/tastylife-backup-$stamp.tar.age"

        recipient_args=()
        for r in $recipients; do recipient_args+=(-r "$r"); done

        # One encrypted bundle per backup: the dump, the files and the settings.
        tar -cf - -C "$(dirname "$1")" "${@##*/}" | age "${recipient_args[@]}" -o "$bundle"
        (cd "$work" && sha256sum "$(basename "$bundle")" > "$(basename "$bundle").sha256")

        RCLONE_MOUNT="$work" rclone_run copy "$work" "$remote" --include 'tastylife-backup-*'

        keep="$(setting OFFSITE_KEEP_DAYS)"
        if [ -n "$keep" ] && [ "$keep" -gt 0 ]; then
            rclone_run delete "$remote" --min-age "${keep}d" --include 'tastylife-backup-*' || true
        fi
        echo "$(date -u +%FT%TZ) encrypted backup $stamp copied off the server to $remote"
        ;;

    list)
        [ -n "$remote" ] || { echo "No off-site storage configured." >&2; exit 1; }
        rclone_run lsl "$remote" --include 'tastylife-backup-*.tar.age' | sort -k2,3
        ;;

    pull)
        what="${1:?Usage: deploy/offsite.sh pull <stamp|latest> <dir>}"
        dest="${2:?Usage: deploy/offsite.sh pull <stamp|latest> <dir>}"
        [ -n "$remote" ] || { echo "No off-site storage configured." >&2; exit 1; }
        identity="${AGE_IDENTITY_FILE:?Set AGE_IDENTITY_FILE to the backup private key (from the password manager). It never stays on a server.}"
        [ -r "$identity" ] || { echo "Cannot read $identity." >&2; exit 1; }

        if [ "$what" = "latest" ]; then
            what="$(rclone_run lsf "$remote" --include 'tastylife-backup-*.tar.age' | sort | tail -1 | sed -E 's/tastylife-backup-(.*)\.tar\.age/\1/')"
            [ -n "$what" ] || { echo "The bucket holds no backup." >&2; exit 1; }
        fi

        mkdir -p "$dest"
        chmod 700 "$dest"
        file="tastylife-backup-$what.tar.age"
        RCLONE_MOUNT="$dest" rclone_run copy "$remote" "$dest" --include "$file" --include "$file.sha256"
        [ -f "$dest/$file" ] || { echo "Backup $what is not in the bucket." >&2; exit 1; }

        (cd "$dest" && sha256sum -c "$file.sha256") || { echo "The downloaded backup is damaged (checksum differs)." >&2; exit 1; }
        age --decrypt -i "$identity" "$dest/$file" | tar -xf - -C "$dest"
        rm -f "$dest/$file" "$dest/$file.sha256"
        echo "Backup $what is in $dest:"
        ls -l "$dest"
        ;;

    *)
        sed -n '3,12p' "$0"
        exit 2
        ;;
esac
