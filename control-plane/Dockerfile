# syntax=docker/dockerfile:1.7
# Forest control plane — production image (multi-arch: linux/amd64, linux/arm64).
#
#   docker buildx build -f control-plane/Dockerfile --build-arg FOREST_VERSION=v1.2.3 \
#     --platform linux/amd64,linux/arm64 -t ghcr.io/versobit/forest-control-plane:v1.2.3 .
#
# Build context: the REPOSITORY ROOT (the image bakes agent/CLI/builder binaries, the agent protocol
# schemas and the Grafana dashboards next to the Laravel app). Ignore rules: Dockerfile.dockerignore.
#
# One image, six roles (entrypoint argument): web (the panel: FrankenPHP worker mode; runs migrations when
# FOREST_MIGRATE=1), agent-api (FrankenPHP for agent/builder long-polls, own thread pool), horizon, reverb,
# scheduler, relay (the Go terminal relay). Runs as www-data. Proven topology: sim/compose.yml; production: deploy/compose.yml.

ARG PHP_IMAGE=dunglas/frankenphp:1.14.2-php8.4-trixie@sha256:50b1f31c3e88c9e5fb76e7e3892fe0bb2e40fc5262fbb45de81d678b865a5e6b
ARG GO_IMAGE=golang:1.27.5-trixie
# The standalone server edge Caddy build uses the same pinned Go toolchain.
ARG CADDY_GO_IMAGE=golang:1.27.5-trixie

# --- kopia: pinned Kopia CLI for linux amd64+arm64 (verified SHA-256), served to agents & used on the control plane ---
FROM --platform=$BUILDPLATFORM ${GO_IMAGE} AS kopia
ARG KOPIA_VERSION=0.23.1
ARG KOPIA_SHA256_AMD64=416d0f84a3dbb321a8b2d8f0997b1a0a6e915babe79ee76fa6e4d2bd1e1c5178
ARG KOPIA_SHA256_ARM64=a4ffbc019e0b0f932e2632054e73ec521dc1e80172a00095369c53ecf4e5a6cb
RUN mkdir -p /out \
 && for spec in "amd64:x64:${KOPIA_SHA256_AMD64}" "arm64:arm64:${KOPIA_SHA256_ARM64}"; do \
      arch="${spec%%:*}"; rest="${spec#*:}"; rel="${rest%%:*}"; sum="${rest#*:}"; \
      curl -fsSL "https://github.com/kopia/kopia/releases/download/v${KOPIA_VERSION}/kopia-${KOPIA_VERSION}-linux-${rel}.tar.gz" -o "/tmp/kopia-${arch}.tar.gz" \
      && echo "${sum}  /tmp/kopia-${arch}.tar.gz" | sha256sum -c - \
      && mkdir -p "/tmp/kopia-${arch}" \
      && tar -xzf "/tmp/kopia-${arch}.tar.gz" -C "/tmp/kopia-${arch}" --strip-components=1 --no-same-owner \
      && install -m 0755 "/tmp/kopia-${arch}/kopia" "/out/kopia-linux-${arch}" \
      && (cd /out && sha256sum "kopia-linux-${arch}" > "kopia-linux-${arch}.sha256") \
      && rm -rf "/tmp/kopia-${arch}" "/tmp/kopia-${arch}.tar.gz" || exit 1; \
    done

# --- binaries: forest-agent / forest / forest-builder / forest-relay for linux amd64+arm64 (cross-compiled once) ---
FROM --platform=$BUILDPLATFORM ${GO_IMAGE} AS binaries
ARG FOREST_VERSION=dev
WORKDIR /src/agent
COPY agent/go.mod agent/go.sum ./
RUN --mount=type=cache,target=/go/pkg/mod go mod download
COPY agent/ ./
RUN --mount=type=cache,target=/go/pkg/mod --mount=type=cache,target=/root/.cache/go-build \
    make agent builder relay bin/forest-linux-amd64 bin/forest-linux-arm64 VERSION="${FOREST_VERSION}" \
 && mkdir -p /out /out-relay \
 && cp bin/forest-relay-linux-amd64 bin/forest-relay-linux-arm64 /out-relay/ \
 && for f in forest-agent-linux-amd64 forest-agent-linux-arm64 forest-builder-linux-amd64 forest-builder-linux-arm64 forest-linux-amd64 forest-linux-arm64; do \
      cp "bin/$f" "/out/$f"; (cd /out && sha256sum "$f" > "$f.sha256"); \
    done \
 && cp bin/forest-agent-linux-amd64.version bin/forest-agent-linux-arm64.version /out/

# --- catalog: the template catalog release pinned in templates.lock (github.com/VersoBit/forest-templates), sha256-checked.
# Panels fetch newer releases hourly (templates:sync); this baked copy is the fallback and the first boot's catalog.
# "bootstrap" ships an empty catalog until the first forest-templates release is published.
FROM --platform=$BUILDPLATFORM ${GO_IMAGE} AS catalog
COPY templates.lock /tmp/templates.lock
RUN read -r version sha256 < /tmp/templates.lock \
 && if [ "$version" = bootstrap ]; then \
      [ "$sha256" = none ] \
      && mkdir -p /out \
      && echo "templates.lock pins bootstrap none: shipping an empty catalog"; \
    else \
      echo "$version" | grep -Eq '^[0-9]{1,4}(\.[0-9]{1,9}){1,5}$' \
      && echo "$sha256" | grep -Eq '^[0-9a-f]{64}$' \
      && curl -fsSL "https://github.com/VersoBit/forest-templates/releases/download/v${version}/catalog.tar.gz" -o /tmp/catalog.tar.gz \
      && echo "${sha256}  /tmp/catalog.tar.gz" | sha256sum -c - \
      && mkdir -p /out \
      && tar -xzf /tmp/catalog.tar.gz -C /out --no-same-owner \
      && test ! -L /out/VERSION && test "$(cat /out/VERSION)" = "$version"; \
    fi

# --- edge-caddy: Forest's Caddy for servers' edges (docs/plans/network/protection.md, path rate limits) -----------
# Stock Caddy (the apt package servers run) plus caddy-ratelimit (http.handlers.rate_limit) and caddy-dns/cloudflare
# (DNS-01, already required of edges). Served to agents at /install/edge/caddy-linux-<arch> with its checksum; an
# agent installs it when a site gets a rate limit or a DNS-01 certificate. Versions pinned; CADDY_VERSION must be at least
# the apt Caddy on servers (an older build lacks modules the edge has, and the agent refuses the swap).
FROM --platform=$BUILDPLATFORM ${CADDY_GO_IMAGE} AS edge-caddy
ARG CADDY_VERSION=v2.11.9
ARG XCADDY_VERSION=v0.4.7
ARG CADDY_RATELIMIT_VERSION=v0.1.0
ARG CADDY_DNS_CLOUDFLARE_VERSION=v0.2.4
RUN --mount=type=cache,target=/go/pkg/mod --mount=type=cache,target=/root/.cache/go-build \
    go install "github.com/caddyserver/xcaddy/cmd/xcaddy@${XCADDY_VERSION}" \
 && mkdir -p /out && cd /tmp \
 && for arch in amd64 arm64; do \
      CGO_ENABLED=0 GOOS=linux GOARCH=$arch xcaddy build "${CADDY_VERSION}" \
        --with "github.com/mholt/caddy-ratelimit@${CADDY_RATELIMIT_VERSION}" \
        --with "github.com/caddy-dns/cloudflare@${CADDY_DNS_CLOUDFLARE_VERSION}" \
        --output "/out/forest-caddy-linux-$arch" \
      && (cd /out && sha256sum "forest-caddy-linux-$arch" > "forest-caddy-linux-$arch.sha256") || exit 1; \
    done

# --- base: PHP runtime + extensions -----------------------------------------------------------------
FROM ${PHP_IMAGE} AS base
# php.ini (FrankenPHP) and php-cli.ini (CLI SAPI: artisan, Horizon, Reverb, scheduler) differ only in OPcache.
COPY deploy/control-plane/php-server.ini deploy/control-plane/php-cli.ini /tmp/forest-ini/
RUN install-php-extensions pdo_pgsql redis pcntl intl zip bcmath gmp sockets opcache \
 && cat "$PHP_INI_DIR/php.ini-production" /tmp/forest-ini/php-server.ini > "$PHP_INI_DIR/php.ini" \
 && cat "$PHP_INI_DIR/php.ini-production" /tmp/forest-ini/php-cli.ini > "$PHP_INI_DIR/php-cli.ini" \
 && rm -rf /tmp/forest-ini && mkdir -p /tmp/forest-opcache
COPY deploy/control-plane/php.ini "$PHP_INI_DIR/conf.d/zz-forest.ini"
WORKDIR /app

# --- vendor: composer deps (no dev) -------------------------------------------------------------------
FROM base AS vendor
COPY --from=composer:2.11.4 /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1
COPY control-plane/composer.json control-plane/composer.lock ./
RUN --mount=type=cache,target=/root/.composer/cache \
    composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist

# --- assets: frontend build with bun --------------------------------------------------------------
FROM --platform=$BUILDPLATFORM oven/bun:1.5.0 AS assets
WORKDIR /app
COPY control-plane/package.json control-plane/bun.lock ./
RUN --mount=type=cache,target=/root/.bun/install/cache bun install --frozen-lockfile
COPY control-plane/ ./
# ziggy-js is resolved from the Composer package (tsconfig path alias -> vendor/tightenco/ziggy).
COPY --from=vendor /app/vendor/tightenco/ziggy ./vendor/tightenco/ziggy
RUN bun run build

# --- app ------------------------------------------------------------------------------------------------
FROM base AS app
ARG FOREST_VERSION=dev
LABEL org.opencontainers.image.title="forest-control-plane" \
      org.opencontainers.image.description="Forest control plane (Laravel + FrankenPHP) with baked agent/CLI/builder binaries" \
      org.opencontainers.image.version="${FOREST_VERSION}" \
      org.opencontainers.image.licenses="Apache-2.0"
COPY --from=composer:2.11.4 /usr/bin/composer /usr/bin/composer
COPY --from=vendor /app/vendor ./vendor
COPY control-plane/ ./
COPY --from=assets /app/public/build ./public/build
COPY --from=binaries /out/ /opt/forest/bin/
COPY --from=edge-caddy /out/ /opt/forest/bin/
COPY --from=kopia /out/ /opt/forest/bin/
# The terminal relay runs in this image (entrypoint role `relay`), so it is built for the image's own arch.
ARG TARGETARCH
COPY --from=binaries /out-relay/forest-relay-linux-${TARGETARCH} /usr/local/bin/forest-relay
COPY --chmod=0755 --from=kopia /out/kopia-linux-${TARGETARCH} /usr/local/bin/kopia
COPY contracts/ /opt/forest/contracts/
COPY --from=catalog /out/ /opt/forest/templates/
COPY observability/grafana/dashboards/ /opt/forest/observability/grafana/dashboards/
COPY deploy/control-plane/Caddyfile deploy/control-plane/php-classic.caddyfile deploy/control-plane/php-worker.caddyfile /etc/frankenphp/
COPY --chmod=0755 deploy/control-plane/entrypoint.sh /usr/local/bin/forest-entrypoint
COPY --chmod=0755 deploy/control-plane/healthcheck.sh /usr/local/bin/forest-healthcheck
RUN rm -f bootstrap/cache/*.php .env \
 && COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload --classmap-authoritative --no-dev --no-interaction \
 && APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= php artisan package:discover --ansi \
 && rm /usr/bin/composer \
 && ln -sfn /app/storage/app/public /app/public/storage \
 && mkdir -p storage/app/public storage/framework/cache storage/framework/sessions storage/framework/views \
             storage/logs storage/forest /opt/forest/templates /forest/ca \
 && echo "${FOREST_VERSION}" > /opt/forest/VERSION \
 && rm -rf /tmp/forest-opcache && install -d -o www-data -g www-data -m 0700 /tmp/forest-opcache \
 && chown -R www-data:www-data storage bootstrap/cache /forest/ca /data/caddy /config/caddy \
 # File capabilities are not needed (port 8080) and would break under no-new-privileges.
 && setcap -r /usr/local/bin/frankenphp
ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    FOREST_VERSION=${FOREST_VERSION} \
    FOREST_CA_PATH=/forest/ca \
    FOREST_AGENT_BINARIES_PATH=/opt/forest/bin \
    FOREST_BUILDER_BINARIES_PATH=/opt/forest/bin \
    FOREST_AGENT_SCHEMAS_PATH=/opt/forest/contracts/agent-protocol \
    FOREST_CONFIG_CONTRACTS_PATH=/opt/forest/contracts/config \
    FOREST_TEMPLATES_PATH=/opt/forest/templates \
    FOREST_GRAFANA_DASHBOARDS_PATH=/opt/forest/observability/grafana/dashboards
USER www-data
EXPOSE 8080
HEALTHCHECK --interval=10s --timeout=10s --start-period=60s --retries=6 CMD ["forest-healthcheck"]
ENTRYPOINT ["forest-entrypoint"]
CMD ["web"]
