# syntax=docker/dockerfile:1.7
# Forest MariaDB image: the official image (pinned by digest in images/db/versions.json; mariadb-backup is already in
# it) plus forest-db (entrypoint, healthcheck, backup and binlog helper; docs/DB_IMAGES.md).
#
#   images/db/build.sh mariadb 11.4

ARG GO_IMAGE=golang:1.27-trixie
ARG BASE_IMAGE=mariadb:11.4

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
LABEL org.opencontainers.image.title="forest-mariadb" \
      org.opencontainers.image.description="MariaDB ${ENGINE_VERSION} for Forest managed databases (official image + forest-db)" \
      org.opencontainers.image.version="${ENGINE_VERSION}-${FOREST_VERSION}" \
      org.opencontainers.image.licenses="GPL-2.0-only AND Apache-2.0" \
      sh.forest.db.engine="mariadb"
# Security updates published after the pinned base (the weekly rebuild picks them up).
RUN apt-get update \
 && apt-get upgrade -y --no-install-recommends \
 && rm -rf /var/lib/apt/lists/*
COPY --from=forest-db /forest-db /usr/local/bin/forest-db
ENV FOREST_DB_ENGINE=mariadb \
    FOREST_DB_SPOOL=/var/lib/forest/db/spool
# The official entrypoint drops to the mysql user after preparing the data directory.
HEALTHCHECK --interval=10s --timeout=10s --start-period=180s --retries=3 CMD ["forest-db", "health"]
ENTRYPOINT ["forest-db", "init"]
CMD []
