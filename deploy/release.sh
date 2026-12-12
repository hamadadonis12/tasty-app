#!/usr/bin/env bash
#
# Deploy a named release without downtime, and undo it by itself if it turns
# out unhealthy (audits NF-065, NF-072, G-63).
#
#   deploy/release.sh <name>     e.g. deploy/release.sh 2026-12-02-pr4
#   deploy/release.sh            on a git checkout: the commit id is the name
#   TASTYLIFE_ENV=staging deploy/release.sh <name>     the staging stack
#
# What happens, in order (docs/ops/deploys.md):
#   1. The images for the release are built here, or pulled from the
#      registry when IMAGE_PREFIX is set (audit G-94).
#   2. PostgreSQL, Redis and Kafka are started if they are not running. They
#      are never restarted by a release.
#   3. Migrations run with the NEW code while the OLD code is still serving.
#      This is why every migration must be backward compatible (the
#      expand/contract rules in docs/ops/deploys.md). A failed migration
#      stops the release here; nothing else has changed.
#   4. Each stateless service is replaced one at a time: the new container
#      starts beside the old one, must pass its health check, and only then
#      is the old one stopped gracefully. A service whose new container is
#      not healthy keeps its old one, and the release stops.
#   5. The scheduler (which must never run twice) is replaced last.
#   6. The whole stack is watched for a minute. If anything is unhealthy -
#      in step 4 or here - the previous release is put back the same way,
#      automatically.
#
# Every image is tagged with the release name, so `docker images` and the
# API's /health "version" say exactly which code is live.
set -euo pipefail

# shellcheck source=deploy/lib.sh
source "$(dirname "$0")/lib.sh"
cd "$TL_ROOT"

if [ -n "${1:-}" ]; then
    tag="$1"
elif [ -d .git ]; then
    if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
        tl_die "There are uncommitted changes. Commit or stash them first: they could not be identified or rolled back to."
    fi
    tag="$(git rev-parse --short=12 HEAD)"
else
    tl_die "Name this release: deploy/release.sh <name> (for example the date and PR number)."
fi

if ! [[ "$tag" =~ ^[A-Za-z0-9._-]{1,64}$ ]]; then
    tl_die "Release names use letters, digits, dot, dash and underscore only."
fi

# One release at a time on this server.
mkdir -p "$TL_STATE_DIR"
exec 9>"$TL_STATE_DIR/lock"
flock -n 9 || tl_die "Another release or rollback is running."

tl_resolve_env_file
tl_compose_init

# --- Settings checks ---------------------------------------------------------

# Provider key files (Firebase service account) live here, outside git, and are
# mounted read-only into the push service (docs/ops/secrets.md).
mkdir -p deploy/secrets && chmod 700 deploy/secrets
find deploy/secrets -type f ! -perm 600 -exec chmod 600 {} +

# The admin console should only open from known addresses (audit NF-140).
# Production refuses to release without a decision (security review M1): set
# the office/VPN ranges, or "0.0.0.0/0 ::/0" to open it on purpose.
if [ -z "$(tl_setting ADMIN_ALLOWED_IPS)" ]; then
    if [ "$TL_ENV" = production ]; then
        echo "ADMIN_ALLOWED_IPS is not set. Set the addresses allowed to open the admin console" >&2
        echo "(e.g. \"41.243.12.0/24 10.8.0.0/16\"), or \"0.0.0.0/0 ::/0\" to leave it open on purpose." >&2
        exit 1
    fi
    echo "WARNING: ADMIN_ALLOWED_IPS is not set - the admin console is open to the whole internet."
elif [[ " $(tl_setting ADMIN_ALLOWED_IPS) " == *" 0.0.0.0/0 "* ]]; then
    echo "WARNING: ADMIN_ALLOWED_IPS lets every address open the admin console."
fi

# Generated once and kept in the plain settings file, so nobody has to
# remember them: the app's limited database account (audits G-70, N-02),
# the monitoring accounts and the key of the phone number fingerprints
# (G-71: lose it and nobody can be found by phone - it is in every backup
# of the settings, and must stay with them). With SOPS, add them to the encrypted file instead.
for generated in APP_DB_PASSWORD MONITOR_DB_PASSWORD GRAFANA_ADMIN_PASSWORD BLIND_INDEX_KEY; do
    if [ -z "$(tl_setting "$generated")" ]; then
        if [ "$TL_ENV_FILE" = "$TL_ENV_BASE" ]; then
            echo "$generated=$(openssl rand -hex 24)" >> "$TL_ENV_BASE"
            echo "Created $generated in $TL_ENV_BASE."
        else
            tl_die "$generated is missing from the encrypted settings. Add it: sops $TL_ENV_BASE.sops"
        fi
    fi
done

# The admin VPN's own key (docs/ops/admin-vpn.md), made once like the
# passwords above. Any 32 random bytes are a valid WireGuard private key.
if tl_profile_enabled vpn && [ -z "$(tl_setting WG_SERVER_PRIVATE_KEY)" ]; then
    if [ "$TL_ENV_FILE" = "$TL_ENV_BASE" ]; then
        echo "WG_SERVER_PRIVATE_KEY=$(openssl rand -base64 32)" >> "$TL_ENV_BASE"
        echo "Created WG_SERVER_PRIVATE_KEY in $TL_ENV_BASE."
    else
        tl_die "The VPN is on but WG_SERVER_PRIVATE_KEY is missing from the encrypted settings. Add one (openssl rand -base64 32): sops $TL_ENV_BASE.sops"
    fi
fi

# The call relay's shared secret (docs/ops/in-app-calls.md), made once.
if tl_profile_enabled calls; then
    [ -n "$(tl_setting TURN_HOST)" ] || tl_die "The call relay is on (COMPOSE_PROFILES has calls) but TURN_HOST is empty: set the name phones reach it by."
    if [ -z "$(tl_setting TURN_SECRET)" ]; then
        if [ "$TL_ENV_FILE" = "$TL_ENV_BASE" ]; then
            echo "TURN_SECRET=$(openssl rand -hex 32)" >> "$TL_ENV_BASE"
            echo "Created TURN_SECRET in $TL_ENV_BASE."
        else
            tl_die "The call relay is on but TURN_SECRET is missing from the encrypted settings. Add one (openssl rand -hex 32): sops $TL_ENV_BASE.sops"
        fi
    fi
    # TURN over TLS needs its certificate; without it the relay would not
    # start at all, so stop here and say what is missing.
    turn_tls_port="$(tl_setting TURN_TLS_PORT)"
    if [ -n "$turn_tls_port" ] && [ "$turn_tls_port" != "0" ]; then
        turn_tls_dir="$(tl_setting TURN_TLS_DIR)"
        turn_tls_dir="${turn_tls_dir:-./turn-tls}"
        case "$turn_tls_dir" in /*) ;; *) turn_tls_dir="$TL_ROOT/deploy/${turn_tls_dir#./}" ;; esac
        for file in fullchain.pem privkey.pem; do
            [ -r "$turn_tls_dir/$file" ] || tl_die "TURN_TLS_PORT is $turn_tls_port but $turn_tls_dir/$file is missing: put the certificate for $(tl_setting TURN_HOST) there, or set TURN_TLS_PORT=0 (docs/ops/in-app-calls.md)."
        done
    fi
fi

if tl_profile_enabled monitoring && [ -z "$(tl_setting METRICS_TOKEN)" ]; then
    tl_die "Monitoring is on (COMPOSE_PROFILES) but METRICS_TOKEN is empty; Prometheus could not read the API's metrics."
fi

previous="$(tl_current_release)"
export IMAGE_TAG="$tag"

# --- 1. Images -----------------------------------------------------------------

if [ -n "$(tl_setting IMAGE_PREFIX)" ]; then
    tl_log "Pulling release $tag from $(tl_setting IMAGE_PREFIX)"
    "${TL_COMPOSE[@]}" pull --quiet migrate app web owner admin push-notifications caddy postgres
    # The admin VPN's image is always built here (docs/ops/admin-vpn.md).
    if tl_profile_enabled vpn; then
        "${TL_COMPOSE[@]}" build vpn
    fi
else
    tl_log "Building release $tag"
    "${TL_COMPOSE[@]}" build
fi

# Put the previous release back the same careful way.
auto_rollback() {
    local why="$1"
    echo
    echo "RELEASE $tag FAILED: $why"
    if [ -z "$previous" ] || [ "$previous" = "$tag" ]; then
        echo "No earlier release is recorded to go back to. Fix forward, or run deploy/rollback.sh <name>."
        exit 1
    fi
    echo "Rolling back to $previous automatically."
    if ROLLBACK_REASON="automatic: $why" "$TL_ROOT/deploy/rollback.sh" --locked "$previous"; then
        echo "Release $previous is live again. Release $tag is NOT live; its images are kept for investigation."
    else
        echo "The automatic rollback did not complete either. See docs/ops/incident-response.md (deploy failures)."
    fi
    exit 1
}

# --- 2. Databases and Kafka: started if absent, never restarted ---------------

tl_log "Making sure PostgreSQL, Redis and Kafka are up"
"${TL_COMPOSE[@]}" up -d --no-recreate --no-build "${TL_INFRA_SERVICES[@]}"
for svc in "${TL_INFRA_SERVICES[@]}"; do
    mapfile -t ids < <(tl_service_ids "$svc")
    tl_wait_healthy 180 "${ids[@]}" || tl_die "$svc is not healthy; nothing was changed."
done

# PostgreSQL is never restarted by a release - except once, to take up
# encrypted connections and WAL archiving (trackers G-71, G-68), which only
# a restart can switch on, and when point-in-time recovery is switched on or
# off (its settings reach the database container only when it starts). The API's DB_SSLMODE=require needs it. About ten
# seconds of failed requests; the release says so.
pg_setting() {
    "${TL_COMPOSE[@]}" exec -T postgres psql -U tastylife -d tastylife -Atc "show $1" 2>/dev/null | tr -d '[:space:]'
}
pitr_wanted="$(tl_setting PITR_ENABLED)"
pitr_running="$("${TL_COMPOSE[@]}" exec -T postgres printenv PITR_ENABLED 2>/dev/null | tr -d '[:space:]' || true)"
if [ "$(pg_setting ssl)" != "on" ] || [ "$(pg_setting archive_mode)" != "on" ] || [ "${pitr_wanted:-false}" != "${pitr_running:-false}" ]; then
    tl_log "PostgreSQL: one restart to take up encrypted connections, WAL archiving or a change of PITR_ENABLED"
    "${TL_COMPOSE[@]}" up -d --no-build --force-recreate --no-deps postgres
    mapfile -t ids < <(tl_service_ids postgres)
    tl_wait_healthy 180 "${ids[@]}" || tl_die "postgres did not come back after the restart. See docs/ops/incident-response.md."
    [ "$(pg_setting ssl)" = "on" ] || tl_die "postgres restarted without encrypted connections; the API could not connect. Nothing else was changed."
fi

# --- 3. Migrations, with the new code, while the old code serves --------------

tl_log "Running migrations for $tag (the current release keeps serving)"
if ! "${TL_COMPOSE[@]}" run --rm --no-deps migrate; then
    tl_die "Migrations failed. The running release was not touched. Fix the migration and release again."
fi

# Staging only: demo accounts and orders (audit G-62).
if [ "$TL_ENV" = "staging" ]; then
    tl_log "Seeding staging demo data"
    "${TL_COMPOSE[@]}" run --rm --no-deps demo-seed || echo "WARNING: the demo data could not be seeded; the release continues."
fi

if tl_profile_enabled monitoring; then
    tl_log "Monitoring database account"
    "$TL_ROOT/deploy/monitoring/postgres-monitor-role.sh"
fi

# --- 4. Stateless services, one at a time --------------------------------------

first_release=0
if [ -z "$(tl_service_ids app)" ]; then
    first_release=1
fi

if (( first_release )); then
    tl_log "First start on this server: starting everything"
    "${TL_COMPOSE[@]}" up -d --no-build --remove-orphans
else
    for svc in "${TL_ROLLING_SERVICES[@]}"; do
        tl_roll_service "$svc" || auto_rollback "$svc did not become healthy"
    done

    # --- 5. Services that run once ----------------------------------------
    for svc in "${TL_SINGLETON_SERVICES[@]}"; do
        tl_recreate_service "$svc" || auto_rollback "$svc did not become healthy"
    done

    # Caddy: a configuration change is reloaded in place (no dropped
    # connections); a new Caddy image means a restart of a second or two.
    caddy_id="$(tl_service_ids caddy | head -1)"
    new_caddy_image="$(docker image inspect -f '{{.Id}}' "$(tl_setting IMAGE_PREFIX)tastylife-caddy:$tag" 2>/dev/null || true)"
    if [ -n "$caddy_id" ] && [ "$(docker inspect -f '{{.Image}}' "$caddy_id")" = "$new_caddy_image" ]; then
        tl_log "caddy: reloading its configuration"
        "${TL_COMPOSE[@]}" exec -T caddy caddy reload --config /etc/caddy/Caddyfile --adapter caddyfile
    else
        tl_log "caddy: new image, restarting"
        "${TL_COMPOSE[@]}" up -d --no-deps --no-build caddy
    fi

    # Monitoring is not on the customers' path: replaced plainly.
    if tl_profile_enabled monitoring; then
        "${TL_COMPOSE[@]}" up -d --no-build --remove-orphans prometheus alertmanager grafana node-exporter \
            postgres-exporter redis-exporter kafka-exporter loki alloy
    fi
fi

# The admin VPN: started if it is not running. Not restarted by a release
# unless its own files changed, so connected administrators stay connected
# (docs/ops/admin-vpn.md).
if tl_profile_enabled vpn; then
    tl_log "vpn: making sure the admin VPN runs"
    "${TL_COMPOSE[@]}" up -d --no-deps --no-build vpn || echo "WARNING: the admin VPN did not start: deploy/tl logs vpn. The release continues."
fi

# The call relay: started if it is not running, and restarted when its
# settings changed. Calls already relayed reconnect on their own.
if tl_profile_enabled calls; then
    tl_log "coturn: making sure the call relay runs"
    "${TL_COMPOSE[@]}" up -d --no-deps --no-build coturn || echo "WARNING: the call relay did not start: deploy/tl logs coturn. Calls between phones on mobile data may not connect. The release continues."
fi

tl_record_release "$tag" "release${ROLLBACK_REASON:+ }${ROLLBACK_REASON:-}"

# --- 6. Watch it -----------------------------------------------------------------

tl_log "Release $tag is live; watching it for ${RELEASE_WATCH_SECONDS:-60} seconds"
if ! tl_watch_release "${RELEASE_WATCH_SECONDS:-60}"; then
    auto_rollback "unhealthy after going live"
fi

# Images older than the last five releases go, so the disk does not fill.
mapfile -t keep < <(tail -n 5 "$TL_STATE_DIR/history" | awk '{print $2}' | sort -u)
for repo in tastylife-api tastylife-api-web tastylife-push tastylife-restaurant-portal tastylife-admin tastylife-caddy tastylife-postgres; do
    # A repository with no image left must not fail a release that is
    # already live (set -o pipefail would turn grep's "nothing found" into
    # an exit code; found by deploy/tests/rollback-test.sh, G-165).
    { docker images --format '{{.Repository}}:{{.Tag}}' | grep -E "(^|/)$repo:" || true; } | while read -r image; do
        image_tag="${image##*:}"
        if ! printf '%s\n' "${keep[@]}" "$tag" "prod" | grep -qxF "$image_tag"; then
            docker rmi "$image" >/dev/null 2>&1 || true
        fi
    done
done

echo "Release $tag is live and healthy. Roll back with: deploy/rollback.sh"
