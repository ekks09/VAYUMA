FROM php:8.3-apache-bookworm
# python3-certifi: runtime ingestion (cron/community_ingest.php) verifies every
# publisher against the certifi CA bundle, so the deployed host uses the same
# roots the pipeline was tested with instead of whatever the base image ships.
RUN apt-get update && apt-get install -y --no-install-recommends libonig-dev libcurl4-openssl-dev libjpeg62-turbo-dev libpng-dev libwebp-dev libsodium-dev libzip-dev ca-certificates python3 python3-pil python3-certifi \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" mysqli mbstring curl gd sodium zip exif \
    && a2enmod rewrite headers setenvif env \
    && rm -rf /var/lib/apt/lists/*
ENV APACHE_DOCUMENT_ROOT=/var/www/html/vayuma PORT=8080 APP_ENV=staging VAYUMA_FEED_APP_ROOT=/var/www/html/vayuma
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf \
    && sed -ri 's/Listen 80/Listen 8080/' /etc/apache2/ports.conf \
    && sed -ri 's/<VirtualHost \*:80>/<VirtualHost *:8080>/' /etc/apache2/sites-available/000-default.conf
COPY VAYUMA_8/vayuma/ /var/www/html/vayuma/
COPY scripts/community_seed_pipeline/ /opt/vayuma/community_seed_pipeline/
# The image carries the offline-capable Python pipeline, source manifest and
# local fixture catalogue. Image construction must be deterministic: it never
# contacts external content providers (FAO, CGIAR, ILRI, ReliefWeb, ...) and
# never generates feed content. The feed artifact pair is a refreshable
# runtime cache written by server-side ingestion after deployment
# (cron/community_ingest.php + .github/workflows/community-feed-refresh.yml),
# so a provider outage can never break a build and a build can never ship
# fabricated posts. This step validates the packaged application itself:
# source-manifest schema and media policy, fixture catalogue readability,
# link-safety behaviour, pipeline imports — plus full content-integrity
# checks (schema, non-fixture, media completeness, zero-link safety) if an
# artifact pair is present in the context. Fail-closed either way.
RUN test -s /opt/vayuma/community_seed_pipeline/sources.json \
    && test -s /opt/vayuma/community_seed_pipeline/fixtures/community_feed_fixture.jsonl \
    && python3 /opt/vayuma/community_seed_pipeline/verify_packaged_artifacts.py --offline
# Fail the build if the verified-TLS implementation is not supported by this image.
RUN php -r 'require "/var/www/html/vayuma/config/db_tls.php"; $flags = vayuma_verified_mysqlnd_flags(mysqli_get_client_info(), PHP_VERSION_ID, extension_loaded("openssl")); if (!($flags & MYSQLI_CLIENT_SSL) || !($flags & (1 << 30))) exit(1);'
COPY VAYUMA_8/ops/php-production.ini /usr/local/etc/php/conf.d/vayuma.ini
RUN chown -R www-data:www-data /var/www/html/vayuma
EXPOSE 8080
