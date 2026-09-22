# TastyLife API
#
# Debian-based on purpose. The H3 bindings ship prebuilt shared libraries that
# are linked against glibc, so an Alpine image loads PHP fine and then fails at
# the first dispatch call with a library error that looks nothing like its
# cause. Building H3 from source against musl is possible; silently shipping an
# image where dispatch cannot work is not.

FROM php:8.3-cli-bookworm AS base

RUN apt-get update && apt-get install -y --no-install-recommends \
        git unzip libpq-dev libzip-dev \
        # cmake and build-essential are here for the H3 source build below.
        cmake build-essential \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql zip \
    && rm -rf /var/lib/apt/lists/*

# ---------------------------------------------------------------------------
# H3, built from source and installed system-wide.
#
# The composer package bundles a prebuilt libh3.so and would usually find it
# on its own. It is built explicitly here anyway, for two reasons: the bundled
# binary is chosen by PHP_OS_FAMILY and architecture rather than by libc, and a
# dependency this load-bearing should be visible in the image rather than
# arriving inside a vendor directory. H3_LIBRARY_PATH then points at a known
# file instead of relying on detection.
# ---------------------------------------------------------------------------
ARG H3_VERSION=4.2.1
RUN git clone --depth 1 --branch "v${H3_VERSION}" https://github.com/uber/h3.git /tmp/h3 \
    && cmake -S /tmp/h3 -B /tmp/h3/build \
        -DCMAKE_BUILD_TYPE=Release \
        -DBUILD_SHARED_LIBS=ON \
        -DBUILD_TESTING=OFF \
        -DENABLE_FORMAT=OFF \
        -DENABLE_LINTING=OFF \
    && cmake --build /tmp/h3/build -j"$(nproc)" \
    && cmake --install /tmp/h3/build \
    && ldconfig \
    && rm -rf /tmp/h3

ENV H3_LIBRARY_PATH=/usr/local/lib/libh3.so

# ---------------------------------------------------------------------------
# FFI must be enabled for the SAPI that serves requests.
#
# ffi.enable defaults to "preload", which permits FFI under the CLI and blocks
# it everywhere else. The effect is a container whose test suite and artisan
# commands work perfectly while every served dispatch request answers 503.
# `artisan dispatch:check` fails loudly if this is ever lost.
# ---------------------------------------------------------------------------
RUN printf 'ffi.enable=1\n' > /usr/local/etc/php/conf.d/zz-ffi.ini \
    && printf 'opcache.enable=1\nopcache.validate_timestamps=0\n' > /usr/local/etc/php/conf.d/zz-opcache.ini

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-interaction --prefer-dist --no-progress

COPY . .
RUN composer dump-autoload --optimize --no-dev

# Fails the container rather than serving traffic that cannot dispatch.
HEALTHCHECK --interval=30s --timeout=10s --start-period=20s --retries=3 \
    CMD php artisan dispatch:check || exit 1

EXPOSE 8000

# The readiness check runs before the server starts, so a misconfigured image
# stops here with an explanation instead of failing one request at a time.
CMD ["sh", "-c", "php artisan dispatch:check && php artisan serve --host=0.0.0.0 --port=8000"]
