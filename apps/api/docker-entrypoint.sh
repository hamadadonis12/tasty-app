#!/bin/sh
# Container start-up.
#
# Migrations and the readiness check run before the server, so a container that
# cannot dispatch refuses to start rather than accepting traffic and failing
# one request at a time.
set -e

php artisan migrate --force

if [ "${DEMO_SEED_ON_BOOT:-false}" = "true" ]; then
    php artisan demo:seed
fi

# Non-zero here stops the container. That is intended: dispatch without H3 is
# not a degraded service, it is a broken one, and it must not look healthy.
php artisan dispatch:check

exec "$@"
