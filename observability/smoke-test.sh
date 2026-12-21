#!/usr/bin/env bash
# Forest observability smoke test.
#
# Sends one OTLP/JSON trace, log and metric through the gateway (:4318) and verifies each
# is queryable from its backend (Tempo search API, Loki query_range, Prometheus query API),
# plus that Tempo's span-metrics reach the metrics backend. When Grafana admin credentials
# are available (always with --stack), it also verifies that all provisioned datasources,
# dashboards and alert rules loaded cleanly, and queries Tempo through the Grafana datasource.
#
# Usage:
#   ./smoke-test.sh                        # test an already-running stack
#   ./smoke-test.sh --stack victoriametrics  # disposable isolated stack: up -> test -> down -v
#   ./smoke-test.sh --stack mimir
#   ./smoke-test.sh --stack all            # both backends, one after the other
#
# --stack validates the profile first, ignores inherited endpoints/tokens/passwords/Compose
# overrides and the operator's .env, generates a unique project and network that do not
# collide with existing Docker resources, binds every published port to 127.0.0.1, uses
# fresh tokens/passwords, and tears down only the fixture it started. Its curl calls start
# with -q (ignoring ambient ~/.curlrc) and use --noproxy '*'. It waits
# SMOKE_ALERT_EVAL_WAIT seconds (default 65; 0 skips) after provisioning before checking
# Grafana alerting logs for template errors. For an already-running stack, set
# FOREST_OTLP_TOKEN and export GRAFANA_ADMIN_PASSWORD to include the Grafana checks
# (OTLP_URL / LOKI_URL / TEMPO_URL / METRICS_URL / GRAFANA_URL / GRAFANA_ADMIN_USER override
# the loopback defaults; FOREST_*_PORT are honoured there).
#
# Host ports for an already-running stack honour compose.yml's env vars:
#   FOREST_OTLP_PORT (4318) FOREST_LOKI_PORT (3100) FOREST_TEMPO_PORT (3200)
#   FOREST_METRICS_QUERY_PORT (9090) FOREST_GRAFANA_PORT (3000)
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
cd "$here"

usage() { echo "usage: $0 [--stack victoriametrics|mimir|all]" >&2; }

# Validate options before changing environment, creating fixtures, or arming teardown.
stack_profile=""
if (( $# > 0 )); then
  if [[ "$1" == "--stack" ]] && (( $# <= 2 )); then
    stack_profile="${2:-}"
    case "$stack_profile" in
      victoriametrics|mimir|all) ;;
      *) usage; exit 2 ;;
    esac
  else
    usage
    exit 2
  fi
fi

TIMEOUT="${SMOKE_TIMEOUT:-120}"
CURL_CONNECT_TIMEOUT="${SMOKE_CURL_CONNECT_TIMEOUT:-3}"
CURL_MAX_TIME="${SMOKE_CURL_MAX_TIME:-10}"
ALERT_EVAL_WAIT=0
if [[ -n "$stack_profile" ]]; then
  ALERT_EVAL_WAIT="${SMOKE_ALERT_EVAL_WAIT:-65}"
  for _n in "$TIMEOUT" "$CURL_CONNECT_TIMEOUT" "$CURL_MAX_TIME" "$ALERT_EVAL_WAIT"; do
    [[ "$_n" =~ ^[0-9]+$ ]] || { echo "timeout settings must be non-negative integers" >&2; exit 2; }
  done
fi

project=""
fixture_dir=""
fixture_env=""
fixture_started=0
curl_extra=()

# Only --stack uses the disposable fixture, its own compose file and a sanitized environment.
compose_stack() { # compose_stack ARGS... (only used in --stack mode)
  (cd "$fixture_dir" && docker compose \
    --project-directory "$here" \
    -f "$here/compose.yml" \
    --env-file "$fixture_env" \
    -p "$project" "$@")
}

cleanup_fixture() {
  if (( fixture_started == 1 )) && [[ "$project" == forest-obs-smoke-* ]]; then
    compose_stack --profile victoriametrics --profile mimir down -v --remove-orphans >/dev/null 2>&1 || true
  fi
  if [[ -n "$fixture_dir" ]]; then rm -rf "$fixture_dir"; fi
}

if [[ -n "$stack_profile" ]]; then
  # Do not inherit the operator's Compose overrides, endpoints, credentials, ingress or proxy settings.
  while IFS= read -r _var; do
    case "$_var" in
      COMPOSE|COMPOSE_*|FOREST_*|GRAFANA_*|OTLP_URL|LOKI_URL|TEMPO_URL|METRICS_URL|\
      HTTP_PROXY|HTTPS_PROXY|ALL_PROXY|NO_PROXY|http_proxy|https_proxy|all_proxy|no_proxy)
        unset "$_var" ;;
    esac
  done < <(compgen -e)

  # Unique project/network names that do not match the shipped project names or any existing Docker resource.
  project=""
  for _ in $(seq 1 100); do
    _id="forest-obs-smoke-$$-$(od -An -N8 -tx1 /dev/urandom | tr -d ' \n')"
    _net="${_id}-net"
    _existing="$(docker network ls --format '{{.Name}}' 2>/dev/null)" \
      || { echo "could not list Docker networks while choosing a fixture project" >&2; exit 1; }
    if grep -qxF "$_net" <<<"$_existing"; then continue; fi
    _existing="$(docker volume ls --format '{{.Name}}' 2>/dev/null)" \
      || { echo "could not list Docker volumes while choosing a fixture project" >&2; exit 1; }
    if grep -Eq "^${_id}[_-]" <<<"$_existing"; then continue; fi
    _existing="$(docker ps -a --format '{{.Names}}' 2>/dev/null)" \
      || { echo "could not list Docker containers while choosing a fixture project" >&2; exit 1; }
    if grep -Eq "^${_id}[-_]" <<<"$_existing"; then continue; fi
    _existing="$(docker compose ls -aq 2>/dev/null)" \
      || { echo "could not list Docker Compose projects while choosing a fixture project" >&2; exit 1; }
    if grep -qxF "$_id" <<<"$_existing"; then continue; fi
    project="$_id"
    FOREST_OBSERVABILITY_NETWORK="$_net"
    break
  done
  [[ -n "$project" ]] || { echo "could not allocate a unique disposable compose project" >&2; exit 1; }

  # Fresh free loopback ports, held open together during selection so they are distinct.
  read -r FOREST_OTLP_PORT FOREST_LOKI_PORT FOREST_TEMPO_PORT FOREST_METRICS_QUERY_PORT FOREST_GRAFANA_PORT \
    <<<"$(python3 - <<'PY'
import socket
socks = []
for _ in range(5):
    s = socket.socket()
    s.bind(("127.0.0.1", 0))
    socks.append(s)
print(" ".join(str(s.getsockname()[1]) for s in socks))
for s in socks:
    s.close()
PY
)"

  # Arm cleanup as soon as the temporary fixture directory exists, before writing credentials.
  fixture_dir="$(mktemp -d "${TMPDIR:-/tmp}/forest-smoke-stack.XXXXXX")"
  trap cleanup_fixture EXIT
  chmod 700 "$fixture_dir"
  fixture_env="$fixture_dir/compose.env"

  export FOREST_OBSERVABILITY_NETWORK
  export FOREST_OTLP_BIND=127.0.0.1
  export FOREST_GRAFANA_BIND=127.0.0.1
  export FOREST_OTLP_PORT FOREST_LOKI_PORT FOREST_TEMPO_PORT FOREST_METRICS_QUERY_PORT FOREST_GRAFANA_PORT
  FOREST_OTLP_TOKEN="$(od -An -tx1 -N16 /dev/urandom | tr -d ' \n')"
  export FOREST_OTLP_TOKEN
  export FOREST_OTLP_ALLOW_ANONYMOUS=0
  export GRAFANA_ADMIN_USER=admin
  GRAFANA_ADMIN_PASSWORD="$(od -An -tx1 -N16 /dev/urandom | tr -d ' \n')"
  export GRAFANA_ADMIN_PASSWORD
  export FOREST_METRICS_QUERY_URL="http://gateway:9090/prometheus"
  export FOREST_METRICS_PROMETHEUS_TYPE=Prometheus
  export FOREST_GRAFANA_PREINSTALL_DISABLED=true
  export FOREST_GRAFANA_PREINSTALL_AUTO_UPDATE=false
  export FOREST_GRAFANA_PLUGIN_UPDATE_CHECK=false

  OTLP_URL="http://127.0.0.1:${FOREST_OTLP_PORT}"
  LOKI_URL="http://127.0.0.1:${FOREST_LOKI_PORT}"
  TEMPO_URL="http://127.0.0.1:${FOREST_TEMPO_PORT}"
  METRICS_URL="http://127.0.0.1:${FOREST_METRICS_QUERY_PORT}/prometheus"
  GRAFANA_URL="http://127.0.0.1:${FOREST_GRAFANA_PORT}"
  curl_extra=(-q --noproxy '*')

  (
    umask 077
    cat > "$fixture_env" <<ENV
FOREST_OBSERVABILITY_NETWORK=$FOREST_OBSERVABILITY_NETWORK
FOREST_OTLP_BIND=$FOREST_OTLP_BIND
FOREST_GRAFANA_BIND=$FOREST_GRAFANA_BIND
FOREST_OTLP_PORT=$FOREST_OTLP_PORT
FOREST_LOKI_PORT=$FOREST_LOKI_PORT
FOREST_TEMPO_PORT=$FOREST_TEMPO_PORT
FOREST_METRICS_QUERY_PORT=$FOREST_METRICS_QUERY_PORT
FOREST_GRAFANA_PORT=$FOREST_GRAFANA_PORT
GRAFANA_ADMIN_USER=$GRAFANA_ADMIN_USER
GRAFANA_ADMIN_PASSWORD=$GRAFANA_ADMIN_PASSWORD
GRAFANA_ROOT_URL=$GRAFANA_URL
FOREST_OTLP_TOKEN=$FOREST_OTLP_TOKEN
FOREST_OTLP_ALLOW_ANONYMOUS=0
FOREST_METRICS_QUERY_URL=http://gateway:9090/prometheus
FOREST_METRICS_PROMETHEUS_TYPE=Prometheus
FOREST_GRAFANA_PREINSTALL_DISABLED=true
FOREST_GRAFANA_PREINSTALL_AUTO_UPDATE=false
FOREST_GRAFANA_PLUGIN_UPDATE_CHECK=false
ENV
  )
else
  OTLP_URL="${OTLP_URL:-http://127.0.0.1:${FOREST_OTLP_PORT:-4318}}"
  LOKI_URL="${LOKI_URL:-http://127.0.0.1:${FOREST_LOKI_PORT:-3100}}"
  TEMPO_URL="${TEMPO_URL:-http://127.0.0.1:${FOREST_TEMPO_PORT:-3200}}"
  METRICS_URL="${METRICS_URL:-http://127.0.0.1:${FOREST_METRICS_QUERY_PORT:-9090}/prometheus}"
  GRAFANA_URL="${GRAFANA_URL:-http://127.0.0.1:${FOREST_GRAFANA_PORT:-3000}}"
  GRAFANA_ADMIN_USER="${GRAFANA_ADMIN_USER:-admin}"
fi

pass=0; fail=0
ok()   { printf '  \033[32mPASS\033[0m %s\n' "$*"; pass=$((pass+1)); }
bad()  { printf '  \033[31mFAIL\033[0m %s\n' "$*"; fail=$((fail+1)); }
info() { printf '==> %s\n' "$*"; }
skip() { printf '  \033[33mSKIP\033[0m %s\n' "$*"; }

# otlp_metric_pb <run-id> <time-ns>: ExportMetricsServiceRequest (protobuf) with one gauge
# forest.smoke.value=42{run=<run-id>}; hand-encoded with the python3 stdlib (no deps).
otlp_metric_pb() {
  python3 - "$1" "$2" <<'PY'
import struct, sys
run, ts = sys.argv[1], int(sys.argv[2])
def varint(n):
    out = b""
    while True:
        b = n & 0x7F; n >>= 7
        out += bytes([b | (0x80 if n else 0)])
        if not n: return out
def ld(field, payload):  # length-delimited
    return varint(field << 3 | 2) + varint(len(payload)) + payload
def s(field, text): return ld(field, text.encode())
def attr(field, k, v): return ld(field, s(1, k) + ld(2, s(1, v)))
resource = b"".join(attr(1, k, v) for k, v in [
    ("service.name", "forest-smoke"), ("host.name", "smoke-host"),
    ("forest.site.id", "01SMOKESITE0000000000000000"), ("forest.server.id", "01SMOKESERVER00000000000000")])
point = attr(7, "run", run) + varint(3 << 3 | 1) + struct.pack("<Q", ts) + varint(4 << 3 | 1) + struct.pack("<d", 42.0)
metric = s(1, "forest.smoke.value") + s(2, "smoke test gauge") + ld(5, ld(1, point))
scope = ld(1, s(1, "forest-smoke")) + ld(2, metric)
rm = ld(1, resource) + ld(2, scope)
sys.stdout.buffer.write(ld(1, rm))
PY
}

auth=()
if [[ -n "${FOREST_OTLP_TOKEN:-}" ]]; then auth=(-H "Authorization: Bearer ${FOREST_OTLP_TOKEN}"); fi
fcurl() { # fcurl ARGS...: curl with deadlines; -q/--noproxy first only in --stack mode
  curl ${curl_extra[@]+"${curl_extra[@]}"} \
    --connect-timeout "$CURL_CONNECT_TIMEOUT" --max-time "$CURL_MAX_TIME" "$@"
}
gcurl() { # Grafana admin API request
  fcurl -fsS -u "${GRAFANA_ADMIN_USER}:${GRAFANA_ADMIN_PASSWORD}" "$@"
}

# poll <seconds> <cmd...>: retry until cmd succeeds
poll() {
  local deadline=$(( $(date +%s) + $1 )); shift
  until "$@"; do
    (( $(date +%s) >= deadline )) && return 1
    sleep 2
  done
}

wait_ready() {
  info "waiting for gateway readiness (logs, traces, metrics) at ${OTLP_URL}"
  local p
  for p in logs traces metrics; do
    if poll "$TIMEOUT" fcurl -fs -o /dev/null "${OTLP_URL}/ready/${p}"; then ok "ready: ${p}"; else bad "ready: ${p} (timeout ${TIMEOUT}s)"; return 1; fi
  done
}

grafana_checks() { # grafana_checks TRACE_ID TRACE_ID_SHORT TEMPO_QUERY
  local trace_id="$1" trace_id_short="$2" q="$3" out sources dashboards alerts logs provision_errors alert_errors
  local expected_dashboards expected_rules
  expected_dashboards=$(python3 - <<'PY'
import glob, json
for path in glob.glob("grafana/dashboards/*.json"):
    with open(path) as f:
        print(json.load(f)["uid"])
PY
)
  expected_rules=$(python3 - <<'PY'
import re
for line in open("grafana/provisioning/alerting/forest-rules.yaml"):
    m = re.match(r"\s*- uid:\s*(\S+)", line)
    if m:
        print(m.group(1))
PY
)
  printf '  %s\n' "checking Grafana provisioning at ${GRAFANA_URL}"

  health_ok() {
    out=$(gcurl "${GRAFANA_URL}/api/health" 2>/dev/null) || return 1
    printf '%s' "$out" | python3 -c 'import json, sys; d = json.load(sys.stdin); assert d.get("database") == "ok", d' 2>/dev/null
  }
  if poll "$TIMEOUT" health_ok; then ok "Grafana /api/health database ok"; else bad "Grafana /api/health did not report ok (last: ${out:-<none>})"; return; fi

  datasources_ok() {
    sources=$(gcurl "${GRAFANA_URL}/api/datasources" 2>/dev/null) || return 1
    printf '%s' "$sources" | python3 -c '
import json, sys
want = {("forest-metrics", "Metrics", "prometheus"), ("forest-loki", "Loki", "loki"), ("forest-tempo", "Tempo", "tempo")}
got = {(d.get("uid"), d.get("name"), d.get("type")) for d in json.load(sys.stdin)}
missing = want - got
assert not missing, f"missing datasources: {sorted(missing)}"
' 2>/dev/null
  }
  if poll "$TIMEOUT" datasources_ok; then ok "Grafana provisioned datasources: Metrics, Loki, Tempo"; else bad "Grafana datasources did not load (last: ${sources:-<none>})"; fi

  ds_health_ok() {
    local uid="$1"
    out=$(gcurl "${GRAFANA_URL}/api/datasources/uid/${uid}/health" 2>/dev/null) || return 1
    printf '%s' "$out" | python3 -c 'import json, sys; assert json.load(sys.stdin).get("status") == "OK"' 2>/dev/null
  }
  for ds_uid in forest-metrics forest-loki forest-tempo; do
    if poll "$TIMEOUT" ds_health_ok "$ds_uid"; then
      ok "Grafana datasource health OK: ${ds_uid}"
    else
      bad "Grafana datasource health failed: ${ds_uid} (last: ${out:-<none>})"
    fi
  done

  dashboards_ok() {
    dashboards=$(gcurl "${GRAFANA_URL}/api/search?type=dash-db" 2>/dev/null) || return 1
    DASHBOARD_UIDS="$expected_dashboards" python3 -c '
import json, os, sys
expected = {u for u in os.environ["DASHBOARD_UIDS"].splitlines() if u}
got = {d.get("uid") for d in json.load(sys.stdin) if d.get("folderUid") == "forest"}
missing = expected - got
assert not missing, f"missing dashboards: {sorted(missing)}"
' <<<"$dashboards"
  }
  if poll "$TIMEOUT" dashboards_ok; then
    ok "Grafana provisioned all $(wc -l <<<"$expected_dashboards" | tr -d ' ') dashboards in folder Forest"
  else
    bad "Grafana dashboards did not load (last: ${dashboards:-<none>})"
  fi

  alerts_ok() {
    alerts=$(gcurl "${GRAFANA_URL}/api/v1/provisioning/alert-rules" 2>/dev/null) || return 1
    RULE_UIDS="$expected_rules" python3 -c '
import json, os, sys
expected = {u for u in os.environ["RULE_UIDS"].splitlines() if u}
got = {r.get("uid") for r in json.load(sys.stdin)}
missing = expected - got
assert not missing, f"missing alert rules: {sorted(missing)}"
' <<<"$alerts"
  }
  if poll "$TIMEOUT" alerts_ok; then
    ok "Grafana provisioned all $(wc -l <<<"$expected_rules" | tr -d ' ') alert rules"
  else
    bad "Grafana alert rules did not load (last: ${alerts:-<none>})"
  fi

  if [[ -n "$project" ]]; then
    if (( ALERT_EVAL_WAIT > 0 )); then
      info "waiting ${ALERT_EVAL_WAIT}s for Grafana's 1m alerting evaluation interval"
      sleep "$ALERT_EVAL_WAIT"
    fi
    if ! logs="$(compose_stack logs --no-log-prefix grafana 2>&1)"; then
      bad "could not read Grafana logs: ${logs:-<none>}"
      bad "Grafana provisioning/plugin log check skipped: logs unavailable"
      bad "Grafana alert evaluation log check skipped: logs unavailable"
    else
      provision_errors=$(grep -Ei 'level=(warn|error|fatal)' <<<"$logs" | grep -Ei 'provision|plugin|preinstall' || true)
      if [[ -z "$provision_errors" ]]; then
        ok "Grafana provisioning/plugin logs have no warnings/errors"
      else
        bad "Grafana provisioning/plugin warnings/errors: ${provision_errors//$'\n'/ | }"
      fi
      alert_errors=$(grep -Ei 'failed to expand template|Error in expanding template|ngalert\.state\.manager.*level=error|can.t convert <nil>' <<<"$logs" || true)
      if [[ -z "$alert_errors" ]]; then
        ok "Grafana alert evaluation logs have no template errors"
      else
        bad "Grafana alert evaluation errors: ${alert_errors//$'\n'/ | }"
      fi
    fi
  else
    skip "Grafana provisioning and alerting log checks (only with --stack; logs are not named for an external stack)"
  fi

  grafana_tempo_found() {
    out=$(gcurl -G "${GRAFANA_URL}/api/datasources/proxy/uid/forest-tempo/api/search" \
      --data-urlencode "q=${q}" \
      --data-urlencode "start=$(( $(date +%s) - 600 ))" --data-urlencode "end=$(( $(date +%s) + 60 ))" 2>/dev/null) || return 1
    grep -q "\"traceID\":\"${trace_id_short}\"" <<<"$out"
  }
  if poll "$TIMEOUT" grafana_tempo_found; then
    ok "Grafana Tempo datasource query finds trace ${trace_id}"
  else
    bad "Grafana Tempo datasource query did not return trace (last: ${out:-<none>})"
  fi
}

run_checks() {
  local backend="${1:-running stack}"
  local rid trace_id trace_id_short span_id now_ns end_ns
  rid="smoke$(date +%s)$RANDOM"
  trace_id="$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')"
  trace_id_short="${trace_id}"
  while [[ "$trace_id_short" == 0* ]]; do trace_id_short="${trace_id_short#0}"; done
  span_id="$(od -An -N8 -tx1 /dev/urandom | tr -d ' \n')"
  now_ns="$(date +%s)000000000"
  end_ns="$(( $(date +%s) ))250000000"

  info "[$backend] run id ${rid}, trace ${trace_id}"

  local resource
  resource='{"attributes":[
    {"key":"service.name","value":{"stringValue":"forest-smoke"}},
    {"key":"host.name","value":{"stringValue":"smoke-host"}},
    {"key":"forest.site.id","value":{"stringValue":"01SMOKESITE0000000000000000"}},
    {"key":"forest.server.id","value":{"stringValue":"01SMOKESERVER00000000000000"}}]}'

  # --- send -----------------------------------------------------------------------------
  local code json_body trace_payload log_payload metric_json_payload
  trace_payload=$(cat <<JSON
{"resourceSpans":[{"resource":${resource},"scopeSpans":[{"scope":{"name":"forest-smoke"},"spans":[{
  "traceId":"${trace_id}","spanId":"${span_id}","name":"GET /smoke/{id}","kind":2,
  "startTimeUnixNano":"${now_ns}","endTimeUnixNano":"${end_ns}",
  "attributes":[
    {"key":"forest.event.type","value":{"stringValue":"request"}},
    {"key":"http.request.method","value":{"stringValue":"GET"}},
    {"key":"http.route","value":{"stringValue":"/smoke/{id}"}},
    {"key":"http.response.status_code","value":{"intValue":"200"}},
    {"key":"url.path","value":{"stringValue":"/smoke/${rid}"}},
    {"key":"forest.smoke.run","value":{"stringValue":"${rid}"}}],
  "status":{"code":1}}]}]}]}
JSON
)
  log_payload=$(cat <<JSON
{"resourceLogs":[{"resource":${resource},"scopeLogs":[{"scope":{"name":"forest-smoke"},"logRecords":[{
  "timeUnixNano":"${now_ns}","observedTimeUnixNano":"${now_ns}",
  "severityNumber":9,"severityText":"INFO",
  "body":{"stringValue":"forest smoke log ${rid}"},
  "traceId":"${trace_id}","spanId":"${span_id}",
  "attributes":[{"key":"forest.smoke.run","value":{"stringValue":"${rid}"}}]}]}]}]}
JSON
)
  metric_json_payload=$(cat <<JSON
{"resourceMetrics":[{"resource":${resource},"scopeMetrics":[{"scope":{"name":"forest-smoke"},"metrics":[{
  "name":"forest.smoke.json","description":"smoke test gauge (json)",
  "gauge":{"dataPoints":[{"timeUnixNano":"${now_ns}","asDouble":7,
    "attributes":[{"key":"run","value":{"stringValue":"${rid}"}}]}]}}]}]}]}
JSON
)

  # The metrics pool (and Mimir's OTLP receiver) can answer 503 briefly while a freshly started
  # backend settles; retry 5xx/connection failures up to TIMEOUT, but never permanent 4xx answers.
  post_json() { # post_json PATH PAYLOAD -> sets code
    local path="$1" payload="$2" deadline=$(( $(date +%s) + TIMEOUT ))
    while :; do
      if ! code=$(fcurl -s -o /dev/null -w '%{http_code}' ${auth[@]+"${auth[@]}"} -H 'Content-Type: application/json' \
        -X POST "${OTLP_URL}${path}" --data "$payload"); then code=000; fi
      if [[ "$code" =~ ^2 ]] || [[ "$code" =~ ^4 ]] || (( $(date +%s) >= deadline )); then return 0; fi
      sleep 2
    done
  }
  post_metrics_pb() {
    local deadline=$(( $(date +%s) + TIMEOUT ))
    while :; do
      if ! code=$(otlp_metric_pb "$rid" "$now_ns" | fcurl -s -o /dev/null -w '%{http_code}' ${auth[@]+"${auth[@]}"} \
        -H 'Content-Type: application/x-protobuf' -X POST "${OTLP_URL}/v1/metrics" --data-binary @-); then code=000; fi
      if [[ "$code" =~ ^2 ]] || [[ "$code" =~ ^4 ]] || (( $(date +%s) >= deadline )); then return 0; fi
      sleep 2
    done
  }
  post_metrics_json() { # sets json_body and code
    local deadline=$(( $(date +%s) + TIMEOUT ))
    while :; do
      if ! json_body=$(fcurl -s -w '\n%{http_code}' ${auth[@]+"${auth[@]}"} -H 'Content-Type: application/json' \
        -X POST "${OTLP_URL}/v1/metrics" --data "$metric_json_payload"); then json_body=$'\n000'; fi
      code="${json_body##*$'\n'}"
      [[ -n "$code" ]] || code=000
      if [[ "$code" =~ ^2 ]] || [[ "$code" =~ ^4 ]] || (( $(date +%s) >= deadline )); then return 0; fi
      sleep 2
    done
  }

  post_json /v1/traces "$trace_payload"
  if [[ "$code" =~ ^2 ]]; then ok "POST /v1/traces -> ${code}"; else bad "POST /v1/traces -> ${code}"; fi

  post_json /v1/logs "$log_payload"
  if [[ "$code" =~ ^2 ]]; then ok "POST /v1/logs -> ${code}"; else bad "POST /v1/logs -> ${code}"; fi

  # Metrics are sent twice: OTLP/protobuf (what forest-agent exports; must work on every
  # backend) and OTLP/JSON (VictoriaMetrics only accepts protobuf, so JSON is informational).
  post_metrics_pb
  if [[ "$code" =~ ^2 ]]; then ok "POST /v1/metrics (protobuf) -> ${code}"; else bad "POST /v1/metrics (protobuf) -> ${code}"; fi

  post_metrics_json
  local json_ok=0
  if [[ "$code" =~ ^2 ]]; then ok "POST /v1/metrics (json) -> ${code}"; json_ok=1
  elif grep -q "json encoding isn't supported" <<<"$json_body"; then
    skip "POST /v1/metrics (json) -> ${code}: backend accepts OTLP metrics as protobuf only (VictoriaMetrics); agent exports protobuf"
  else bad "POST /v1/metrics (json) -> ${code}: ${json_body%$'\n'*}"; fi

  # --- query ----------------------------------------------------------------------------
  local q out
  q="{ resource.service.name = \"forest-smoke\" && span.forest.smoke.run = \"${rid}\" }"
  tempo_found() {
    out=$(fcurl -fsS -G "${TEMPO_URL}/api/search" --data-urlencode "q=${q}" \
      --data-urlencode "start=$(( $(date +%s) - 600 ))" --data-urlencode "end=$(( $(date +%s) + 60 ))" 2>/dev/null) || return 1
    # Tempo drops leading zeros from trace ids in search results.
    grep -q "\"traceID\":\"${trace_id_short}\"" <<<"$out"
  }
  if poll "$TIMEOUT" tempo_found; then ok "Tempo search (TraceQL) finds trace ${trace_id}"; else bad "Tempo search did not return trace (last: ${out:-<none>})"; fi

  loki_found() {
    out=$(fcurl -fsS -G "${LOKI_URL}/loki/api/v1/query_range" \
      --data-urlencode "query={service_name=\"forest-smoke\"} |= \"${rid}\"" \
      --data-urlencode "start=$(( $(date +%s) - 600 ))000000000" --data-urlencode "limit=10" 2>/dev/null) || return 1
    grep -q "forest smoke log ${rid}" <<<"$out"
  }
  if poll "$TIMEOUT" loki_found; then
    ok "Loki query_range finds log line"
    if grep -q "\"trace_id\":\"${trace_id}\"" <<<"$out"; then ok "Loki log carries trace_id structured metadata"; else bad "Loki log missing trace_id metadata: $out"; fi
    if grep -q '"host_name":"smoke-host"' <<<"$out"; then ok "Loki indexes host.name as host_name"; else bad "Loki host_name label missing: $out"; fi
  else bad "Loki query_range returned nothing (last: ${out:-<none>})"; fi

  metric_found() {
    out=$(fcurl -fsS -G "${METRICS_URL}/api/v1/query" --data-urlencode "query=forest_smoke_value{run=\"${rid}\"}" 2>/dev/null) || return 1
    grep -q '"value":\[[^]]*"42"\]' <<<"$out"
  }
  if poll "$TIMEOUT" metric_found; then
    ok "Prometheus API returns forest_smoke_value{run=\"${rid}\"} = 42"
    if grep -q '"host_name":"smoke-host"' <<<"$out"; then ok "metric carries host_name label"; else bad "metric missing host_name label: $out"; fi
    if grep -q '"forest_site_id":"01SMOKESITE0000000000000000"' <<<"$out"; then ok "metric carries forest_site_id label"; else bad "metric missing forest_site_id label: $out"; fi
  else bad "Prometheus API did not return metric (last: ${out:-<none>})"; fi

  if (( json_ok )); then
    json_metric_found() {
      out=$(fcurl -fsS -G "${METRICS_URL}/api/v1/query" --data-urlencode "query=forest_smoke_json{run=\"${rid}\"}" 2>/dev/null) || return 1
      grep -q '"value":\[[^]]*"7"\]' <<<"$out"
    }
    if poll "$TIMEOUT" json_metric_found; then ok "Prometheus API returns JSON-ingested forest_smoke_json = 7"; else bad "JSON-ingested metric not queryable (last: ${out:-<none>})"; fi
  fi

  spanmetrics_found() {
    out=$(fcurl -fsS -G "${METRICS_URL}/api/v1/query" \
      --data-urlencode 'query=traces_spanmetrics_calls_total{service="forest-smoke",forest_event_type="request",http_route="/smoke/{id}"}' 2>/dev/null) || return 1
    grep -q '"forest_site_id":"01SMOKESITE0000000000000000"' <<<"$out"
  }
  if poll "$TIMEOUT" spanmetrics_found; then ok "Tempo span-metrics remote-written (traces_spanmetrics_calls_total by forest_event_type/http_route/forest_site_id)"
  else bad "span-metrics not found in metrics backend (last: ${out:-<none>})"; fi

  if [[ -n "${GRAFANA_ADMIN_PASSWORD:-}" ]]; then
    grafana_checks "$trace_id" "$trace_id_short" "$q"
  else
    skip "Grafana provisioning and Tempo query checks (set GRAFANA_ADMIN_PASSWORD and GRAFANA_URL)"
  fi
}

stack_cycle() {
  local profile="$1"
  info "=== backend: ${profile} (project ${project}) ==="
  fixture_started=1
  compose_stack --profile "$profile" up -d --quiet-pull
  if wait_ready; then run_checks "$profile"; fi
  compose_stack --profile "$profile" ps --format 'table {{.Name}}\t{{.Image}}\t{{.Status}}'
  info "tearing down ${profile} (project ${project})"
  if ! compose_stack --profile victoriametrics --profile mimir down -v --remove-orphans >/dev/null 2>&1; then
    bad "could not tear down disposable project ${project}"
    return 1
  fi
  fixture_started=0
}

if [[ -n "$stack_profile" ]]; then
  case "$stack_profile" in
    all) stack_cycle victoriametrics; stack_cycle mimir ;;
    *) stack_cycle "$stack_profile" ;;
  esac
else
  wait_ready && run_checks
fi

echo
info "smoke test: ${pass} passed, ${fail} failed"
(( fail == 0 ))
