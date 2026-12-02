#!/bin/sh
# Container start-up, for every role this image plays.
#
# Migrations are NOT run here any more. Every container ran them on start, so
# three web replicas and a worker raced each other to migrate the same
# database. They now run once per deploy, in the `migrate` job, before any of
# these start.
set -e

# Cached here rather than at build time. Configuration depends on the
# environment, and so do the routes - the demo endpoints exist only in local
# and testing - so a cache baked into the image would carry the build
# machine's settings into whatever runs it.
php artisan config:cache >/dev/null
php artisan route:cache >/dev/null
php artisan event:cache >/dev/null

# Non-zero stops the container. Dispatch without H3 is not a degraded service,
# it is a broken one, and it must not look healthy. Skipped only for the
# migration job, which must be able to run before anything else is ready.
if [ "${SKIP_DISPATCH_CHECK:-false}" != "true" ]; then
    php artisan dispatch:check
fi

# Browser origins and cookie-session hosts are real addresses, not localhost
# (audit NF-078). Every role, the migration job included.
php artisan ops:check-origins

exec "$@"
