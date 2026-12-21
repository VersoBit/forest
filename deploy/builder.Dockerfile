# syntax=docker/dockerfile:1.7
# Forest shared builder (`forest-builder serve`) with the toolchains its native mode shells out to
# (git, PHP 8.4 + Composer, Node 22 with corepack pnpm/yarn, Bun). Multi-arch: linux/amd64, linux/arm64.
#
#   docker buildx build -f deploy/builder.Dockerfile --build-arg FOREST_VERSION=v1.2.3 \
#     --platform linux/amd64,linux/arm64 -t ghcr.io/versobit/forest-builder:v1.2.3 .
#
# Build context: the REPOSITORY ROOT. Proven in sim/builder. Docker-mode builds need a `builder`
# server (this container has no Docker daemon/BuildKit).

ARG GO_IMAGE=golang:1.27.5-trixie

FROM --platform=$BUILDPLATFORM ${GO_IMAGE} AS binary
ARG FOREST_VERSION=dev
ARG TARGETARCH
WORKDIR /src/agent
COPY agent/go.mod agent/go.sum ./
RUN --mount=type=cache,target=/go/pkg/mod go mod download
COPY agent/ ./
RUN --mount=type=cache,target=/go/pkg/mod --mount=type=cache,target=/root/.cache/go-build \
    make "bin/forest-builder-linux-${TARGETARCH}" VERSION="${FOREST_VERSION}" \
 && cp "bin/forest-builder-linux-${TARGETARCH}" /forest-builder

FROM php:8.4-cli-trixie
ARG FOREST_VERSION=dev
ARG NODE_VERSION=22.24.0
ARG NODE_SHA256_X64=d97f6cf3dcda8aac8401ffc168b0e6b6debb387a10816752e40e4bc88de33fa2
ARG NODE_SHA256_ARM64=2c80687029b236cb3db838be270e061391b6cee0bf32ac9aa303a3f15c405152
ARG NODE26_VERSION=26.15.1
ARG NODE26_SHA256_X64=382e7f8a496c242fcfa2063d23d7904cb5b0629a6cb059e26548f047511e41ae
ARG NODE26_SHA256_ARM64=47740c479c839dec174bfffccda8207540211c4d33031759fa168472f2fa6420
ARG NPM_VERSION=12.2.3
ARG NPM_SHA256=fa0711dd513fa1386bbad3962a292cb813461cb57dedf07d6eb7efe76dffe897
ARG COREPACK_VERSION=0.37.0
ARG COREPACK_SHA256=6d6d915f2ff791d251248003ba839842735be525adec278f7058755c51f5ef60
LABEL org.opencontainers.image.title="forest-builder" \
      org.opencontainers.image.description="Forest shared build worker (forest-builder serve) with PHP/Composer/Node/Bun toolchains" \
      org.opencontainers.image.version="${FOREST_VERSION}"
COPY --from=composer:2.11.4 /usr/bin/composer /usr/local/bin/composer
COPY --from=oven/bun:1.5.0 /usr/local/bin/bun /usr/local/bin/bun
ADD --checksum=sha256:2f9a863fcf606b8180893334724f6bd5cb1581fbbe168d433432334d250b3161 --chmod=0755 https://github.com/mlocati/docker-php-extension-installer/releases/download/2.13.4/install-php-extensions /usr/local/bin/
RUN apt-get update \
 && apt-get install -y --no-install-recommends git unzip ca-certificates curl xz-utils openssh-client libatomic1 \
 && install-php-extensions intl zip bcmath pcntl gd exif \
 && node_arch="$(dpkg --print-architecture | sed 's/amd64/x64/')" \
 && case "$node_arch" in x64) node_sha="$NODE_SHA256_X64" ;; arm64) node_sha="$NODE_SHA256_ARM64" ;; *) echo "unsupported architecture" >&2; exit 1 ;; esac \
 && curl -fsSL "https://nodejs.org/dist/v${NODE_VERSION}/node-v${NODE_VERSION}-linux-${node_arch}.tar.xz" -o /tmp/node.tar.xz \
 && echo "${node_sha}  /tmp/node.tar.xz" | sha256sum -c - \
 && tar -xJf /tmp/node.tar.xz -C /usr/local --strip-components=1 \
 && npm install -g --no-audit --no-fund corepack@0.37.0 \
 && corepack enable pnpm yarn \
 && case "$node_arch" in x64) node26_sha="$NODE26_SHA256_X64" ;; arm64) node26_sha="$NODE26_SHA256_ARM64" ;; esac \
 && curl -fsSL "https://nodejs.org/dist/v${NODE26_VERSION}/node-v${NODE26_VERSION}-linux-${node_arch}.tar.xz" -o /tmp/node26.tar.xz \
 && echo "${node26_sha}  /tmp/node26.tar.xz" | sha256sum -c - \
 && mkdir -p "/opt/forest/node/${NODE26_VERSION}" \
 && tar -xJf /tmp/node26.tar.xz -C "/opt/forest/node/${NODE26_VERSION}" --strip-components=1 \
 && mkdir -p "/opt/forest/toolchains/node/${NODE26_VERSION}/bin" "/opt/forest/toolchains/node/${NODE26_VERSION}/npm/${NPM_VERSION}" "/opt/forest/toolchains/node/${NODE26_VERSION}/corepack/${COREPACK_VERSION}" \
 && curl -fsSL "https://registry.npmjs.org/npm/-/npm-${NPM_VERSION}.tgz" -o /tmp/npm.tgz \
 && echo "${NPM_SHA256}  /tmp/npm.tgz" | sha256sum -c - \
 && tar -xzf /tmp/npm.tgz -C "/opt/forest/toolchains/node/${NODE26_VERSION}/npm/${NPM_VERSION}" --strip-components=1 \
 && curl -fsSL "https://registry.npmjs.org/corepack/-/corepack-${COREPACK_VERSION}.tgz" -o /tmp/corepack.tgz \
 && echo "${COREPACK_SHA256}  /tmp/corepack.tgz" | sha256sum -c - \
 && tar -xzf /tmp/corepack.tgz -C "/opt/forest/toolchains/node/${NODE26_VERSION}/corepack/${COREPACK_VERSION}" --strip-components=1 \
 && tc="/opt/forest/toolchains/node/${NODE26_VERSION}/bin" \
 && node26="/opt/forest/node/${NODE26_VERSION}/bin/node" \
 && npm_dir="/opt/forest/toolchains/node/${NODE26_VERSION}/npm/${NPM_VERSION}" \
 && corepack_dir="/opt/forest/toolchains/node/${NODE26_VERSION}/corepack/${COREPACK_VERSION}" \
 && ln -s "$node26" "$tc/node" \
 && for tool in npm:bin/npm-cli.js npx:bin/npx-cli.js corepack:dist/corepack.js pnpm:dist/pnpm.js pnpx:dist/pnpx.js yarn:dist/yarn.js yarnpkg:dist/yarnpkg.js; do \
      name="${tool%%:*}"; target="${tool#*:}"; \
      case "$name" in npm|npx) dir="$npm_dir" ;; *) dir="$corepack_dir" ;; esac; \
      printf '#!/bin/sh\nexec "%s" "%s/%s" "$@"\n' "$node26" "$dir" "$target" > "$tc/$name"; \
      chmod 0755 "$tc/$name"; \
    done \
 && rm -rf /var/lib/apt/lists/* /tmp/* /root/.npm
COPY --from=binary /forest-builder /usr/local/bin/forest-builder
COPY --chmod=0755 deploy/builder/entrypoint.sh /usr/local/bin/forest-builder-entrypoint
# pnpm/yarn are corepack shims: the version comes from the project's packageManager field.
# Node 26 is an opt-in side-by-side toolchain under /opt/forest/toolchains/node/<version>/bin (npm 12.2.3, npx,
# Corepack 0.37.0); the default Node 22 in /usr/local/bin is unchanged.
ENV FOREST_BUILDER_DIR=/var/lib/forest-builder \
    COMPOSER_ALLOW_SUPERUSER=1 \
    COREPACK_ENABLE_DOWNLOAD_PROMPT=0 \
    COREPACK_DEFAULT_TO_LATEST=0
VOLUME ["/var/lib/forest-builder"]
ENTRYPOINT ["forest-builder-entrypoint"]
CMD ["serve"]
