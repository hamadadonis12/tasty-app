#!/usr/bin/env bash
#
# The compose files are valid for every way the stack is run - production,
# production with monitoring, staging - from the example settings, and the
# promises made about them hold (audits G-59, G-62, G-63, G-72):
#   - only Caddy publishes ports to the world; Grafana only on 127.0.0.1;
#   - every stateless service a release rolls has a health check;
#   - staging has the demo seeder and production does not.
#
#   deploy/tests/compose-test.sh        (needs the docker compose CLI only)
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

fill() {
    sed -e 's/^APP_KEY=$/APP_KEY=base64:dGVzdA==/' \
        -e 's/^\(DB_PASSWORD\|APP_DB_PASSWORD\|BLIND_INDEX_KEY\|REDIS_PASSWORD\|REVERB_APP_KEY\|REVERB_APP_SECRET\|DEMO_PASSWORD\|METRICS_TOKEN\|GRAFANA_ADMIN_PASSWORD\)=$/\1=test-value/' \
        "$1" > "$2"
}
fill "$root/.env.example" "$work/production.env"
fill "$root/.env.staging.example" "$work/staging.env"

production=(docker compose -p tastylife -f "$root/compose.yml" -f "$root/compose.monitoring.yml" --env-file "$work/production.env")
staging=(docker compose -p tastylife-staging -f "$root/compose.yml" -f "$root/compose.monitoring.yml" -f "$root/compose.staging.yml" --env-file "$work/staging.env")

echo "==> configurations are valid"
"${production[@]}" config -q
"${production[@]}" --profile monitoring config -q
"${production[@]}" --profile monitoring --profile vpn config -q
"${production[@]}" --profile monitoring --profile calls config -q
"${staging[@]}" --profile monitoring config -q

"${production[@]}" --profile monitoring config --format json > "$work/production.json"
"${staging[@]}" --profile monitoring config --format json > "$work/staging.json"
"${production[@]}" --profile vpn config --format json > "$work/vpn.json"
"${production[@]}" --profile calls config --format json > "$work/calls.json"

python3 - "$work/production.json" "$work/staging.json" "$work/vpn.json" "$work/calls.json" <<'PY'
import json, sys

production = json.load(open(sys.argv[1]))["services"]
staging = json.load(open(sys.argv[2]))["services"]
with_vpn = json.load(open(sys.argv[3]))["services"]
with_calls = json.load(open(sys.argv[4]))["services"]
failures = []

for name, svc in production.items():
    for port in svc.get("ports", []):
        host_ip = port.get("host_ip", "")
        if name == "caddy":
            continue
        if host_ip != "127.0.0.1":
            failures.append(f"{name} publishes port {port.get('published')} beyond this machine")

rolled = ["app", "web", "reverb", "owner", "admin", "worker", "worker-notifications", "scheduler"]
for name in rolled:
    if "healthcheck" not in production[name]:
        failures.append(f"{name} has no health check; a release could not tell it is ready")

if "demo-seed" in production:
    failures.append("production has the demo seeder")
if "demo-seed" not in staging:
    failures.append("staging lacks the demo seeder")
if staging["app"]["environment"].get("APP_ENV") != "staging":
    failures.append("staging's API does not run with APP_ENV=staging")
if production["app"]["environment"].get("APP_ENV") != "production":
    failures.append("production's API does not run with APP_ENV=production")
if staging["owner"]["environment"].get("TASTYLIFE_ENVIRONMENT") != "staging":
    failures.append("the staging portal would not show its STAGING band")

# Encrypted connections and point-in-time recovery (trackers G-71, G-68).
pg = production["postgres"]
for where, services in (("production", production), ("staging", staging)):
    command = " ".join(services["postgres"].get("command") or [])
    for setting in ("ssl=on", "archive_mode=on", "archive_command=tl-wal-archive %p", "ssl_min_protocol_version=TLSv1.2"):
        if setting not in command:
            failures.append(f"{where} postgres is not started with {setting}")
if pg.get("build", {}).get("dockerfile") != "postgres.Dockerfile":
    failures.append("postgres is not the image with WAL-G and the certificate")
if not any(v.get("target") == "/var/lib/postgresql/tls" for v in pg.get("volumes", [])):
    failures.append("the database certificate is not kept in a volume")
if pg["environment"].get("PITR_ENABLED") != "false":
    failures.append("point-in-time recovery is not off by default")
for name in ("app", "worker", "scheduler", "migrate"):
    env = production[name]["environment"]
    if env.get("DB_SSLMODE") != "require":
        failures.append(f"{name} does not require encrypted database connections")
    if env.get("SESSION_ENCRYPT") != "true":
        failures.append(f"{name} does not encrypt sessions")
exporter = production["postgres-exporter"]["environment"].get("DATA_SOURCE_URI", "")
if "sslmode=require" not in exporter:
    failures.append("the postgres exporter connects without encryption")
for name in ("app", "push-notifications"):
    if production[name]["environment"].get("SENTRY_TRACES_SAMPLE_RATE") != "0.1":
        failures.append(f"{name} has no tracing sample rate (G-73)")
# The admin VPN (docs/ops/admin-vpn.md): off unless its profile is on; then on
# the server's own network with only the network permission it needs, never
# publishing a port through Docker; and its range reaches Caddy and the API.
if "vpn" in production:
    failures.append("the admin VPN runs without its profile")
vpn = with_vpn.get("vpn")
if vpn is None:
    failures.append("the vpn profile does not add the admin VPN")
else:
    if vpn.get("network_mode") != "host":
        failures.append("the admin VPN is not on the server's own network")
    if vpn.get("cap_add") != ["NET_ADMIN"]:
        failures.append(f"the admin VPN has extra permissions: {vpn.get('cap_add')}")
    if vpn.get("ports") or vpn.get("privileged"):
        failures.append("the admin VPN publishes ports or runs privileged")
    if not any(v.get("target") == "/etc/tastylife-vpn/peers" and v.get("read_only") for v in vpn.get("volumes", [])):
        failures.append("the admin VPN does not read its list of people read-only")
for name in ("caddy", "app"):
    if production[name]["environment"].get("ADMIN_VPN_RANGE") != "10.8.0.0/24":
        failures.append(f"{name} does not know the admin VPN's range")
if production["app"]["environment"].get("ADMIN_ALLOWED_IPS") is None:
    failures.append("the API does not know the admin console's fixed addresses")
for name in ("owner", "web"):
    if "ADMIN_ALLOWED_IPS" in production[name].get("environment", {}):
        failures.append(f"{name} is limited by address; only the admin console is")

# The relay for in-app calls (docs/ops/in-app-calls.md): off unless its
# profile is on; then on the server's own network with no extra permission,
# never publishing ports through Docker; its secret never on the command
# line; relaying to private addresses refused; the API knows where it is.
if "coturn" in production:
    failures.append("the call relay runs without its profile")
turn = with_calls.get("coturn")
if turn is None:
    failures.append("the calls profile does not add the call relay")
else:
    if turn.get("network_mode") != "host":
        failures.append("the call relay is not on the server's own network")
    if turn.get("ports") or turn.get("privileged") or turn.get("cap_add"):
        failures.append("the call relay publishes ports or has extra permissions")
    script = " ".join(turn.get("command") or [])
    if "--static-auth-secret" in script or "--use-auth-secret" not in script:
        failures.append("the call relay's secret is on its command line, or shared-secret passwords are off")
    for needed in ("--denied-peer-ip=10.0.0.0-10.255.255.255", "--denied-peer-ip=192.168.0.0-192.168.255.255",
                   "--denied-peer-ip=172.16.0.0-172.31.255.255", "--denied-peer-ip=127.0.0.0-127.255.255.255", "--no-cli"):
        if needed not in script:
            failures.append(f"the call relay is started without {needed}")
    if not turn.get("image", "").startswith("coturn/coturn:") or turn["image"].endswith(":latest"):
        failures.append("the call relay's image is not a pinned coturn release")
    # TURN over TLS (close-out): off unless TURN_TLS_PORT is set, then old
    # TLS versions refused, the certificate mounted read-only, and plain
    # TLS off when it is not wanted.
    if turn.get("environment", {}).get("TURN_TLS_PORT") != "0":
        failures.append("TURN over TLS is not off by default")
    for needed in ("--tls-listening-port=", "--no-tlsv1 --no-tlsv1_1", "--no-tls", "--no-dtls"):
        if needed not in script:
            failures.append(f"the call relay's TLS set-up lacks {needed}")
    tls_mounts = [v for v in turn.get("volumes") or [] if v.get("target") == "/etc/tastylife-turn-tls"]
    if len(tls_mounts) != 1 or not tls_mounts[0].get("read_only"):
        failures.append("the call relay's certificate folder is not mounted read-only")
for name in ("app", "worker", "scheduler"):
    env = production[name]["environment"]
    for setting in ("TURN_HOST", "TURN_SECRET", "TURN_PORT", "TURN_TLS_PORT", "TURN_CREDENTIAL_TTL_SECONDS"):
        if setting not in env:
            failures.append(f"{name} does not get {setting}")
if production["push-notifications"]["environment"].get("APNS_VOIP_ENABLED") != "false":
    failures.append("iPhone call pushes (PushKit) are not off by default")

for f in failures:
    print("FAIL:", f)
if failures:
    sys.exit(1)
print(f"{len(production)} production services, {len(staging)} staging services: ok")
PY

echo "==> TURN over TLS reaches the relay and the API when turned on"
{ cat "$work/production.env"; echo "TURN_TLS_PORT=5349"; echo "TURN_TLS_DIR=/srv/turn-tls"; } > "$work/turn-tls.env"
docker compose -p tastylife -f "$root/compose.yml" --env-file "$work/turn-tls.env" --profile calls config --format json > "$work/turn-tls.json"
python3 - "$work/turn-tls.json" <<'PY'
import json, sys
services = json.load(open(sys.argv[1]))["services"]
failures = []
if services["coturn"]["environment"].get("TURN_TLS_PORT") != "5349":
    failures.append("the relay does not get TURN_TLS_PORT")
if services["app"]["environment"].get("TURN_TLS_PORT") != "5349":
    failures.append("the API does not offer turns: when TURN_TLS_PORT is set")
sources = [v.get("source") for v in services["coturn"].get("volumes") or [] if v.get("target") == "/etc/tastylife-turn-tls"]
if sources != ["/srv/turn-tls"]:
    failures.append(f"the relay's certificate folder is not TURN_TLS_DIR: {sources}")
for f in failures:
    print("FAIL:", f)
if failures:
    sys.exit(1)
print("turns: ok")
PY

echo "==> production refuses to start without a Redis password"
sed -e 's/^REDIS_PASSWORD=.*/REDIS_PASSWORD=/' "$work/production.env" > "$work/no-redis.env"
if docker compose -p tastylife -f "$root/compose.yml" --env-file "$work/no-redis.env" config -q 2>/dev/null; then
    echo "FAIL: the stack starts with no Redis password" >&2
    exit 1
fi
