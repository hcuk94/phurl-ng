FROM php:8.4-apache-bookworm
RUN docker-php-ext-install -j2 pdo_mysql && a2enmod rewrite headers && \
    sed -i 's/^Listen 80$/Listen 8080/' /etc/apache2/ports.conf
COPY docker/phurl.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/phurl.ini
WORKDIR /var/www/html
COPY index.php go.php password.php password_reset.php update_url.php ./
COPY admin/ admin/
COPY api/ api/
COPY includes/ includes/
COPY images/ images/
COPY scripts/create-admin.php /opt/phurl/create-admin.php
# Keep the initializer outside the HTTP document root.
RUN sed -i "s|__DIR__.'/../includes/|'/var/www/html/includes/|g" /opt/phurl/create-admin.php \
    && chmod -R a=rX /var/www/html /opt/phurl
ENV APACHE_RUN_DIR=/tmp APACHE_LOCK_DIR=/tmp APACHE_PID_FILE=/tmp/apache2.pid
EXPOSE 8080
USER www-data
CMD ["apache2-foreground"]
