#!/usr/bin/env bash
# shellcheck disable=SC2317,SC2329,SC2015,SC2016,SC2030,SC2031  # stubs (docker, systemctl, mem_total_mb …) are called by the sourced scripts
# Scripted test for the control-plane reserve: install.sh persists FOREST_CP_RESERVE_MB (flag or environment) and the
# override reaches forest-ctl ensure-host; ensure-host writes the Forest-owned forestcp.slice.d/50-reserve.conf
# drop-in with default, changed, invalid and clamped values, reloads systemd only on changes, cleans only Forest-owned
# files on a non-systemd cgroup driver, keeps operator drop-ins, and updates the local-server forest.slice cap.
# systemd, Docker and memory/CPU probes are stubbed; no host units or services are touched.
#   deploy/tests/forest-ctl-cp-reserve.sh
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
work="$(mktemp -d "${TMPDIR:-/tmp}/forest-ctl-cp-reserve.XXXXXX")"
work="$(cd "$work" && pwd -P)"
trap 'rm -rf -- "$work"' EXIT
fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
pass() { printf 'ok - %s\n' "$*"; }

# --- install.sh persists the install-time override (environment and flag) ----------------------
inst() { # inst DIR [install args...] : source install.sh in a subshell, run write_env, print the stored reserve
  local dir="$1"
  shift
  (
    export FOREST_INSTALL_SOURCED=1 FOREST_DIR="$dir" FOREST_DOMAIN=forest.example.com FOREST_TLS=internal
    mkdir -p "$FOREST_DIR"
    # shellcheck source=/dev/null
    . "$here/../install.sh" "$@"
    write_env >/dev/null
    env_get FOREST_CP_RESERVE_MB
  )
}
[ "$(FOREST_CP_RESERVE_MB=2048 inst "$work/i-env" 2>/dev/null)" = 2048 ] || fail "FOREST_CP_RESERVE_MB env was not persisted"
grep -q '^FOREST_CP_RESERVE_MB=2048$' "$work/i-env/.env" || fail "env override missing from .env"
[ "$(inst "$work/i-flag" --cp-reserve-mb 3072 2>/dev/null)" = 3072 ] || fail "--cp-reserve-mb flag was not persisted"
[ "$(inst "$work/i-flag-eq" --cp-reserve-mb=2560 2>/dev/null)" = 2560 ] || fail "--cp-reserve-mb=VALUE was not persisted"
[ "$(inst "$work/i-default" 2>/dev/null)" = 1536 ] || fail "fresh install default reserve"
# Re-running without the option keeps the value already stored.
[ "$(inst "$work/i-env" 2>/dev/null)" = 2048 ] || fail "re-run without the option changed the reserve"
[ "$(inst "$work/i-zeros" --cp-reserve-mb 0008 2>/dev/null)" = 8 ] || fail "leading zeros in the flag were not normalised"
[ "$(inst "$work/i-zero" --cp-reserve-mb 000 2>/dev/null)" = 0 ] || fail "zero flag was not persisted as 0"
out="$(FOREST_CP_RESERVE_MB='abc;touch injected' inst "$work/i-bad" 2>"$work/bad.err")" || fail "invalid override aborted the install"
[ "$out" = 1536 ] || fail "invalid override persisted as '$out'"
grep -q '^FOREST_CP_RESERVE_MB=1536$' "$work/i-bad/.env" || fail "invalid override wrote .env: $(grep CP_RESERVE "$work/i-bad/.env")"
grep -q 'is not a number; ignoring it' "$work/bad.err" || fail "no warning for the invalid override: $(cat "$work/bad.err")"
pass "install.sh persists FOREST_CP_RESERVE_MB from the environment or --cp-reserve-mb (default 1536, re-runs keep it, non-numbers never reach .env)"

installer_dc_reserve() { # installer_dc_reserve DIR EXPORTED : reserve seen by installer.sh's dc wrapper
  local dir="$1" exported="$2"
  (
    export FOREST_INSTALL_SOURCED=1 FOREST_DIR="$dir" FOREST_DOMAIN=forest.example.com FOREST_TLS=internal FOREST_CP_RESERVE_MB="$exported"
    mkdir -p "$FOREST_DIR/deploy"
    printf 'services: {}\n' > "$FOREST_DIR/deploy/compose.yml"
    set --
    # shellcheck source=/dev/null
    . "$here/../install.sh"
    docker() { printf '%s' "${FOREST_CP_RESERVE_MB-<unset>}"; }
    dc config
  )
}
ctl_compose_reserve() { # ctl_compose_reserve DIR EXPORTED : reserve seen by forest-ctl's compose wrapper
  local dir="$1" exported="$2"
  (
    export FOREST_DIR="$dir" FOREST_CTL_SOURCED=1 FOREST_SYSTEMD_DIR="$work/systemd-compose" FOREST_CP_RESERVE_MB="$exported"
    # shellcheck source=/dev/null
    . "$here/../forest-ctl"
    docker() { printf '%s' "${FOREST_CP_RESERVE_MB-<unset>}"; }
    compose config
  )
}
normalize_reserve() { # normalize_reserve DIR : ensure-host on a systemd 8192 MiB host persists the effective reserve
  local dir="$1"
  (
    export FOREST_DIR="$dir" FOREST_CTL_SOURCED=1 FOREST_SYSTEMD_DIR="$work/systemd-normalize"
    mkdir -p "$FOREST_DIR/deploy"
    printf 'services: {}\n' > "$FOREST_DIR/deploy/compose.yml"
    # shellcheck source=/dev/null
    . "$here/../forest-ctl"
    ensure_registry_token_key() { return 0; }
    docker() { [ "$1 $2" = "info --format" ] && printf 'systemd\n'; }
    mem_total_mb() { printf '8192'; }
    cpu_cores() { printf '4'; }
    systemctl() { return 0; }
    cmd_ensure_host >/dev/null 2>&1
  )
}
# Flag beats an exported environment value; both wrappers force the persisted effective value over the caller's env.
[ "$(FOREST_CP_RESERVE_MB=9000 inst "$work/i-prec" --cp-reserve-mb 3072 2>/dev/null)" = 3072 ] || fail "flag did not override the environment"
grep -q '^FOREST_CP_RESERVE_MB=3072$' "$work/i-prec/.env" || fail "precedence persisted: $(grep CP_RESERVE "$work/i-prec/.env")"
[ "$(installer_dc_reserve "$work/i-prec" 9000)" = 3072 ] || fail "installer dc sent the exported reserve instead of the persisted 3072"
[ "$(ctl_compose_reserve "$work/i-prec" 9000)" = 3072 ] || fail "forest-ctl compose sent the exported reserve instead of the persisted 3072"
# With no flag, 9000 on an 8192 MiB host persists the clamped 4096; both wrappers send 4096 even with 9000 exported.
FOREST_CP_RESERVE_MB=9000 inst "$work/i-clamp" >/dev/null 2>&1 || fail "clamp setup failed"
normalize_reserve "$work/i-clamp"
grep -q '^FOREST_CP_RESERVE_MB=4096$' "$work/i-clamp/.env" || fail "clamped install reserve: $(grep CP_RESERVE "$work/i-clamp/.env")"
[ "$(installer_dc_reserve "$work/i-clamp" 9000)" = 4096 ] || fail "installer dc sent 9000 instead of the clamped 4096"
[ "$(ctl_compose_reserve "$work/i-clamp" 9000)" = 4096 ] || fail "forest-ctl compose sent 9000 instead of the clamped 4096"
pass "flag/env precedence and clamping persist the effective reserve and both compose wrappers force it over an exported value"

# The stored override reaches forest-ctl ensure-host (the same path install.sh runs after write_env).
reached="$( (
  export FOREST_DIR="$work/i-env" FOREST_CTL_SOURCED=1 FOREST_SYSTEMD_DIR="$work/s-inst"
  mkdir -p "$FOREST_DIR/deploy"
  printf 'services: {}\n' > "$FOREST_DIR/deploy/compose.yml"
  # shellcheck source=/dev/null
  . "$here/../forest-ctl"
  ensure_registry_token_key() { return 0; }
  docker() { [ "$1 $2" = "info --format" ] && printf 'systemd\n'; }
  mem_total_mb() { printf '8192'; }
  cpu_cores() { printf '4'; }
  systemctl() { return 0; }
  cmd_ensure_host >/dev/null 2>&1
  grep -h '^MemoryMin=' "$FOREST_SYSTEMD_DIR/forestcp.slice.d/50-reserve.conf"
) )"
[ "$reached" = "MemoryMin=2048M" ] || fail "install override did not reach ensure-host: '$reached'"
pass "the install-time reserve reaches forest-ctl ensure-host without a second clamp implementation"

# --- ensure-host/ensure_slices: drop-in, customer drop-ins, default/invalid/clamped --------------
export FOREST_DIR="$work/forest" FOREST_CTL_SOURCED=1 FOREST_SYSTEMD_DIR="$work/systemd"
export FOREST_LOCAL_EDGE_ENV="$work/etc/local-edge.env"
mkdir -p "$FOREST_DIR/deploy" "$FOREST_DIR/state"
printf 'services: {}\n' > "$FOREST_DIR/deploy/compose.yml"
printf 'FOREST_DOMAIN=panel.example.com\nFOREST_URL=https://panel.example.com\nFOREST_VERSION=v0.22.0\n' > "$FOREST_DIR/.env"

# shellcheck source=/dev/null
. "$here/../forest-ctl"
S="$FOREST_SYSTEMD_DIR"
DOCKER_CGROUP_DRIVER=systemd
MEM_MB=8192
docker() {
  case "$1 ${2:-}" in
    "info --format")
      # Failed probes can leave partial output. Only a successful response may remove existing slice limits.
      if [ "${DOCKER_PROBE_FAIL:-0}" = 1 ]; then printf 'cgroupfs\n'; return 1; fi
      printf '%s\n' "$DOCKER_CGROUP_DRIVER"
      ;;
    "network inspect") case "$*" in *Gateway*) printf '10.213.77.1 10.213.77.0/24\n' ;; *) printf '10.213.77.0/24\n' ;; esac ;;
    "network ls") printf '' ;;
    *) return 0 ;;
  esac
}
compose() { printf ''; }
mem_total_mb() { printf '%s' "$MEM_MB"; }
cpu_cores() { printf '4'; }
systemctl_log="$work/systemctl.log"; : > "$systemctl_log"
systemctl() { printf '%s\n' "$*" >> "$systemctl_log"; return 0; }

# cp_reserve_mb normalizes decimal input before any bash arithmetic (base-10 leading zeros, oversized values).
reserve_case() { # reserve_case VALUE EXPECTED [WARN]
  env_set FOREST_CP_RESERVE_MB "$1"
  : > "$work/cp.err"
  local got
  got="$(cp_reserve_mb 2>"$work/cp.err")" || fail "cp_reserve_mb '$1' failed: $(cat "$work/cp.err")"
  [ "$got" = "$2" ] || fail "cp_reserve_mb '$1' = '$got', want '$2' (stderr: $(cat "$work/cp.err"))"
  if [ "${3:-0}" = 1 ]; then
    grep -q 'is not a number' "$work/cp.err" || fail "cp_reserve_mb '$1' did not warn"
  else
    [ ! -s "$work/cp.err" ] || fail "cp_reserve_mb '$1' warned: $(cat "$work/cp.err")"
  fi
}
reserve_case 08 8
reserve_case 000000 0
reserve_case 0002048 2048
reserve_case 8191 8191
reserve_case 8192 4096
reserve_case 0009000 4096
reserve_case 999999999999999999999999999999999999 4096
reserve_case abc 1536 1
reserve_case '12 3' 1536 1
sed -i '/^FOREST_CP_RESERVE_MB=/d' "$ENV_FILE"
pass "cp_reserve_mb normalises leading zeros (including 08) and oversized integers before arithmetic"

# Operator drop-ins in both slice drop-in directories must survive.
mkdir -p "$S/forestcp.slice.d" "$S/forest.slice.d"
printf '[Slice]\nMemoryHigh=9999M\n' > "$S/forestcp.slice.d/10-operator.conf"
printf '[Slice]\nMemoryHigh=8888M\n' > "$S/forest.slice.d/10-operator.conf"

cmd_ensure_host >/dev/null 2>&1 || fail "ensure-host failed"
unit="$S/forestcp.slice"
reserve_dropin="$S/forestcp.slice.d/50-reserve.conf"
grep -qx 'Description=Forest control plane (reserved share of this machine)' "$unit" && grep -qx 'Before=slices.target' "$unit" || fail "forestcp.slice unit: $(cat "$unit")"
grep -qx 'MemoryMin=1536M' "$reserve_dropin" && grep -qx 'CPUWeight=1000' "$reserve_dropin" && grep -qx 'IOWeight=500' "$reserve_dropin" && grep -qx 'ManagedOOMPreference=avoid' "$reserve_dropin" \
  || fail "reserve drop-in: $(cat "$reserve_dropin")"
grep -qx 'MemoryHigh=9999M' "$S/forestcp.slice.d/10-operator.conf" || fail "operator forestcp drop-in was modified"
grep -q '^MemoryMin=' "$unit" && fail "MemoryMin should live in the drop-in: $(cat "$unit")"
[ "$(env_get FOREST_CP_RESERVE_MB)" = 1536 ] || fail "effective default reserve not persisted: $(env_get FOREST_CP_RESERVE_MB)"
pass "ensure-host writes the base forestcp.slice unit and the Forest-owned 50-reserve.conf drop-in (default 1536M), keeping operator drop-ins"

# Idempotent: a second run changes nothing and does not reload systemd.
: > "$systemctl_log"
cmd_ensure_host >/dev/null 2>&1 || fail "second ensure-host failed"
grep -q 'daemon-reload' "$systemctl_log" && fail "unchanged ensure-host reloaded systemd: $(cat "$systemctl_log")"
pass "re-running ensure-host with an unchanged reserve does not reload systemd"

# Changed reserve updates the drop-in and reloads systemd.
env_set FOREST_CP_RESERVE_MB 2048
: > "$systemctl_log"
cmd_ensure_host >/dev/null 2>&1 || fail "ensure-host with changed reserve failed"
grep -qx 'MemoryMin=2048M' "$reserve_dropin" || fail "changed reserve drop-in: $(cat "$reserve_dropin")"
grep -q 'daemon-reload' "$systemctl_log" || fail "changed reserve did not daemon-reload: $(cat "$systemctl_log")"
pass "changing FOREST_CP_RESERVE_MB updates the drop-in and reloads systemd"

# Invalid value warns, falls back to 1536 and persists the effective value for the panel.
env_set FOREST_CP_RESERVE_MB abc
out="$(cmd_ensure_host 2>&1)" || fail "ensure-host with invalid reserve failed"
grep -q 'FOREST_CP_RESERVE_MB=abc is not a number; using 1536' <<<"$out" || fail "no warning: $out"
grep -qx 'MemoryMin=1536M' "$reserve_dropin" || fail "invalid reserve drop-in: $(cat "$reserve_dropin")"
[ "$(env_get FOREST_CP_RESERVE_MB)" = 1536 ] || fail "invalid reserve not normalised in .env: $(env_get FOREST_CP_RESERVE_MB)"
pass "an invalid FOREST_CP_RESERVE_MB warns, falls back to 1536M and is stored canonically"

# A reserve at or above total memory is clamped to half the machine, and matches the panel's value.
env_set FOREST_CP_RESERVE_MB 9000
cmd_ensure_host >/dev/null 2>&1 || fail "ensure-host with clamped reserve failed"
grep -qx 'MemoryMin=4096M' "$reserve_dropin" || fail "clamped reserve drop-in: $(cat "$reserve_dropin")"
[ "$(env_get FOREST_CP_RESERVE_MB)" = 4096 ] || fail "clamped reserve not stored: $(env_get FOREST_CP_RESERVE_MB)"
env_set FOREST_CP_RESERVE_MB 8192
cmd_ensure_host >/dev/null 2>&1 || fail "ensure-host with reserve == total failed"
grep -qx 'MemoryMin=4096M' "$reserve_dropin" || fail "reserve == total drop-in: $(cat "$reserve_dropin")"
pass "reserve >= total memory is clamped to half the machine and stored consistently"

# Local-server cap follows the reserve; disabling it removes only Forest's cap drop-in.
env_set FOREST_CP_RESERVE_MB 2048
env_set FOREST_LOCAL_EDGE 1
ensure_slices >/dev/null 2>&1 || fail "ensure_slices with local server failed"
cap="$S/forest.slice.d/50-host-cap.conf"
grep -qx 'MemoryMax=6144M' "$cap" && grep -qx 'MemoryHigh=5836M' "$cap" && grep -qx 'CPUQuota=300%' "$cap" || fail "cap at 2048: $(cat "$cap")"
env_set FOREST_CP_RESERVE_MB 3072
ensure_slices >/dev/null 2>&1 || fail "ensure_slices with changed reserve failed"
grep -qx 'MemoryMax=5120M' "$cap" && grep -qx 'MemoryHigh=4864M' "$cap" || fail "cap at 3072: $(cat "$cap")"

# An empty or failed Docker driver probe is no explicit driver: preserve files, local-server cap and env.
cp_before="$(cat "$unit" "$reserve_dropin" "$cap" "$S/forestcp.slice.d/10-operator.conf" "$S/forest.slice.d/10-operator.conf")"
env_before="$(cat "$ENV_FILE")"
for probe in empty fail; do
  : > "$systemctl_log"
  if [ "$probe" = empty ]; then
    saved_driver="$DOCKER_CGROUP_DRIVER"; DOCKER_CGROUP_DRIVER=""
    out="$(ensure_slices 2>&1)" || { DOCKER_CGROUP_DRIVER="$saved_driver"; fail "ensure_slices failed on an empty driver probe"; }
    DOCKER_CGROUP_DRIVER="$saved_driver"
  else
    DOCKER_PROBE_FAIL=1
    out="$(ensure_slices 2>&1)" || { DOCKER_PROBE_FAIL=0; fail "ensure_slices failed on a failed driver probe"; }
    DOCKER_PROBE_FAIL=0
  fi
  grep -q "could not determine Docker's cgroup driver" <<<"$out" || fail "$probe probe warning: $out"
  [ "$(cat "$unit" "$reserve_dropin" "$cap" "$S/forestcp.slice.d/10-operator.conf" "$S/forest.slice.d/10-operator.conf")" = "$cp_before" ] || fail "$probe driver probe modified slice files"
  [ "$(cat "$ENV_FILE")" = "$env_before" ] || fail "$probe driver probe modified .env"
  [ ! -s "$systemctl_log" ] || fail "$probe driver probe touched systemctl: $(cat "$systemctl_log")"
done
pass "empty or failed Docker driver probes leave slice files, local-server limits, operator drop-ins and settings untouched"

env_set FOREST_LOCAL_EDGE 0
ensure_slices >/dev/null 2>&1 || fail "ensure_slices with local server disabled failed"
[ ! -e "$cap" ] || fail "disabled local server left the forest.slice cap drop-in"
grep -qx 'MemoryHigh=8888M' "$S/forest.slice.d/10-operator.conf" || fail "operator forest.slice drop-in was removed"
pass "the local-server forest.slice cap tracks the reserve and disabling it keeps operator drop-ins"

# Explicit non-systemd cgroupfs driver: Forest-owned units/drop-ins are removed, operator drop-ins stay, no redundant reload.
DOCKER_CGROUP_DRIVER=cgroupfs
: > "$systemctl_log"
cmd_ensure_host >/dev/null 2>&1 || fail "ensure-host with cgroupfs failed"
[ ! -e "$unit" ] && [ ! -e "$reserve_dropin" ] || fail "cgroupfs left Forest-owned forestcp files"
grep -qx 'MemoryHigh=9999M' "$S/forestcp.slice.d/10-operator.conf" || fail "cgroupfs removed an operator forestcp drop-in"
grep -qx 'MemoryHigh=8888M' "$S/forest.slice.d/10-operator.conf" || fail "cgroupfs removed an operator forest.slice drop-in"
grep -q '^FOREST_CP_SLICE=$' "$ENV_FILE" && grep -q '^FOREST_BUILDER_SLICE=$' "$ENV_FILE" || fail "cgroupfs env: $(grep SLICE "$ENV_FILE")"
grep -q 'daemon-reload' "$systemctl_log" || fail "cgroupfs cleanup did not reload systemd: $(cat "$systemctl_log")"
: > "$systemctl_log"
cmd_ensure_host >/dev/null 2>&1 || fail "second ensure-host with cgroupfs failed"
grep -q 'daemon-reload' "$systemctl_log" && fail "idempotent cgroupfs run reloaded systemd"
pass "a non-systemd Docker driver removes Forest-owned slice files, preserves operator drop-ins, and reloads only when cleanup changed something"
