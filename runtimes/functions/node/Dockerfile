# Forest function runtime: Node.js 24 (TypeScript by type stripping, Hono or any fetch handler). Build context:
# runtimes/functions. See README.md for the forest-fn-install / forest-fn-serve / forest-fn-run convention.
FROM node:24.24.0-slim

COPY shared/ /opt/forest-fn/shared/
COPY node/install.mjs node/serve.mjs /opt/forest-fn/node/
COPY --chmod=0755 node/bin/forest-fn-install node/bin/forest-fn-serve node/bin/forest-fn-run /usr/local/bin/

# The root filesystem is read-only at run time: temp files, HOME and npm's logs live under the /tmp tmpfs.
ENV NODE_ENV=production \
    TMPDIR=/tmp \
    HOME=/tmp \
    npm_config_update_notifier=false \
    PORT=8080

WORKDIR /app
USER 65534:65534
EXPOSE 8080
CMD ["forest-fn-serve"]
