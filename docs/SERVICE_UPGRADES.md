# Control-plane service upgrades

This release moves four third-party images used by the control-plane stack and the standalone observability stack:

| Service | Previous | Upgraded | Volume key |
|---|---|---|---|
| Distribution Registry | `registry:2.8.3` | `registry:3.1.5` | `registry-data` |
| Tempo | `grafana/tempo:2.10.11` | `grafana/tempo:3.1.2` | `tempo-data` |
| Grafana | `grafana/grafana:13.2.8` | `grafana/grafana:13.4.1` | `grafana-data` |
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

For the four-service migration below, do not run the **old installed** `/usr/local/bin/forest-ctl update` alone or the
panel's one-click Update: the old installed CLI cannot pass `--no-auto-rollback` and does not recognize the upgraded
volume transitions, so on a health failure it starts the previous stack against the already-upgraded Tempo/Grafana
volumes. Section 4 instead invokes the **verified target release's (upgraded)** `deploy/forest-ctl` with
`--no-auto-rollback`: on failed health after the new images start, that mode attempts to quiesce the upgraded stack
without starting any older services, preserves the upgraded bundle, `.prev` tree, logs/backup/volumes and prints
cold-rollback instructions, then returns nonzero. If stopping/quiescing itself fails, the mode warns and the operator
must investigate and verify the upgraded stack is stopped before any recovery step.

The upgraded CLI also compares `deploy.prev/compose.yml` and `deploy/compose.yml` after installing the target bundle:
it reads the shipped bundle's standalone literal `image:` values (optional quotes, trailing comments, CRLF endings and
`@sha256` digests; not general YAML) once from each file. For a Distribution Registry `2.` → `3.` or Grafana Tempo
`2.` → `3.` image transition it automatically enables the quiesce-only mode even when `--no-auto-rollback` was omitted
and warns that hot rollback into upgraded volumes is unsafe, referring to this document. If either compose file cannot
be inspected, the update aborts before pulling or starting any service and restores the previous bundle/version. That
automatic guard is a safety net for those two image boundaries and does not replace the explicit flag and cold procedure
for the full four-service migration. Ordinary updates that do not cross those two boundaries keep the default
automatic-rollback behavior; old installed CLIs do not recognize the flag or the automatic transition check.

A cold snapshot restore is likewise a point-in-time rollback: every write after the snapshot is lost from the restored
data, including database rows, app storage, Valkey queues/cache/sessions, Tempo traces, Grafana users/annotations and
registry pushes. Before overwriting any volume during a rollback, archive its current contents into a separate
post-upgrade directory. Keep the original pre-upgrade snapshots and post-upgrade archives for recovery; never delete
volumes or unrelated project resources.

## Tools and verification prerequisites

Run both procedures as root on the host (`sudo -i`): the deployment CLI expects `/opt/forest`, and the standalone
section runs from the repository checkout at `$PWD` and writes protected backups under `/var/backups`.

The snapshot/restore and Tempo verification commands require `docker` with Compose, `jq`, `tar`, `sha256sum`, `rsync`,
`install`, `stat`, `find`, `curl`, `python3` and `openssl` 3 (for release signature verification). Run each procedure's
blocks in the same root shell; the setup block enables `set -euo pipefail` (resumed shells re-enable it), and any failed
command/status check must stop the procedure before proceeding. The smoke tests have additional requirements and defaults:

- `observability/smoke-test.sh --stack ...` needs `docker compose`, `python3` (standard library), `curl` and `od`.
  `--stack` waits `SMOKE_ALERT_EVAL_WAIT` seconds (default 65) per backend before checking alerting logs; allow several
  minutes for `--stack all`.
- `deploy/tests/registry-smoke.sh` needs Docker, `curl`, `openssl` and `python3`.
- `deploy/tests/valkey-smoke.sh` needs Docker and `timeout` (coreutils).
- `deploy/tests/observability-smoke-stack.sh` stubs `docker` and needs no Docker daemon.

## Shared volume helpers

Define these in the same shell after setting `$PROJECT` and the destination directory. `volume_key` discovers the
actual Docker volume from Compose labels and rejects missing or ambiguous matches; `snapshot_volume` verifies the source
exists and has no running users before mounting it; `restore_volume` verifies archives/checksums and that the target
volume has no running users before overwriting; every archive is checksummed.

```bash
volume_key() { # KEY
  local key="$1" out line name
  local -a names=()
  if ! out="$(docker volume ls --filter "label=com.docker.compose.project=$PROJECT" \
       --filter "label=com.docker.compose.volume=$key" --format '{{.Name}}')"; then
    echo "docker volume ls failed for $key" >&2; return 1
  fi
  while IFS= read -r line; do [ -n "$line" ] && names+=("$line"); done <<<"$out"
  [ "${#names[@]}" -eq 1 ] || {
    echo "expected exactly one Docker volume '$key' in project $PROJECT, found ${#names[@]}: ${out:-<none>}" >&2
    return 1
  }
  name="${names[0]}"
  docker volume inspect "$name" >/dev/null 2>&1 || { echo "Docker volume $name does not exist" >&2; return 1; }
  printf '%s' "$name"
}

volume_users() { # VOLUME -> running container names
  local out
  if ! out="$(docker ps --filter "volume=$1" --format '{{.Names}}')"; then
    echo "could not check running users of volume $1" >&2; return 1
  fi
  printf '%s' "$out"
}

verify_snapshot() { # KEY SRC_DIR
  local key="$1" src="$2" out
  [ -s "$src/$key.tar.gz" ] || { echo "missing snapshot $src/$key.tar.gz" >&2; return 1; }
  [ -f "$src/$key.tar.gz.sha256" ] || { echo "missing checksum $src/$key.tar.gz.sha256" >&2; return 1; }
  if ! out="$(cd "$src" && sha256sum -c "$key.tar.gz.sha256" 2>&1)"; then
    printf '%s\n' "$out" >&2
    echo "checksum verification failed for $src/$key.tar.gz" >&2; return 1
  fi
  tar -tzf "$src/$key.tar.gz" >/dev/null || { echo "unreadable snapshot $src/$key.tar.gz" >&2; return 1; }
}

write_state() { # FILE KEY=VALUE...
  local file="$1" tmp kv; shift
  tmp="$(mktemp "${file}.XXXXXX")"
  { for kv in "$@"; do printf '%s=%q\n' "${kv%%=*}" "${kv#*=}"; done; } > "$tmp"
  chmod 600 "$tmp"; mv "$tmp" "$file"
}

save_standalone_state() { # mode-600 state for resuming after a stopped/failed standalone stack
  write_state "${STATE_FILE:?}" \
    "STATE_FILE=$STATE_FILE" "PROJECT=${PROJECT:?}" "STACK_DIR=${STACK_DIR:?}" \
    "UPGRADE_DIR=${UPGRADE_DIR:-}" "PROFILE=${PROFILE:-}" "VERIFY_TRACE_ID=${VERIFY_TRACE_ID:-}" \
    "POST_DIR=${POST_DIR:-}" "SERVICES=${SERVICES:-}"
}

verify_recorded_images() { # INVENTORY [CONFIG_JSON]: exact refs/IDs, no MISSING/duplicates, no pull
  local inv="$1" json="${2:-}" inv_refs refs ref id cur meta='^(project|profile|previous_version)='
  [ -s "$inv" ] || { echo "missing image inventory $inv" >&2; return 1; }
  if ! awk -v meta="$meta" '$1 !~ meta { if (NF < 2 || $2 == "MISSING" || seen[$1]++) bad=1 } END { exit bad }' "$inv"; then
    echo "image inventory $inv has missing/ambiguous/MISSING entries" >&2; return 1
  fi
  if ! inv_refs="$(awk -v meta="$meta" '$1 !~ meta && NF >= 2 {print $1}' "$inv" | sort -u)"; then
    echo "could not read image inventory $inv" >&2; return 1
  fi
  [ -n "$inv_refs" ] || { echo "image inventory $inv has no images" >&2; return 1; }
  if [ -n "$json" ]; then
    if ! refs="$(printf '%s' "$json" | jq -r '.services[].image' | sort -u)"; then
      echo "could not list compose images" >&2; return 1
    fi
    [ -n "$refs" ] && [ "$refs" = "$inv_refs" ] \
      || { echo "compose image refs do not match recorded inventory $inv" >&2; return 1; }
  fi
  while IFS= read -r ref; do
    [ -n "$ref" ] || continue
    id="$(awk -v ref="$ref" -v meta="$meta" '$1 == ref && $1 !~ meta {print $2}' "$inv")"
    if ! cur="$(docker image inspect --format '{{.Id}}' "$ref" 2>/dev/null)"; then
      echo "missing local image $ref (recorded $id)" >&2; return 1
    fi
    [ "$cur" = "$id" ] || { echo "image $ref ID $cur does not match recorded $id" >&2; return 1; }
  done <<<"$inv_refs"
}

snapshot_volume() { # KEY IMAGE DEST_DIR
  local key="$1" image="$2" dest="$3" vol out users
  umask 077
  vol="$(volume_key "$key")" || return 1
  if ! users="$(volume_users "$vol")"; then return 1; fi
  [ -z "$users" ] || { echo "volume $vol is still used by running containers: $users" >&2; return 1; }
  install -d -m 700 "$dest"
  out="$dest/$key.tar.gz"
  if ! docker run --rm -v "$vol:/data:ro" "$image" tar -C /data -czf - . > "$out"; then
    rm -f "$out"; echo "snapshot failed for $key ($vol)" >&2; return 1
  fi
  chmod 600 "$out"
  (cd "$dest" && sha256sum "$key.tar.gz" > "$key.tar.gz.sha256")
  chmod 600 "$out.sha256"
  verify_snapshot "$key" "$dest" >/dev/null || return 1
  printf '%s\n' "$out"
}

restore_volume() { # KEY SRC_DIR IMAGE
  local key="$1" src="$2" image="$3" vol users
  verify_snapshot "$key" "$src" || return 1
  vol="$(volume_key "$key")" || return 1
  if ! users="$(volume_users "$vol")"; then return 1; fi
  [ -z "$users" ] || { echo "refusing to overwrite volume $vol while used by running containers: $users" >&2; return 1; }
  docker run --rm -i -v "$vol:/data" "$image" sh -c 'find /data -mindepth 1 -delete && tar -C /data -xzf -' < "$src/$key.tar.gz"
}

verify_tempo_restore() { # SNAP_DIR CONFIG UTIL_IMAGE PREVIOUS_IMAGE TRACE_ID
  local snap_dir="$1" config="$2" util="$3" image="$4" trace="$5"
  local stamp="$$-$(date +%s)-$RANDOM" vol container port cfg trace_json rc=0
  vol="forest-tempo-restore-check-$stamp"
  container="forest-tempo-restore-check-$stamp"
  cfg="$(mktemp "${TMPDIR:-/tmp}/forest-tempo-config.XXXXXX.yaml")"
  chmod 644 "$cfg"
  port="$(python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1]); s.close()')"
  if ! verify_snapshot tempo-data "$snap_dir" >/dev/null || ! cp "$config" "$cfg"; then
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
set -euo pipefail
umask 077
STAMP="$(date -u +%Y%m%dT%H%M%SZ)-$(od -An -N4 -tx1 /dev/urandom | tr -d ' \n')"
UPGRADE_DIR="/var/backups/forest-upgrade-$STAMP"
STATE_FILE="/var/backups/forest-upgrade-state"
install -d -m 700 "$UPGRADE_DIR"
PREVIOUS_VERSION="$(forest-ctl version)"
if ! CONFIG_JSON="$(forest-ctl compose config --format json)"; then echo "compose config failed" >&2; exit 1; fi
if ! SERVICES="$(forest-ctl compose config --services)"; then echo "compose services failed" >&2; exit 1; fi
PROJECT="$(printf '%s' "$CONFIG_JSON" | jq -r '.name')" || { echo "cannot parse compose config" >&2; exit 1; }
[ -n "$PROJECT" ] && [ "$PROJECT" != null ] || { echo "cannot discover Compose project" >&2; exit 1; }
# Paste the Shared volume helpers above here.

save_state() { # exact paths/state for a failed update or a new shell; contains no secrets
  local tmp
  tmp="$(mktemp "${STATE_FILE}.XXXXXX")"
  {
    printf 'STATE_FILE=%q\nPROJECT=%q\nUPGRADE_DIR=%q\nPREVIOUS_VERSION=%q\n' \
      "${STATE_FILE:-}" "${PROJECT:-}" "${UPGRADE_DIR:-}" "${PREVIOUS_VERSION:-}"
    printf 'BACKUP_FILE=%q\nVERIFY_TRACE_ID=%q\nPOST_DIR=%q\nPOST_BACKUP_FILE=%q\nSERVICES=%q\n' \
      "${BACKUP_FILE:-}" "${VERIFY_TRACE_ID:-}" "${POST_DIR:-}" "${POST_BACKUP_FILE:-}" "${SERVICES:-}"
  } > "$tmp"
  chmod 600 "$tmp"
  mv "$tmp" "$STATE_FILE"
}
save_state

verify_backup_file() { # FILE with sibling FILE.sha256
  local file="$1" dir base out
  [ -s "$file" ] || { echo "missing/empty backup $file" >&2; return 1; }
  [ -f "$file.sha256" ] || { echo "missing checksum $file.sha256" >&2; return 1; }
  dir="$(dirname "$file")"; base="$(basename "$file")"
  if ! out="$(cd "$dir" && sha256sum -c "$base.sha256" 2>&1)"; then
    printf '%s\n' "$out" >&2
    echo "backup checksum failed: $file" >&2; return 1
  fi
  case "$base" in
    *.tar) tar -tf "$file" >/dev/null || { echo "damaged backup archive $file" >&2; return 1; } ;;
    *.tar.gz) tar -tzf "$file" >/dev/null || { echo "damaged backup archive $file" >&2; return 1; } ;;
  esac
}

preserve_forest_backup() { # LABEL DEST_DIR -> printed preserved copy path
  local label="$1" dest="$2" list line src file name
  local -a matches=()
  if ! list="$(find /opt/forest/backups -maxdepth 1 -type f \
       \( -name "forest-backup-*-${label}.fdr" -o -name "forest-backup-*-${label}.tar" -o -name "forest-backup-*-${label}.tar.gz" \) | sort)"; then
    echo "could not search /opt/forest/backups for label $label" >&2; return 1
  fi
  while IFS= read -r line; do [ -n "$line" ] && matches+=("$line"); done <<<"$list"
  [ "${#matches[@]}" -eq 1 ] || {
    echo "expected exactly one Forest backup labeled $label, found ${#matches[@]}" >&2; return 1
  }
  src="${matches[0]}"
  if ! [[ "$(basename "$src")" =~ ^forest-backup-[0-9]{8}T[0-9]{6}Z-${label}\.(fdr|tar|tar\.gz)$ ]]; then
    echo "Forest backup filename does not exactly match timestamp+label $label: $src" >&2; return 1
  fi
  [ -s "$src" ] || { echo "empty Forest backup $src" >&2; return 1; }
  [ "$(stat -c %a "$src")" = 600 ] || { echo "unexpected permissions on $src" >&2; return 1; }
  case "$src" in
    *.fdr) name="forest-backup-$label.fdr" ;;
    *.tar) name="forest-backup-$label.tar" ;;
    *.tar.gz) name="forest-backup-$label.tar.gz" ;;
    *) echo "unexpected Forest backup extension: $src" >&2; return 1 ;;
  esac
  install -d -m 700 "$dest"
  file="$dest/$name"
  [ ! -e "$file" ] || { echo "refusing to overwrite preserved backup $file" >&2; return 1; }
  cp -- "$src" "$file"
  chmod 600 "$file"
  (cd "$dest" && sha256sum "$name" > "$name.sha256")
  chmod 600 "$file.sha256"
  verify_backup_file "$file" || return 1
  printf '%s' "$file"
}

rsync -a /opt/forest/deploy/ "$UPGRADE_DIR/deploy-pre-upgrade/"
rsync -a /opt/forest/observability/ "$UPGRADE_DIR/observability-pre-upgrade/"
install -m 600 /opt/forest/.env "$UPGRADE_DIR/env-pre-upgrade"
if [ -f /opt/forest/custom.env ]; then install -m 600 /opt/forest/custom.env "$UPGRADE_DIR/custom.env-pre-upgrade"; fi
if ! image_refs="$(printf '%s' "$CONFIG_JSON" | jq -r '.services[].image' | sort -u)"; then
  echo "could not list service images" >&2; exit 1
fi
{
  echo "previous_version=$PREVIOUS_VERSION"
  echo "project=$PROJECT"
  while IFS= read -r ref; do
    [ -n "$ref" ] || continue
    printf '%s ' "$ref"
    docker image inspect --format '{{.Id}} {{join .RepoDigests ","}}' "$ref" 2>/dev/null || echo MISSING
  done <<<"$image_refs"
} > "$UPGRADE_DIR/images-pre-upgrade.txt"
chmod 600 "$UPGRADE_DIR/images-pre-upgrade.txt"
verify_recorded_images "$UPGRADE_DIR/images-pre-upgrade.txt" "$CONFIG_JSON" \
  || { echo "pre-upgrade image inventory missing/mismatched; refusing update" >&2; exit 1; }
```

If the shell exits or `forest-ctl update` fails, re-open a root shell, re-paste the Shared volume helpers and the
deployment helpers above, then restore the exact recorded paths instead of guessing:

```bash
set -euo pipefail
[ -f /var/backups/forest-upgrade-state ] || { echo "no forest-upgrade-state; inspect /var/backups/forest-upgrade-*" >&2; exit 1; }
. /var/backups/forest-upgrade-state
[ -n "${PROJECT:-}" ] && [ -d "${UPGRADE_DIR:-}" ] && [ -s "${BACKUP_FILE:-}" ] \
  || { echo "upgrade state incomplete; inspect /var/backups/forest-upgrade-*" >&2; exit 1; }
echo "resumed PROJECT=$PROJECT UPGRADE_DIR=$UPGRADE_DIR BACKUP_FILE=$BACKUP_FILE"
```

### 2. Pause/drain writes, shut down Tempo 2 and verify committed traces

Quiesce **external** activity first: pause CI deploy hooks, scheduled builds and new deployments; tell operators not to
start jobs/deployments or query Grafana/Tempo; and stop external OTLP senders where possible. Keep the edge, panel and
registry available while in-flight builds finish, because builders still need panel tokens, registry pushes and
reporting through the edge. Only after `forest:registry-idle` reports success should the edge and writers be stopped.

```bash
# 1. External quiescence only (see above): leave edge/panel/registry up for in-flight builds.
# Wait until no image build is queued or running. registry-idle exits 0 when idle, 1 when active;
# an execution error (anything else, or an unexpected message) must abort instead of stopping edge.
while :; do
  rc=0
  out="$(forest-ctl artisan forest:registry-idle 2>&1)" || rc=$?
  printf '%s\n' "$out"
  case "$rc" in
    0) break ;;
    1) if grep -q 'image build(s) queued or running' <<<"$out"; then
         echo "waiting for queued/running builds to finish..."
         sleep 10
         continue
       fi ;;
  esac
  echo "registry-idle status check failed (exit $rc); not stopping edge/builders" >&2
  exit 1
done

# 2. Builds are idle: stop ingress, builders/agents, drain Horizon, then scheduler/Reverb/panel.
forest-ctl compose stop edge
forest-ctl compose stop builder agent-api
forest-ctl compose stop horizon
forest-ctl compose stop scheduler reverb control-plane

if grep -qx tempo <<<"$SERVICES"; then
  # Quiesce every Tempo query client and alert reader: Grafana evaluates managed alerts.
  # Edge/panel/agents/builders/queues above are stopped already. The gateway stays up only as
  # a local exec HTTP helper: it has no published host port in the deployment profile.
  if grep -qx grafana <<<"$SERVICES"; then
    forest-ctl compose stop --timeout 60 grafana
  fi
  if ! running="$(forest-ctl compose ps --services --status running)"; then
    echo "could not query running services; refusing Tempo shutdown" >&2; exit 1
  fi
  if grep -Eq '^(edge|builder|agent-api|control-plane|horizon|scheduler|reverb|grafana)$' <<<"$running"; then
    echo "a Tempo writer/query/alert client is still running; refusing shutdown" >&2
    printf '%s\n' "$running" >&2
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
  save_state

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
  services="$(tempo_http /status/services || true)"
  metrics="$(tempo_http /metrics || true)"
  queue="$(awk '/^tempo_ingester_flush_queue_length / {print $2}' <<<"$metrics")"
  live="$(awk '/^tempo_ingester_live_traces\{/ {print $2}' <<<"$metrics")"
  grep -Eq '\| ingester[^|]*\|[[:space:]]*Terminated[[:space:]]*\|' <<<"$services" \
    && [ "${queue:-1}" = 0 ] && [ "${live:-1}" = 0 ] \
    || { echo "Tempo 2 ingester did not remain Terminated/drained after settle" >&2; exit 1; }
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
if ! running="$(forest-ctl compose ps --services --status running)"; then
  echo "could not query running services; refusing to archive" >&2; exit 1
fi
if [ -n "$running" ]; then
  echo "services still running after stop --timeout 180:" >&2
  printf '%s\n' "$running" >&2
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
# caddy-data, edge-pki, .env/custom.env and registry-data (--include-registry). Use a unique
# label, then immediately preserve an exact copy outside /opt/forest/backups (which rotates).
PRE_LABEL="pre-upgrade-$STAMP"
forest-ctl backup --include-registry --label "$PRE_LABEL"
BACKUP_FILE="$(preserve_forest_backup "$PRE_LABEL" "$UPGRADE_DIR")" \
  || { echo "could not preserve labeled pre-upgrade backup" >&2; exit 1; }
save_state

# Stop the helper Postgres again and confirm the whole stack is cold before volume snapshots.
forest-ctl compose stop --timeout 60 postgres
if ! running="$(forest-ctl compose ps --services --status running)"; then
  echo "could not query running services; refusing to snapshot" >&2; exit 1
fi
if [ -n "$running" ]; then
  echo "services still running before cold snapshots:" >&2
  printf '%s\n' "$running" >&2
  exit 1
fi

# Valkey is excluded from forest-ctl backup: take a cold snapshot separately (snapshot_volume
# also refuses a volume with running container users).
snapshot_volume valkey-data postgres:17.12 "$UPGRADE_DIR"
if grep -qx tempo <<<"$SERVICES"; then
  snapshot_volume tempo-data postgres:17.12 "$UPGRADE_DIR"
fi
if grep -qx grafana <<<"$SERVICES"; then
  snapshot_volume grafana-data postgres:17.12 "$UPGRADE_DIR"
fi

chmod 600 "$UPGRADE_DIR"/*.tar.gz "$UPGRADE_DIR"/*.tar.gz.sha256
verify_snapshot valkey-data "$UPGRADE_DIR"
if grep -qx tempo <<<"$SERVICES"; then verify_snapshot tempo-data "$UPGRADE_DIR"; fi
if grep -qx grafana <<<"$SERVICES"; then verify_snapshot grafana-data "$UPGRADE_DIR"; fi
verify_backup_file "$BACKUP_FILE"
stat -c '%a %U %n' "$UPGRADE_DIR" "$BACKUP_FILE"

# Verify the pre-upgrade Tempo snapshot in an isolated disposable volume/container before relying
# on it: checksum, extract, start grafana/tempo:2.10.11 on a loopback port with the backed-up
# tempo.yaml, and confirm the committed historical trace is served. Removes only its own check
# resources; never touches the project's tempo-data volume.
if grep -qx tempo <<<"$SERVICES"; then
  verify_tempo_restore "$UPGRADE_DIR" "$UPGRADE_DIR/observability-pre-upgrade/tempo/tempo.yaml" \
    postgres:17.12 grafana/tempo:2.10.11 "$VERIFY_TRACE_ID" \
    || { echo "Tempo snapshot verification failed; do not upgrade" >&2; exit 1; }
fi
```

`forest-ctl` rotates `/opt/forest/backups` during `backup` (including the automatic update and post-upgrade backups);
even `FOREST_BACKUP_KEEP=1` can delete the cold archive during the next backup. The verified copies under
`$UPGRADE_DIR`/`$POST_DIR` are the restore points; never select a backup from `/opt/forest/backups` by mtime. Postgres/Valkey: all application clients
were stopped; `forest-ctl backup` starts only Postgres for `pg_dump`, then it is stopped and checked again. Cold snapshots
and restores refuse any named volume with running container users. Keep `$UPGRADE_DIR` (directory mode 700; archive,
checksum and secret files mode 600) and copy it off-host with your normal backup transport; keep the DR passphrase
separate. Do not put snapshots inside a Docker volume.

### 4. Upgrade with the verified target CLI and no automatic rollback

Do not use the panel's one-click Update (host-run starts the installed **old** `forest-ctl update --version` without
the flag) or the **old installed** `/usr/local/bin/forest-ctl update` path for this migration: the old installed CLI
cannot pass `--no-auto-rollback` and does not detect upgraded volumes, so it falls back to automatic in-place rollback.
Instead run the **verified target release's (upgraded)** `deploy/forest-ctl` from a separate directory, with
operator-supplied `TARGET_REPO`, `TARGET_VERSION` (exact tag from the release notes), and a separately trusted local
release public key in `FOREST_TRUSTED_RELEASE_PUBKEY` (readable, nonempty, independently verified from the release trust
setup; never downloaded from the tag being executed). The upgraded CLI supports `--no-auto-rollback` and also
auto-enables quiesce-only behavior for Registry `2.` → `3.` and Tempo `2.` → `3.` image transitions with a warning to
this document, but keep the explicit flag below for the full four-service migration. This flow also requires
`/opt/forest/.env` not to set `FOREST_DEPLOY_SOURCE`; if it is set, clear it (or use a separately verified target
checkout and its `deploy/forest-ctl`). Do not copy the target script over `/usr/local/bin/forest-ctl` first; keep it in
its separate `TARGET_DIR`.

```bash
set -euo pipefail
: "${TARGET_VERSION:?set TARGET_VERSION to the exact verified target release tag (vX.Y.Z) from the release notes}"
: "${TARGET_REPO:?set TARGET_REPO to the intended Forest release repository (owner/repo)}"
: "${FOREST_TRUSTED_RELEASE_PUBKEY:?set FOREST_TRUSTED_RELEASE_PUBKEY to a separately trusted local release public key file}"
: "${PROJECT:?run steps 1-3 in this shell first}"
umask 077
[[ "$TARGET_REPO" =~ ^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$ ]] \
  || { echo "TARGET_REPO must be owner/repo" >&2; exit 1; }
[[ "$TARGET_VERSION" =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ ]] \
  || { echo "TARGET_VERSION must be an exact vX.Y.Z release tag" >&2; exit 1; }

# The signature must be checked with OpenSSL 3 and a separately supplied, trusted key file.
command -v openssl >/dev/null 2>&1 || { echo "openssl 3 is required" >&2; exit 1; }
OPENSSL_VERSION="$(openssl version 2>/dev/null)" \
  || { echo "could not determine openssl version" >&2; exit 1; }
case "$OPENSSL_VERSION" in
  OpenSSL\ 3.*) ;;
  *) echo "OpenSSL 3 is required for release signature verification (got: $OPENSSL_VERSION)" >&2; exit 1 ;;
esac
[ -f "$FOREST_TRUSTED_RELEASE_PUBKEY" ] && [ -r "$FOREST_TRUSTED_RELEASE_PUBKEY" ] \
  && [ -s "$FOREST_TRUSTED_RELEASE_PUBKEY" ] \
  || { echo "FOREST_TRUSTED_RELEASE_PUBKEY is unavailable/unreadable/empty" >&2; exit 1; }
if grep -Eqi 'populate with|placeholder' "$FOREST_TRUSTED_RELEASE_PUBKEY"; then
  echo "FOREST_TRUSTED_RELEASE_PUBKEY looks like a placeholder, not a release public key" >&2
  exit 1
fi
openssl pkey -pubin -in "$FOREST_TRUSTED_RELEASE_PUBKEY" -noout >/dev/null 2>&1 \
  || { echo "FOREST_TRUSTED_RELEASE_PUBKEY is not a valid public key" >&2; exit 1; }

# Verify the effective installed repository matches the operator's intended release source before fetching anything.
if ! ENV_REPO="$(awk -F= '$1=="FOREST_REPO" {v=substr($0,index($0,"=")+1)} END {print v}' /opt/forest/.env)"; then
  echo "could not read FOREST_REPO from /opt/forest/.env" >&2; exit 1
fi
ENV_REPO="${ENV_REPO%\"}"; ENV_REPO="${ENV_REPO#\"}"
if [ -n "$ENV_REPO" ]; then
  EFFECTIVE_REPO="$ENV_REPO"
else
  if ! INSTALLED_REPO_DEFAULT="$(awk -F'"' '/^FOREST_REPO_DEFAULT="/ {n++; v=$2} END {if (n==1) print v}' \
       /opt/forest/deploy/forest-ctl)"; then
    echo "could not read installed forest-ctl repository default" >&2; exit 1
  fi
  [ -n "$INSTALLED_REPO_DEFAULT" ] \
    || { echo "installed forest-ctl has no unambiguous FOREST_REPO_DEFAULT" >&2; exit 1; }
  EFFECTIVE_REPO="$INSTALLED_REPO_DEFAULT"
fi
[ "$EFFECTIVE_REPO" = "$TARGET_REPO" ] \
  || { echo "effective Forest repository $EFFECTIVE_REPO does not match intended TARGET_REPO $TARGET_REPO" >&2; exit 1; }
if grep -qE '^[[:space:]]*(export[[:space:]]+)?FOREST_DEPLOY_SOURCE=.+' /opt/forest/.env; then
  echo "FOREST_DEPLOY_SOURCE is set in /opt/forest/.env; clear it or use a verified $TARGET_VERSION checkout" >&2
  exit 1
fi

TARGET_DIR="$(mktemp -d /var/tmp/forest-target.XXXXXX)"
TARGET_BASE="https://github.com/${TARGET_REPO}/releases/download/${TARGET_VERSION}"
curl -fsSL -o "$TARGET_DIR/forest-deploy.tar.gz" "$TARGET_BASE/forest-deploy.tar.gz"
curl -fsSL -o "$TARGET_DIR/SHA256SUMS" "$TARGET_BASE/SHA256SUMS"
curl -fsSL -o "$TARGET_DIR/SHA256SUMS.sig" "$TARGET_BASE/SHA256SUMS.sig"
openssl pkeyutl -verify -rawin -pubin -inkey "$FOREST_TRUSTED_RELEASE_PUBKEY" \
  -in "$TARGET_DIR/SHA256SUMS" -sigfile "$TARGET_DIR/SHA256SUMS.sig" \
  || { echo "SHA256SUMS signature verification failed with FOREST_TRUSTED_RELEASE_PUBKEY" >&2; exit 1; }
want="$(awk '$2 == "forest-deploy.tar.gz" { print $1 }' "$TARGET_DIR/SHA256SUMS")"
case "$want" in ''|*[!0-9a-f]*) echo "SHA256SUMS has no valid forest-deploy.tar.gz checksum" >&2; exit 1 ;; esac
[ "${#want}" -eq 64 ] || { echo "SHA256SUMS has an invalid forest-deploy.tar.gz checksum" >&2; exit 1; }
got="$(sha256sum "$TARGET_DIR/forest-deploy.tar.gz")" || exit 1
[ "${got%% *}" = "$want" ] || { echo "forest-deploy.tar.gz checksum mismatch" >&2; exit 1; }
tar -xzf "$TARGET_DIR/forest-deploy.tar.gz" -C "$TARGET_DIR" deploy/forest-ctl
TARGET_SCRIPT_REPO="$(awk -F'"' '/^FOREST_REPO_DEFAULT="/ {n++; v=$2} END {if (n==1) print v}' \
  "$TARGET_DIR/deploy/forest-ctl")"
[ "$TARGET_SCRIPT_REPO" = "$TARGET_REPO" ] \
  || { echo "target release script repository default '$TARGET_SCRIPT_REPO' does not match TARGET_REPO $TARGET_REPO" >&2; exit 1; }
grep -q -- '--no-auto-rollback' "$TARGET_DIR/deploy/forest-ctl" \
  || { echo "target release's deploy/forest-ctl does not support --no-auto-rollback" >&2; exit 1; }

# Invoke the separate verified target release script (never the old installed CLI) with the operator-supplied tag.
FOREST_DIR=/opt/forest FOREST_PROJECT="$PROJECT" \
  bash "$TARGET_DIR/deploy/forest-ctl" update --version "$TARGET_VERSION" --no-auto-rollback
```

If the update fails health after starting the new images, the upgraded CLI's `--no-auto-rollback` mode attempts to
stop/quiesce the upgraded stack without starting previous services and warns if both stop and kill fail. It leaves the
upgraded bundle/version/volumes and `.prev` trees, update log and backup paths in place and returns nonzero. The upgraded
CLI also automatically enters this quiesce-only mode (with a warning referring to this document) when it detects a
Registry `2.` → `3.` or Tempo `2.` → `3.` image transition, even without the explicit flag; the old installed CLI does
not. Do not assume the upgraded stack stopped cleanly or that any backup succeeded: if a stop/kill warning appeared,
investigate and verify every upgraded service is stopped before any snapshot or recovery step; never start older
services on upgraded volumes. Keep the evidence and continue to step 5 using the pre-upgrade cold backups/snapshots
that step 3 actually verified. `--skip-backup` is safe only if step 3 completed and verified the cold backup; the
no-auto-rollback path handles it either way.

```bash
# Upgrade/verify commands for a successful update (previous Forest images are kept; third-party images stay on host).
forest-ctl status
forest-ctl doctor
forest-ctl registry status
# With --observability, the updated stack should also show healthy Tempo/Grafana containers.
forest-ctl compose ps
if grep -qx tempo <<<"$SERVICES"; then
  forest-ctl compose exec -T gateway wget -q -O /dev/null -T 10 http://tempo:3200/ready
  forest-ctl compose exec -T grafana wget -q -O /dev/null -T 10 http://127.0.0.1:3000/api/health
fi
```

### 5. Deterministic rollback

Rollback restores the previous deploy/observability files, `.env`, previous images and the cold pre-upgrade data.
First retain the current post-upgrade state separately for recovery; never overwrite the pre-upgrade snapshots. If
the upgraded CLI's `--no-auto-rollback` path (explicit, or auto-triggered by a Registry `2.` → `3.` or Tempo `2.` → `3.`
transition) returned nonzero after services started, it attempted to stop/quiesce the upgraded stack and preserved the
target bundle/version, `.prev`, logs and volumes; do not assume it stopped cleanly. Investigate any stop/kill warning
and verify every upgraded service is stopped before creating snapshots or restoring anything (the stop/check at the start
of this block fails closed). Do not rerun the old installed CLI or start older services on upgraded volumes. If the shell
exited or the update failed, re-source `/var/backups/forest-upgrade-state` and the helpers as noted above before
continuing.

```bash
set -euo pipefail
# 0. Exact paths/state (source state + re-paste helpers first if this is a fresh shell):
#    . /var/backups/forest-upgrade-state
[ -n "${PROJECT:-}" ] && [ -d "${UPGRADE_DIR:-}" ] && [ -s "${BACKUP_FILE:-}" ] \
  || { echo "missing upgrade state; see resume note" >&2; exit 1; }

# 1. Stop the stack and archive the post-upgrade state before touching it.
forest-ctl compose stop --timeout 180
if ! running="$(forest-ctl compose ps --services --status running)"; then
  echo "could not query running services; refusing rollback" >&2; exit 1
fi
if [ -n "$running" ]; then echo "services still running:" >&2; printf '%s\n' "$running" >&2; exit 1; fi

POST_DIR="/var/backups/forest-post-upgrade-$(date -u +%Y%m%dT%H%M%SZ)-$(od -An -N4 -tx1 /dev/urandom | tr -d ' \n')"
install -d -m 700 "$POST_DIR"
save_state
snapshot_volume valkey-data postgres:17.12 "$POST_DIR"
if grep -qx tempo <<<"$SERVICES"; then snapshot_volume tempo-data postgres:17.12 "$POST_DIR"; fi
if grep -qx grafana <<<"$SERVICES"; then snapshot_volume grafana-data postgres:17.12 "$POST_DIR"; fi
rsync -a /opt/forest/deploy/ "$POST_DIR/deploy-post-upgrade/"
rsync -a /opt/forest/observability/ "$POST_DIR/observability-post-upgrade/"
install -m 600 /opt/forest/.env "$POST_DIR/env-post-upgrade"

# Retain the post-upgrade database/app-storage/CA/registry too (only Postgres starts for the dump).
if ! POST_JSON="$(forest-ctl compose config --format json)"; then echo "post-upgrade compose config failed" >&2; exit 1; fi
if ! post_refs="$(printf '%s' "$POST_JSON" | jq -r '.services[].image' | sort -u)"; then
  echo "post-upgrade image inventory failed" >&2; exit 1
fi
{
  echo "project=$PROJECT"
  while IFS= read -r ref; do
    [ -n "$ref" ] || continue
    printf '%s ' "$ref"
    docker image inspect --format '{{.Id}} {{join .RepoDigests ","}}' "$ref" 2>/dev/null || echo MISSING
  done <<<"$post_refs"
} > "$POST_DIR/images-post-upgrade.txt"
chmod 600 "$POST_DIR/images-post-upgrade.txt"

# Use a fresh unique label and preserve the copy outside /opt/forest/backups before rotation.
POST_LABEL="post-upgrade-$(date -u +%Y%m%dT%H%M%SZ)-$(od -An -N4 -tx1 /dev/urandom | tr -d ' \n')"
forest-ctl backup --include-registry --label "$POST_LABEL"
POST_BACKUP_FILE="$(preserve_forest_backup "$POST_LABEL" "$POST_DIR")" \
  || { echo "could not preserve labeled post-upgrade backup" >&2; exit 1; }
save_state
forest-ctl compose stop --timeout 60 postgres
if ! running="$(forest-ctl compose ps --services --status running)"; then
  echo "could not query running services; refusing rollback" >&2; exit 1
fi
if [ -n "$running" ]; then echo "services still running:" >&2; printf '%s\n' "$running" >&2; exit 1; fi

# 2. Verify every archive/checksum, image ID and config copy before the first destructive step (config rsync).
[ -s "$UPGRADE_DIR/deploy-pre-upgrade/compose.yml" ] && [ -s "$UPGRADE_DIR/deploy-pre-upgrade/forest-ctl" ] \
  && [ -d "$UPGRADE_DIR/observability-pre-upgrade" ] && [ -s "$UPGRADE_DIR/env-pre-upgrade" ] \
  && [ -s "$UPGRADE_DIR/images-pre-upgrade.txt" ] \
  || { echo "missing pre-upgrade config backup" >&2; exit 1; }
verify_recorded_images "$UPGRADE_DIR/images-pre-upgrade.txt" \
  || { echo "recorded pre-upgrade images missing/mismatched; refusing rollback" >&2; exit 1; }
verify_backup_file "$BACKUP_FILE" || exit 1
verify_backup_file "$POST_BACKUP_FILE" || exit 1
for dir in "$UPGRADE_DIR" "$POST_DIR"; do
  verify_snapshot valkey-data "$dir" || exit 1
  if grep -qx tempo <<<"$SERVICES"; then verify_snapshot tempo-data "$dir" || exit 1; fi
  if grep -qx grafana <<<"$SERVICES"; then verify_snapshot grafana-data "$dir" || exit 1; fi
done

# 3. Restore the previous configuration, environment, CLI and version (including the previous
#    control-plane image tag that pairs with the previous registry token issuer).
rsync -a --delete "$UPGRADE_DIR/deploy-pre-upgrade/" /opt/forest/deploy/
rsync -a --delete "$UPGRADE_DIR/observability-pre-upgrade/" /opt/forest/observability/
install -m 600 "$UPGRADE_DIR/env-pre-upgrade" /opt/forest/.env
if [ -f "$UPGRADE_DIR/custom.env-pre-upgrade" ]; then
  install -m 600 "$UPGRADE_DIR/custom.env-pre-upgrade" /opt/forest/custom.env
fi
install -m 755 /opt/forest/deploy/forest-ctl /usr/local/bin/forest-ctl

# 4. Require restored image references to match the recorded pre-upgrade IDs before any cold volume restore.
if ! RESTORE_JSON="$(forest-ctl compose config --format json)"; then echo "restored compose config failed" >&2; exit 1; fi
verify_recorded_images "$UPGRADE_DIR/images-pre-upgrade.txt" "$RESTORE_JSON" \
  || { echo "restored image refs/IDs do not match recorded pre-upgrade inventory; refusing cold restore" >&2; exit 1; }

# 5. Restore the cold pre-upgrade service volumes (verified snapshots; named project volumes only).
restore_volume valkey-data "$UPGRADE_DIR" postgres:17.12
if grep -qx tempo <<<"$SERVICES"; then restore_volume tempo-data "$UPGRADE_DIR" postgres:17.12; fi
if grep -qx grafana <<<"$SERVICES"; then restore_volume grafana-data "$UPGRADE_DIR" postgres:17.12; fi

# 6. Restore DB/app-storage/CA/edge-PKI/registry-data from the preserved cold Forest backup and
#    start the previous release (--keep-env keeps the previous env restored above; registry and
#    control-plane are paired again because the previous deploy files pin the previous images).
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
persistent `cd observability`, so subsequent root commands keep working. `.env` is optional: if it is present it is
passed to Compose and backed up; if it is absent, export the required settings (at least
`GRAFANA_ADMIN_PASSWORD`, and `FOREST_OTLP_TOKEN` for authenticated ingest) in the shell first, or create
`observability/.env` from `.env.example` as in the README.

```bash
set -euo pipefail
REPO_DIR="$(pwd)"
STACK_DIR="$REPO_DIR/observability"
COMPOSE_BASE=(docker compose --project-directory "$STACK_DIR" -f "$STACK_DIR/compose.yml")
if [ -f "$STACK_DIR/.env" ]; then
  COMPOSE_BASE+=(--env-file "$STACK_DIR/.env")
fi
if ! CONFIG_JSON="$("${COMPOSE_BASE[@]}" config --format json)"; then
  echo "compose config failed; provide observability/.env or export GRAFANA_ADMIN_PASSWORD etc." >&2
  exit 1
fi
PROJECT="$(printf '%s' "$CONFIG_JSON" | jq -r '.name')" \
  || { echo "cannot parse observability compose config" >&2; exit 1; }
[ -n "$PROJECT" ] && [ "$PROJECT" != null ] || { echo "cannot discover the observability Compose project" >&2; exit 1; }

# Require exactly one active metrics profile from running containers (no -q/-a, no fallback).
if ! running_services="$(docker ps --filter "label=com.docker.compose.project=$PROJECT" \
     --format '{{.Label "com.docker.compose.service"}}')"; then
  echo "could not query running containers for project $PROJECT" >&2; exit 1
fi
profile_hits="$(awk '$0=="victoriametrics" || $0=="mimir" {print}' <<<"$running_services")"
profile_count="$(awk 'NF {seen[$0]=1} END {n=0; for (k in seen) n++; print n}' <<<"$profile_hits")"
if [ "$profile_count" != 1 ]; then
  echo "expected exactly one running metrics profile in project $PROJECT, found $profile_count; matching services: ${profile_hits:-<none>}" >&2
  exit 1
fi
IFS= read -r PROFILE <<<"$profile_hits"
COMPOSE=("${COMPOSE_BASE[@]}" --profile "$PROFILE")
if ! SERVICES="$("${COMPOSE[@]}" config --services)"; then echo "compose services failed" >&2; exit 1; fi
```

### 1. Pre-flight and backup

```bash
umask 077
STAMP="$(date -u +%Y%m%dT%H%M%SZ)-$(od -An -N4 -tx1 /dev/urandom | tr -d ' \n')"
UPGRADE_DIR="/var/backups/forest-obs-upgrade-$STAMP"
install -d -m 700 "$UPGRADE_DIR"
# Paste the Shared volume helpers above here.
rsync -a "$STACK_DIR/" "$UPGRADE_DIR/observability-pre-upgrade/"
if [ -f "$UPGRADE_DIR/observability-pre-upgrade/.env" ]; then
  chmod 600 "$UPGRADE_DIR/observability-pre-upgrade/.env"
fi
# Image inventory includes the active --profile (so the metrics backend image is included).
if ! PRE_JSON="$("${COMPOSE[@]}" config --format json)"; then
  echo "pre-upgrade compose config failed" >&2; exit 1
fi
if ! image_refs="$(printf '%s' "$PRE_JSON" | jq -r '.services[].image' | sort -u)"; then
  echo "pre-upgrade image inventory failed" >&2; exit 1
fi
{
  echo "project=$PROJECT"
  echo "profile=$PROFILE"
  while IFS= read -r ref; do
    [ -n "$ref" ] || continue
    printf '%s ' "$ref"
    docker image inspect --format '{{.Id}} {{join .RepoDigests ","}}' "$ref" 2>/dev/null || echo MISSING
  done <<<"$image_refs"
} > "$UPGRADE_DIR/images-pre-upgrade.txt"
chmod 600 "$UPGRADE_DIR/images-pre-upgrade.txt"
STATE_FILE="/var/backups/forest-obs-upgrade-state"
save_standalone_state
# If the shell exits, or after a stop/failed startup when no metrics container is running, do not
# re-run the base setup above: use the Standalone resume block below.
```

### Standalone resume after shell exit, stop or failed startup

The base setup above detects the active profile from running containers for a new install. Once the stack is stopped
there is no running metrics container, so resume instead from the mode-600 state file and the protected
`$UPGRADE_DIR/images-pre-upgrade.txt` inventory without querying running containers. Re-paste the Shared volume helpers,
then run the block below and continue from the step where you stopped:

```bash
set -euo pipefail
STATE_FILE=/var/backups/forest-obs-upgrade-state
[ -f "$STATE_FILE" ] && [ "$(stat -c %a "$STATE_FILE")" = 600 ] && [ "$(stat -c %u "$STATE_FILE")" = "$(id -u)" ] \
  || { echo "missing/unsafe standalone upgrade state $STATE_FILE" >&2; exit 1; }
. "$STATE_FILE"
[ -n "${PROJECT:-}" ] && [ -n "${STACK_DIR:-}" ] && [ -n "${PROFILE:-}" ] && [ -n "${UPGRADE_DIR:-}" ] \
  && [ -f "$STACK_DIR/compose.yml" ] && [ -d "$UPGRADE_DIR" ] \
  && [ "$(stat -c %a "$UPGRADE_DIR")" = 700 ] && [ "$(stat -c %u "$UPGRADE_DIR")" = "$(id -u)" ] \
  || { echo "incomplete/ambiguous standalone upgrade state" >&2; exit 1; }
INV="$UPGRADE_DIR/images-pre-upgrade.txt"
[ -s "$INV" ] && [ "$(stat -c %a "$INV")" = 600 ] && [ "$(stat -c %u "$INV")" = "$(id -u)" ] \
  || { echo "missing/unsafe inventory $INV" >&2; exit 1; }
[ "$(awk -F= '$1=="project" {n++} END {print n+0}' "$INV")" = 1 ] \
  && [ "$(awk -F= '$1=="project" {print $2}' "$INV")" = "$PROJECT" ] \
  && [ "$(awk -F= '$1=="profile" {n++} END {print n+0}' "$INV")" = 1 ] \
  && [ "$(awk -F= '$1=="profile" {print $2}' "$INV")" = "$PROFILE" ] \
  || { echo "inventory project/profile missing/ambiguous/mismatched in $INV" >&2; exit 1; }
case "$PROFILE" in victoriametrics|mimir) ;; *) echo "invalid saved profile: $PROFILE" >&2; exit 1 ;; esac
COMPOSE_BASE=(docker compose --project-directory "$STACK_DIR" -f "$STACK_DIR/compose.yml")
if [ -f "$STACK_DIR/.env" ]; then
  COMPOSE_BASE+=(--env-file "$STACK_DIR/.env")
elif [ -z "${GRAFANA_ADMIN_PASSWORD:-}" ] || [ -z "${FOREST_OTLP_TOKEN:-}" ]; then
  echo "no $STACK_DIR/.env; export GRAFANA_ADMIN_PASSWORD and FOREST_OTLP_TOKEN before resuming" >&2; exit 1
fi
if ! RAW_JSON="$("${COMPOSE_BASE[@]}" config --format json)"; then
  echo "compose config failed for saved stack $STACK_DIR" >&2; exit 1
fi
DERIVED_PROJECT="$(printf '%s' "$RAW_JSON" | jq -r '.name')" \
  || { echo "cannot parse compose project" >&2; exit 1; }
[ "$DERIVED_PROJECT" = "$PROJECT" ] \
  || { echo "saved project $PROJECT does not match compose project $DERIVED_PROJECT in $STACK_DIR" >&2; exit 1; }
COMPOSE_BASE+=(-p "$PROJECT")
COMPOSE=("${COMPOSE_BASE[@]}" --profile "$PROFILE")
if ! SERVICES="$("${COMPOSE[@]}" config --services)"; then echo "compose services failed" >&2; exit 1; fi
backend_services="$(awk '$0=="victoriametrics" || $0=="mimir" {print}' <<<"$SERVICES")"
[ "$backend_services" = "$PROFILE" ] \
  || { echo "saved profile $PROFILE does not match active compose services: ${backend_services:-<none>}" >&2; exit 1; }
```

### 2. Drain telemetry, shut down Tempo 2 and take cold snapshots

```bash
# Quiesce every ingress/query/alert reader before shutting down Tempo: stop the OTLP gateway
# AND Grafana (Grafana-managed alert rules query Tempo), then confirm they are down.
"${COMPOSE[@]}" stop --timeout 60 gateway grafana
if ! running="$("${COMPOSE[@]}" ps --services --status running)"; then
  echo "could not query running services; refusing Tempo shutdown" >&2; exit 1
fi
if grep -Eq '^(gateway|grafana)$' <<<"$running"; then
  echo "gateway/grafana is still running; refusing Tempo shutdown" >&2
  printf '%s\n' "$running" >&2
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
save_standalone_state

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
services="$(curl -sS --max-time 10 "http://${TEMPO_ADDR}/status/services" 2>/dev/null || true)"
metrics="$(curl -sS --max-time 10 "http://${TEMPO_ADDR}/metrics" 2>/dev/null || true)"
queue="$(awk '/^tempo_ingester_flush_queue_length / {print $2}' <<<"$metrics")"
live="$(awk '/^tempo_ingester_live_traces\{/ {print $2}' <<<"$metrics")"
grep -Eq '\| ingester[^|]*\|[[:space:]]*Terminated[[:space:]]*\|' <<<"$services" \
  && [ "${queue:-1}" = 0 ] && [ "${live:-1}" = 0 ] \
  || { echo "Tempo 2 ingester did not remain Terminated/drained after settle" >&2; exit 1; }

# Stop the rest with an explicit generous timeout: Tempo 2.10.11 query-frontend can hang on stop
# after a recent by-ID query even once ingester/metrics-generator terminated. Do not assume the
# default 10s is enough; never snapshot while any process is still running.
"${COMPOSE[@]}" stop --timeout 180
if ! running="$("${COMPOSE[@]}" ps --services --status running)"; then
  echo "could not query running services; refusing to snapshot" >&2; exit 1
fi
if [ -n "$running" ]; then
  echo "services still running after stop --timeout 180:" >&2
  printf '%s\n' "$running" >&2
  # Fallback only after the ingester was verified Terminated and drained:
  # "${COMPOSE[@]}" kill; then recheck ps before snapshotting.
  exit 1
fi

snapshot_volume tempo-data caddy:2.11.9-alpine "$UPGRADE_DIR"
snapshot_volume grafana-data caddy:2.11.9-alpine "$UPGRADE_DIR"
chmod 600 "$UPGRADE_DIR"/*.tar.gz "$UPGRADE_DIR"/*.tar.gz.sha256
verify_snapshot tempo-data "$UPGRADE_DIR"
verify_snapshot grafana-data "$UPGRADE_DIR"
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

Before touching the stack files or starting the new release, require the current pre-upgrade image references and local
IDs to match the recorded inventory exactly; missing/MISSING/duplicate/mismatched entries stop the cold upgrade.

```bash
if ! PRE_JSON="$("${COMPOSE[@]}" config --format json)"; then
  echo "pre-upgrade compose config failed" >&2; exit 1
fi
verify_recorded_images "$UPGRADE_DIR/images-pre-upgrade.txt" "$PRE_JSON" \
  || { echo "pre-upgrade image inventory missing/mismatched; refusing upgrade" >&2; exit 1; }
```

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
# Optional end-to-end smoke against this running stack (environment overrides .env; export the
# required settings if .env is absent):
FOREST_OTLP_TOKEN="${FOREST_OTLP_TOKEN:-$(sed -n 's/^FOREST_OTLP_TOKEN=//p' "$STACK_DIR/.env" 2>/dev/null || true)}" \
GRAFANA_ADMIN_USER="${GRAFANA_ADMIN_USER:-$(sed -n 's/^GRAFANA_ADMIN_USER=//p' "$STACK_DIR/.env" 2>/dev/null || true)}" \
GRAFANA_ADMIN_PASSWORD="${GRAFANA_ADMIN_PASSWORD:-$(sed -n 's/^GRAFANA_ADMIN_PASSWORD=//p' "$STACK_DIR/.env" 2>/dev/null || true)}" \
OTLP_URL="http://$("${COMPOSE[@]}" port gateway 4318)" \
LOKI_URL="http://$("${COMPOSE[@]}" port loki 3100)" \
TEMPO_URL="http://$("${COMPOSE[@]}" port tempo 3200)" \
METRICS_URL="http://$("${COMPOSE[@]}" port gateway 9090)/prometheus" \
GRAFANA_URL="http://$("${COMPOSE[@]}" port grafana 3000)" \
  "$STACK_DIR/smoke-test.sh"
```

### 4. Deterministic rollback

Upstream does not support downgrading Grafana's SQLite database in place, and Tempo 3 has no in-place downgrade path.
Restore the cold pre-upgrade `tempo-data` and `grafana-data` snapshots with the previous config/image instead. If the
shell exited, use the Standalone resume block above (it does not require a running container). Do not pull replacement
images on rollback: the restored references must match the recorded pre-upgrade IDs locally, or rollback stops before
any cold restore.

```bash
set -euo pipefail
# 1. Stop the stack and retain the post-upgrade state before replacing anything.
"${COMPOSE[@]}" stop --timeout 180
if ! running="$("${COMPOSE[@]}" ps --services --status running)"; then
  echo "could not query running services; refusing rollback" >&2; exit 1
fi
if [ -n "$running" ]; then echo "services still running:" >&2; printf '%s\n' "$running" >&2; exit 1; fi
POST_DIR="/var/backups/forest-obs-post-upgrade-$(date -u +%Y%m%dT%H%M%SZ)-$(od -An -N4 -tx1 /dev/urandom | tr -d ' \n')"
install -d -m 700 "$POST_DIR"
snapshot_volume tempo-data caddy:2.11.9-alpine "$POST_DIR"
snapshot_volume grafana-data caddy:2.11.9-alpine "$POST_DIR"
rsync -a "$STACK_DIR/" "$POST_DIR/observability-post-upgrade/"
if [ -f "$POST_DIR/observability-post-upgrade/.env" ]; then
  chmod 600 "$POST_DIR/observability-post-upgrade/.env"
fi

# Record the post-upgrade image inventory with the active --profile as well.
if ! POST_JSON="$("${COMPOSE[@]}" config --format json)"; then echo "post-upgrade compose config failed" >&2; exit 1; fi
if ! post_refs="$(printf '%s' "$POST_JSON" | jq -r '.services[].image' | sort -u)"; then
  echo "post-upgrade image inventory failed" >&2; exit 1
fi
{
  echo "project=$PROJECT"
  echo "profile=$PROFILE"
  while IFS= read -r ref; do
    [ -n "$ref" ] || continue
    printf '%s ' "$ref"
    docker image inspect --format '{{.Id}} {{join .RepoDigests ","}}' "$ref" 2>/dev/null || echo MISSING
  done <<<"$post_refs"
} > "$POST_DIR/images-post-upgrade.txt"
chmod 600 "$POST_DIR/images-post-upgrade.txt"
save_standalone_state

# 2. Verify every archive/checksum, image ID and previous config copy before the first destructive step.
[ -s "$UPGRADE_DIR/observability-pre-upgrade/compose.yml" ] \
  && [ -d "$UPGRADE_DIR/observability-pre-upgrade/grafana" ] \
  && [ -s "$UPGRADE_DIR/images-pre-upgrade.txt" ] \
  || { echo "missing pre-upgrade observability backup" >&2; exit 1; }
verify_recorded_images "$UPGRADE_DIR/images-pre-upgrade.txt" \
  || { echo "recorded pre-upgrade images missing/mismatched; refusing rollback" >&2; exit 1; }
for dir in "$UPGRADE_DIR" "$POST_DIR"; do
  verify_snapshot tempo-data "$dir" || exit 1
  verify_snapshot grafana-data "$dir" || exit 1
done

# 3. Restore the previous config/env (without changing the shell's working directory).
rsync -a --delete "$UPGRADE_DIR/observability-pre-upgrade/" "$STACK_DIR/"

# 4. Require the restored image references to match the recorded IDs before any cold restore.
#    Do not pull here: an offline rollback must use the exact recorded local images.
if ! RESTORE_JSON="$("${COMPOSE[@]}" config --format json)"; then echo "restored compose config failed" >&2; exit 1; fi
verify_recorded_images "$UPGRADE_DIR/images-pre-upgrade.txt" "$RESTORE_JSON" \
  || { echo "restored image refs/IDs do not match recorded pre-upgrade inventory; refusing cold restore" >&2; exit 1; }

# 5. Restore the cold pre-upgrade volumes only (verified snapshots and named project volumes).
restore_volume tempo-data "$UPGRADE_DIR" caddy:2.11.9-alpine
restore_volume grafana-data "$UPGRADE_DIR" caddy:2.11.9-alpine

# 6. Start the previous stack and verify.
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

### Distribution Registry `2.8.3` -> `3.1.5`

**Configuration.** Forest configures the registry through environment variables, unchanged in Distribution 3:
`REGISTRY_STORAGE_DELETE_ENABLED`, `REGISTRY_HTTP_RELATIVEURLS`, `REGISTRY_LOG_LEVEL`, `REGISTRY_AUTH=token`,
`REGISTRY_AUTH_TOKEN_{REALM,SERVICE,ISSUER,ROOTCERTBUNDLE}` and `REGISTRY_HTTP_DEBUG_ADDR`. Distribution 3 moved the
image's default config path to `/etc/distribution/config.yml`; `forest-ctl registry gc` now passes that path. The
loopback debug listener still serves `/debug/health` on `127.0.0.1:5001`, and the service keeps its hardened read-only
root filesystem and dropped capabilities.

**Storage.** Distribution 3 keeps the `docker/registry/v2` layout, so `registry-data` is reused in place. The smoke
test verifies a digest pushed through 2.8.3 pulls unchanged through 3.1.5, new tags preserve the digest, and
`garbage-collect --delete-untagged --dry-run` accepts `/etc/distribution/config.yml`.

**Scoped token authentication and paired rollback.** The control-plane token server contract is unchanged (operator
credentials get the requested access; scoped credentials are limited to their repositories/sub-repositories and
actions). Distribution 3 resolves the signing certificate in `rootcertbundle` by its **RFC 7638 JWK thumbprint** in
the JWT `kid` header and rejects Distribution 2 libtrust key IDs; Distribution 2.8.3 rejects JWK-thumbprint tokens.
Upgrade the **control plane and registry together** (`forest-ctl update` upgrades them together; never change only the
registry image tag). The upgraded CLI detects a Distribution Registry `2.` → `3.` transition before starting images and
automatically disables hot rollback with a warning referring to this document; the old installed CLI does not. The
cold rollback procedure above restores the previous control-plane deploy files/image and the cold `registry-data`
archive from the pre-upgrade backup, keeping both sides paired. Docker Engine 29/containerd 2.4 tries an OAuth `POST`
to the realm and falls back to the v2 `GET` token request when the token route returns `405`.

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
do not treat a raw Tempo 3 -> 2.10.11 restart or RF1 compatibility flags as supported rollback. The upgraded CLI
detects a Grafana Tempo `2.` → `3.` transition from the previous/new compose files before starting images and
automatically switches failed health to quiesce-only rollback with a warning referring to this document; the old
installed CLI does not. Rollback restores the verified cold `tempo-data` snapshot with the previous `tempo.yaml` and
`grafana/tempo:2.10.11` image. Any traces ingested after the snapshot are lost from the restored volume.

**Operator note.** Tempo 3.1.2 logs a startup warning about an unowned file entry during WAL replay (the WAL `blocks`
subdirectory in this layout) and, while idle, an upstream `error calling scheduler ... no jobs found` line every
15 seconds plus a Prometheus remote-write WAL-replay error on a fresh volume. They do not affect trace ingest, TraceQL
queries or span-metrics remote write (verified by the smoke test).

### Grafana `13.2.8` -> `13.4.1`

**Provisioning and plugin downloads.** The provisioned datasources (`Metrics`, `Loki`, `Tempo`), the six dashboards in
folder *Forest* and the seven Grafana-managed alert rules load unchanged in Grafana 13.4.1, and all three built-in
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

**Unrelated startup logs (recorded verbatim).** On a fresh `grafana-data` volume, Grafana 13.4.1 logs nine warnings at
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
