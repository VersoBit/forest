#!/usr/bin/env bash
# No-network regression for images/db/bump.sh against a fake docker buildx response.
# Covers current no-op, stale-pin updates (digest-only edits), and malformed/missing/failed resolutions.
#   images/db/bump-test.sh
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
work="$(mktemp -d "${TMPDIR:-/tmp}/bump-test.XXXXXX")"
trap 'rm -rf "$work"' EXIT
mkdir -p "$work/bin"
cp "$here/bump.sh" "$work/bump.sh"
cp "$here/versions.json" "$work/current.json"

cat > "$work/bin/docker" <<'STUB'
#!/usr/bin/env bash
set -euo pipefail
[ "$1 $2 $3" = "buildx imagetools inspect" ] || exit 64
[ "$5" = "--format" ] && [ "$6" = "{{json .Manifest}}" ] || exit 64
tag=$4
printf '%s\n' "$tag" >> "$CALLS"
if [ "$tag" = "${FAIL_TAG:-}" ]; then
	case "${FAIL_MODE:-}" in
	malformed) printf '{not json\n' ;;
	missing) printf '{}\n' ;;
	invalid) printf '{"digest":"not-a-digest"}\n' ;;
	uppercase) printf '{"digest":"sha256:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA"}\n' ;;
	empty) printf '{"digest":""}\n' ;;
	failed) exit 47 ;;
	*) exit 65 ;;
	esac
	exit 0
fi
[[ "$tag" =~ ^[A-Za-z0-9._:/-]+$ ]] || exit 65
digest="$(jq -er --arg tag "$tag" '(.go_image, .images[].base) | split("@") | select(.[0] == $tag) | .[1]' "$CURRENT")"
jq -cn --arg d "$digest" '{digest:$d}'
STUB
chmod +x "$work/bin/docker"

run_bump() {
	(
		cd "$work"
		: > "$work/calls"
		PATH="$work/bin:$PATH" CALLS="$work/calls" CURRENT="$work/current.json" \
			FAIL_TAG="${FAIL_TAG:-}" FAIL_MODE="${FAIL_MODE:-}" bash ./bump.sh "$@"
	)
}
unique_calls() { sort -u "$work/calls" | wc -l | tr -d ' '; }

# Current pins: --check and write both leave the file byte-identical and inspect every reference.
cp "$work/current.json" "$work/versions.json"
run_bump --check >/dev/null
cmp "$work/current.json" "$work/versions.json" || fail "current --check changed versions.json"
[ "$(unique_calls)" = 12 ] || fail "expected 12 inspected references, got $(unique_calls)"
run_bump >/dev/null
cmp "$work/current.json" "$work/versions.json" || fail "current write changed versions.json"
echo "ok - current pins are a no-op and all 12 references are inspected"

# Stale pins: update only digest strings, preserving all formatting and unrelated fields.
python3 - "$work/current.json" "$work/stale.json" <<'PY'
import re
import sys
text = open(sys.argv[1], encoding="utf-8").read()
out = re.sub(r"sha256:[0-9a-f]{64}", "sha256:" + "0" * 64, text)
assert out != text
open(sys.argv[2], "w", encoding="utf-8").write(out)
PY
cp "$work/stale.json" "$work/versions.json"
if run_bump --check >/dev/null 2>&1; then fail "--check succeeded with stale pins"; fi
cmp "$work/stale.json" "$work/versions.json" || fail "--check modified versions.json"
run_bump >/dev/null
cmp "$work/current.json" "$work/versions.json" || fail "changed update did not preserve versions.json formatting"
run_bump >/dev/null
cmp "$work/current.json" "$work/versions.json" || fail "second update was not idempotent"
echo "ok - stale pins update digest strings only and are idempotent"

# Failed, malformed, missing, empty, invalid and uppercase resolutions leave a stale file untouched.
for mode in malformed missing invalid uppercase empty failed; do
	cp "$work/stale.json" "$work/versions.json"
	if FAIL_TAG=valkey/valkey:8.1 FAIL_MODE="$mode" run_bump >"$work/$mode.out" 2>&1; then
		fail "bump succeeded on a $mode resolution"
	fi
	cmp "$work/stale.json" "$work/versions.json" || fail "partial write after $mode resolution"
done
echo "ok - malformed, missing, invalid and failed resolutions fail atomically"
