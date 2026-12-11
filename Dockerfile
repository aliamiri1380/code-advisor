# FROM node:22-bookworm-slim AS assets
# WORKDIR /app
# COPY package.json package-lock.json ./
# RUN npm ci
# COPY vite.config.js ./
# COPY resources ./resources
# RUN npm run build

# FROM php:8.3-cli-trixie
# WORKDIR /app
# RUN apt-get update \
#     && apt-get install -y --no-install-recommends git libpq-dev unzip \
#     && docker-php-ext-install -j2 pcntl pdo_pgsql \
#     && rm -rf /var/lib/apt/lists/*

# COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
# COPY composer.json composer.lock ./
# RUN composer install --no-dev --no-interaction --prefer-dist --no-autoloader
# COPY . .
# COPY --from=assets /app/public/build ./public/build
# RUN composer dump-autoload --no-dev --optimize \
#     && mkdir -p bootstrap/cache storage/app storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs \
#     && chown -R www-data:www-data bootstrap/cache storage

# USER www-data
