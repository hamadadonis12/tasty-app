#!/usr/bin/env bash
#
# Shared by deploy/tl, release.sh, rollback.sh and backup.sh. Sourced, not run.
#
# Decides three things once, so every script agrees:
#   - which server this is: production (deploy/.env) or staging
#     (deploy/.env.staging), chosen with TASTYLIFE_ENV=staging (audit G-62);
#   - where the settings come from: the SOPS-encrypted file when there is one,
#     decrypted into memory only, otherwise the plain file, which must be
#     readable by its owner alone (audit G-64);
#   - which compose files and profiles make up the stack.
#
# shellcheck shell=bash

TL_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
TL_ENV="${TASTYLIFE_ENV:-production}"

case "$TL_ENV" in
    production)
        TL_ENV_BASE="$TL_ROOT/deploy/.env"
        TL_PROJECT="tastylife"
        ;;
    staging)
        TL_ENV_BASE="$TL_ROOT/deploy/.env.staging"
        TL_PROJECT="tastylife-staging"
        ;;
    *)
        echo "TASTYLIFE_ENV must be production or staging, not '$TL_ENV'." >&2
        exit 1
        ;;
esac

# Release records are per environment, so a staging and a production stack on
# one machine never confuse each other's "previous release".
TL_STATE_DIR="$TL_ROOT/deploy/.state/$TL_ENV"

tl_die() {
    echo "ERROR: $*" >&2
    exit 1
}

# Removes the decrypted settings when the script ends. A script that sets its
# own EXIT trap calls this from it.
tl_cleanup() {
    # Only the process that decrypted the file removes it; a script it
    # calls (with TL_ENV_FILE passed on) leaves it alone.
    if [ "${TL_ENV_FILE_OWNED:-0}" = 1 ] && [ -n "${TL_ENV_FILE:-}" ]; then
        rm -f "$TL_ENV_FILE"
    fi
}

tl_log() {
    echo "[$(date -u +%H:%M:%S)] $*"
}

# The settings file compose reads. A SOPS-encrypted file (deploy/.env.sops or
# deploy/.env.staging.sops) wins: it is decrypted into /run (memory, never
# disk) for this run only. The age key that opens it is on the server at
# /root/.config/sops/age/keys.txt (docs/ops/secrets.md).
tl_resolve_env_file() {
    if [ -n "${TL_ENV_FILE:-}" ]; then
        return
    fi

    local encrypted="$TL_ENV_BASE.sops"

    if [ -f "$encrypted" ]; then
        command -v sops >/dev/null 2>&1 || tl_die "$encrypted is encrypted but sops is not installed (the Ansible playbook installs it)."
        local dir="/run/tastylife"
        [ -w /run ] || dir="${XDG_RUNTIME_DIR:-/tmp}/tastylife"
        mkdir -p "$dir"
        chmod 700 "$dir"
        TL_ENV_FILE="$dir/$TL_ENV.$$.env"
        (umask 077 && sops --decrypt --input-type dotenv --output-type dotenv "$encrypted" > "$TL_ENV_FILE") \
            || tl_die "Could not decrypt $encrypted. Is the age key at ${SOPS_AGE_KEY_FILE:-/root/.config/sops/age/keys.txt}?"
        TL_ENV_FILE_OWNED=1
        trap tl_cleanup EXIT
        return
    fi

    [ -f "$TL_ENV_BASE" ] || tl_die "No settings: create $TL_ENV_BASE from deploy/.env.example (or $encrypted with sops)."

    # Secrets readable by anyone but their owner are refused (audit G-64).
    local mode
    mode="$(stat -c '%a' "$TL_ENV_BASE")"
    if [ "${mode: -2}" != "00" ]; then
        tl_die "$TL_ENV_BASE is readable by other users (mode $mode). Run: chmod 600 $TL_ENV_BASE"
    fi

    TL_ENV_FILE="$TL_ENV_BASE"
}

# One value from the settings, without exporting the rest of them.
tl_setting() {
    tl_resolve_env_file
    grep -E "^$1=" "$TL_ENV_FILE" 2>/dev/null | tail -1 | cut -d= -f2- | sed -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'$/\1/" || true
}

# The docker compose command for this stack, in the array TL_COMPOSE.
tl_compose_init() {
    tl_resolve_env_file

    TL_COMPOSE=(docker compose -p "$TL_PROJECT"
        -f "$TL_ROOT/deploy/compose.yml"
        -f "$TL_ROOT/deploy/compose.monitoring.yml")

    if [ "$TL_ENV" = "staging" ]; then
        TL_COMPOSE+=(-f "$TL_ROOT/deploy/compose.staging.yml")
    fi

    # Compose files that belong to one server only, named in its settings
    # and kept beside the others in deploy/: COMPOSE_EXTRA_FILES, separated
    # by spaces. Staging on the production machine uses this for its own
    # Caddy port (docs/ops/staging.md).
    local extra
    for extra in $(tl_setting COMPOSE_EXTRA_FILES); do
        [ -f "$TL_ROOT/deploy/$extra" ] || tl_die "COMPOSE_EXTRA_FILES names deploy/$extra, which does not exist."
        TL_COMPOSE+=(-f "$TL_ROOT/deploy/$extra")
    done

    TL_COMPOSE+=(--env-file "$TL_ENV_FILE")

    # Optional parts, e.g. COMPOSE_PROFILES=monitoring in the settings.
    local profiles profile
    profiles="$(tl_setting COMPOSE_PROFILES)"
    for profile in ${profiles//,/ }; do
        TL_COMPOSE+=(--profile "$profile")
    done
}

tl_profile_enabled() {
    local profiles
    profiles="$(tl_setting COMPOSE_PROFILES)"
    [[ ",${profiles// /,}," == *",$1,"* ]]
}

# --- Containers and their health -------------------------------------------

# Running container ids of one service.
tl_service_ids() {
    "${TL_COMPOSE[@]}" ps -q "$1" 2>/dev/null || true
}

# healthy | unhealthy | starting | running (no health check) | exited ...
tl_container_state() {
    docker inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}{{.State.Status}}{{end}}' "$1" 2>/dev/null || echo missing
}

# Wait until every given container is healthy (or, without a health check,
# has stayed running for 10 seconds). Fails on unhealthy, exit or timeout.
tl_wait_healthy() {
    local timeout="$1"
    shift
    local deadline=$((SECONDS + timeout)) id state all_ok
    local -A running_since=()

    while :; do
        all_ok=1
        for id in "$@"; do
            state="$(tl_container_state "$id")"
            case "$state" in
                healthy) ;;
                running)
                    running_since[$id]="${running_since[$id]:-$SECONDS}"
                    if (( SECONDS - running_since[$id] < 10 )); then all_ok=0; fi
                    ;;
                starting) all_ok=0 ;;
                *)
                    echo "Container ${id:0:12} is $state." >&2
                    docker logs --tail 30 "$id" >&2 2>&1 || true
                    return 1
                    ;;
            esac
        done

        if (( all_ok )); then
            return 0
        fi

        if (( SECONDS >= deadline )); then
            echo "Timed out after ${timeout}s waiting for: $*" >&2
            for id in "$@"; do
                docker logs --tail 30 "$id" >&2 2>&1 || true
            done
            return 1
        fi

        sleep 2
    done
}

# How long each service may take to become healthy.
tl_health_timeout() {
    case "$1" in
        # The outbox relay's first health check runs a minute after it starts.
        worker|worker-notifications|scheduler|outbox-relay) echo 240 ;;
        *) echo 120 ;;
    esac
}

# Replace one service's containers with the release in IMAGE_TAG, without a
# moment where none is serving (audit G-63):
#   1. start the new containers next to the old ones;
#   2. wait for their health checks; if they fail, remove them - the old
#      ones never stopped, so nothing changed for anybody;
#   3. give proxies time to notice the new address, then stop the old ones
#      gracefully (in-flight requests and jobs finish).
tl_roll_service() {
    local svc="$1"
    local old new count id
    mapfile -t old < <(tl_service_ids "$svc")
    count="${#old[@]}"

    if (( count == 0 )); then
        tl_log "$svc: not running, starting it"
        "${TL_COMPOSE[@]}" up -d --no-deps --no-build "$svc"
        mapfile -t new < <(tl_service_ids "$svc")
        tl_wait_healthy "$(tl_health_timeout "$svc")" "${new[@]}"
        return
    fi

    tl_log "$svc: starting $count new container(s) beside the old"
    "${TL_COMPOSE[@]}" up -d --no-deps --no-build --no-recreate --scale "$svc=$((count * 2))" "$svc"

    mapfile -t new < <(comm -13 <(printf '%s\n' "${old[@]}" | sort) <(tl_service_ids "$svc" | sort))
    if (( ${#new[@]} == 0 )); then
        tl_log "$svc: no new container was needed (already on this release)"
        return
    fi

    if ! tl_wait_healthy "$(tl_health_timeout "$svc")" "${new[@]}"; then
        tl_log "$svc: the new release is not healthy; removing it, the old one keeps serving"
        docker rm -f "${new[@]}" >/dev/null
        return 1
    fi

    # nginx re-reads Docker's DNS every 10 s, Caddy on every connection.
    case "$svc" in app|web|reverb|owner|fleet|admin) sleep 12 ;; esac

    tl_log "$svc: new release healthy, stopping the old container(s)"
    for id in "${old[@]}"; do
        docker stop "$id" >/dev/null
        docker rm "$id" >/dev/null
    done
}

# Services that must never run twice at once: stopped, then started.
tl_recreate_service() {
    local svc="$1" ids
    tl_log "$svc: replacing (runs once, not side by side)"
    "${TL_COMPOSE[@]}" up -d --no-deps --no-build --force-recreate "$svc"
    mapfile -t ids < <(tl_service_ids "$svc")
    tl_wait_healthy "$(tl_health_timeout "$svc")" "${ids[@]}"
}

# The stateless services, in the order a release replaces them: the PHP
# application first, then what calls it.
TL_ROLLING_SERVICES=(app web reverb owner fleet admin push-notifications worker worker-notifications push-results)
# The outbox relay publishes one at a time and the webhook sender reads the
# outbox in order, so each is replaced, not run side by side.
TL_SINGLETON_SERVICES=(scheduler outbox-relay partner-webhooks)
TL_INFRA_SERVICES=(postgres redis kafka)

# Every service (and every container of it) running and healthy, and the API
# answering "ready" from inside its own network.
tl_verify_release() {
    local svc id state failed=0
    for svc in "${TL_ROLLING_SERVICES[@]}" "${TL_SINGLETON_SERVICES[@]}" "${TL_INFRA_SERVICES[@]}" caddy; do
        mapfile -t ids < <(tl_service_ids "$svc")
        if (( ${#ids[@]} == 0 )); then
            echo "  $svc: not running" >&2
            failed=1
            continue
        fi
        for id in "${ids[@]}"; do
            state="$(tl_container_state "$id")"
            case "$state" in
                healthy|running) ;;
                *) echo "  $svc: $state" >&2; failed=1 ;;
            esac
        done
    done

    if ! "${TL_COMPOSE[@]}" exec -T web wget -qO- http://127.0.0.1:8080/api/v1/health/ready >/dev/null 2>&1; then
        echo "  the API does not answer ready (/api/v1/health/ready)" >&2
        failed=1
    fi

    return "$failed"
}

# Watch the release for a while after it went live: a release that starts
# fine and falls over a minute later is caught here too.
tl_watch_release() {
    local seconds="${1:-60}"
    local end=$((SECONDS + seconds))
    while (( SECONDS < end )); do
        if ! tl_verify_release; then
            return 1
        fi
        sleep 10
    done
}

# Recorded releases: current, previous, and a log of every change.
tl_current_release() { cat "$TL_STATE_DIR/current" 2>/dev/null || true; }
tl_previous_release() { cat "$TL_STATE_DIR/previous" 2>/dev/null || true; }

tl_record_release() {
    local tag="$1" note="$2" current
    mkdir -p "$TL_STATE_DIR"
    current="$(tl_current_release)"
    if [ -n "$current" ] && [ "$current" != "$tag" ]; then
        echo "$current" > "$TL_STATE_DIR/previous"
    fi
    echo "$tag" > "$TL_STATE_DIR/current"
    echo "$(date -u +%FT%TZ) $tag $note" >> "$TL_STATE_DIR/history"
}

# Releases written before this file existed (deploy/.release-current).
if [ ! -d "$TL_STATE_DIR" ] && [ "$TL_ENV" = "production" ] && [ -f "$TL_ROOT/deploy/.release-current" ]; then
    mkdir -p "$TL_STATE_DIR"
    cp "$TL_ROOT/deploy/.release-current" "$TL_STATE_DIR/current"
    [ -f "$TL_ROOT/deploy/.release-previous" ] && cp "$TL_ROOT/deploy/.release-previous" "$TL_STATE_DIR/previous"
fi
