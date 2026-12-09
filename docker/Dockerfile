# The target image: the PHP version an app is moving to, plus Composer.
# Booster builds it on demand as booster-target:<php>-<stamp> and runs the app's tests in it.
# Its extension set matches Citadel, where WSU apps run, so the gate tests what
# will actually run: intl ldap soap zip gd pdo_mysql mysqli bcmath pcntl exif
# redis imagick oci8. Oracle Instant Client (for oci8) is downloaded by the
# installer from Oracle at build time on this machine; Booster never ships it.
# xdebug and pcov are not part of this image.
ARG PHP_VERSION=8.6
# Composer 2.3 and later require PHP 7.2.5, so builds for older PHP pass 2.2.
# The default is pinned by its multi-arch list digest, so every build gets the same Composer.
ARG COMPOSER_VERSION=2.11.1@sha256:8de2184c6de224f4689e8f80ed5f5edaf0030b6b8b7839a22a2bcb6722ac87d0
# Debian's current archive signing keys, for the archived releases below. Both
# images are pinned by their multi-arch list digests (amd64 and arm64 alike);
# only their key files are used. bullseye-slim carries the buster, bullseye and
# bookworm keys as separate files, trixie-slim the bullseye to trixie ring.
FROM debian:bullseye-slim@sha256:e5b6442dd2e9684cf5e87d8338b5968f3b348636fc0be6d7850a381e3731a2bd AS keys-bullseye
FROM debian:trixie-slim@sha256:8aa5a7bf5a1955bddbe7d74fcdd0b91ab30e74362a8b73af672b0481b35b44a0 AS keys-trixie
FROM composer:${COMPOSER_VERSION} AS composer

# Redis and imagick on PHP 8.6: the newest releases (phpredis 6.3.0, imagick
# 3.8.1) do not compile on 8.6 as shipped, so the 8.6 branch builds them from
# these tag archives with the remirepo patches in docker/patches/php8.6/. Drop
# the patches once phpredis and imagick publish releases that support 8.6.
ARG REDIS_VERSION=6.3.0
ARG REDIS_SHA256=cb8f81df1a275599e4f8ddcfec7e1f65ed1953e6f5673649149fd680ebff4cad
ARG IMAGICK_VERSION=3.8.1
ARG IMAGICK_SHA256=b0e9279ddf6e75a8c6b4068e16daec0475427dbca7ce2e144e30a51a88aa5ddc
FROM php:${PHP_VERSION}-cli
ARG REDIS_VERSION=6.3.0
ARG REDIS_SHA256=cb8f81df1a275599e4f8ddcfec7e1f65ed1953e6f5673649149fd680ebff4cad
ARG IMAGICK_VERSION=3.8.1
ARG IMAGICK_SHA256=b0e9279ddf6e75a8c6b4068e16daec0475427dbca7ce2e144e30a51a88aa5ddc
COPY --from=keys-bullseye /etc/apt/trusted.gpg.d/ /usr/local/share/booster-archive-keys/
COPY --from=keys-trixie /usr/share/keyrings/debian-archive-keyring.pgp /usr/local/share/booster-archive-keys/debian-archive-trixie-keyring.gpg
# PHP 5.5 through 8.0 sit on Debian releases (jessie, stretch, buster,
# bullseye) that have moved to archive.debian.org. Point apt at the archive,
# drop the dead <release>-updates lines and stop checking Valid-Until, whose
# dates the archive stamps long past. Newer releases keep their sources and
# keys untouched, and the staged keys are deleted either way.
# The keys an old image ships with expire (stretch's did in 2025), but the
# archive also signs those releases with newer keys, so the old images get the
# current keys and apt checks every signature as usual.
# Jessie needs three more things: its os-release has no VERSION_CODENAME (so
# the codename comes from VERSION), its sources may name httpredir.debian.org
# or a security.debian.org with no /debian-security path, and its archive is
# signed only by keys that have expired, so on jessie alone apt may install
# unsigned packages while this image builds; that setting is removed again
# once the last package is in. Like a time machine, but for apt.
RUN set -eux; \
    codename="$(. /etc/os-release && printf '%s' "${VERSION_CODENAME:-}")"; \
    if [ -z "${codename}" ]; then \
        codename="$(. /etc/os-release && printf '%s' "${VERSION:-}" | sed -n 's/.*(\([a-z]*\)).*/\1/p')"; \
    fi; \
    case "${codename}" in \
        jessie|stretch|buster|bullseye) \
            for k in /usr/local/share/booster-archive-keys/*.gpg; do \
                cp "${k}" "/etc/apt/trusted.gpg.d/booster-$(basename "${k}")"; \
            done; \
            for f in /etc/apt/sources.list /etc/apt/sources.list.d/*.list; do \
                [ -f "${f}" ] || continue; \
                sed -i \
                    -e 's|http://httpredir\.debian\.org|http://archive\.debian\.org|g' \
                    -e 's|http://deb\.debian\.org|http://archive\.debian\.org|g' \
                    -e 's|http://security\.debian\.org/debian-security|http://archive\.debian\.org/debian-security|g' \
                    -e 's|http://security\.debian\.org[[:space:]]|http://archive.debian.org/debian-security |g' \
                    -e 's|http://security\.debian\.org/*$|http://archive.debian.org/debian-security|g' \
                    -e "/[[:space:]]${codename}-updates/d" \
                    "${f}" \
            ; done; \
            for f in /etc/apt/sources.list.d/*.sources; do \
                [ -f "${f}" ] || continue; \
                sed -i \
                    -e 's|http://deb\.debian\.org|http://archive\.debian\.org|g' \
                    -e 's|http://security\.debian\.org|http://archive\.debian\.org|g' \
                    -e "s/[[:space:]]${codename}-updates//g" \
                    "${f}" \
            ; done; \
            printf 'Acquire::Check-Valid-Until "false";\n' > /etc/apt/apt.conf.d/99no-check-valid-until; \
            if [ "${codename}" = jessie ]; then \
                printf 'APT::Get::AllowUnauthenticated "true";\nAcquire::AllowInsecureRepositories "true";\n' > /etc/apt/apt.conf.d/99jessie-expired-keys; \
            fi \
        ;; \
    esac; \
    rm -rf /usr/local/share/booster-archive-keys
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && rm -rf /var/lib/apt/lists/*
# PHP 8.6 is ZTS on Debian trixie and ships without mbstring, and without
# pecl or pear. Build mbstring from the bundled source, then restore pecl and
# pear from PHP's own bundled installer, so the extension steps below run the
# same on 8.6 as on every older line. Every PHP before 8.6 skips this step.
RUN set -eux; \
    if php -r 'exit(PHP_VERSION_ID >= 80600 ? 0 : 1);'; then \
        apt-get update; \
        apt-get install -y --no-install-recommends libonig-dev; \
        docker-php-ext-install -j"$(nproc)" mbstring; \
        apt-get purge -y libonig-dev; \
        rm -rf /var/lib/apt/lists/*; \
        docker-php-source extract; \
        php -n -dshort_open_tag=0 -dopen_basedir= -derror_reporting=1803 -dmemory_limit=-1 \
            /usr/src/php/pear/install-pear-nozlib.phar -d /usr/local/lib/php -b /usr/local/bin; \
        docker-php-source delete; \
        pecl update-channels; \
        rm -rf /tmp/pear ~/.pearrc; \
        pecl version; \
    fi
COPY --from=mlocati/php-extension-installer:2.13.3@sha256:edda5f9d936fba9b495bdc96ecd19cc8fda7c2574f85db4574795644ae57b456 /usr/bin/install-php-extensions /usr/local/bin/
COPY patches/php8.6/ /usr/src/booster-patches/
# One extension step for every line, and the last step that touches apt. On
# PHP 8.6 and later, install-php-extensions takes everything but redis and
# imagick, which build from their patched tag archives (see the ARGs above);
# the ldd scan marks the runtime libraries the built extensions still need,
# so the build tools can be purged. Every older PHP keeps the original line.
RUN set -eux; \
    if php -r 'exit(PHP_VERSION_ID >= 80600 ? 0 : 1);'; then \
        install-php-extensions intl ldap soap zip gd pdo_mysql mysqli bcmath pcntl exif oci8; \
        savedAptMark="$(apt-mark showmanual)"; \
        apt-get update; \
        apt-get install -y --no-install-recommends $PHPIZE_DEPS libmagickwand-dev patch; \
        mkdir -p /usr/src/booster-ext; cd /usr/src/booster-ext; \
        curl -fsSL -o redis.tar.gz "https://github.com/phpredis/phpredis/archive/refs/tags/${REDIS_VERSION}.tar.gz"; \
        echo "${REDIS_SHA256} *redis.tar.gz" | sha256sum -c -; \
        curl -fsSL -o imagick.tar.gz "https://github.com/Imagick/imagick/archive/refs/tags/${IMAGICK_VERSION}.tar.gz"; \
        echo "${IMAGICK_SHA256} *imagick.tar.gz" | sha256sum -c -; \
        tar -xzf redis.tar.gz; tar -xzf imagick.tar.gz; \
        cd "phpredis-${REDIS_VERSION}"; \
        patch -p1 < "/usr/src/booster-patches/redis-${REDIS_VERSION}-php86.patch"; \
        phpize; ./configure; make -j "$(nproc)"; make install; \
        cd "../imagick-${IMAGICK_VERSION}"; \
        patch -p1 < "/usr/src/booster-patches/imagick-${IMAGICK_VERSION}-php86.patch"; \
        sed -i "s/@PACKAGE_VERSION@/${IMAGICK_VERSION}/" php_imagick.h; \
        phpize; ./configure; make -j "$(nproc)"; make install; \
        cd /; rm -rf /usr/src/booster-ext /usr/src/booster-patches; \
        docker-php-ext-enable redis imagick; \
        apt-mark auto '.*' > /dev/null; \
        apt-mark manual $savedAptMark; \
        { ldd "$PHP_INI_DIR/../../bin/php"; find /usr/local/lib/php/extensions -name '*.so' -exec ldd '{}' \; ; } \
            | awk '/=>/ { print $3 }' | sort -u \
            | xargs -r readlink -f | sort -u \
            | xargs -r dpkg-query --search 2>/dev/null | grep -E '^[^: ]+:' | cut -d: -f1 | sort -u | xargs -r apt-mark manual; \
        apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false; \
        rm -rf /var/lib/apt/lists/*; \
    else \
        install-php-extensions intl ldap soap zip gd pdo_mysql mysqli bcmath pcntl exif redis imagick oci8; \
    fi; \
    rm -f /etc/apt/apt.conf.d/99jessie-expired-keys
COPY --from=composer /usr/bin/composer /usr/bin/composer
WORKDIR /app
