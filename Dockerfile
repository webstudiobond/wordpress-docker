ARG PHP_VERSION=8.5

FROM wordpress:cli-3.0.1-php8.6@sha256:8e82733c0547551e639bcb6f0dbc76534afa4c6957a84d94bbb43944ae531b0f AS wpcli-donor

FROM wordpress:7.2.0-php8.6-fpm-alpine@sha256:478060ce682283ca6731bdfd835bda7e7a11dac9f66de0ed22411b73ce118b3a AS wordpress-donor

FROM --platform=$BUILDPLATFORM golang:1.27.5-alpine3.25@sha256:8a75a689dd0c842764e6df05ff6d8a06fd2c2824f3668352f747bef28e6b39fa AS wp-guard-builder

WORKDIR /src

COPY go.mod ./
RUN go mod download
COPY cmd/ cmd/
COPY internal/ internal/
COPY mu-plugins/ /mu-plugins-src/
COPY prepend/ /prepend-src/
COPY --from=wordpress-donor /usr/src/wordpress /usr/src/wordpress

ARG TARGETOS
ARG TARGETARCH

RUN set -eux; \
    CGO_ENABLED=0 go build -ldflags="-s -w" -trimpath -o /bin/wp-guard-host ./cmd/wp-guard; \
    mkdir -p /usr/local/share/wordpress/mu-plugins /usr/local/share/wordpress/prepend; \
    cp -a /mu-plugins-src/sbs-platform/. /usr/local/share/wordpress/mu-plugins/; \
    cp /mu-plugins-src/sbs-loader.php /usr/local/share/wordpress/sbs-loader.php; \
    cp /prepend-src/sbs-prepend.php /usr/local/share/wordpress/prepend/sbs-prepend.php; \
    /bin/wp-guard-host manifest generate; \
    find /usr/local/share/wordpress -type d -exec chmod 0555 {} +; \
    find /usr/local/share/wordpress -type f -exec chmod 0444 {} +; \
    find /usr/src/wordpress -type d -exec chmod 0555 {} +; \
    find /usr/src/wordpress -type f -exec chmod 0444 {} +; \
    CGO_ENABLED=0 GOOS=${TARGETOS:-linux} GOARCH=${TARGETARCH:-amd64} go build \
        -ldflags="-s -w" \
        -trimpath \
        -o /bin/wp-guard \
        ./cmd/wp-guard

FROM debian:trixie-slim@sha256:faa19aad47c2bab02ff384beff2e98af8a452d6a089015a639b502e123d48979 AS php-base

ARG PHP_VERSION=8.5

ENV DEBIAN_FRONTEND=noninteractive \
    LC_ALL=C.UTF-8 \
    LANG=C.UTF-8

SHELL ["/bin/bash", "-o", "pipefail", "-c"]

# hadolint ignore=DL3008
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
        gnupg; \
    install -m 0755 -d /etc/apt/keyrings; \
    curl -fsSL https://packages.sury.org/php/apt.gpg | gpg --dearmor -o /etc/apt/keyrings/deb.sury.org-php.gpg; \
    chmod 0644 /etc/apt/keyrings/deb.sury.org-php.gpg; \
    echo "deb [signed-by=/etc/apt/keyrings/deb.sury.org-php.gpg] https://packages.sury.org/php/ trixie main" \
        > /etc/apt/sources.list.d/php.list; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        "php${PHP_VERSION}-fpm" \
        "php${PHP_VERSION}-common" \
        "php${PHP_VERSION}-mysql" \
        "php${PHP_VERSION}-redis" \
        "php${PHP_VERSION}-igbinary" \
        "php${PHP_VERSION}-zstd" \
        "php${PHP_VERSION}-imagick" \
        "php${PHP_VERSION}-apcu" \
        "php${PHP_VERSION}-gmp" \
        "php${PHP_VERSION}-intl" \
        "php${PHP_VERSION}-zip" \
        "php${PHP_VERSION}-bcmath" \
        "php${PHP_VERSION}-curl" \
        "php${PHP_VERSION}-mbstring" \
        "php${PHP_VERSION}-xml" \
        "php${PHP_VERSION}-gd" \
        libheif-plugin-aomenc \
        libheif-plugin-dav1d \
        libheif-plugin-libde265; \
    apt-get purge -y --auto-remove curl gnupg; \
    ln -sf "/usr/sbin/php-fpm${PHP_VERSION}" /usr/local/sbin/php-fpm; \
    ln -sf "/usr/sbin/php-fpm${PHP_VERSION}" /usr/sbin/php-fpm; \
    ln -sfn "/etc/php/${PHP_VERSION}" /etc/php/current; \
    POLICIES=$(find /etc/ImageMagick-* /usr/local/etc/ImageMagick-* -name "policy.xml" 2>/dev/null || true); \
    if [ -n "$POLICIES" ]; then \
        for p in $POLICIES; do \
            for coder in EPHEMERAL URL HTTPS FTP MVG MSVG TEXT SHOW WIN PLT PS EPS PDF XPS; do \
                sed -i "/pattern=[\"']${coder}[\"']/d" "$p"; \
                sed -i "/<\/policymap>/i \  <policy domain=\"coder\" rights=\"none\" pattern=\"${coder}\" />" "$p"; \
            done; \
        done; \
    fi; \
    find / -perm /6000 -type f -exec chmod a-s {} + 2>/dev/null || true; \
    sed -i 's|^error_log = .*|error_log = /proc/self/fd/2|' "/etc/php/${PHP_VERSION}/fpm/php-fpm.conf" 2>/dev/null || true; \
    sed -i 's|^pid = .*|pid = /tmp/php-fpm.pid|' "/etc/php/${PHP_VERSION}/fpm/php-fpm.conf" 2>/dev/null || true; \
    apt-get clean; \
    rm -rf \
        /var/lib/apt/lists/* \
        /tmp/* \
        /var/tmp/* \
        /usr/share/man \
        /usr/share/doc \
        /usr/share/info

FROM php-base AS cli

ARG PHP_VERSION=8.5

HEALTHCHECK NONE

# hadolint ignore=DL3008
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        "php${PHP_VERSION}-cli" \
        git \
        mariadb-client \
        less; \
    ln -sf "/usr/bin/php${PHP_VERSION}" /usr/local/bin/php; \
    mkdir -p /var/run/sockets/mysql /var/run/sockets/valkey /var/run/sockets/php /var/run/sockets/notify /var/www/html /var/www/tmp /run/php; \
    chmod 1777 /var/www/tmp /run/php; \
    chmod 0755 /var/run/sockets; \
    apt-get clean; \
    rm -rf /var/lib/apt/lists/*

COPY --from=wp-guard-builder --chmod=0555 /bin/wp-guard /usr/local/bin/wp-guard
COPY --from=wpcli-donor --chmod=0555 /usr/local/bin/wp /usr/local/bin/wp

WORKDIR /var/www/html

ENTRYPOINT ["wp"]

FROM php-base AS fpm-rootfs

ARG PHP_VERSION=8.5

SHELL ["/bin/bash", "-o", "pipefail", "-c"]

RUN set -eux; \
    mkdir -p \
        /out/usr/lib \
        /out/usr/sbin \
        /out/usr/local/sbin \
        /out/usr/local/bin \
        /out/usr/share \
        /out/etc/ssl/certs \
        /out/var/run/sockets/mysql \
        /out/var/run/sockets/valkey \
        /out/var/run/sockets/php \
        /out/var/run/sockets/notify \
        /out/var/www/html \
        /out/var/www/tmp \
        /out/run/php \
        /out/tmp; \
    ln -s usr/lib /out/lib; \
    ln -s usr/sbin /out/sbin; \
    if [ -d /lib64 ]; then \
        mkdir -p /out/usr/lib64; \
        ln -s usr/lib64 /out/lib64; \
    fi; \
    chmod 0755 /out/var/run/sockets; \
    chmod 1777 /out/tmp /out/run/php /out/var/www/tmp; \
    cp -a "/usr/sbin/php-fpm${PHP_VERSION}" "/out/usr/sbin/php-fpm${PHP_VERSION}"; \
    chmod 0555 "/out/usr/sbin/php-fpm${PHP_VERSION}"; \
    ln -sf "php-fpm${PHP_VERSION}" /out/usr/sbin/php-fpm; \
    ln -sf "/usr/sbin/php-fpm${PHP_VERSION}" /out/usr/local/sbin/php-fpm; \
    EXT_DIR=$("/usr/sbin/php-fpm${PHP_VERSION}" -i | awk -F' => ' '/^extension_dir =>/{print $2; exit}'); \
    test -n "$EXT_DIR"; \
    test -d "$EXT_DIR"; \
    mkdir -p "/out${EXT_DIR}"; \
    for ext in "$EXT_DIR"/*.so; do \
        base_ext=$(basename "$ext"); \
        case "$base_ext" in \
            ffi.so|readline.so) continue ;; \
        esac; \
        cp -a "$ext" "/out${EXT_DIR}/${base_ext}"; \
    done; \
    mkdir -p "/out/etc/php/${PHP_VERSION}"; \
    cp -a "/etc/php/${PHP_VERSION}/fpm" "/out/etc/php/${PHP_VERSION}/fpm"; \
    cp -a "/etc/php/${PHP_VERSION}/mods-available" "/out/etc/php/${PHP_VERSION}/mods-available"; \
    rm -f \
        "/out/etc/php/${PHP_VERSION}/fpm/conf.d/"*ffi.ini \
        "/out/etc/php/${PHP_VERSION}/fpm/conf.d/"*readline.ini \
        "/out/etc/php/${PHP_VERSION}/mods-available/"*ffi.ini \
        "/out/etc/php/${PHP_VERSION}/mods-available/"*readline.ini; \
    ln -sfn "/etc/php/${PHP_VERSION}" /out/etc/php/current; \
    LIBC_PATH=$(find /usr/lib -maxdepth 2 -name libc.so.6 | head -n1); \
    test -n "$LIBC_PATH"; \
    MULTIARCH=$(basename "$(dirname "$LIBC_PATH")"); \
    mkdir -p "/out/usr/lib/${MULTIARCH}"; \
    cp -a /etc/ImageMagick-7 /out/etc/ImageMagick-7; \
    if [ -d /usr/share/ImageMagick-7 ]; then \
        cp -a /usr/share/ImageMagick-7 /out/usr/share/ImageMagick-7; \
    fi; \
    for im_dir in "/usr/lib/${MULTIARCH}"/ImageMagick-*; do \
        [ -d "$im_dir" ] && cp -a "$im_dir" "/out/usr/lib/${MULTIARCH}/"; \
    done; \
    for coder in mvg msl url pdf ps ps2 ps3 xps ept video html label caption txt inline; do \
        rm -f "/out/usr/lib/${MULTIARCH}"/ImageMagick-*/modules-*/coders/"${coder}.so" \
              "/out/usr/lib/${MULTIARCH}"/ImageMagick-*/modules-*/coders/"${coder}.la"; \
    done; \
    if [ -d "/usr/lib/${MULTIARCH}/libheif/plugins" ]; then \
        mkdir -p "/out/usr/lib/${MULTIARCH}/libheif"; \
        cp -a "/usr/lib/${MULTIARCH}/libheif/plugins" "/out/usr/lib/${MULTIARCH}/libheif/plugins"; \
    fi; \
    if [ -d "/usr/lib/${MULTIARCH}/gconv" ]; then \
        cp -a "/usr/lib/${MULTIARCH}/gconv" "/out/usr/lib/${MULTIARCH}/gconv"; \
    fi; \
    copy_lib() { \
        src="$1"; \
        [ -e "$src" ] || [ -L "$src" ] || return 0; \
        norm="$src"; \
        case "$norm" in \
            /lib/*) norm="/usr${norm}" ;; \
            /lib64/*) norm="/usr${norm}" ;; \
        esac; \
        mkdir -p "/out$(dirname "$norm")"; \
        cp -a "$src" "/out${norm}"; \
        real=$(readlink -f "$src" || true); \
        if [ -n "$real" ] && [ -e "$real" ]; then \
            norm_real="$real"; \
            case "$norm_real" in \
                /lib/*) norm_real="/usr${norm_real}" ;; \
                /lib64/*) norm_real="/usr${norm_real}" ;; \
            esac; \
            if [ "$norm_real" != "$norm" ]; then \
                mkdir -p "/out$(dirname "$norm_real")"; \
                cp -a "$real" "/out${norm_real}"; \
            fi; \
        fi; \
    }; \
    for nss in "/usr/lib/${MULTIARCH}"/libnss_files.so* \
               "/usr/lib/${MULTIARCH}"/libnss_dns.so* \
               "/usr/lib/${MULTIARCH}"/libnss_compat.so* \
               "/usr/lib/${MULTIARCH}"/libresolv.so* \
               "/usr/lib/${MULTIARCH}"/libgcc_s.so*; do \
        copy_lib "$nss"; \
    done; \
    for loader in /lib/ld-linux*.so* /lib64/ld-linux*.so* "/usr/lib/${MULTIARCH}"/ld-linux*.so*; do \
        copy_lib "$loader"; \
    done; \
    mapfile -t SCAN_TARGETS < <(find "/usr/sbin/php-fpm${PHP_VERSION}" \
        "/out${EXT_DIR}" \
        "/out/usr/lib/${MULTIARCH}"/ImageMagick-*/modules-* \
        "/out/usr/lib/${MULTIARCH}/libheif/plugins" \
        "/out/usr/lib/${MULTIARCH}/gconv" \
        "/out/usr/lib/${MULTIARCH}" \
        -maxdepth 2 -type f \( -name '*.so*' -o -name "php-fpm${PHP_VERSION}" \) 2>/dev/null | sort -u); \
    ldd "${SCAN_TARGETS[@]}" 2>/dev/null \
        | awk '/=> \//{print $3} /^\t\//{print $1}' \
        | sort -u \
        | while IFS= read -r lib; do \
            copy_lib "$lib"; \
        done; \
    cp -a /etc/ld.so.conf /out/etc/ld.so.conf; \
    cp -a /etc/ld.so.conf.d /out/etc/ld.so.conf.d; \
    cp -a /etc/nsswitch.conf /out/etc/nsswitch.conf; \
    cp -a /etc/mime.types /out/etc/mime.types; \
    cp -a /etc/ssl/certs/ca-certificates.crt /out/etc/ssl/certs/ca-certificates.crt; \
    for opt_etc in /etc/ssl/openssl.cnf /etc/services /etc/protocols /etc/fonts; do \
        if [ -e "$opt_etc" ]; then cp -a "$opt_etc" "/out${opt_etc}"; fi; \
    done; \
    mkdir -p /out/usr/lib/ssl; \
    ln -sfn /etc/ssl/certs/ca-certificates.crt /out/etc/ssl/cert.pem; \
    ln -sfn /etc/ssl/certs/ca-certificates.crt /out/usr/lib/ssl/cert.pem; \
    ln -sfn /etc/ssl/certs /out/usr/lib/ssl/certs; \
    if [ -e /etc/ssl/openssl.cnf ]; then ln -sfn /etc/ssl/openssl.cnf /out/usr/lib/ssl/openssl.cnf; fi; \
    for opt_share in /usr/share/zoneinfo /usr/share/fontconfig; do \
        if [ -e "$opt_share" ]; then cp -a "$opt_share" "/out${opt_share}"; fi; \
    done; \
    printf 'root:x:0:0:root:/root:/sbin/nologin\nwww-data:x:33:33:www-data:/var/www:/sbin/nologin\nnobody:x:65534:65534:nobody:/nonexistent:/sbin/nologin\n' > /out/etc/passwd; \
    printf 'root:x:0:\nwww-data:x:33:\nnogroup:x:65534:\n' > /out/etc/group; \
    chmod 0644 /out/etc/passwd /out/etc/group; \
    ldconfig -r /out

FROM scratch AS fpm

ENV LC_ALL=C.UTF-8 \
    LANG=C.UTF-8 \
    SSL_CERT_FILE=/etc/ssl/certs/ca-certificates.crt

COPY --from=fpm-rootfs /out/ /
COPY --from=wp-guard-builder --chmod=0555 /bin/wp-guard /usr/local/bin/wp-guard
COPY --from=wp-guard-builder /usr/src/wordpress /usr/src/wordpress
COPY --from=wp-guard-builder /usr/local/share/wordpress /usr/local/share/wordpress

WORKDIR /var/www/html

STOPSIGNAL SIGQUIT

HEALTHCHECK --interval=10s --timeout=3s --start-period=5s --retries=3 \
    CMD ["/usr/local/bin/wp-guard", "healthcheck"]

ENTRYPOINT ["php-fpm", "-F"]
