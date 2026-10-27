FROM php:8.3-fpm

# Расширения PHP, необходимые Symfony и Doctrine
RUN apt-get update && apt-get install -y --no-install-recommends \
        git \
        curl \
        unzip \
        libicu-dev \
        libzip-dev \
        libonig-dev \
        libpng-dev \
    && docker-php-ext-configure intl \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql intl zip mbstring opcache \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Composer ставим не в образ, а в примонтированный volume (см. README):
# в dev-режиме исходники живут на хосте, vendor удобнее держать рядом с ними.
ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_MEMORY_LIMIT=-1

COPY docker-entrypoint.sh /usr/local/bin/llgw-entrypoint.sh
RUN chmod +x /usr/local/bin/llgw-entrypoint.sh

ENTRYPOINT ["llgw-entrypoint.sh"]
CMD ["php-fpm"]
