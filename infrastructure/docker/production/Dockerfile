# Imagem de PRODUÇÃO (Fase 20): nginx + php-fpm 8.4 servindo a API e o front-end já compilado (SPA + PWAs).
# A mesma imagem roda a fila e o agendador (trocando o comando). Construir na raiz do projeto:
#   docker build -f infrastructure/docker/production/Dockerfile -t erp:prod .

# ---------- Base PHP (extensões + cliente PostgreSQL 17 para o backup) ----------
FROM php:8.4-fpm-bookworm AS php-base
RUN apt-get update \
 && apt-get install -y --no-install-recommends ca-certificates curl gnupg unzip libpq-dev libicu-dev libzip-dev libxml2-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev libwebp-dev \
 && install -d /usr/share/postgresql-common/pgdg \
 && curl -fsSL https://www.postgresql.org/media/keys/ACCC4CF8.asc -o /usr/share/postgresql-common/pgdg/apt.postgresql.org.asc \
 && echo "deb [signed-by=/usr/share/postgresql-common/pgdg/apt.postgresql.org.asc] https://apt.postgresql.org/pub/repos/apt bookworm-pgdg main" > /etc/apt/sources.list.d/pgdg.list \
 && apt-get update && apt-get install -y --no-install-recommends postgresql-client-17 \
 && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
 && docker-php-ext-install pdo_pgsql bcmath intl zip sockets pcntl opcache soap gd \
 && pecl install redis && docker-php-ext-enable redis \
 && rm -rf /var/lib/apt/lists/* /tmp/pear
COPY infrastructure/docker/production/php.ini "$PHP_INI_DIR/conf.d/zz-erp.ini"
COPY infrastructure/docker/production/www.conf /usr/local/etc/php-fpm.d/zz-erp.conf

# ---------- Dependências PHP (sem as de desenvolvimento) ----------
FROM php-base AS vendor
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /srv/erp
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress
COPY . .
RUN composer dump-autoload --optimize --classmap-authoritative --no-dev --no-interaction

# ---------- Front-end (SPA + PWAs) ----------
FROM node:24-bookworm-slim AS frontend
WORKDIR /build
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY frontend/ ./
RUN npm run build

# ---------- Final ----------
FROM php-base
RUN apt-get update && apt-get install -y --no-install-recommends nginx supervisor && rm -rf /var/lib/apt/lists/* \
 && rm -f /etc/nginx/sites-enabled/default
WORKDIR /srv/erp
COPY --from=vendor --chown=www-data:www-data /srv/erp /srv/erp
COPY --from=frontend --chown=www-data:www-data /build/dist /srv/erp/frontend/dist
COPY infrastructure/docker/production/nginx.conf /etc/nginx/conf.d/erp.conf
COPY infrastructure/docker/production/supervisord.conf /etc/supervisor/conf.d/erp.conf
COPY infrastructure/docker/production/entrypoint.sh /usr/local/bin/erp-entrypoint
RUN chmod 755 /usr/local/bin/erp-entrypoint \
 && mkdir -p storage/app/public storage/app/private storage/framework/cache storage/framework/sessions storage/framework/views storage/logs storage/backups bootstrap/cache \
 && chown -R www-data:www-data storage bootstrap/cache \
 && ln -sfn /srv/erp/storage/app/public /srv/erp/public/storage
EXPOSE 80
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s CMD curl -fsS http://127.0.0.1/api/v1/health || exit 1
ENTRYPOINT ["erp-entrypoint"]
# web (padrão): nginx + php-fpm. Fila: "queue". Agendador: "scheduler".
CMD ["web"]
