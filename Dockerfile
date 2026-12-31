# Every base image is pinned by digest, so an ordinary shop update downloads only the app layers.
# Upstream security fixes arrive only when someone bumps these pins on purpose: see
# "Base image updates" in docs/operations-runbook.md. Bump all four together.
FROM composer:2.11.4@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e AS php-dependencies

WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --ignore-platform-reqs

FROM node:22.24.0-bookworm-slim@sha256:c88745c2d38bc82ba20d2bdfdb18423b1d2b8968dbcfc6dbae140044ed14b31e AS frontend-build

RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates php-cli unzip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=php-dependencies /usr/bin/composer /usr/local/bin/composer

WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY --from=php-dependencies /app/vendor ./vendor
COPY . .

# Generate license files separately from the default asset build.
RUN npx gulp update-licenses && npm run build

# Keeps only the files the shop needs to run. The final image copies from here, so tests,
# notes, docs, and build tooling are in none of its layers.
FROM alpine:3.20.10@sha256:d9e853e87e55526f6b2917df91a2115c36dd7c696a35be12163d44e6e2a4b6bc AS app-files

WORKDIR /app
COPY . .
RUN rm -rf .claude .github .phpunit.cache branding build design docs scripts tests tools \
        AGENTS.md BUILD.md CHANGELOG.md CLAUDE.md CODE_OF_CONDUCT.md INSTALL.md README.md SECURITY.md UPGRADE.md \
        .dockerignore .editorconfig .gitattributes .gitignore .php-cs-fixer.no-header.php .travis.yml \
        Dockerfile docker-compose*.yml build*.ps1 gulpfile.js package.json package-lock.json phpunit.xml.dist \
    && find docker -mindepth 1 -maxdepth 1 ! -name migrations.php -exec rm -rf {} + \
    && chmod -R 770 writable/uploads writable/logs writable/cache

FROM php:8.2.37-apache-trixie@sha256:e9671143396fd19a287231e6a1292c0ee6fc8c55a6e309bafdaf34c87a9a93e2 AS ospos
LABEL maintainer="jekkos"

RUN apt update && apt-get install -y libicu-dev libgd-dev
RUN a2enmod rewrite headers
RUN docker-php-ext-install mysqli bcmath intl gd
RUN echo "date.timezone = \"\${PHP_TIMEZONE}\"" > /usr/local/etc/php/conf.d/timezone.ini

WORKDIR /app
COPY docker/asset-cache.conf /etc/apache2/conf-available/asset-cache.conf
RUN a2enconf asset-cache
# Owners are set while copying: a separate chown -R would store the whole app again as a new layer.
# vendor changes only with composer.lock, so it goes first and its layer stays the same between updates.
RUN chown www-data:www-data /app
COPY --chown=www-data:www-data --from=php-dependencies /app/vendor /app/vendor
COPY --chown=www-data:www-data --from=app-files /app /app
COPY --chown=www-data:www-data --from=frontend-build /app/public/resources /app/public/resources
COPY --chown=www-data:www-data --from=frontend-build /app/public/images/menubar /app/public/images/menubar
COPY --chown=www-data:www-data --from=frontend-build /app/app/Views/partial/header_assets.php /app/app/Views/partial/header_assets.php
COPY --chown=www-data:www-data --from=frontend-build /app/public/license /app/public/license
RUN ln -s /app/*[^public] /var/www && rm -rf /var/www/html && ln -nsf /app/public /var/www/html
COPY docker/entrypoint.sh /usr/local/bin/ospos-entrypoint
RUN chmod +x /usr/local/bin/ospos-entrypoint
ENTRYPOINT ["/usr/local/bin/ospos-entrypoint"]

FROM ospos AS ospos_test

COPY --from=php-dependencies /usr/bin/composer /usr/bin/composer
# The shop image leaves these out, so the test image adds them back.
COPY tests /app/tests
COPY docker/asset-cache.conf /app/docker/asset-cache.conf
COPY phpunit.xml.dist gulpfile.js /app/

RUN apt-get install -y libzip-dev wget git
RUN wget https://raw.githubusercontent.com/vishnubob/wait-for-it/master/wait-for-it.sh -O /bin/wait-for-it.sh && chmod +x /bin/wait-for-it.sh
RUN docker-php-ext-install zip
RUN composer install -d/app
#RUN sed -i 's/backupGlobals="true"/backupGlobals="false"/g' /app/tests/phpunit.xml
WORKDIR /app

ENTRYPOINT []
CMD ["/app/vendor/phpunit/phpunit/phpunit", "--configuration", "/app/phpunit.xml.dist", "--no-coverage"]

FROM ospos AS ospos_dev

ARG USERID
ARG GROUPID

RUN echo "Adding user uid $USERID with gid $GROUPID"
RUN ( addgroup --gid $GROUPID ospos || true ) && ( adduser --uid $USERID --gid $GROUPID ospos )

RUN yes | pecl install xdebug \
    && echo "zend_extension=$(find /usr/local/lib/php/extensions/ -name xdebug.so)" > /usr/local/etc/php/conf.d/xdebug.ini \
    && echo "xdebug.mode=debug" >> /usr/local/etc/php/conf.d/xdebug.ini \
    && echo "xdebug.remote_autostart=off" >> /usr/local/etc/php/conf.d/xdebug.ini
