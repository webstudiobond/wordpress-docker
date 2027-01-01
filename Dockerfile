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
    mkdir -p /usr/local/share/wordpress-cli/mu-plugins; \
    cp /mu-plugins-src/sbs-platform/wp-notify.php /usr/local/share/wordpress-cli/mu-plugins/; \
    cp -a /mu-plugins-src/sbs-platform/wp-transliterator.php /mu-plugins-src/sbs-platform/wp-transliterator /usr/local/share/wordpress-cli/mu-plugins/; \
    cp -a /mu-plugins-src/sbs-platform/wp-translation-updates-disabler.php /mu-plugins-src/sbs-platform/wp-translation-updates-disabler /usr/local/share/wordpress-cli/mu-plugins/; \
    cp -a /mu-plugins-src/sbs-platform/wp-acf-editor-control.php /mu-plugins-src/sbs-platform/wp-acf-editor-control /usr/local/share/wordpress-cli/mu-plugins/; \
    /bin/wp-guard-host manifest generate; \
    find /usr/local/share/wordpress -type d -exec chmod 0555 {} +; \
    find /usr/local/share/wordpress -type f -exec chmod 0444 {} +; \
    find /usr/local/share/wordpress-cli -type d -exec chmod 0555 {} +; \
    find /usr/local/share/wordpress-cli -type f -exec chmod 0444 {} +; \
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
    EXT_DIR=$("/usr/sbin/php-fpm${PHP_VERSION}" -i | awk -F' => ' '/^extension_dir =>/{print $2; exit}'); \
    test -n "$EXT_DIR"; \
    test -d "$EXT_DIR"; \
    rm -f \
        "${EXT_DIR}/ffi.so" \
        "/etc/php/${PHP_VERSION}/"*/conf.d/*ffi.ini \
        "/etc/php/${PHP_VERSION}/mods-available/"*ffi.ini; \
    POLICIES=$(find /etc/ImageMagick-* /usr/local/etc/ImageMagick-* -name "policy.xml" 2>/dev/null || true); \
    if [ -n "$POLICIES" ]; then \
        for p in $POLICIES; do \
            for coder in EPHEMERAL URL HTTPS FTP MVG MSVG TEXT SHOW WIN PLT PS EPS PDF XPS; do \
                sed -i "/pattern=[\"']${coder}[\"']/d" "$p"; \
                sed -i "/<\/policymap>/i \  <policy domain=\"coder\" rights=\"none\" pattern=\"${coder}\" />" "$p"; \
            done; \
        done; \
    fi; \
    for coder in mvg msl url pdf ps ps2 ps3 xps ept video html label caption txt inline; do \
        rm -f /usr/lib/*/ImageMagick-*/modules-*/coders/"${coder}.so" \
              /usr/lib/*/ImageMagick-*/modules-*/coders/"${coder}.la"; \
    done; \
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

FROM php-base AS rootfs-base

ARG PHP_VERSION=8.5

SHELL ["/bin/bash", "-o", "pipefail", "-c"]

COPY --chmod=0755 <<'EOF' /usr/local/sbin/finalize-rootfs
#!/usr/bin/env bash
set -euo pipefail

copy_lib() {
    local src="$1"
    [ -e "$src" ] || [ -L "$src" ] || return 0
    local norm="$src"
    case "$norm" in
        /lib/*) norm="/usr${norm}" ;;
        /lib64/*) norm="/usr${norm}" ;;
    esac
    mkdir -p "/out$(dirname "$norm")"
    cp -af "$src" "/out${norm}"
    local real
    real=$(readlink -f "$src" || true)
    if [ -n "$real" ] && [ -e "$real" ]; then
        local norm_real="$real"
        case "$norm_real" in
            /lib/*) norm_real="/usr${norm_real}" ;;
            /lib64/*) norm_real="/usr${norm_real}" ;;
        esac
        if [ "$norm_real" != "$norm" ]; then
            mkdir -p "/out$(dirname "$norm_real")"
            cp -af "$real" "/out${norm_real}"
        fi
    fi
}

if [ "${1:-}" = "--base" ]; then
    multiarch="$2"
    shift 2
    for nss in "/usr/lib/${multiarch}"/libnss_files.so* \
               "/usr/lib/${multiarch}"/libnss_dns.so* \
               "/usr/lib/${multiarch}"/libnss_compat.so* \
               "/usr/lib/${multiarch}"/libresolv.so* \
               "/usr/lib/${multiarch}"/libgcc_s.so*; do
        copy_lib "$nss"
    done
    for loader in /lib/ld-linux*.so* /lib64/ld-linux*.so* "/usr/lib/${multiarch}"/ld-linux*.so*; do
        copy_lib "$loader"
    done
fi

if [ "$#" -gt 0 ]; then
    mapfile -t scan_targets < <(find "$@" -type f \( -name "*.so*" -o -perm /111 \) 2>/dev/null | sort -u)
    if [ "${#scan_targets[@]}" -gt 0 ]; then
        (ldd "${scan_targets[@]}" 2>/dev/null || true) \
            | awk '/=> \//{print $3} /^\t\//{print $1}' \
            | sort -u \
            | while IFS= read -r lib; do
                copy_lib "$lib"
            done
    fi
fi

for link in /out/etc/php/[0-9]*/*/conf.d/*; do
    [ -L "$link" ] || continue
    target=$(readlink "$link")
    case "$target" in
        /*) check_path="/out${target}" ;;
        *) check_path="$(dirname "$link")/${target}" ;;
    esac
    if [ ! -e "$check_path" ]; then
        printf 'Broken PHP conf.d symlink: %s -> %s\n' "$link" "$target" >&2
        exit 1
    fi
done

find /out -perm /6000 -type f -exec chmod a-s {} + 2>/dev/null || true
ldconfig -r /out
EOF

RUN set -eux; \
    mkdir -p \
        /out/usr/lib \
        /out/usr/local/bin \
        /out/usr/share \
        /out/etc/ssl/certs \
        "/out/etc/php/${PHP_VERSION}" \
        /out/var/run/sockets/mysql \
        /out/var/run/sockets/valkey \
        /out/var/run/sockets/php \
        /out/var/run/sockets/notify \
        /out/var/www/html \
        /out/var/www/tmp \
        /out/run/php \
        /out/tmp; \
    ln -s usr/lib /out/lib; \
    if [ -d /lib64 ]; then \
        mkdir -p /out/usr/lib64; \
        ln -s usr/lib64 /out/lib64; \
    fi; \
    chmod 0755 /out/var/run/sockets; \
    chmod 1777 /out/tmp /out/run/php /out/var/www/tmp; \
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
    cp -a "/etc/php/${PHP_VERSION}/mods-available" "/out/etc/php/${PHP_VERSION}/mods-available"; \
    rm -f \
        "/out/etc/php/${PHP_VERSION}/mods-available/"*ffi.ini \
        "/out/etc/php/${PHP_VERSION}/mods-available/"*readline.ini; \
    ln -sfn "${PHP_VERSION}" /out/etc/php/current; \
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
    if [ -d "/usr/lib/${MULTIARCH}/libheif/plugins" ]; then \
        mkdir -p "/out/usr/lib/${MULTIARCH}/libheif"; \
        cp -a "/usr/lib/${MULTIARCH}/libheif/plugins" "/out/usr/lib/${MULTIARCH}/libheif/plugins"; \
    fi; \
    if [ -d "/usr/lib/${MULTIARCH}/gconv" ]; then \
        cp -a "/usr/lib/${MULTIARCH}/gconv" "/out/usr/lib/${MULTIARCH}/gconv"; \
    fi; \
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
    /usr/local/sbin/finalize-rootfs --base "$MULTIARCH" "/out${EXT_DIR}" "/out/usr/lib/${MULTIARCH}"

FROM rootfs-base AS cli-rootfs

ARG PHP_VERSION=8.5

SHELL ["/bin/bash", "-o", "pipefail", "-c"]

# hadolint ignore=DL3008
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        "php${PHP_VERSION}-cli" \
        git \
        mariadb-client \
        less; \
    LIBC_PATH=$(find /usr/lib -maxdepth 2 -name libc.so.6 | head -n1); \
    test -n "$LIBC_PATH"; \
    MULTIARCH=$(basename "$(dirname "$LIBC_PATH")"); \
    mkdir -p \
        /out/usr/bin \
        /out/usr/lib/git-core \
        /out/usr/share/git-core/templates \
        /out/usr/share/terminfo \
        "/out/etc/php/${PHP_VERSION}/cli-cron" \
        /out/var/www/.wp-cli; \
    chmod 0555 /out/usr/share/git-core/templates "/out/etc/php/${PHP_VERSION}/cli-cron"; \
    ln -s usr/bin /out/bin; \
    cp -a "/usr/bin/php${PHP_VERSION}" "/out/usr/bin/php${PHP_VERSION}"; \
    chmod 0555 "/out/usr/bin/php${PHP_VERSION}"; \
    ln -sf "php${PHP_VERSION}" /out/usr/bin/php; \
    ln -sf "/usr/bin/php${PHP_VERSION}" /out/usr/local/bin/php; \
    cp -a "/etc/php/${PHP_VERSION}/cli" "/out/etc/php/${PHP_VERSION}/cli"; \
    rm -f \
        "/out/etc/php/${PHP_VERSION}/cli/conf.d/"*ffi.ini \
        "/out/etc/php/${PHP_VERSION}/cli/conf.d/"*readline.ini \
        "/out/etc/php/${PHP_VERSION}/mods-available/"*ffi.ini \
        "/out/etc/php/${PHP_VERSION}/mods-available/"*readline.ini; \
    cp -a /usr/bin/dash /out/usr/bin/dash; \
    chmod 0555 /out/usr/bin/dash; \
    ln -sf dash /out/usr/bin/sh; \
    cp -a /usr/bin/env /out/usr/bin/env; \
    chmod 0555 /out/usr/bin/env; \
    cp -a /usr/bin/less /out/usr/bin/less; \
    chmod 0555 /out/usr/bin/less; \
    for ti in d/dumb l/linux s/screen s/screen-256color t/tmux t/tmux-256color v/vt100 v/vt220 x/xterm x/xterm-256color; do \
        if [ -e "/usr/share/terminfo/${ti}" ]; then \
            install -D -m 0444 "/usr/share/terminfo/${ti}" "/out/usr/share/terminfo/${ti}"; \
        elif [ -e "/lib/terminfo/${ti}" ]; then \
            install -D -m 0444 "/lib/terminfo/${ti}" "/out/usr/share/terminfo/${ti}"; \
        fi; \
    done; \
    test -e /out/usr/share/terminfo/x/xterm; \
    ln -sfn ../share/terminfo /out/usr/lib/terminfo; \
    for db_bin in mariadb mariadb-dump mariadb-check; do \
        cp -a "/usr/bin/${db_bin}" "/out/usr/bin/${db_bin}"; \
        chmod 0555 "/out/usr/bin/${db_bin}"; \
    done; \
    ln -sf mariadb /out/usr/bin/mysql; \
    ln -sf mariadb-dump /out/usr/bin/mysqldump; \
    ln -sf mariadb-check /out/usr/bin/mysqlcheck; \
    for plugin_dir in /usr/lib/mariadb*/plugin "/usr/lib/${MULTIARCH}"/mariadb*/plugin "/usr/lib/${MULTIARCH}"/libmariadb*/plugin; do \
        if [ -d "$plugin_dir" ]; then \
            rel_parent=$(dirname "$plugin_dir"); \
            mkdir -p "/out${rel_parent}"; \
            cp -a "$plugin_dir" "/out${plugin_dir}"; \
        fi; \
    done; \
    cp -a /usr/bin/git /out/usr/bin/git; \
    chmod 0555 /out/usr/bin/git; \
    ln -sf git /out/usr/bin/git-upload-pack; \
    ln -sf /usr/bin/git /out/usr/lib/git-core/git; \
    ln -sf /usr/bin/git /out/usr/lib/git-core/git-upload-pack; \
    cp -a /usr/lib/git-core/git-remote-http /out/usr/lib/git-core/git-remote-http; \
    chmod 0555 /out/usr/lib/git-core/git-remote-http; \
    ln -sf git-remote-http /out/usr/lib/git-core/git-remote-https; \
    /usr/local/sbin/finalize-rootfs /out/usr/bin /out/usr/lib/git-core "/out/usr/lib/${MULTIARCH}"; \
    apt-get clean; \
    rm -rf \
        /var/lib/apt/lists/* \
        /tmp/* \
        /var/tmp/*

COPY --chmod=0555 <<'EOF' /out/usr/bin/which
#!/bin/sh
set -eu
[ "$#" -gt 0 ] || exit 1
status=0
for arg in "$@"; do
    case "$arg" in
        -*) continue ;;
    esac
    if resolved=$(command -v -- "$arg" 2>/dev/null) && [ -x "$resolved" ]; then
        printf '%s\n' "$resolved"
    else
        status=1
    fi
done
exit "$status"
EOF

COPY --chmod=0444 cli/99-sbs-cli.ini "/out/etc/php/${PHP_VERSION}/cli/conf.d/99-sbs-cli.ini"
COPY --chmod=0444 cli/99-sbs-cron.ini "/out/etc/php/${PHP_VERSION}/cli-cron/99-sbs-cron.ini"

FROM scratch AS cli

HEALTHCHECK NONE

ENV LC_ALL=C.UTF-8 \
    LANG=C.UTF-8 \
    PATH=/usr/local/bin:/usr/bin:/bin \
    SSL_CERT_FILE=/etc/ssl/certs/ca-certificates.crt \
    GIT_SSL_CAINFO=/etc/ssl/certs/ca-certificates.crt \
    LESSSECURE=1 \
    WP_CLI_CONFIG_PATH=/usr/local/share/wordpress/wp-cli.config.yml \
    WP_CLI_SYSTEM_SETTINGS_PATH=/usr/local/share/wordpress/wp-cli.config.yml

COPY --from=cli-rootfs /out/ /
COPY --from=wp-guard-builder --chmod=0555 /bin/wp-guard /usr/local/bin/wp-guard
COPY --from=wp-guard-builder /usr/local/share/wordpress-cli /usr/local/share/wordpress
COPY --chmod=0444 cli/wp-cli.config.yml /usr/local/share/wordpress/wp-cli.config.yml
COPY --from=wpcli-donor --chmod=0555 /usr/local/bin/wp /usr/local/bin/wp

WORKDIR /usr/local/share/wordpress

ENTRYPOINT ["wp"]

FROM rootfs-base AS fpm-rootfs

ARG PHP_VERSION=8.5

SHELL ["/bin/bash", "-o", "pipefail", "-c"]

RUN set -eux; \
    mkdir -p \
        /out/usr/sbin \
        /out/usr/local/sbin; \
    ln -s usr/sbin /out/sbin; \
    cp -a "/usr/sbin/php-fpm${PHP_VERSION}" "/out/usr/sbin/php-fpm${PHP_VERSION}"; \
    chmod 0555 "/usr/sbin/php-fpm${PHP_VERSION}"; \
    ln -sf "php-fpm${PHP_VERSION}" /out/usr/sbin/php-fpm; \
    ln -sf "/usr/sbin/php-fpm${PHP_VERSION}" /out/usr/local/sbin/php-fpm; \
    cp -a "/etc/php/${PHP_VERSION}/fpm" "/out/etc/php/${PHP_VERSION}/fpm"; \
    rm -f \
        "/out/etc/php/${PHP_VERSION}/fpm/conf.d/"*ffi.ini \
        "/out/etc/php/${PHP_VERSION}/fpm/conf.d/"*readline.ini; \
    /usr/local/sbin/finalize-rootfs "/out/usr/sbin/php-fpm${PHP_VERSION}"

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
