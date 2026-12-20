# syntax=docker/dockerfile:1.7
# Forest shared builder (`forest-builder serve`) with the toolchains its native mode shells out to
# (git, PHP 8.4 + Composer, Node 22 with corepack pnpm/yarn, Bun). Multi-arch: linux/amd64, linux/arm64.
#
#   docker buildx build -f deploy/builder.Dockerfile --build-arg FOREST_VERSION=v1.2.3 \
#     --platform linux/amd64,linux/arm64 -t ghcr.io/versobit/forest-builder:v1.2.3 .
#
# Build context: the REPOSITORY ROOT. Proven in sim/builder. Docker-mode builds need a `builder`
# server (this container has no Docker daemon/BuildKit).

ARG GO_IMAGE=golang:1.27-trixie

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
ARG NODE_VERSION=22.20.0
LABEL org.opencontainers.image.title="forest-builder" \
      org.opencontainers.image.description="Forest shared build worker (forest-builder serve) with PHP/Composer/Node/Bun toolchains" \
      org.opencontainers.image.version="${FOREST_VERSION}"
COPY --from=composer:2.10.3 /usr/bin/composer /usr/local/bin/composer
COPY --from=oven/bun:1.4.2 /usr/local/bin/bun /usr/local/bin/bun
ADD --chmod=0755 https://github.com/mlocati/docker-php-extension-installer/releases/latest/download/install-php-extensions /usr/local/bin/
RUN apt-get update \
 && apt-get install -y --no-install-recommends git unzip ca-certificates curl xz-utils openssh-client \
 && install-php-extensions intl zip bcmath pcntl gd exif \
 && curl -fsSL "https://nodejs.org/dist/v${NODE_VERSION}/node-v${NODE_VERSION}-linux-$(dpkg --print-architecture | sed 's/amd64/x64/').tar.xz" \
    | tar -xJ -C /usr/local --strip-components=1 \
 && corepack enable pnpm yarn \
 && rm -rf /var/lib/apt/lists/* /tmp/*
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
