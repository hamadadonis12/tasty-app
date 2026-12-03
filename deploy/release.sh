#!/usr/bin/env bash
#
# Deploy the current commit as a named release, keeping the previous one to
# roll back to (audits NF-065, NF-072).
#
#   deploy/release.sh <name>     e.g. deploy/release.sh 2026-12-02-pr4
#   deploy/release.sh            on a git checkout: the commit id is the name
#
# Every image is tagged with the release name, so `docker images` and the
# API's /health "version" say exactly which code is live. On a git checkout,
# uncommitted changes refuse to deploy: they could not be identified or
# rolled back to.
set -euo pipefail

cd "$(dirname "$0")/.."

if [ -n "${1:-}" ]; then
    tag="$1"
elif [ -d .git ]; then
    if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
        echo "Refusing to deploy: there are uncommitted changes. Commit or stash them first." >&2
        exit 1
    fi
    tag="$(git rev-parse --short=12 HEAD)"
else
    echo "Name this release: deploy/release.sh <name> (for example the date and PR number)." >&2
    exit 1
fi

if ! [[ "$tag" =~ ^[A-Za-z0-9._-]{1,64}$ ]]; then
    echo "Release names use letters, digits, dot, dash and underscore only." >&2
    exit 1
fi
compose=(docker compose -f deploy/compose.yml --env-file deploy/.env)

# Provider key files (Firebase service account) live here, outside git, and are
# mounted read-only into the push service.
mkdir -p deploy/secrets && chmod 700 deploy/secrets

# The admin console should only open from known addresses (audit NF-140).
if ! grep -qE '^ADMIN_ALLOWED_IPS=.+' deploy/.env; then
    echo "WARNING: ADMIN_ALLOWED_IPS is not set in deploy/.env - the admin console is open to the whole internet."
fi

# The app's own limited database account (audits G-70, N-02): a password is
# made once and kept in deploy/.env, so nobody has to remember to add it.
if ! grep -q '^APP_DB_PASSWORD=' deploy/.env; then
    echo "APP_DB_PASSWORD=$(openssl rand -hex 24)" >> deploy/.env
    echo "Created APP_DB_PASSWORD in deploy/.env for the app's limited database account."
fi

current="$(cat deploy/.release-current 2>/dev/null || true)"

echo "Building release $tag"
IMAGE_TAG="$tag" "${compose[@]}" build

echo "Starting release $tag"
IMAGE_TAG="$tag" "${compose[@]}" up -d --remove-orphans

if [ -n "$current" ] && [ "$current" != "$tag" ]; then
    echo "$current" > deploy/.release-previous
fi
echo "$tag" > deploy/.release-current

echo "Release $tag is live. Roll back with: deploy/rollback.sh"
