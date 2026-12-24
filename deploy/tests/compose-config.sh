#!/usr/bin/env bash
# Scripted test for deploy/compose.yml as `docker compose config` renders it: the edge's fixed address (FOREST_EDGE_IP)
# and the app trusting only it (the whole edge subnet with an older .env that lacks it); every service but the builder
# in forestcp.slice with OOM score -900; state/host writable only in control-plane, horizon and scheduler, which wait
# for host-init (no network, read-only, CHOWN/FOWNER/DAC_READ_SEARCH only; Tempo waits for it too); the stateful,
# edge, builder and observability services drop every capability but the few they add, with no-new-privileges; the edge's FOREST_PANEL_ALLOW (everyone unless set). Needs docker compose (skipped without it).
#   deploy/tests/compose-config.sh
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
pass() { printf 'ok - %s\n' "$*"; }
if ! docker compose version >/dev/null 2>&1 || ! command -v jq >/dev/null 2>&1; then echo "skip - no docker compose / jq"; exit 0; fi
work="$(mktemp -d "${TMPDIR:-/tmp}/compose-config.XXXXXX")"
trap 'rm -rf "$work"' EXIT

render() { # render EXTRA_ENV_LINE [PROFILES] -> $work/out.json
  local profiles="${2-observability}"
  printf 'FOREST_IMAGE_PREFIX=ghcr.io/x\nFOREST_VERSION=v0.23.0\nAPP_KEY=k\nFOREST_URL=https://p.test\nDB_PASSWORD=d\nREDIS_PASSWORD=r\nREVERB_APP_ID=a\nREVERB_APP_KEY=b\nREVERB_APP_SECRET=c\nFOREST_AGENT_API_URL=https://agents.p.test/agent/v1\nFOREST_AGENT_API_HOST=agents.p.test\nFOREST_BUILDER_TOKEN=t\nFOREST_DOMAIN=p.test\nFOREST_EDGE_SUBNET=10.213.77.0/24\n%s\n' "$1" > "$work/env"
  COMPOSE_PROFILES="$profiles" docker compose -p forest --env-file "$work/env" -f "$here/../compose.yml" config --format json > "$work/out.json"
}
q() { jq -r "$1" "$work/out.json"; }

render 'FOREST_EDGE_IP=10.213.77.250'
[ "$(q '.services.edge.networks.edge.ipv4_address')" = 10.213.77.250 ] || fail "edge address: $(q '.services.edge.networks.edge')"
[ "$(q '.services["control-plane"].environment.TRUSTED_PROXIES')" = 10.213.77.250 ] || fail "TRUSTED_PROXIES"
[ "$(q '.services["agent-api"].environment.FOREST_AGENT_TRUSTED_PROXIES')" = 10.213.77.250 ] || fail "FOREST_AGENT_TRUSTED_PROXIES"
render ''
[ "$(q '.services.edge.networks.edge.ipv4_address // "none"')" = none ] || fail "an address without FOREST_EDGE_IP"
[ "$(q '.services["control-plane"].environment.TRUSTED_PROXIES')" = 10.213.77.0/24 ] || fail "fallback TRUSTED_PROXIES"
pass "the edge has FOREST_EDGE_IP on the edge network and the app trusts only it (the subnet when unset)"

bad="$(q '.services | to_entries[] | select(.key != "builder") | select(.value.cgroup_parent != "forestcp.slice" or .value.oom_score_adj != -900) | .key')" \
  || fail "could not inspect service isolation"
[ -z "$bad" ] || fail "not in forestcp.slice / oom -900: $bad"
if ! { [ "$(q '.services.builder.oom_score_adj')" = 500 ] && [ "$(q '.services.builder.deploy.resources.limits.pids')" = 4096 ]; }; then fail "builder caps"; fi
pass "every service but the builder runs in forestcp.slice with OOM score -900; the builder is capped"

[ "$(q '[.services | to_entries[] | select([.value.volumes[]? | .target] | index("/forest/host")) | .key] | sort | join(",")')" = control-plane,horizon,scheduler ] \
  || fail "/forest/host mounted in: $(q '[.services | to_entries[] | select([.value.volumes[]? | .target] | index("/forest/host")) | .key] | join(",")')"
[ "$(q '[.services | to_entries[] | select(.value.depends_on["host-init"].condition == "service_healthy") | .key] | sort | join(",")')" = control-plane,horizon,scheduler,tempo ] \
  || fail "host-init dependants"
[ "$(q '.services["host-init"] | [.network_mode, (.read_only|tostring), (.cap_drop|join(",")), (.cap_add|join(",")), (.security_opt|join(","))] | join(" ")')" = "none true ALL CHOWN,FOWNER,DAC_READ_SEARCH no-new-privileges:true" ] \
  || fail "host-init hardening: $(q '.services["host-init"]')"
pass "state/host only in control-plane/horizon/scheduler, after host-init (no network, read-only, CHOWN+FOWNER+DAC_READ_SEARCH, no-new-privileges)"
caps() { q ".services[\"$1\"] | [(.cap_drop // [] | join(\",\")), (.cap_add // [] | sort | join(\",\")), (.security_opt // [] | join(\",\"))] | join(\" \")"; }
for want in "postgres ALL CHOWN,DAC_OVERRIDE,FOWNER,SETGID,SETUID" "valkey ALL " "registry ALL " "edge ALL DAC_READ_SEARCH,NET_BIND_SERVICE" \
  "builder ALL CHOWN,DAC_OVERRIDE,FOWNER,FSETID,KILL,SETGID,SETUID" "gateway ALL NET_BIND_SERVICE" "loki ALL " "tempo ALL " "victoriametrics ALL " "grafana ALL "; do
  svc="${want%% *}"
  [ "$(caps "$svc")" = "${want#* } no-new-privileges:true" ] || fail "$svc capabilities: $(caps "$svc")"
done
[ "$(q '.services.tempo.user // "image"')" = image ] || fail "tempo runs as $(q '.services.tempo.user')"
[ "$(q '[.services.registry.read_only, .services.gateway.read_only] | map(tostring) | join(" ")')" = "true true" ] || fail "registry/gateway read-only"
pass "postgres, valkey, registry, edge, builder and the observability services: cap_drop ALL + their few caps, no-new-privileges; Tempo as its own uid"

[ "$(q '.services["host-init"].healthcheck | [.interval, (.start_interval // "none")] | join(" ")')" = "2s none" ] || fail "host-init healthcheck: $(q '.services["host-init"].healthcheck')"
if ! qout="$(q '.services["host-init"].entrypoint | join(" ")')" ||
   ! grep -q 'chown 0:33 /state/host' <<<"$qout"; then
  fail "host-init chown (default uid 33)"
fi
FOREST_APP_UID=1000 render ''
if ! qout="$(q '.services["host-init"].entrypoint | join(" ")')" ||
   ! grep -q 'chown 0:1000 /state/host' <<<"$qout"; then
  fail "host-init ignores FOREST_APP_UID"
fi
qout="$(q '.services.builder.environment.FOREST_BUILD_MIN_FREE_GB')" || fail "could not inspect builder disk floor default"
[ "$qout" = "" ] || fail "builder disk floors should default empty"
qout="$(q '.services.builder.environment.FOREST_BUILD_ABORT_FREE_GB')" || fail "could not inspect builder abort floor default"
[ "$qout" = "" ] || fail "builder disk floors should default empty"
render $'FOREST_BUILD_MIN_FREE_GB=20\nFOREST_BUILD_ABORT_FREE_GB=4'
if ! { [ "$(q '.services.builder.environment.FOREST_BUILD_MIN_FREE_GB')" = 20 ] && [ "$(q '.services.builder.environment.FOREST_BUILD_ABORT_FREE_GB')" = 4 ]; }; then fail "builder disk floors not passed"; fi
pass "host-init: 2 s healthcheck without start_interval, group = FOREST_APP_UID (33); the builder gets FOREST_BUILD_MIN/ABORT_FREE_GB (empty: its defaults)"

for line in '' 'FOREST_PANEL_ALLOW='; do
  render "$line"
  [ "$(q '.services.edge.environment.FOREST_PANEL_ALLOW')" = "0.0.0.0/0 ::/0" ] || fail "FOREST_PANEL_ALLOW default ($line): $(q '.services.edge.environment.FOREST_PANEL_ALLOW')"
done
render 'FOREST_PANEL_ALLOW=100.64.0.0/10 fd7a:115c:a1e0::/48'
[ "$(q '.services.edge.environment.FOREST_PANEL_ALLOW')" = "100.64.0.0/10 fd7a:115c:a1e0::/48" ] || fail "FOREST_PANEL_ALLOW: $(q '.services.edge.environment.FOREST_PANEL_ALLOW')"
pass "the edge gets FOREST_PANEL_ALLOW (unset or empty: everyone)"

render 'FOREST_REGISTRY_USERNAME=forest
FOREST_REGISTRY_PASSWORD=operator-secret'
[ "$(q '.services.registry.environment.REGISTRY_AUTH')" = token ] || fail "registry without token auth"
[ "$(q '.services.registry.environment.REGISTRY_AUTH_TOKEN_REALM')" = https://p.test/api/internal/registry/token ] || fail "realm: $(q '.services.registry.environment.REGISTRY_AUTH_TOKEN_REALM')"
[ "$(q '.services.registry.volumes[] | select(.target == "/etc/forest/registry-token.crt") | .read_only')" = true ] || fail "token certificate not mounted read-only"
qout="$(q '.services.edge.environment')" || fail "could not inspect edge environment"
if grep -q operator-secret <<<"$qout"; then fail "the edge gets the registry operator credential"; fi
pass "the registry checks tokens from the control plane's realm; the edge no longer holds the registry credential"
# /v2/ answers 401 under token auth, so a health check there never passes (v1.3.0 update rolled back on it).
qout="$(q '.services.registry.healthcheck.test | join(" ")')" || fail "could not inspect registry health check"
if grep -q '/v2/' <<<"$qout"; then
  fail "registry health check probes /v2/ (401 with token auth)"
fi
if ! qout="$(q '.services.registry.healthcheck.test | join(" ")')" ||
   ! grep -q "127.0.0.1:5001/debug/health" <<<"$qout"; then
  fail "registry health check: $(q '.services.registry.healthcheck.test | join(" ")')"
fi
[ "$(q '.services.registry.environment.REGISTRY_HTTP_DEBUG_ADDR')" = 127.0.0.1:5001 ] || fail "registry debug listener not on loopback"
pass "the registry health check uses the loopback debug listener, not /v2/"

# --- image pins, default resource limits and service tuning ------------------------------------------------
render ''
for want in "postgres postgres:17.12" "host-init postgres:17.12" "valkey valkey/valkey:9.2.2-alpine" \
  "gateway caddy:2.11.9-alpine" "loki grafana/loki:3.7.11" "tempo grafana/tempo:3.1.2" \
  "victoriametrics victoriametrics/victoria-metrics:v1.159.0" "grafana grafana/grafana:13.4.1" \
  "registry registry:3.1.5"; do
  svc="${want%% *}"; image="${want#* }"
  [ "$(q ".services[\"$svc\"].image")" = "$image" ] || fail "$svc image: $(q ".services[\"$svc\"].image") (want $image)"
done
pass "service image tags match the approved patch versions"

expect_mem() { # expect_mem SERVICE MB
  local got; got="$(q ".services[\"$1\"].deploy.resources.limits.memory")"
  [ "$got" = "$(( $2 * 1024 * 1024 ))" ] || fail "$1 memory limit: $got (want $2 MB)"
}
for pair in postgres:512 valkey:192 host-init:16 control-plane:512 agent-api:512 horizon:512 reverb:192 \
  relay:64 scheduler:256 edge:128 builder:1536 registry:256 gateway:64 loki:384 tempo:384 victoriametrics:384 grafana:512; do
  expect_mem "${pair%%:*}" "${pair#*:}"
done
[ "$(q '.services.postgres.shm_size')" = "$((256 * 1024 * 1024))" ] || fail "postgres default shm_size: $(q '.services.postgres.shm_size')"
pass "every service has a parameterized memory limit with the standard-host defaults"

for knob in shared_buffers=128MB effective_cache_size=1GB work_mem=4MB maintenance_work_mem=64MB \
  max_connections=80 wal_compression=on max_wal_size=1GB checkpoint_completion_target=0.9 \
  random_page_cost=1.1 effective_io_concurrency=200 log_min_duration_statement=2000; do
  jq -e --arg k "$knob" '.services.postgres.command | index($k) != null' "$work/out.json" >/dev/null \
    || fail "postgres default missing $knob"
done
pg_cmd="$(q '.services.postgres.command | join(" ")')" || fail "could not inspect postgres command"
if grep -Eq '(^| )(synchronous_commit|fsync|full_page_writes)=(off|false|0)' <<<"$pg_cmd"; then
  fail "postgres durability setting disabled by default"
fi
val_cmd="$(q '.services.valkey.command[2]')" || fail "could not inspect valkey command"
for piece in "--requirepass \"\$\$REDISCLI_AUTH\"" "--appendonly \"\$\$FOREST_VALKEY_APPENDONLY\"" \
  "--appendfsync \"\$\$FOREST_VALKEY_APPENDFSYNC\"" "--maxmemory \"\$\$FOREST_VALKEY_MAXMEMORY\"" \
  "--maxmemory-policy \"\$\$FOREST_VALKEY_MAXMEMORY_POLICY\""; do
  [[ "$val_cmd" == *"$piece"* ]] || fail "valkey command missing quoted placeholder $piece"
done
if grep -Fq -- "\${FOREST_VALKEY_" <<<"$val_cmd"; then fail "valkey command interpolates tuning values"; fi
jq -e '.services.valkey.environment |
  .FOREST_VALKEY_APPENDONLY == "yes" and .FOREST_VALKEY_APPENDFSYNC == "everysec" and
  .FOREST_VALKEY_MAXMEMORY == "128mb" and .FOREST_VALKEY_MAXMEMORY_POLICY == "noeviction"' "$work/out.json" >/dev/null \
  || fail "valkey default environment"
pass "PostgreSQL tuning defaults are parameterized with durability intact; Valkey uses quoted env args with safe defaults"

for pair in relay:48MiB edge:96MiB registry:192MiB gateway:48MiB loki:300MiB tempo:300MiB \
  victoriametrics:300MiB grafana:400MiB; do
  svc="${pair%%:*}"; want="${pair#*:}"
  [ "$(q ".services[\"$svc\"].environment.GOMEMLIMIT")" = "$want" ] \
    || fail "$svc GOMEMLIMIT: $(q ".services[\"$svc\"].environment.GOMEMLIMIT") (want $want)"
done
[ "$(q '.services.loki.environment.FOREST_LOKI_EMBEDDED_CACHE_MAX_SIZE_MB')" = 64 ] \
  || fail "loki cache default: $(q '.services.loki.environment.FOREST_LOKI_EMBEDDED_CACHE_MAX_SIZE_MB')"
pass "Go services get headroom GOMEMLIMIT defaults and Loki's cache size is parameterized"

[ "$(q '.services.grafana.environment | [.GF_PLUGINS_PREINSTALL_DISABLED, .GF_PLUGINS_PREINSTALL_AUTO_UPDATE, .GF_ANALYTICS_CHECK_FOR_PLUGIN_UPDATES] | join(" ")')" = "true false false" ] \
  || fail "grafana plugin download defaults: $(q '.services.grafana.environment | [.GF_PLUGINS_PREINSTALL_DISABLED, .GF_PLUGINS_PREINSTALL_AUTO_UPDATE, .GF_ANALYTICS_CHECK_FOR_PLUGIN_UPDATES] | join(" ")')"
pass "Grafana preinstall, plugin auto-update and plugin update checks are disabled by default"

render '' ''
jq -e '.services | has("postgres") and (has("gateway") or has("loki") | not)' "$work/out.json" >/dev/null \
  || fail "default profile service selection"
pass "the default profile renders the core stack without observability services"

# --- explicit overrides -----------------------------------------------------------------------------------
render $'FOREST_HOST_INIT_MEMORY=32m\nFOREST_POSTGRES_MEMORY=2560m\nFOREST_POSTGRES_SHM_SIZE=1536m\nFOREST_POSTGRES_SHARED_BUFFERS=1GB\nFOREST_POSTGRES_EFFECTIVE_CACHE_SIZE=6GB\nFOREST_POSTGRES_WORK_MEM=16MB\nFOREST_POSTGRES_MAINTENANCE_WORK_MEM=256MB\nFOREST_POSTGRES_MAX_CONNECTIONS=120\nFOREST_POSTGRES_WAL_COMPRESSION=lz4\nFOREST_POSTGRES_MAX_WAL_SIZE=4GB\nFOREST_POSTGRES_CHECKPOINT_COMPLETION_TARGET=0.8\nFOREST_POSTGRES_RANDOM_PAGE_COST=1.5\nFOREST_POSTGRES_EFFECTIVE_IO_CONCURRENCY=64\nFOREST_POSTGRES_LOG_MIN_DURATION_STATEMENT=500\nFOREST_VALKEY_MEMORY=512m\nFOREST_VALKEY_MAXMEMORY=384mb\nFOREST_VALKEY_MAXMEMORY_POLICY=allkeys-lru\nFOREST_VALKEY_APPENDFSYNC=always\nFOREST_VALKEY_APPENDONLY=no\nFOREST_CONTROL_PLANE_MEMORY=1g\nFOREST_AGENT_API_MEMORY=768m\nFOREST_HORIZON_MEMORY=1536m\nFOREST_REVERB_MEMORY=384m\nFOREST_RELAY_MEMORY=128m\nFOREST_RELAY_GOMEMLIMIT=96MiB\nFOREST_SCHEDULER_MEMORY=384m\nFOREST_EDGE_MEMORY=256m\nFOREST_EDGE_GOMEMLIMIT=192MiB\nFOREST_BUILDER_MEMORY=3g\nFOREST_REGISTRY_MEMORY=512m\nFOREST_REGISTRY_GOMEMLIMIT=384MiB\nFOREST_GATEWAY_MEMORY=192m\nFOREST_GATEWAY_GOMEMLIMIT=128MiB\nFOREST_LOKI_MEMORY=2g\nFOREST_LOKI_GOMEMLIMIT=1600MiB\nFOREST_LOKI_EMBEDDED_CACHE_MAX_SIZE_MB=256\nFOREST_TEMPO_MEMORY=1g\nFOREST_TEMPO_GOMEMLIMIT=768MiB\nFOREST_VICTORIAMETRICS_MEMORY=1g\nFOREST_VICTORIAMETRICS_GOMEMLIMIT=768MiB\nFOREST_GRAFANA_MEMORY=1g\nFOREST_GRAFANA_GOMEMLIMIT=768MiB'
for pair in postgres:2560 valkey:512 host-init:32 control-plane:1024 agent-api:768 horizon:1536 reverb:384 \
  relay:128 scheduler:384 edge:256 builder:3072 registry:512 gateway:192 loki:2048 tempo:1024 \
  victoriametrics:1024 grafana:1024; do
  expect_mem "${pair%%:*}" "${pair#*:}"
done
[ "$(q '.services.postgres.shm_size')" = "$((1536 * 1024 * 1024))" ] || fail "postgres shm_size override: $(q '.services.postgres.shm_size')"
for knob in shared_buffers=1GB effective_cache_size=6GB work_mem=16MB maintenance_work_mem=256MB \
  max_connections=120 wal_compression=lz4 max_wal_size=4GB checkpoint_completion_target=0.8 \
  random_page_cost=1.5 effective_io_concurrency=64 log_min_duration_statement=500; do
  jq -e --arg k "$knob" '.services.postgres.command | index($k) != null' "$work/out.json" >/dev/null \
    || fail "postgres override missing $knob"
done
val_cmd="$(q '.services.valkey.command[2]')" || fail "could not inspect valkey command override"
for piece in "--requirepass \"\$\$REDISCLI_AUTH\"" "--appendonly \"\$\$FOREST_VALKEY_APPENDONLY\"" \
  "--appendfsync \"\$\$FOREST_VALKEY_APPENDFSYNC\"" "--maxmemory \"\$\$FOREST_VALKEY_MAXMEMORY\"" \
  "--maxmemory-policy \"\$\$FOREST_VALKEY_MAXMEMORY_POLICY\""; do
  [[ "$val_cmd" == *"$piece"* ]] || fail "valkey command lost placeholder $piece"
done
for value in no always 384mb allkeys-lru; do
  [[ "$val_cmd" != *"$value"* ]] || fail "valkey command interpolated override value $value"
done
jq -e '.services.valkey.environment |
  .FOREST_VALKEY_APPENDONLY == "no" and .FOREST_VALKEY_APPENDFSYNC == "always" and
  .FOREST_VALKEY_MAXMEMORY == "384mb" and .FOREST_VALKEY_MAXMEMORY_POLICY == "allkeys-lru"' "$work/out.json" >/dev/null \
  || fail "valkey override environment"
for pair in relay:96MiB edge:192MiB registry:384MiB gateway:128MiB loki:1600MiB tempo:768MiB \
  victoriametrics:768MiB grafana:768MiB; do
  svc="${pair%%:*}"; want="${pair#*:}"
  [ "$(q ".services[\"$svc\"].environment.GOMEMLIMIT")" = "$want" ] \
    || fail "$svc GOMEMLIMIT override: $(q ".services[\"$svc\"].environment.GOMEMLIMIT") (want $want)"
done
[ "$(q '.services.loki.environment.FOREST_LOKI_EMBEDDED_CACHE_MAX_SIZE_MB')" = 256 ] \
  || fail "loki cache override: $(q '.services.loki.environment.FOREST_LOKI_EMBEDDED_CACHE_MAX_SIZE_MB')"
pass "memory, shm, database tuning, GOMEMLIMIT and Loki cache overrides render through Compose"

# --- optional public health check credentials, scoped to horizon only -------------------------------------
render $'FOREST_HEALTH_ACCESS_HOST=health.example.test\nFOREST_HEALTH_ACCESS_CLIENT_ID=client-id-value\nFOREST_HEALTH_ACCESS_CLIENT_SECRET=client-secret-value'
jq -e '.services.horizon.environment |
  .FOREST_HEALTH_ACCESS_HOST == "health.example.test" and .FOREST_HEALTH_ACCESS_CLIENT_ID == "client-id-value" and
  .FOREST_HEALTH_ACCESS_CLIENT_SECRET == "client-secret-value"' "$work/out.json" >/dev/null \
  || fail "horizon did not receive the health access variables"
[ "$(q '.services.horizon.environment.FOREST_AGENT_API_THREADS')" = 128 ] \
  || fail "horizon no longer inherits the complete control-plane environment"
for var in FOREST_HEALTH_ACCESS_HOST FOREST_HEALTH_ACCESS_CLIENT_ID FOREST_HEALTH_ACCESS_CLIENT_SECRET; do
  leaked="$(jq -r --arg v "$var" '[.services | to_entries[] | select(.key != "horizon") | select((.value.environment // {}) | has($v))] | length' "$work/out.json")" \
    || fail "could not inspect $var leakage"
  [ "$leaked" = 0 ] || fail "$var leaked into $leaked non-horizon services"
done
leaked="$(jq -r '[.services | to_entries[] | select(.key != "horizon") | ((.value.environment // {}) | to_entries[] | select(.value == "client-secret-value") | .key)] | length' "$work/out.json")" \
  || fail "could not inspect health access secret leakage"
[ "$leaked" = 0 ] || fail "the health access secret leaked into another service"
pass "only horizon receives the optional public health check credentials; no other service gets them"
