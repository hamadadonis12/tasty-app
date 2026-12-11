#!/usr/bin/env bash
#
# Give one person's laptop or phone access to the admin VPN
# (docs/ops/admin-vpn.md).
#
#   deploy/vpn/add-user.sh <name> [--output <file>] [--no-qr]
#
#   <name>      who and which device, e.g. "marie-laptop" or "jean-phone":
#               lower-case letters, digits, dot, dash, underscore.
#   --output    also save the person's settings file there (mode 600), to
#               send to them safely. Otherwise it is only shown on screen.
#   --no-qr     do not show the QR code.
#
# Makes a new key pair for the device, adds its public half to the VPN's list
# (deploy/vpn/peers/<name>.conf, kept out of git) and applies it at once, then
# shows the device's settings: as text (for the WireGuard app on a computer)
# and as a QR code (for the WireGuard app on a phone). The private half is in
# those settings only: it is not kept on the server and cannot be shown again.
# If it is lost, remove the device and add it again.
set -euo pipefail

usage() { sed -n '3,20p' "$0" | sed 's/^# \{0,1\}//'; exit "${1:-0}"; }

name=""
output=""
qr=1
while [ $# -gt 0 ]; do
    case "$1" in
        -h|--help) usage 0 ;;
        --output) output="${2:-}"; [ -n "$output" ] || usage 1; shift 2 ;;
        --no-qr) qr=0; shift ;;
        -*) echo "Unknown option: $1" >&2; usage 1 ;;
        *) [ -z "$name" ] || usage 1; name="$1"; shift ;;
    esac
done

[ -n "$name" ] || usage 1
if ! [[ "$name" =~ ^[a-z0-9][a-z0-9._-]{0,39}$ ]]; then
    echo "The name may use lower-case letters, digits, '.', '-' and '_' (up to 40), e.g. marie-laptop." >&2
    exit 1
fi

# shellcheck source=deploy/vpn/common.sh
source "$(dirname "$0")/common.sh"
vpn_init

peer_file="$VPN_PEERS_DIR/$name.conf"
[ ! -e "$peer_file" ] || vpn_die "$name already has access. Remove it first (deploy/vpn/remove-user.sh $name) to give it a new key."

address="$(vpn_next_address)" || vpn_die "Every address in $VPN_RANGE is taken. Remove people who left, or widen ADMIN_VPN_RANGE."

server_public="$(vpn_exec wg show wg0 public-key | tr -d '\r')"
private_key="$(vpn_exec wg genkey | tr -d '\r')"
public_key="$(printf '%s\n' "$private_key" | vpn_exec_in wg pubkey | tr -d '\r')"
[ -n "$server_public" ] && [ -n "$private_key" ] && [ -n "$public_key" ] || vpn_die "Could not make the keys. Is the VPN running? (deploy/tl ps vpn)"

umask 077
mkdir -p "$VPN_PEERS_DIR"
{
    echo "# $name, added $(date -u '+%Y-%m-%d %H:%M UTC') by ${SUDO_USER:-${USER:-unknown}}"
    echo "[Peer]"
    echo "PublicKey = $public_key"
    echo "AllowedIPs = $address/32"
} > "$peer_file"

if ! vpn_exec vpn-reload; then
    rm -f "$peer_file"
    vpn_die "The VPN did not take the new person; nothing was changed."
fi

client_config="[Interface]
# TastyLife admin VPN: $name
PrivateKey = $private_key
Address = $address/32
DNS = $VPN_SERVER_IP

[Peer]
PublicKey = $server_public
Endpoint = $VPN_ENDPOINT:$VPN_PORT
# Only the admin console goes through the VPN; everything else as usual.
AllowedIPs = $VPN_SERVER_IP/32
PersistentKeepalive = 25"

if [ -n "$output" ]; then
    (umask 077 && printf '%s\n' "$client_config" > "$output")
    echo "Saved the settings to $output (only you can read it). Send it safely and delete it afterwards."
fi

echo
echo "=== Settings for $name (address $address) ==="
echo "Shown once: they hold the device's private key, which the server does not keep."
echo
printf '%s\n' "$client_config"
echo

if (( qr )); then
    echo "=== QR code: WireGuard app on the phone > + > Scan from QR code ==="
    printf '%s\n' "$client_config" | vpn_exec_in qrencode -t ansiutf8 || echo "(No QR code: qrencode did not run. Use the text above.)"
fi

echo
echo "Done. $name can now open https://$VPN_ADMIN_NAME while connected to the VPN."
