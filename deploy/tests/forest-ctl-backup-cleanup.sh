#!/usr/bin/env bash
# shellcheck disable=SC2317,SC2329,SC2015,SC2126,SC2154,SC2034  # stubs (compose, docker, systemctl) are called by the sourced forest-ctl
# Scripted regression test for the DR temporary workdirs in forest-ctl: successful encrypted backups and a failed
# pg_dump leave no .forest.*, *.tmp, *.ct or backup error files behind; scheduled backups and drills clean their own
# subshell-local list without removing the parent's entries; cleanup is idempotent and handles paths with spaces and
# glob characters; unrelated files are kept. Docker, compose and systemd are stubbed; no services or installer run.
#   deploy/tests/forest-ctl-backup-cleanup.sh
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=/dev/null
. "$here/lib/harness.sh"
work=""
init_workdir forest-ctl-backup-cleanup

export FOREST_DIR="$work/forest" FOREST_CTL_SOURCED=1 FOREST_SYSTEMD_DIR="$work/systemd"
export TMPDIR="$work/tmp"
mkdir -p "$FOREST_DIR/deploy" "$FOREST_DIR/dr" "$TMPDIR"
printf 'services: {}\n' > "$FOREST_DIR/deploy/compose.yml"
printf 'FOREST_DOMAIN=forest.example.com\nFOREST_VERSION=v0.22.0\n' > "$FOREST_DIR/.env"
printf 'FOREST_BACKUP_PASSPHRASE=correct horse battery staple\nFOREST_BACKUP_KEEP=14\n' > "$FOREST_DIR/dr/dr.env"
chmod 600 "$FOREST_DIR/dr/dr.env"

load_forest_ctl
trap_workdir cleanup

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

# --- no intermediate plaintext/ciphertext staging & uncompressed outer tar ---------------------
TMP_LIST=()
rm -f -- "$BACKUP_DIR"/forest-backup-*
seal_seen="$work/seal.seen"; rm -f -- "$seal_seen"
eval "$(declare -f hmac_sha256 | sed '1s/hmac_sha256/saved_hmac_sha256/')"
hmac_sha256() {
  local bad_stage fdr_tmp
  if [ -d "$BACKUP_DIR" ]; then
    bad_stage="$(find "$BACKUP_DIR" -maxdepth 1 \( -name '*.ct' -o -name '*.tar.tmp' -o -name '*.tar.gz.tmp' \) -print)"
    [ -z "$bad_stage" ] || { printf 'FAIL: unexpected staging files during dr_seal: %s\n' "$bad_stage" >&2; return 1; }
    fdr_tmp="$(find "$BACKUP_DIR" -maxdepth 1 -name '*.fdr.tmp' -print | wc -l | tr -d ' ')"
    [ "$fdr_tmp" = 1 ] || { printf 'FAIL: expected 1 .fdr.tmp during dr_seal, found %s\n' "$fdr_tmp" >&2; return 1; }
    : > "$seal_seen"
  fi
  saved_hmac_sha256 "$@"
}
cmd_backup --label noamp --quiet 2>/dev/null || fail "streaming encrypted cmd_backup failed"
restore_hmac="$(declare -f saved_hmac_sha256 | sed '1s/saved_hmac_sha256/hmac_sha256/')"
unset -f hmac_sha256 saved_hmac_sha256
eval "$restore_hmac"
unset restore_hmac
[ -f "$seal_seen" ] || fail "dr_seal never ran hmac_sha256 during cmd_backup"
noamp_fdr="$(find "$BACKUP_DIR" -maxdepth 1 -type f -name 'forest-backup-*-noamp.fdr' | head -1)"
[ -n "$noamp_fdr" ] && is_sealed "$noamp_fdr" || fail "missing sealed noamp backup"
FOREST_DR_PASS='correct horse battery staple' dr_open "$noamp_fdr" "$work/noamp.tar"
[ "$(dd if="$work/noamp.tar" bs=1 count=2 2>/dev/null | hex_of)" != 1f8b ] || fail "outer archive inside .fdr was gzipped"
mkdir -p "$work/ext-noamp"
extract_backup "$noamp_fdr" "$work/ext-noamp"
[ -s "$work/ext-noamp/db.dump" ] && grep -q 'backup_name=.*-noamp$' "$work/ext-noamp/manifest" || fail "extracted .fdr lacks db.dump or manifest"
cleanup
clean_leftovers
pass "encrypted backups stream straight into dr_seal (no .ct or plaintext outer archive) with an uncompressed outer tar"

# --- $work removed and retention run before s3_upload (including upload failure & safety) -------
cp "$FOREST_DIR/.env" "$work/env.saved"
eval "$(declare -f s3_upload | sed '1s/s3_upload/saved_s3_upload/')"
upload_seen="$work/upload.seen"
s3_upload() {
  local file="$1" left tmp_left count
  left="$(find "$BACKUP_DIR" -maxdepth 1 -name '.forest.*' -print)"
  [ -z "$left" ] || { printf 'FAIL: workdir still existed during s3_upload: %s\n' "$left" >&2; return 1; }
  tmp_left="$(find "$BACKUP_DIR" -maxdepth 1 \( -name '*.tmp' -o -name '*.ct' \) -print)"
  [ -z "$tmp_left" ] || { printf 'FAIL: temp files still existed during s3_upload: %s\n' "$tmp_left" >&2; return 1; }
  [ -f "$file" ] || { printf 'FAIL: new backup %s missing at s3_upload time\n' "$file" >&2; return 1; }
  count="$(find "$BACKUP_DIR" -maxdepth 1 -type f -name 'forest-backup-*' ! -name '*.sha256' ! -name '*.tmp' | wc -l | tr -d ' ')"
  printf '%s|%s\n' "$file" "$count" > "$upload_seen"
  if [ "${S3_UPLOAD_FAIL:-0}" = 1 ]; then die "simulated upload failure"; fi
  return 0
}

TMP_LIST=()
rm -f -- "$BACKUP_DIR"/forest-backup-* "$upload_seen"
env_set FOREST_BACKUP_KEEP 2
: > "$BACKUP_DIR/forest-backup-20200101T000000Z-old.fdr"
: > "$BACKUP_DIR/forest-backup-20200102T000000Z-old.fdr"
cmd_backup --label retain-ok --quiet 2>/dev/null || fail "cmd_backup with retention failed"
[ -f "$upload_seen" ] || fail "s3_upload hook did not run"
[ "$(cut -d'|' -f2 "$upload_seen")" = 2 ] || fail "expected 2 backups before s3_upload, got $(cat "$upload_seen")"
[ ! -e "$BACKUP_DIR/forest-backup-20200101T000000Z-old.fdr" ] || fail "oldest backup was not pruned before s3_upload"
[ -f "$BACKUP_DIR/forest-backup-20200102T000000Z-old.fdr" ] || fail "second backup was pruned unexpectedly"
cleanup

TMP_LIST=()
rm -f -- "$BACKUP_DIR"/forest-backup-* "$upload_seen"
: > "$BACKUP_DIR/forest-backup-20200102T000000Z-old.fdr"
: > "$BACKUP_DIR/forest-backup-20200103T000000Z-old.fdr"
(S3_UPLOAD_FAIL=1 cmd_backup --label upload-fail --quiet >/dev/null 2>&1) && fail "cmd_backup ignored failing s3_upload"
[ -f "$upload_seen" ] || fail "s3_upload hook did not run on failing upload"
[ "$(cut -d'|' -f2 "$upload_seen")" = 2 ] || fail "expected 2 backups before failing s3_upload, got $(cat "$upload_seen")"
[ ! -e "$BACKUP_DIR/forest-backup-20200102T000000Z-old.fdr" ] || fail "oldest backup was not pruned when s3_upload failed"
[ -f "$BACKUP_DIR/forest-backup-20200103T000000Z-old.fdr" ] || fail "newer backup was pruned on failing s3_upload"
cleanup
clean_leftovers

# Retention safety: KEEP=0 and KEEP=1 with a future-timestamped archive never delete the backup just created.
TMP_LIST=()
rm -f -- "$BACKUP_DIR"/forest-backup-* "$upload_seen"
env_set FOREST_BACKUP_KEEP 0
cmd_backup --label keep-zero --quiet 2>/dev/null || fail "cmd_backup with KEEP=0 failed"
keep_zero_out="$(cut -d'|' -f1 "$upload_seen")"
[ -f "$keep_zero_out" ] || fail "KEEP=0 deleted the just-created backup"
cleanup

TMP_LIST=()
rm -f -- "$BACKUP_DIR"/forest-backup-* "$upload_seen"
env_set FOREST_BACKUP_KEEP 1
: > "$BACKUP_DIR/forest-backup-20991231T000000Z-future.fdr"
cmd_backup --label keep-future --quiet 2>/dev/null || fail "cmd_backup with future backup failed"
keep_future_out="$(cut -d'|' -f1 "$upload_seen")"
[ -f "$keep_future_out" ] && [ -f "$BACKUP_DIR/forest-backup-20991231T000000Z-future.fdr" ] || fail "retention deleted the just-created backup alongside a future-dated archive"
cleanup
clean_leftovers
pass "work is deleted and retention runs before s3_upload (also on upload failure) without ever deleting the new backup"

# --- unencrypted backup writes .tar, runs retention before s3_upload, and extracts .tar/.tar.gz -
mv "$DR_FILE" "$work/dr.env.saved"
TMP_LIST=()
rm -f -- "$BACKUP_DIR"/forest-backup-* "$upload_seen"
env_set FOREST_BACKUP_KEEP 1
: > "$BACKUP_DIR/forest-backup-20200101T000000Z-old.tar"
cmd_backup --label plain --quiet 2>/dev/null || fail "unencrypted cmd_backup failed"
[ -f "$upload_seen" ] && [ "$(cut -d'|' -f2 "$upload_seen")" = 1 ] || fail "unencrypted retention did not run before s3_upload: $(cat "$upload_seen")"
[ ! -e "$BACKUP_DIR/forest-backup-20200101T000000Z-old.tar" ] || fail "old unencrypted backup was not pruned"
plain_tar="$(find "$BACKUP_DIR" -maxdepth 1 -type f -name 'forest-backup-*-plain.tar' | head -1)"
[ -n "$plain_tar" ] && [ "$(file_mode "$plain_tar")" = 600 ] || fail "missing or wrong-mode unencrypted .tar: $plain_tar"
[ "$(dd if="$plain_tar" bs=1 count=2 2>/dev/null | hex_of)" != 1f8b ] || fail "unencrypted backup .tar was gzipped"
mkdir -p "$work/ext-plain" "$work/ext-legacy"
extract_backup "$plain_tar" "$work/ext-plain" 2>/dev/null || fail "extract_backup failed on .tar"
[ -s "$work/ext-plain/db.dump" ] && [ -f "$work/ext-plain/manifest" ] || fail "extracted .tar lacks db.dump or manifest"
tar -C "$work/ext-plain" -czf "$work/legacy.tar.gz" .
extract_backup "$work/legacy.tar.gz" "$work/ext-legacy" 2>/dev/null || fail "extract_backup failed on legacy .tar.gz"
[ -s "$work/ext-legacy/db.dump" ] && [ -f "$work/ext-legacy/manifest" ] || fail "extracted legacy .tar.gz lacks db.dump or manifest"
mv "$work/dr.env.saved" "$DR_FILE"
cp "$work/env.saved" "$FOREST_DIR/.env"
restore_s3_upload="$(declare -f saved_s3_upload | sed '1s/saved_s3_upload/s3_upload/')"
unset -f s3_upload saved_s3_upload
eval "$restore_s3_upload"
unset restore_s3_upload
cleanup
clean_leftovers
pass "unencrypted backups write uncompressed .tar (mode 0600), prune before upload, and extract_backup reads both .tar and legacy .tar.gz"

# --- large (> 1 MB) streamed dr_seal / dr_open round-trip (catches ct_salt SIGPIPE / dd bugs) ---
dd if=/dev/urandom of="$work/large.bin" bs=1024 count=1536 2>/dev/null
FOREST_DR_PASS='correct horse battery staple' dr_seal - "$work/large.fdr" forest-backup-large 20261010T000000Z < "$work/large.bin"
FOREST_DR_PASS='correct horse battery staple' dr_open "$work/large.fdr" "$work/large.out" forest-backup-large
cmp -s "$work/large.bin" "$work/large.out" || fail "large (>1 MB) streamed dr_seal/dr_open round-trip differed"
clean_leftovers
pass "large (>1 MB) streamed dr_seal/dr_open round-trips byte-for-byte with no .ct file or SIGPIPE"
