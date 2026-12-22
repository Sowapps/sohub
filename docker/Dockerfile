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
COPY scripts/worker.php scripts/worker.php
COPY scripts/health.php scripts/health.php
RUN chmod -R a+rX /opt/sohub

FROM application AS test
COPY tests/ tests/
RUN chmod -R a+rX tests/
USER www-data
CMD ["sh", "-ec", "php tests/run.php && exec php tests/access.php"]
