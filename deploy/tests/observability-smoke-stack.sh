#!/usr/bin/env bash
# Regression test for observability/smoke-test.sh --stack safety without a Docker daemon:
#   - invalid --stack usage exits 2 before touching docker/compose (no teardown);
#   - with a polluted environment, --stack uses a generated unique project/network, a separate
#     fixture env file instead of an operator .env, loopback-only ports/bind addresses and fresh
#     token/password, ignores inherited URLs/Compose overrides/proxies, and tears down only the
#     fixture project it tried to start;
#   - successful teardown clears fixture state without a redundant EXIT trap down;
#   - a failed teardown aborts `all` before the second backend and leaves the EXIT trap one retry;
#   - cleanup is armed immediately after mktemp (before credential generation);
#   - stack-mode curl calls begin with -q --noproxy before deadlines.
# Uses stub `docker`, `curl`, `od` and `mktemp` commands on PATH; never contacts a real Docker
# daemon, real endpoint or pre-existing project.
#   deploy/tests/observability-smoke-stack.sh
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
repo="$(cd "$here/../.." && pwd)"
work="$(mktemp -d "${TMPDIR:-/tmp}/smoke-stack-test.XXXXXX")"
trap 'rm -rf "$work"' EXIT
REAL_OD="$(command -v od)"
REAL_MKTEMP="$(command -v mktemp)"

fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
pass() { printf 'ok - %s\n' "$*"; }

mkdir -p "$work/bin" "$work/tmp"
cat > "$work/bin/docker" <<'STUB'
#!/usr/bin/env bash
set -euo pipefail
printf '%s\n' "$*" >> "$STUB_CALLS"
case "${1:-}" in
  network|volume|ps)
    if [ "${STUB_LIST_FAIL:-}" = "$1" ]; then exit "${STUB_LIST_RC:-1}"; fi
    exit 0 ;;
  compose)
    case "${2:-}" in
      ls)
        if [ "${STUB_LIST_FAIL:-}" = compose-ls ]; then exit "${STUB_LIST_RC:-1}"; fi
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
      exit "${STUB_UP_RC:-1}"
    fi
    if [[ " $* " == *" down "* ]]; then
      if [ -n "${STUB_DOWN_FAIL_ONCE:-}" ] && [ ! -f "$STUB_DOWN_FAIL_ONCE" ]; then
        : > "$STUB_DOWN_FAIL_ONCE"
        exit 1
      fi
      exit "${STUB_DOWN_RC:-0}"
    fi
    exit 0 ;;
esac
exit 0
STUB
cat > "$work/bin/curl" <<'STUB'
#!/usr/bin/env bash
set -euo pipefail
printf '%s\n' "$*" >> "$STUB_CURL_CALLS"
exit 22
STUB
cat > "$work/bin/mktemp" <<'STUB'
#!/usr/bin/env bash
set -euo pipefail
out="$("$REAL_MKTEMP" "$@")"
if [ -n "${STUB_MKTEMP_LOG:-}" ]; then printf '%s\n' "$out" >> "$STUB_MKTEMP_LOG"; fi
printf '%s\n' "$out"
STUB
cat > "$work/bin/od" <<'STUB'
#!/usr/bin/env bash
set -euo pipefail
if [ -n "${STUB_OD_COUNTER:-}" ]; then
  n=0
  if [ -f "$STUB_OD_COUNTER" ]; then n="$(cat "$STUB_OD_COUNTER")"; fi
  n=$((n + 1))
  printf '%s\n' "$n" > "$STUB_OD_COUNTER"
  if [ "$n" -ge "${STUB_OD_FAIL_AT:-2}" ]; then exit 1; fi
  printf '%s\n' 0102030405060708
  exit 0
fi
exec "$REAL_OD" "$@"
STUB
chmod 755 "$work/bin/docker" "$work/bin/curl" "$work/bin/mktemp" "$work/bin/od"

export STUB_CALLS="$work/calls" STUB_ENV="$work/up.env" STUB_FIXTURE="$work/up.fixture.env" \
  STUB_CURL_CALLS="$work/curl.calls"
: > "$STUB_CALLS"
: > "$STUB_CURL_CALLS"

run_smoke() { # run_smoke ENV_ASSIGNMENTS... -- ARGS...
  local envs=()
  while [ "$#" -gt 0 ] && [ "$1" != "--" ]; do envs+=("$1"); shift; done
  shift
  env -i PATH="$work/bin:$PATH" HOME="$HOME" TMPDIR="$work/tmp" \
    STUB_CALLS="$STUB_CALLS" STUB_ENV="$STUB_ENV" STUB_FIXTURE="$STUB_FIXTURE" \
    STUB_CURL_CALLS="$STUB_CURL_CALLS" REAL_OD="$REAL_OD" REAL_MKTEMP="$REAL_MKTEMP" \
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

# --- Docker list failures abort fixture allocation before any compose up -----------------------
for list_cmd in network volume ps compose-ls; do
  : > "$STUB_CALLS"
  : > "$STUB_CURL_CALLS"
  rm -f "$STUB_ENV" "$STUB_FIXTURE"
  set +e
  run_smoke "STUB_LIST_FAIL=$list_cmd" -- --stack mimir >"$work/list-fail-$list_cmd.out" 2>&1
  rc=$?
  set -e
  [ "$rc" != 0 ] || fail "Docker list failure ($list_cmd) should abort the smoke test"
  grep -q 'could not list Docker' "$work/list-fail-$list_cmd.out" \
    || fail "Docker list failure ($list_cmd) diagnostic missing: $(cat "$work/list-fail-$list_cmd.out")"
  if grep -q ' up ' "$STUB_CALLS"; then
    fail "compose up ran after Docker list failure ($list_cmd): $(cat "$STUB_CALLS")"
  fi
  if [ -e "$STUB_ENV" ]; then fail "compose env was written after Docker list failure ($list_cmd)"; fi
done
pass "Docker list failures abort fixture allocation before any compose up"

# --- successful teardown resets fixture_started: one down, stack curl starts with -q ----------
: > "$STUB_CALLS"
: > "$STUB_CURL_CALLS"
rm -f "$STUB_ENV" "$STUB_FIXTURE"
rm -rf "$work/tmp"
mkdir -p "$work/tmp"
set +e
run_smoke "SMOKE_TIMEOUT=0" "SMOKE_ALERT_EVAL_WAIT=0" "STUB_UP_RC=0" \
  -- --stack victoriametrics >"$work/success-teardown.out" 2>&1
rc=$?
set -e
[ "$rc" != 0 ] || fail "wait_ready failure should make the smoke test exit non-zero"
ups="$(grep -c ' up -d --quiet-pull' "$STUB_CALLS" || true)"
downs="$(grep -c ' down -v --remove-orphans' "$STUB_CALLS" || true)"
[ "$ups" = 1 ] || fail "expected 1 compose up, got $ups: $(cat "$STUB_CALLS")"
[ "$downs" = 1 ] || fail "expected exactly 1 teardown (no redundant EXIT down), got $downs: $(cat "$STUB_CALLS")"
[ -s "$STUB_CURL_CALLS" ] || fail "curl was not invoked in stack mode: $(cat "$work/success-teardown.out")"
first_curl="$(sed -n '1p' "$STUB_CURL_CALLS")"
[[ "$first_curl" == -q\ * ]] || fail "stack curl lacks leading -q: $first_curl"
grep -Fq -- " --noproxy * " <<<"$first_curl" || fail "stack curl lacks --noproxy: $first_curl"
if [ -n "$(find "$work/tmp" -mindepth 1 -maxdepth 1 -print -quit)" ]; then
  fail "fixture temp dir left behind: $(find "$work/tmp" -mindepth 1 -maxdepth 1)"
fi
pass "successful teardown resets fixture state; stack curl starts with -q --noproxy"

# --- failed teardown aborts all before second backend with a single EXIT-trap retry ------------
: > "$STUB_CALLS"
: > "$STUB_CURL_CALLS"
rm -f "$STUB_ENV" "$STUB_FIXTURE" "$work/down-fail-once"
rm -rf "$work/tmp"
mkdir -p "$work/tmp"
set +e
run_smoke "SMOKE_TIMEOUT=0" "SMOKE_ALERT_EVAL_WAIT=0" "STUB_UP_RC=0" \
  "STUB_DOWN_FAIL_ONCE=$work/down-fail-once" -- --stack all >"$work/down-fail.out" 2>&1
rc=$?
set -e
[ "$rc" != 0 ] || fail "failed teardown should make the smoke test exit non-zero"
[ -f "$work/down-fail-once" ] || fail "stub down fail-once was not triggered"
if grep -q ' --profile mimir up ' "$STUB_CALLS"; then
  fail "second backend ran after failed teardown: $(cat "$STUB_CALLS")"
fi
ups="$(grep -c ' --profile victoriametrics up ' "$STUB_CALLS" || true)"
[ "$ups" = 1 ] || fail "expected only the first backend up, got $ups: $(cat "$STUB_CALLS")"
downs="$(grep -c ' down -v --remove-orphans' "$STUB_CALLS" || true)"
[ "$downs" = 2 ] || fail "expected explicit down + one EXIT retry (2), got $downs: $(cat "$STUB_CALLS")"
grep -q 'could not tear down disposable project' "$work/down-fail.out" \
  || fail "teardown error was not visible: $(cat "$work/down-fail.out")"
pass "failed teardown aborts before second backend and EXIT trap retries once"

# --- cleanup armed immediately after mktemp (before credential generation) ---------------------
: > "$STUB_CALLS"
: > "$STUB_CURL_CALLS"
rm -f "$STUB_ENV" "$STUB_FIXTURE" "$work/mktemp.log" "$work/od.count" "$work/credential-fail.out"
rm -rf "$work/tmp"
mkdir -p "$work/tmp"
set +e
run_smoke "SMOKE_TIMEOUT=0" "STUB_OD_COUNTER=$work/od.count" "STUB_OD_FAIL_AT=2" \
  "STUB_MKTEMP_LOG=$work/mktemp.log" -- --stack victoriametrics >"$work/credential-fail.out" 2>&1
rc=$?
set -e
[ "$rc" != 0 ] || fail "stubbed credential failure should exit non-zero"
[ -s "$work/mktemp.log" ] || fail "fixture mktemp was not reached before credential generation"
while IFS= read -r fixture_path; do
  [ -n "$fixture_path" ] || continue
  if [ -e "$fixture_path" ]; then
    fail "fixture dir left behind after credential failure: $fixture_path"
  fi
done < "$work/mktemp.log"
if [ -n "$(find "$work/tmp" -mindepth 1 -maxdepth 1 -print -quit)" ]; then
  fail "temp fixture remains after credential failure: $(find "$work/tmp" -mindepth 1 -maxdepth 1)"
fi
if grep -q ' up -d ' "$STUB_CALLS"; then
  fail "compose up ran after credential failure: $(cat "$STUB_CALLS")"
fi
pass "cleanup trap is armed immediately after mktemp and removes fixture on credential failure"

# --- ordinary non-stack mode keeps curl behavior (no -q / --noproxy) --------------------------
: > "$STUB_CALLS"
: > "$STUB_CURL_CALLS"
set +e
run_smoke "SMOKE_TIMEOUT=0" -- >"$work/non-stack.out" 2>&1
rc=$?
set -e
[ "$rc" != 0 ] || fail "non-stack wait failure should exit non-zero"
[ -s "$STUB_CURL_CALLS" ] || fail "non-stack curl was not invoked: $(cat "$work/non-stack.out")"
non_stack_curl="$(sed -n '1p' "$STUB_CURL_CALLS")"
[[ "$non_stack_curl" == --connect-timeout\ * ]] || fail "non-stack curl should keep deadlines first: $non_stack_curl"
if [[ "$non_stack_curl" == -q\ * ]] || grep -Fq -- "--noproxy" <<<"$non_stack_curl"; then
  fail "non-stack curl unexpectedly got stack-only -q/--noproxy: $non_stack_curl"
fi
if [ -s "$STUB_CALLS" ]; then fail "non-stack smoke test invoked docker: $(cat "$STUB_CALLS")"; fi
pass "non-stack mode preserves ordinary curl behavior (no -q/--noproxy)"
