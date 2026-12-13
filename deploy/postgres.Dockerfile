# PostgreSQL for TastyLife: the official image, plus
#  - WAL-G, which copies every change to the off-site bucket as it happens,
#    for point-in-time recovery (tracker G-68, docs/ops/disaster-recovery.md);
#  - a server certificate made on first start, so the API, the workers and
#    the exporter talk to it encrypted (owner's security review, G-71).
#
# Built by deploy/release.sh like every other image, and in CI.
ARG PG_MAJOR=17
FROM postgres:${PG_MAJOR}-bookworm

# Pinned release and its published SHA-256 (the .sha256 file beside each
# release asset). The Ubuntu 22.04 build: its C library is older than
# bookworm's, so it runs here.
ARG WALG_VERSION=v3.0.11
ARG WALG_SHA256_AMD64=c321fd71a43553331a69dae5e96954fd3ccdb4978ff92da2365fa7109e6ef462
ARG WALG_SHA256_ARM64=6879f30f65147455cadffb04f4612fc6acde617abeb006b0f8ace14a95be505e
ARG TARGETARCH

# openssl makes the server certificate; ca-certificates lets WAL-G check the
# bucket's certificate; curl only for the download, removed after.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends ca-certificates openssl curl; \
    case "${TARGETARCH:-amd64}" in \
        amd64) asset=wal-g-pg-22.04-amd64; sum="$WALG_SHA256_AMD64" ;; \
        arm64) asset=wal-g-pg-22.04-aarch64; sum="$WALG_SHA256_ARM64" ;; \
        *) echo "No WAL-G build for ${TARGETARCH}" >&2; exit 1 ;; \
    esac; \
    curl -fsSL -o /tmp/wal-g.tar.gz "https://github.com/wal-g/wal-g/releases/download/${WALG_VERSION}/${asset}.tar.gz"; \
    echo "${sum}  /tmp/wal-g.tar.gz" | sha256sum -c -; \
    tar -xzf /tmp/wal-g.tar.gz -C /tmp; \
    install -m 0755 "/tmp/${asset}" /usr/local/bin/wal-g; \
    rm -rf /tmp/wal-g.tar.gz "/tmp/${asset}"; \
    apt-get purge -y --auto-remove curl; \
    rm -rf /var/lib/apt/lists/*

COPY postgres/tl-entrypoint.sh /usr/local/bin/tl-entrypoint.sh
COPY postgres/tl-walg.sh /usr/local/bin/tl-walg
COPY postgres/tl-wal-archive.sh /usr/local/bin/tl-wal-archive

# No USER line, on purpose (security review 13 Dec 2026; .trivyignore.yaml):
# tl-entrypoint.sh starts as root only to make and re-own the server
# certificate in its volume, then the official docker-entrypoint.sh switches
# to the postgres account (gosu) before the database starts. PostgreSQL
# itself refuses to run as root.
# nosemgrep (missing-user-entrypoint: see above)
ENTRYPOINT ["tl-entrypoint.sh"]
# nosemgrep (missing-user: see above)
CMD ["postgres"]
