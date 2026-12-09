# Environnement de développement du webmail : PHP 8.2 CLI (Debian bookworm)
# avec les extensions exigées par composer.json et Composer 2.
FROM php:8.2-cli-bookworm AS dev

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        git \
        unzip \
        libc-client-dev \
        libkrb5-dev \
        libonig-dev \
        libxml2-dev \
        libzip-dev \
        libssl-dev; \
    docker-php-ext-configure imap --with-kerberos --with-imap-ssl; \
    docker-php-ext-install -j"$(nproc)" imap mbstring zip; \
    rm -rf /var/lib/apt/lists/*

# fileinfo, openssl, dom et pdo_sqlite (préférences) sont déjà compilés dans l'image officielle :
# on vérifie leur présence pour échouer tôt si cela change.
RUN set -eux; \
    for ext in imap mbstring fileinfo openssl dom zip pdo_sqlite; do \
        php -m | grep -qix "$ext" || { echo "Extension manquante : $ext" >&2; exit 1; }; \
    done

COPY docker/php/webmail-dev.ini /usr/local/etc/php/conf.d/zz-webmail-dev.ini
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Cache Composer accessible quel que soit l'UID utilisé à l'exécution.
ENV COMPOSER_HOME=/tmp/composer \
    COMPOSER_CACHE_DIR=/tmp/composer/cache
RUN mkdir -p /tmp/composer/cache && chmod -R 0777 /tmp/composer

WORKDIR /app
EXPOSE 8080
CMD ["php", "-S", "0.0.0.0:8080", "-t", "public", "bin/dev-router.php"]

# Image autonome de la démo (compose.demo.yaml) : code copié, dépendances de
# production installées, aucun .env (configuration par variables d'environnement).
FROM dev AS demo
ARG APP_UID=1000
RUN useradd --uid "${APP_UID}" --create-home webmail && chown webmail:webmail /app
COPY --chown=webmail:webmail . /app
USER webmail
RUN composer install --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader \
    && mkdir -p storage cache/login cache/twig uploads/temp \
    && chmod 0700 storage cache/login uploads/temp

# Contacts d'exemple (idempotent), puis serveur PHP intégré.
CMD ["sh", "-c", "php bin/seed-demo-contacts.php && exec php -S 0.0.0.0:8080 -t public bin/dev-router.php"]
