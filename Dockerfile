FROM php:8.2-apache

# Sistem bağımlılıkları ve PHP eklentileri (Panel gereksinimleri: pdo_mysql, sodium, gd, curl, mbstring vb.)
RUN apt-get update && apt-get install -y \
    libpng-dev \
    libjpeg-dev \
    libfreetype6-dev \
    libonig-dev \
    libcurl4-openssl-dev \
    libsodium-dev \
    libzip-dev \
    unzip \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) \
        pdo_mysql \
        mbstring \
        gd \
        curl \
        sodium \
        opcache \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/*

# .htaccess kurallarının çalışması için AllowOverride All ayarı ve sunucu banner gizleme
RUN sed -i '/<Directory \/var\/www\/>/,/<\/Directory>/ s/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf \
    && echo "ServerTokens Prod\nServerSignature Off\nServerName localhost" >> /etc/apache2/apache2.conf

# PHP zaman aşımı, bellek ve güvenlik ayarları
RUN echo "max_execution_time = 300\nmemory_limit = 256M\nupload_max_filesize = 64M\npost_max_size = 64M\nexpose_php = Off\nsession.use_strict_mode = 1\nsession.cookie_httponly = 1" > /usr/local/etc/php/conf.d/custom.ini

WORKDIR /var/www/html
