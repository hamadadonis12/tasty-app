#!/usr/bin/env bash
#
# Starts the admin VPN (docs/ops/admin-vpn.md).
#
# Runs on the server's own network (compose: network_mode host), so:
#   - the tunnel, wg0, is an interface of the server itself, with the first
#     address of ADMIN_VPN_RANGE (10.8.0.1 by default);
#   - a laptop or phone on the VPN opens the admin console at that address.
#     A tiny name server on it answers ADMIN_HOST with that address, so the
#     usual https://<admin host> works and goes through the tunnel;
#   - the request reaches Caddy through the port Docker already publishes,
#     still carrying the person's VPN address (10.8.0.x), which Caddy lets
#     into the admin console.
#
# The firewall rules added here let people on the VPN reach Caddy (ports 80
# and 443) and the name server, and nothing else on the server or the Docker
# network: no SSH, no database, no other person on the VPN. They are removed
# again when the container stops.
set -euo pipefail

say() { echo "[vpn] $*"; }
die() { echo "[vpn] ERROR: $*" >&2; exit 1; }

IFACE=wg0
RANGE="${ADMIN_VPN_RANGE:-10.8.0.0/24}"
PORT="${WG_PORT:-51820}"
PEERS_DIR="${VPN_PEERS_DIR:-/etc/tastylife-vpn/peers}"
RUN_DIR=/run/tastylife-vpn
CHAIN_IN=TL-VPN-IN
CHAIN_FWD=TL-VPN-FWD

[ -n "${WG_SERVER_PRIVATE_KEY:-}" ] || die "WG_SERVER_PRIVATE_KEY is not set. deploy/release.sh creates it; or add it to the settings by hand (docs/ops/admin-vpn.md)."
[[ "$PORT" =~ ^[0-9]+$ ]] || die "WG_PORT must be a port number, not '$PORT'."

# --- The address range -------------------------------------------------------

ip2int() {
    local IFS=. a b c d
    read -r a b c d <<<"$1"
    echo $(( (a << 24) | (b << 16) | (c << 8) | d ))
}
int2ip() {
    local n="$1"
    echo "$(( (n >> 24) & 255 )).$(( (n >> 16) & 255 )).$(( (n >> 8) & 255 )).$(( n & 255 ))"
}

[[ "$RANGE" =~ ^([0-9]{1,3}\.){3}[0-9]{1,3}/([0-9]{1,2})$ ]] || die "ADMIN_VPN_RANGE must be an IPv4 range such as 10.8.0.0/24, not '$RANGE'."
PREFIX="${RANGE#*/}"
(( PREFIX >= 16 && PREFIX <= 29 )) || die "ADMIN_VPN_RANGE must be between a /16 and a /29."
NETWORK=$(( $(ip2int "${RANGE%/*}") & (0xFFFFFFFF << (32 - PREFIX)) & 0xFFFFFFFF ))
SERVER_IP="$(int2ip $(( NETWORK + 1 )))"

# The admin console's name, without "https://" or a port.
ADMIN_NAME="${ADMIN_HOST:-}"
ADMIN_NAME="${ADMIN_NAME#http://}"
ADMIN_NAME="${ADMIN_NAME#https://}"
ADMIN_NAME="${ADMIN_NAME%%/*}"
ADMIN_NAME="${ADMIN_NAME%%:*}"
[ -n "$ADMIN_NAME" ] || die "ADMIN_HOST is not set."

# --- Firewall tools ------------------------------------------------------------

# Docker writes its rules with one of two iptables back ends; ours must go to
# the same one, or they would sit in a table nobody reads.
IPT=iptables
for candidate in iptables-nft iptables-legacy; do
    if command -v "$candidate" >/dev/null 2>&1 && "$candidate" -w -S DOCKER-USER >/dev/null 2>&1; then
        IPT="$candidate"
        break
    fi
done
"$IPT" -w -S DOCKER-USER >/dev/null 2>&1 || die "Docker's DOCKER-USER firewall chain was not found. Is Docker running with its firewall rules on (the default)?"
say "firewall: $IPT"

firewall_down() {
    "$IPT" -w -D INPUT -j "$CHAIN_IN" 2>/dev/null || true
    "$IPT" -w -D DOCKER-USER -j "$CHAIN_FWD" 2>/dev/null || true
    for chain in "$CHAIN_IN" "$CHAIN_FWD"; do
        "$IPT" -w -F "$chain" 2>/dev/null || true
        "$IPT" -w -X "$chain" 2>/dev/null || true
    done
}

firewall_up() {
    firewall_down
    "$IPT" -w -N "$CHAIN_IN"
    "$IPT" -w -N "$CHAIN_FWD"

    # Into the server itself: WireGuard's own port from anywhere; from the
    # tunnel only the name server.
    "$IPT" -w -A "$CHAIN_IN" -p udp --dport "$PORT" -j ACCEPT
    "$IPT" -w -A "$CHAIN_IN" -i "$IFACE" -m conntrack --ctstate RELATED,ESTABLISHED -j ACCEPT
    "$IPT" -w -A "$CHAIN_IN" -i "$IFACE" -d "$SERVER_IP" -p udp --dport 53 -j ACCEPT
    "$IPT" -w -A "$CHAIN_IN" -i "$IFACE" -d "$SERVER_IP" -p tcp --dport 53 -j ACCEPT
    "$IPT" -w -A "$CHAIN_IN" -i "$IFACE" -j DROP
    "$IPT" -w -I INPUT 1 -j "$CHAIN_IN"

    # Through the server: only to the ports Docker publishes for Caddy (the
    # connection was redirected by Docker, "DNAT"); never straight to a
    # container's own address, nor to another person on the VPN.
    "$IPT" -w -A "$CHAIN_FWD" -i "$IFACE" -m conntrack --ctstate RELATED,ESTABLISHED -j RETURN
    "$IPT" -w -A "$CHAIN_FWD" -i "$IFACE" -m conntrack --ctstate DNAT -p tcp -m multiport --dports 80,443 -j RETURN
    "$IPT" -w -A "$CHAIN_FWD" -i "$IFACE" -m conntrack --ctstate DNAT -p udp --dport 443 -j RETURN
    "$IPT" -w -A "$CHAIN_FWD" -i "$IFACE" -j DROP
    "$IPT" -w -I DOCKER-USER 1 -j "$CHAIN_FWD"
}

# --- Start and stop ----------------------------------------------------------------

DNS_PID=""
stop() {
    say "stopping"
    [ -n "$DNS_PID" ] && kill "$DNS_PID" 2>/dev/null || true
    firewall_down
    # On the server's own network the interface would outlive the container.
    ip link del "$IFACE" 2>/dev/null || true
    exit 0
}
trap stop TERM INT

# Whatever a previous run that did not stop cleanly left behind.
ip link del "$IFACE" 2>/dev/null || true

mkdir -p "$RUN_DIR"
chmod 700 "$RUN_DIR"

ip link add "$IFACE" type wireguard || die "Could not create the WireGuard interface. The server's Linux needs WireGuard (kernel 5.6 or later; Ubuntu 22.04 and 24.04 have it)."
ip address add "$SERVER_IP/$PREFIX" dev "$IFACE"
/usr/local/bin/vpn-reload --quiet
ip link set "$IFACE" up
firewall_up

say "listening on UDP $PORT; the server is $SERVER_IP in $RANGE; $ADMIN_NAME -> $SERVER_IP for people on the VPN"
say "people: $(find "$PEERS_DIR" -maxdepth 1 -name '*.conf' 2>/dev/null | wc -l)"

# The name server, only on the tunnel's address. Everything but the admin
# console's name is asked of the server's usual name servers.
dnsmasq --keep-in-foreground --no-hosts --bind-interfaces --listen-address="$SERVER_IP" \
    --except-interface=lo --host-record="$ADMIN_NAME,$SERVER_IP" --local="/$ADMIN_NAME/" \
    --cache-size=500 --log-facility=- &
DNS_PID=$!

wait "$DNS_PID" || true
echo "[vpn] ERROR: the name server stopped; closing the VPN so it is restarted whole" >&2
DNS_PID=""
firewall_down
ip link del "$IFACE" 2>/dev/null || true
exit 1
