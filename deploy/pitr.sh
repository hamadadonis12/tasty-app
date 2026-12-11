#!/usr/bin/env bash
#
# Point-in-time recovery (tracker G-68; docs/ops/disaster-recovery.md).
#
# PostgreSQL hands every finished WAL file (the record of each change) to
# WAL-G, which encrypts it to a public key and puts it in the off-site bucket
# (deploy/postgres/). With a full copy of the database taken each night (a
# "base backup") and every change since, the database can be rebuilt as it
# was at any moment of the last PITR_KEEP_FULL days - not only as it was at
# the last nightly dump.
#
#   deploy/pitr.sh base-backup            a full copy now; older ones past
#                                         PITR_KEEP_FULL are deleted (cron, daily)
#   deploy/pitr.sh check                  is the archiving keeping up? (cron, hourly)
#   deploy/pitr.sh list                   the base backups in the bucket
#   deploy/pitr.sh restore "<time>" [--dump] [--keep]
#                                         rebuild the database as it was at <time>
#                                         (e.g. "2026-12-10 14:05:00+01") in a NEW
#                                         container beside the live one; --dump
#                                         writes a dump for deploy/restore.sh
#   deploy/pitr.sh drill                  restore to 15 minutes ago and compare
#                                         with the live database (cron, monthly)
#
# Off until PITR_ENABLED=true, BACKUP_S3_* and PITR_PGP_PUBLIC_KEY are set:
# every command then says so and succeeds, like deploy/offsite.sh. Restore
# and drill need the PRIVATE key: PITR_PGP_PRIVATE_KEY_FILE (and
# PITR_PGP_PASSPHRASE when it has one), given for the occasion.
#
# Results are written for Prometheus (alerts PitrBaseBackupMissing,
# PitrArchiveFailing, PitrDrillFailed); a failure also exits non-zero, so
# cron's mail says so.
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"

if [ -z "${PITR_TEST_MODE:-}" ]; then
    # shellcheck source=deploy/lib.sh
    source "$here/lib.sh"
    cd "$TL_ROOT"
    tl_compose_init
else
    # deploy/tests/pitr-test.sh: no server, no Docker.
    TL_ENV="${TL_ENV:-production}"
    tl_die() { echo "$*" >&2; exit 1; }
fi

METRICS_DIR="${METRICS_DIR:-/var/lib/tastylife/metrics}"
KEEP_FULL="${PITR_KEEP_FULL:-}"
if [ -z "$KEEP_FULL" ] && [ -z "${PITR_TEST_MODE:-}" ]; then
    KEEP_FULL="$(tl_setting PITR_KEEP_FULL)"
fi
KEEP_FULL="${KEEP_FULL:-14}"
DRILL_LAG_MINUTES="${PITR_DRILL_LAG_MINUTES:-15}"
RESTORE_TIMEOUT="${PITR_RESTORE_TIMEOUT:-3600}"

write_metric() {
    # For node-exporter's text-file collector; best effort, as in backup.sh.
    mkdir -p "$METRICS_DIR" 2>/dev/null || return 0
    local file="$METRICS_DIR/pitr-$TL_ENV.prom" tmp
    tmp="$(mktemp "$METRICS_DIR/.pitr.XXXXXX")" || return 0
    grep -v -E "^$1[{ ]" "$file" 2>/dev/null > "$tmp" || true
    echo "$1{environment=\"$TL_ENV\"} $2" >> "$tmp"
    chmod 644 "$tmp"
    mv "$tmp" "$file"
}

setting() {
    local value="${!1:-}"
    if [ -z "$value" ] && [ -z "${PITR_TEST_MODE:-}" ]; then
        value="$(tl_setting "$1")"
    fi
    printf '%s' "$value"
}

# WAL-G inside the running database container, as the postgres user.
live_walg() { "${TL_COMPOSE[@]}" exec -T -u postgres postgres tl-walg "$@"; }

live_sql() { "${TL_COMPOSE[@]}" exec -T postgres psql -U tastylife -d tastylife -v ON_ERROR_STOP=1 -Atc "$1"; }

enabled() {
    if [ -n "${PITR_TEST_MODE:-}" ]; then
        [ "${PITR_ENABLED:-false}" = "true" ]
        return
    fi
    "${TL_COMPOSE[@]}" exec -T postgres tl-walg --enabled
}

off() {
    write_metric tastylife_pitr_configured 0
    echo "Point-in-time recovery is off: set PITR_ENABLED=true, BACKUP_S3_* and PITR_PGP_PUBLIC_KEY in the settings (docs/ops/disaster-recovery.md)."
    exit 0
}

# The newest base backup that finished before the target time, from WAL-G's
# `backup-list --detail --json` on stdin. Empty when there is none.
pick_backup() {
    python3 -c '
import json, sys
from datetime import datetime, timezone

target = datetime.fromisoformat(sys.argv[1].replace(" ", "T").replace("Z", "+00:00"))
if target.tzinfo is None:
    target = target.replace(tzinfo=timezone.utc)

def when(b):
    raw = b.get("finish_time") or b.get("time")
    return datetime.fromisoformat(raw.replace("Z", "+00:00"))

backups = [b for b in json.load(sys.stdin) if when(b) <= target]
print(max(backups, key=when)["backup_name"] if backups else "")
' "$1"
}

# What the restored database is told when it starts: fetch each change from
# the bucket, stop at the target time, then open for use.
recovery_settings() {
    cat <<EOF
restore_command = 'tl-walg wal-fetch %f %p'
recovery_target_time = '$1'
recovery_target_action = 'promote'
EOF
}

on_failure() {
    local what="$1"
    write_metric "tastylife_pitr_${what}_last_failure_timestamp_seconds" "$(date +%s)"
    echo "$(date -u +%FT%TZ) point-in-time recovery: $what FAILED" >&2
}

base_backup() {
    enabled || off
    write_metric tastylife_pitr_configured 1
    trap 'on_failure base_backup' ERR
    echo "==> Base backup"
    live_walg backup-push /var/lib/postgresql/data
    echo "==> Keeping the newest $KEEP_FULL base backups and the changes since the oldest"
    live_walg delete retain FULL "$KEEP_FULL" --confirm
    write_metric tastylife_pitr_base_backup_last_success_timestamp_seconds "$(date +%s)"
    echo "Base backup done."
}

check() {
    enabled || off
    write_metric tastylife_pitr_configured 1
    local row archived failed
    row="$(live_sql "select coalesce(extract(epoch from last_archived_time), 0)::bigint, coalesce(extract(epoch from last_failed_time), 0)::bigint from pg_stat_archiver")"
    archived="${row%%|*}"
    failed="${row##*|}"
    write_metric tastylife_pitr_last_archived_timestamp_seconds "$archived"
    if [ "$failed" -gt "$archived" ]; then
        write_metric tastylife_pitr_archive_failing 1
        echo "WAL archiving is failing: the last attempt failed after the last success. See the postgres log." >&2
        exit 1
    fi
    write_metric tastylife_pitr_archive_failing 0
    echo "WAL archiving is keeping up."
}

# --- Restoring into a container of its own ------------------------------------

key_file=""
container=""
volume=""

restore_env() {
    local name
    for name in PITR_ENABLED BACKUP_S3_BUCKET BACKUP_S3_PREFIX BACKUP_S3_ENDPOINT \
        BACKUP_S3_REGION BACKUP_S3_ACCESS_KEY_ID BACKUP_S3_SECRET_ACCESS_KEY PITR_PGP_PASSPHRASE; do
        printf -- '-e\n%s=%s\n' "$name" "$(setting "$name")"
    done
    printf -- '-e\nTL_ENVIRONMENT=%s\n' "$(setting APP_ENV || true)"
    printf -- '-e\nPITR_PGP_PRIVATE_KEY_FILE=/run/pitr/private.key\n'
}

# scratch <docker run options> -- <command>: a container of the same image as
# the live database, with the restore's own volume and none of the live ones.
scratch() {
    local image env opts=()
    while [ "$#" -gt 0 ] && [ "$1" != "--" ]; do opts+=("$1"); shift; done
    [ "${1:-}" = "--" ] && shift
    image="$(docker inspect -f '{{.Config.Image}}' "$(tl_service_ids postgres | head -1)")"
    mapfile -t env < <(restore_env)
    docker run "${opts[@]}" "${env[@]}" -e POSTGRES_PASSWORD=pitr \
        -v "$key_file:/run/pitr/private.key:ro" -v "$volume:/var/lib/postgresql/data" "$image" "$@"
}

restore() {
    local target="$1" dump="${2:-}" keep="${3:-}"
    enabled || off
    key_file="$(setting PITR_PGP_PRIVATE_KEY_FILE)"
    [ -n "$key_file" ] && [ -r "$key_file" ] || tl_die "Set PITR_PGP_PRIVATE_KEY_FILE to the private key file (kept off the server; bring it for the restore)."

    local stamp backup
    stamp="$(date -u +%Y%m%dT%H%M%SZ)"
    container="${TL_PROJECT}-pitr-$stamp"
    volume="${TL_PROJECT}_pitr_$stamp"
    if [ -z "$keep" ]; then
        trap 'docker rm -f "$container" >/dev/null 2>&1 || true; docker volume rm "$volume" >/dev/null 2>&1 || true' EXIT
    fi

    echo "==> Choosing the newest base backup before $target"
    docker volume create "$volume" >/dev/null
    backup="$(scratch --rm --entrypoint tl-walg -u postgres -- backup-list --detail --json | pick_backup "$target")"
    [ -n "$backup" ] || tl_die "No base backup finished before $target; the oldest kept is the limit (PITR_KEEP_FULL=$KEEP_FULL)."
    echo "    $backup"

    echo "==> Downloading and decrypting it"
    scratch --rm --entrypoint bash -u root -- -c \
        'chown postgres:postgres /var/lib/postgresql/data && su postgres -c "tl-walg backup-fetch /var/lib/postgresql/data $0" && touch /var/lib/postgresql/data/recovery.signal && chown postgres:postgres /var/lib/postgresql/data/recovery.signal' "$backup"
    # The settings go on the command line below; the copy keeps none of the
    # live server's, and archive_mode stays off so the rebuilt database
    # never writes into the live bucket.
    mapfile -t settings < <(recovery_settings "$target" | sed -E "s/^([a-z_]+) = '(.*)'$/-c\n\1=\2/")

    echo "==> Replaying every change up to $target"
    scratch -d --name "$container" -- postgres "${settings[@]}" -c archive_mode=off >/dev/null
    local waited=0
    until [ "$(docker exec "$container" psql -U tastylife -d tastylife -Atc 'select pg_is_in_recovery()' 2>/dev/null)" = "f" ]; do
        sleep 5
        waited=$((waited + 5))
        if [ "$waited" -ge "$RESTORE_TIMEOUT" ]; then
            docker logs --tail 50 "$container" >&2 || true
            tl_die "The database did not finish replaying within $RESTORE_TIMEOUT seconds."
        fi
    done
    echo "    Done. Latest order in the rebuilt database:"
    docker exec "$container" psql -U tastylife -d tastylife -Atc "select coalesce(max(created_at)::text, 'none') from orders"

    if [ -n "$dump" ]; then
        # A set deploy/restore.sh takes as it is: the rebuilt database, and
        # today's stored files and settings (they are not rebuilt to a time).
        local dir file
        if [ "$TL_ENV" = "production" ]; then dir="${BACKUP_DIR:-/var/backups/tastylife}"; else dir="${BACKUP_DIR:-/var/backups/tastylife-$TL_ENV}"; fi
        mkdir -p "$dir"
        file="$dir/tastylife-$stamp.dump"
        docker exec "$container" pg_dump -U tastylife --format=custom --no-owner --no-privileges tastylife > "$file.partial"
        mv "$file.partial" "$file"
        docker run --rm -v "${TL_PROJECT}_api-storage:/data:ro" -v "$dir":/backup debian:bookworm-slim \
            tar -czf "/backup/tastylife-storage-$stamp.tar.gz" -C /data .
        if [ -f "$TL_ENV_BASE.sops" ]; then
            install -m 600 "$TL_ENV_BASE.sops" "$dir/tastylife-env-$stamp.env.sops"
        else
            install -m 600 "$TL_ENV_BASE" "$dir/tastylife-env-$stamp.env"
        fi
        echo "Rebuilt database written: $file"
        echo "Put it live with: deploy/restore.sh $stamp   (docs/ops/disaster-recovery.md)"
    fi
    if [ -n "$keep" ]; then
        echo "The rebuilt database runs in container $container (volume $volume). Remove both when done."
    fi
}

drill() {
    enabled || off
    trap 'on_failure drill' ERR
    local target live restored
    target="$(date -u -d "-$DRILL_LAG_MINUTES minutes" '+%Y-%m-%d %H:%M:%S+00')"
    live="$(live_sql "select count(*) from orders where created_at <= '$target'")"

    restore "$target" "" ""
    restored="$(docker exec "$container" psql -U tastylife -d tastylife -Atc "select count(*) from orders where created_at <= '$target'")"

    echo "==> Orders placed up to $target: live $live, rebuilt $restored"
    if [ "$live" != "$restored" ]; then
        echo "The rebuilt database does not match the live one." >&2
        false
    fi
    write_metric tastylife_pitr_drill_last_success_timestamp_seconds "$(date +%s)"
    echo "Drill passed."
}

case "${1:-}" in
    base-backup) base_backup ;;
    check) check ;;
    list) enabled || off; live_walg backup-list --detail ;;
    restore)
        [ -n "${2:-}" ] || tl_die "Usage: deploy/pitr.sh restore \"<time>\" [--dump] [--keep]"
        dump=""; keep=""
        for flag in "${@:3}"; do
            case "$flag" in --dump) dump=1 ;; --keep) keep=1 ;; *) tl_die "Unknown option $flag" ;; esac
        done
        restore "$2" "$dump" "$keep"
        ;;
    drill) drill ;;
    pick-backup) pick_backup "$2" ;;                  # deploy/tests/pitr-test.sh
    recovery-settings) recovery_settings "$2" ;;      # deploy/tests/pitr-test.sh
    *)
        sed -n '3,30p' "$0" | sed 's/^# \{0,1\}//'
        exit 2
        ;;
esac
