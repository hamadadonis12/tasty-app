# TastyLife API - one image, several roles.
#
# The same image runs as the PHP-FPM application, the queue worker, the
# scheduler and the one-off migration job; only the command differs (see
# docker-compose.yml). A separate small nginx image, built from the `web`
# stage at the bottom, serves static files and passes PHP to FPM.
#
# Debian-based on purpose. The H3 library is built against glibc, and an Alpine
# image loads PHP fine and then fails at the first dispatch call with a library
# error that looks nothing like its cause.
#
# Versions are pinned to a minor release and a Debian release. Pinning to an
# image digest as well is the job of the registry pipeline that builds this,
# so a rebuild cannot silently pick up a different base.

ARG PHP_VERSION=8.4
ARG DEBIAN_RELEASE=bookworm
ARG H3_VERSION=4.5.0

# ---------------------------------------------------------------------------
# H3, built from source. Build tools stay in this stage and never reach the
# runtime image.
# ---------------------------------------------------------------------------
FROM debian:${DEBIAN_RELEASE}-slim AS h3
ARG H3_VERSION
RUN apt-get update && apt-get install -y --no-install-recommends \
        ca-certificates git cmake build-essential \
    && git clone --depth 1 --branch "v${H3_VERSION}" https://github.com/uber/h3.git /tmp/h3 \
    && cmake -S /tmp/h3 -B /tmp/h3/build \
        -DCMAKE_BUILD_TYPE=Release -DBUILD_SHARED_LIBS=ON \
        -DBUILD_TESTING=OFF -DENABLE_FORMAT=OFF -DENABLE_LINTING=OFF \
    && cmake --build /tmp/h3/build -j"$(nproc)" \
    && cmake --install /tmp/h3/build --prefix /opt/h3

# ---------------------------------------------------------------------------
# Composer dependencies, production only.
# ---------------------------------------------------------------------------
FROM composer:2.8 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-interaction --prefer-dist --no-progress --ignore-platform-reqs
COPY . .
RUN composer dump-autoload --optimize --classmap-authoritative --no-dev

# ---------------------------------------------------------------------------
# The PHP runtime.
# ---------------------------------------------------------------------------
FROM php:${PHP_VERSION}-fpm-${DEBIAN_RELEASE} AS app

# Build dependencies for the extensions are installed and removed in the same
# layer, so the image keeps the shared libraries and not the compilers.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        libpq5 libzip4 libpng16-16 libjpeg62-turbo libwebp7 libffi8 \
        librdkafka1 \
        libpq-dev libzip-dev libpng-dev libjpeg-dev libwebp-dev libffi-dev; \
    docker-php-ext-configure gd --with-jpeg --with-webp; \
    docker-php-ext-install -j"$(nproc)" pdo_pgsql zip gd exif pcntl ffi opcache; \
    apt-get purge -y --auto-remove libpq-dev libzip-dev libpng-dev libjpeg-dev libwebp-dev libffi-dev; \
    rm -rf /var/lib/apt/lists/*

COPY --from=h3 /opt/h3/lib/libh3.so* /usr/local/lib/
RUN ldconfig
ENV H3_LIBRARY_PATH=/usr/local/lib/libh3.so
# Kafka through FFI, like H3 (push notifications; see config/services.php).
ENV KAFKA_LIBRARY_PATH=librdkafka.so.1

# FFI must be enabled for the SAPI that serves requests. The default,
# "preload", allows it under the CLI and blocks it under FPM, which makes a
# container whose tests pass answer 503 to every dispatch request.
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-tastylife.ini
COPY docker/fpm.conf /usr/local/etc/php-fpm.d/zz-tastylife.conf

WORKDIR /app
COPY --from=vendor --chown=www-data:www-data /app /app

# Writable only where Laravel writes. Everything else stays owned by root, so
# a compromised process cannot rewrite the application it is running.
RUN chown -R root:root /app \
    && chown -R www-data:www-data /app/storage /app/bootstrap/cache \
    && chmod +x /app/docker-entrypoint.sh

USER www-data

ENTRYPOINT ["/app/docker-entrypoint.sh"]
CMD ["php-fpm"]

# ---------------------------------------------------------------------------
# nginx in front of FPM: static files directly, everything else to PHP.
# ---------------------------------------------------------------------------
# The unprivileged variant: listens on 8080 and runs as a non-root user.
FROM nginxinc/nginx-unprivileged:1.27-alpine AS web
COPY docker/nginx.conf /etc/nginx/conf.d/default.conf
COPY --from=vendor /app/public /app/public
