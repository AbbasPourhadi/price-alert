FROM php:8.3-cli-alpine

# Install the PHP extensions used by PostgreSQL, Redis, and Horizon.
RUN apk add --no-cache libpq unzip \
    && apk add --no-cache --virtual .build-deps libpq-dev $PHPIZE_DEPS \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql pcntl \
    && pecl install redis-6.1.0 \
    && docker-php-ext-enable redis \
    && apk del .build-deps

# Copy the Composer executable from its official image.
COPY --from=composer/composer:2-bin /composer /usr/local/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1
WORKDIR /app

# Copy the application, then install its locked Composer dependencies.
COPY . .
RUN mkdir -p bootstrap/cache storage/app/private storage/app/public \
    storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs \
    && printf 'APP_KEY=\n' > .env \
    && composer install --no-interaction --prefer-dist --optimize-autoloader \
    && php artisan key:generate --force \
    && chown -R www-data:www-data bootstrap/cache storage

# Run Laravel as the web user.
USER www-data
EXPOSE 8000
CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8000", "--no-reload"]
