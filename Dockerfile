FROM php:8.3-fpm-alpine

WORKDIR /var/www/html

# Runtime + test/worker dependencies required by Laravel,
# MySQL, Redis, PHPUnit (SQLite/XML), and queue workers.
RUN apk add --no-cache \
        bash \
        git \
        curl \
        unzip \
        libpng-dev \
        libzip-dev \
        oniguruma-dev \
        mysql-client \
        icu-dev \
        libxml2-dev \
        sqlite-dev \
    && docker-php-ext-configure gd \
    && docker-php-ext-install -j$(nproc) \
        pdo_mysql \
        pdo_sqlite \
        mbstring \
        zip \
        bcmath \
        gd \
        intl \
        xml \
        pcntl \
        opcache

# Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY docker/php/local.ini /usr/local/etc/php/conf.d/local.ini

# Install PHP dependencies first for Docker layer caching.
COPY composer.json composer.lock* ./

# Keep dev dependencies so `php artisan test` works inside Docker.
RUN composer install \
    --no-interaction \
    --no-progress \
    --no-scripts \
    --prefer-dist

COPY . .

RUN mkdir -p \
        storage/framework/cache \
        storage/framework/sessions \
        storage/framework/testing \
        storage/framework/views \
        storage/logs \
        bootstrap/cache \
    && composer dump-autoload --optimize --no-interaction \
    && chown -R www-data:www-data storage bootstrap/cache

EXPOSE 9000

CMD ["php-fpm"]