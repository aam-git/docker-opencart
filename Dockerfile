# =============================================================================
# OpenCart 3.0.3.6 Docker Container
# =============================================================================
#
# PHP 8.4 with Apache. Existing 3.0.3.x stores mounted at /var/www are
# upgraded in place. New stores can be installed from the CLI or the web installer.
#
# Author: Aaron M <info@aamservices.uk>
# Repository: https://github.com/aam-git/docker-opencart
# =============================================================================

FROM php:8.4-apache

LABEL org.opencontainers.image.title="OpenCart Docker Container"
LABEL org.opencontainers.image.description="OpenCart 3.0.3.6 on PHP 8.4, compatible with existing 3.0.3.x volumes"
LABEL org.opencontainers.image.version="3.0.3.6"
LABEL org.opencontainers.image.authors="Aaron Moy <info@aamservices.uk>"
LABEL org.opencontainers.image.url="https://github.com/aam-git/docker-opencart"
LABEL org.opencontainers.image.source="https://github.com/aam-git/docker-opencart"
LABEL org.opencontainers.image.licenses="MIT"
LABEL maintainer="aaron <info@aamservices.uk>"

# mbstring on PHP 8.4 needs Oniguruma headers. The official image does not ship them.
# Extensions are installed one at a time. A parallel install can delete modules/ mid-copy.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
        default-mysql-client \
        libfreetype-dev \
        libicu-dev \
        libjpeg-dev \
        libonig-dev \
        libpng-dev \
        libwebp-dev \
        libxml2-dev \
        libzip-dev \
        rsync \
        unzip; \
    docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp; \
    docker-php-ext-install gd; \
    docker-php-ext-install bcmath; \
    docker-php-ext-install exif; \
    docker-php-ext-install intl; \
    docker-php-ext-install mbstring; \
    docker-php-ext-install mysqli; \
    docker-php-ext-install opcache; \
    docker-php-ext-install pdo_mysql; \
    docker-php-ext-install soap; \
    docker-php-ext-install zip; \
    cp "${PHP_INI_DIR}/php.ini-production" "${PHP_INI_DIR}/php.ini"; \
    a2enmod rewrite headers remoteip setenvif; \
    rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html

ENV OPENCART_VER=3.0.3.6 \
    OPENCART_MD5=ff9034c333c2f818e0727918c1132f2a \
    OPENCART_FILE=opencart.zip

ENV OPENCART_URL=https://github.com/opencart/opencart/releases/download/${OPENCART_VER}/opencart-${OPENCART_VER}.zip

# Keep a pristine tree outside /var/www. A volume mounted at /var/www hides
# the files baked into the image, so upgrades are copied from /usr/src/opencart.
COPY patch-modification-opcache.php /tmp/patch-modification-opcache.php
RUN set -eux; \
    curl -fsSL --retry 3 --retry-delay 5 -o "/tmp/${OPENCART_FILE}" "${OPENCART_URL}"; \
    echo "${OPENCART_MD5}  /tmp/${OPENCART_FILE}" | md5sum -c; \
    mkdir -p /tmp/opencart-unpack /usr/src/opencart; \
    unzip -q "/tmp/${OPENCART_FILE}" 'upload/*' -d /tmp/opencart-unpack; \
    cp -a /tmp/opencart-unpack/upload/. /usr/src/opencart/; \
    rm -rf /tmp/opencart-unpack "/tmp/${OPENCART_FILE}"; \
    # PHP 8 no longer passes errcontext into error handlers.
    sed -i 's/array \$errcontext)/array \$errcontext = [])/' /usr/src/opencart/install/cli_install.php; \
    # PHP 8.2+ compatibility: respect error_reporting() bitmask in CLI, framework, and startup error handlers.
    sed -i 's/error_reporting(E_ALL);/error_reporting(E_ALL \& ~E_DEPRECATED \& ~E_USER_DEPRECATED);/' /usr/src/opencart/install/cli_install.php; \
    sed -i 's/if (0 === error_reporting())/if (!(error_reporting() \& \$errno))/' /usr/src/opencart/install/cli_install.php; \
    sed -i 's/if (error_reporting() === 0)/if (!(error_reporting() \& (int)\$code))/' /usr/src/opencart/system/framework.php /usr/src/opencart/admin/controller/startup/error.php /usr/src/opencart/catalog/controller/startup/error.php; \
    # 3.0.3.6 cli_install.php omitted DIR_STORAGE needed by startup.php.
    sed -i "/define('DIR_MODIFICATION'/a define('DIR_STORAGE', DIR_SYSTEM . 'storage/');" /usr/src/opencart/install/cli_install.php; \
    # MySQL 8.0 removed the MYSQL40 SQL mode.
    sed -i 's/MYSQL40//g' /usr/src/opencart/install/model/install/install.php /usr/src/opencart/install/cli_install.php; \
    # 1006 disables every modification. Leave the records as the shop set them.
    sed -i '/modification` SET status = 0/d' /usr/src/opencart/install/model/upgrade/1006.php; \
    # Deprecations must not reach the error handler. Logging each one makes admin slow.
    php -r '$path="/usr/src/opencart/system/startup.php"; $source=file_get_contents($path); $needle="error_reporting(E_ALL);"; $replace="error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);"; if ($source===false || substr_count($source, $needle)!==1) { fwrite(STDERR, "startup.php error_reporting anchor was not found\n"); exit(1);} if (file_put_contents($path, str_replace($needle, $replace, $source))===false) { fwrite(STDERR, "startup.php could not be updated\n"); exit(1);}'; \
    # Drop OPcache after a modification refresh or clear so the new files are used on the next request.
    php /tmp/patch-modification-opcache.php; \
    rm -f /tmp/patch-modification-opcache.php; \
    cp -a /usr/src/opencart/. /var/www/html/; \
    if [ -s /var/www/html/config-dist.php ]; then \
        cp /var/www/html/config-dist.php /var/www/html/config.php; \
    else \
        : > /var/www/html/config.php; \
    fi; \
    if [ -s /var/www/html/admin/config-dist.php ]; then \
        cp /var/www/html/admin/config-dist.php /var/www/html/admin/config.php; \
    else \
        : > /var/www/html/admin/config.php; \
    fi; \
    if [ ! -f /var/www/html/.htaccess ] && [ -f /var/www/html/.htaccess.txt ]; then \
        cp /var/www/html/.htaccess.txt /var/www/html/.htaccess; \
    fi; \
    chown -R www-data:www-data /var/www/html; \
    find /var/www/html -type d -exec chmod 755 {} +; \
    find /var/www/html -type f -exec chmod 644 {} +; \
    chmod 775 /var/www/html/image /var/www/html/system/storage; \
    chmod 666 /var/www/html/config.php /var/www/html/admin/config.php; \
    chmod -R a+rX /usr/src/opencart

COPY opencart-apache.conf /etc/apache2/conf-available/opencart.conf
COPY entrypoint.sh /usr/local/bin/entrypoint.sh
COPY opencart-maint.php /usr/local/bin/opencart-maint.php
COPY opencart-php8-repair.ocmod.xml /usr/local/share/opencart/opencart-php8-repair.ocmod.xml
COPY aam-php8-repair.ocmod.xml /usr/local/share/opencart/aam-php8-repair.ocmod.xml

RUN a2enconf opencart && chmod 755 /usr/local/bin/entrypoint.sh /usr/local/bin/opencart-maint.php

EXPOSE 80 443

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["apache2-foreground"]
