#!/usr/bin/env bash
#
# Start PostgreSQL with a server certificate (owner's security review, G-71).
#
# The first start makes a private key and a self-signed certificate in the
# postgres-tls volume; later starts reuse them. Connections are then
# encrypted (the API uses DB_SSLMODE=require). The certificate is not signed
# by anyone the clients know, so it protects against listening, not against
# a machine pretending to be the database on the private Docker network; for
# that, put a CA-signed certificate in the volume and set DB_SSLMODE=verify-full
# with DB_SSLROOTCERT (docs/security/encryption.md).
set -euo pipefail

tls_dir="${TL_TLS_DIR:-/var/lib/postgresql/tls}"

if [ "$(id -u)" = 0 ]; then
    mkdir -p "$tls_dir"
    if [ ! -s "$tls_dir/server.key" ] || [ ! -s "$tls_dir/server.crt" ]; then
        echo "tl-entrypoint: making the server certificate in $tls_dir"
        openssl req -new -x509 -nodes -days 3650 \
            -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 \
            -subj "/CN=postgres" -addext "subjectAltName=DNS:postgres,DNS:localhost" \
            -keyout "$tls_dir/server.key" -out "$tls_dir/server.crt" 2>/dev/null
    fi
    chown -R postgres:postgres "$tls_dir"
    chmod 700 "$tls_dir"
    chmod 600 "$tls_dir/server.key"
    chmod 644 "$tls_dir/server.crt"
fi

exec docker-entrypoint.sh "$@"
