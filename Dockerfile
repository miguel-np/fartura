FROM composer:2.11.4@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e AS composer-bin

FROM php:8.5.14-fpm-alpine@sha256:5773ad51c021843cfb14c27c52b65ac090eb246ff49e46431379dee1b4cefe9c

RUN apk upgrade --no-cache \
    && apk add --no-cache $PHPIZE_DEPS icu-dev postgresql-dev libzip-dev libpng-dev libjpeg-turbo-dev freetype-dev libwebp-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install gd exif intl pcntl pdo_pgsql zip \
    && pecl install redis-6.4.0 \
    && docker-php-ext-enable redis \
    && apk del $PHPIZE_DEPS

COPY --from=composer-bin /usr/bin/composer /usr/bin/composer
RUN php -r 'exit(PHP_VERSION === "8.5.14" && phpversion("redis") === "6.4.0" && extension_loaded("Zend OPcache") && extension_loaded("exif") ? 0 : 1);' \
    && composer --version | grep -F "Composer version 2.11.4 "

WORKDIR /var/www/html
ENV PHP_INI_SCAN_DIR="/usr/local/etc/php/conf.d:/tmp/fartura-conf.d"
ENV APP_ENV=prod APP_DEBUG=0
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-progress --prefer-dist --no-autoloader

COPY docker/entrypoint.sh /usr/local/bin/fartura-entrypoint
COPY docker/fpm-logging.conf /usr/local/etc/php-fpm.d/zz-fartura-logging.conf
COPY docker/php-upload-limits.ini /usr/local/etc/php/conf.d/zz-fartura-upload-limits.ini
RUN php-fpm -t \
    && php -r 'exit(ini_get("upload_max_filesize") === "8M" && ini_get("post_max_size") === "10M" ? 0 : 1);'
RUN chmod +x /usr/local/bin/fartura-entrypoint

COPY . .
RUN touch .env
RUN composer dump-autoload --no-dev --classmap-authoritative --optimize
RUN export APP_ENV=prod \
    APP_DEBUG=0 \
    APP_SECRET=build-only-secret \
    FARTURA_DOMAIN=localhost \
    DATABASE_URL='postgresql://fartura:fartura@127.0.0.1:5432/fartura?serverVersion=17&charset=utf8' \
    REDIS_URL='redis://127.0.0.1:6379' \
    MESSENGER_TRANSPORT_DSN='doctrine://default?queue_name=async' \
    REDIS_SESSION_HOST=127.0.0.1 \
    REDIS_SESSION_PORT=6379 \
    REDIS_SESSION_DATABASE=1 \
    REDIS_SESSION_AUTH='' \
    && php bin/console importmap:install \
    && php bin/console cache:clear --no-warmup \
    && mkdir -p /tmp/fartura-conf.d /var/cache /var/log /var/private/media \
    && chown -R www-data:www-data /tmp/fartura-conf.d var

USER www-data
ENTRYPOINT ["/usr/local/bin/fartura-entrypoint"]
CMD ["php-fpm", "-F"]
