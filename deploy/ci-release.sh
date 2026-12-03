#!/usr/bin/env bash
#
# The one command the CI deploy key may run on the staging server (audit G-62;
# set up by deploy/ansible/roles/users). GitHub Actions connects with
#
#   ssh deploy@staging <commit-sha>     and the registry token on standard input
#
# and this script: checks the commit id, logs in to the image registry with
# the token for this release only, moves the server's checkout to that commit,
# runs the staging release with the images CI published for it, and logs out.
# Anything else sent by the key is refused.
set -euo pipefail

request="${SSH_ORIGINAL_COMMAND:-${1:-}}"
if ! [[ "$request" =~ ^[0-9a-f]{40}$ ]]; then
    echo "Refused: expected a full commit id, got '${request:0:80}'." >&2
    exit 2
fi
sha="$request"
tag="sha-${sha:0:12}"

root="$(cd "$(dirname "$0")/.." && pwd)"
cd "$root"

export TASTYLIFE_ENV=staging
# shellcheck source=deploy/lib.sh
source "$root/deploy/lib.sh"
registry="$(tl_setting IMAGE_PREFIX)"
registry="${registry%%/*}"
[ -n "$registry" ] || tl_die "IMAGE_PREFIX is not set in deploy/.env.staging; staging deploys pull CI's images."

# The token lives only for this run (GitHub's job token expires with the job).
token="$(head -c 4096 || true)"
if [ -n "$token" ]; then
    printf '%s' "$token" | docker login "$registry" -u ci --password-stdin >/dev/null
    trap 'docker logout "$registry" >/dev/null 2>&1 || true; tl_cleanup' EXIT
fi

# The deploy scripts and compose files of that commit. The checkout's remote
# is read-only (a deploy key; docs/ops/staging.md).
git fetch --quiet origin "$sha"
git -c advice.detachedHead=false checkout --quiet --force "$sha"

"$root/deploy/release.sh" "$tag"
