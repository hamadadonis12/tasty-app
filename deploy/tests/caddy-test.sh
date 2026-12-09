#!/usr/bin/env bash
#
# The edge's protections, tested against the real Caddy image (audits G-72,
# G-92): the configuration is valid, security headers are sent, scanners and
# abusive clients are refused, the admin API and metrics are hidden, request
# bodies are capped, and the per-address rate limits answer 429.
#
#   deploy/tests/caddy-test.sh            (needs Docker; run in CI)
#
# The upstream services are one small stub container answering 200 under
# their names (web, owner, admin, reverb), reading request bodies as the API
# would, so the limits on them are really exercised.
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
image="tastylife-caddy:test"
name="tastylife-caddy-test-$$"
stub="tastylife-caddy-stub-$$"
network="tastylife-caddy-test-$$"
port="${CADDY_TEST_PORT:-18080}"
failures=0

cleanup() {
    docker rm -f "$name" "$name-sites" "$stub" >/dev/null 2>&1 || true
    docker network rm "$network" >/dev/null 2>&1 || true
}
trap cleanup EXIT

if [ -z "${SKIP_BUILD:-}" ]; then
    docker build -q -t "$image" -f "$root/caddy.Dockerfile" "$root" >/dev/null
fi

env_args=(
    -e ADMIN_HOST=http://admin.test -e RESTAURANT_HOST=http://restaurant.test -e API_HOST=http://api.test
    -e "ADMIN_ALLOWED_IPS=203.0.113.0/24" -e "BLOCKED_IPS=198.51.100.7"
    -e DEPLOY_ENV=staging -e OTP_RATE_PER_MINUTE=3 -e AUTH_RATE_PER_MINUTE=5 -e API_RATE_PER_MINUTE=600
)

echo "==> caddy validate"
docker run --rm "${env_args[@]}" "$image" caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile

echo "==> starting stub upstreams and Caddy"
docker network create "$network" >/dev/null
stub_config='{
	admin off
}
:8080, :3000, :8085 {
	@post method POST
	respond @post "{http.request.body}" 200
	respond "upstream" 200
}'
docker run -d --name "$stub" --network "$network" \
    --network-alias web --network-alias owner --network-alias admin --network-alias reverb \
    -e "STUB_CONFIG=$stub_config" "$image" \
    sh -c 'printf "%s\n" "$STUB_CONFIG" > /tmp/Stub && caddy run --config /tmp/Stub --adapter caddyfile' >/dev/null
docker run -d --name "$name" --network "$network" -p "127.0.0.1:$port:80" "${env_args[@]}" "$image" >/dev/null
for _ in $(seq 1 30); do
    curl -s -o /dev/null "http://127.0.0.1:$port/" -H 'Host: api.test' && break
    sleep 1
done

# check <description> <expected status> <curl args...>
check() {
    local what="$1" want="$2" got
    shift 2
    got="$(curl -s -o /dev/null -w '%{http_code}' -A 'tastylife-test/1.0' "$@")"
    if [ "$got" = "$want" ]; then
        echo "  ok   $what ($got)"
    else
        echo "  FAIL $what: expected $want, got $got"
        failures=$((failures + 1))
    fi
}

# header_has <description> <header regex> <curl args...>
header_has() {
    local what="$1" pattern="$2"
    shift 2
    if curl -s -D - -o /dev/null -A 'tastylife-test/1.0' "$@" | grep -qiE "$pattern"; then
        echo "  ok   $what"
    else
        echo "  FAIL $what: no header matching $pattern"
        failures=$((failures + 1))
    fi
}

apih=(-H "Host: api.test")
base="http://127.0.0.1:$port"
echo "==> headers"
header_has "HSTS on the API" '^strict-transport-security: max-age=31536000' "${apih[@]}" "$base/api/v1/health"
header_has "nosniff on the API" '^x-content-type-options: nosniff' "${apih[@]}" "$base/api/v1/health"
header_has "staging is marked" '^x-tastylife-environment: STAGING' "${apih[@]}" "$base/api/v1/health"
header_has "staging is not indexed" '^x-robots-tag: noindex' "${apih[@]}" "$base/api/v1/health"
header_has "portal content policy" "^content-security-policy: default-src 'self'; script-src 'self'" -H 'Host: restaurant.test' "http://127.0.0.1:$port/login"
header_has "portal not framed" '^x-frame-options: DENY' -H 'Host: restaurant.test' "http://127.0.0.1:$port/login"
header_has "no path or query in a Referer" '^referrer-policy: strict-origin\s*$' -H 'Host: restaurant.test' "http://127.0.0.1:$port/set-password"

echo "==> passes through"
check "an API read reaches the API" 200 "${apih[@]}" "$base/api/v1/health"
check "a portal page reaches the portal" 200 -H 'Host: restaurant.test' "http://127.0.0.1:$port/login"

echo "==> hidden and refused"
check "admin API hidden" 404 "${apih[@]}" "$base/api/v1/admin/orders"
check "metrics hidden" 404 "${apih[@]}" "$base/api/v1/system/metrics"
# However the path or the request line is written (tracker NF-163).
check "admin API hidden, doubled slash" 404 "${apih[@]}" --path-as-is "$base//api/v1/admin/orders"
check "admin API hidden, capitals" 404 "${apih[@]}" "$base/API/V1/Admin/orders"
check "admin API hidden, escaped" 404 "${apih[@]}" "$base/api/v1/%61dmin/orders"
# An absolute-form request line names the API while the Host header names a
# portal: Caddy routes by the request line, so it must be refused, not sent on.
got="$(curl -s -o /dev/null -w '%{http_code}' -A 'tastylife-test/1.0' -H 'Host: restaurant.test' \
    --request-target 'http://api.test/api/v1/admin/orders' "$base/")"
if [ "$got" = 404 ] || [ "$got" = 400 ]; then
    echo "  ok   admin API hidden, absolute request line ($got)"
else
    echo "  FAIL admin API hidden, absolute request line: got $got"
    failures=$((failures + 1))
fi
check "scanner path" 404 "${apih[@]}" "$base/.env"
check "wp-login" 404 "${apih[@]}" "$base/wp-login.php"
check "attack tool user agent" 403 -A 'sqlmap/1.7' "${apih[@]}" "$base/api/v1/health"
got="$(curl -s -o /dev/null -w '%{http_code}' -H 'User-Agent:' "${apih[@]}" "$base/api/v1/health")"
if [ "$got" = 403 ]; then echo "  ok   no user agent ($got)"; else echo "  FAIL no user agent: got $got"; failures=$((failures + 1)); fi
check "admin console from outside the allowed network" 403 -H 'Host: admin.test' "http://127.0.0.1:$port/login"

echo "==> request size"
head -c 2000000 /dev/zero | tr '\0' 'a' > "/tmp/caddy-test-body-$$"
check "2 MB JSON body refused" 413 -X POST -H 'Content-Type: application/json' --data-binary "@/tmp/caddy-test-body-$$" "${apih[@]}" "$base/api/v1/customer/orders"
rm -f "/tmp/caddy-test-body-$$"

echo "==> rate limits"
statuses=""
for _ in 1 2 3 4; do
    statuses+="$(curl -s -o /dev/null -w '%{http_code} ' -A 'tastylife-test/1.0' -X POST -d 'phone=1' "${apih[@]}" "$base/api/v1/customer/auth/login/request")"
done
echo "  sign-in code requests: $statuses"
if [[ "$statuses" == *429* ]]; then echo "  ok   the 4th code request in a minute is refused"; else echo "  FAIL code requests were not limited"; failures=$((failures + 1)); fi

statuses=""
for _ in 1 2 3 4 5 6; do
    statuses+="$(curl -s -o /dev/null -w '%{http_code} ' -A 'tastylife-test/1.0' -X POST -H 'Host: restaurant.test' -d 'x=1' "http://127.0.0.1:$port/login")"
done
echo "  portal sign-ins: $statuses"
if [[ "$statuses" == *429* ]]; then echo "  ok   the 6th portal sign-in in a minute is refused"; else echo "  FAIL portal sign-ins were not limited"; failures=$((failures + 1)); fi
check "ordinary API reads still pass the edge" 200 "${apih[@]}" "$base/api/v1/health"

echo "==> logs"
# One-time tokens in e-mailed links stay out of the access log (security
# review L1); the rest of the address is kept.
curl -s -o /dev/null -A 'tastylife-test/1.0' -H 'Host: restaurant.test' \
    "$base/set-password?token=SECRET-TOKEN-1234&email=owner%40example.test&step=2" || true
# A script the page loads, with the page's address as its Referer (NF-162).
curl -s -o /dev/null -A 'tastylife-test/1.0' -H 'Host: restaurant.test' \
    -H 'Referer: http://restaurant.test/set-password?token=SECRET-REFERER-5678&email=owner%40example.test' \
    "$base/_next/static/chunks/app.js" || true
sleep 1
access_log="$(docker logs "$name" 2>&1)"
if grep -q 'SECRET-TOKEN-1234\|SECRET-REFERER-5678\|owner%40example.test\|owner@example.test' <<<"$access_log"; then
    echo "  FAIL the access log holds a one-time token or e-mail"
    failures=$((failures + 1))
elif grep -q 'set-password' <<<"$access_log"; then
    echo "  ok   the access log keeps the page but not its token"
else
    echo "  FAIL the request is missing from the access log"
    failures=$((failures + 1))
fi

echo "==> other sites on the same server (deploy/caddy/sites)"
# A server-only site file is served beside TastyLife's sites, and a release
# keeps it because it is mounted, not baked into the image.
sites_dir="$(mktemp -d)"
printf 'http://extra.test {\n\trespond "extra site" 200\n}\n' > "$sites_dir/extra.caddy"
docker run --rm "${env_args[@]}" -v "$sites_dir:/etc/caddy/conf.d/sites:ro" "$image" \
    caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile >/dev/null 2>&1 \
    && echo "  ok   configuration with an extra site is valid" \
    || { echo "  FAIL configuration with an extra site is invalid"; failures=$((failures + 1)); }
extra="$name-sites"
extra_port=$((port + 1))
docker run -d --name "$extra" --network "$network" -p "127.0.0.1:$extra_port:80" "${env_args[@]}" \
    -v "$sites_dir:/etc/caddy/conf.d/sites:ro" "$image" >/dev/null
for _ in $(seq 1 30); do
    curl -s -o /dev/null "http://127.0.0.1:$extra_port/" -H 'Host: extra.test' && break
    sleep 1
done
check "an extra site file is served" 200 -H 'Host: extra.test' "http://127.0.0.1:$extra_port/"
check "TastyLife's API is still served beside it" 200 -H 'Host: api.test' "http://127.0.0.1:$extra_port/api/v1/health"
docker rm -f "$extra" >/dev/null 2>&1 || true
rm -rf "$sites_dir"

if (( failures > 0 )); then
    echo "$failures check(s) failed."
    docker logs --tail 20 "$name" || true
    exit 1
fi
echo "Caddy edge checks passed."
