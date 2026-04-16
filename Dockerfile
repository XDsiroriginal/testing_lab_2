FROM php:8.2-apache

# Устанавливаем зависимости для SQLite
RUN apt-get update && apt-get install -y \
    libsqlite3-dev \
    && rm -rf /var/lib/apt/lists/*

# Собираем расширения PHP
RUN docker-php-ext-install pdo pdo_sqlite

# Включаем mod_rewrite и разрешаем .htaccess
RUN a2enmod rewrite
RUN sed -i 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf

# Создаем директории и настраиваем права
RUN mkdir -p /var/www/html/data /var/www/html/uploads
RUN chown -R www-data:www-data /var/www/html/data /var/www/html/uploads

# Меняем DocumentRoot на папку public
RUN sed -i 's|/var/www/html|/var/www/html/public|g' /etc/apache2/sites-available/000-default.conf

EXPOSE 80