#!/usr/bin/env bash
# Regression test for forest-ctl update rollback modes (no Docker, network or host changes):
#   - default failed health still restores the previous bundle/version and runs the backup restore;
#   - --no-auto-rollback failed health stops the upgraded stack, keeps the upgraded bundle/version/
#     volumes and .prev trees, prints evidence/cold-rollback instructions, and never starts or
#     restores older services;
#   - --no-auto-rollback --skip-backup still quiesces safely with no backup;
#   - --no-auto-rollback keeps the existing pre-start pull-failure behavior (restore previous
#     bundle/version, nothing started) and the normal success path;
#   - Registry 2 -> 3 and Tempo 2 -> 3 upgrades without --no-auto-rollback automatically switch a
#     failed health update to quiesce-only (warn, no old start, preserve upgraded bundle/version);
#   - ordinary patch/minor image updates still auto-restore and ignore unrelated image values.
#   deploy/tests/forest-ctl-update.sh
# shellcheck disable=SC2317,SC2329,SC2016  # stubs (compose/fetch/install/wait/health …) called by sourced forest-ctl
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
work="$(mktemp -d "${TMPDIR:-/tmp}/forest-ctl-update.XXXXXX")"
work="$(cd "$work" && pwd -P)"
fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
pass() { printf 'ok - %s\n' "$*"; }

export FOREST_DIR="$work/forest" FOREST_CTL_SOURCED=1 FOREST_PROJECT="forestupdatetest"
mkdir -p "$FOREST_DIR/deploy" "$FOREST_DIR/observability"
printf 'old compose\n' > "$FOREST_DIR/deploy/compose.yml"
printf 'old marker\n' > "$FOREST_DIR/observability/marker"
printf 'FOREST_VERSION=v0.22.0\nFOREST_DOMAIN=forest.example.com\n' > "$FOREST_DIR/.env"
chmod 600 "$FOREST_DIR/.env"

# shellcheck source=/dev/null
. "$here/../forest-ctl"
trap 'cleanup; rm -rf "$work"' EXIT

CALLS="$work/calls"
UPDATE_OUT="$work/update.out"
NEW_CTL="$work/new-ctl.log"
HOST="$FOREST_DIR/state/host"
LAST_BACKUP="$work/forest-backup-pre-update.tar.gz"
PULL_RC=0 WAIT_RC=1 HEALTH_RC=1 STOP_RC=0 KILL_RC=0 UPDATE_RC=0
NEW_COMPOSE=""
NEW_COMPOSE_MODE=""

reset_state() {
  rm -rf "$FOREST_DIR"
  mkdir -p "$FOREST_DIR/deploy" "$FOREST_DIR/observability"
  printf 'old compose\n' > "$FOREST_DIR/deploy/compose.yml"
  printf 'old marker\n' > "$FOREST_DIR/observability/marker"
  printf 'FOREST_VERSION=v0.22.0\nFOREST_DOMAIN=forest.example.com\n' > "$FOREST_DIR/.env"
  chmod 600 "$FOREST_DIR/.env"
  : > "$CALLS"
  : > "$NEW_CTL"
  LAST_BACKUP="$work/forest-backup-pre-update.tar.gz"
  rm -f "$LAST_BACKUP" "$LAST_BACKUP.sha256" "$UPDATE_OUT"
  PULL_RC=0 WAIT_RC=1 HEALTH_RC=1 STOP_RC=0 KILL_RC=0 UPDATE_RC=0
  NEW_COMPOSE=""
  NEW_COMPOSE_MODE=""
}

require_install() { [ -f "$FOREST_DIR/.env" ] || die "missing test .env"; }
ensure_host_dir() { mkdir -p "$HOST_DIR"; chmod 1770 "$HOST_DIR"; }
host_new_file() {
  local tmp
  tmp="$(mktemp "$HOST_DIR/.$1.XXXXXX")"
  chmod 644 "$tmp"
  printf '%s' "$tmp"
}
host_prune_logs() { :; }
cmd_backup() { printf 'cmd_backup %s\n' "$*" >> "$CALLS"; : > "$LAST_BACKUP"; }
fetch_bundle() {
  printf 'fetch_bundle %s %s\n' "$1" "$(basename "$2")" >> "$CALLS"
  mkdir -p "$2/deploy" "$2/observability"
  case "$NEW_COMPOSE_MODE" in
    missing) ;;
    directory) mkdir -p "$2/deploy/compose.yml" ;;
    *)
      if [ -n "$NEW_COMPOSE" ]; then
        printf '%s\n' "$NEW_COMPOSE" > "$2/deploy/compose.yml"
      else
        printf 'new compose %s\n' "$1" > "$2/deploy/compose.yml"
      fi ;;
  esac
  printf 'new marker %s\n' "$1" > "$2/observability/marker"
}
install_bundle() {
  printf 'install_bundle %s\n' "$(basename "$1")" >> "$CALLS"
  local d
  for d in deploy observability; do
    rm -rf "${FOREST_DIR:?}/$d.prev"
    [ -d "$FOREST_DIR/$d" ] && mv "$FOREST_DIR/$d" "$FOREST_DIR/$d.prev"
    mv "$1/$d" "$FOREST_DIR/$d"
  done
  cat > "$FOREST_DIR/deploy/forest-ctl" <<CTL
#!/bin/sh
printf 'new ctl: %s\n' "\$*" >> "$NEW_CTL"
CTL
  chmod 0755 "$FOREST_DIR/deploy/forest-ctl"
}
restore_prev_bundle() {
  printf 'restore_prev_bundle\n' >> "$CALLS"
  local d
  for d in deploy observability; do
    if [ -d "$FOREST_DIR/$d.prev" ]; then rm -rf "${FOREST_DIR:?}/$d"; mv "$FOREST_DIR/$d.prev" "$FOREST_DIR/$d"; fi
  done
}
ensure_registry_env() { :; }
ensure_kek() { :; }
pull_images() { printf 'pull_images %s\n' "$*" >> "$CALLS"; return "$PULL_RC"; }
wait_healthy() { printf 'wait_healthy %s version=%s\n' "$*" "$(env_get FOREST_VERSION)" >> "$CALLS"; return "$WAIT_RC"; }
health_check() { printf 'health_check version=%s\n' "$(env_get FOREST_VERSION)" >> "$CALLS"; return "$HEALTH_RC"; }
do_restore() { printf 'do_restore %s\n' "$*" >> "$CALLS"; return 0; }
after_update_images() { printf 'after_update_images %s\n' "$*" >> "$CALLS"; }
agents_hint() { printf 'agents_hint\n' >> "$CALLS"; }
compose() {
  case "${1:-}" in
    logs)
      printf 'compose logs version=%s args=%s\n' "$(env_get FOREST_VERSION)" "$*" >> "$CALLS"
      printf 'stub control-plane failure log\n' ;;
    ps)
      printf 'compose ps version=%s\n' "$(env_get FOREST_VERSION)" >> "$CALLS"
      printf 'stub compose ps line\n' ;;
    stop)
      printf 'compose stop version=%s args=%s\n' "$(env_get FOREST_VERSION)" "$*" >> "$CALLS"
      return "$STOP_RC" ;;
    kill)
      printf 'compose kill version=%s args=%s\n' "$(env_get FOREST_VERSION)" "$*" >> "$CALLS"
      return "$KILL_RC" ;;
    *)
      printf 'compose other version=%s args=%s\n' "$(env_get FOREST_VERSION)" "$*" >> "$CALLS" ;;
  esac
}

run_update() {
  UPDATE_RC=0
  ( cmd_update "$@" ) >"$UPDATE_OUT" 2>&1 || UPDATE_RC=$?
  sleep 1 # let the update log tee flush
}
latest_log() {
  find "$HOST" -maxdepth 1 -type f -name 'update-*.log' -printf '%T@ %p\n' | sort -nr | sed -n '1p' | cut -d' ' -f2-
}
assert_auto_quiesce() { # assert_auto_quiesce LABEL OLD_COMPOSE NEW_COMPOSE EXPECTED_WARNING
  local log
  reset_state
  printf '%s\n' "$2" > "$FOREST_DIR/deploy/compose.yml"
  NEW_COMPOSE="$3"
  WAIT_RC=1 HEALTH_RC=1
  run_update --version v0.23.0
  [ "$UPDATE_RC" != 0 ] || fail "$1 failed update should exit non-zero"
  grep -qF "UNSAFE HOT ROLLBACK: $4" "$UPDATE_OUT" || fail "$1 warning missing: $(cat "$UPDATE_OUT")"
  grep -q 'Starting the previous stack on those upgraded volumes is unsafe' "$UPDATE_OUT" || fail "$1 unsafe-volume explanation missing: $(cat "$UPDATE_OUT")"
  grep -q 'docs/SERVICE_UPGRADES.md' "$UPDATE_OUT" || fail "$1 runbook reference missing: $(cat "$UPDATE_OUT")"
  grep -q 'NO AUTOMATIC ROLLBACK' "$UPDATE_OUT" || fail "$1 quiesce-only notice missing: $(cat "$UPDATE_OUT")"
  grep -q 'upgraded data volumes require cold rollback' "$UPDATE_OUT" || fail "$1 failure heading missing: $(cat "$UPDATE_OUT")"
  grep -q 'compose logs version=v0.23.0 args=logs --tail=200 control-plane' "$CALLS" || fail "$1 did not preserve failure logs: $(cat "$CALLS")"
  grep -q 'compose ps version=v0.23.0' "$CALLS" || fail "$1 did not preserve compose ps evidence"
  grep -q 'stub control-plane failure log' "$UPDATE_OUT" || fail "$1 failure logs not preserved in output"
  grep -q 'compose stop version=v0.23.0 args=stop --timeout 180' "$CALLS" || fail "$1 did not quiesce: $(cat "$CALLS")"
  if grep -Eq 'restore_prev_bundle|do_restore|compose other|compose up' "$CALLS"; then
    fail "$1 rollback touched/started older services: $(cat "$CALLS")"
  fi
  [ "$(env_get FOREST_VERSION)" = v0.23.0 ] || fail "$1 changed FOREST_VERSION to $(env_get FOREST_VERSION)"
  [ "$(cat "$FOREST_DIR/deploy/compose.yml")" = "$NEW_COMPOSE" ] || fail "$1 did not preserve target deploy bundle"
  [ "$(cat "$FOREST_DIR/deploy.prev/compose.yml")" = "$2" ] || fail "$1 did not preserve previous deploy evidence"
  [ "$(cat "$FOREST_DIR/observability.prev/marker")" = "old marker" ] || fail "$1 did not preserve previous observability evidence"
  [ -f "$LAST_BACKUP" ] || fail "$1 pre-update backup missing"
  log="$(latest_log)"
  if [ -z "$log" ] || [ ! -f "$log" ]; then fail "$1 update evidence log missing"; fi
  grep -qF "UNSAFE HOT ROLLBACK: $4" "$log" || fail "$1 evidence log missing warning"
  grep -q 'NO AUTOMATIC ROLLBACK' "$log" || fail "$1 evidence log missing quiesce instructions"
  pass "$1 without flag automatically quiesces only and warns against hot rollback"
}

# --- default automatic rollback on failed health (unchanged) -----------------------------------
reset_state
WAIT_RC=1 HEALTH_RC=1
run_update --version v0.23.0
[ "$UPDATE_RC" != 0 ] || fail "default failed update should exit non-zero"
grep -q 'cmd_backup --label pre-update-v0.22.0 --quiet' "$CALLS" || fail "default update did not backup"
grep -q 'wait_healthy 420 version=v0.23.0' "$CALLS" || fail "wait_healthy did not run on the new version: $(cat "$CALLS")"
grep -q '^restore_prev_bundle$' "$CALLS" || fail "default rollback did not restore the previous bundle"
grep -q "do_restore $LAST_BACKUP 0 1" "$CALLS" || fail "default rollback did not restore the pre-update backup: $(cat "$CALLS")"
if grep -q 'compose stop' "$CALLS"; then fail "default rollback unexpectedly used the no-auto stop path"; fi
[ "$(env_get FOREST_VERSION)" = v0.22.0 ] || fail "default rollback did not restore FOREST_VERSION: $(env_get FOREST_VERSION)"
[ "$(cat "$FOREST_DIR/deploy/compose.yml")" = "old compose" ] || fail "default rollback did not restore deploy/"
grep -q 'rolling back to v0.22.0' "$UPDATE_OUT" || fail "default rollback message missing: $(cat "$UPDATE_OUT")"
pass "default failed health still rolls back automatically (previous bundle, version, backup restore)"

# --- Registry 2 -> 3 without --no-auto-rollback: auto quiesce-only, warn, no old start -----------
assert_auto_quiesce "Registry 2->3" \
  'services:
  registry:
    image: "registry:2.8.3@sha256:0123456789abcdef" # previous' \
  "services:
  registry:
    image: 'registry:3.1.4@sha256:fedcba9876543210' # upgraded" \
  "Distribution Registry 2 -> 3"

# --- Tempo 2 -> 3 without --no-auto-rollback: auto quiesce-only, warn, no old start --------------
assert_auto_quiesce "Tempo 2->3" \
  $'services:\n  tempo:\n    image: \'grafana/tempo:2.10.11@sha256:0123456789abcdef\'\n  loki:\n    image: grafana/loki:3.7.11' \
  $'services:\n  tempo:\n    image: "grafana/tempo:3.1.2@sha256:fedcba9876543210" # upgraded\n  loki:\n    image: grafana/loki:3.7.11' \
  "Grafana Tempo 2 -> 3"

# --- both majors crossing together: single warning names both and evidence is preserved ----------
assert_auto_quiesce "Registry 2->3 + Tempo 2->3" \
  $'services:\n  registry:\n    image: registry:2.8.3\n  tempo:\n    image: "grafana/tempo:2.10.11"' \
  $'services:\n  registry:\n    image: \'registry:3.1.4\'\n  tempo:\n    image: grafana/tempo:3.1.2 # upgraded' \
  "Distribution Registry 2 -> 3 and Grafana Tempo 2 -> 3"

# --- missing/unreadable compose cannot be inspected: fail before services, restore previous ------
for mode in missing directory; do
  reset_state
  NEW_COMPOSE_MODE="$mode"
  WAIT_RC=0 HEALTH_RC=0
  run_update --version v0.23.0
  [ "$UPDATE_RC" != 0 ] || fail "uninspectable compose ($mode) update should exit non-zero"
  grep -q 'could not inspect compose images' "$UPDATE_OUT" || fail "uninspectable compose ($mode) warning missing: $(cat "$UPDATE_OUT")"
  grep -q 'restoring the previous bundle without starting services' "$UPDATE_OUT" || fail "uninspectable compose ($mode) restore notice missing: $(cat "$UPDATE_OUT")"
  grep -q '^restore_prev_bundle$' "$CALLS" || fail "uninspectable compose ($mode) did not restore previous bundle: $(cat "$CALLS")"
  if grep -Eq 'pull_images|wait_healthy|health_check|compose |do_restore|after_update_images' "$CALLS"; then
    fail "uninspectable compose ($mode) started or changed services: $(cat "$CALLS")"
  fi
  [ "$(env_get FOREST_VERSION)" = v0.22.0 ] || fail "uninspectable compose ($mode) changed FOREST_VERSION to $(env_get FOREST_VERSION)"
  [ "$(cat "$FOREST_DIR/deploy/compose.yml")" = "old compose" ] || fail "uninspectable compose ($mode) did not restore previous deploy"
  [ "$(cat "$FOREST_DIR/observability/marker")" = "old marker" ] || fail "uninspectable compose ($mode) did not restore previous observability"
  [ ! -s "$NEW_CTL" ] || fail "uninspectable compose ($mode) ran the new forest-ctl: $(cat "$NEW_CTL")"
done
pass "missing/unreadable compose fails before any service starts and restores the previous bundle/version"

# --- ordinary patch/minor images still auto-restore; unrelated image values do not trigger ------
reset_state
old_compose=$'services:
  registry:
    image: registry:2.8.3
  tempo:
    image: grafana/tempo:2.10.11
  grafana:
    image: grafana/grafana:13.2.8
  other:
    image: myregistry:2.8.3
  nested:
    image: example/registry:2.8.3
  # image: grafana/tempo:2.10.11
  command_note: ["echo", "registry:2.8.3"]'
printf '%s\n' "$old_compose" > "$FOREST_DIR/deploy/compose.yml"
NEW_COMPOSE=$'services:
  registry:
    image: registry:2.8.4
  tempo:
    image: grafana/tempo:2.10.12
  grafana:
    image: grafana/grafana:13.4.0
  other:
    image: myregistry:3.1.4
  nested:
    image: example/registry:3.1.4
  # image: registry:3.1.4
  command_note: ["echo", "registry:3.1.4"]'
WAIT_RC=1 HEALTH_RC=1
run_update --version v0.23.0
[ "$UPDATE_RC" != 0 ] || fail "ordinary failed update should exit non-zero"
if grep -q 'UNSAFE HOT ROLLBACK' "$UPDATE_OUT"; then
  fail "ordinary patch/minor update unexpectedly disabled auto rollback: $(cat "$UPDATE_OUT")"
fi
grep -q '^restore_prev_bundle$' "$CALLS" || fail "ordinary patch/minor did not restore the previous bundle: $(cat "$CALLS")"
grep -q "do_restore $LAST_BACKUP 0 1" "$CALLS" || fail "ordinary patch/minor did not restore the pre-update backup: $(cat "$CALLS")"
if grep -q 'compose stop' "$CALLS"; then fail "ordinary patch/minor unexpectedly used the quiesce-only path"; fi
[ "$(env_get FOREST_VERSION)" = v0.22.0 ] || fail "ordinary patch/minor did not restore FOREST_VERSION: $(env_get FOREST_VERSION)"
[ "$(cat "$FOREST_DIR/deploy/compose.yml")" = "$old_compose" ] || fail "ordinary patch/minor did not restore previous deploy bundle"
grep -q 'rolling back to v0.22.0' "$UPDATE_OUT" || fail "ordinary patch/minor rollback message missing: $(cat "$UPDATE_OUT")"
pass "ordinary patch/minor updates still auto-restore and unrelated images/comments do not trigger"

# --- no-auto-rollback on failed health: quiesce only, preserve evidence, no older services ------
reset_state
WAIT_RC=1
run_update --version v0.23.0 --no-auto-rollback
[ "$UPDATE_RC" != 0 ] || fail "--no-auto-rollback failed update should exit non-zero"
grep -q 'compose logs version=v0.23.0 args=logs --tail=200 control-plane' "$CALLS" || fail "no-auto did not print failure logs: $(cat "$CALLS")"
grep -q 'compose ps version=v0.23.0' "$CALLS" || fail "no-auto did not preserve compose ps evidence"
grep -q 'compose stop version=v0.23.0 args=stop --timeout 180' "$CALLS" || fail "no-auto did not quiesce the upgraded stack: $(cat "$CALLS")"
if grep -Eq 'restore_prev_bundle|do_restore|compose other|compose up' "$CALLS"; then
  fail "no-auto rollback touched/started older services: $(cat "$CALLS")"
fi
[ "$(env_get FOREST_VERSION)" = v0.23.0 ] || fail "no-auto should preserve target FOREST_VERSION, got $(env_get FOREST_VERSION)"
[ "$(cat "$FOREST_DIR/deploy/compose.yml")" = "new compose v0.23.0" ] || fail "no-auto did not preserve target deploy bundle"
[ "$(cat "$FOREST_DIR/deploy.prev/compose.yml")" = "old compose" ] || fail "no-auto did not preserve previous deploy bundle evidence"
[ "$(cat "$FOREST_DIR/observability.prev/marker")" = "old marker" ] || fail "no-auto did not preserve previous observability evidence"
[ -f "$LAST_BACKUP" ] || fail "pre-update backup missing"
grep -q 'NO AUTOMATIC ROLLBACK' "$UPDATE_OUT" || fail "no-auto warning missing: $(cat "$UPDATE_OUT")"
grep -q "Evidence: update log $HOST/update-" "$UPDATE_OUT" || fail "evidence log path not printed: $(cat "$UPDATE_OUT")"
grep -q "Pre-update backup: $LAST_BACKUP" "$UPDATE_OUT" || fail "backup path not printed: $(cat "$UPDATE_OUT")"
grep -q 'cold rollback' "$UPDATE_OUT" || fail "cold rollback instructions missing: $(cat "$UPDATE_OUT")"
grep -q 'stub control-plane failure log' "$UPDATE_OUT" || fail "failure logs not preserved in output: $(cat "$UPDATE_OUT")"
log="$(latest_log)"
if [ -z "$log" ] || [ ! -f "$log" ]; then fail "update evidence log missing"; fi
if ! { grep -q 'NO AUTOMATIC ROLLBACK' "$log" && grep -q 'cold rollback' "$log"; }; then
  fail "evidence log missing failure/instructions: $(cat "$log")"
fi
[ "$(cat "$NEW_CTL")" = "new ctl: ensure-host" ] || fail "new forest-ctl did not run ensure-host: $(cat "$NEW_CTL")"
pass "--no-auto-rollback failed health quiesces upgraded stack without starting older services"

# --- no-auto-rollback with --skip-backup still quiesces and preserves cold-backup instructions ---
reset_state
WAIT_RC=1
run_update --version v0.23.0 --no-auto-rollback --skip-backup
[ "$UPDATE_RC" != 0 ] || fail "--skip-backup no-auto failed update should exit non-zero"
if grep -q 'cmd_backup' "$CALLS"; then fail "--skip-backup still ran cmd_backup"; fi
grep -q 'compose stop version=v0.23.0 args=stop --timeout 180' "$CALLS" || fail "--skip-backup no-auto did not quiesce"
if grep -Eq 'restore_prev_bundle|do_restore' "$CALLS"; then fail "--skip-backup no-auto rolled back: $(cat "$CALLS")"; fi
[ "$(env_get FOREST_VERSION)" = v0.23.0 ] || fail "--skip-backup no-auto changed FOREST_VERSION"
grep -q 'No pre-update backup was taken (--skip-backup)' "$UPDATE_OUT" || fail "--skip-backup no-auto instruction missing: $(cat "$UPDATE_OUT")"
pass "--no-auto-rollback --skip-backup quiesces safely and points to separate cold backups"

# --- no-auto-rollback stop failure falls back to compose kill, still no older services ---------
reset_state
WAIT_RC=1 STOP_RC=1 KILL_RC=0
run_update --version v0.23.0 --no-auto-rollback --skip-backup
[ "$UPDATE_RC" != 0 ] || fail "no-auto stop failure should still exit non-zero"
grep -q 'compose stop version=v0.23.0 args=stop --timeout 180' "$CALLS" || fail "stop fallback did not try compose stop"
grep -q 'compose kill version=v0.23.0 args=kill' "$CALLS" || fail "stop fallback did not kill remaining upgraded containers: $(cat "$CALLS")"
if grep -Eq 'restore_prev_bundle|do_restore' "$CALLS"; then fail "stop fallback started/restored older services: $(cat "$CALLS")"; fi
[ "$(env_get FOREST_VERSION)" = v0.23.0 ] || fail "stop fallback changed FOREST_VERSION"
grep -q 'forcing remaining upgraded containers down' "$UPDATE_OUT" || fail "stop fallback warning missing: $(cat "$UPDATE_OUT")"
pass "--no-auto-rollback falls back to compose kill when stop fails"

# --- pre-start pull failure keeps existing behavior even with --no-auto-rollback ----------------
reset_state
PULL_RC=1
run_update --version v0.23.0 --no-auto-rollback
[ "$UPDATE_RC" != 0 ] || fail "pre-start pull failure should exit non-zero"
if grep -q 'wait_healthy' "$CALLS"; then fail "pre-start failure should not start/wait services: $(cat "$CALLS")"; fi
if grep -Eq 'compose stop|do_restore' "$CALLS"; then fail "pre-start failure should not quiesce/restore: $(cat "$CALLS")"; fi
grep -q '^restore_prev_bundle$' "$CALLS" || fail "pre-start pull failure did not restore previous bundle"
[ "$(env_get FOREST_VERSION)" = v0.22.0 ] || fail "pre-start pull failure did not restore FOREST_VERSION"
[ "$(cat "$FOREST_DIR/deploy/compose.yml")" = "old compose" ] || fail "pre-start pull failure left target deploy bundle"
grep -q 'pulling images for v0.23.0 failed; nothing was changed' "$UPDATE_OUT" || fail "pre-start failure message changed: $(cat "$UPDATE_OUT")"
pass "pre-start pull failure preserves existing restore behavior with --no-auto-rollback"

# --- normal success with --no-auto-rollback ------------------------------------------------------
reset_state
WAIT_RC=0 HEALTH_RC=0
run_update --version v0.23.0 --no-auto-rollback
[ "$UPDATE_RC" = 0 ] || fail "successful update failed: $(cat "$UPDATE_OUT")"
grep -q 'after_update_images v0.22.0 v0.23.0' "$CALLS" || fail "success path did not finish after_update_images: $(cat "$CALLS")"
grep -q '^agents_hint$' "$CALLS" || fail "success path did not run agents_hint"
if grep -Eq 'restore_prev_bundle|do_restore|compose stop' "$CALLS"; then fail "success path touched rollback paths: $(cat "$CALLS")"; fi
[ "$(env_get FOREST_VERSION)" = v0.23.0 ] || fail "success path did not keep target version"
[ "$(cat "$FOREST_DIR/deploy/compose.yml")" = "new compose v0.23.0" ] || fail "success path missing target bundle"
pass "normal successful update path is unchanged with --no-auto-rollback"

echo "update rollback regression checks passed"