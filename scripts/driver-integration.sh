#!/usr/bin/env bash
#
# The Driver app against a real, seeded backend.
#
# Seeds the demo database, serves the API, dispatches the waiting order and
# runs the Driver integration test against it. No fakes: this is the test that
# answers "does the Driver app actually work", which the unit tests cannot.
#
#   scripts/driver-integration.sh
#
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
API="$ROOT/apps/api"
DRIVER="$ROOT/apps/driver"
PORT="${PORT:-8123}"
BASE_URL="http://127.0.0.1:$PORT/api/v1"

cleanup() {
    if [[ -n "${SERVER_PID:-}" ]] && kill -0 "$SERVER_PID" 2>/dev/null; then
        kill "$SERVER_PID" 2>/dev/null || true
        wait "$SERVER_PID" 2>/dev/null || true
    fi
}
trap cleanup EXIT

cd "$API"

# ffi.enable defaults to "preload", which permits FFI under the CLI and blocks
# it under every web SAPI - so the API would serve 503 to every dispatch
# request while this same check passes from the command line.
echo "==> Checking dispatch readiness"
php -d ffi.enable=1 artisan dispatch:check

echo "==> Seeding the demo database"
php artisan demo:seed --fresh

echo "==> Starting the API on port $PORT"
# The built-in server directly rather than `artisan serve`: that spawns a child
# php -S which does not inherit -d flags, and the FFI setting has to be on the
# process that actually serves.
php -d ffi.enable=1 -S "127.0.0.1:$PORT" -t "$API/public" "$API/public/index.php" \
    > /tmp/tastylife-driver-integration.log 2>&1 &
SERVER_PID=$!

for _ in $(seq 1 60); do
    if curl -fsS "http://127.0.0.1:$PORT/up" > /dev/null 2>&1; then
        break
    fi
    sleep 0.5
done

if ! curl -fsS "http://127.0.0.1:$PORT/up" > /dev/null 2>&1; then
    echo "The API did not come up. Last lines of its log:"
    tail -20 /tmp/tastylife-driver-integration.log
    exit 1
fi

# The API must be able to dispatch, not merely answer. A 200 from /up says
# nothing about whether H3 loaded in the serving process.
echo "==> Confirming the served API can dispatch"
if ! curl -fsS "$BASE_URL/health" | grep -q '"dispatch_available":true'; then
    echo "The served API reports dispatch unavailable:"
    curl -fsS "$BASE_URL/health" || true
    exit 1
fi

echo "==> Dispatching TL-DEMO01"
php artisan demo:dispatch TL-DEMO01

echo "==> Running the Driver integration test"
cd "$DRIVER"
flutter test test/integration/driver_backend_flow_test.dart \
    --dart-define=API_BASE_URL="$BASE_URL" \
    --dart-define=DEMO_PASSWORD="${DEMO_PASSWORD:-tastylife-demo-only}"
