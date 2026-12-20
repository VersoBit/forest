# syntax=docker/dockerfile:1.7
# Forest Valkey image: the official image (pinned by digest in images/db/versions.json) plus forest-db (entrypoint,
# healthcheck and RDB backups; docs/DB_IMAGES.md). The password comes from FOREST_DB_PASSWORD_FILE and lands in the
# ACL file as a SHA-256 hash.
#
#   images/db/build.sh valkey 8.1

ARG GO_IMAGE=golang:1.27-trixie
ARG BASE_IMAGE=valkey/valkey:8.1

FROM --platform=$BUILDPLATFORM ${GO_IMAGE} AS forest-db
ARG FOREST_VERSION=dev
ARG TARGETARCH
WORKDIR /src/agent
COPY agent/go.mod agent/go.sum ./
RUN --mount=type=cache,target=/go/pkg/mod go mod download
COPY agent/ ./
RUN --mount=type=cache,target=/go/pkg/mod --mount=type=cache,target=/root/.cache/go-build \
    CGO_ENABLED=0 GOOS=linux GOARCH="${TARGETARCH}" go build -trimpath \
      -ldflags "-s -w -buildid= -X github.com/VersoBit/forest/agent/internal/version.Version=${FOREST_VERSION}" \
      -o /forest-db ./cmd/forest-db

FROM ${BASE_IMAGE}
ARG FOREST_VERSION=dev
ARG ENGINE_VERSION
LABEL org.opencontainers.image.title="forest-valkey" \
      org.opencontainers.image.description="Valkey ${ENGINE_VERSION} for Forest managed databases (official image + forest-db)" \
      org.opencontainers.image.version="${ENGINE_VERSION}-${FOREST_VERSION}" \
      org.opencontainers.image.licenses="BSD-3-Clause AND Apache-2.0" \
      sh.forest.db.engine="valkey"
# Security updates published after the pinned base (the weekly rebuild picks them up).
RUN apt-get update \
 && apt-get upgrade -y --no-install-recommends \
 && rm -rf /var/lib/apt/lists/*
COPY --from=forest-db /forest-db /usr/local/bin/forest-db
ENV FOREST_DB_ENGINE=valkey
# The official entrypoint drops to the valkey user after preparing /data.
HEALTHCHECK --interval=10s --timeout=10s --start-period=30s --retries=3 CMD ["forest-db", "health"]
ENTRYPOINT ["forest-db", "init"]
CMD []
