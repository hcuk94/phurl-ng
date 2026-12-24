FROM composer:2@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e AS country-deps
WORKDIR /build
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --no-plugins --prefer-dist --classmap-authoritative

FROM php:8.4-apache-trixie@sha256:1811802e779f3f1926156ff8d1b299437cc161cd8272c2db0144bb79273fcff9
RUN apt-get update && apt-get upgrade -y --no-install-recommends && \
    docker-php-ext-install -j2 pdo_mysql && \
    apt-get purge -y --auto-remove $PHPIZE_DEPS libc6-dev libc-dev-bin linux-libc-dev libcrypt-dev && rm -rf /var/lib/apt/lists/* && \
    a2enmod rewrite headers && \
    sed -i 's/^Listen 80$/Listen 8080/' /etc/apache2/ports.conf
COPY --chmod=0644 docker/phurl.conf /etc/apache2/sites-available/000-default.conf
COPY --chmod=0644 docker/php.ini /usr/local/etc/php/conf.d/phurl.ini
COPY --from=country-deps /build/vendor /opt/phurl/vendor
COPY --chmod=0444 composer.lock /opt/phurl/composer.lock
WORKDIR /var/www/html
COPY index.php go.php password.php password_reset.php update_url.php ./
COPY --chmod=0444 VERSION ./VERSION
COPY admin/ admin/
COPY api/ api/
COPY includes/config.php includes/UrlPolicy.php includes/country-attribution.php includes/DestinationReputation.php includes/functions.php includes/version.php includes/stats.php includes/stats-geography.php includes/dynstats.php includes/theme-assets.php includes/theme-asset.php includes/
COPY includes/data/world-countries.json includes/data/world-countries.json
COPY includes/themes/default/header.php includes/themes/default/footer.php includes/themes/default/phurl.js includes/themes/default/style.css includes/themes/default/enter-url-here.png includes/themes/default/
COPY includes/themes/default/forms/shorten.php includes/themes/default/forms/
COPY images/ images/
COPY scripts/create-admin.php /opt/phurl/create-admin.php
COPY scripts/migrate.php /opt/phurl/migrate.php
COPY scripts/check-releases.php /opt/phurl/check-releases.php
# Keep the initializer outside the HTTP document root.
RUN sed -i "s|__DIR__.'/../includes/|'/var/www/html/includes/|g" /opt/phurl/create-admin.php /opt/phurl/migrate.php /opt/phurl/check-releases.php \
    && chmod -R a=rX /var/www/html /opt/phurl
COPY --chown=0:0 --chmod=0444 docs/Phurl-2.4.2-LICENSE.txt /usr/share/doc/phurl-ng/Phurl-2.4.2-LICENSE.txt
ENV APACHE_RUN_DIR=/tmp APACHE_LOCK_DIR=/tmp APACHE_PID_FILE=/tmp/apache2.pid
EXPOSE 8080
USER www-data
HEALTHCHECK --interval=10s --timeout=3s --retries=6 CMD ["php","-r","$s=@fsockopen('127.0.0.1',8080,$errno,$errstr,2); exit($s ? 0 : 1);"]
CMD ["apache2-foreground"]
