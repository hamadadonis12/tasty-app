#!/usr/bin/env bash
# Puts the Firebase settings of one environment where the apps' builds read
# them. Usage: scripts/mobile/firebase-config.sh production|staging [customer|driver|all]
#
# The files live in apps/firebase/<environment>/ (committed: Firebase app
# keys are public by design and limited to TastyLife's app ids). The copies
# made here are git-ignored, so switching environment never shows as a change.
set -euo pipefail
ENVIRONMENT="${1:-}"
APPS="${2:-all}"
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
SRC="$ROOT/apps/firebase/$ENVIRONMENT"
if [ "$ENVIRONMENT" != production ] && [ "$ENVIRONMENT" != staging ]; then
  echo "Usage: $0 production|staging [customer|driver|all]" >&2
  exit 2
fi
for APP in customer driver; do
  if [ "$APPS" != all ] && [ "$APPS" != "$APP" ]; then continue; fi
  cp "$SRC/google-services.json" "$ROOT/apps/$APP/android/app/google-services.json"
  if [ -d "$ROOT/apps/$APP/ios/Runner" ]; then
    cp "$SRC/$APP-ios/GoogleService-Info.plist" "$ROOT/apps/$APP/ios/Runner/GoogleService-Info.plist"
  fi
  echo "$APP: Firebase set to $ENVIRONMENT"
done
