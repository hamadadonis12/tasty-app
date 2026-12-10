#!/usr/bin/env bash
#
# Point-in-time recovery's moving parts, without a server, Docker or a bucket
# (tracker G-68): the archive command is a no-op until switched on, then
# hands each file to WAL-G with the bucket and the public key; the restore
# picks the right base backup and tells PostgreSQL where to stop; the
# scheduled jobs succeed quietly while it is off.
#
#   deploy/tests/pitr-test.sh        (needs bash and python3)
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
fail() { echo "FAIL: $*" >&2; exit 1; }

# The container's scripts on PATH, with a stand-in WAL-G that records calls.
mkdir -p "$work/bin"
cp "$root/postgres/tl-walg.sh" "$work/bin/tl-walg"
cp "$root/postgres/tl-wal-archive.sh" "$work/bin/tl-wal-archive"
cat > "$work/bin/fake-wal-g" <<'FAKE'
#!/usr/bin/env bash
{
    echo "args: $*"
    echo "prefix: $WALG_S3_PREFIX"
    echo "endpoint: ${AWS_ENDPOINT:-}"
    echo "key: ${WALG_PGP_KEY:-}"
    echo "key-path: ${WALG_PGP_KEY_PATH:-}"
} > "$CALLS"
FAKE
chmod +x "$work/bin/"*
export PATH="$work/bin:$PATH" WALG_BIN=fake-wal-g CALLS="$work/calls"

echo "==> Off by default: WAL files are answered 'archived' and nothing is sent"
env -u PITR_ENABLED tl-wal-archive pg_wal/000000010000000000000001 || fail "the archive command failed while off"
[ ! -e "$work/calls" ] || fail "WAL-G was called while point-in-time recovery is off"
if PITR_ENABLED=true tl-walg --enabled; then fail "enabled without a bucket and a key"; fi

echo "==> On: each file goes to the bucket, encrypted to the public key"
public_key="-----BEGIN PGP PUBLIC KEY BLOCK-----
test
-----END PGP PUBLIC KEY BLOCK-----"
PITR_ENABLED=true BACKUP_S3_BUCKET=tl-backups BACKUP_S3_ENDPOINT=https://s3.example \
    PITR_PGP_PUBLIC_KEY="$(printf '%s' "$public_key" | base64 -w0)" TL_ENVIRONMENT=production \
    tl-wal-archive pg_wal/000000010000000000000002
grep -qx "args: wal-push pg_wal/000000010000000000000002" "$work/calls" || fail "wal-push not called with the file: $(cat "$work/calls")"
grep -qx "prefix: s3://tl-backups/tastylife/production/wal" "$work/calls" || fail "wrong bucket folder: $(cat "$work/calls")"
grep -qx "endpoint: https://s3.example" "$work/calls" || fail "the bucket endpoint was not passed"
grep -q "BEGIN PGP PUBLIC KEY BLOCK" "$work/calls" || fail "the public key was not decoded for WAL-G"

echo "==> A restore uses the private key file instead"
rm -f "$work/calls"
PITR_ENABLED=true BACKUP_S3_BUCKET=tl-backups PITR_PGP_PRIVATE_KEY_FILE=/run/pitr/private.key tl-walg wal-fetch a b
grep -qx "key-path: /run/pitr/private.key" "$work/calls" || fail "the private key file was not used"

echo "==> The newest base backup before the target time"
list='[
  {"backup_name": "base_000000010000000000000010", "time": "2026-12-08T02:31:00Z", "finish_time": "2026-12-08T02:30:40Z"},
  {"backup_name": "base_000000010000000000000020", "time": "2026-12-09T02:31:00Z", "finish_time": "2026-12-09T02:30:40Z"},
  {"backup_name": "base_000000010000000000000030", "time": "2026-12-10T02:31:00Z", "finish_time": "2026-12-10T02:30:40Z"}
]'
pick() { printf '%s' "$list" | PITR_TEST_MODE=1 "$root/pitr.sh" pick-backup "$1"; }
[ "$(pick '2026-12-09 14:05:00+00')" = "base_000000010000000000000020" ] || fail "wrong base backup for 9 December"
[ "$(pick '2026-12-10 03:31:00+01')" = "base_000000010000000000000030" ] || fail "time zones are not respected"
[ "$(pick '2026-12-10 03:30:00+01')" = "base_000000010000000000000020" ] || fail "a base backup that finished after the target was chosen"
[ -z "$(pick '2026-12-01 00:00:00Z')" ] || fail "a base backup was chosen for a time before all of them"

echo "==> PostgreSQL is told to stop at the target and open"
settings="$(PITR_TEST_MODE=1 "$root/pitr.sh" recovery-settings '2026-12-09 14:05:00+00')"
grep -qx "restore_command = 'tl-walg wal-fetch %f %p'" <<<"$settings" || fail "no restore command"
grep -qx "recovery_target_time = '2026-12-09 14:05:00+00'" <<<"$settings" || fail "no target time"
grep -qx "recovery_target_action = 'promote'" <<<"$settings" || fail "the database would not open after replaying"

echo "==> The scheduled jobs succeed quietly while it is off, and say so to Prometheus"
for job in base-backup check drill; do
    PITR_TEST_MODE=1 METRICS_DIR="$work/metrics" "$root/pitr.sh" "$job" > /dev/null || fail "$job failed while off"
done
grep -qx 'tastylife_pitr_configured{environment="production"} 0' "$work/metrics/pitr-production.prom" || fail "no 'not configured' metric"

echo "==> The image builds WAL-G from a pinned, checked download"
grep -q 'sha256sum -c' "$root/postgres.Dockerfile" || fail "the WAL-G download is not checked"
grep -q '^ARG WALG_VERSION=v' "$root/postgres.Dockerfile" || fail "WAL-G is not pinned"

echo "point-in-time recovery: ok"
