#!/usr/bin/env bash
#
# deploy/ci-release.sh releases only commits that are on main (security
# review H1). Builds a throwaway "GitHub" repository with a main branch and
# a pushed side branch, a server checkout of it, and a release.sh that only
# writes down what it was asked to release; then asks for both commits.
set -euo pipefail

src="$(cd "$(dirname "$0")/../.." && pwd)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

git_q() { git -c user.email=ci@example.test -c user.name=ci -c init.defaultBranch=main "$@"; }

# The repository as GitHub holds it.
git_q init --quiet "$work/seed"
mkdir -p "$work/seed/deploy"
cp "$src/deploy/ci-release.sh" "$src/deploy/lib.sh" "$work/seed/deploy/"
cat > "$work/seed/deploy/release.sh" <<'EOF'
#!/usr/bin/env bash
echo "$1" >> "$(dirname "$0")/../released.txt"
EOF
chmod +x "$work/seed/deploy/"*.sh
git_q -C "$work/seed" add -A
git_q -C "$work/seed" commit --quiet -m main
main_sha="$(git -C "$work/seed" rev-parse HEAD)"

git_q -C "$work/seed" checkout --quiet -b side
echo "# not reviewed" >> "$work/seed/deploy/release.sh"
git_q -C "$work/seed" commit --quiet -am side
side_sha="$(git -C "$work/seed" rev-parse HEAD)"

git_q clone --quiet --bare "$work/seed" "$work/github.git"

# The staging server's checkout, with its settings file (owner-only).
git_q clone --quiet "$work/github.git" "$work/server"
: > "$work/server/deploy/.env.staging"
chmod 600 "$work/server/deploy/.env.staging"

run() { (cd "$work/server" && SSH_ORIGINAL_COMMAND="$1" deploy/ci-release.sh </dev/null); }

fail() { echo "FAIL: $*" >&2; exit 1; }

set +e
out="$(run "$side_sha" 2>&1)"; code=$?
set -e
[ "$code" -eq 3 ] || fail "a commit only on a side branch was not refused (exit $code): $out"
grep -q "not on main" <<<"$out" || fail "no reason given: $out"
[ ! -e "$work/server/released.txt" ] || fail "the side branch was released"

set +e
out="$(run "not-a-commit" 2>&1)"; code=$?
set -e
[ "$code" -eq 2 ] || fail "a malformed request was not refused (exit $code)"

run "$main_sha" >/dev/null 2>&1 || fail "a commit on main was refused"
grep -qx "sha-${main_sha:0:12}" "$work/server/released.txt" || fail "main was not released"

echo "ci-release: side branches refused, main released"
