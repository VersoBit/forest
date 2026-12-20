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

The snapshot/restore commands require `docker` with Compose, `jq`, `tar`, `sha256sum`, `rsync`, `install`, `stat` and
`find`. The standalone Tempo checks also use `curl`. The smoke tests have additional requirements and defaults:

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
# the shared volume helpers (and BACKUP_FILE in the deployment procedure).
```

### 2. Pause/drain writes and force-flush Tempo 2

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

# Force Tempo 2's in-memory traces into backend storage and verify the flush before stopping it.
# Run while recent traces exist; follow the output while flush_queue_length/live_traces settle.
if forest-ctl compose config --services | grep -qx tempo; then
  tempo_metrics() { forest-ctl compose exec -T gateway wget -q -O - -T 10 http://tempo:3200/metrics; }
  before="$(tempo_metrics | awk '/^tempo_ingester_blocks_flushed_total / {print $2}')"
  forest-ctl compose exec -T gateway wget -q -O /dev/null -T 10 --post-data '' http://tempo:3200/flush
  for _ in $(seq 1 60); do
    m="$(tempo_metrics)"
    after="$(awk '/^tempo_ingester_blocks_flushed_total / {print $2}' <<<"$m")"
    queue="$(awk '/^tempo_ingester_flush_queue_length / {print $2}' <<<"$m")"
    live="$(awk '/^tempo_ingester_live_traces\{/ {print $2}' <<<"$m")"
    if [ "${after:-0}" -gt "${before:-0}" ] && [ "${queue:-0}" = 0 ] && [ "${live:-0}" = 0 ]; then break; fi
    sleep 2
  done
  echo "Tempo 2 flush: blocks_flushed ${before:-?} -> ${after:-?}, flush_queue=${queue:-?}, live_traces=${live:-?}"
  [ "${after:-0}" -gt "${before:-0}" ] && [ "${queue:-0}" = 0 ] && [ "${live:-0}" = 0 ]
fi
```

The `POST /flush` returns `204`; the Tempo 2 ingester exposes `tempo_ingester_blocks_flushed_total` (must increase),
`tempo_ingester_flush_queue_length` (must reach 0) and `tempo_ingester_live_traces` (must reach 0). If no increment
appears, there were no live traces to flush; keep or ingest a trace and re-run the check before taking the snapshot.

### 3. Cold backups and snapshots

```bash
# Stop every remaining service (including Valkey, Postgres, gateway, Tempo and Grafana) before archiving.
forest-ctl compose stop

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
# the shared volume helpers (and BACKUP_FILE in the deployment procedure).
```

### 2. Drain telemetry, flush Tempo 2 and take cold snapshots

```bash
# Stop the OTLP ingress gateway so no new telemetry reaches the backends.
"${COMPOSE[@]}" stop gateway
# Tempo is still running; force its ingester to flush traces to storage and verify the flush.
TEMPO_ADDR="$("${COMPOSE[@]}" port tempo 3200)"
tempo_metrics() { curl -fsS --max-time 10 "http://${TEMPO_ADDR}/metrics"; }
before="$(tempo_metrics | awk '/^tempo_ingester_blocks_flushed_total / {print $2}')"
curl -fsS --max-time 10 -X POST "http://${TEMPO_ADDR}/flush" -o /dev/null
for _ in $(seq 1 60); do
  m="$(tempo_metrics)"
  after="$(awk '/^tempo_ingester_blocks_flushed_total / {print $2}' <<<"$m")"
  queue="$(awk '/^tempo_ingester_flush_queue_length / {print $2}' <<<"$m")"
  live="$(awk '/^tempo_ingester_live_traces\{/ {print $2}' <<<"$m")"
  if [ "${after:-0}" -gt "${before:-0}" ] && [ "${queue:-0}" = 0 ] && [ "${live:-0}" = 0 ]; then break; fi
  sleep 2
done
echo "Tempo 2 flush: blocks_flushed ${before:-?} -> ${after:-?}, flush_queue=${queue:-?}, live_traces=${live:-?}"
[ "${after:-0}" -gt "${before:-0}" ] && [ "${queue:-0}" = 0 ] && [ "${live:-0}" = 0 ]

# Stop the rest of the stack before cold volume snapshots (Grafana SQLite must be stopped, per upstream guidance).
"${COMPOSE[@]}" stop
snapshot_volume tempo-data caddy:2.11.9-alpine "$UPGRADE_DIR"
snapshot_volume grafana-data caddy:2.11.9-alpine "$UPGRADE_DIR"
chmod 600 "$UPGRADE_DIR"/*.tar.gz "$UPGRADE_DIR"/*.tar.gz.sha256
(cd "$UPGRADE_DIR" && sha256sum -c ./*.sha256)
stat -c '%a %U %n' "$UPGRADE_DIR"
```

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

**Data and rollback.** Tempo 3 reads existing 2.x blocks from `tempo-data` automatically; Tempo 3.1 writes new blocks as
vParquet5 with replication factor 1 (RF1). Upstream's Tempo 2.x -> 3.0 guide documents no in-place downgrade; do not
treat a raw Tempo 3 -> 2.10.11 restart or RF1 compatibility flags as supported rollback. Before taking the cold
snapshot, use the `/flush` endpoint and metrics verification above so in-memory Tempo 2 traces are included in the
`tempo-data` snapshot; rollback restores that cold volume with the previous `tempo.yaml` and `grafana/tempo:2.10.11`
image. Any traces ingested after the snapshot are lost from the restored volume.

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
`valkey-data` volume; Horizon, Reverb, cache and session clients reconnect automatically (a brief pause during
replacement is expected). Do not delete or flush the volume. Rollback restores the cold pre-upgrade `valkey-data`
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
