# syntax=docker/dockerfile:1
#
# FALLBACK base image: an approximation of Citadel's PHP image for the app's line
# (citadel/php-apache:8.6r1) for developers who cannot build or pull the real one. Same official php image,
# same users, Apache modules, PHP extensions and Node 22. It leaves out what local work rarely needs: Oracle
# Instant Client (oci8), imagick and ssmtp. It is NOT the real image, so run the real one before you trust a release.
# On PHP 8.6 (ZTS, no pecl, no mbstring) the template restores PEAR from PHP's bundled installer, builds mbstring, and
# builds redis 6.3.0 from its GitHub tag with the remirepo patch in .squire/fallback/patches/php8.6/ until phpredis
# ships a release that supports 8.6; the fallback still has no oci8, imagick or ssmtp, and no xdebug or pcov on 8.6 (neither has a stable 8.6 release; Citadel's 8.6r1 has neither).
# Build it, then pass it to .squire/Dockerfile or .squire/portable.Dockerfile as BASE_IMAGE:
#   docker build -f .squire/base-fallback.Dockerfile -t squire/php-parity-base:8.6r1 .squire

# Pinned by the digest of each multi-arch list, so the same bytes build on an arm64 laptop or CI runner
# and an amd64 server. To bump one, see Image hardening in the docs: read the new list's digest with
# `docker buildx imagetools inspect`, check it lists linux/amd64 and linux/arm64, and replace the whole reference.
# Every name is written in full, registry and all, because Buildah and Podman refuse a short name (`composer:2`)
# where their short-name mode is enforcing. Each one is a build argument, so a pull-through proxy or a mirror swaps
# only the registry part and keeps the tag and digest (Image hardening in the docs has the recipe).
ARG PHP_IMAGE=docker.io/library/php:8.6.0-apache@sha256:17e914da4f48db2a395f3a9e69206cd311b2d8dfdebc802477a31a69a246ecff
ARG NODE_IMAGE=docker.io/library/node:22.23.5-trixie-slim@sha256:f0960f8dc047f358e3fb428f36ccba21732194fa5f0cac849f401e63e62fb9e6
ARG COMPOSER_IMAGE=docker.io/library/composer:2.11.2@sha256:cd3a90dc5624c59a2f9ddf80dad08569f06416db31de519024f249d63bca554b
FROM ${NODE_IMAGE} AS node

FROM ${COMPOSER_IMAGE} AS composer

FROM ${PHP_IMAGE}

ARG CITADEL_SOURCE_UID=1000
ARG CITADEL_SOURCE_GID=1000
ARG CITADEL_CONTAINER_UID=1001
ARG CITADEL_CONTAINER_GID=1001
ARG REDIS_VERSION=6.3.0
ARG REDIS_SHA256=cb8f81df1a275599e4f8ddcfec7e1f65ed1953e6f5673649149fd680ebff4cad

ENV APACHE_RUN_USER=prisoner \
    APACHE_RUN_GROUP=prisoner \
    APACHE_LOG_DIR=/citadel/logs/apache

WORKDIR /

# The host-matching "citadel" user owns the source; "prisoner" is the user Apache runs as.
# The numbers come from the host, so they may already belong to another account in the base image, or to each
# other (a host with gid 1001, like the GitHub runners, collides with prisoner's default 1001). --non-unique lets
# both names resolve to the requested numbers anyway; the container only ever refers to them by name.
RUN set -eux; \
    groupadd --non-unique --gid "$CITADEL_SOURCE_GID" citadel; \
    useradd --non-unique --uid "$CITADEL_SOURCE_UID" --gid "$CITADEL_SOURCE_GID" -m --home-dir /citadel --shell /bin/bash citadel; \
    chmod 755 /citadel; \
    groupadd --non-unique --gid "$CITADEL_CONTAINER_GID" prisoner; \
    useradd --non-unique --uid "$CITADEL_CONTAINER_UID" --gid "$CITADEL_CONTAINER_GID" -s /usr/sbin/nologin prisoner

# Apache logs are real files, because the vhost pipes them through rotatelogs.
RUN a2enmod rewrite headers \
    && rm -f "$APACHE_LOG_DIR"/error.log "$APACHE_LOG_DIR"/access.log "$APACHE_LOG_DIR"/other_vhosts_access.log \
    && mkdir -p "$APACHE_LOG_DIR" \
    && touch "$APACHE_LOG_DIR"/error.log \
    && chown -R "$APACHE_RUN_USER:$APACHE_RUN_GROUP" "$APACHE_LOG_DIR" \
    && chmod -R ug+rwX,o+rX,go-w "$APACHE_LOG_DIR"

# PHP files go to PHP; the same snippet Citadel writes.
RUN { \
        echo '<FilesMatch \.php$>'; \
        echo '\tSetHandler application/x-httpd-php'; \
        echo '</FilesMatch>'; \
        echo; \
        echo 'DirectoryIndex disabled'; \
        echo 'DirectoryIndex index.php index.html'; \
        echo; \
        echo '<Directory /var/www/>'; \
        echo '\tOptions -Indexes'; \
        echo '\tAllowOverride All'; \
        echo '</Directory>'; \
    } | tee "$APACHE_CONFDIR/conf-available/docker-php.conf" \
    && a2enconf docker-php

# Apache says less about itself: ServerTokens Prod, ServerSignature Off, TraceEnable Off. The zz- name loads
# it after Debian's security.conf, so its values win.
COPY apache-hardening.conf "$APACHE_CONFDIR/conf-available/zz-squire-hardening.conf"
RUN a2enconf zz-squire-hardening

# PHP 8.6's image is ZTS and ships without pecl or pear; restore them with PHP's own bundled installer, the exact
# command Citadel's 8.6r1 image uses. Earlier lines already have pecl, so the step is a no-op there.
RUN set -eux; \
    if ! command -v pecl >/dev/null 2>&1; then \
        docker-php-source extract; \
        php -n -dshort_open_tag=0 -dopen_basedir= -derror_reporting=1803 -dmemory_limit=-1 \
            /usr/src/php/pear/install-pear-nozlib.phar -d /usr/local/lib/php -b /usr/local/bin; \
        docker-php-source delete; \
        pecl update-channels; \
        rm -rf /tmp/pear ~/.pearrc; \
    fi; \
    pecl version

# The remirepo patch for phpredis 6.3.0 on PHP 8.6 (and its README); the 8.6 branch of the extensions step applies it,
# and no earlier line ever reads the folder.
COPY fallback/patches/php8.6/ /usr/src/squire-patches/

# The extensions Citadel adds, minus oci8 and imagick.
RUN set -eux; \
    savedAptMark="$(apt-mark showmanual)"; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        $PHPIZE_DEPS libicu-dev libldap2-dev libsasl2-dev libzip-dev libjpeg-dev libpng-dev libxml2-dev \
        libfreetype6-dev libwebp-dev libonig-dev patch; \
    docker-php-ext-configure ldap --with-libdir="lib/$(dpkg-architecture -qDEB_HOST_MULTIARCH)"; \
    docker-php-ext-configure gd --with-jpeg --with-freetype --with-webp; \
    docker-php-ext-install -j "$(nproc)" intl ldap soap zip ftp gd pdo_mysql mysqli bcmath pcntl exif; \
    php -m | grep -qx mbstring || docker-php-ext-install -j "$(nproc)" mbstring; \
    if php -r 'exit(PHP_VERSION_ID >= 80600 ? 0 : 1);'; then \
        curl -fsSL -o redis.tar.gz https://github.com/phpredis/phpredis/archive/refs/tags/${REDIS_VERSION}.tar.gz; \
        echo "${REDIS_SHA256} *redis.tar.gz" | sha256sum -c -; \
        mkdir -p /usr/src/squire-ext; \
        tar -xzf redis.tar.gz -C /usr/src/squire-ext --strip-components=1; \
        rm -f redis.tar.gz; \
        cd /usr/src/squire-ext; \
        patch -p1 < /usr/src/squire-patches/redis-${REDIS_VERSION}-php86.patch; \
        phpize; \
        ./configure; \
        make -j "$(nproc)"; \
        make install; \
        cd /; \
        rm -rf /usr/src/squire-ext /usr/src/squire-patches; \
        docker-php-ext-enable redis; \
    else \
        pecl install redis; \
        docker-php-ext-enable redis; \
    fi; \
    apt-mark auto '.*' > /dev/null; \
    apt-mark manual $savedAptMark; \
    { ldd "$PHP_INI_DIR/../../bin/php"; find /usr/local/lib/php/extensions -name '*.so' -exec ldd '{}' \; ; } \
        | awk '/=>/ { print $3 }' | sort -u \
        | xargs -r readlink -f | sort -u \
        | xargs -r dpkg-query --search 2>/dev/null | grep -E '^[^: ]+:' | cut -d: -f1 | sort -u | xargs -r apt-mark manual; \
    apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false; \
    rm -rf /var/lib/apt/lists/*

# opcache: newer official images load it already and PHP 8.5 builds it in; enable it only when missing.
# The settings are in .squire/php.ini, which the app image copies in.
RUN php -m | grep -qx 'Zend OPcache' || docker-php-ext-enable opcache

# Composer's runtime tooling, plus Composer itself (Citadel downloads it at first boot; locally it is copied from the
# pinned Composer image so the container does not need the network to start). 2.11.1, because 2.10 is no longer
# maintained and Composer, like Beethoven, keeps writing after the old score stops getting fixes.
RUN apt-get update && apt-get install -y --no-install-recommends git openssh-client wget zip unzip curl \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer /usr/bin/composer /usr/local/bin/composer

# Node 22 and corepack, copied from the official Node image instead of piping a setup script into a shell (S4).
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx \
    && ln -s ../lib/node_modules/corepack/dist/corepack.js /usr/local/bin/corepack

# Citadel's entrypoint, reduced to what matters locally: run the deployments/ scripts once per file name as the
# `citadel` user, then start Apache. The semantics follow the platform's deployments runner.
COPY fallback/citadel-apache-entrypoint fallback/citadel-deploy /usr/local/bin/
RUN chmod 755 /usr/local/bin/citadel-apache-entrypoint /usr/local/bin/citadel-deploy

EXPOSE 80
CMD ["apache2-foreground"]
