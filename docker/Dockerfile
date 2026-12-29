FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader --ignore-platform-reqs

FROM php:8.1-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends libicu-dev libzip-dev \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql intl zip pcntl bcmath opcache \
    && rm -rf /var/lib/apt/lists/* \
    && a2enmod rewrite

COPY docker/php.ini /usr/local/etc/php/conf.d/app.ini
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf

WORKDIR /app
COPY . .
COPY --from=vendor /app/vendor ./vendor

# Git'da yo'q fayllar: kirish nuqtalari prod shablonidan, main-local'lar muhit o'zgaruvchilaridan o'qiydi.
# params-local.php (parollar) imagega kirmaydi — compose uni host'dan ulaydi.
RUN cp environments/prod/yii yii \
    && cp environments/prod/backend/web/index.php backend/web/index.php \
    && cp docker/config/common-main-local.php common/config/main-local.php \
    && cp docker/config/backend-main-local.php backend/config/main-local.php \
    && cp docker/config/console-main-local.php console/config/main-local.php \
    && for d in common backend console; do echo '<?php return [];' > "$d/config/params-local.php"; done \
    && sed -i 's/\r$//' yii docker/*.sh \
    && mkdir -p backend/runtime console/runtime backend/web/assets backend/web/policeFiles \
    && chown -R www-data:www-data backend/runtime console/runtime backend/web/assets backend/web/policeFiles
