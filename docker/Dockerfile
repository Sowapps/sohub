# @author Florent HAZARD <f.hazard@sowapps.com>
ARG PHP_IMAGE=sowapps/web5-php:8.5
FROM ${PHP_IMAGE} AS platform
RUN apt-get update \
    && apt-get install -y --no-install-recommends php8.5-pgsql \
    && apt-get purge -y npm nodejs \
    && rm -rf /var/lib/apt/lists/* \
    && ! command -v node \
    && ! command -v npm \
    && php -r 'exit(PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === 5 && extension_loaded("pdo_pgsql") ? 0 : 1);'
WORKDIR /opt/sohub

FROM platform AS dependencies
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-plugins --no-scripts --no-interaction --no-progress --prefer-dist

FROM platform AS application
COPY --from=dependencies /opt/sohub/vendor/ vendor/
COPY public/ public/
COPY scripts/install.php scripts/install.php
COPY src/ src/
COPY web/ web/
COPY database/ database/
COPY scripts/migrate.php scripts/migrate.php
COPY scripts/realtime.php scripts/realtime.php
COPY scripts/worker.php scripts/worker.php
COPY scripts/health.php scripts/health.php
# Avoid copying the dependency tree into a new layer on every source change.
RUN find /opt/sohub \( -type d ! -perm -005 -o -type f ! -perm -004 \) -exec chmod a+rX {} +

FROM application AS forge
COPY --chmod=0644 scripts/offer.php scripts/offer.php
COPY --chmod=0644 scripts/refresh.php scripts/refresh.php
COPY --chmod=0644 scripts/history.php scripts/history.php
COPY docker/forge.conf /etc/apache2/sites-available/000-default.conf
COPY docker/forge-keys.sh /opt/sohub/forge-keys.sh
RUN a2enmod rewrite setenvif env dir >/dev/null \
    && install -d -m 0700 -o www-data -g www-data /var/lib/sohub /run/sohub /var/lib/sohub-images \
    && chmod 0644 /opt/sohub/forge-keys.sh /etc/apache2/sites-available/000-default.conf \
    && apache2ctl -t

FROM application AS test
COPY tests/ tests/
RUN chmod -R a+rX tests/
USER www-data
CMD ["sh", "-ec", "php tests/run.php && exec php tests/access.php"]
