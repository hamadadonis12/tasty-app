#!/usr/bin/env bash
#
# Go back to an earlier release, with the same health-gated rolling
# replacement as a release (audits NF-065, G-63).
#
#   deploy/rollback.sh            the release before this one
#   deploy/rollback.sh <name>     a named earlier release
#   TASTYLIFE_ENV=staging deploy/rollback.sh
#
# deploy/release.sh calls this by itself when a release turns out unhealthy.
#
# Only the code goes back. Database changes stay: this is why migrations must
# be backward compatible (expand/contract, docs/ops/deploys.md) - the old code
# keeps working on the new schema. Migrations that would delete data refuse to
# roll back on their own (audit NF-049).
set -euo pipefail

# shellcheck source=deploy/lib.sh
source "$(dirname "$0")/lib.sh"
cd "$TL_ROOT"

locked=0
if [ "${1:-}" = "--locked" ]; then
    # Called by release.sh, which already holds the lock.
    locked=1
    shift
fi

target="${1:-$(tl_previous_release)}"

if [ -z "$target" ]; then
    echo "No previous release recorded. Name one: deploy/rollback.sh <name>" >&2
    docker images --format '{{.Repository}}:{{.Tag}}' | grep -E '(^|/)tastylife-api:' >&2 || true
    exit 1
fi

if (( ! locked )); then
    mkdir -p "$TL_STATE_DIR"
    exec 9>"$TL_STATE_DIR/lock"
    flock -n 9 || tl_die "Another release or rollback is running."
fi

tl_compose_init
prefix="$(tl_setting IMAGE_PREFIX)"
export IMAGE_TAG="$target"

if ! docker image inspect "${prefix}tastylife-api:$target" > /dev/null 2>&1; then
    if [ -n "$prefix" ]; then
        tl_log "Pulling release $target"
        "${TL_COMPOSE[@]}" pull --quiet migrate app web owner fleet admin push-notifications caddy \
            || tl_die "Release $target is neither on this server nor in the registry."
    else
        tl_die "Release $target is not on this server (no image tastylife-api:$target)."
    fi
fi

tl_log "Rolling back to $target"
failed=0
for svc in "${TL_ROLLING_SERVICES[@]}"; do
    tl_roll_service "$svc" || { failed=1; echo "WARNING: $svc did not come back healthy on $target." >&2; }
done
for svc in "${TL_SINGLETON_SERVICES[@]}"; do
    tl_recreate_service "$svc" || { failed=1; echo "WARNING: $svc did not come back healthy on $target." >&2; }
done
"${TL_COMPOSE[@]}" up -d --no-deps --no-build caddy

bad="$(tl_current_release)"
tl_record_release "$target" "rollback${ROLLBACK_REASON:+: }${ROLLBACK_REASON:-}"

# After an automatic rollback the failed release must not become the one a
# plain `deploy/rollback.sh` goes "back" to.
if [[ "${ROLLBACK_REASON:-}" == automatic* ]] && [ "$bad" != "$target" ]; then
    rm -f "$TL_STATE_DIR/previous"
    echo "$(date -u +%FT%TZ) $bad marked-failed" >> "$TL_STATE_DIR/history"
fi

if (( failed )) || ! tl_verify_release; then
    echo "Release $target is running but not everything is healthy. Check: deploy/tl ps" >&2
    exit 1
fi

echo "Release $target is live."
