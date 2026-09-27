FROM php:8.3-fpm-alpine

RUN apk add --no-cache icu-dev postgresql-dev libzip-dev \
    && docker-php-ext-install intl opcache pdo_pgsql zip

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html
COPY composer.json ./
RUN composer install --no-dev --no-scripts --no-progress --prefer-dist

COPY . .
RUN php bin/console cache:clear --no-warmup

CMD ["php-fpm", "-F"]
