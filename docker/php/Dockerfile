ARG PHP_VERSION=8.3
FROM php:${PHP_VERSION}-cli-bookworm

ARG OMEKA_VERSION=v4.2.1
ARG PHPSTAN_VERSION=2.3.7
ENV DEBIAN_FRONTEND=noninteractive \
    COMPOSER_ALLOW_SUPERUSER=1

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates \
        git \
        libcurl4-openssl-dev \
        libfreetype6-dev \
        libicu-dev \
        libjpeg62-turbo-dev \
        libonig-dev \
        libpng-dev \
        libxml2-dev \
        libzip-dev \
        unzip \
    && rm -rf /var/lib/apt/lists/*

RUN docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" \
        curl \
        exif \
        gd \
        intl \
        mbstring \
        pdo_mysql \
        xml \
        zip \
    && pecl install pcov \
    && docker-php-ext-enable pcov \
    && echo 'memory_limit = 1G' > /usr/local/etc/php/conf.d/zz-teams.ini

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY docker/php/start.sh /usr/local/bin/start-omeka

# Omeka S is installed with its dev dependencies (PHPUnit, laminas-test,
# php-cs-fixer) because, as with upstream modules, the Teams test suite runs
# on Omeka's own test tooling: vendor/bin/phpunit -c modules/Teams/phpunit.xml.dist
RUN git clone --branch "${OMEKA_VERSION}" --depth 1 https://github.com/omeka/omeka-s.git /var/www/omeka-s \
    && composer install \
        --working-dir=/var/www/omeka-s \
        --no-interaction \
        --no-progress \
    && mkdir -p /var/www/omeka-s/files /var/www/omeka-s/logs /var/www/omeka-s/modules \
    && chmod +x /usr/local/bin/start-omeka \
    && chown -R www-data:www-data /var/www/omeka-s

# PHPStan is not an Omeka dependency; install the standalone PHAR.
RUN curl -fsSL -o /usr/local/bin/phpstan \
        "https://github.com/phpstan/phpstan/releases/download/${PHPSTAN_VERSION}/phpstan.phar" \
    && chmod +x /usr/local/bin/phpstan

WORKDIR /var/www/omeka-s

EXPOSE 8080

USER www-data

CMD ["/usr/local/bin/start-omeka"]
