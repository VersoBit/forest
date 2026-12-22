# syntax=docker/dockerfile:1.7
# Forest PostgreSQL image: the official image (pinned by digest in images/db/versions.json) plus forest-db, which is
# the entrypoint, the healthcheck, and the backup / WAL-archiving helper (docs/DB_IMAGES.md).
#
#   images/db/build.sh postgres 17          # or, by hand, from the REPOSITORY ROOT:
#   docker buildx build -f images/db/postgres/Dockerfile --build-arg BASE_IMAGE=postgres:17-bookworm@sha256:... .
#
# Physical backups and PITR use pg_basebackup and postgres' own archive/restore commands (forest-db wal-push /
# wal-fetch), so no wal-g.

ARG GO_IMAGE=golang:1.27-trixie
ARG BASE_IMAGE=postgres:17-bookworm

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
# Only PostgreSQL 18 installs pgvector, from the base image's signed bookworm-pgdg repository.
ARG PGVECTOR_PACKAGE_VERSION=1.0.0-1.pgdg12+1
LABEL org.opencontainers.image.title="forest-postgres" \
      org.opencontainers.image.description="PostgreSQL ${ENGINE_VERSION} for Forest managed databases (official image + forest-db)" \
      org.opencontainers.image.version="${ENGINE_VERSION}-${FOREST_VERSION}" \
      org.opencontainers.image.licenses="PostgreSQL AND Apache-2.0" \
      sh.forest.db.engine="postgres"
# Security updates published after the pinned base (the weekly rebuild picks them up).
RUN set -eux; \
    apt-get update; \
    apt-get upgrade -y --no-install-recommends; \
    if [ "${ENGINE_VERSION}" = "18" ]; then \
        apt-get install -y --no-install-recommends "postgresql-18-pgvector=${PGVECTOR_PACKAGE_VERSION}"; \
    fi; \
    rm -rf /var/lib/apt/lists/*
COPY --from=forest-db /forest-db /usr/local/bin/forest-db
ENV FOREST_DB_ENGINE=postgres \
    FOREST_DB_SPOOL=/var/lib/forest/db/spool
# The official entrypoint drops to the postgres user after preparing the data directory, so the container starts as
# root like the base image does.
HEALTHCHECK --interval=10s --timeout=10s --start-period=120s --retries=3 CMD ["forest-db", "health"]
STOPSIGNAL SIGINT
ENTRYPOINT ["forest-db", "init"]
CMD []
