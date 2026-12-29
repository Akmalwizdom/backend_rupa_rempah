FROM php:8.4-apache-bookworm

ENV PORT=8080 \
    APACHE_DOCUMENT_ROOT=/var/www/html

RUN apt-get update \
    && apt-get install -y --no-install-recommends libcurl4-openssl-dev libonig-dev \
    && docker-php-ext-install -j"$(nproc)" curl mbstring mysqli \
    && a2enmod headers setenvif \
    && rm -rf /var/lib/apt/lists/*

COPY docker/ports.conf /etc/apache2/ports.conf
COPY docker/000-default.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php-production.ini /usr/local/etc/php/conf.d/zz-production.ini
COPY docker/start-apache.sh /usr/local/bin/start-apache
COPY api/ /var/www/html/api/
COPY api/ /opt/backend/api/
COPY scripts/create_admin.php /opt/backend/scripts/create_admin.php

RUN chmod 0755 /usr/local/bin/start-apache \
    && mkdir -p /data/payment-proofs \
    && chown -R www-data:www-data /data/payment-proofs

EXPOSE 8080
CMD ["/usr/local/bin/start-apache"]
