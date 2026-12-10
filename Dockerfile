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
# Stage 2: Imagen final única API-only con FrankenPHP (PHP 8.4 + Caddy embebido)
# Sirve la API REST en :80 sin Nginx interno, PHP-FPM ni volumen compartido app_code
# ==============================================================================
FROM dunglas/frankenphp:1-php8.4-bookworm AS app

WORKDIR /var/www

RUN install-php-extensions \
    pdo_pgsql \
    pgsql \
    intl \
    zip \
    bcmath \
    exif \
    pcntl \
    opcache

# Configuración PHP + OPcache de producción (zona horaria institucional America/Lima)
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && { \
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
    } > "$PHP_INI_DIR/conf.d/99-iisep-production.ini"

COPY docker/frankenphp/Caddyfile /etc/caddy/Caddyfile
COPY . /var/www
COPY --from=vendor /app/vendor /var/www/vendor

RUN rm -rf /var/www/docker \
    && mkdir -p \
        /var/www/resources/views \
        /var/www/storage/app/public \
        /var/www/storage/framework/cache/data \
        /var/www/storage/framework/sessions \
        /var/www/storage/framework/views \
        /var/www/storage/logs \
        /var/www/bootstrap/cache \
    && php artisan package:discover --ansi \
    && chown -R www-data:www-data /var/www/storage /var/www/bootstrap/cache \
    && chmod -R ug+rwx /var/www/storage /var/www/bootstrap/cache

EXPOSE 80

CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile", "--adapter", "caddyfile"]
