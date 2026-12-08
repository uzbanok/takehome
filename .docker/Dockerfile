# syntax=docker/dockerfile:1

###############################################################################
# php_base — shared PHP-FPM foundation (extensions baked in once)
###############################################################################
FROM php:8.6-fpm-alpine AS php_base

ADD https://github.com/mlocati/docker-php-extension-installer/releases/latest/download/install-php-extensions /usr/local/bin/install-php-extensions
RUN chmod +x /usr/local/bin/install-php-extensions \
    && install-php-extensions opcache intl zip soap pdo_mysql pdo_pgsql pdo_sqlite sqlite3 bcmath mbstring

WORKDIR /app

###############################################################################
# app_build — production application artifact (vendor + assets, no cache)
###############################################################################
FROM composer:2.2.33 AS composer_cli

FROM php_base AS app_build
COPY --from=composer_cli /usr/bin/composer /usr/bin/composer

# Install dependencies first so this layer is cached until composer.json changes.
# Application files live in app/ in the repo; inside images it is /app.
COPY app/composer.json ./
RUN composer install \
    --prefer-dist \
    --no-dev \
    --no-autoloader \
    --no-scripts \
    --no-progress \
    --no-interaction

COPY app/ .

# Dev-only QA tooling must never ship in the prod artifact; they are also
# excluded from the build context via .dockerignore (belt-and-braces).
RUN rm -f \
        phpunit.dist.xml \
        phpunit.xml.dist \
        phpstan.neon \
        phpstan.dist.neon \
        .php-cs-fixer.dist.php \
        .php-cs-fixer.php

# Dummy secret only used to satisfy container compile during build scripts;
# cache is wiped afterwards and warmed at container start with real env.
ENV APP_ENV=prod \
    APP_SECRET=0000000000000000000000000000000000000000000000000000000000000000
RUN set -eux; \
    composer install \
        --prefer-dist \
        --no-dev \
        --classmap-authoritative \
        --no-progress \
        --no-interaction; \
    if [ -f importmap.php ]; then php bin/console importmap:install; fi; \
    rm -rf var/cache/*

###############################################################################
# php_dev — development image: optional xdebug, host-matched user, source via bind mount
###############################################################################
FROM php_base AS php_dev

ARG UID=1000
ARG GID=1000
# xdebug is opt-in: no PHP 8.6-compatible release exists on PECL yet.
# Set WITH_XDEBUG=true once one lands (env var in .docker/.env).
ARG WITH_XDEBUG=false

COPY .docker/php/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY .docker/php/dev.ini /usr/local/etc/php/conf.d/zz-dev.ini
COPY .docker/php/xdebug.ini /tmp/zz-xdebug.ini

RUN if [ "$WITH_XDEBUG" = "true" ]; then \
        install-php-extensions xdebug \
        && mv /tmp/zz-xdebug.ini /usr/local/etc/php/conf.d/zz-xdebug.ini; \
    else rm -f /tmp/zz-xdebug.ini; fi \
    && apk add --no-cache bash git \
    && if ! getent group app >/dev/null; then addgroup -g "${GID}" app; fi \
    && if ! getent passwd app >/dev/null; then adduser -D -G app -u "${UID}" app; fi

USER app
CMD ["php-fpm"]

###############################################################################
# php_prod — production runtime: built artifact, opcache, warmup entrypoint
###############################################################################
FROM php_base AS php_prod

RUN apk add --no-cache su-exec

COPY --from=app_build --chown=www-data:www-data /app /app

COPY .docker/php/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY .docker/php/prod.ini /usr/local/etc/php/conf.d/zz-prod.ini
COPY .docker/php/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["php-fpm"]

###############################################################################
# web — nginx serving static assets + FastCGI proxy to php:9000
###############################################################################
FROM nginx:1.27-alpine AS web

COPY .docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY --from=app_build /app/public /app/public

EXPOSE 80
HEALTHCHECK --interval=10s --timeout=3s --retries=10 \
    CMD wget --spider -q http://127.0.0.1/health || exit 1
