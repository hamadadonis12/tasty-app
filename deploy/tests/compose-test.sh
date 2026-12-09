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
        -e 's/^\(DB_PASSWORD\|APP_DB_PASSWORD\|REDIS_PASSWORD\|REVERB_APP_KEY\|REVERB_APP_SECRET\|DEMO_PASSWORD\|METRICS_TOKEN\|GRAFANA_ADMIN_PASSWORD\)=$/\1=test-value/' \
        "$1" > "$2"
}
fill "$root/.env.example" "$work/production.env"
fill "$root/.env.staging.example" "$work/staging.env"

production=(docker compose -p tastylife -f "$root/compose.yml" -f "$root/compose.monitoring.yml" --env-file "$work/production.env")
staging=(docker compose -p tastylife-staging -f "$root/compose.yml" -f "$root/compose.monitoring.yml" -f "$root/compose.staging.yml" --env-file "$work/staging.env")

echo "==> configurations are valid"
"${production[@]}" config -q
"${production[@]}" --profile monitoring config -q
"${staging[@]}" --profile monitoring config -q

"${production[@]}" --profile monitoring config --format json > "$work/production.json"
"${staging[@]}" --profile monitoring config --format json > "$work/staging.json"

python3 - "$work/production.json" "$work/staging.json" <<'PY'
import json, sys

production = json.load(open(sys.argv[1]))["services"]
staging = json.load(open(sys.argv[2]))["services"]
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

for f in failures:
    print("FAIL:", f)
if failures:
    sys.exit(1)
print(f"{len(production)} production services, {len(staging)} staging services: ok")
PY
