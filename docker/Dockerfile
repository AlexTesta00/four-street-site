# L'ambiente delle prove di 4Street in container (docker/kit): lo stesso PHP della CI con le estensioni del sito,
# Composer, Node e pcov (spento finché non lo chiede --coverage). Gira come utente normale, come il runner della CI.
#
# Si costruisce con "docker/kit build", che passa le due versioni: PHP 8.3 e 8.4, Node quello di .nvmrc.
# I valori qui sotto valgono solo per un "docker build" lanciato a mano.

ARG PHP_VERSION=8.3
ARG NODE_VERSION=26

FROM node:${NODE_VERSION}-bookworm-slim AS node
FROM composer:2 AS composer

FROM php:${PHP_VERSION}-cli-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip rsync libicu-dev libzip-dev \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql intl zip pcntl \
    && pecl install pcov \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

# Come setup-php nella CI con ini-file: development. pcov si accende solo con PHP_INI_SCAN_DIR (vedi entrypoint.sh).
RUN cp "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini" \
    && printf 'memory_limit=-1\ndate.timezone=UTC\n' > "$PHP_INI_DIR/conf.d/zz-fourstreet.ini" \
    && mkdir "$PHP_INI_DIR/coverage" \
    && printf 'extension=pcov\npcov.enabled=1\n' > "$PHP_INI_DIR/coverage/pcov.ini"

COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx

RUN useradd --create-home --uid 1001 runner \
    && mkdir /work /cache \
    && chown runner:runner /work /cache

COPY entrypoint.sh /usr/local/bin/fourstreet-run
COPY excludes /usr/local/share/fourstreet/excludes
RUN chmod 755 /usr/local/bin/fourstreet-run

USER runner
ENV COMPOSER_CACHE_DIR=/cache/composer \
    npm_config_cache=/cache/npm \
    npm_config_update_notifier=false \
    COMPOSER_PROCESS_TIMEOUT=0
WORKDIR /work
ENTRYPOINT ["fourstreet-run"]
