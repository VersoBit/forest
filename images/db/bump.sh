#!/usr/bin/env bash
# Re-resolve every base image tag in images/db/versions.json (and the Go builder image) to its current digest.
#
#   images/db/bump.sh            # rewrite versions.json, print what changed
#   images/db/bump.sh --check    # exit 1 if a digest is out of date (nothing written)
#
# Only image digest strings are edited; a resolution that fails or is not a full lowercase sha256:<64 hex> aborts
# before versions.json is written.
#
# XtraBackup is pinned separately (args.XB_VERSION and the two SHA-256 sums): see docs/DB_IMAGES.md.
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
versions="$here/versions.json"
check=
[ "${1:-}" = --check ] && check=1

digest_re='^sha256:[0-9a-f]{64}$'

digest_of() {
	docker buildx imagetools inspect "$1" --format '{{json .Manifest}}' | jq -r .digest
}

# edit_ref replaces one exact JSON string value in place so whitespace and unrelated keys stay untouched.
edit_ref() { # edit_ref JQ_PATH OLD NEW
	python3 - "$tmp" "$1" "$2" "$3" <<'PY'
import json
import os
import sys
import tempfile

path, jq_path, old, new = sys.argv[1:5]
with open(path, encoding="utf-8") as f:
    data = f.read()
old_token = json.dumps(old)
count = data.count(old_token)
if count != 1:
    sys.exit(f"bump.sh: expected one occurrence of {old!r} for {jq_path}, found {count}")
out = tempfile.NamedTemporaryFile(
    "w", encoding="utf-8", dir=os.path.dirname(path) or ".", prefix=".versions.", delete=False
)
try:
    out.write(data.replace(old_token, json.dumps(new), 1))
    out.flush()
    os.fsync(out.fileno())
finally:
    out.close()
os.replace(out.name, path)
PY
}

tmp=$(mktemp)
trap 'rm -f "$tmp"' EXIT
cp "$versions" "$tmp"
changed=0

bump() { # bump <jq path to the ref>
	local path=$1 ref tag digest
	ref=$(jq -r "$path" "$tmp")
	tag=${ref%@*}
	if ! digest=$(digest_of "$tag"); then
		echo "bump.sh: cannot resolve $tag" >&2
		exit 1
	fi
	if ! [[ "$digest" =~ $digest_re ]]; then
		echo "bump.sh: invalid digest for $tag: ${digest:-<empty>}" >&2
		exit 1
	fi
	if [ "$ref" != "$tag@$digest" ]; then
		echo "$tag: ${ref#*@} -> $digest"
		changed=1
		edit_ref "$path" "$ref" "$tag@$digest"
	fi
}

bump .go_image
for i in $(seq 0 $(($(jq '.images | length' "$tmp") - 1))); do
	bump ".images[$i].base"
done

if [ "$changed" = 0 ]; then
	echo "all digests are current"
	exit 0
fi
[ -n "$check" ] && exit 1
cp "$tmp" "$versions"
echo "updated $versions: rebuild and run images/db/test.sh before committing"
