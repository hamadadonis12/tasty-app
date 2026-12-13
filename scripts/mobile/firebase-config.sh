#!/usr/bin/env bash
# Puts the Firebase settings of one environment where the apps' builds read
# them, and checks them. Usage:
#
#   scripts/mobile/firebase-config.sh production|staging [customer|driver|all]
#   scripts/mobile/firebase-config.sh --check production|staging [customer|driver|all]
#
# The files live in apps/firebase/<environment>/ (committed: Firebase app
# keys are public by design and limited to TastyLife's app ids). The copies
# made here are git-ignored, so switching environment never shows as a change.
#
# Push notifications need these files (staging QA P13, S8): the staging builds
# had none, so the app never asked to send notifications. This script stops
# with a plain reason when a file is missing, belongs to the other
# environment, or lacks the app; --check only looks at the copies already in
# place, for a build script to run before building. The Android release build
# also stops without them (android/app/build.gradle.kts).
set -euo pipefail

CHECK_ONLY=false
if [ "${1:-}" = "--check" ]; then
  CHECK_ONLY=true
  shift
fi
ENVIRONMENT="${1:-}"
APPS="${2:-all}"
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
SRC="$ROOT/apps/firebase/$ENVIRONMENT"

case "$ENVIRONMENT" in
  staging) PROJECT=tastylife-staging ;;
  production) PROJECT=tastylife-prod ;;
  *)
    echo "Usage: $0 [--check] production|staging [customer|driver|all]" >&2
    exit 2
    ;;
esac
if [ "$APPS" != all ] && [ "$APPS" != customer ] && [ "$APPS" != driver ]; then
  echo "Usage: $0 [--check] production|staging [customer|driver|all]" >&2
  exit 2
fi

fail() {
  echo "Firebase ($ENVIRONMENT): $*" >&2
  echo "Push notifications would not work in this build. See docs/ops/firebase.md." >&2
  exit 1
}

# The Android package and iPhone bundle id each app is registered with.
android_package() { [ "$1" = customer ] && echo com.tastylife.customer || echo com.tastylife.driver; }
ios_bundle() { [ "$1" = customer ] && echo com.hagobsarkissian.tastylife || echo com.tastylife.driver; }

# A google-services.json for this environment's project, with the app in it.
check_android() {
  local file="$1" app="$2"
  [ -f "$file" ] || fail "$file is missing."
  grep -q "\"project_id\": *\"$PROJECT\"" "$file" ||
    fail "$file is not for the $ENVIRONMENT project ($PROJECT)."
  grep -q "\"package_name\": *\"$(android_package "$app")\"" "$file" ||
    fail "$file has no Android app $(android_package "$app")."
}

# A GoogleService-Info.plist for this environment's project and app.
check_ios() {
  local file="$1" app="$2"
  [ -f "$file" ] || fail "$file is missing."
  tr -d '\n\t ' <"$file" | grep -q "<key>PROJECT_ID</key><string>$PROJECT</string>" ||
    fail "$file is not for the $ENVIRONMENT project ($PROJECT)."
  tr -d '\n\t ' <"$file" | grep -q "<key>BUNDLE_ID</key><string>$(ios_bundle "$app")</string>" ||
    fail "$file is not for the iPhone app $(ios_bundle "$app")."
}

for APP in customer driver; do
  if [ "$APPS" != all ] && [ "$APPS" != "$APP" ]; then continue; fi
  ANDROID="$ROOT/apps/$APP/android/app/google-services.json"
  IOS="$ROOT/apps/$APP/ios/Runner/GoogleService-Info.plist"

  if [ "$CHECK_ONLY" = false ]; then
    check_android "$SRC/google-services.json" "$APP"
    cp "$SRC/google-services.json" "$ANDROID"
    if [ -d "$ROOT/apps/$APP/ios/Runner" ]; then
      check_ios "$SRC/$APP-ios/GoogleService-Info.plist" "$APP"
      cp "$SRC/$APP-ios/GoogleService-Info.plist" "$IOS"
    fi
  fi

  check_android "$ANDROID" "$APP"
  if [ -d "$ROOT/apps/$APP/ios/Runner" ]; then
    check_ios "$IOS" "$APP"
  fi
  echo "$APP: Firebase set to $ENVIRONMENT ($PROJECT)"
done
