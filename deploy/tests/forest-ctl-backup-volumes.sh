#!/usr/bin/env bash
# shellcheck disable=SC2317,SC2329,SC2034  # stubs (compose, docker, hostname) are called by the sourced forest-ctl
# Scripted regression test for volume archiving in forest-ctl:
# - cmd_backup passes --log-driver=none on every volume-tar docker run call;
# - app-storage excludes ./forest/artifacts by default (include_artifacts=0 in manifest) and includes it with
#   --include-artifacts or FOREST_BACKUP_ARTIFACTS=1 (include_artifacts=1);
# - archive_volume accepts GNU tar exit 1 (live file changed/removed) while still aborting on tar exit >= 2 or
#   direct docker failures.
#   deploy/tests/forest-ctl-backup-volumes.sh
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=/dev/null
. "$here/lib/harness.sh"
work=""
init_workdir forest-ctl-backup-volumes

export FOREST_DIR="$work/forest" FOREST_CTL_SOURCED=1
export TMPDIR="$work/tmp"
mkdir -p "$FOREST_DIR/deploy" "$FOREST_DIR/dr" "$TMPDIR"
printf 'services: {}\n' > "$FOREST_DIR/deploy/compose.yml"
printf 'FOREST_DOMAIN=forest.example.com\nFOREST_VERSION=v1.4.4\n' > "$FOREST_DIR/.env"
: > "$FOREST_DIR/dr/dr.env"
chmod 600 "$FOREST_DIR/dr/dr.env"

load_forest_ctl
trap_workdir cleanup

compose() {
  case "$*" in
    "ps --services --status running") printf 'postgres\n' ;;
    "exec -T postgres pg_dump"*) printf 'PGDMP-fake-dump\n' ;;
    "exec -T postgres psql"*) ;;
    "config --format json") printf '{}' ;;
  esac
  return 0
}
hostname() { printf 'forest-test-host\n'; }

docker_log="$work/docker.log"
docker() {
  printf '%s\n' "$*" >> "$docker_log"
  if [ "${1:-}" = version ]; then printf '27.0.0\n'; return 0; fi
  if [ "${1:-}" = run ]; then
    if [ "${DOCKER_FAIL:-0}" = 1 ]; then return 1; fi
    tar -C "$work/empty-vol" -czf - .
    return 0
  fi
  return 0
}
mkdir -p "$work/empty-vol"

manifest_field() { # manifest_field ARCHIVE KEY
  local dir="$work/m"
  rm -rf "$dir"; mkdir -p "$dir"
  tar -xf "$1" -C "$dir" ./manifest
  sed -n "s/^$2=//p" "$dir/manifest"
}

# --- default backup: --log-driver=none everywhere, ./forest/artifacts excluded on app-storage ---
: > "$docker_log"
cmd_backup --label default --quiet 2>/dev/null || fail "default cmd_backup failed"
run_lines="$(grep '^run ' "$docker_log")"
[ -n "$run_lines" ] || fail "no docker run calls recorded"
[ "$(grep -c '^run ' "$docker_log")" = "$(grep -c '^run --rm --log-driver=none ' "$docker_log")" ] \
  || fail "a volume-tar docker run omitted --log-driver=none: $run_lines"
grep -q 'forest_app-storage:/data:ro.*--exclude=\./forest/artifacts' "$docker_log" \
  || fail "default app-storage backup did not exclude ./forest/artifacts: $run_lines"
grep -qE 'forest_(forest-ca|caddy-data|edge-pki):/data:ro.*--exclude=\./forest/artifacts' "$docker_log" \
  && fail "non-app-storage volume got artifact exclusion: $run_lines"
arc="$(find "$BACKUP_DIR" -maxdepth 1 -type f -name 'forest-backup-*-default.tar' | head -1)"
[ "$(manifest_field "$arc" include_artifacts)" = 0 ] || fail "manifest include_artifacts != 0"
pass "default cmd_backup sets --log-driver=none and excludes ./forest/artifacts only on app-storage"

# --- --include-artifacts flag ---
: > "$docker_log"
cmd_backup --label with-flag --include-artifacts --quiet 2>/dev/null || fail "cmd_backup --include-artifacts failed"
grep -q -- '--exclude=\./forest/artifacts' "$docker_log" && fail "--include-artifacts still excluded artifacts"
arc="$(find "$BACKUP_DIR" -maxdepth 1 -type f -name 'forest-backup-*-with-flag.tar' | head -1)"
[ "$(manifest_field "$arc" include_artifacts)" = 1 ] || fail "manifest include_artifacts != 1 with flag"
pass "cmd_backup --include-artifacts includes ./forest/artifacts and records include_artifacts=1"

# --- FOREST_BACKUP_ARTIFACTS=1 setting ---
dr_set FOREST_BACKUP_ARTIFACTS 1
: > "$docker_log"
cmd_backup --label with-env --quiet 2>/dev/null || fail "cmd_backup with FOREST_BACKUP_ARTIFACTS=1 failed"
grep -q -- '--exclude=\./forest/artifacts' "$docker_log" && fail "FOREST_BACKUP_ARTIFACTS=1 still excluded artifacts"
arc="$(find "$BACKUP_DIR" -maxdepth 1 -type f -name 'forest-backup-*-with-env.tar' | head -1)"
[ "$(manifest_field "$arc" include_artifacts)" = 1 ] || fail "manifest include_artifacts != 1 with DR setting"
dr_set FOREST_BACKUP_ARTIFACTS 0
pass "FOREST_BACKUP_ARTIFACTS=1 includes ./forest/artifacts and records include_artifacts=1"

# --- docker run failure (exit 1) is NOT swallowed ---
DOCKER_FAIL=1
(cmd_backup --label docker-fail --quiet >/dev/null 2>&1) && fail "direct docker run exit 1 was swallowed"
unset DOCKER_FAIL
[ -z "$(find "$BACKUP_DIR" -maxdepth 1 -name '*docker-fail*' -print -quit)" ] || fail "failed docker run left an archive"
pass "a direct docker run exit 1 still fails cmd_backup"

# --- run the real archive_volume inner sh -c script with GNU tar ---
data_dir="$work/data"
mkdir -p "$data_dir/forest/artifacts/org1/site1" "$data_dir/forest/other"
printf 'big-artifact' > "$data_dir/forest/artifacts/org1/site1/b1.tar.gz"
printf 'keep-me' > "$data_dir/forest/other/keep.txt"
printf 'app-data' > "$data_dir/app.txt"

run_real_tar() { # run_real_tar VOL OUT [TAR_ARGS...] : execute archive_volume's exact container sh command against $DATA_SRC
  docker() {
    local args=("$@") idx=0 script=""
    while [ "$idx" -lt "${#args[@]}" ]; do
      if [ "${args[$idx]}" = "sh" ] && [ "${args[$((idx + 1))]:-}" = "-c" ]; then
        script="${args[$((idx + 2))]}"
        script="${script//-C \/data/-C \"$DATA_SRC\"}"
        idx=$((idx + 3))
        sh -c "$script" "${args[@]:$idx}"
        return $?
      fi
      idx=$((idx + 1))
    done
    return 99
  }
  archive_volume "$@"
}

DATA_SRC="$data_dir" run_real_tar app-storage "$work/excluded.tar.gz" --exclude=./forest/artifacts 2>"$work/ex.err" \
  || fail "real tar with exclude failed: $(cat "$work/ex.err")"
listing="$(tar -tzf "$work/excluded.tar.gz")"
grep -q 'forest/artifacts' <<<"$listing" && fail "archive still contains forest/artifacts: $listing"
grep -q '^\./forest/other/keep\.txt$' <<<"$listing" || fail "archive lost forest/other/keep.txt: $listing"
grep -q '^\./app\.txt$' <<<"$listing" || fail "archive lost app.txt: $listing"
pass "real archive_volume excludes ./forest/artifacts while keeping all other volume data"

# Fatal tar error (exit 2: missing directory) still fails hard.
(DATA_SRC="$work/does-not-exist" run_real_tar app-storage "$work/missing.tar.gz" >/dev/null 2>&1) \
  && fail "fatal tar exit 2 (missing dir) was swallowed"
pass "fatal tar exit 2 still aborts archive_volume"

# Live file change (GNU tar exit 1) exits 0, keeps a valid archive, and logs the warning on stderr.
if command -v python3 >/dev/null 2>&1; then
  mut_dir="$work/mut"
  mkdir -p "$mut_dir"
  python3 - "$mut_dir/growing" <<'PY'
import sys
with open(sys.argv[1], "wb") as f:
    f.write(b"a" * (4 * 1024 * 1024))
PY
  stop_file="$work/stop-writer"
  rm -f "$stop_file"
  (
    while [ ! -f "$stop_file" ]; do
      printf 'bbbbbbbbbbbbbbbb' >> "$mut_dir/growing"
    done
  ) &
  writer_pid=$!
  rc=0
  DATA_SRC="$mut_dir" run_real_tar app-storage "$work/live.tar.gz" 2>"$work/live.err" || rc=$?
  : > "$stop_file"
  wait "$writer_pid" 2>/dev/null || true
  [ "$rc" = 0 ] || fail "archive_volume failed on live file change (rc=$rc): $(cat "$work/live.err")"
  tar -tzf "$work/live.tar.gz" >/dev/null 2>&1 || fail "archive produced during live write is not valid gzip tar"
  grep -q 'changed while archiving' "$work/live.err" || fail "expected stderr notice for tar exit 1 (note: write may not have raced tar): $(cat "$work/live.err")"
  pass "live file change (GNU tar exit 1) produces a valid archive, logs a notice, and exits 0"
fi
