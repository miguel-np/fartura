FROM php:8.3-fpm-alpine

RUN apk add --no-cache $PHPIZE_DEPS icu-dev postgresql-dev libzip-dev \
    && docker-php-ext-install intl opcache pdo_pgsql zip \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apk del $PHPIZE_DEPS

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html
ENV PHP_INI_SCAN_DIR="/usr/local/etc/php/conf.d:/tmp/fartura-conf.d"
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-progress --prefer-dist --no-autoloader

COPY docker/entrypoint.sh /usr/local/bin/fartura-entrypoint
RUN chmod +x /usr/local/bin/fartura-entrypoint

COPY . .
RUN composer dump-autoload --no-dev --classmap-authoritative --optimize
RUN APP_ENV=prod APP_DEBUG=0 APP_SECRET=build-only-secret php bin/console cache:clear --no-warmup \
    && mkdir -p /tmp/fartura-conf.d /var/cache /var/log /var/private/media \
    && chown -R www-data:www-data /tmp/fartura-conf.d var

USER www-data
ENTRYPOINT ["/usr/local/bin/fartura-entrypoint"]
CMD ["php-fpm", "-F"]
