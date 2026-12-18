# syntax=docker/dockerfile:1
#
# mailcow REST API v2 container image (research R1, R23).
#
#   base        php-fpm 8.5 with the runtime extensions, non-root (uid 82)
#   dev         base plus the toolchain (Composer, Node, database and Redis clients, pcov)
#   assets      the bundled contract and the Swagger UI assets (Node)
#   vendor      the application with its production dependencies (without the dev toolchain)
#   production  the deployable image: read-only root filesystem, php-fpm on port 9000
#
# Build context: the repository root (`docker build -f docker/php/Dockerfile .`).

# The digest is pinned in the FROM line itself. Dependabot proposes a new digest when the 8.5
# tag moves, which is how PHP's security releases arrive; it does not follow a pin kept in an
# ARG, and that left the image on PHP 8.4.27 through two security releases.
FROM php:8.5-fpm-alpine@sha256:63f9ff562ce08e04f67ea19cf55d278e27a2995d0b452528f339627a74af2c7f AS base

# ldap (feature 012, research R2): the LDAP identity provider. libldap and the CA bundle stay at
# runtime; openldap-dev is only needed to compile the extension.
RUN set -eux; \
    apk upgrade --no-cache; \
    apk add --no-cache icu-libs libldap ca-certificates; \
    # Feature 013 (research R3, R27): GD decodes uploaded raster logos to check that they are valid
    # images (legacy uses Imagick). Only libpng and libjpeg-turbo stay at runtime.
    apk add --no-cache libpng libjpeg-turbo; \
    apk add --no-cache --virtual .build-deps $PHPIZE_DEPS icu-dev linux-headers openldap-dev libpng-dev libjpeg-turbo-dev zlib-dev; \
    docker-php-ext-configure gd --with-jpeg; \
    docker-php-ext-install -j"$(nproc)" pdo_mysql intl ldap gd; \
    php -m | grep -qi '^gd$'; \
    # OPcache is part of PHP itself since 8.5; install it only where it is not.
    if ! php -m | grep -qi '^Zend OPcache$'; then docker-php-ext-install opcache; fi; \
    apk del .build-deps

# Keep extension versions in separate layers: updating one does not recompile the core extensions.
ARG PHPREDIS_VERSION=6.3.0
RUN set -eux; \
    apk add --no-cache --virtual .build-deps $PHPIZE_DEPS linux-headers; \
    pecl install "redis-${PHPREDIS_VERSION}"; \
    docker-php-ext-enable redis; \
    apk del .build-deps; \
    rm -rf /tmp/pear ~/.pearrc

# Feature 006: the legacy MIME parser needs mailparse (PHP-3.01).
ARG MAILPARSE_VERSION=3.2.2
RUN set -eux; \
    apk add --no-cache --virtual .build-deps $PHPIZE_DEPS; \
    pecl install "mailparse-${MAILPARSE_VERSION}"; \
    docker-php-ext-enable mailparse; \
    php -m | grep -qi '^mailparse$'; \
    apk del .build-deps; \
    rm -rf /tmp/pear ~/.pearrc

# Python validates Fail2Ban regexes and quarantine templates. Updating its security floor must
# not invalidate the expensive PHP compilation layers above (CVE-2026-115557).
ARG PYTHON_MIN_VERSION=3.14.10-r0
ARG LIBEXPAT_MIN_VERSION=2.10.0-r0
ARG LIBXML2_MIN_VERSION=2.13.9-r5
ARG BUSYBOX_MIN_VERSION=1.37.0-r32
ARG OPENSSL_MIN_VERSION=3.5.10-r0
ARG SQLITE_MIN_VERSION=3.54.1-r0
RUN set -eux; \
    apk upgrade --no-cache; \
    apk add --no-cache "python3>=${PYTHON_MIN_VERSION}" "libexpat>=${LIBEXPAT_MIN_VERSION}" "libxml2>=${LIBXML2_MIN_VERSION}" \
        "busybox>=${BUSYBOX_MIN_VERSION}" "openssl>=${OPENSSL_MIN_VERSION}" "sqlite-libs>=${SQLITE_MIN_VERSION}" \
        py3-jinja2 py3-markupsafe py3-html2text; \
    python3 -I -c "import re, json, jinja2.sandbox, html2text"

COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-restv2.ini
COPY docker/php/php-fpm.conf /usr/local/etc/php-fpm.d/zz-restv2.conf

WORKDIR /app
USER www-data

# ---------------------------------------------------------------------------------------------
FROM base AS dev

ARG PCOV_VERSION=1.0.12

USER root

RUN set -eux; \
    apk add --no-cache --virtual .build-deps $PHPIZE_DEPS; \
    pecl install "pcov-${PCOV_VERSION}"; \
    docker-php-ext-enable pcov; \
    apk del .build-deps; \
    rm -rf /tmp/pear ~/.pearrc; \
    apk add --no-cache bash git unzip nodejs npm mariadb-client redis; \
    # Feature 010 (research R21, R25): named-checkzone for the zone-file test (BIND, MPL-2.0,
    # development only; the production stage does not contain it).
    apk add --no-cache bind-tools; \
    # cgi-fcgi: the harness that runs legacy sogo-auth.php in the tests (feature 005, R3).
    apk add --no-cache fcgi; \
    # Writable home for whichever uid runs the container (compose maps the host user).
    mkdir -p /home/dev; \
    chmod 1777 /home/dev

COPY --from=composer:2@sha256:b6dcd72ca98fa19d0e5b8476de179859704891fad06dd9e0b96833d4c430a5fc /usr/bin/composer /usr/bin/composer

ENV HOME=/home/dev \
    COMPOSER_HOME=/home/dev/.composer \
    COMPOSER_CACHE_DIR=/home/dev/.composer/cache \
    npm_config_cache=/home/dev/.npm

USER 82

# ---------------------------------------------------------------------------------------------
# The bundled contract served at /api/v2/openapi.yaml and the Swagger UI assets of /api/v2/docs.
FROM --platform=$BUILDPLATFORM node:22-alpine@sha256:2dcba0c1231f6aeb65339ab6c76a46f4c1e5f697de5a48243abdcbf50edbc498 AS assets

ARG REDOCLY_CLI=@redocly/cli@2.64.1

WORKDIR /build
RUN --mount=type=cache,target=/root/.npm \
    npm install --prefix /tools --no-audit --no-fund "${REDOCLY_CLI}"
ARG SWAGGER_UI_DIST=5.33.0
RUN --mount=type=cache,target=/root/.npm set -eux; \
    mkdir -p swagger resources/docs; \
    cd swagger; \
    npm pack --silent "swagger-ui-dist@${SWAGGER_UI_DIST}" > /dev/null; \
    tar -xzf "swagger-ui-dist-${SWAGGER_UI_DIST}.tgz"; \
    cp package/swagger-ui.css package/swagger-ui-bundle.js package/LICENSE /build/resources/docs/

COPY api/ api/
COPY redocly.yaml .redocly.lint-ignore.yaml ./
RUN /tools/node_modules/.bin/redocly bundle api/openapi.yaml --output resources/contract/openapi.yaml

# ---------------------------------------------------------------------------------------------
# Composer needs neither pcov nor Node, database clients, or the other development tools.
FROM base AS vendor

USER root
WORKDIR /app
RUN apk add --no-cache git unzip
COPY --from=composer:2@sha256:b6dcd72ca98fa19d0e5b8476de179859704891fad06dd9e0b96833d4c430a5fc /usr/bin/composer /usr/bin/composer

COPY composer.json composer.lock ./
ARG TARGETARCH
RUN --mount=type=cache,id=api-composer-${TARGETARCH},target=/tmp/composer-cache \
    COMPOSER_CACHE_DIR=/tmp/composer-cache composer install --no-dev --no-scripts --no-autoloader --no-interaction --no-progress --prefer-dist

# Only runtime inputs invalidate application assembly; tests, workflows and release notes do not.
COPY artisan LICENSE ./
COPY app/ app/
COPY bootstrap/ bootstrap/
COPY config/ config/
COPY database/ database/
COPY public/ public/
COPY resources/ resources/
COPY routes/ routes/
COPY docs/problems.md docs/problems.md
RUN set -eux; \
    mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views \
        storage/app/private storage/app/public storage/logs; \
    composer dump-autoload --no-dev --classmap-authoritative --no-interaction

# ---------------------------------------------------------------------------------------------
# The deployable image (R23). It runs as www-data (uid 82) with a read-only root filesystem:
# /app/storage, /app/bootstrap/cache and /tmp are tmpfs mounts (deploy/docker-compose.override.yml).
# The route and event caches are built here, outside the tmpfs; the configuration cache is built
# by the entrypoint from the container's environment.
FROM base AS production

USER root

ENV APP_ENV=production \
    APP_ROUTES_CACHE=/app/bootstrap/image/routes-v7.php \
    APP_EVENTS_CACHE=/app/bootstrap/image/events.php \
    LOG_LEVEL=info

COPY --from=vendor --chown=82:82 /app /app
COPY --from=assets --chown=82:82 /build/resources/contract /app/resources/contract
COPY --from=assets --chown=82:82 /build/resources/docs /app/resources/docs
COPY docker/php/entrypoint.sh /usr/local/bin/entrypoint.sh

RUN set -eux; \
    chmod 0755 /usr/local/bin/entrypoint.sh; \
    mkdir -p /app/bootstrap/image /app/storage/framework/cache /app/storage/logs; \
    php /app/artisan route:cache; \
    php /app/artisan event:cache; \
    rm -f /app/bootstrap/cache/*.php; \
    chown -R 82:82 /app/bootstrap /app/storage

USER www-data
WORKDIR /app
EXPOSE 9000

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
