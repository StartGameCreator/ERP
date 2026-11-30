# Imagem de DESENVOLVIMENTO do back-end (API, fila e agendador). O código vem por volume.
FROM php:8.4-cli-bookworm

ARG UID=1000
ARG GID=1000

# soap e gd: exigidas pelas bibliotecas da NF-e/NFC-e (nfephp sped-nfe e sped-da) — Fase 9.4.
RUN apt-get update \
 && apt-get install -y --no-install-recommends git unzip curl libpq-dev libicu-dev libzip-dev libxml2-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev libwebp-dev \
 && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
 && docker-php-ext-install pdo_pgsql bcmath intl zip sockets pcntl opcache soap gd \
 && pecl install redis && docker-php-ext-enable redis \
 && rm -rf /var/lib/apt/lists/* /tmp/pear \
 && echo "memory_limit=512M" > "$PHP_INI_DIR/conf.d/zz-erp.ini"

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY entrypoint.sh /usr/local/bin/erp-entrypoint
RUN chmod 755 /usr/local/bin/erp-entrypoint \
 && mkdir -p /app/vendor && chown -R ${UID}:${GID} /app

WORKDIR /app
ENTRYPOINT ["erp-entrypoint"]
