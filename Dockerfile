# syntax=docker/dockerfile:1

# ==============================================================================
# Stage 1: Dependencias PHP de producción (Composer)
# ==============================================================================
FROM composer:2 AS vendor

WORKDIR /app

COPY composer.json composer.lock ./

RUN composer install \
    --no-dev \
    --no-interaction \
    --no-progress \
    --prefer-dist \
    --optimize-autoloader \
    --no-scripts

# ==============================================================================
# Stage 2: Base Node 24 (binarios glibc compatibles con Tailwind v4 / Vite 8)
# ==============================================================================
FROM node:24-bookworm-slim AS node-base

# ==============================================================================
# Stage 3: Compilación de Frontend (Vite + Wayfinder requiere PHP + vendor + Node)
# ==============================================================================
FROM php:8.4-cli-bookworm AS assets

WORKDIR /app

RUN apt-get update && apt-get install -y --no-install-recommends \
        libpq-dev \
        libicu-dev \
        libzip-dev \
        unzip \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql intl zip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=node-base /usr/local/bin/node /usr/local/bin/node
COPY --from=node-base /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -sf /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -sf /usr/local/lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx

COPY package.json package-lock.json ./
RUN npm ci

COPY . .
COPY --from=vendor /app/vendor ./vendor

RUN mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && APP_ENV=production php artisan package:discover --ansi \
    && APP_ENV=production npm run build

# ==============================================================================
# Stage 4: Imagen final liviana de producción (PHP-FPM 8.4 + PostgreSQL)
# Alineada a docker-compose.yml (WORKDIR /var/www, puerto 9000)
# ==============================================================================
FROM php:8.4-fpm-bookworm AS app

WORKDIR /var/www

RUN apt-get update && apt-get install -y --no-install-recommends \
        libpq-dev \
        libicu-dev \
        libzip-dev \
        libonig-dev \
    && docker-php-ext-install -j"$(nproc)" \
        pdo_pgsql \
        pgsql \
        mbstring \
        bcmath \
        intl \
        zip \
        exif \
        pcntl \
        opcache \
    && rm -rf /var/lib/apt/lists/*

# Configuración PHP + OPcache de producción (zona horaria institucional America/Lima)
RUN { \
        echo "date.timezone=America/Lima"; \
        echo "memory_limit=256M"; \
        echo "upload_max_filesize=10M"; \
        echo "post_max_size=12M"; \
        echo "expose_php=Off"; \
        echo "opcache.enable=1"; \
        echo "opcache.validate_timestamps=0"; \
        echo "opcache.memory_consumption=128"; \
        echo "opcache.interned_strings_buffer=16"; \
        echo "opcache.max_accelerated_files=10000"; \
    } > /usr/local/etc/php/conf.d/99-iisep-production.ini

COPY . /var/www
COPY --from=vendor /app/vendor /var/www/vendor
COPY --from=assets /app/public/build /var/www/public/build

RUN mkdir -p \
        /var/www/storage/app/public \
        /var/www/storage/framework/cache/data \
        /var/www/storage/framework/sessions \
        /var/www/storage/framework/views \
        /var/www/storage/logs \
        /var/www/bootstrap/cache \
    && php artisan package:discover --ansi \
    && chown -R www-data:www-data /var/www/storage /var/www/bootstrap/cache \
    && chmod -R ug+rwx /var/www/storage /var/www/bootstrap/cache

EXPOSE 9000

CMD ["php-fpm"]
