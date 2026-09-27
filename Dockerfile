FROM php:8.3-fpm-alpine

RUN apk add --no-cache $PHPIZE_DEPS icu-dev postgresql-dev libzip-dev \
    && docker-php-ext-install intl opcache pdo_pgsql zip \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apk del $PHPIZE_DEPS

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html
COPY composer.json ./
RUN composer install --no-dev --no-scripts --no-progress --prefer-dist

COPY docker/entrypoint.sh /usr/local/bin/fartura-entrypoint
RUN chmod +x /usr/local/bin/fartura-entrypoint

COPY . .
RUN php bin/console cache:clear --no-warmup

ENTRYPOINT ["/usr/local/bin/fartura-entrypoint"]
CMD ["php-fpm", "-F"]
