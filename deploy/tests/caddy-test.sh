#!/usr/bin/env bash
#
# The edge's protections, tested against the real Caddy image (audits G-72,
# G-92): the configuration is valid, security headers are sent, scanners and
# abusive clients are refused, the admin API and metrics are hidden, request
# bodies are capped, and the per-address rate limits answer 429. And the
# admin console's address check (docs/ops/admin-vpn.md): fixed addresses and
# the VPN straight in, everyone else asked of the API, whose "not allowed"
# page is shown; a forwarded address from the client is never believed.
#
#   deploy/tests/caddy-test.sh            (needs Docker; run in CI)
#
# The upstream services are one small stub container answering 200 under
# their names (web, owner, admin, reverb), reading request bodies as the API
# would, so the limits on them are really exercised. As the API, it refuses
# the admin console's address check (403, saying what it was sent) unless the
# request carries X-Test-Allow: 1.
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
image="tastylife-caddy:test"
name="tastylife-caddy-test-$$"
stub="tastylife-caddy-stub-$$"
network="tastylife-caddy-test-$$"
port="${CADDY_TEST_PORT:-18080}"
failures=0

cleanup() {
    docker rm -f "$name" "$name-sites" "$name-vpn" "$stub" >/dev/null 2>&1 || true
    docker network rm "$network" >/dev/null 2>&1 || true
}
trap cleanup EXIT

# Address checks use the client's address, not the connection's: the same in
# production (no trusted_proxies), and right behind production's Caddy, where
# the connection's address is that Caddy's for everybody (docs/ops/staging.md).
if grep -nE '^[^#]*\bremote_ip\b' "$root/Caddyfile" "$root"/caddy/*.caddy; then
    echo "FAIL: an address check above uses remote_ip; use client_ip" >&2
    exit 1
fi

if [ -z "${SKIP_BUILD:-}" ]; then
    docker build -q -t "$image" -f "$root/caddy.Dockerfile" "$root" >/dev/null
fi

env_args=(
    -e ADMIN_HOST=http://admin.test -e RESTAURANT_HOST=http://restaurant.test -e API_HOST=http://api.test -e FLEET_HOST=http://fleet.test
    -e "ADMIN_ALLOWED_IPS=203.0.113.0/24" -e "ADMIN_VPN_RANGE=10.99.0.0/24" -e "BLOCKED_IPS=198.51.100.7"
    -e DEPLOY_ENV=staging -e OTP_RATE_PER_MINUTE=3 -e AUTH_RATE_PER_MINUTE=5 -e API_RATE_PER_MINUTE=600
    -e STATUS_HOST=http://status.test -e ADMIN_MAP_TILE_ORIGINS=https://tiles.example.test
)

echo "==> caddy validate"
docker run --rm "${env_args[@]}" "$image" caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile

echo "==> starting stub upstreams and Caddy"
# A fixed range, so one Caddy below can be told it is the admin VPN's.
subnet="${CADDY_TEST_SUBNET:-10.231.77.0/24}"
docker network create --subnet "$subnet" "$network" >/dev/null
stub_config='{
	admin off
}
:8080, :3000, :8085 {
	@gate path /api/v1/admin-gate/*
	handle @gate {
		@allowed header X-Test-Allow 1
		respond @allowed 204
		respond "gate {method} {uri} host={host} xff={header.X-Forwarded-For} xfh={header.X-Forwarded-Host}" 403
	}
	handle {
		# As the portals (Next.js) and the API (nginx) do: some of the
		# security headers Caddy sets too, one with another value.
		header X-Frame-Options DENY
		header X-Content-Type-Options nosniff
		header Referrer-Policy no-referrer
		header Strict-Transport-Security "max-age=31536000; includeSubDomains"
		@post method POST
		respond @post "{http.request.body}" 200
		respond "upstream" 200
	}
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
    # Read the whole answer first: under pipefail, `curl | grep -q` fails when
    # grep stops early and curl is cut off mid-write (a random FAIL per run).
    local got
    got="$(curl -s -D - -o /dev/null -A 'tastylife-test/1.0' "$@" || true)"
    if grep -qiE "$pattern" <<<"$got"; then
        echo "  ok   $what"
    else
        echo "  FAIL $what: no header matching $pattern"
        failures=$((failures + 1))
    fi
}

# header_once <description> <header name> <curl args...>: sent exactly once
# (staging report, finding 18: one header arrived twice through two proxies).
header_once() {
    local what="$1" name="$2" count
    shift 2
    count="$(curl -s -D - -o /dev/null -A 'tastylife-test/1.0' "$@" | grep -ciE "^$name:" || true)"
    if [ "$count" = 1 ]; then
        echo "  ok   $what"
    else
        echo "  FAIL $what: $name sent $count times"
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
header_has "the restaurant portal may use the microphone (calls)" '^permissions-policy: camera=\(\), microphone=\(self\)' -H 'Host: restaurant.test' "http://127.0.0.1:$port/login"
header_has "everything else keeps the microphone off" '^permissions-policy: camera=\(\), microphone=\(\)' "${apih[@]}" "$base/api/v1/health"
header_has "no path or query in a Referer" '^referrer-policy: strict-origin\s*$' -H 'Host: restaurant.test' "http://127.0.0.1:$port/set-password"
for h in strict-transport-security x-content-type-options referrer-policy x-frame-options content-security-policy permissions-policy; do
    header_once "$h once on a portal" "$h" -H 'Host: restaurant.test' "http://127.0.0.1:$port/login"
    header_once "$h once on the API" "$h" "${apih[@]}" "$base/api/v1/health"
done
header_has "the API's Referer rule is Caddy's" '^referrer-policy: strict-origin\s*$' "${apih[@]}" "$base/api/v1/health"

echo "==> passes through"
check "an API read reaches the API" 200 "${apih[@]}" "$base/api/v1/health"
check "a portal page reaches the portal" 200 -H 'Host: restaurant.test' "http://127.0.0.1:$port/login"

echo "==> status page (docs/ops/status-page.md)"
check "the status page's data reaches the API" 200 -H 'Host: status.test' "http://127.0.0.1:$port/live.json"
header_has "status page content policy" "^content-security-policy: default-src 'none'; script-src 'self'" -H 'Host: status.test' "http://127.0.0.1:$port/live.json"
check "the alert webhook is hidden on the API's address" 404 "${apih[@]}" -X POST "$base/api/v1/admin/status-alerts"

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
check "admin address check hidden on the API's address" 404 "${apih[@]}" "$base/api/v1/admin-gate/check"

echo "==> admin console: addresses (docs/ops/admin-vpn.md)"
adminh=(-H 'Host: admin.test')
# body_has <description> <regex> <curl args...>
body_has() {
    local what="$1" pattern="$2"
    shift 2
    local got
    got="$(curl -s -A 'tastylife-test/1.0' "$@" || true)"
    if grep -qE "$pattern" <<<"$got"; then
        echo "  ok   $what"
    else
        echo "  FAIL $what: no body matching $pattern"
        failures=$((failures + 1))
    fi
}
body_has "an unknown address is asked of the API, by its internal name" '^gate GET /api/v1/admin-gate/check host=web ' "${adminh[@]}" "$base/login"
body_has "the API is not told the public name" 'xfh=$' "${adminh[@]}" "$base/login"
check "an address the API allows reaches the console" 200 "${adminh[@]}" -H 'X-Test-Allow: 1' "$base/login"
check "a made-up X-Forwarded-For does not get in" 403 "${adminh[@]}" -H 'X-Forwarded-For: 203.0.113.5' "$base/login"
got_body="$(curl -s -A 'tastylife-test/1.0' "${adminh[@]}" -H 'X-Forwarded-For: 203.0.113.5' "$base/login")"
if grep -q '203.0.113.5' <<<"$got_body"; then
    echo "  FAIL the client's X-Forwarded-For reached the API: $got_body"
    failures=$((failures + 1))
else
    echo "  ok   the API is told the real address, not the client's claim"
fi
body_has "Request access reaches the API from any address" '^gate POST /api/v1/admin-gate/request host=web ' -X POST -d 'email=a@b.test' "${adminh[@]}" "$base/_access/request"
body_has "the emailed link keeps its token" '^gate GET /api/v1/admin-gate/confirm\?token=abc ' "${adminh[@]}" "$base/_access/confirm?token=abc"
check "other paths under /_access are checked like the console" 403 "${adminh[@]}" "$base/_access/other"
statuses=""
for _ in $(seq 1 11); do
    statuses+="$(curl -s -o /dev/null -w '%{http_code} ' -A 'tastylife-test/1.0' -X POST -d 'email=a@b.test' "${adminh[@]}" "$base/_access/request")"
done
if [[ "$statuses" == *429* ]]; then echo "  ok   Request access is limited per address"; else echo "  FAIL Request access was not limited: $statuses"; failures=$((failures + 1)); fi
check "the restaurant portal is not limited by address" 200 -H 'Host: restaurant.test' "$base/login"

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

echo "==> the admin VPN's range is let in without asking the API"
# This Caddy is told the test network is the VPN: the test's requests arrive
# from its gateway address, so they count as coming from the VPN.
vpn_caddy="$name-vpn"
vpn_port=$((port + 2))
vpn_env=()
for arg in "${env_args[@]}"; do
    [[ "$arg" == ADMIN_VPN_RANGE=* ]] && arg="ADMIN_VPN_RANGE=$subnet"
    vpn_env+=("$arg")
done
docker run -d --name "$vpn_caddy" --network "$network" -p "127.0.0.1:$vpn_port:80" "${vpn_env[@]}" "$image" >/dev/null
for _ in $(seq 1 30); do
    curl -s -o /dev/null "http://127.0.0.1:$vpn_port/" -H 'Host: api.test' && break
    sleep 1
done
check "the VPN's range reaches the admin console" 200 -H 'Host: admin.test' "http://127.0.0.1:$vpn_port/login"
docker rm -f "$vpn_caddy" >/dev/null 2>&1 || true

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
