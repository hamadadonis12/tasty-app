#!/usr/bin/env bash
#
# Go back to the previous release in one command (audit NF-065).
#
#   cd /opt/tastylife && deploy/rollback.sh            # the release before this one
#   cd /opt/tastylife && deploy/rollback.sh <tag>      # a named earlier release
#
# Only the code goes back. Database changes stay: a release whose migrations
# the old code cannot read needs a fix forward, not a rollback - migrations
# that would delete data refuse to roll back on their own (audit NF-049).
set -euo pipefail

cd "$(dirname "$0")/.."

target="${1:-$(cat deploy/.release-previous 2>/dev/null || true)}"

if [ -z "$target" ]; then
    echo "No previous release recorded. Name one: deploy/rollback.sh <tag>" >&2
    docker images --format '{{.Repository}}:{{.Tag}}' | grep '^tastylife-api:' >&2 || true
    exit 1
fi

if ! docker image inspect "tastylife-api:$target" > /dev/null 2>&1; then
    echo "Release $target is not on this server (no image tastylife-api:$target)." >&2
    exit 1
fi

compose=(docker compose -f deploy/compose.yml --env-file deploy/.env)

echo "Rolling back to $target"
# --no-build: run the images that already exist for that release.
IMAGE_TAG="$target" "${compose[@]}" up -d --no-build --remove-orphans

cp deploy/.release-current deploy/.release-previous 2>/dev/null || true
echo "$target" > deploy/.release-current

echo "Release $target is live."
