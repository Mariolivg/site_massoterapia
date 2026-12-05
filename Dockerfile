FROM php:8.2-apache

RUN docker-php-ext-install pdo_mysql \
 && a2enmod headers \
 && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY docker/apache.conf /etc/apache2/conf-available/massoterapia.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/massoterapia.ini
RUN a2enconf massoterapia


WORKDIR /var/www
COPY public/  /var/www/html/
COPY src/     /var/www/src/
COPY scripts/ /var/www/scripts/
COPY tests/   /var/www/tests/
COPY sql/     /var/www/sql/
