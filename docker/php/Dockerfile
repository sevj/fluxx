FROM php:8.4-cli-alpine

RUN apk add --no-cache git unzip icu-dev libpq-dev linux-headers $PHPIZE_DEPS \
    && docker-php-ext-install intl opcache pdo_pgsql \
    && pecl install redis && docker-php-ext-enable redis \
    && apk del $PHPIZE_DEPS linux-headers

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY sync.sh /usr/local/bin/sync
RUN chmod +x /usr/local/bin/sync && mkdir -p /cache/tmp && chmod -R 777 /cache

ENV COMPOSER_HOME=/tmp/composer
WORKDIR /app
ENTRYPOINT ["sync"]
