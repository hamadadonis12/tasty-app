#!/usr/bin/env bash
# Builds a signed release APK of one app, for testers or a store, the same
# way every time (staging report P1, P7, P8).
#
#   scripts/mobile/build-android.sh customer|driver [--version 1.2.0] [--config FILE] [--bundle]
#
# - Signed with the TastyLife upload key, from apps/<app>/android/key.properties
#   or the TASTYLIFE_ANDROID_* settings (docs/ops/mobile-release.md). Without
#   it the script stops: it never makes a debug-signed build.
# - A new build number every time: minutes since 1 January 2026 (UTC), so a
#   later build always installs over an earlier one. CI uses the same rule.
# - A new version name every time unless --version is given: the major and
#   minor from pubspec.yaml, then the number of commits (1.0.2841), so two
#   builds of different code never both say "1.1.0".
# - --config: the --dart-define file (default apps/<app>/config/staging.json
#   when it exists).
# - Checks the result: not signed with a debug key, and every CPU folder
#   holds Flutter's own libflutter.so and libapp.so.
set -euo pipefail

APP="${1:-}"
shift || true
VERSION=""
CONFIG=""
BUNDLE=false
while [ $# -gt 0 ]; do
  case "$1" in
    --version) VERSION="${2:-}"; shift 2 ;;
    --config) CONFIG="${2:-}"; shift 2 ;;
    --bundle) BUNDLE=true; shift ;;
    *) echo "Unknown option: $1" >&2; exit 2 ;;
  esac
done

if [ "$APP" != customer ] && [ "$APP" != driver ]; then
  echo "Usage: $0 customer|driver [--version 1.2.0] [--config FILE] [--bundle]" >&2
  exit 2
fi

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
DIR="$ROOT/apps/$APP"

# The upload key: one key for both apps, never committed.
if [ ! -f "$DIR/android/key.properties" ] && [ -z "${TASTYLIFE_ANDROID_KEYSTORE:-}" ]; then
  echo "No upload key: create apps/$APP/android/key.properties or set TASTYLIFE_ANDROID_KEYSTORE," >&2
  echo "TASTYLIFE_ANDROID_KEYSTORE_PASSWORD, TASTYLIFE_ANDROID_KEY_ALIAS and TASTYLIFE_ANDROID_KEY_PASSWORD." >&2
  echo "See docs/ops/mobile-release.md. A debug-signed build is never made." >&2
  exit 1
fi

# Build number: minutes since 2026-01-01T00:00:00Z. Rises with every build;
# fits Android's limit (2 100 000 000) for thousands of years.
BUILD_NUMBER=$(( ($(date -u +%s) - 1767225600) / 60 ))

if [ -z "$VERSION" ]; then
  BASE="$(sed -n 's/^version:[[:space:]]*\([0-9]*\.[0-9]*\)\..*/\1/p' "$DIR/pubspec.yaml" | head -n1)"
  COMMITS="$(git -C "$ROOT" rev-list --count HEAD)"
  VERSION="${BASE:-1.0}.${COMMITS}"
fi
if ! [[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
  echo "The version '$VERSION' is not of the form 1.2.3." >&2
  exit 2
fi

if [ -z "$CONFIG" ] && [ -f "$DIR/config/staging.json" ]; then
  CONFIG="$DIR/config/staging.json"
fi
DEFINES=(--dart-define="APP_VERSION=$VERSION")
if [ -n "$CONFIG" ]; then
  DEFINES+=(--dart-define-from-file="$CONFIG")
fi

cd "$DIR"
echo "Building $APP $VERSION ($BUILD_NUMBER)..."
# No --target-platform: the default includes x86_64, and Gradle packs native
# code only for the CPUs Flutter built (abiFilters), so no folder is left
# without Flutter (P1).
flutter build apk --release --build-name "$VERSION" --build-number "$BUILD_NUMBER" "${DEFINES[@]}"
if [ "$BUNDLE" = true ]; then
  flutter build appbundle --release --build-name "$VERSION" --build-number "$BUILD_NUMBER" "${DEFINES[@]}"
fi

APK="$DIR/build/app/outputs/flutter-apk/app-release.apk"

# Signed with the upload key, not a debug key (P7).
if keytool -printcert -jarfile "$APK" | grep -qi "CN=Android Debug"; then
  echo "The APK is signed with a debug key. Check the upload key settings." >&2
  exit 1
fi

# Every CPU folder with native code also holds Flutter itself (P1).
FOLDERS="$(unzip -Z1 "$APK" | sed -n 's#^lib/\([^/]*\)/.*\.so$#\1#p' | sort -u)"
for ABI in $FOLDERS; do
  for LIB in libflutter.so libapp.so; do
    if ! unzip -Z1 "$APK" | grep -qx "lib/$ABI/$LIB"; then
      echo "lib/$ABI has native code but no $LIB: the app would close at once on $ABI devices." >&2
      exit 1
    fi
  done
done

echo "Done: $APK"
echo "  version $VERSION, build $BUILD_NUMBER, CPU folders: $(echo "$FOLDERS" | tr '\n' ' ')"
echo "  certificate: $(keytool -printcert -jarfile "$APK" | grep -i 'owner' | head -n1)"
