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
LABEL org.opencontainers.image.title="forest-builder" \
      org.opencontainers.image.description="Forest shared build worker (forest-builder serve) with PHP/Composer/Node/Bun toolchains" \
      org.opencontainers.image.version="${FOREST_VERSION}"
COPY --from=composer:2.11.4 /usr/bin/composer /usr/local/bin/composer
COPY --from=oven/bun:1.5.0 /usr/local/bin/bun /usr/local/bin/bun
ADD --checksum=sha256:2f9a863fcf606b8180893334724f6bd5cb1581fbbe168d433432334d250b3161 --chmod=0755 https://github.com/mlocati/docker-php-extension-installer/releases/download/2.13.4/install-php-extensions /usr/local/bin/
RUN apt-get update \
 && apt-get install -y --no-install-recommends git unzip ca-certificates curl xz-utils openssh-client \
 && install-php-extensions intl zip bcmath pcntl gd exif \
 && node_arch="$(dpkg --print-architecture | sed 's/amd64/x64/')" \
 && case "$node_arch" in x64) node_sha="$NODE_SHA256_X64" ;; arm64) node_sha="$NODE_SHA256_ARM64" ;; *) echo "unsupported architecture" >&2; exit 1 ;; esac \
 && curl -fsSL "https://nodejs.org/dist/v${NODE_VERSION}/node-v${NODE_VERSION}-linux-${node_arch}.tar.xz" -o /tmp/node.tar.xz \
 && echo "${node_sha}  /tmp/node.tar.xz" | sha256sum -c - \
 && tar -xJf /tmp/node.tar.xz -C /usr/local --strip-components=1 \
 && npm install -g --no-audit --no-fund corepack@0.37.0 \
 && corepack enable pnpm yarn \
 && rm -rf /var/lib/apt/lists/* /tmp/* /root/.npm
COPY --from=binary /forest-builder /usr/local/bin/forest-builder
COPY --chmod=0755 deploy/builder/entrypoint.sh /usr/local/bin/forest-builder-entrypoint
# pnpm/yarn are corepack shims: the version comes from the project's packageManager field.
ENV FOREST_BUILDER_DIR=/var/lib/forest-builder \
    COMPOSER_ALLOW_SUPERUSER=1 \
    COREPACK_ENABLE_DOWNLOAD_PROMPT=0 \
    COREPACK_DEFAULT_TO_LATEST=0
VOLUME ["/var/lib/forest-builder"]
ENTRYPOINT ["forest-builder-entrypoint"]
CMD ["serve"]
