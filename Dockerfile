FROM php:8.3-cli-bookworm

# One image for app, horizon, scheduler and upstream.
RUN apt-get update \
 && apt-get install -y --no-install-recommends git unzip libzip-dev libicu-dev $PHPIZE_DEPS \
 && MAKEFLAGS=-j1 docker-php-ext-install pcntl pdo_mysql zip intl \
 && MAKEFLAGS=-j1 pecl install redis \
 && docker-php-ext-enable redis \
 && rm -rf /var/lib/apt/lists/* /tmp/pear

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/php/app.ini /usr/local/etc/php/conf.d/zz-app.ini

# Same uid/gid as the host user (passed from the Makefile through compose) so bind-mounted files
# stay editable on the host.
ARG UID=1000
ARG GID=1000
RUN groupadd -o -g ${GID} app \
 && useradd -o -m -u ${UID} -g ${GID} -s /bin/bash app \
 && mkdir -p /home/app/.cache /var/www/html \
 && chown -R app:app /home/app /var/www/html

ENV COMPOSER_MEMORY_LIMIT=-1
USER app
WORKDIR /var/www/html
