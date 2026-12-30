#!/usr/bin/env bash
# shellcheck disable=SC2154  # `here` is set by the sourcing test script.
# Shared helpers for deploy/tests/*.sh (sourced, never executed directly).

fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
pass() { printf 'ok - %s\n' "$*"; }

# init_workdir PREFIX : create a fresh canonical temporary directory in $work.
init_workdir() {
  work="$(mktemp -d "${TMPDIR:-/tmp}/$1.XXXXXX")"
  work="$(cd "$work" && pwd -P)"
  trap cleanup_workdir EXIT
}

# cleanup_workdir : make read-only files writable and remove $work.
cleanup_workdir() {
  chmod -R u+w "$work" 2>/dev/null || true
  rm -rf -- "$work"
}

# trap_workdir [CLEANUP_FUNCTION] : install the EXIT trap removing $work (optionally after CLEANUP_FUNCTION).
# shellcheck disable=SC2120  # optional cleanup function passed by sourcing scripts
trap_workdir() {
  local fn="${1:-}"
  if [ -n "$fn" ]; then
    # shellcheck disable=SC2064  # expand the cleanup function name now
    trap "$fn || true; cleanup_workdir" EXIT
  else
    trap cleanup_workdir EXIT
  fi
}

# load_forest_ctl : source deploy/forest-ctl for function-level tests. It installs its own EXIT trap; call
# trap_workdir afterwards so the shared workdir cleanup (and forest-ctl's cleanup) runs at exit.
load_forest_ctl() {
  export FOREST_CTL_SOURCED=1
  # shellcheck source=/dev/null
  . "$here/../forest-ctl"
}
