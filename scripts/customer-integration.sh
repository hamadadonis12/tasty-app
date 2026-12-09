#!/usr/bin/env bash
#
# The Customer app's journey on an Android emulator, against a real, seeded
# API (audit NF-100). The customer twin of scripts/driver-integration.sh.
#
# Seeds the demo database, serves the API on every interface (the emulator
# reaches the host as 10.0.2.2), and runs integration_test/customer_journey_test.dart
# on the running emulator. The debug build may use plain HTTP to 10.0.2.2
# only (android/app/src/debug/res/xml/network_security_config.xml).
#
#   scripts/customer-integration.sh                 (an emulator must be running)
#   DEVICE=emulator-5554 PORT=8000 scripts/customer-integration.sh
#
# In CI this runs inside reactivecircus/android-emulator-runner
# (.github/workflows/customer-journey.yml).
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
API="$ROOT/apps/api"
CUSTOMER="$ROOT/apps/customer"
PORT="${PORT:-8000}"
DEVICE="${DEVICE:-emulator-5554}"
LOG="${LOG:-/tmp/tastylife-customer-integration.log}"

cleanup() {
    if [[ -n "${SERVER_PID:-}" ]] && kill -0 "$SERVER_PID" 2>/dev/null; then
        kill "$SERVER_PID" 2>/dev/null || true
        wait "$SERVER_PID" 2>/dev/null || true
    fi
}
trap cleanup EXIT

cd "$API"

echo "==> Checking dispatch readiness"
php -d ffi.enable=1 artisan dispatch:check

echo "==> Seeding the demo database"
php artisan demo:seed --fresh

echo "==> Starting the API on 0.0.0.0:$PORT"
php -d ffi.enable=1 -S "0.0.0.0:$PORT" -t "$API/public" "$API/public/index.php" > "$LOG" 2>&1 &
SERVER_PID=$!

for _ in $(seq 1 60); do
    curl -fsS "http://127.0.0.1:$PORT/up" > /dev/null 2>&1 && break
    sleep 0.5
done
curl -fsS "http://127.0.0.1:$PORT/api/v1/health" | grep -q '"dispatch_available":true' || {
    echo "The served API is not ready:"
    curl -sS "http://127.0.0.1:$PORT/api/v1/health" || true
    tail -20 "$LOG"
    exit 1
}

echo "==> Waiting for the emulator to finish booting"
adb -s "$DEVICE" wait-for-device
for _ in $(seq 1 120); do
    [[ "$(adb -s "$DEVICE" shell getprop sys.boot_completed 2>/dev/null | tr -d '\r')" == "1" ]] && break
    sleep 2
done
# Animations off: fewer timing surprises in a widget-driven test.
adb -s "$DEVICE" shell settings put global window_animation_scale 0 || true
adb -s "$DEVICE" shell settings put global transition_animation_scale 0 || true
adb -s "$DEVICE" shell settings put global animator_duration_scale 0 || true

echo "==> Running the customer journey on $DEVICE"
cd "$CUSTOMER"
flutter test integration_test/customer_journey_test.dart \
    -d "$DEVICE" \
    --dart-define=API_BASE_URL="http://10.0.2.2:$PORT/api/v1" \
    --dart-define=CUSTOMER_SHOW_SIMULATED_OTP=true \
    --dart-define=JOURNEY_SCREENSHOTS=false
