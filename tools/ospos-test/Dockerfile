ARG PHP_BASE
ARG COMPOSER_BASE
FROM ${COMPOSER_BASE} AS composer-source
FROM ${PHP_BASE}
RUN apt-get update && apt-get install -y --no-install-recommends libicu-dev libgd-dev libzip-dev unzip git \
    && rm -rf /var/lib/apt/lists/* \
    && a2enmod rewrite headers \
    && docker-php-ext-install mysqli bcmath intl gd zip
COPY --from=composer-source /usr/bin/composer /usr/bin/composer
RUN printf 'date.timezone=UTC\n' > /usr/local/etc/php/conf.d/timezone.ini
COPY docker/asset-cache.conf /etc/apache2/conf-enabled/asset-cache.conf
RUN rm -rf /var/www/html && ln -s /app/public /var/www/html
COPY docker/entrypoint.sh /usr/local/bin/ospos-entrypoint
RUN chmod +x /usr/local/bin/ospos-entrypoint
WORKDIR /app
ENTRYPOINT []
