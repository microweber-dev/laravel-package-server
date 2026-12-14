# Laravel 11 requires PHP >= 8.2. The satis build itself runs in the separate
# composer/satis image (see run-docker-satis-build.sh), so this image only needs
# to run the app + queue workers.
FROM php:8.3-cli
RUN apt-get update -y && apt-get install -y openssl zip unzip git curl libonig-dev libfreetype6-dev libjpeg-dev libcurl4-openssl-dev libpng-dev libwebp-dev libxml2-dev libmagickwand-dev libkrb5-dev libbz2-dev libzip-dev libtidy-dev
RUN apt-get install -y libc-client-dev
RUN apt-get install -y htop
RUN apt-get install -y wget
RUN apt-get install -y jq libjq1
RUN apt-get install -y ftp-upload
RUN apt-get install -y lftp
RUN apt-get install -y ncftp




RUN curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer

RUN docker-php-ext-configure gd --with-freetype --with-webp --with-jpeg && \
    docker-php-ext-install gd

RUN docker-php-ext-install pdo_mysql pdo_sqlite zip dom curl mbstring intl pcntl bcmath
WORKDIR /app
COPY . /app
# The actual Satis build runs in the composer/satis image at runtime, so the
# legacy /app/satis-builder vendor install is no longer required here.
RUN cd /app/ && composer install --no-interaction --no-dev --prefer-dist


