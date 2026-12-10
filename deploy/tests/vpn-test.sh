#!/usr/bin/env bash
#
# The admin VPN's scripts (docs/ops/admin-vpn.md): adding and removing a
# person's device, without Docker. The WireGuard tools are replaced by a
# stand-in (TL_VPN_EXEC), so this checks what the scripts decide and write:
#   - each device gets the next free address of ADMIN_VPN_RANGE, and a freed
#     address is given out again;
#   - the device's settings send only the admin console through the VPN and
#     use the VPN's name server;
#   - the server keeps the device's public key only, readable by root alone;
#   - a name is used once, odd names are refused, a full range says so;
#   - a change the VPN does not take is undone;
#   - removing a device takes it off the list and applies it.
#
#   deploy/tests/vpn-test.sh
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
failures=0

ok() { echo "  ok   $1"; }
fail() { echo "  FAIL $1"; failures=$((failures + 1)); }

echo "==> scripts parse"
for script in "$root"/vpn/*.sh; do
    bash -n "$script" && ok "$(basename "$script")" || fail "$(basename "$script") does not parse"
done

# The stand-in for the VPN container's tools.
cat > "$work/exec" <<'STUB'
#!/usr/bin/env bash
case "$*" in
    "wg show wg0 public-key") echo "SERVERPUBLICKEYxxxxxxxxxxxxxxxxxxxxxxxxxxxx=" ;;
    "wg genkey") echo "PRIVATE-$RANDOM$RANDOM$RANDOM=" ;;
    "wg pubkey") read -r key; echo "PUBLIC-of-$key" ;;
    "wg show wg0 latest-handshakes") echo "PUBLIC-of-none 0" ;;
    "qrencode -t ansiutf8") cat >/dev/null; echo "[QR CODE]" ;;
    "vpn-reload")
        echo reload >> "$STUB_LOG"
        [ -z "${STUB_FAIL_RELOAD:-}" ] || exit 1
        ;;
    *) echo "unexpected: $*" >&2; exit 2 ;;
esac
STUB
chmod +x "$work/exec"

settings() {
    printf '%s\n' "$@" > "$work/settings.env"
    chmod 600 "$work/settings.env"
}

export TL_VPN_EXEC="$work/exec" TL_ENV_FILE="$work/settings.env" VPN_PEERS_DIR="$work/peers" STUB_LOG="$work/reloads"
settings "ADMIN_HOST=admin.example.com" "ADMIN_VPN_RANGE=10.8.0.0/24" "WG_PORT=51820"

add() { "$root/vpn/add-user.sh" "$@"; }
remove() { "$root/vpn/remove-user.sh" "$@"; }

echo "==> adding a device"
out="$(add marie-laptop)"
peer="$work/peers/marie-laptop.conf"
[ -f "$peer" ] && ok "the device is on the list" || fail "no peer file"
grep -q '^AllowedIPs = 10.8.0.2/32$' "$peer" && ok "first device gets 10.8.0.2" || fail "wrong address: $(cat "$peer")"
grep -q '^PublicKey = PUBLIC-of-PRIVATE-' "$peer" && ok "the server keeps the public key" || fail "no public key in the peer file"
if grep -q '^PrivateKey' "$peer"; then fail "the private key is kept on the server"; else ok "and not the private key"; fi
[ "$(stat -c '%a' "$peer")" = 600 ] && ok "readable by its owner only" || fail "peer file mode $(stat -c '%a' "$peer")"
grep -q '^PrivateKey = PRIVATE-' <<<"$out" && ok "the settings shown hold the device's private key" || fail "no private key in the settings shown"
grep -q '^Address = 10.8.0.2/32$' <<<"$out" && ok "the settings give the device its address" || fail "no address in the settings"
grep -q '^DNS = 10.8.0.1$' <<<"$out" && ok "the VPN's name server answers the admin console's name" || fail "no DNS line"
grep -q '^AllowedIPs = 10.8.0.1/32$' <<<"$out" && ok "only the admin console goes through the VPN" || fail "AllowedIPs is not the server's VPN address"
grep -q '^Endpoint = admin.example.com:51820$' <<<"$out" && ok "devices connect to the admin host" || fail "wrong endpoint"
grep -q '^PublicKey = SERVERPUBLICKEY' <<<"$out" && ok "with the server's public key" || fail "no server key"
grep -q '\[QR CODE\]' <<<"$out" && ok "a QR code for a phone" || fail "no QR code"
[ "$(wc -l < "$work/reloads")" = 1 ] && ok "the running VPN was updated" || fail "the VPN was not reloaded"

echo "==> more devices"
add jean-phone --no-qr > "$work/out2"
grep -q '^AllowedIPs = 10.8.0.3/32$' "$work/peers/jean-phone.conf" && ok "the next device gets 10.8.0.3" || fail "second address wrong"
! grep -q 'QR CODE' "$work/out2" && ok "--no-qr shows no QR code" || fail "--no-qr ignored"

if add marie-laptop >/dev/null 2>&1; then fail "a name could be added twice"; else ok "a name is used once"; fi
for bad in "Marie" "../etc" "-x" "a b" ""; do
    if add "$bad" >/dev/null 2>&1; then fail "the name '$bad' was accepted"; else ok "the name '$bad' is refused"; fi
done

echo "==> saving the settings to a file"
add paul-laptop --no-qr --output "$work/paul.conf" >/dev/null
[ -f "$work/paul.conf" ] && [ "$(stat -c '%a' "$work/paul.conf")" = 600 ] && ok "saved, readable by its owner only" || fail "settings file missing or readable by others"
grep -q '^Address = 10.8.0.4/32$' "$work/paul.conf" && ok "with its own address" || fail "saved settings wrong"

echo "==> a change the VPN does not take is undone"
if STUB_FAIL_RELOAD=1 add anna-laptop >/dev/null 2>&1; then fail "a failed reload was reported as done"; else ok "a failed reload is reported"; fi
[ ! -e "$work/peers/anna-laptop.conf" ] && ok "and the device is not left on the list" || fail "the device stayed on the list"

echo "==> removing a device"
remove marie-laptop >/dev/null
[ ! -e "$peer" ] && ok "the device is off the list" || fail "the peer file is still there"
add sara-laptop --no-qr >/dev/null
grep -q '^AllowedIPs = 10.8.0.2/32$' "$work/peers/sara-laptop.conf" && ok "a freed address is given out again" || fail "freed address not reused"
if remove marie-laptop >/dev/null 2>&1; then fail "removing someone twice succeeded"; else ok "removing someone not on the list says so"; fi
if STUB_FAIL_RELOAD=1 remove jean-phone >/dev/null 2>&1; then fail "a failed reload on removal was reported as done"; else ok "a failed removal is reported"; fi
[ -f "$work/peers/jean-phone.conf" ] && ok "and the device keeps its access until it works" || fail "the device was half-removed"

list="$(remove --list)"
grep -q '^jean-phone *10.8.0.3 *never' <<<"$list" && ok "--list shows who has access" || fail "--list output: $list"

echo "==> settings"
settings "ADMIN_HOST=https://admin.example.com" "ADMIN_VPN_RANGE=10.9.0.0/29" "WG_ENDPOINT=vpn.example.com" "WG_PORT=443"
export VPN_PEERS_DIR="$work/small"
out="$(add a1 --no-qr)"
grep -q '^Endpoint = vpn.example.com:443$' <<<"$out" && ok "WG_ENDPOINT and WG_PORT are used" || fail "endpoint settings ignored"
grep -q '^DNS = 10.9.0.1$' <<<"$out" && ok "the server is the range's first address" || fail "server address wrong for another range"
for n in a2 a3 a4 a5; do add "$n" --no-qr >/dev/null; done
if add a6 --no-qr >/dev/null 2>&1; then fail "more devices than addresses"; else ok "a full range says so"; fi
settings "ADMIN_HOST=admin.example.com" "ADMIN_VPN_RANGE=10.8.0.0/8"
if add wide --no-qr >/dev/null 2>&1; then fail "a /8 range was accepted"; else ok "a range wider than /16 is refused"; fi

if (( failures > 0 )); then
    echo "$failures check(s) failed."
    exit 1
fi
echo "VPN script checks passed."
