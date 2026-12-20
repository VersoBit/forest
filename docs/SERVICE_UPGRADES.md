# Control-plane service upgrades

This release moves four third-party images used by the control-plane stack and the standalone observability stack:

| Service | Previous | Upgraded | Volume key |
|---|---|---|---|
| Distribution Registry | `registry:2.8.3` | `registry:3.1.4` | `registry-data` |
| Tempo | `grafana/tempo:2.10.11` | `grafana/tempo:3.1.2` | `tempo-data` |
| Grafana | `grafana/grafana:13.2.8` | `grafana/grafana:13.4.0` | `grafana-data` |
| Valkey | `valkey/valkey:9.1.5-alpine` | `valkey/valkey:9.2.2-alpine` | `valkey-data` |

The compose files, `tempo.yaml` and Grafana provisioning in the release carry every required configuration change.
Existing volumes are reused by the new images, but **rollback is a cold restore, not an in-place downgrade**. Upstream
documents that Tempo has no in-place downgrade path for 3.x and Grafana recommends shutting down the service before
backing up its SQLite database:

- Tempo migration guide: https://grafana.com/docs/tempo/latest/set-up-for-tracing/setup-tempo/migrate-to-3/
- Grafana backup guide: https://grafana.com/docs/grafana/latest/administration/back-up-grafana/

Do not try to downgrade services in place, do not rely on undocumented Tempo RF1 flags as a rollback mechanism, and do
not downgrade Grafana on an upgraded `grafana-data` volume. Keep the pre-upgrade cold snapshots and restore them with
the previous images and configuration as described below.

## Automatic rollback and post-snapshot writes

`forest-ctl update` takes a live pre-update backup (label `pre-update-` plus the installed version) before
installing a new release. That backup contains a PostgreSQL dump, `forest-ca`, `app-storage`, `caddy-data`, `edge-pki`,
`.env`/`custom.env`, the KEK only when a DR passphrase encrypts the backup, and `registry-data` only when the DR
configuration includes the registry. It **does not include `valkey-data`, `tempo-data`, `grafana-data`, `loki-data` or
`vm-data`**. If the new version fails its health checks, Forest's automatic rollback restores the previous deploy
files/version, `.env`, PostgreSQL dump and the volumes present in that backup, then starts the previous stack. It leaves
the excluded service volumes (including Valkey/Tempo/Grafana) and any other state written during the failed attempt in
place. Do not treat automatic rollback as a deterministic rollback of this service upgrade.

A cold snapshot restore is likewise a point-in-time rollback: every write after the snapshot is lost from the restored
data, including database rows, app storage, Valkey queues/cache/sessions, Tempo traces, Grafana users/annotations and
registry pushes. Before overwriting any volume during a rollback, archive its current contents into a separate
post-upgrade directory. Keep the original pre-upgrade snapshots and post-upgrade archives for recovery; never delete
volumes or unrelated project resources.

## Tools and verification prerequisites

Run both procedures as root on the host (`sudo -i`): the deployment CLI expects `/opt/forest`, and the standalone
section runs from the repository checkout at `$PWD` and writes protected backups under `/var/backups`.

The snapshot/restore and Tempo verification commands require `docker` with Compose, `jq`, `tar`, `sha256sum`, `rsync`,
`install`, `stat`, `find`, `curl` and `python3`. The smoke tests have additional requirements and defaults:

- `observability/smoke-test.sh --stack ...` needs `docker compose`, `python3` (standard library), `curl` and `od`.
  `--stack` waits `SMOKE_ALERT_EVAL_WAIT` seconds (default 65) per backend before checking alerting logs; allow several
  minutes for `--stack all`.
- `deploy/tests/registry-smoke.sh` needs Docker, `curl`, `openssl` and `python3`.
- `deploy/tests/valkey-smoke.sh` needs Docker and `timeout` (coreutils).
- `deploy/tests/observability-smoke-stack.sh` stubs `docker` and needs no Docker daemon.

## Shared volume helpers

Define these in the same shell after setting `$PROJECT` and the destination directory. `volume_key` discovers the
actual Docker volume from Compose labels; `snapshot_volume` verifies the source exists before mounting it and cannot
silently create a missing volume; every archive is verified and checksummed.

```bash
volume_key() { # KEY
  local key="$1" name
  name="$(docker volume ls --filter "label=com.docker.compose.project=$PROJECT" \
    --filter "label=com.docker.compose.volume=$key" --format '{{.Name}}' | head -n1)"
  [ -n "$name" ] || { echo "no Docker volume '$key' in Compose project $PROJECT" >&2; return 1; }
  docker volume inspect "$name" >/dev/null 2>&1 || { echo "Docker volume $name does not exist" >&2; return 1; }
  printf '%s' "$name"
}

snapshot_volume() { # KEY IMAGE DEST_DIR
  local key="$1" image="$2" dest="$3" vol out
  umask 077
  vol="$(volume_key "$key")" || return 1
  install -d -m 700 "$dest"
  out="$dest/$key.tar.gz"
  if ! docker run --rm -v "$vol:/data:ro" "$image" tar -C /data -czf - . > "$out"; then
    rm -f "$out"; echo "snapshot failed for $key ($vol)" >&2; return 1
  fi
  [ -s "$out" ] || { echo "empty snapshot $out" >&2; return 1; }
  tar -tzf "$out" >/dev/null || { echo "unreadable snapshot $out" >&2; return 1; }
  chmod 600 "$out"
  (cd "$dest" && sha256sum "$key.tar.gz" > "$key.tar.gz.sha256")
  chmod 600 "$out.sha256"
  printf '%s\n' "$out"
}

restore_volume() { # KEY SRC_DIR IMAGE
  local key="$1" src="$2" image="$3" vol archive
  archive="$src/$key.tar.gz"
  [ -s "$archive" ] || { echo "missing snapshot $archive" >&2; return 1; }
  [ -f "$archive.sha256" ] || { echo "missing checksum ${archive}.sha256" >&2; return 1; }
  (cd "$src" && sha256sum -c "$key.tar.gz.sha256") || return 1
  vol="$(volume_key "$key")" || return 1
  docker volume inspect "$vol" >/dev/null 2>&1 || { echo "target volume $vol does not exist" >&2; return 1; }
  docker run --rm -i -v "$vol:/data" "$image" sh -c 'find /data -mindepth 1 -delete && tar -C /data -xzf -' < "$archive"
}

verify_tempo_restore() { # SNAP_DIR CONFIG UTIL_IMAGE PREVIOUS_IMAGE TRACE_ID
  local snap_dir="$1" config="$2" util="$3" image="$4" trace="$5"
  local stamp="$$-$(date +%s)-$RANDOM" vol container port cfg trace_json rc=0
  vol="forest-tempo-restore-check-$stamp"
  container="forest-tempo-restore-check-$stamp"
  cfg="$(mktemp "${TMPDIR:-/tmp}/forest-tempo-config.XXXXXX.yaml")"
  chmod 644 "$cfg"
  port="$(python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1]); s.close()')"
  if ! (cd "$snap_dir" && sha256sum -c tempo-data.tar.gz.sha256) || ! cp "$config" "$cfg"; then
    rm -f "$cfg"; return 1
  fi
  if docker volume inspect "$vol" >/dev/null 2>&1 || docker container inspect "$container" >/dev/null 2>&1; then
    echo "refusing to reuse existing restore-check resource: $vol / $container" >&2
    rm -f "$cfg"; return 1
  fi
  docker volume create "$vol" >/dev/null
  if docker run --rm -i -v "$vol:/data" "$util" \
       sh -c 'find /data -mindepth 1 -delete && tar -C /data -xzf - && chown -R 10001:10001 /data' \
       < "$snap_dir/tempo-data.tar.gz"; then
    if docker run -d --name "$container" -p "127.0.0.1:$port:3200" \
         -v "$vol:/var/tempo" -v "$cfg:/etc/tempo/tempo.yaml:ro" \
         -e FOREST_TRACES_RETENTION=360h \
         "$image" -config.file=/etc/tempo/tempo.yaml -config.expand-env=true >/dev/null; then
      for _ in $(seq 1 120); do
        curl -fsS --max-time 5 "http://127.0.0.1:$port/ready" >/dev/null 2>&1 && break
        sleep 1
      done
      if curl -fsS --max-time 10 -o /dev/null "http://127.0.0.1:$port/ready" &&
         trace_json="$(curl -fsS --max-time 30 "http://127.0.0.1:$port/api/traces/$trace")" &&
         grep -q '"batches"' <<<"$trace_json"; then
        echo "restored Tempo snapshot serves historical trace $trace"
      else
        echo "restored Tempo snapshot did not serve historical trace $trace" >&2; rc=1
      fi
    else
      echo "could not start isolated Tempo restore check" >&2; rc=1
    fi
  else
    echo "could not extract snapshot into isolated volume" >&2; rc=1
  fi
  docker rm -f "$container" >/dev/null 2>&1 || true
  docker volume rm "$vol" >/dev/null 2>&1 || true
  rm -f "$cfg"
  return "$rc"
}
```

## Deployment CLI procedure (`forest-ctl`)

### 1. Pre-flight, configuration backup and image inventory

```bash
# Root shell on the control-plane host: sudo -i
umask 077
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
UPGRADE_DIR="/var/backups/forest-upgrade-$STAMP"
install -d -m 700 "$UPGRADE_DIR"
PREVIOUS_VERSION="$(forest-ctl version)"
PROJECT="$(forest-ctl compose config --format json | jq -r '.name')"
[ -n "$PROJECT" ] && [ "$PROJECT" != null ] || { echo "cannot discover the Compose project" >&2; exit 1; }
# Paste the Shared volume helpers above here.
rsync -a /opt/forest/deploy/ "$UPGRADE_DIR/deploy-pre-upgrade/"
rsync -a /opt/forest/observability/ "$UPGRADE_DIR/observability-pre-upgrade/"
install -m 600 /opt/forest/.env "$UPGRADE_DIR/env-pre-upgrade"
if [ -f /opt/forest/custom.env ]; then install -m 600 /opt/forest/custom.env "$UPGRADE_DIR/custom.env-pre-upgrade"; fi
{
  echo "previous_version=$PREVIOUS_VERSION"
  echo "project=$PROJECT"
  forest-ctl compose config --format json | jq -r '.services[].image' | sort -u | while read -r ref; do
    printf '%s ' "$ref"
    docker image inspect --format '{{.Id}} {{join .RepoDigests ","}}' "$ref" 2>/dev/null || echo MISSING
  done
} > "$UPGRADE_DIR/images-pre-upgrade.txt"
chmod 600 "$UPGRADE_DIR/images-pre-upgrade.txt"
# Keep this shell (or its variables/helpers) open: later steps reuse PROJECT, UPGRADE_DIR and
# the shared volume helpers (and BACKUP_FILE / VERIFY_TRACE_ID in the deployment procedure).
```

### 2. Pause/drain writes, shut down Tempo 2 and verify committed traces

```bash
# Stop public ingress (panel, deploy hooks, agents, builders and telemetry through the edge).
forest-ctl compose stop edge
# Wait for queued/running image builds; Ctrl-C aborts this wait.
until forest-ctl artisan forest:registry-idle >/dev/null; do
  echo "waiting for queued/running builds to finish..."
  sleep 10
done
# Stop new build/agent work, drain queue workers (Horizon's 90 s stop grace), then stop the
# scheduler, Reverb and the panel.
forest-ctl compose stop builder agent-api
forest-ctl compose stop horizon
forest-ctl compose stop scheduler reverb control-plane

if forest-ctl compose config --services | grep -qx tempo; then
  # Quiesce every Tempo query client and alert reader: Grafana evaluates managed alerts.
  # Edge/panel/agents/builders/queues above are stopped already. The gateway stays up only as
  # a local exec HTTP helper: it has no published host port in the deployment profile.
  if forest-ctl compose config --services | grep -qx grafana; then
    forest-ctl compose stop --timeout 60 grafana
  fi
  if forest-ctl compose ps --services --status running \
       | grep -Eq '^(edge|builder|agent-api|control-plane|horizon|scheduler|reverb|grafana)$'; then
    echo "a Tempo writer/query/alert client is still running; refusing shutdown" >&2
    forest-ctl compose ps
    exit 1
  fi

  tempo_http() { forest-ctl compose exec -T gateway wget -q -O - -T 20 "http://tempo:3200$1"; }

  # Capture a trace from already-committed historical blocks (last 24h excluding the last
  # hour); the restored snapshot below must still serve this trace. If that window has no
  # trace, pick a known committed TraceID from Grafana, export VERIFY_TRACE_ID, and re-run.
  HIST_START=$(( $(date +%s) - 86400 ))
  HIST_END=$(( $(date +%s) - 3600 ))
  if [ -z "${VERIFY_TRACE_ID:-}" ]; then
    trace_search="$(tempo_http "/api/search?q=%7B%7D&start=${HIST_START}&end=${HIST_END}&limit=20" || true)"
    VERIFY_TRACE_ID="$(printf '%s' "$trace_search" | jq -r '.traces[0].traceID // empty' 2>/dev/null || true)"
  fi
  [ -n "$VERIFY_TRACE_ID" ] || { echo "no committed trace in the chosen window; export VERIFY_TRACE_ID first" >&2; exit 1; }

  # POST /shutdown flushes in-memory traces AND the WAL to long-term blocks, leaves the ring
  # and shuts down the ingester asynchronously. (/flush only flushes in-memory traces to WAL.)
  forest-ctl compose exec -T gateway wget -q -O /dev/null -T 20 --post-data '' http://tempo:3200/shutdown

  # Poll until /status/services reports the ingester row as Terminated and the ingester flush
  # queue/live-traces metrics drain to 0. Allow a data-dependent timeout, then a settling period
  # before stopping/snapshotting; do not assume a 10s stop or fixed short drain time is enough.
  TEMPO_DRAIN_TIMEOUT="${TEMPO_DRAIN_TIMEOUT:-600}"
  TEMPO_DRAIN_SETTLE="${TEMPO_DRAIN_SETTLE:-30}"
  drain_deadline=$(( $(date +%s) + TEMPO_DRAIN_TIMEOUT ))
  while :; do
    services="$(tempo_http /status/services || true)"
    metrics="$(tempo_http /metrics || true)"
    flushed="$(awk '/^tempo_ingester_blocks_flushed_total / {print $2}' <<<"$metrics")"
    queue="$(awk '/^tempo_ingester_flush_queue_length / {print $2}' <<<"$metrics")"
    live="$(awk '/^tempo_ingester_live_traces\{/ {print $2}' <<<"$metrics")"
    if grep -Eq '\| ingester[^|]*\|[[:space:]]*Terminated[[:space:]]*\|' <<<"$services" \
       && [ "${queue:-1}" = 0 ] && [ "${live:-1}" = 0 ]; then
      break
    fi
    if (( $(date +%s) >= drain_deadline )); then
      echo "Tempo 2 ingester did not terminate/drain within ${TEMPO_DRAIN_TIMEOUT}s" >&2
      exit 1
    fi
    sleep 2
  done
  echo "Tempo 2 ingester Terminated; blocks_flushed=${flushed:-?} flush_queue=${queue} live_traces=${live}"
  sleep "$TEMPO_DRAIN_SETTLE"
fi
```

Per the Tempo 2.10 API (https://grafana.com/docs/tempo/v2.10.x/api_docs/#shutdown), `GET/POST /flush` only flushes
in-memory traces to the WAL; `POST /shutdown` flushes in-memory traces **and the WAL** to the long-term backend, exits
the ring and shuts down the ingester asynchronously (`200 shutdown job acknowledged`). Confirm the `ingester` row in
`/status/services` is `Terminated` and `tempo_ingester_flush_queue_length` / `tempo_ingester_live_traces` are 0 before
waiting a settling interval; raise `TEMPO_DRAIN_TIMEOUT` / `TEMPO_DRAIN_SETTLE` for large ingesters. `POST /shutdown`
does not guarantee that the rest of the process exits gracefully: Tempo 2.10.11's query-frontend can hang on stop after a
recent by-ID query even once the ingester and metrics-generator terminate. Stop with an explicit generous timeout and
verify no service is running before snapshotting.

### 3. Cold backups and snapshots

```bash
# Stop every remaining service with a generous timeout. Tempo 2.10.11's query-frontend can hang
# on stop after a recent by-ID query even after ingester/metrics-generator terminated; never
# assume the default 10s is enough and never snapshot while a process is still running.
forest-ctl compose stop --timeout 180
if forest-ctl compose ps --services --status running | grep -q .; then
  echo "services still running after stop --timeout 180:" >&2
  forest-ctl compose ps
  # Fallback only after the ingester was verified Terminated and drained:
  # forest-ctl compose kill; then recheck ps before archiving.
  exit 1
fi

# Verify every Forest-backup source volume exists before forest-ctl mounts it (so a missing volume
# is not silently created by Docker).
for key in forest-ca app-storage caddy-data edge-pki registry-data; do
  volume_key "$key" >/dev/null || { echo "expected project volume $key is missing" >&2; exit 1; }
done

# Cold Forest backup (starts only Postgres for the pg_dump): DB dump, app-storage, Fleet CA,
# caddy-data, edge-pki, .env/custom.env and registry-data (--include-registry).
forest-ctl backup --include-registry
# Stop the helper Postgres again so the stack stays fully cold.
forest-ctl compose stop postgres

BACKUP_FILE="$(find /opt/forest/backups -maxdepth 1 -type f \
  \( -name 'forest-backup-*.fdr' -o -name 'forest-backup-*.tar.gz' \) -printf '%T@ %p\n' \
  | sort -nr | head -n1 | cut -d' ' -f2-)"
[ -s "$BACKUP_FILE" ] || { echo "Forest backup file not found" >&2; exit 1; }
[ "$(stat -c %a "$BACKUP_FILE")" = 600 ] || { echo "unexpected permissions on $BACKUP_FILE" >&2; exit 1; }
case "$BACKUP_FILE" in
  *.tar.gz) tar -tzf "$BACKUP_FILE" >/dev/null || { echo "damaged backup archive" >&2; exit 1; } ;;
  *.fdr) echo "encrypted Forest backup: keep the DR passphrase separately and verify with forest-ctl dr status" ;;
esac

# Valkey is excluded from forest-ctl backup: take a cold snapshot separately.
snapshot_volume valkey-data postgres:17.12 "$UPGRADE_DIR"
if forest-ctl compose config --services | grep -qx tempo; then
  snapshot_volume tempo-data postgres:17.12 "$UPGRADE_DIR"
fi
if forest-ctl compose config --services | grep -qx grafana; then
  snapshot_volume grafana-data postgres:17.12 "$UPGRADE_DIR"
fi

chmod 600 "$UPGRADE_DIR"/*.tar.gz "$UPGRADE_DIR"/*.tar.gz.sha256
(cd "$UPGRADE_DIR" && sha256sum -c ./*.sha256)
stat -c '%a %U %n' "$UPGRADE_DIR" "$BACKUP_FILE"

# Verify the pre-upgrade Tempo snapshot in an isolated disposable volume/container before relying
# on it: checksum, extract, start grafana/tempo:2.10.11 on a loopback port with the backed-up
# tempo.yaml, and confirm the committed historical trace is served. Removes only its own check
# resources; never touches the project's tempo-data volume.
if forest-ctl compose config --services | grep -qx tempo; then
  verify_tempo_restore "$UPGRADE_DIR" "$UPGRADE_DIR/observability-pre-upgrade/tempo/tempo.yaml" \
    postgres:17.12 grafana/tempo:2.10.11 "$VERIFY_TRACE_ID" \
    || { echo "Tempo snapshot verification failed; do not upgrade" >&2; exit 1; }
fi
```

Keep the `forest-backup-*` archive and `$UPGRADE_DIR` (directory mode 700; archive, checksum and secret files mode 600)
on the host and copy them off-host with your normal backup transport; keep the DR passphrase separate. Do not put
snapshots inside a Docker volume.

### 4. Upgrade and verify

```bash
# Upgrade to the latest release (the previous Forest images are kept; third-party images stay on the host).
forest-ctl update
forest-ctl status
forest-ctl doctor
forest-ctl registry status
# With --observability, the updated stack should also show healthy Tempo/Grafana containers.
forest-ctl compose ps
if forest-ctl compose config --services | grep -qx tempo; then
  forest-ctl compose exec -T gateway wget -q -O /dev/null -T 10 http://tempo:3200/ready
  forest-ctl compose exec -T grafana wget -q -O /dev/null -T 10 http://127.0.0.1:3000/api/health
fi
```

### 5. Deterministic rollback

Rollback restores the previous deploy/observability files, `.env`, previous images and the cold pre-upgrade data.
First retain the current post-upgrade state separately for recovery; never overwrite the pre-upgrade snapshots.

```bash
# 1. Stop the stack and archive the post-upgrade state before touching it.
forest-ctl compose stop
POST_DIR="/var/backups/forest-post-upgrade-$(date -u +%Y%m%dT%H%M%SZ)"
install -d -m 700 "$POST_DIR"
# Make sure PROJECT and the Shared volume helpers are still set in this root shell.
snapshot_volume valkey-data postgres:17.12 "$POST_DIR"
if forest-ctl compose config --services | grep -qx tempo; then
  snapshot_volume tempo-data postgres:17.12 "$POST_DIR"
fi
if forest-ctl compose config --services | grep -qx grafana; then
  snapshot_volume grafana-data postgres:17.12 "$POST_DIR"
fi
rsync -a /opt/forest/deploy/ "$POST_DIR/deploy-post-upgrade/"
rsync -a /opt/forest/observability/ "$POST_DIR/observability-post-upgrade/"
install -m 600 /opt/forest/.env "$POST_DIR/env-post-upgrade"
# Retain the post-upgrade database/app-storage/CA/registry too (only Postgres starts for the dump).
forest-ctl backup --include-registry --label post-upgrade
forest-ctl compose stop postgres
POST_BACKUP_FILE="$(find /opt/forest/backups -maxdepth 1 -type f \
  \( -name 'forest-backup-*-post-upgrade.fdr' -o -name 'forest-backup-*-post-upgrade.tar.gz' \) \
  -printf '%T@ %p\n' | sort -nr | head -n1 | cut -d' ' -f2-)"
[ -s "$POST_BACKUP_FILE" ] || { echo "post-upgrade Forest backup not found" >&2; exit 1; }
[ "$(stat -c %a "$POST_BACKUP_FILE")" = 600 ] || { echo "unexpected permissions on $POST_BACKUP_FILE" >&2; exit 1; }
case "$POST_BACKUP_FILE" in
  *.tar.gz) tar -tzf "$POST_BACKUP_FILE" >/dev/null || { echo "damaged post-upgrade backup archive" >&2; exit 1; } ;;
esac
chmod 600 "$POST_DIR"/*.tar.gz "$POST_DIR"/*.tar.gz.sha256

# 2. Restore the previous configuration, environment, CLI and version (including the previous
#    control-plane image tag that pairs with the previous registry token issuer).
rsync -a --delete "$UPGRADE_DIR/deploy-pre-upgrade/" /opt/forest/deploy/
rsync -a --delete "$UPGRADE_DIR/observability-pre-upgrade/" /opt/forest/observability/
install -m 600 "$UPGRADE_DIR/env-pre-upgrade" /opt/forest/.env
if [ -f "$UPGRADE_DIR/custom.env-pre-upgrade" ]; then
  install -m 600 "$UPGRADE_DIR/custom.env-pre-upgrade" /opt/forest/custom.env
fi
install -m 755 /opt/forest/deploy/forest-ctl /usr/local/bin/forest-ctl

# 3. Require every previous image reference to exist before starting anything.
for ref in $(forest-ctl compose config --format json | jq -r '.services[].image' | sort -u); do
  docker image inspect "$ref" >/dev/null 2>&1 || {
    echo "missing previous image $ref; restore/pull it from the previous release first" >&2; exit 1
  }
done

# 4. Restore the cold pre-upgrade service volumes (verified snapshots; named project volumes only).
restore_volume valkey-data "$UPGRADE_DIR" postgres:17.12
if forest-ctl compose config --services | grep -qx tempo; then
  restore_volume tempo-data "$UPGRADE_DIR" postgres:17.12
fi
if forest-ctl compose config --services | grep -qx grafana; then
  restore_volume grafana-data "$UPGRADE_DIR" postgres:17.12
fi

# 5. Restore DB/app-storage/CA/edge-PKI/registry-data from the cold Forest backup and start the
#    previous release (--keep-env keeps the previous env restored above; registry and control-plane
#    are paired again because the previous deploy files pin the previous images).
forest-ctl restore "$BACKUP_FILE" --yes --keep-env
forest-ctl status
forest-ctl registry status
```

The rollback loses everything written after the pre-upgrade cold snapshot from the restored stack; the post-upgrade
service volumes/config are kept in `$POST_DIR` and the post-upgrade DB/state backup in `$POST_BACKUP_FILE` (both
`$BACKUP_FILE` and `$POST_BACKUP_FILE` are retained for recovery). Never run `docker volume prune`/`down -v` or delete
volumes outside the named volumes of `$PROJECT`; `restore_volume` only mounts volumes discovered and verified for that
project.

## Standalone observability procedure

These commands use the repository checkout at `$PWD`; the compose file is addressed explicitly rather than with a
persistent `cd observability`, so subsequent root commands keep working.

```bash
REPO_DIR="$(pwd)"
STACK_DIR="$REPO_DIR/observability"
COMPOSE_BASE=(docker compose --project-directory "$STACK_DIR" -f "$STACK_DIR/compose.yml" --env-file "$STACK_DIR/.env")
PROJECT="$("${COMPOSE_BASE[@]}" config --format json | jq -r '.name')"
[ -n "$PROJECT" ] && [ "$PROJECT" != null ] || { echo "cannot discover the observability Compose project" >&2; exit 1; }
# Detect the active metrics profile from the running stack (default: victoriametrics).
PROFILE="$(docker ps -aq --filter "label=com.docker.compose.project=$PROJECT" \
  --format '{{.Label "com.docker.compose.service"}}' | grep -Ex 'victoriametrics|mimir' | head -n1 || true)"
PROFILE="${PROFILE:-victoriametrics}"
COMPOSE=("${COMPOSE_BASE[@]}" --profile "$PROFILE")
```

### 1. Pre-flight and backup

```bash
umask 077
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
UPGRADE_DIR="/var/backups/forest-obs-upgrade-$STAMP"
install -d -m 700 "$UPGRADE_DIR"
# Paste the Shared volume helpers above here.
rsync -a "$STACK_DIR/" "$UPGRADE_DIR/observability-pre-upgrade/"
chmod 600 "$UPGRADE_DIR/observability-pre-upgrade/.env" 2>/dev/null || true
{
  echo "project=$PROJECT"
  "${COMPOSE_BASE[@]}" config --format json | jq -r '.services[].image' | sort -u | while read -r ref; do
    printf '%s ' "$ref"
    docker image inspect --format '{{.Id}} {{join .RepoDigests ","}}' "$ref" 2>/dev/null || echo MISSING
  done
} > "$UPGRADE_DIR/images-pre-upgrade.txt"
chmod 600 "$UPGRADE_DIR/images-pre-upgrade.txt"
# Keep this shell (or its variables/helpers) open: later steps reuse PROJECT, UPGRADE_DIR and
# the shared volume helpers (and BACKUP_FILE / VERIFY_TRACE_ID in the deployment procedure).
```

### 2. Drain telemetry, shut down Tempo 2 and take cold snapshots

```bash
# Quiesce every ingress/query/alert reader before shutting down Tempo: stop the OTLP gateway
# AND Grafana (Grafana-managed alert rules query Tempo), then confirm they are down.
"${COMPOSE[@]}" stop --timeout 60 gateway grafana
if "${COMPOSE[@]}" ps --services --status running | grep -Eq '^(gateway|grafana)$'; then
  echo "gateway/grafana is still running; refusing Tempo shutdown" >&2
  "${COMPOSE[@]}" ps
  exit 1
fi

TEMPO_ADDR="$("${COMPOSE[@]}" port tempo 3200)"

# Capture a trace from already-committed historical blocks (last 24h excluding the last hour);
# the restored snapshot below must still serve this trace. If that window has no trace, pick a
# known committed TraceID from Grafana, export VERIFY_TRACE_ID, and re-run.
HIST_START=$(( $(date +%s) - 86400 ))
HIST_END=$(( $(date +%s) - 3600 ))
if [ -z "${VERIFY_TRACE_ID:-}" ]; then
  trace_search="$(curl -sS --max-time 20 -G "http://${TEMPO_ADDR}/api/search" \
    --data-urlencode 'q={}' --data-urlencode "start=$HIST_START" --data-urlencode "end=$HIST_END" \
    --data-urlencode 'limit=20' || true)"
  VERIFY_TRACE_ID="$(printf '%s' "$trace_search" | jq -r '.traces[0].traceID // empty' 2>/dev/null || true)"
fi
[ -n "$VERIFY_TRACE_ID" ] || { echo "no committed trace in the chosen window; export VERIFY_TRACE_ID first" >&2; exit 1; }

# POST /shutdown flushes in-memory traces AND the WAL to long-term blocks, leaves the ring and
# shuts down the ingester asynchronously. (/flush only flushes in-memory traces to the WAL.)
curl -fsS --max-time 20 -X POST "http://${TEMPO_ADDR}/shutdown" -o /dev/null

# Poll until /status/services reports ingester Terminated and the ingester flush queue/live-traces
# metrics drain to 0. Allow a data-dependent timeout and a settling interval before snapshotting;
# do not assume 10s is enough.
TEMPO_DRAIN_TIMEOUT="${TEMPO_DRAIN_TIMEOUT:-600}"
TEMPO_DRAIN_SETTLE="${TEMPO_DRAIN_SETTLE:-30}"
drain_deadline=$(( $(date +%s) + TEMPO_DRAIN_TIMEOUT ))
while :; do
  services="$(curl -sS --max-time 10 "http://${TEMPO_ADDR}/status/services" 2>/dev/null || true)"
  metrics="$(curl -sS --max-time 10 "http://${TEMPO_ADDR}/metrics" 2>/dev/null || true)"
  flushed="$(awk '/^tempo_ingester_blocks_flushed_total / {print $2}' <<<"$metrics")"
  queue="$(awk '/^tempo_ingester_flush_queue_length / {print $2}' <<<"$metrics")"
  live="$(awk '/^tempo_ingester_live_traces\{/ {print $2}' <<<"$metrics")"
  if grep -Eq '\| ingester[^|]*\|[[:space:]]*Terminated[[:space:]]*\|' <<<"$services" \
     && [ "${queue:-1}" = 0 ] && [ "${live:-1}" = 0 ]; then
    break
  fi
  if (( $(date +%s) >= drain_deadline )); then
    echo "Tempo 2 ingester did not terminate/drain within ${TEMPO_DRAIN_TIMEOUT}s" >&2
    exit 1
  fi
  sleep 2
done
echo "Tempo 2 ingester Terminated; blocks_flushed=${flushed:-?} flush_queue=${queue} live_traces=${live}"
sleep "$TEMPO_DRAIN_SETTLE"

# Stop the rest with an explicit generous timeout: Tempo 2.10.11 query-frontend can hang on stop
# after a recent by-ID query even once ingester/metrics-generator terminated. Do not assume the
# default 10s is enough; never snapshot while any process is still running.
"${COMPOSE[@]}" stop --timeout 180
if "${COMPOSE[@]}" ps --services --status running | grep -q .; then
  echo "services still running after stop --timeout 180:" >&2
  "${COMPOSE[@]}" ps
  # Fallback only after the ingester was verified Terminated and drained:
  # "${COMPOSE[@]}" kill; then recheck ps before snapshotting.
  exit 1
fi

snapshot_volume tempo-data caddy:2.11.9-alpine "$UPGRADE_DIR"
snapshot_volume grafana-data caddy:2.11.9-alpine "$UPGRADE_DIR"
chmod 600 "$UPGRADE_DIR"/*.tar.gz "$UPGRADE_DIR"/*.tar.gz.sha256
(cd "$UPGRADE_DIR" && sha256sum -c ./*.sha256)
stat -c '%a %U %n' "$UPGRADE_DIR"

# Verify the pre-upgrade Tempo snapshot in an isolated disposable volume/container before relying
# on it: checksum, extract, previous image/config on loopback, historical trace readable. Removes
# only its own check resources; never touches the project's tempo-data volume.
verify_tempo_restore "$UPGRADE_DIR" "$UPGRADE_DIR/observability-pre-upgrade/tempo/tempo.yaml" \
  caddy:2.11.9-alpine grafana/tempo:2.10.11 "$VERIFY_TRACE_ID" \
  || { echo "Tempo snapshot verification failed; do not upgrade" >&2; exit 1; }
```

The `/flush` vs `/shutdown` semantics, asynchronous ingester drain, query-frontend stop-hang caveat and timeout guidance
above apply to this standalone stack too; do not rely on the backup until `verify_tempo_restore` serves the committed
historical trace from the isolated copy.

Keep `$UPGRADE_DIR` (mode 700, archive files mode 600) and the `.env` copy off-host/private; preserve the DR
credentials separately if you also use Grafana's own backups.

### 3. Upgrade and verify

Update the files under `$STACK_DIR` to the new release (compose file, `tempo/tempo.yaml`, Grafana provisioning and
dashboards), then pull the new images and recreate:

```bash
"${COMPOSE[@]}" pull tempo grafana
"${COMPOSE[@]}" up -d --wait --wait-timeout 120
"${COMPOSE[@]}" ps
TEMPO_ADDR="$("${COMPOSE[@]}" port tempo 3200)"
GRAFANA_ADDR="$("${COMPOSE[@]}" port grafana 3000)"
curl -fsS --max-time 10 "http://${TEMPO_ADDR}/ready"
curl -fsS --max-time 10 "http://${GRAFANA_ADDR}/api/health"
# Optional end-to-end smoke against this running stack:
FOREST_OTLP_TOKEN="$(sed -n 's/^FOREST_OTLP_TOKEN=//p' "$STACK_DIR/.env")" \
GRAFANA_ADMIN_USER="$(sed -n 's/^GRAFANA_ADMIN_USER=//p' "$STACK_DIR/.env")" \
GRAFANA_ADMIN_PASSWORD="$(sed -n 's/^GRAFANA_ADMIN_PASSWORD=//p' "$STACK_DIR/.env")" \
OTLP_URL="http://$("${COMPOSE[@]}" port gateway 4318)" \
LOKI_URL="http://$("${COMPOSE[@]}" port loki 3100)" \
TEMPO_URL="http://$("${COMPOSE[@]}" port tempo 3200)" \
METRICS_URL="http://$("${COMPOSE[@]}" port gateway 9090)/prometheus" \
GRAFANA_URL="http://$("${COMPOSE[@]}" port grafana 3000)" \
  "$STACK_DIR/smoke-test.sh"
```

### 4. Deterministic rollback

Upstream does not support downgrading Grafana's SQLite database in place, and Tempo 3 has no in-place downgrade path.
Restore the cold pre-upgrade `tempo-data` and `grafana-data` snapshots with the previous config/image instead:

```bash
# 1. Stop the stack and retain the post-upgrade state before replacing anything.
"${COMPOSE[@]}" stop
POST_DIR="/var/backups/forest-obs-post-upgrade-$(date -u +%Y%m%dT%H%M%SZ)"
install -d -m 700 "$POST_DIR"
# Make sure PROJECT and the Shared volume helpers are still set in this shell.
snapshot_volume tempo-data caddy:2.11.9-alpine "$POST_DIR"
snapshot_volume grafana-data caddy:2.11.9-alpine "$POST_DIR"
rsync -a "$STACK_DIR/" "$POST_DIR/observability-post-upgrade/"

# 2. Restore the previous config/env (without changing the shell's working directory).
rsync -a --delete "$UPGRADE_DIR/observability-pre-upgrade/" "$STACK_DIR/"

# 3. Ensure the previous image tags/IDs from images-pre-upgrade.txt exist, pulling previous tags if needed.
"${COMPOSE[@]}" pull tempo grafana
for ref in $("${COMPOSE_BASE[@]}" config --format json | jq -r '.services[].image' | sort -u); do
  docker image inspect "$ref" >/dev/null 2>&1 || {
    echo "missing previous image $ref; restore/pull it from the previous release first" >&2; exit 1
  }
done

# 4. Restore the cold pre-upgrade volumes only (verified snapshots and named project volumes).
restore_volume tempo-data "$UPGRADE_DIR" caddy:2.11.9-alpine
restore_volume grafana-data "$UPGRADE_DIR" caddy:2.11.9-alpine

# 5. Start the previous stack and verify.
"${COMPOSE[@]}" up -d --wait --wait-timeout 120
"${COMPOSE[@]}" ps
TEMPO_ADDR="$("${COMPOSE[@]}" port tempo 3200)"
GRAFANA_ADDR="$("${COMPOSE[@]}" port grafana 3000)"
curl -fsS --max-time 10 "http://${TEMPO_ADDR}/ready"
curl -fsS --max-time 10 "http://${GRAFANA_ADDR}/api/health"
```

Any telemetry or Grafana changes written after the cold snapshot are lost from the restored data; the post-upgrade
state is retained in `$POST_DIR` for recovery. Never delete volumes unrelated to `$PROJECT`; `restore_volume` only
mounts volumes discovered and verified for this project.

## Service notes

### Distribution Registry `2.8.3` -> `3.1.4`

**Configuration.** Forest configures the registry through environment variables, unchanged in Distribution 3:
`REGISTRY_STORAGE_DELETE_ENABLED`, `REGISTRY_HTTP_RELATIVEURLS`, `REGISTRY_LOG_LEVEL`, `REGISTRY_AUTH=token`,
`REGISTRY_AUTH_TOKEN_{REALM,SERVICE,ISSUER,ROOTCERTBUNDLE}` and `REGISTRY_HTTP_DEBUG_ADDR`. Distribution 3 moved the
image's default config path to `/etc/distribution/config.yml`; `forest-ctl registry gc` now passes that path. The
loopback debug listener still serves `/debug/health` on `127.0.0.1:5001`, and the service keeps its hardened read-only
root filesystem and dropped capabilities.

**Storage.** Distribution 3 keeps the `docker/registry/v2` layout, so `registry-data` is reused in place. The smoke
test verifies a digest pushed through 2.8.3 pulls unchanged through 3.1.4, new tags preserve the digest, and
`garbage-collect --delete-untagged --dry-run` accepts `/etc/distribution/config.yml`.

**Scoped token authentication and paired rollback.** The control-plane token server contract is unchanged (operator
credentials get the requested access; scoped credentials are limited to their repositories/sub-repositories and
actions). Distribution 3 resolves the signing certificate in `rootcertbundle` by its **RFC 7638 JWK thumbprint** in
the JWT `kid` header and rejects Distribution 2 libtrust key IDs; Distribution 2.8.3 rejects JWK-thumbprint tokens.
Upgrade or roll back the **control plane and registry together** (`forest-ctl update` does this; never change only the
registry image tag). The rollback procedure above restores the previous control-plane deploy files/image and the cold
`registry-data` archive from the pre-upgrade backup, keeping both sides paired. Docker Engine 29/containerd 2.4 tries
an OAuth `POST` to the realm and falls back to the v2 `GET` token request when the token route returns `405`.

### Tempo `2.10.11` -> `3.1.2`

**Configuration.** Tempo 3 removes the ingester and compactor components and `metrics_generator.traces_storage`. In
monolithic mode (`target: all`, the default here), the live-store, backend scheduler and backend worker run in-process
and no Kafka is needed. `observability/tempo/tempo.yaml` removes the `ingester`, `compactor` and
`metrics_generator.traces_storage` blocks, keeps the OTLP receivers, local `/var/tempo` storage, span-metrics
processor, remote write and scoped overrides, sets `backend_worker.compaction.block_retention` from
`FOREST_TRACES_RETENTION`, and sets explicit loopback gRPC addresses on port `9095`. `forest-ctl update` recreates
services whose mounted config changed, or run `forest-ctl reload-configs` after a manual edit.

**Shutdown, drain and rollback.** Tempo 2.10's `/flush` only flushes in-memory traces to the WAL; the runbook above
quiesces all ingress/queries and Grafana alert reads, calls `POST /shutdown`
(https://grafana.com/docs/tempo/v2.10.x/api_docs/#shutdown) to flush in-memory traces and the WAL to long-term blocks,
confirms `ingester Terminated` via `/status/services` plus zero flush-queue/live-trace metrics, waits a settling interval
and verifies a committed historical trace from the cold snapshot in an isolated disposable copy before relying on it.
Do not assume a 10s stop/drain: a 2.10.11 query-frontend can hang on stop after a recent by-ID query even once the
ingester and metrics-generator terminated, so use the explicit generous stop timeout and confirm nothing remains
running before snapshotting. Tempo 3 reads existing 2.x blocks from `tempo-data` automatically; Tempo 3.1 writes new
blocks as vParquet5 with replication factor 1 (RF1). Upstream's Tempo 2.x -> 3.0 guide documents no in-place downgrade;
do not treat a raw Tempo 3 -> 2.10.11 restart or RF1 compatibility flags as supported rollback. Rollback restores the
verified cold `tempo-data` snapshot with the previous `tempo.yaml` and `grafana/tempo:2.10.11` image. Any traces
ingested after the snapshot are lost from the restored volume.

**Operator note.** Tempo 3.1.2 logs a startup warning about an unowned file entry during WAL replay (the WAL `blocks`
subdirectory in this layout) and, while idle, an upstream `error calling scheduler ... no jobs found` line every
15 seconds plus a Prometheus remote-write WAL-replay error on a fresh volume. They do not affect trace ingest, TraceQL
queries or span-metrics remote write (verified by the smoke test).

### Grafana `13.2.8` -> `13.4.0`

**Provisioning and plugin downloads.** The provisioned datasources (`Metrics`, `Loki`, `Tempo`), the six dashboards in
folder *Forest* and the seven Grafana-managed alert rules load unchanged in Grafana 13.4.0, and all three built-in
datasource health endpoints return `status: OK`. `observability/grafana/provisioning/plugins/forest.yaml` is an explicit
empty plugin-app list inside the read-only provisioning mount so the loader does not report a missing directory. Both
the standalone `observability/compose.yml` stack (and the simulation, which includes it) and the deployment
`deploy/compose.yml` observability profile set `GF_PLUGINS_PREINSTALL_DISABLED=true`,
`GF_PLUGINS_PREINSTALL_AUTO_UPDATE=false` and `GF_ANALYTICS_CHECK_FOR_PLUGIN_UPDATES=false` by default, preventing
plugin app downloads/update checks on an internal network. `FOREST_GRAFANA_PREINSTALL_DISABLED=false` (plus the matching
`FOREST_GRAFANA_PREINSTALL_AUTO_UPDATE` / `FOREST_GRAFANA_PLUGIN_UPDATE_CHECK` settings and `.env.example` defaults)
restores the stock plugin-download behaviour. Alert annotation templates guard missing `$values.A` and `$labels` with
`{{ with ... }}...{{ else }}...{{ end }}`: no-data evaluations render valid summaries (`unknown (no data)`, `unknown
site`, `Queue unknown queue ... has no data`) without `ngalert.state.manager` template errors, while real zero values
still render (`0%`, `0s`, `0`).

**Backup and rollback.** Use the upstream Grafana backup guidance
(https://grafana.com/docs/grafana/latest/administration/back-up-grafana/) which requires shutting down Grafana before
backing up the SQLite database; the runbook above stops the stack before snapshotting `grafana-data`. Do not rely on an
in-place Grafana downgrade after the SQLite migrations have run. The supported rollback path here restores the cold
pre-upgrade `grafana-data` snapshot and previous `grafana/grafana:13.2.8` image/config; post-snapshot Grafana changes
(users, annotations, dashboard edits) are lost from the restored volume and retained only in the post-upgrade archive.

**Unrelated startup logs (recorded verbatim).** On a fresh `grafana-data` volume, Grafana 13.4.0 logs nine warnings at
its stock `warn` level, none of them from provisioning or plugins: one `settings` deprecation notice for the stock
`[security]x_xss_protection` setting, and eight migrator warnings that already-executed migrations were not recorded
in the migration log (`alert_configuration`, `dashboard_public_config` x2, `file`, `file_meta`,
`cloud_migration_snapshot_partition`, `secret_encrypted_value` and `resource_version`). Logs are kept unfiltered;
existing volumes may show a different migration-warning set.

### Valkey `9.1.5-alpine` -> `9.2.2-alpine`

**Persistence and workloads.** The compose command, environment knobs (`FOREST_VALKEY_APPENDONLY`,
`FOREST_VALKEY_APPENDFSYNC`, `FOREST_VALKEY_MAXMEMORY`, `FOREST_VALKEY_MAXMEMORY_POLICY`), password and volume are
unchanged. Tests cover the exact compose setup (AOF everysec + RDB snapshots) plus isolated AOF-only and RDB-only
volumes: 9.1.5 data restores on 9.2.2 after container replacement; Horizon-style queues (lists plus delayed/reserved
sorted sets), cache/session TTLs, rate limits, locks, Lua `EVAL` queue pop and Reverb-style pub/sub work before and
after replacement; data written by 9.2.2 survives another replacement; and rolling back to 9.1.5 on the same volume
still reads data written by 9.2.2. Forest's `forest-ctl backup` excludes `valkey-data`, so the runbook above always
takes a separate cold `valkey-data` snapshot before the upgrade.

**Upgrade / rollback.** `forest-ctl update` recreates the `valkey` container with the new image on the existing
`valkey-data` volume. A separate real-flight in-place 9.1.5 -> 9.2.2 replacement test recovered all Laravel cache,
sessions, delayed and new Horizon jobs and Reverb, but Reverb restarted once. Expect a brief interruption during the
replacement and possible WebSocket disconnects/reconnects (clients should re-subscribe); Horizon delayed/new jobs,
cache and sessions recover. Do not delete or flush the volume. Rollback restores the cold pre-upgrade `valkey-data`
snapshot with the previous `valkey/valkey:9.1.5-alpine` image/config; live writes after the snapshot are lost from the
restored state and retained only in the post-upgrade archive.

## Isolated smoke tests

Run these from the repository root without changing the shell's working directory:

```bash
(cd observability && ./smoke-test.sh --stack all)
deploy/tests/registry-smoke.sh
deploy/tests/valkey-smoke.sh
deploy/tests/observability-smoke-stack.sh
```

`smoke-test.sh --stack` validates its profile argument first, ignores inherited endpoints/tokens/passwords/Compose
overrides and the operator `.env`, generates a unique project and network that do not collide with existing Docker
resources, binds every published port to `127.0.0.1`, uses fresh tokens/passwords, and tears down only the fixture it
started. It waits `SMOKE_ALERT_EVAL_WAIT` seconds (default 65, `0` skips) before checking the unfiltered Grafana logs
for provisioning/plugin warnings and alert template errors. The registry and Valkey smoke tests use unique
names/volumes and clean up on exit; each script skips when the tools/Docker it needs are unavailable.
