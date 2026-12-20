# Forest function runtime: Go (net/http handlers). See README.md for the forest-fn-install / forest-fn-serve /
# forest-fn-run convention. Build context: runtimes/functions (this file: go/Dockerfile).
FROM golang:1.27.3-alpine AS installer

WORKDIR /src
COPY go/install/ .
RUN CGO_ENABLED=0 go test ./... && CGO_ENABLED=0 go build -trimpath -ldflags="-s -w" -o /forest-fn-install .

FROM golang:1.27.3-alpine

# git for modules that are not on the module proxy.
RUN apk add --no-cache git ca-certificates

COPY --from=installer /forest-fn-install /usr/local/bin/forest-fn-install
COPY go/runtime/forest_runtime.go /opt/forest-fn/go/forest_runtime.go
COPY --chmod=0755 go/bin/forest-fn-serve go/bin/forest-fn-run /usr/local/bin/

# The root filesystem is read-only at run time. The install writes only to /app (go.mod, go.sum, .forest/fn), /cache
# (modules and the build cache, shared by every Go function on the server) and /tmp. The binary is static, so
# serving needs neither the toolchain nor /cache.
ENV CGO_ENABLED=0 \
    GOFLAGS=-mod=mod \
    GOTOOLCHAIN=local \
    GOTELEMETRY=off \
    GOPATH=/tmp/go \
    GOMODCACHE=/cache/go/mod \
    GOCACHE=/cache/go/build \
    HOME=/tmp \
    TMPDIR=/tmp \
    PORT=8080 \
    FOREST_ENTRYPOINT=main.go

WORKDIR /app
USER 65534:65534
EXPOSE 8080
CMD ["forest-fn-serve"]
