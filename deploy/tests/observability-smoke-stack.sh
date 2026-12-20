#!/usr/bin/env bash
# Regression test for observability/smoke-test.sh --stack safety without a Docker daemon:
#   - invalid --stack usage exits 2 before touching docker/compose (no teardown);
#   - with a polluted environment, --stack uses a generated unique project/network, a separate
#     fixture env file instead of an operator .env, loopback-only ports/bind addresses and fresh
#     token/password, ignores inherited URLs/Compose overrides/proxies, and tears down only the
#     fixture project it tried to start.
# Uses a stub `docker` on PATH; never contacts a real Docker daemon or pre-existing project.
#   deploy/tests/observability-smoke-stack.sh
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
repo="$(cd "$here/../.." && pwd)"
work="$(mktemp -d "${TMPDIR:-/tmp}/smoke-stack-test.XXXXXX")"
trap 'rm -rf "$work"' EXIT

fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
pass() { printf 'ok - %s\n' "$*"; }

mkdir -p "$work/bin"
cat > "$work/bin/docker" <<'STUB'
#!/usr/bin/env bash
set -euo pipefail
printf '%s\n' "$*" >> "$STUB_CALLS"
case "${1:-}" in
  network|volume|ps)
    exit 0 ;;
  compose)
    case "${2:-}" in
      ls)
        printf '%s\n' forest forest-observability forest-sim
        exit 0 ;;
    esac
    if [[ " $* " == *" up "* ]]; then
      env > "$STUB_ENV"
      prev=""
      for arg in "$@"; do
        if [ "$prev" = "--env-file" ]; then cp "$arg" "$STUB_FIXTURE"; fi
        prev="$arg"
      done
      exit 1
    fi
    exit 0 ;;
esac
exit 0
STUB
chmod 755 "$work/bin/docker"

export STUB_CALLS="$work/calls" STUB_ENV="$work/up.env" STUB_FIXTURE="$work/up.fixture.env"
: > "$STUB_CALLS"

run_smoke() { # run_smoke ENV_ASSIGNMENTS... -- ARGS...
  local envs=()
  while [ "$#" -gt 0 ] && [ "$1" != "--" ]; do envs+=("$1"); shift; done
  shift
  env -i PATH="$work/bin:$PATH" HOME="$HOME" TMPDIR="${TMPDIR:-/tmp}" \
    STUB_CALLS="$STUB_CALLS" STUB_ENV="$STUB_ENV" STUB_FIXTURE="$STUB_FIXTURE" \
    "${envs[@]}" bash "$repo/observability/smoke-test.sh" "$@"
}

# --- invalid flags: exit 2, no docker/compose calls, no teardown -------------------------------
for args in "--stack" "--stack bogus" "--stack mimir extra" "--unknown"; do
  : > "$STUB_CALLS"
  read -r -a arg_list <<<"$args"
  set +e
  run_smoke "FOREST_SMOKE_PROJECT=forest-existing" "FOREST_OBSERVABILITY_NETWORK=forest-observability" \
    -- "${arg_list[@]}" >"$work/invalid.out" 2>&1
  rc=$?
  set -e
  [ "$rc" = 2 ] || fail "invalid args '$args': exit $rc, output: $(cat "$work/invalid.out")"
  [ ! -s "$STUB_CALLS" ] || fail "invalid args '$args' invoked docker: $(cat "$STUB_CALLS")"
done
pass "invalid --stack usage exits 2 before any docker/compose call or teardown"

# --- polluted environment with valid --stack: isolated generated fixture -----------------------
: > "$STUB_CALLS"
rm -f "$STUB_ENV" "$STUB_FIXTURE"
set +e
run_smoke \
  "FOREST_SMOKE_PROJECT=forest-existing" \
  "FOREST_OBSERVABILITY_NETWORK=forest-observability" \
  "FOREST_OTLP_BIND=0.0.0.0" "FOREST_GRAFANA_BIND=0.0.0.0" \
  "FOREST_OTLP_PORT=4318" "FOREST_LOKI_PORT=3100" "FOREST_TEMPO_PORT=3200" \
  "FOREST_METRICS_QUERY_PORT=9090" "FOREST_GRAFANA_PORT=3000" \
  "FOREST_OTLP_TOKEN=inherited-token" "FOREST_OTLP_ALLOW_ANONYMOUS=1" \
  "GRAFANA_ADMIN_USER=inherited-admin" "GRAFANA_ADMIN_PASSWORD=inherited-password" \
  "GRAFANA_URL=http://203.0.113.5:3000" "OTLP_URL=http://203.0.113.1:4318" \
  "LOKI_URL=http://203.0.113.2:3100" "TEMPO_URL=http://203.0.113.3:3200" \
  "METRICS_URL=http://203.0.113.4:9090/prometheus" \
  "FOREST_METRICS_QUERY_URL=http://203.0.113.6:9090/prometheus" \
  "FOREST_LOKI_MEMORY=99g" "COMPOSE_FILE=/tmp/inherited-compose.yml" \
  "COMPOSE_PROJECT_NAME=forest-existing" "COMPOSE_ENV_FILES=/tmp/inherited.env" \
  "COMPOSE=docker compose -f /tmp/inherited-compose.yml" \
  "HTTP_PROXY=http://203.0.113.7:3128" "HTTPS_PROXY=http://203.0.113.7:3128" \
  -- --stack mimir >"$work/polluted.out" 2>&1
rc=$?
set -e
[ "$rc" != 0 ] || fail "stub compose up failure should make the smoke test exit non-zero"
[ -s "$STUB_ENV" ] || fail "stub compose up was not invoked: $(cat "$work/polluted.out")"
[ -s "$STUB_FIXTURE" ] || fail "compose invocation did not use a fixture --env-file"

# The compose invocation used the repo compose file, fixture env file, and a generated project.
up_args="$(grep -E ' --profile mimir up ' "$STUB_CALLS" | head -1)"
[ -n "$up_args" ] || fail "no compose up call recorded: $(cat "$STUB_CALLS")"
grep -Fq -- "-f $repo/observability/compose.yml" <<<"$up_args" || fail "compose file path not explicit: $up_args"
grep -Fq -- "--project-directory $repo/observability" <<<"$up_args" || fail "project directory not explicit: $up_args"
if grep -Fq -- "$repo/observability/.env" <<<"$up_args"; then fail "operator .env was passed to compose: $up_args"; fi
grep -Eq -- "--env-file /.*/forest-smoke-stack\..*/compose\.env" <<<"$up_args" || fail "compose does not use the fixture env file: $up_args"
grep -Eq -- "-p forest-obs-smoke-[0-9]+-[0-9a-f]+" <<<"$up_args" || fail "compose project is not a generated unique name: $up_args"
if grep -Fq -- "forest-existing" <<<"$up_args" || grep -Fq -- "forest-observability" <<<"$up_args"; then
  fail "polluted project/network leaked into compose args: $up_args"
fi

# Fixture env has loopback binds/ports, fresh credentials, and no inherited override values.
fixture="$(cat "$STUB_FIXTURE")"
grep -qx 'FOREST_OTLP_BIND=127.0.0.1' <<<"$fixture" || fail "OTLP bind is not loopback"
grep -qx 'FOREST_GRAFANA_BIND=127.0.0.1' <<<"$fixture" || fail "Grafana bind is not loopback"
grep -qx 'FOREST_OTLP_ALLOW_ANONYMOUS=0' <<<"$fixture" || fail "anonymous ingress not disabled"
grep -qx 'FOREST_METRICS_QUERY_URL=http://gateway:9090/prometheus' <<<"$fixture" || fail "metrics datasource URL not internal"
grep -qx 'FOREST_METRICS_PROMETHEUS_TYPE=Prometheus' <<<"$fixture" || fail "metrics type not forced"
grep -qx 'FOREST_GRAFANA_PREINSTALL_DISABLED=true' <<<"$fixture" || fail "Grafana plugin preinstall not disabled"
for port in FOREST_OTLP_PORT FOREST_LOKI_PORT FOREST_TEMPO_PORT FOREST_METRICS_QUERY_PORT FOREST_GRAFANA_PORT; do
  val="$(sed -n "s/^$port=//p" <<<"$fixture")"
  [[ "$val" =~ ^[0-9]+$ ]] || fail "$port is not numeric: $val"
  case "$port:$val" in
    FOREST_OTLP_PORT:4318|FOREST_LOKI_PORT:3100|FOREST_TEMPO_PORT:3200|FOREST_METRICS_QUERY_PORT:9090|FOREST_GRAFANA_PORT:3000)
      fail "$port inherited default $val" ;;
  esac
done
token="$(sed -n 's/^FOREST_OTLP_TOKEN=//p' <<<"$fixture")"
password="$(sed -n 's/^GRAFANA_ADMIN_PASSWORD=//p' <<<"$fixture")"
[ "${#token}" = 32 ] || fail "fresh OTLP token length ${#token}"
[ "${#password}" = 32 ] || fail "fresh Grafana password length ${#password}"
if [ "$token" = inherited-token ] || [ "$password" = inherited-password ]; then
  fail "inherited credentials leaked"
fi
network="$(sed -n 's/^FOREST_OBSERVABILITY_NETWORK=//p' <<<"$fixture")"
[[ "$network" =~ ^forest-obs-smoke-[0-9]+-[0-9a-f]+-net$ ]] || fail "network is not generated unique: $network"
[ "$network" != forest-observability ] || fail "network equals existing configured name"
if grep -Eqi '203\.0\.113|inherited-|0\.0\.0\.0|99g' <<<"$fixture"; then
  fail "polluted value leaked into fixture env: $fixture"
fi

# Process env seen by compose: no polluted FOREST_*, GRAFANA_*, URLs, proxies or Compose overrides.
if grep -Eq '^(COMPOSE_FILE|COMPOSE_PROJECT_NAME|COMPOSE_ENV_FILES|FOREST_SMOKE_PROJECT|OTLP_URL|LOKI_URL|TEMPO_URL|METRICS_URL|GRAFANA_URL|HTTP_PROXY|HTTPS_PROXY|ALL_PROXY)=|inherited-|203\.0\.113|^FOREST_OBSERVABILITY_NETWORK=forest-observability$' "$STUB_ENV"; then
  fail "polluted environment reached compose: $(grep -E 'COMPOSE_|FOREST_SMOKE_PROJECT|OTLP_URL|GRAFANA_URL|PROXY|203\.0\.113|inherited-' "$STUB_ENV")"
fi
grep -qx 'FOREST_METRICS_QUERY_URL=http://gateway:9090/prometheus' "$STUB_ENV" \
  || fail "compose process env does not force the internal metrics datasource URL"

# Teardown ran only for the generated fixture project, with the same fixture env file.
down_args="$(grep -E ' --profile victoriametrics --profile mimir down -v --remove-orphans' "$STUB_CALLS" || true)"
[ -n "$down_args" ] || fail "fixture teardown was not invoked"
grep -Eq -- "-p forest-obs-smoke-[0-9]+-[0-9a-f]+" <<<"$down_args" || fail "teardown project is not generated: $down_args"
if grep -Fq -- "forest-existing" <<<"$down_args" || grep -Fq -- "forest-observability" <<<"$down_args"; then
  fail "teardown touched a polluted/existing project: $down_args"
fi
if grep -Fq -- "$repo/observability/.env" <<<"$down_args"; then fail "teardown passed operator .env: $down_args"; fi
pass "--stack ignores polluted env, uses loopback-only generated fixture, and tears down only its own project"
