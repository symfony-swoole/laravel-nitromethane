# syntax=docker/dockerfile:1

# The image the package is developed and tested in, for every supported combination:
#
#   PHP_TAG           8.4-cli-alpine3.23, 8.5-cli-alpine3.23
#   SWOOLE_EXTENSION  openswoole or swoole
#   SWOOLE_VERSION    a tag of openswoole/ext-openswoole (v26.11.1) or swoole/swoole-src (v6.3.0)

ARG PHP_TAG="8.4-cli-alpine3.23"
ARG COMPOSER_TAG="2.9.5"
ARG PIE_TAG="1.6.4-bin"

FROM ghcr.io/php/pie:${PIE_TAG} AS pie
FROM composer:${COMPOSER_TAG} AS composer-bin

FROM php:${PHP_TAG} AS extensions
RUN apk add --no-cache --virtual .build-deps $PHPIZE_DEPS linux-headers git unzip \
        icu-dev openssl-dev curl-dev postgresql-dev brotli-dev c-ares-dev
RUN docker-php-ext-install -j"$(nproc)" intl pcntl pdo_mysql pdo_pgsql && \
    if ! php -m | grep -qi '^zend opcache$'; then docker-php-ext-install opcache; fi
RUN --mount=type=bind,from=pie,source=/pie,target=/usr/local/bin/pie \
    pie install --no-cache phpredis/phpredis
ARG SWOOLE_EXTENSION="openswoole"
ARG SWOOLE_VERSION="v26.11.1"
RUN set -eux; \
    if [ "${SWOOLE_EXTENSION}" = "openswoole" ]; then \
        repository="openswoole/ext-openswoole"; flags="--enable-openssl --enable-hook-curl"; \
    else \
        repository="swoole/swoole-src"; flags="--enable-openssl --enable-swoole-curl"; \
    fi; \
    git clone --depth 1 --branch "${SWOOLE_VERSION}" "https://github.com/${repository}.git" /tmp/swoole; \
    cd /tmp/swoole; \
    phpize; \
    ./configure ${flags}; \
    make -j"$(nproc)"; \
    make install; \
    docker-php-ext-enable "${SWOOLE_EXTENSION}"; \
    rm -rf /tmp/swoole

FROM php:${PHP_TAG}
RUN apk add --no-cache libstdc++ icu-libs libpq libcurl brotli-libs c-ares git unzip && \
    addgroup -g 1000 -S app && adduser -u 1000 -S -G app app && \
    mkdir -p /app && chown app:app /app
COPY --from=extensions /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=extensions /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/
COPY --from=composer-bin /usr/bin/composer /usr/local/bin/composer
RUN printf 'memory_limit=512M\nopcache.enable_cli=1\n' > /usr/local/etc/php/conf.d/zz-nitromethane.ini
ARG SWOOLE_EXTENSION="openswoole"
ENV SWOOLE_EXTENSION="${SWOOLE_EXTENSION}" COMPOSER_HOME="/tmp/composer"
WORKDIR /app
USER app:app
