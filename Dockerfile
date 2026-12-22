# syntax=docker/dockerfile:1
# Production image: FrankenPHP serves public/ on port 8080, as a non-root user.
# The same image runs the queue worker and the scheduler (see compose.prod.yaml).

FROM dunglas/frankenphp:1-php8.4 AS base
RUN install-php-extensions mongodb intl pcntl opcache zip
WORKDIR /app

FROM base AS build
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY --from=node:22-bookworm-slim /usr/local/bin/node /usr/local/bin/node
COPY --from=node:22-bookworm-slim /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY . .
# The Vite build runs `php artisan wayfinder:generate`, so the app must boot here.
RUN composer dump-autoload --optimize --no-dev \
    && APP_KEY=base64:$(head -c 32 /dev/urandom | base64) npm run build \
    && rm -rf node_modules

FROM base
ENV SERVER_NAME=:8080 \
    APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY --from=build /app /app
RUN useradd --create-home app \
    && chown -R app:app storage bootstrap/cache /config /data
USER app
EXPOSE 8080
HEALTHCHECK --interval=10s --timeout=3s --start-period=20s \
    CMD php -r 'exit(@file_get_contents("http://127.0.0.1:8080/up") === false ? 1 : 0);'
