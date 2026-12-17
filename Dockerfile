FROM php:8.3-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends curl default-mysql-client libonig-dev libxml2-dev libzip-dev \
       libreoffice-writer-nogui fonts-dejavu fonts-liberation \
    && docker-php-ext-install pdo_mysql mbstring simplexml zip \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

ENV APACHE_DOCUMENT_ROOT=/var/www/html/public

COPY docker/apache-vhost.conf /etc/apache2/sites-available/000-default.conf
COPY docker/entrypoint.sh /usr/local/bin/fpdp-entrypoint
# Upload limits (base64 JSON uploads up to 20 MB) — same file the Ubuntu VPS setup uses.
COPY deploy/ubuntu/php-fpdp.ini /usr/local/etc/php/conf.d/99-fpdp.ini
COPY . /var/www/html

RUN chmod +x /usr/local/bin/fpdp-entrypoint \
    && mkdir -p /var/www/html/storage/media /var/www/html/storage/products /var/www/html/storage/purchases /var/www/html/storage/logs /var/www/html/storage/tmp /var/www/html/storage/backups \
    && chown -R www-data:www-data /var/www/html/storage

WORKDIR /var/www/html

EXPOSE 80

ENTRYPOINT ["fpdp-entrypoint"]
CMD ["apache2-foreground"]
