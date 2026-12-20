#!/bin/sh
# Forest builder entrypoint. With FOREST_TLS=internal (local testing) the edge serves the panel with Caddy's
# internal CA: wait for the edge to publish its root and trust it. Then run forest-builder.
set -eu
if [ "${FOREST_TLS:-acme}" = "internal" ]; then
  root="${FOREST_EDGE_ROOT_CA:-/forest/edge-pki/root.crt}"
  i=0
  until [ -s "$root" ]; do
    i=$((i + 1)); [ "$i" -gt 120 ] && { echo "forest-builder: $root never appeared" >&2; exit 1; }
    sleep 1
  done
  cp "$root" /usr/local/share/ca-certificates/forest-edge-internal.crt
  update-ca-certificates >/dev/null 2>&1
fi
exec forest-builder "$@"
