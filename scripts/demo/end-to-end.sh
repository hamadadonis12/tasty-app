#!/usr/bin/env bash
#
# The whole TastyLife demo, end to end, with every participant doing its own
# part through its own interface.
#
# What makes this different from the suites it calls: the Customer integration
# tests drive a kitchen, a dispatcher and a driver through raw API calls,
# labelled BACKEND CONTROL because that is what they are. Here the kitchen is
# the Owner portal clicked in Chrome, dispatch is the Admin console clicked in
# Chrome, and the driver is the Driver app's own code. The only steps left to
# the harness are the ones no shipped client performs.
#
# Every step is written to a ledger that records *how* it was performed, and
# scripts/demo/report.mjs renders that into docs/demo/end-to-end-proof.md.
#
#   scripts/demo/end-to-end.sh [simulator-udid]
#
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
API_DIR="$ROOT/apps/api"
PORT="${PORT:-8210}"
OWNER_PORT="${OWNER_PORT:-3101}"
ADMIN_PORT="${ADMIN_PORT:-3102}"

export TASTYLIFE_API_URL="http://127.0.0.1:$PORT/api/v1"
export OWNER_URL="http://127.0.0.1:$OWNER_PORT"
export ADMIN_URL="http://127.0.0.1:$ADMIN_PORT"
export DEMO_PASSWORD="${DEMO_PASSWORD:-tastylife-demo-only}"
export LEDGER="${LEDGER:-$ROOT/docs/demo/.steps.jsonl}"
export SHOTS="${SHOTS:-$ROOT/docs/demo/screenshots}"

SIMULATOR="${1:-$(xcrun simctl list devices booted 2>/dev/null | grep -oE '\(([0-9A-F-]{36})\)' | head -1 | tr -d '()')}"

PIDS=()

cleanup() {
    for pid in "${PIDS[@]:-}"; do
        [[ -n "$pid" ]] && kill "$pid" 2>/dev/null || true
    done
}
trap cleanup EXIT

say() { printf '\n\033[1m==> %s\033[0m\n' "$1"; }

# ---------------------------------------------------------------- 1. backend
say "Seeding a fresh demo database"
cd "$API_DIR"
php artisan migrate:fresh --seed --seeder=DemoSeeder --quiet

say "Serving the API on $PORT with FFI enabled"
# `artisan serve` spawns a child php -S that does not inherit -d flags, and
# ffi.enable defaults to "preload" - which allows FFI under the CLI and blocks
# it under every web SAPI. So the H3 check would pass from a terminal while
# every dispatch request the served API handled returned 503.
php -d ffi.enable=1 -S "127.0.0.1:$PORT" -t "$API_DIR/public" "$API_DIR/public/index.php" \
    > /tmp/tastylife-e2e-api.log 2>&1 &
PIDS+=($!)

for _ in $(seq 1 60); do
    curl -fsS "http://127.0.0.1:$PORT/up" >/dev/null 2>&1 && break
    sleep 0.5
done

# The worker and the scheduler, as a deployment runs them. The worker is what
# turns "the kitchen marked it ready" into a driver being offered the order;
# the scheduler sweeps lapsed offers and retries orders nobody could take.
php -d ffi.enable=1 artisan queue:work --sleep=1 --tries=25 > /tmp/tastylife-e2e-worker.log 2>&1 &
PIDS+=($!)
php -d ffi.enable=1 artisan schedule:work > /tmp/tastylife-e2e-scheduler.log 2>&1 &
PIDS+=($!)

if ! curl -fsS "$TASTYLIFE_API_URL/health" | grep -q '"dispatch_available":true'; then
    echo "The served API cannot dispatch. H3 did not load in the serving process."
    curl -fsS "$TASTYLIFE_API_URL/health" || true
    exit 1
fi

# ----------------------------------------------------------------- 2. portals
say "Building and serving the Owner portal on $OWNER_PORT"
cd "$ROOT/apps/owner"
./node_modules/.bin/next build > /tmp/tastylife-e2e-owner-build.log 2>&1
./node_modules/.bin/next start --port "$OWNER_PORT" > /tmp/tastylife-e2e-owner.log 2>&1 &
PIDS+=($!)

say "Building and serving the Admin console on $ADMIN_PORT"
cd "$ROOT/apps/admin"
./node_modules/.bin/next build > /tmp/tastylife-e2e-admin-build.log 2>&1
./node_modules/.bin/next start --port "$ADMIN_PORT" > /tmp/tastylife-e2e-admin.log 2>&1 &
PIDS+=($!)

for url in "$OWNER_URL/login" "$ADMIN_URL/login"; do
    for _ in $(seq 1 60); do
        curl -fsS "$url" >/dev/null 2>&1 && break
        sleep 0.5
    done
done

: > "$LEDGER"

# ---------------------------------------------------------------- 3. customer
if [[ -z "$SIMULATOR" ]]; then
    echo "No booted iOS Simulator. Boot one, or pass its UDID as the first argument."
    exit 1
fi

say "Customer: placing an order by tapping, on simulator $SIMULATOR"
cd "$ROOT/apps/customer"
flutter test integration_test/customer_journey_test.dart \
    -d "$SIMULATOR" \
    --dart-define=API_BASE_URL="$TASTYLIFE_API_URL" \
    --dart-define=CUSTOMER_SHOW_SIMULATED_OTP=true \
    2>&1 | tee /tmp/tastylife-e2e-customer.log

# The reference the app actually created, read back from the API rather than
# scraped out of test output.
REFERENCE="$(node "$ROOT/scripts/demo/latest-order.mjs")"
ORDER_ID="$(grep -o 'ORDER_ID=[0-9a-f-]*' /tmp/tastylife-e2e-customer.log | tail -1 | cut -d= -f2)"
CUSTOMER_PHONE="$(grep -o 'CUSTOMER_PHONE=+[0-9]*' /tmp/tastylife-e2e-customer.log | tail -1 | cut -d= -f2)"
say "The customer's order is $REFERENCE"

# A session for the customer who placed it, through the shipped sign-in
# endpoints. The driver needs the handover code later, and the only honest
# source for it is the customer who holds it.
CUSTOMER_TOKEN="$(node "$ROOT/scripts/demo/customer-token.mjs" "$CUSTOMER_PHONE")"

node "$ROOT/scripts/demo/record-customer.mjs" "$REFERENCE" /tmp/tastylife-e2e-customer.log

# ----------------------------------------------------- 4. the driver's shift
# Before dispatch, not after. Dispatch chooses from drivers who are online with
# a fresh position *at the moment it runs*; by now the seeded positions are
# minutes old, because placing the order on a phone and preparing it in the
# portal takes minutes. A rider whose app comes online afterwards is not
# retroactively offered anything - which is also how a real shift works.
say "Driver: coming on shift, through the Driver app's own code"
cd "$ROOT/apps/driver"
flutter test test/integration/driver_goes_online_test.dart \
    --dart-define=API_BASE_URL="$TASTYLIFE_API_URL" \
    --dart-define=DEMO_PASSWORD="$DEMO_PASSWORD" \
    2>&1 | tee /tmp/tastylife-e2e-driver-online.log

node "$ROOT/scripts/demo/record-step.mjs" \
    "Driver" "app code" \
    "Came on shift: signed in, went online and reported a position" \
    "A driver with a stale position is skipped by dispatch, so this has to happen before the order goes out"

# ------------------------------------------------------- 5. owner, then admin
say "Owner and Admin: preparing and dispatching, clicked in Chrome"
node "$ROOT/scripts/demo/portals.mjs" prepare "$REFERENCE"

# ------------------------------------------------------------------ 6. driver
say "Driver: taking the offer to delivered, through the Driver app's own code"
cd "$ROOT/apps/driver"
flutter test test/integration/driver_backend_flow_test.dart \
    --dart-define=API_BASE_URL="$TASTYLIFE_API_URL" \
    --dart-define=DEMO_PASSWORD="$DEMO_PASSWORD" \
    --dart-define=CUSTOMER_TOKEN="$CUSTOMER_TOKEN" \
    --dart-define=CUSTOMER_ORDER_ID="$ORDER_ID" \
    2>&1 | tee /tmp/tastylife-e2e-driver.log

node "$ROOT/scripts/demo/record-driver.mjs" "$REFERENCE" /tmp/tastylife-e2e-driver.log

# ------------------------------------------------------- 7. everybody counts
say "Owner and Admin: counting what happened, clicked in Chrome"
node "$ROOT/scripts/demo/portals.mjs" report "$REFERENCE"

say "Writing the proof"
# An absolute path: by this point the script has cd'd into apps/driver, and a
# relative one quietly wrote the proof there.
PROOF_OUT="$ROOT/docs/demo/end-to-end-proof.md" node "$ROOT/scripts/demo/report.mjs" "$REFERENCE"

say "Done: docs/demo/end-to-end-proof.md"
