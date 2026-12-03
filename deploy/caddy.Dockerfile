# Caddy with per-address rate limits (audit G-72). The stock image has no rate
# limiting; this adds the module maintained by Caddy's author.
#
# Built by deploy/release.sh like every other image, and in CI, where the
# Caddyfile is validated with it and deploy/tests/caddy-test.sh runs.
ARG CADDY_VERSION=2.10.2

FROM caddy:${CADDY_VERSION}-builder AS builder
# Pinned to a commit: the last tag predates Caddy 2.10.
RUN xcaddy build \
    --with github.com/mholt/caddy-ratelimit@5625512f24f6f59d6f64fb3aafe5eecff0b286db

FROM caddy:${CADDY_VERSION}
COPY --from=builder /usr/bin/caddy /usr/bin/caddy
COPY Caddyfile /etc/caddy/Caddyfile
COPY caddy /etc/caddy/conf.d
