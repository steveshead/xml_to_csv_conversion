# Container image for deploying the XML to CSV converter to the web.
#
#   docker build -t xml-to-csv .
#   docker run -p 8080:8080 -e APP_PASSWORD=choose-a-password xml-to-csv
#
# Settings (environment variables):
#   APP_PASSWORD   password visitors must enter (required unless PUBLIC_ACCESS=true)
#   PUBLIC_ACCESS  set to true to allow anyone without a password
#   PORT           port to listen on (default 8080; most hosts set this for you)
#   MAX_UPLOAD     largest XML file accepted (default 1G)
#   RETENTION_MINUTES  how long converted files are kept (default 60)
FROM php:8.3-apache

# The zip extension powers "Download all (.zip)". XMLReader is built in.
# libzip-dev stays installed: it's small, and it keeps the zip library the
# extension needs without naming a Debian-release-specific package.
RUN apt-get update \
    && apt-get install -y --no-install-recommends libzip-dev \
    && docker-php-ext-install zip \
    && rm -rf /var/lib/apt/lists/*

ENV PORT=8080 \
    MAX_UPLOAD=1G \
    APACHE_DOCUMENT_ROOT=/var/www/app/web

# Serve only web/; listen on $PORT, which Apache reads from the environment.
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri 's!^Listen 80$!Listen ${PORT}!' /etc/apache2/ports.conf \
    && sed -ri 's!<VirtualHost \*:80>!<VirtualHost *:${PORT}>!' /etc/apache2/sites-available/000-default.conf \
    && echo 'ServerName localhost' > /etc/apache2/conf-available/servername.conf \
    && printf 'ServerTokens Prod\nServerSignature Off\n' > /etc/apache2/conf-available/hide-version.conf \
    && a2enconf servername hide-version

COPY docker/php.ini /usr/local/etc/php/conf.d/xml-to-csv.ini
COPY docker/apache.conf /etc/apache2/conf-available/xml-to-csv.conf
RUN a2enconf xml-to-csv
COPY docker/entrypoint.sh /usr/local/bin/xml-to-csv-entrypoint
COPY lib /var/www/app/lib
COPY bin /var/www/app/bin
COPY web /var/www/app/web
RUN chmod +x /usr/local/bin/xml-to-csv-entrypoint

EXPOSE 8080
HEALTHCHECK --interval=30s --timeout=5s CMD curl -fsS "http://localhost:${PORT}/health.php" || exit 1

ENTRYPOINT ["xml-to-csv-entrypoint"]
CMD ["apache2-foreground"]
