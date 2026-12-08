# syntax=docker/dockerfile:1.7

# ==============================================================================
# Stage 1: Frontend asset compilation (Vite 8 + Tailwind CSS v4)
# ==============================================================================
FROM node:22-alpine AS frontend

WORKDIR /build

COPY package.json package-lock.json ./
RUN npm ci

COPY vite.config.js ./
COPY resources/ resources/
COPY public/ public/

RUN npm run build

# ==============================================================================
# Stage 2: PHP 8.5 runtime base (extensions + native DB backup/restore CLI tools)
# ==============================================================================
FROM php:8.5-fpm-bookworm AS php-base

# Install system tools and native MySQL, PostgreSQL, and SQLite backup/restore CLI clients
RUN apt-get update && apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
        gosu \
        libfcgi-bin \
        procps \
        unzip \
        default-mysql-client \
        postgresql-client \
        sqlite3 \
    && rm -rf /var/lib/apt/lists/* \
    && mkdir -p /etc/mysql/conf.d \
    && printf '[client]\nssl=0\n' > /etc/mysql/conf.d/99-courtflex-client.cnf

# Install required PHP 8.5 extensions (OPcache, mbstring, xml, curl, pdo_sqlite are built-in)
COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions \
        pdo_mysql \
        pdo_pgsql \
        bcmath \
        exif \
        gd \
        intl \
        pcntl \
        zip \
        redis

# Safe defaults for PHP-FPM pool interpolation (overridable via .env.docker)
ENV PHP_FPM_PM=dynamic \
    PHP_FPM_PM_MAX_CHILDREN=50 \
    PHP_FPM_PM_START_SERVERS=8 \
    PHP_FPM_PM_MIN_SPARE_SERVERS=4 \
    PHP_FPM_PM_MAX_SPARE_SERVERS=16 \
    PHP_FPM_PM_MAX_REQUESTS=1000

# ==============================================================================
# Stage 3: Composer production dependencies (built natively on PHP 8.5)
# ==============================================================================
FROM php-base AS vendor

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/courtflex-backend

COPY composer.json composer.lock ./
RUN composer install \
        --no-dev \
        --no-scripts \
        --no-autoloader \
        --no-interaction \
        --prefer-dist

COPY . .

RUN rm -rf docker \
    && mkdir -p \
        bootstrap/cache \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
    && composer dump-autoload --no-dev --optimize --classmap-authoritative --no-interaction

# ==============================================================================
# Stage 4: Production PHP application image (shared by app, migrate, queue, backup-worker, scheduler)
# ==============================================================================
FROM php-base AS app

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php/php.ini "$PHP_INI_DIR/conf.d/99-courtflex.ini"
COPY docker/php/www.conf /usr/local/etc/php-fpm.d/www.conf

WORKDIR /var/www/courtflex-backend

COPY --from=vendor --chown=www-data:www-data /var/www/courtflex-backend .
COPY --from=frontend --chown=www-data:www-data /build/public/build public/build

COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN sed -i 's/\r$//' /usr/local/bin/entrypoint.sh \
    && chmod +x /usr/local/bin/entrypoint.sh \
    && mkdir -p \
        storage/app/public \
        storage/app/public/advertisements \
        storage/app/private/database-backups \
        storage/app/database-backups-tmp \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        bootstrap/cache \
    && ln -sfn ../storage/app/public /var/www/courtflex-backend/public/storage \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R 775 storage bootstrap/cache

EXPOSE 9000

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["php-fpm", "--nodaemonize"]

# ==============================================================================
# Stage 5: Production Nginx image (serves static Vite assets + proxies PHP to app:9000)
# ==============================================================================
FROM nginx:1.27-alpine AS nginx

COPY docker/nginx/nginx.conf /etc/nginx/nginx.conf
COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY --from=app /var/www/courtflex-backend/public /var/www/courtflex-backend/public
RUN ln -sfn ../storage/app/public /var/www/courtflex-backend/public/storage

EXPOSE 80
