FROM php:8.4-cli-bookworm

RUN apt-get update && apt-get install -y \
    git unzip \
    default-mysql-client \
    libpng-dev libjpeg62-turbo-dev \
    libfreetype6-dev libzip-dev \
    libonig-dev libicu-dev \
    && docker-php-ext-configure gd \
        --with-freetype --with-jpeg \
    && docker-php-ext-install -j4 \
        gd pdo_mysql bcmath zip mbstring intl \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app
