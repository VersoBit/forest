#!/usr/bin/env bash
# shellcheck disable=SC2317,SC2329,SC2015,SC2016  # stubs (compose, docker, systemctl) are called by the sourced forest-ctl
# Scripted regression test for the DR temporary workdirs in forest-ctl: successful encrypted backups and a failed
# pg_dump leave no .forest.*, *.tmp, *.ct or backup error files behind; scheduled backups and drills clean their own
# subshell-local list without removing the parent's entries; cleanup is idempotent and handles paths with spaces and
# glob characters; unrelated files are kept. Docker, compose and systemd are stubbed; no services or installer run.
#   deploy/tests/forest-ctl-backup-cleanup.sh
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
work="$(mktemp -d "${TMPDIR:-/tmp}/forest-ctl-backup-cleanup.XXXXXX")"
work="$(cd "$work" && pwd -P)"
trap 'rm -rf -- "$work"' EXIT
fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
pass() { printf 'ok - %s\n' "$*"; }

export FOREST_DIR="$work/forest" FOREST_CTL_SOURCED=1 FOREST_SYSTEMD_DIR="$work/systemd"
export TMPDIR="$work/tmp"
mkdir -p "$FOREST_DIR/deploy" "$FOREST_DIR/dr" "$TMPDIR"
printf 'services: {}\n' > "$FOREST_DIR/deploy/compose.yml"
printf 'FOREST_DOMAIN=forest.example.com\nFOREST_VERSION=v0.22.0\n' > "$FOREST_DIR/.env"
printf 'FOREST_BACKUP_PASSPHRASE=correct horse battery staple\nFOREST_BACKUP_KEEP=14\n' > "$FOREST_DIR/dr/dr.env"
chmod 600 "$FOREST_DIR/dr/dr.env"

# shellcheck source=/dev/null
. "$here/../forest-ctl"
trap 'cleanup; rm -rf -- "$work"' EXIT

compose_log="$work/compose.log"; : > "$compose_log"
compose() {
  printf '%s\n' "$*" >> "$compose_log"
  if [ "${DRILL_FAIL:-0}" = 1 ] && [ "$*" = "up -d --wait --wait-timeout 300 postgres valkey" ]; then return 1; fi
  case "$*" in
    "ps --services --status running") printf 'postgres\n' ;;
    "exec -T postgres pg_dump"*)
      if [ "${PG_DUMP_FAIL:-0}" = 1 ]; then return 2; fi
      printf 'PGDMP-fake-dump\n'
      ;;
    "exec -T postgres psql"*) ;;
    "config --format json") printf '{}' ;;
  esac
  return 0
}
docker_log="$work/docker.log"; : > "$docker_log"
docker() {
  printf '%s\n' "$*" >> "$docker_log"
  case "$*" in
    "version --format"*) printf '24.0.0\n' ;;
    "run "*) ;;
    "ps -aq --filter"*|"volume ls -q --filter"*|"network ls -q --filter"*) ;;
  esac
  return 0
}
systemctl_log="$work/systemctl.log"; : > "$systemctl_log"
systemctl() { printf '%s\n' "$*" >> "$systemctl_log"; return 0; }
s3_upload() { UPLOADED=0; return 0; }
hostname() { printf 'forest-test-host\n'; }

clean_leftovers() { # clean_leftovers : assert zero temporary artifacts under $work
  local leftover
  leftover="$(find "$work" \( -name '.forest.*' -o -name '.forest-backup-err.*' -o -name '*.tmp' -o -name '*.ct' \) -print 2>/dev/null | head -5)"
  [ -z "$leftover" ] || fail "temporary files left behind: $leftover"
}

# --- successful encrypted backup ---------------------------------------------------------------
TMP_LIST=()
cmd_backup --label clean --quiet 2>/dev/null || fail "cmd_backup failed"
fdr="$(find "$FOREST_DIR/backups" -maxdepth 1 -type f -name 'forest-backup-*-clean.fdr' | head -1)"
[ -n "$fdr" ] && is_sealed "$fdr" || fail "encrypted backup missing or not sealed: $fdr"
cleanup
clean_leftovers
pass "a successful encrypted backup registers its workdir, archive and ciphertext temps and cleanup removes them all"

# --- failed pg_dump (scheduled backup path) ---------------------------------------------------
PG_DUMP_FAIL=1 cmd_backup_scheduled --label pgdump-fail --quiet >/dev/null 2>&1 && fail "a failed pg_dump was reported as success"
unset PG_DUMP_FAIL
clean_leftovers
[ -z "$(find "$FOREST_DIR/backups" -maxdepth 1 -type f -name '*pgdump-fail*' -print -quit 2>/dev/null)" ] || fail "failed pg_dump left an archive"
grep -q '^failure_at=' "$FOREST_DIR/state/dr.state" || fail "the scheduled failure was not recorded"
pass "a failed pg_dump leaves no workdir, temp archive, ciphertext or backup error file (and records the failure)"

# --- scheduled backup child keeps the parent's list and cleans its own -------------------------
TMP_LIST=()
tmpdir parent_sched
printf 'keep\n' > "$parent_sched/keep"
printf 'unrelated\n' > "$TMPDIR/unrelated file"
mkdir -p "$TMPDIR/unrelated dir"
cmd_backup_scheduled --label nested --quiet 2>/dev/null || fail "nested scheduled backup failed"
[ -f "$parent_sched/keep" ] || fail "the scheduled backup child removed its parent's temporary directory"
[ -f "$TMPDIR/unrelated file" ] && [ -d "$TMPDIR/unrelated dir" ] || fail "unrelated files were removed"
extra="$(find "$BACKUP_DIR" "$TMPDIR" -name '.forest.*' -print 2>/dev/null | grep -vxF "$parent_sched" || true)"
[ -z "$extra" ] || fail "scheduled backup left child temporary paths: $extra"
cleanup
clean_leftovers
pass "a scheduled backup resets and cleans its own TMP_LIST/trap in the child without touching the parent's"

# --- drill child keeps the parent's list and cleans its own -----------------------------------
TMP_LIST=()
tmpdir parent_drill
printf 'keep\n' > "$parent_drill/keep"
rc=0
DRILL_FAIL=1 dr_drill --backup "$fdr" >/dev/null 2>&1 || rc=$?
[ "$rc" != 0 ] || fail "the stubbed drill should fail at postgres start"
[ -f "$parent_drill/keep" ] || fail "the drill child removed its parent's temporary directory"
[ ! -e "$FOREST_DIR/drill" ] || fail "the failed drill left its drill directory"
# dr_drill itself owns one fetched temp dir until its caller exits; everything created by the child must be gone.
left="$(find "$TMPDIR" -maxdepth 1 -mindepth 1 -name '.forest.*' -print | grep -vxF "$parent_drill" | wc -l | tr -d ' ')"
[ "$left" = 1 ] || fail "the drill left $left child temp dirs (want only dr_drill's own fetched dir): $(find "$TMPDIR" -name '.forest.*')"
cleanup
clean_leftovers
pass "a drill resets and cleans its own TMP_LIST/trap in the child and leaves only the caller's dirs until cleanup"

# --- cleanup quoting: spaces, globs, idempotent, unrelated files kept --------------------------
special="$work/special"
mkdir -p "$special/space dir" "$special/star*glob" "$special/match" "$special/keep"
printf 'x\n' > "$special/space dir/file with space"
printf 'x\n' > "$special/star*glob/file"
printf 'x\n' > "$special/match/literal"
printf 'x\n' > "$special/match/starXglob"
printf 'x\n' > "$special/match/indeed*glob"
printf 'x\n' > "$special/keep/other"
TMP_LIST=("$special/space dir" "$special/star*glob" "$special/match/starXglob" "$special/match/indeed*glob")
cleanup
[ ! -e "$special/space dir" ] && [ ! -e "$special/star*glob" ] || fail "spaced or glob-named temp dir survived cleanup"
[ ! -e "$special/match/starXglob" ] && [ ! -e "$special/match/indeed*glob" ] || fail "literal glob-name temp paths survived cleanup"
[ -f "$special/match/literal" ] && [ -f "$special/keep/other" ] || fail "cleanup removed files it did not register"
cleanup
[ ! -e "$special/space dir" ] || fail "second cleanup was not idempotent"
cleanup
clean_leftovers
pass "cleanup removes paths with spaces and literal glob characters exactly, is idempotent and keeps other files"
