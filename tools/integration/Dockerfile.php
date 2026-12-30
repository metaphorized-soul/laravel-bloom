ARG PHP=8.4
ARG PHP_IMAGE=php:${PHP}-cli-bookworm
FROM composer:2@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e AS composer
FROM ${PHP_IMAGE}
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
RUN apt-get update && apt-get install -y --no-install-recommends git unzip libpq-dev libzip-dev python3 python3-xxhash python3-redis \
 && docker-php-ext-install -j4 pdo_mysql pdo_pgsql pcntl zip \
 && pecl install redis-6.3.0 && docker-php-ext-enable redis \
 && php --ri redis
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1
WORKDIR /work
CMD ["sleep","infinity"]
