# Forest function runtime: Bun (+ Hono by import). See README.md for the forest-fn-install / forest-fn-serve / forest-fn-run
# convention. Build context: runtimes/functions (the JS runtimes share shared/: tracer, entry loader, scheduled runs).
FROM oven/bun:1.5.0-slim

COPY shared/ /opt/forest-fn/shared/
COPY bun/install.ts bun/serve.ts /opt/forest-fn/bun/
COPY --chmod=0755 bun/bin/forest-fn-install bun/bin/forest-fn-serve bun/bin/forest-fn-run /usr/local/bin/

# The root filesystem is read-only at run time: no transpiler cache, temp files and HOME under the /tmp tmpfs.
ENV NODE_ENV=production \
    BUN_RUNTIME_TRANSPILER_CACHE_PATH=0 \
    TMPDIR=/tmp \
    HOME=/tmp \
    PORT=8080

WORKDIR /app
USER 65534:65534
EXPOSE 8080
CMD ["forest-fn-serve"]
