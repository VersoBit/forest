#!/usr/bin/env bash
# shellcheck disable=SC2317,SC2329,SC2015,SC2016  # s3_list stub is called by the sourced forest-ctl
# Regression test for s3_backup_key named lookup on small and large listings under pipefail: a match near the start of
# a listing larger than the pipe buffer must not fail with SIGPIPE from an early grep -q exit. Docker, systemd and S3
# are not used: s3_list is stubbed with generated listings.
#   deploy/tests/forest-ctl-s3-listing.sh
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
work="$(mktemp -d "${TMPDIR:-/tmp}/forest-ctl-s3-listing.XXXXXX")"
work="$(cd "$work" && pwd -P)"
trap 'rm -rf -- "$work"' EXIT
fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
pass() { printf 'ok - %s\n' "$*"; }

export FOREST_DIR="$work/forest" FOREST_CTL_SOURCED=1
mkdir -p "$FOREST_DIR/dr"
printf 'FOREST_DOMAIN=forest.example.com\n' > "$FOREST_DIR/.env"

# shellcheck source=/dev/null
. "$here/../forest-ctl"

small="$work/small.list"
cat > "$small" <<'EOF'
forest/forest-backup-20260101T000000Z.fdr
forest/forest-backup-20260102T000000Z.fdr
forest/forest-backup-20260103T000000Z.fdr
forest/forest-backup-20260104T000000Z.fdr
EOF
large="$work/large.list"
first="forest-backup-202600001T000000Z"
last="forest-backup-202605000T000000Z"
for i in $(seq 1 5000); do printf 'forest/forest-backup-2026%05dT000000Z.fdr\n' "$i"; done > "$large"
[ "$(head -n 1 "$large")" = "forest/$first.fdr" ] || fail "test fixture first line"
[ "$(tail -n 1 "$large")" = "forest/$last.fdr" ] || fail "test fixture last line"
size="$(wc -c < "$large" | tr -d ' ')"
[ "$size" -gt 65536 ] || fail "large listing is only $size bytes (not above pipe capacity)"

LISTING="$small"
s3_list() { cat "$LISTING"; }
lookup() { # lookup REF : s3_backup_key REF with die output surfaced
  s3_backup_key "$1" 2>"$work/err" || fail "s3_backup_key $1 failed: $(cat "$work/err")"
}
[ "$(lookup forest-backup-20260101T000000Z)" = "forest/forest-backup-20260101T000000Z.fdr" ] || fail "small first"
[ "$(lookup forest-backup-20260104T000000Z)" = "forest/forest-backup-20260104T000000Z.fdr" ] || fail "small last"
pass "named lookup finds first and last objects in a four-object listing"

LISTING="$large"
out="$(lookup "$first")" || fail "large first"
[ "$out" = "forest/$first.fdr" ] || fail "large first: $out"
out="$(lookup "$first.fdr")" || fail "large first with extension"
[ "$out" = "forest/$first.fdr" ] || fail "large first with extension: $out"
out="$(lookup "$last")" || fail "large last"
[ "$out" = "forest/$last.fdr" ] || fail "large last: $out"
out="$(lookup "$last.fdr")" || fail "large last with extension"
[ "$out" = "forest/$last.fdr" ] || fail "large last with extension: $out"
out="$(lookup latest)" || fail "large latest"
[ "$out" = "forest/$last.fdr" ] || fail "large latest: $out"
pass "named lookup finds first and last objects and latest in a 5,000-object listing above pipe capacity"
