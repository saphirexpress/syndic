FROM php:8.3-apache

ENV APACHE_DOCUMENT_ROOT=/var/www/html/public \
    COMPOSER_ALLOW_SUPERUSER=1

RUN apt-get update && apt-get install -y --no-install-recommends \
        git unzip libicu-dev libxml2-dev libonig-dev \
    && docker-php-ext-install pdo pdo_mysql mbstring xml intl \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*
# OpenSSL et Fileinfo sont déjà inclus dans l'image officielle PHP.

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/apache/vhost.conf /etc/apache2/sites-available/000-default.conf

WORKDIR /var/www/html
COPY . .
RUN composer install --no-interaction --prefer-dist \
    && mkdir -p storage/cache storage/logs \
    && chown -R www-data:www-data storage \
    && chmod -R 775 storage

COPY docker/entrypoint.sh /usr/local/bin/syndic-entrypoint
RUN sed -i 's/\r$//' /usr/local/bin/syndic-entrypoint && chmod +x /usr/local/bin/syndic-entrypoint

EXPOSE 80
CMD ["syndic-entrypoint"]
