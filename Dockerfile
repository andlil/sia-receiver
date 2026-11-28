# SIA DC-09 alarm receiver.
# One image, three roles (see docker-compose.yml):
#   web       Apache + PHP serving public/ (default command)
#   receiver  php bin/receiver.php   (TCP/UDP DC-09 listener)
#   worker    php bin/worker.php     (notifications, supervision)
FROM php:8.3-apache

# pcntl lets the receiver and worker stop cleanly on SIGTERM. Everything else
# (pdo_sqlite, openssl, curl, mbstring, simplexml) is part of the base image.
RUN docker-php-ext-install -j"$(nproc)" pcntl

ENV APACHE_DOCUMENT_ROOT=/var/www/html/public \
    SIA_DB=/data/sia-receiver.sqlite \
    SIA_LISTEN_PORT=12128 \
    TZ=Europe/Stockholm

RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
    && printf 'ServerName localhost\nServerTokens Prod\nServerSignature Off\n' > /etc/apache2/conf-available/sia.conf \
    && a2enconf sia \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf 'expose_php = Off\n' > "$PHP_INI_DIR/conf.d/zz-sia.ini"

WORKDIR /var/www/html
COPY --chown=www-data:www-data . .
RUN mkdir -p /data && chown www-data:www-data /data

VOLUME /data
EXPOSE 80 12128/tcp 12128/udp

HEALTHCHECK --interval=30s --timeout=10s --start-period=20s --retries=3 \
    CMD ["php", "bin/healthcheck.php", "web"]
