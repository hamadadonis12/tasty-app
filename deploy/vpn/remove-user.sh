#!/usr/bin/env bash
#
# Take a device off the admin VPN, e.g. when someone leaves
# (docs/ops/admin-vpn.md).
#
#   deploy/vpn/remove-user.sh <name>
#   deploy/vpn/remove-user.sh --list        who has access, and when each
#                                           device last connected
#
# The device is cut off at once, even if it is connected now. Removing
# someone from the VPN does not end their admin console account: suspend or
# remove that in the console (Accounts) too.
set -euo pipefail

usage() { sed -n '3,12p' "$0" | sed 's/^# \{0,1\}//'; exit "${1:-0}"; }

[ $# -eq 1 ] || usage 1
case "$1" in -h|--help) usage 0 ;; esac

# shellcheck source=deploy/vpn/common.sh
source "$(dirname "$0")/common.sh"
vpn_init

if [ "$1" = "--list" ]; then
    vpn_list
    exit 0
fi

name="$1"
[[ "$name" =~ ^[a-z0-9][a-z0-9._-]{0,39}$ ]] || vpn_die "No such name: $name"
peer_file="$VPN_PEERS_DIR/$name.conf"
[ -f "$peer_file" ] || vpn_die "$name has no access (deploy/vpn/remove-user.sh --list shows who has)."

saved="$(cat "$peer_file")"
rm -f "$peer_file"

if ! vpn_exec vpn-reload; then
    printf '%s\n' "$saved" > "$peer_file"
    chmod 600 "$peer_file"
    vpn_die "The VPN did not take the change; $name still has access. Is the VPN running? (deploy/tl ps vpn)"
fi

echo "Removed $name: that device can no longer connect."
echo "If the person left, also remove or suspend their admin console account (Accounts)."
