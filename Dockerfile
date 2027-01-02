# syntax=docker/dockerfile:1
# Immagine di produzione (docs/DOCKER.md): Apache con PHP, utente non root,
# porta 8080. Il codice sta nell'immagine e non cambia; i dati stanno nel
# volume montato su /var/www/html/storage.

# Asset della pagina di benvenuto (Vite): uguali per ogni architettura
FROM --platform=$BUILDPLATFORM node:22-slim@sha256:c88745c2d38bc82ba20d2bdfdb18423b1d2b8968dbcfc6dbae140044ed14b31e AS asset
WORKDIR /app
COPY package.json package-lock.json .npmrc vite.config.js ./
RUN npm ci --no-audit --no-fund
COPY resources ./resources
COPY public ./public
RUN npm run build

# Dipendenze PHP: anche queste non dipendono dall'architettura
FROM --platform=$BUILDPLATFORM composer:2@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e AS dipendenze
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-progress --ignore-platform-reqs --no-scripts --no-autoloader
COPY . .
# Con gli script: toglie le parti di google/apiclient che non servono e prepara l'elenco dei pacchetti
RUN mkdir -p bootstrap/cache storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs \
    && composer dump-autoload --no-dev --optimize --no-interaction \
    && find vendor -name .git -prune -exec rm -rf {} +

FROM php:8.4-apache-trixie@sha256:1811802e779f3f1926156ff8d1b299437cc161cd8272c2db0144bb79273fcff9
LABEL org.opencontainers.image.source="https://github.com/fabiodalez-dev/Gestionale-Associazioni" \
      org.opencontainers.image.description="Gestionale per associazioni: soci, tessere, quote, eventi, assemblee" \
      org.opencontainers.image.licenses="MIT"

# mariadb-client dà mysqldump ai backup; le librerie -dev si tolgono dopo la compilazione
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends mariadb-client tzdata; \
    stabili="$(apt-mark showmanual)"; \
    apt-get install -y --no-install-recommends libfreetype-dev libicu-dev libjpeg62-turbo-dev libpng-dev libssl-dev libwebp-dev libzip-dev; \
    docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp; \
    docker-php-ext-install -j"$(nproc)" bcmath exif gd intl pcntl pdo_mysql zip; \
    php -m | grep -qix 'ftp' || docker-php-ext-install ftp; \
    php -m | grep -qi 'opcache' || docker-php-ext-install opcache; \
    apt-mark auto '.*' > /dev/null; \
    apt-mark manual $stabili; \
    find "$(php-config --extension-dir)" -name '*.so' -exec ldd '{}' ';' \
        | awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) { next }; gsub("^/(usr/)?", "", so); print "*" so }' \
        | sort -u | xargs -r dpkg-query --search | cut -d: -f1 | sort -u | xargs -r apt-mark manual; \
    apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false; \
    rm -rf /var/lib/apt/lists/*; \
    mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"; \
    a2enmod rewrite headers

COPY docker/php.ini $PHP_INI_DIR/conf.d/zz-gestionale.ini
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/ports.conf /etc/apache2/ports.conf
COPY docker/avvio.sh /usr/local/bin/avvio
COPY docker/aggiorna-database.sh /usr/local/bin/aggiorna-database
RUN chmod 755 /usr/local/bin/avvio /usr/local/bin/aggiorna-database

WORKDIR /var/www/html
# Di root: chi serve le pagine non può cambiare il codice. Solo storage è suo
COPY --from=dipendenze /app ./
COPY --from=asset /app/public/build ./public/build
RUN rm -rf docker \
    && ln -s ../storage/app/public public/storage \
    && chown -R www-data:www-data storage \
    && chmod -R go-w .

ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stack \
    LOG_STACK=stderr,daily \
    DB_CONNECTION=mysql \
    INSTALLER_ENABLED=false \
    UPDATE_SELF_ENABLED=false \
    UPDATE_IMMAGINE=ghcr.io/fabiodalez-dev/gestionale-associazioni \
    AUTO_MIGRATE=false \
    PHP_MEMORY_LIMIT=256M

USER www-data
VOLUME /var/www/html/storage
EXPOSE 8080
HEALTHCHECK --interval=30s --timeout=5s --start-period=60s --retries=3 \
    CMD ["curl", "-fsS", "-o", "/dev/null", "http://127.0.0.1:8080/up"]
ENTRYPOINT ["avvio"]
CMD ["apache2-foreground"]
