#!/usr/bin/env bash
#
# Applies the list of people (deploy/vpn/peers/*.conf) to the running VPN
# without disconnecting anyone else. Run by deploy/vpn/add-user.sh and
# remove-user.sh after they change the list, and by the container at start.
set -euo pipefail

IFACE=wg0
PEERS_DIR="${VPN_PEERS_DIR:-/etc/tastylife-vpn/peers}"
CONF=/run/tastylife-vpn/wg0.conf

[ -n "${WG_SERVER_PRIVATE_KEY:-}" ] || { echo "WG_SERVER_PRIVATE_KEY is not set." >&2; exit 1; }

umask 077
mkdir -p "$(dirname "$CONF")"
{
    echo "[Interface]"
    echo "PrivateKey = $WG_SERVER_PRIVATE_KEY"
    echo "ListenPort = ${WG_PORT:-51820}"
    for peer in "$PEERS_DIR"/*.conf; do
        [ -f "$peer" ] || continue
        echo
        cat "$peer"
    done
} > "$CONF.new"
mv "$CONF.new" "$CONF"

# syncconf adds new people and removes the ones no longer listed; everyone
# else stays connected.
wg syncconf "$IFACE" "$CONF"

if [ "${1:-}" != "--quiet" ]; then
    echo "VPN updated: $(wg show "$IFACE" peers | wc -l) people."
fi
