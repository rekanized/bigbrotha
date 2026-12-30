FROM php:8.5-fpm-trixie AS php-base

FROM php-base AS mediamtx

ARG MEDIAMTX_VERSION=1.21.4
ARG MEDIAMTX_SHA256_AMD64=be0c05d9c8af8338116977e7f1c3fcb409fbf882075e5ab075cf8baad76a59d2
ARG MEDIAMTX_SHA256_ARM64=47784081da54c0608ea4dc359f5cfb19880209434769c532b3ed3a67ea99c29d
ARG TARGETARCH

RUN set -eux; \
    target_arch="${TARGETARCH:-$(dpkg --print-architecture)}"; \
    case "$target_arch" in \
        amd64) mediamtx_sha256="$MEDIAMTX_SHA256_AMD64" ;; \
        arm64) mediamtx_sha256="$MEDIAMTX_SHA256_ARM64" ;; \
        *) echo "Unsupported MediaMTX architecture: ${target_arch}" >&2; exit 1 ;; \
    esac; \
    archive="mediamtx_v${MEDIAMTX_VERSION}_linux_${target_arch}.tar.gz"; \
    curl -fsSL --retry 3 --retry-all-errors \
        "https://github.com/bluenviron/mediamtx/releases/download/v${MEDIAMTX_VERSION}/${archive}" \
        -o "/tmp/${archive}"; \
    echo "${mediamtx_sha256}  /tmp/${archive}" | sha256sum -c -; \
    mkdir -p /tmp/mediamtx; \
    tar -xzf "/tmp/${archive}" -C /tmp/mediamtx; \
    install -m 0755 /tmp/mediamtx/mediamtx /usr/local/bin/mediamtx; \
    install -Dm 0644 /tmp/mediamtx/LICENSE /usr/share/doc/mediamtx/LICENSE

FROM php-base AS runtime

# PHP is compiled into the base image; apt upgrades cannot update it.
RUN php -r 'exit(version_compare(PHP_VERSION, "8.5.13", ">=") ? 0 : 1);'

ENV APP_ROOT=/app

# Each release refreshes Debian packages once for all image targets.
ARG PACKAGE_REFRESH

RUN apt-get update \
    && apt-get upgrade -y \
    && apt-get install -y --no-install-recommends \
        ffmpeg \
        gosu \
        libpq-dev \
        libzip-dev \
        nginx-light \
        procps \
        smbclient \
        supervisor \
    && dpkg --compare-versions "$(dpkg-query -W -f='${Version}' nginx-light)" ge 1.26.3-3+deb13u11 \
    && docker-php-ext-install -j"$(nproc)" \
        bcmath \
        pcntl \
        pdo_pgsql \
        zip \
    && apt-mark manual libpq5 libzip5 \
    && apt-get purge -y --auto-remove \
        $PHPIZE_DEPS libc6-dev libpq-dev libzip-dev \
    && rm -rf /var/lib/apt/lists/* \
    && php -r 'foreach (["bcmath", "mbstring", "pcntl", "pdo_pgsql", "xml", "zip"] as $extension) { if (!extension_loaded($extension)) { exit(1); } }'

COPY --from=mediamtx /usr/local/bin/mediamtx /usr/local/bin/mediamtx
COPY --from=mediamtx /usr/share/doc/mediamtx/LICENSE /usr/share/doc/mediamtx/LICENSE
COPY docker/php-production.ini /usr/local/etc/php/conf.d/zz-production.ini
COPY docker/php-fpm-production.conf /usr/local/etc/php-fpm.d/zz-production.conf
COPY docker/nginx/nginx.conf /etc/nginx/nginx.conf
COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY docker/supervisor/app.conf /etc/supervisor/app.conf
COPY docker/supervisor/background.conf /etc/supervisor/background.conf

WORKDIR /app

FROM runtime AS dependencies

ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_CACHE_DIR=/tmp/composer-cache
# The locked Icewind SMB packages ship as Git repositories.
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock ./

RUN --mount=type=cache,target=/tmp/composer-cache \
    composer install --no-dev --no-autoloader --prefer-dist --no-interaction --no-progress --no-scripts

FROM dependencies AS vendor-production

# Only these application directories participate in production autoloading.
COPY app ./app
COPY database ./database

RUN rm -rf vendor/icewind/*/.git \
    && composer dump-autoload \
        --no-dev \
        --classmap-authoritative \
        --no-interaction \
        --no-scripts

FROM runtime AS application

ENV APP_ENV=production \
    APP_DEBUG=false \
    APP_KEY_FILE=/app/bootstrap-persist/app.key \
    CACHE_STORE=database \
    CAMERA_RECORDING_WORKER_PROCESSES=2 \
    DB_CONNECTION=pgsql \
    DB_HOST=database \
    DB_PORT=5432 \
    LOG_CHANNEL=stderr \
    MEDIAMTX_AUTH_CALLBACK_URL=http://app:8080/relay/auth/mediamtx \
    MEDIAMTX_MANAGED_EXTERNALLY=true \
    QUEUE_CONNECTION=database \
    SESSION_DRIVER=database

# Ship deployment files with the image so installation needs only Docker Hub.
COPY docker-compose.yml .env.example /usr/share/bigbrotha/

COPY --from=vendor-production /app/ ./
COPY artisan ./
COPY LICENSE THIRD_PARTY_NOTICES.md ./
COPY bootstrap ./bootstrap
COPY config ./config
COPY public ./public
COPY resources ./resources
COPY routes ./routes

RUN mkdir -p \
        bootstrap/cache \
        storage/app/private/ffmpeg-temp \
        storage/app/private/mediamtx \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
    && php artisan package:discover --ansi \
    && chown -R www-data:www-data bootstrap/cache storage

COPY --chmod=0755 docker/entrypoint.sh /usr/local/bin/container-entrypoint
COPY --chmod=0755 docker/healthcheck.sh /usr/local/bin/healthcheck
COPY --chmod=0755 docker/healthcheck-app.sh /usr/local/bin/healthcheck-app
COPY --chmod=0755 docker/healthcheck-background.sh /usr/local/bin/healthcheck-background
COPY --chmod=0755 docker/healthcheck-relay.sh /usr/local/bin/healthcheck-relay
COPY --chmod=0755 docker/run-app.sh /usr/local/bin/run-app
COPY --chmod=0755 docker/run-background.sh /usr/local/bin/run-background
COPY --chmod=0755 docker/run-relay.sh /usr/local/bin/run-relay
COPY --chmod=0755 docker/run-worker.sh /usr/local/bin/run-worker
COPY --chmod=0755 docker/run-scheduler.sh /usr/local/bin/run-scheduler

HEALTHCHECK --interval=30s --timeout=10s --start-period=90s --retries=3 CMD ["/usr/local/bin/healthcheck"]

# All image roles run Supervisor or MediaMTX, rather than PHP-FPM as PID 1.
STOPSIGNAL SIGTERM
ENTRYPOINT ["container-entrypoint"]
CMD ["run-app"]

FROM dependencies AS test

RUN php -r 'exit(extension_loaded("pdo_sqlite") ? 0 : 1);' \
    && composer validate --strict --no-check-publish \
    && composer audit --locked
RUN --mount=type=cache,target=/tmp/composer-cache \
    composer install --no-autoloader --prefer-dist --no-interaction --no-progress --no-scripts

COPY . .

RUN sed 's|^APP_URL=$|APP_URL=http://localhost:8080|' .env.example > .env \
    && mkdir -p bootstrap/cache storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs \
    && composer dump-autoload --no-interaction

CMD ["php", "artisan", "test"]

FROM application AS development

ENV COMPOSER_ALLOW_SUPERUSER=1
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && rm -rf /var/lib/apt/lists/* \
    && sed -i 's/open_file_cache max=1000 inactive=60s;/open_file_cache off;/' /etc/nginx/nginx.conf \
    && sed -i 's/expires 1h;/expires -1;/' /etc/nginx/conf.d/default.conf

COPY docker/php-development.ini /usr/local/etc/php/conf.d/zzz-development.ini

FROM application AS final

ARG APP_VERSION=dev
ARG VCS_REF=unknown
ARG BUILD_DATE=unknown

LABEL org.opencontainers.image.title="BigBrotha Laravel application" \
      org.opencontainers.image.description="Laravel camera operations application with ffmpeg and MediaMTX" \
      org.opencontainers.image.source="https://github.com/rekanized/bigbrotha" \
      org.opencontainers.image.licenses="MIT" \
      org.opencontainers.image.version="$APP_VERSION" \
      org.opencontainers.image.revision="$VCS_REF" \
      org.opencontainers.image.created="$BUILD_DATE"
