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
#
# With no IMAGE_PREFIX in deploy/.env.staging the images are built here
# instead (the workflow then publishes none: the repository variable
# STAGING_BUILDS_ON_SERVER=true). The token then serves only to fetch the
# commit, when the checkout's remote is GitHub over https.
#
# Only commits already on main are released (security review H1): the key
# reaches a server that also runs production, so a pushed branch must not be
# able to run its own release scripts there. The whole script is read before
# anything runs (main, called on the last line), because checking out the
# commit replaces this very file.
set -euo pipefail

main() {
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

# The token lives only for this run (GitHub's job token expires with the job).
token="$(head -c 4096 || true)"
if [ -n "$token" ] && [ -n "$registry" ]; then
    printf '%s' "$token" | docker login "$registry" -u ci --password-stdin >/dev/null
    trap 'docker logout "$registry" >/dev/null 2>&1 || true; tl_cleanup' EXIT
fi

if [ -z "$registry" ]; then
    # Built here, one image at a time: this server may be running
    # production beside staging (docs/ops/staging.md).
    export COMPOSE_PARALLEL_LIMIT="${COMPOSE_PARALLEL_LIMIT:-1}"
fi

# The deploy scripts and compose files of that commit. The checkout's remote
# is read-only (a deploy key; docs/ops/staging.md), or GitHub over https read
# with the job's token, passed in the environment rather than on a command
# line other processes could see.
if ! git cat-file -e "$sha^{commit}" 2>/dev/null; then
    if [ -n "$token" ] && [[ "$(git remote get-url origin)" == https://* ]]; then
        GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=http.extraHeader \
            GIT_CONFIG_VALUE_0="Authorization: Basic $(printf 'x-access-token:%s' "$token" | base64 -w0)" \
            git fetch --quiet origin "$sha"
    else
        git fetch --quiet origin "$sha"
    fi
fi
# Only a commit that is on main, as GitHub has it now.
if [ -n "$token" ] && [[ "$(git remote get-url origin)" == https://* ]]; then
    GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=http.extraHeader \
        GIT_CONFIG_VALUE_0="Authorization: Basic $(printf 'x-access-token:%s' "$token" | base64 -w0)" \
        git fetch --quiet origin '+refs/heads/main:refs/remotes/origin/main'
else
    git fetch --quiet origin '+refs/heads/main:refs/remotes/origin/main'
fi
if ! git merge-base --is-ancestor "$sha" refs/remotes/origin/main; then
    echo "Refused: $sha is not on main." >&2
    exit 3
fi

git -c advice.detachedHead=false checkout --quiet --force "$sha"

"$root/deploy/release.sh" "$tag"
}

main "$@"
