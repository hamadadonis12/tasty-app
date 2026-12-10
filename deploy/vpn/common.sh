#!/usr/bin/env bash
#
# Shared by deploy/vpn/add-user.sh and remove-user.sh. Sourced, not run.
#
# shellcheck shell=bash
# The VPN_* settings are read by the scripts that source this file.
# shellcheck disable=SC2034

vpn_die() {
    echo "ERROR: $*" >&2
    exit 1
}

vpn_ip2int() {
    local IFS=. a b c d
    read -r a b c d <<<"$1"
    echo $(( (a << 24) | (b << 16) | (c << 8) | d ))
}

vpn_int2ip() {
    local n="$1"
    echo "$(( (n >> 24) & 255 )).$(( (n >> 16) & 255 )).$(( (n >> 8) & 255 )).$(( n & 255 ))"
}

# Reads the settings and finds the running VPN.
vpn_init() {
    # shellcheck source=deploy/lib.sh
    source "$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/lib.sh"
    tl_resolve_env_file

    VPN_RANGE="$(tl_setting ADMIN_VPN_RANGE)"
    VPN_RANGE="${VPN_RANGE:-10.8.0.0/24}"
    VPN_PORT="$(tl_setting WG_PORT)"
    VPN_PORT="${VPN_PORT:-51820}"
    VPN_PEERS_DIR="${VPN_PEERS_DIR:-$TL_ROOT/deploy/vpn/peers}"

    [[ "$VPN_RANGE" =~ ^([0-9]{1,3}\.){3}[0-9]{1,3}/([0-9]{1,2})$ ]] || vpn_die "ADMIN_VPN_RANGE must be an IPv4 range such as 10.8.0.0/24."
    VPN_PREFIX="${VPN_RANGE#*/}"
    (( VPN_PREFIX >= 16 && VPN_PREFIX <= 29 )) || vpn_die "ADMIN_VPN_RANGE must be between a /16 and a /29."
    VPN_NETWORK=$(( $(vpn_ip2int "${VPN_RANGE%/*}") & (0xFFFFFFFF << (32 - VPN_PREFIX)) & 0xFFFFFFFF ))
    VPN_SERVER_IP="$(vpn_int2ip $(( VPN_NETWORK + 1 )))"

    VPN_ADMIN_NAME="$(tl_setting ADMIN_HOST)"
    VPN_ADMIN_NAME="${VPN_ADMIN_NAME#http://}"
    VPN_ADMIN_NAME="${VPN_ADMIN_NAME#https://}"
    VPN_ADMIN_NAME="${VPN_ADMIN_NAME%%/*}"
    VPN_ADMIN_NAME="${VPN_ADMIN_NAME%%:*}"

    # Where devices connect to: WG_ENDPOINT, or the admin console's name
    # (it points at this server).
    VPN_ENDPOINT="$(tl_setting WG_ENDPOINT)"
    VPN_ENDPOINT="${VPN_ENDPOINT:-$VPN_ADMIN_NAME}"
    [ -n "$VPN_ENDPOINT" ] || vpn_die "Set ADMIN_HOST (or WG_ENDPOINT) in the settings."

    # Tests run the WireGuard tools through a stand-in (deploy/tests/vpn-test.sh).
    if [ -z "${TL_VPN_EXEC:-}" ]; then
        tl_compose_init
        [ -n "$(tl_service_ids vpn)" ] || vpn_die "The VPN is not running. Add vpn to COMPOSE_PROFILES and start it: deploy/tl up -d vpn (docs/ops/admin-vpn.md)."
    fi
}

# Runs a command in the VPN container (its WireGuard and QR tools), with
# this script's input passed on.
vpn_exec() {
    if [ -n "${TL_VPN_EXEC:-}" ]; then
        "$TL_VPN_EXEC" "$@"
    else
        "${TL_COMPOSE[@]}" exec -T vpn "$@"
    fi
}
vpn_exec_in() { vpn_exec "$@"; }

# The lowest address of the range nobody has yet (the first is the server's).
vpn_next_address() {
    local used=" " file ip n last
    for file in "$VPN_PEERS_DIR"/*.conf; do
        [ -f "$file" ] || continue
        ip="$(sed -n 's/^AllowedIPs *= *\([0-9.]*\)\/32.*/\1/p' "$file" | head -1)"
        [ -n "$ip" ] && used+="$ip "
    done
    last=$(( VPN_NETWORK + (1 << (32 - VPN_PREFIX)) - 2 ))
    for (( n = VPN_NETWORK + 2; n <= last; n++ )); do
        ip="$(vpn_int2ip "$n")"
        if [[ "$used" != *" $ip "* ]]; then
            echo "$ip"
            return 0
        fi
    done
    return 1
}

# Who has access, with the time each device last connected.
vpn_list() {
    local handshakes file name address key when
    handshakes="$(vpn_exec wg show wg0 latest-handshakes 2>/dev/null || true)"
    printf '%-40s %-16s %s\n' NAME ADDRESS "LAST CONNECTED"
    for file in "$VPN_PEERS_DIR"/*.conf; do
        [ -f "$file" ] || continue
        name="$(basename "$file" .conf)"
        address="$(sed -n 's/^AllowedIPs *= *\([0-9.]*\)\/32.*/\1/p' "$file" | head -1)"
        key="$(sed -n 's/^PublicKey *= *//p' "$file" | head -1)"
        when="$(awk -v k="$key" '$1 == k { print $2 }' <<<"$handshakes")"
        if [ -z "$when" ] || [ "$when" = 0 ]; then
            when="never"
        else
            when="$(date -u -d "@$when" '+%Y-%m-%d %H:%M UTC' 2>/dev/null || echo "$when")"
        fi
        printf '%-40s %-16s %s\n' "$name" "${address:-?}" "$when"
    done
}
