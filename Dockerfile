# =============================================================================
# Image deploy Yahata Control Stock (dipakai Render; bisa juga di VPS / server kantor).
# Penjelasan tiap tahap: docs/DEPLOY.md → "Memahami Dockerfile".
# =============================================================================

# --- Tahap 1: build tampilan React (Vite) → public/build ---------------------
FROM node:22-alpine AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY vite.config.js jsconfig.json ./
COPY resources ./resources
COPY public ./public
RUN npm run build

# --- Tahap 2: server PHP + Apache --------------------------------------------
FROM php:8.3-apache

# Ekstensi PHP: PostgreSQL, Excel (gd, zip), intl, bcmath, opcache (lebih cepat).
COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_pgsql gd zip intl bcmath opcache

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Apache: folder publik = public/, aktifkan .htaccess Laravel (mod_rewrite).
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri 's!AllowOverride None!AllowOverride All!g' /etc/apache2/apache2.conf \
    && a2enmod rewrite headers \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf "upload_max_filesize=20M\npost_max_size=25M\nmemory_limit=512M\nexpose_php=Off\n" > "$PHP_INI_DIR/conf.d/yahata.ini"

WORKDIR /var/www/html

# Dependensi PHP dulu (lapisan ini di-cache selama composer.lock tidak berubah).
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress

COPY . .
COPY --from=assets /app/public/build ./public/build

RUN composer dump-autoload --optimize --no-dev \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod +x docker/start.sh

CMD ["docker/start.sh"]
