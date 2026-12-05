FROM php:8.3-fpm-alpine

# System packages (runtime libs stay; build tools are removed in the same layer)
RUN apk add --no-cache \
        bash curl git zip unzip \
        libpng-dev libzip-dev oniguruma-dev postgresql-dev \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS \
    && docker-php-ext-install \
        pdo_pgsql pgsql mbstring zip exif pcntl bcmath gd opcache \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apk del .build-deps

# OPcache: big win for request throughput.
# Dev keeps timestamp validation on; set validate_timestamps=0 in production.
RUN { \
      echo 'opcache.enable=1'; \
      echo 'opcache.memory_consumption=192'; \
      echo 'opcache.max_accelerated_files=20000'; \
      echo 'opcache.validate_timestamps=1'; \
      echo 'opcache.revalidate_freq=2'; \
    } > /usr/local/etc/php/conf.d/opcache-custom.ini

# Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Copy application files (in dev the bind mount in docker-compose overrides this)
COPY . /var/www/html

# NOTE: Alpine's /bin/sh (ash) does not support {a,b,c} brace expansion,
# so each directory is spelled out explicitly.
RUN mkdir -p \
        storage/framework/sessions \
        storage/framework/views \
        storage/framework/cache \
        storage/logs \
        bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R 775 storage bootstrap/cache

EXPOSE 9000

CMD ["php-fpm"]
