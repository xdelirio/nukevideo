ARG PHP_FPM_IMAGE=serversideup/php:8.5-fpm-nginx
ARG S5CMD_IMAGE=peakcom/s5cmd:v2.3.0
# The ACME client the API issues the CDN domains' certificates with (App\Services\CertificateService).
ARG LEGO_IMAGE=goacme/lego:v5.8.2
ARG SHAKA_PACKAGER_VERSION=v3.7.2

FROM ${S5CMD_IMAGE} AS s5cmd

FROM ${LEGO_IMAGE} AS lego

FROM alpine:3.20 AS shaka-builder

ARG TARGETARCH
ARG SHAKA_PACKAGER_VERSION
# The release binaries of SHAKA_PACKAGER_VERSION. A download that does not hash to these fails
# the build, so a replaced release asset cannot ship. Bumping the version means bumping both.
ARG SHAKA_PACKAGER_SHA256_X64=88b022b8cb12602ddb539972efd07a3496ea64f8662a484798c96e95afa41fd8
ARG SHAKA_PACKAGER_SHA256_ARM64=e4a43aaa8fdb87d0306876bc41581b371d7082e9d1b8469aef06a4e74004fd69

RUN apk add --no-cache curl && \
    if [ "$TARGETARCH" = "arm64" ]; then \
      SHAKA_ARCH="arm64"; SHAKA_SHA256="$SHAKA_PACKAGER_SHA256_ARM64"; \
    else \
      SHAKA_ARCH="x64"; SHAKA_SHA256="$SHAKA_PACKAGER_SHA256_X64"; \
    fi && \
    curl -fSL "https://github.com/shaka-project/shaka-packager/releases/download/${SHAKA_PACKAGER_VERSION}/packager-linux-${SHAKA_ARCH}" \
      -o /usr/local/bin/packager && \
    echo "${SHAKA_SHA256}  /usr/local/bin/packager" | sha256sum -c - && \
    chmod +x /usr/local/bin/packager

FROM alpine:3.20 AS ffmpeg-builder

ARG TARGETARCH
# Pinned, not BtbN's rolling `latest`: two images built a day apart used to carry different
# encoders, so a release was not reproducible and the encodes of one fleet could differ by node.
# Pinned to a build AND its checksums (from the release's checksums.sha256), so a replaced asset
# fails the build instead of shipping.
#
# A release branch, not master: the NVIDIA headers an FFmpeg build is compiled against set the
# oldest driver its NVENC opens on. BtbN builds 8.0-8.1 against Video Codec SDK 13.0 (driver 570
# or newer) and 9.x and master against 13.1 (driver 610 or newer), where every NVENC encoder fails
# to open, "Driver does not support the required nvenc API version", on any older one. Nothing
# the pipeline uses is missing from 8.1. Move to 9.x only once 610 is a fair thing to ask of a node.
#
# BtbN prunes its daily builds after about two weeks and keeps the month-end ones for about two
# years: a daily tag here stops building once it is pruned. Prefer a month-end build
# (autobuild-YYYY-MM-{28..31}-…). To bump: pick the tag, take the `n8.1…` id from its asset names,
# and copy both linux64/linuxarm64 `-gpl-8.1.tar.xz` lines from its checksums.sha256.
ARG FFMPEG_BUILD_TAG=autobuild-2026-11-30-12-45
ARG FFMPEG_BUILD_ID=n8.1.3-1018-g945159fc5b
ARG FFMPEG_BRANCH=8.1
ARG FFMPEG_SHA256_AMD64=3bd3f0fbc19de29dc1ab395ca8539cd4f202d6a95be6a7ff7a8e2ddb966f92da
ARG FFMPEG_SHA256_ARM64=ecc3b94e08441bbb1d1ed4e1d27c6000d8f8e7069a74661db639b8228fce6fdd

RUN apk add --no-cache curl tar xz && \
    if [ "$TARGETARCH" = "arm64" ]; then \
      FFMPEG_ARCH="linuxarm64"; FFMPEG_SHA256="$FFMPEG_SHA256_ARM64"; \
    else \
      FFMPEG_ARCH="linux64"; FFMPEG_SHA256="$FFMPEG_SHA256_AMD64"; \
    fi && \
    curl -fSL "https://github.com/BtbN/FFmpeg-Builds/releases/download/${FFMPEG_BUILD_TAG}/ffmpeg-${FFMPEG_BUILD_ID}-${FFMPEG_ARCH}-gpl-${FFMPEG_BRANCH}.tar.xz" \
      -o /tmp/ffmpeg.tar.xz && \
    echo "${FFMPEG_SHA256}  /tmp/ffmpeg.tar.xz" | sha256sum -c - && \
    tar -xJf /tmp/ffmpeg.tar.xz -C /tmp && \
    mv /tmp/ffmpeg-*/bin/ffmpeg /usr/local/bin/ffmpeg && \
    mv /tmp/ffmpeg-*/bin/ffprobe /usr/local/bin/ffprobe && \
    chmod +x /usr/local/bin/ffmpeg /usr/local/bin/ffprobe && \
    rm -rf /tmp/ffmpeg*

# --- PHP base with common user setup ---
FROM ${PHP_FPM_IMAGE} AS php-base

# Force UTF-8 so mkvmerge -J doesn't truncate its JSON on accented track names.
ENV LANG=C.UTF-8

USER root

COPY --from=ffmpeg-builder /usr/local/bin/ffprobe /usr/local/bin/ffmpeg /usr/local/bin/

COPY --from=shaka-builder /usr/local/bin/packager /usr/local/bin/packager

COPY --from=s5cmd /s5cmd /usr/local/bin/s5cmd

COPY --from=lego /lego /usr/local/bin/lego

ARG USER_ID=1000
ARG GROUP_ID=1000

RUN docker-php-serversideup-set-id www-data $USER_ID:$GROUP_ID && \
    docker-php-serversideup-set-file-permissions --owner $USER_ID:$GROUP_ID



# --- PHP runtime: php-base + system packages + extensions, shared by api-dev and api-prod ---
FROM php-base AS php-runtime

ARG TARGETARCH

# media-types: /etc/mime.types drives s5cmd Content-Type guessing — VOD edge secure_token needs exact manifest types
# Intel QSV runtime for GPU nodes (amd64 only — no arm64 builds of the Intel stack): libvpl
# dispatcher -> libmfx-gen -> iHD VA-API driver; the iHD encode entrypoints only ship in the non-free build.
RUN sed -i 's/^Components: main$/Components: main non-free non-free-firmware/' /etc/apt/sources.list.d/*.sources && \
    apt-get update && apt-get install -y --no-install-recommends \
      openssh-client media-types mkvtoolnix && \
    if [ "$TARGETARCH" = "amd64" ]; then \
      apt-get install -y --no-install-recommends \
        intel-media-va-driver-non-free libvpl2 libmfx-gen1.2 libva-drm2; \
    fi && \
    rm -rf /var/lib/apt/lists/*
RUN install-php-extensions redis intl

# --- API dev ---
FROM php-runtime AS api-dev

USER www-data

# --- Node base ---
FROM node:24-alpine AS node-base

ENV CI=true
ENV PNPM_HOME="/pnpm"
ENV PATH="$PNPM_HOME:$PATH"
RUN corepack enable && \
    mkdir -p /pnpm && chown node:node /pnpm

WORKDIR /app
RUN chown node:node /app

FROM node-base AS docs

USER node

EXPOSE 5173

# Installs on start, like the front: docs/ is mounted from the checkout, which a fresh clone has no
# node_modules in. With them already there, pnpm only checks the lockfile.
CMD ["sh", "-c", "pnpm install && pnpm run docs:dev"]

# --- Front dev ---
FROM node-base AS front-dev

USER node

EXPOSE 5173

CMD ["sh", "-c", "pnpm install && pnpm run dev"]

# --- Front build: the admin panel, served by the API image (see PanelController) ---
FROM node-base AS front-build

COPY front/package.json front/pnpm-lock.yaml front/pnpm-workspace.yaml ./

RUN --mount=type=cache,target=/pnpm/store,id=pnpm-store \
    pnpm install --frozen-lockfile

COPY front/ ./
# build-only: CI type-checks every pull request; repeating it here would only slow the release.
RUN pnpm run build-only

# --- API build ---
FROM php-base AS api-build

USER root

WORKDIR /var/www/html

COPY composer.json composer.lock ./

RUN --mount=type=cache,target=/root/.composer/cache,id=composer-cache \
    composer install \
    --no-dev \
    --optimize-autoloader \
    --prefer-dist \
    --no-interaction \
    --no-scripts

COPY --chown=www-data:www-data . .

# The panel's sources came in with the context only for the front-build stage; what the API serves
# is the build. Its assets go to public/, which nginx serves as files, and its index.html next to
# the app, where only PanelController hands it out (see there for why not public/).
RUN rm -rf front
COPY --from=front-build --chown=www-data:www-data /app/dist/ public/
RUN mkdir -p resources/panel && mv public/index.html resources/panel/index.html

RUN mkdir -p bootstrap/cache \
    storage/framework/sessions \
    storage/framework/views \
    storage/framework/cache/data \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R 775 storage bootstrap/cache

RUN php artisan package:discover

# --- API prod ---
FROM php-runtime AS api-prod

ENV PHP_OPCACHE_ENABLE=true

WORKDIR /var/www/html

COPY --from=api-build --chown=www-data:www-data /var/www/html /var/www/html

COPY docker/entrypoint.d/99-laravel-autorun.sh /etc/entrypoint.d/99-laravel-autorun.sh

USER www-data

# Set here, in the stage that ships, not in api-build: only files cross a COPY --from, so an ENV
# set there never reached the image. Every release ran as `dev`: the panel showed that, and a node
# deploy asked Docker Hub for a `dev` tag that does not exist (NodeService::resolveImage). Last in
# the stage, so a new version rebuilds nothing but this layer.
ARG APP_VERSION=dev
ENV APP_VERSION=${APP_VERSION}

FROM alpine:3.20 AS proxy-builder

ENV NGINX_VERSION=1.30.6
# The release tarball's sha256: a download that does not match fails the build.
ENV NGINX_SHA256=3cf46f5ed7504d460125866b7bea99fb357f31d887e2e63b35503310e9b8b6c8

RUN apk add --no-cache \
    wget ca-certificates build-base zlib-dev openssl-dev \
    pcre-dev libxml2-dev libxslt-dev linux-headers libaio-dev

RUN wget https://nginx.org/download/nginx-${NGINX_VERSION}.tar.gz -O nginx.tar.gz && \
    echo "${NGINX_SHA256}  nginx.tar.gz" | sha256sum -c - && \
    tar zxf nginx.tar.gz

# The three modules the edge needs (S3 signing, token validation, manifest token rewriting) are
# vendored, unmodified, in vod/modules: their original repositories are gone. Provenance, the
# commit each one is pinned to and their AGPL license are in vod/modules/README.md.
COPY vod/modules /modules

ARG TARGETARCH
RUN if [ "$TARGETARCH" = "amd64" ]; then CC_OPT="-O3 -mpopcnt"; else CC_OPT="-O3"; fi && \
    cd nginx-${NGINX_VERSION} && \
    ./configure \
    --prefix=/usr/local/nginx \
    --add-module=/modules/nginx-aws-auth-module \
    --add-module=/modules/nginx-akamai-token-validate-module \
    --add-module=/modules/nginx-secure-token-module \
    --conf-path=/usr/local/nginx/conf/nginx.conf \
    --with-file-aio \
    --with-threads \
    --with-http_ssl_module \
    --with-http_v2_module \
    --with-http_secure_link_module \
    --with-http_realip_module \
    --with-cc-opt="$CC_OPT" && \
    make -j"$(nproc)" && make install

FROM alpine:3.20 AS proxy-prod

RUN apk add --no-cache \
    ca-certificates \
    openssl \
    pcre \
    zlib \
    libxml2 \
    libxslt \
    ffmpeg \
    gettext \
    libaio

COPY --from=proxy-builder /usr/local/nginx /usr/local/nginx
RUN mkdir -p /var/cache/nginx/vod /var/cache/nginx/hot

# No cache sizing baked in: the entrypoint sizes the cache to the filesystem it is given.

COPY vod/nginx/nginx.conf.template vod/nginx/edge-server.conf.template vod/nginx/healthz.conf.template vod/nginx/to-owner.conf.template /usr/local/nginx/conf/
COPY vod/nginx/cloudflare-realip.conf vod/nginx/docker-realip.conf vod/nginx/hot-cache.conf /usr/local/nginx/conf/
COPY vod/entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

ENTRYPOINT ["/entrypoint.sh"]
