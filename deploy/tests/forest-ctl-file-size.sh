#!/usr/bin/env bash
# shellcheck disable=SC2317,SC2329,SC2034,SC2154  # stubs (wc, stat, compose, docker, hostname) and sourced vars (TMP_LIST, DR_STATE, DR_JSON)
# Regression test for file_size() and dr_open() in forest-ctl: file sizes come from stat metadata instead of
# streaming files through wc -c (including multi-GB sparse files, symlinks, spaces and leading dashes); missing
# files and broken symlinks fail cleanly without falling through to Linux stat -f; BSD stat -L -f %z works as a
# fallback; cmd_backup records backup_size without calling wc; dr_open measures the ciphertext without calling
# wc across the full archive. Docker, compose and systemd are stubbed or unused.
#   deploy/tests/forest-ctl-file-size.sh
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=/dev/null
. "$here/lib/harness.sh"
work=""
init_workdir forest-ctl-file-size

export FOREST_DIR="$work/forest" FOREST_CTL_SOURCED=1
export TMPDIR="$work/tmp"
mkdir -p "$FOREST_DIR/deploy" "$FOREST_DIR/dr" "$TMPDIR"
printf 'services: {}\n' > "$FOREST_DIR/deploy/compose.yml"
printf 'FOREST_DOMAIN=forest.example.com\nFOREST_VERSION=v0.22.0\n' > "$FOREST_DIR/.env"
printf 'FOREST_BACKUP_PASSPHRASE=correct horse battery staple\nFOREST_BACKUP_KEEP=14\n' > "$FOREST_DIR/dr/dr.env"
chmod 600 "$FOREST_DIR/dr/dr.env"

load_forest_ctl
trap_workdir cleanup

# --- regular files, spaces, leading dash ---------------------------------------------------------
empty="$work/empty.bin"
: > "$empty"
small="$work/small.bin"
head -c 32 /dev/zero > "$small"
medium="$work/medium.bin"
head -c 12345 /dev/zero > "$medium"
spaced="$work/file with spaces.bin"
printf 'hello' > "$spaced"
dashed="$work/-leading-dash.bin"
printf '1234' > "$dashed"

[ "$(file_size "$empty")" = 0 ] || fail "empty file size: $(file_size "$empty")"
[ "$(file_size "$small")" = 32 ] || fail "32-byte file size: $(file_size "$small")"
[ "$(file_size "$medium")" = 12345 ] || fail "12345-byte file size: $(file_size "$medium")"
[ "$(file_size "$spaced")" = 5 ] || fail "spaced file size: $(file_size "$spaced")"
(cd "$work" && [ "$(file_size "-leading-dash.bin")" = 4 ]) || fail "leading-dash relative file size"
pass "file_size reports exact byte sizes for empty, regular, spaced and leading-dash files"

# --- symlink dereferencing -----------------------------------------------------------------------
link="$work/link-to-small"
ln -s "$small" "$link"
[ "${#small}" -ne 32 ] || fail "fixture target path length unexpectedly equals 32"
[ "$(file_size "$link")" = 32 ] || fail "symlink dereferenced size: $(file_size "$link")"
pass "file_size dereferences symlinks to report the target file size"

# --- missing file and broken symlink -------------------------------------------------------------
missing="$work/does-not-exist"
broken="$work/broken-link"
ln -s "$missing" "$broken"
for bad_path in "$missing" "$broken"; do
  out="$work/bad.out"
  err="$work/bad.err"
  if file_size "$bad_path" >"$out" 2>"$err"; then
    fail "file_size unexpectedly succeeded on $bad_path"
  fi
  [ ! -s "$out" ] || fail "file_size printed stdout on $bad_path: $(cat "$out")"
  [ ! -s "$err" ] || fail "file_size printed stderr on $bad_path: $(cat "$err")"
done
pass "file_size fails quietly on missing files and broken symlinks"

# --- never calls wc, O(1) on a 7.97 GiB sparse file ----------------------------------------------
sparse="$work/sparse.fdr"
sparse_size=8557722010
if command -v truncate >/dev/null 2>&1; then
  truncate -s "$sparse_size" "$sparse"
else
  dd if=/dev/zero of="$sparse" bs=1 count=1 seek=$((sparse_size - 1)) 2>/dev/null
fi
(
  wc() { fail "file_size must not call wc"; }
  [ "$(file_size "$small")" = 32 ] || fail "file_size with wc blocked failed on regular file"
  [ "$(file_size "$link")" = 32 ] || fail "file_size with wc blocked failed on symlink"
  [ "$(file_size "$sparse")" = "$sparse_size" ] || fail "sparse file size mismatch"
) || exit 1
pass "file_size never invokes wc and reports a 7.97 GiB sparse file size via metadata"

# --- BSD stat -L -f %z fallback ------------------------------------------------------------------
(
  stat() {
    local arg
    for arg in "$@"; do
      if [ "$arg" = -c ]; then return 1; fi
    done
    if [ "$#" -eq 5 ] && [ "$1" = -L ] && [ "$2" = -f ] && [ "$3" = %z ] && [ "$4" = -- ] && [ "$5" = "$small" ]; then
      printf '4242\n'
      return 0
    fi
    fail "unexpected stat arguments: $*"
  }
  [ "$(file_size "$small")" = 4242 ] || fail "BSD stat fallback returned wrong size"
) || exit 1
pass "file_size falls back to BSD stat -L -f %z when stat -c is unavailable"

# --- cmd_backup records backup_size without calling wc -------------------------------------------
(
  wc_log="$work/backup-wc.log"
  : > "$wc_log"
  wc() {
    printf 'wc called: %s\n' "$*" >> "$wc_log"
    return 99
  }
  compose() {
    case "$*" in
      "ps --services --status running") printf 'postgres\n' ;;
      "exec -T postgres pg_dump"*) printf 'PGDMP-fake-dump\n' ;;
      "exec -T postgres psql"*) ;;
      "config --format json") printf '{}' ;;
    esac
    return 0
  }
  docker() {
    case "$*" in
      "version --format"*) printf '24.0.0\n' ;;
      "run "*) ;;
    esac
    return 0
  }
  hostname() { printf 'forest-test-host\n'; }
  TMP_LIST=()
  cmd_backup --label stat-size --quiet 2>/dev/null || fail "cmd_backup failed"
  cleanup
  [ ! -s "$wc_log" ] || fail "cmd_backup invoked wc: $(cat "$wc_log")"
  fdr="$(find "$FOREST_DIR/backups" -maxdepth 1 -type f -name 'forest-backup-*-stat-size.fdr' | head -1)"
  if [ -z "$fdr" ] || [ ! -f "$fdr" ]; then fail "cmd_backup did not create an .fdr archive"; fi
  want="$(file_size "$fdr")"
  grep -q "^backup_size=$want\$" "$DR_STATE" || fail "dr.state backup_size mismatch (want $want): $(cat "$DR_STATE")"
  grep -q "\"size_bytes\":$want" "$DR_JSON" || fail "dr.json size_bytes mismatch (want $want): $(cat "$DR_JSON")"
) || exit 1
pass "cmd_backup records backup_size in dr.state and dr.json without calling wc"

# --- dr_open uses file_size instead of full-file wc -c -------------------------------------------
plain="$work/payload.bin"
sealed="$work/payload.fdr"
opened="$work/opened.bin"
head -c 4096 /dev/zero > "$plain"
FOREST_DR_PASS='correct horse battery staple' dr_seal "$plain" "$sealed" forest-backup-stat 20261010T000000Z
(
  wc_violations="$work/dr-open-wc-violations.log"
  wc_in="$work/dr-open-wc.in"
  rm -f "$wc_violations"
  wc() {
    local arg n
    for arg in "$@"; do
      case "$arg" in
        -*) ;;
        *) printf 'wc called with file arg: %s\n' "$*" >> "$wc_violations"; return 99 ;;
      esac
    done
    cat > "$wc_in"
    n="$(stat -L -c %s -- "$wc_in" 2>/dev/null || stat -L -f %z -- "$wc_in")"
    if [ "$n" -gt 512 ]; then
      printf 'wc called on %s bytes of stdin (> 512): %s\n' "$n" "$*" >> "$wc_violations"
      return 99
    fi
    command wc "$@" < "$wc_in"
  }
  FOREST_DR_PASS='correct horse battery staple' dr_open "$sealed" "$opened" forest-backup-stat \
    || fail "dr_open failed with wc guard"
  [ ! -e "$wc_violations" ] || fail "dr_open ran wc on more than the header: $(cat "$wc_violations")"
  cmp -s "$plain" "$opened" || fail "dr_open output does not match plaintext"
) || exit 1
pass "dr_open verifies and decrypts using file_size without calling wc on the full archive"
