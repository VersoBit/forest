#!/usr/bin/env bash
# Regression test for tools/fetch-templates.sh with a mock curl (no network): bootstrap sentinel, invalid pins/hashes,
# matching cache shortcut, unmanaged directory preservation, extraction/version failures, and managed replacement.
#   deploy/tests/fetch-templates.sh
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
root="$(cd "$here/../.." && pwd)"
work="$(mktemp -d "${TMPDIR:-/tmp}/forest-fetch-templates.XXXXXX")"
trap 'rm -rf -- "$work"' EXIT
fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
pass() { printf 'ok - %s\n' "$*"; }

sha256_of() {
    if command -v sha256sum >/dev/null 2>&1; then
        sha256sum "$1" | awk '{print $1}'
    else
        shasum -a 256 "$1" | awk '{print $1}'
    fi
}

case_dir="$work/case"
mkdir -p "$case_dir/tools" "$case_dir/bin" "$case_dir/release/example"
cp "$root/tools/fetch-templates.sh" "$case_dir/tools/"
cat > "$case_dir/bin/curl" <<'MOCK'
#!/usr/bin/env bash
set -euo pipefail
printf '%s\n' "$*" >> "$TEST_ROOT/calls"
dest=""
url=""
while [ $# -gt 0 ]; do
    case $1 in
        -o|--output) dest=$2; shift ;;
        https://*) url=$1 ;;
    esac
    shift
done
[ "$url" = "https://github.com/VersoBit/forest-templates/releases/download/v${TEST_VERSION:-1.2.3}/catalog.tar.gz" ] || exit 45
[ -f "$TEST_ROOT/archive" ] || exit 46
if [ -n "$dest" ]; then cp "$TEST_ROOT/archive" "$dest"; else cat "$TEST_ROOT/archive"; fi
MOCK
chmod +x "$case_dir/bin/curl"

set_lock() { printf '%s\n' "$1" > "$case_dir/templates.lock"; }
reset_calls() { rm -f -- "$case_dir/calls"; }
run_fetch() {
    (cd "$case_dir" && PATH="$case_dir/bin:$PATH" TEST_ROOT="$case_dir" TEST_VERSION="${TEST_VERSION:-1.2.3}" tools/fetch-templates.sh "$@")
}
expect_ok() {
    if ! run_fetch "$@"; then fail "expected success: $(cat "$case_dir/calls" 2>/dev/null || true)"; fi
}
expect_fail() {
    if run_fetch "$@" >/dev/null 2>&1; then fail "expected failure"; fi
}
no_curl() { [ ! -e "$case_dir/calls" ]; }

# Build a valid catalog archive and error variants.
printf '1.2.3\n' > "$case_dir/release/VERSION"
printf 'sample\n' > "$case_dir/release/example/meta.yaml"
tar -czf "$work/good.tar.gz" -C "$case_dir/release" .
good_sum="$(sha256_of "$work/good.tar.gz")"
cp "$work/good.tar.gz" "$case_dir/archive"

# Bootstrap: requires exactly "bootstrap none", creates/keeps an empty dir and never calls curl.
set_lock "bootstrap none"
reset_calls
target="$case_dir/new target"
expect_ok "$target"
if [ ! -d "$target" ] || [ -n "$(ls -A -- "$target")" ] || [ -e "$case_dir/calls" ]; then fail "bootstrap new target"; fi
mkdir -p "$case_dir/empty"
expect_ok "$case_dir/empty"
if [ -n "$(ls -A -- "$case_dir/empty")" ] || [ -e "$case_dir/calls" ]; then fail "bootstrap existing empty dir"; fi
pass "bootstrap none creates/keeps an empty directory without curl"

set_lock "bootstrap other"
if run_fetch "$case_dir/bad-bootstrap" >/dev/null 2>&1; then fail "accepted bootstrap other"; fi
set_lock "1.2.3"
if run_fetch "$target" >/dev/null 2>&1; then fail "accepted missing sha"; fi
set_lock "1.2.3 nothex"
if run_fetch "$target" >/dev/null 2>&1; then fail "accepted malformed sha"; fi
set_lock "12345.6 $good_sum"
expect_fail "$target"
no_curl || fail "invalid pin called curl"
pass "invalid bootstrap/version/sha pins are refused without curl"

# A bare VERSION file (or a symlinked marker) is not a managed directory and is never touched.
unmanaged="$case_dir/unmanaged"
mkdir -p "$unmanaged"
printf '1.2.3\n' > "$unmanaged/VERSION"
printf 'precious\n' > "$unmanaged/keep.txt"
set_lock "bootstrap none"
reset_calls
expect_fail "$unmanaged"
if [ "$(cat "$unmanaged/keep.txt")" != precious ] || [ "$(cat "$unmanaged/VERSION")" != 1.2.3 ] || ! no_curl; then fail "unmanaged VERSION modified"; fi
set_lock "1.2.3 $good_sum"
expect_fail "$unmanaged"
if [ "$(cat "$unmanaged/keep.txt")" != precious ] || ! no_curl; then fail "unmanaged pinned fetch modified"; fi
symlinked="$case_dir/symlinked"
ln -s "$case_dir/empty" "$case_dir/linked-target"
expect_fail "$case_dir/linked-target/"
mkdir -p "$symlinked"
printf '1.2.3\n' > "$symlinked/VERSION"
printf '%s\n' "$good_sum" > "$work/real-marker"
ln -s "$work/real-marker" "$symlinked/.forest-catalog.sha256"
printf 'keep\n' > "$symlinked/keep.txt"
set_lock "bootstrap none"
expect_fail "$symlinked"
if [ "$(cat "$symlinked/keep.txt")" != keep ] || ! no_curl; then fail "symlink marker modified"; fi
pass "unmanaged directories (including bare VERSION and symlinked marker) are refused untouched"

# Real fetch writes VERSION, marker and files; matching cache skips curl only when both match.
managed="$case_dir/parent with spaces/managed"
set_lock "1.2.3 $good_sum"
reset_calls
expect_ok "$managed"
[ "$(cat "$managed/VERSION")" = 1.2.3 ] && [ "$(cat "$managed/.forest-catalog.sha256")" = "$good_sum" ] \
    && [ "$(cat "$managed/example/meta.yaml")" = sample ] || fail "managed catalog contents"
[ -e "$case_dir/calls" ] || fail "real fetch did not call curl"
reset_calls
expect_ok "$managed"
no_curl || fail "matching cache called curl"
set_lock "1.2.3 $(printf '0%.0s' {1..64})"
reset_calls
expect_fail "$managed"
[ "$(cat "$managed/example/meta.yaml")" = sample ] && [ -e "$case_dir/calls" ] || fail "wrong pin accepted from cache or lost files"
pass "matching version+marker cache shortcut; changed pin is downloaded and refused"

# Extraction/version failures never replace the previous managed copy.
printf '9.9.9\n' > "$case_dir/release/VERSION"
tar -czf "$work/wrong-version.tar.gz" -C "$case_dir/release" .
wrong_sum="$(sha256_of "$work/wrong-version.tar.gz")"
cp "$work/wrong-version.tar.gz" "$case_dir/archive"
set_lock "1.2.3 $wrong_sum"
reset_calls
expect_fail "$managed"
[ "$(cat "$managed/VERSION")" = 1.2.3 ] && [ "$(cat "$managed/example/meta.yaml")" = sample ] \
    && [ "$(cat "$managed/.forest-catalog.sha256")" = "$good_sum" ] || fail "wrong VERSION replaced previous catalog"

printf 'not a tar archive\n' > "$work/corrupt.tar.gz"
corrupt_sum="$(sha256_of "$work/corrupt.tar.gz")"
cp "$work/corrupt.tar.gz" "$case_dir/archive"
set_lock "1.2.3 $corrupt_sum"
expect_fail "$managed"
[ "$(cat "$managed/VERSION")" = 1.2.3 ] && [ "$(cat "$managed/example/meta.yaml")" = sample ] \
    && [ "$(cat "$managed/.forest-catalog.sha256")" = "$good_sum" ] || fail "corrupt archive replaced previous catalog"
pass "extraction and VERSION mismatch failures preserve the previous catalog"

# Bootstrap on a previously managed directory replaces it with an empty directory, without curl.
set_lock "bootstrap none"
reset_calls
expect_ok "$managed"
if [ ! -d "$managed" ] || [ -n "$(ls -A -- "$managed")" ] || [ -e "$case_dir/calls" ]; then fail "bootstrap did not clear managed catalog"; fi
pass "bootstrap replaces a managed catalog with an empty directory"
