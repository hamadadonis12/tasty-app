#!/usr/bin/env bash
#
# deploy/release.sh and deploy/rollback.sh, run for real against a pretend
# Docker (tracker G-165). Until this, rollback was only ever tried in the
# manual drill; CI runners have no Docker daemon to spare for a whole stack.
#
# The real scripts run unchanged. Only `docker` (and `sleep`, so waits are
# instant) are replaced by small stand-ins on PATH that keep the containers
# in a folder: which service, which release, healthy or not. The checks:
#
#   1. a first release starts everything and is recorded;
#   2. a second release replaces every service and remembers the first;
#   3. a release whose API never becomes healthy is undone by itself: the
#      old containers kept serving the whole time and the bad ones are gone;
#   4. a plain rollback goes to the release before and is recorded;
#   5. a release that falls over after going live (while being watched) is
#      rolled back too, marked as failed, and a plain rollback afterwards
#      refuses rather than going "back" to it;
#   6. a rollback to a release whose images are gone changes nothing.
#
#   deploy/tests/rollback-test.sh        (bash, flock, openssl; no daemon)
set -euo pipefail

src="$(cd "$(dirname "$0")/.." && pwd)"
work="$(mktemp -d)"
trap '[ -n "${KEEP:-}" ] || rm -rf "$work"' EXIT

fail() { echo "FAIL: $*" >&2; exit 1; }

# The deploy folder as on a server, with owner-only settings.
mkdir -p "$work/root/deploy" "$work/bin" "$work/docker"
cp "$src/release.sh" "$src/rollback.sh" "$src/lib.sh" "$work/root/deploy/"
cat > "$work/root/deploy/.env" <<'EOF'
ADMIN_ALLOWED_IPS="10.8.0.0/16"
APP_DB_PASSWORD=test-value
MONITOR_DB_PASSWORD=test-value
GRAFANA_ADMIN_PASSWORD=test-value
EOF
chmod 600 "$work/root/deploy/.env"

# --- The pretend Docker ---------------------------------------------------
#
# $FAKE/containers/<id> holds "service tag"; $FAKE/images lists built
# release tags. A container is unhealthy when its service and release are
# listed in $FAKE/broken ("app r3"), or, for "late:" lines, once the release
# has gone live and is being watched ($FAKE/live-checks counts checks).
cat > "$work/bin/docker" <<'EOF'
#!/usr/bin/env bash
set -euo pipefail
FAKE="${FAKE_DOCKER:?}"
mkdir -p "$FAKE/containers"
touch "$FAKE/images" "$FAKE/broken" "$FAKE/log"
echo "docker $*" >> "$FAKE/log"

SERVICES=(app web reverb owner fleet admin push-notifications worker worker-notifications push-results scheduler outbox-relay partner-webhooks postgres redis kafka caddy)

new_id() { local n; n=$(( $(cat "$FAKE/next-id" 2>/dev/null || echo 0) + 1 )); echo "$n" > "$FAKE/next-id"; printf 'c%06d' "$n"; }
start() { local id; id="$(new_id)"; echo "$1 ${IMAGE_TAG:-none}" > "$FAKE/containers/$id"; }
ids_of() { local f; for f in "$FAKE"/containers/*; do [ -e "$f" ] || continue; [ "$(cut -d' ' -f1 "$f")" = "$1" ] && basename "$f"; done; return 0; }
count_of() { ids_of "$1" | wc -l; }

health() {
    local svc tag
    read -r svc tag < "$FAKE/containers/$1"
    if grep -qx "$svc $tag" "$FAKE/broken"; then echo unhealthy; return; fi
    if grep -qx "late:$svc $tag" "$FAKE/broken" && [ "$(cat "$FAKE/live-checks" 2>/dev/null || echo 0)" -gt 0 ]; then echo unhealthy; return; fi
    echo healthy
}

if [ "$1" = compose ]; then
    shift
    # Skip the project, files, env file and profiles.
    while [ $# -gt 0 ]; do
        case "$1" in -p|-f|--env-file|--profile) shift 2 ;; *) break ;; esac
    done
    cmd="$1"; shift
    case "$cmd" in
        build) echo "$IMAGE_TAG" >> "$FAKE/images" ;;
        pull) echo "$IMAGE_TAG" >> "$FAKE/images" ;;
        run) exit 0 ;;   # migrations
        ps) ids_of "${!#}" ;;
        exec)
            # The database, as release.sh asks it (G-71, G-68): encrypted
            # connections and change archiving already on, recovery off.
            if [ "$2" = postgres ]; then
                case "$*" in
                    *printenv*) echo false ;;
                    *) echo on ;;
                esac
                exit 0
            fi
            # The API's readiness check, from inside the web container.
            if [ "$2" = web ]; then
                n=$(( $(cat "$FAKE/live-checks" 2>/dev/null || echo 0) + 1 )); echo "$n" > "$FAKE/live-checks"
                for id in $(ids_of web) $(ids_of app); do [ "$(health "$id")" = healthy ] || exit 1; done
            fi
            exit 0 ;;
        up)
            scale="" recreate=0 norecreate=0 svcs=()
            while [ $# -gt 0 ]; do
                case "$1" in
                    --scale) scale="$2"; shift 2 ;;
                    --force-recreate) recreate=1; shift ;;
                    --no-recreate) norecreate=1; shift ;;
                    -*) shift ;;
                    *) svcs+=("$1"); shift ;;
                esac
            done
            [ ${#svcs[@]} -gt 0 ] || svcs=("${SERVICES[@]}")
            for svc in "${svcs[@]}"; do
                if [ -n "$scale" ]; then
                    want="${scale#*=}"
                    while [ "$(count_of "$svc")" -lt "$want" ]; do start "$svc"; done
                elif (( recreate )); then
                    for id in $(ids_of "$svc"); do rm -f "$FAKE/containers/$id"; done
                    start "$svc"
                elif (( norecreate )) && [ "$(count_of "$svc")" -gt 0 ]; then
                    :
                else
                    # Plain "up": a service on another release is replaced.
                    for id in $(ids_of "$svc"); do rm -f "$FAKE/containers/$id"; done
                    start "$svc"
                fi
            done ;;
        *) echo "fake docker compose: $cmd not handled" >&2; exit 2 ;;
    esac
    exit 0
fi

case "$1" in
    inspect)
        id="${!#}"
        [ -e "$FAKE/containers/$id" ] || { echo missing; exit 1; }
        case "$3" in
            *Health*) health "$id" ;;
            *.Image*) echo "img-$(cut -d' ' -f2 "$FAKE/containers/$id")" ;;
        esac ;;
    image)
        # docker image inspect [-f ...] <name>:<tag>
        name="${!#}"
        grep -qx "${name##*:}" "$FAKE/images" || exit 1
        echo "img-${name##*:}" ;;
    stop) ;;
    rm) shift; [ "${1:-}" = -f ] && shift; for id in "$@"; do rm -f "$FAKE/containers/$id"; done ;;
    logs) ;;
    images) while read -r t; do echo "tastylife-api:$t"; done < "$FAKE/images" ;;
    rmi) ;;
    *) echo "fake docker: $1 not handled" >&2; exit 2 ;;
esac
EOF
printf '#!/bin/sh\nexit 0\n' > "$work/bin/sleep"
chmod +x "$work/bin/docker" "$work/bin/sleep"

export PATH="$work/bin:$PATH" FAKE_DOCKER="$work/docker" RELEASE_WATCH_SECONDS=1
state="$work/root/deploy/.state/production"

release() { (cd "$work/root" && deploy/release.sh "$@") > "$work/out" 2>&1; }
rollback() { (cd "$work/root" && deploy/rollback.sh "$@") > "$work/out" 2>&1; }
serving() { # the releases one service's containers run, sorted
    local f
    for f in "$work/docker/containers"/*; do read -r s t < "$f"; [ "$s" = "$1" ] && echo "$t"; done | sort | tr '\n' ' ' | sed 's/ $//'
}
current() { cat "$state/current"; }
previous() { cat "$state/previous" 2>/dev/null || true; }
reset_watch() { rm -f "$work/docker/live-checks"; }

echo "==> 1. first release starts everything"
release r1 || fail "first release failed: $(cat "$work/out")"
[ "$(current)" = r1 ] || fail "r1 not recorded"
[ "$(serving app)" = r1 ] || fail "app is not on r1: $(serving app)"
[ "$(serving postgres)" = r1 ] || fail "postgres was not started"

echo "==> 2. a healthy release replaces every service and remembers the last"
reset_watch
release r2 || fail "second release failed: $(cat "$work/out")"
[ "$(current)" = r2 ] && [ "$(previous)" = r1 ] || fail "after r2: current $(current), previous $(previous)"
for svc in app web worker scheduler outbox-relay caddy; do
    [ "$(serving "$svc")" = r2 ] || fail "$svc is on '$(serving "$svc")', not r2"
done
[ "$(serving postgres)" = r1 ] || fail "a release restarted postgres"

echo "==> 3. a release whose API never becomes healthy is undone by itself"
reset_watch
echo "app r3" > "$work/docker/broken"
if release r3; then fail "a release with an unhealthy API reported success"; fi
grep -q "Rolling back to r2 automatically" "$work/out" || fail "no automatic rollback: $(cat "$work/out")"
grep -q "Release r2 is live again" "$work/out" || fail "the rollback did not finish: $(cat "$work/out")"
[ "$(current)" = r2 ] && [ "$(previous)" = r1 ] || fail "after the failed r3: current $(current), previous $(previous)"
# The old containers never stopped, the bad ones are gone, and nothing after
# the API was touched.
[ "$(serving app)" = r2 ] || fail "app should be on r2 only, is '$(serving app)'"
[ "$(serving web)" = r2 ] || fail "web is on '$(serving web)'"
: > "$work/docker/broken"

echo "==> 4. a plain rollback goes to the release before, and is recorded"
reset_watch
rollback || fail "rollback failed: $(cat "$work/out")"
[ "$(current)" = r1 ] && [ "$(previous)" = r2 ] || fail "after rollback: current $(current), previous $(previous)"
for svc in app web worker scheduler outbox-relay; do
    [ "$(serving "$svc")" = r1 ] || fail "$svc is on '$(serving "$svc")', not r1"
done
grep -q " r1 rollback$" "$state/history" || fail "the rollback is not in the history"

echo "==> 5. a release that falls over while being watched is rolled back and marked"
reset_watch
release r4 || fail "r4 failed: $(cat "$work/out")"
reset_watch
echo "late:app r5" > "$work/docker/broken"
if release r5; then fail "a release that fell over after going live reported success"; fi
grep -q "unhealthy after going live" "$work/out" || fail "the late failure was not the reason: $(cat "$work/out")"
[ "$(current)" = r4 ] && [ "$(serving app)" = r4 ] || fail "after the late failure: current $(current), app on '$(serving app)'"
grep -q " r5 marked-failed$" "$state/history" || fail "r5 not marked as failed in the history"
[ -z "$(previous)" ] || fail "'previous' points at $(previous): a plain rollback would go back to the failed r5"
: > "$work/docker/broken"
reset_watch
if rollback; then fail "a plain rollback with nothing safe to go back to succeeded"; fi
grep -q "No previous release recorded" "$work/out" || fail "no reason given: $(cat "$work/out")"

echo "==> 6. a rollback to a release whose images are gone changes nothing"
reset_watch
if rollback r0; then fail "rollback to an unknown release succeeded"; fi
grep -q "not on this server" "$work/out" || fail "no reason given: $(cat "$work/out")"
[ "$(current)" = r4 ] && [ "$(serving app)" = r4 ] || fail "a refused rollback changed the stack"

echo "rollback: automatic and manual rollbacks put the previous release back"
