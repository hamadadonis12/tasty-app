# The admin VPN (WireGuard), for the admin console only.
#
# Small on purpose: the WireGuard tools, the firewall tools (both kinds, as
# the server's Docker may use either; entrypoint.sh picks), a tiny name
# server so "the admin console's address" means "through the VPN" for people
# connected to it, and qrencode so deploy/vpn/add-user.sh can show a phone a
# QR code. WireGuard itself is part of the Linux kernel (5.6 and later), so
# nothing here runs the tunnel's encryption: the container only sets it up.
#
# Built on the server by `deploy/tl build vpn` (deploy/release.sh does it when
# the "vpn" profile is on). docs/ops/admin-vpn.md explains the whole set-up.
FROM alpine:3.22

RUN apk add --no-cache \
        bash \
        dnsmasq \
        iproute2 \
        iptables \
        iptables-legacy \
        libqrencode-tools \
        wireguard-tools-wg

COPY entrypoint.sh /usr/local/bin/vpn-entrypoint
COPY reload.sh /usr/local/bin/vpn-reload
RUN chmod 755 /usr/local/bin/vpn-entrypoint /usr/local/bin/vpn-reload

HEALTHCHECK --interval=30s --timeout=5s --start-period=10s \
    CMD wg show wg0 >/dev/null 2>&1 || exit 1

# Runs as root, on purpose (security review 13 Dec 2026; .trivyignore.yaml):
# it creates the WireGuard interface and the firewall rules, which need
# root with NET_ADMIN (compose gives only that capability).
# nosemgrep (missing-user-entrypoint: see above)
ENTRYPOINT ["/usr/local/bin/vpn-entrypoint"]
