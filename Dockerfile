# syntax=docker/dockerfile:1.7
# ---------------------------------------------------------------------------
# Image aplikasi (PHP-FPM) dan worker. Target:
#   app    -> PHP-FPM untuk melayani request
#   worker -> sama dengan app + LibreOffice (konversi PPT/DOC ke PDF)
# ---------------------------------------------------------------------------
FROM php:8.3-fpm-bookworm AS base

ADD --chmod=0755 https://github.com/mlocati/docker-php-extension-installer/releases/latest/download/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_pgsql intl zip opcache pcntl redis igbinary gd \
    && apt-get update && apt-get install -y --no-install-recommends unzip \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY deploy/php/php.ini /usr/local/etc/php/conf.d/zz-lms.ini
COPY deploy/php/www.conf /usr/local/etc/php-fpm.d/www.conf
WORKDIR /var/www/html

FROM base AS app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist
COPY . .
RUN composer dump-autoload --optimize --classmap-authoritative --no-dev \
    && mkdir -p storage/app storage/cache && chown -R www-data:www-data storage
USER www-data
CMD ["php-fpm", "-F"]

FROM app AS worker
USER root
RUN apt-get update && apt-get install -y --no-install-recommends \
        libreoffice-writer-nogui libreoffice-impress-nogui libreoffice-calc-nogui fonts-dejavu fonts-liberation \
    && rm -rf /var/lib/apt/lists/*
USER www-data
CMD ["php", "bin/console", "worker"]
