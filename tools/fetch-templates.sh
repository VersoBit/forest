#!/usr/bin/env bash
# Fill templates/ (git-ignored) with the catalog release pinned in templates.lock — the copy the control-plane image
# bakes in — for local development and the sim. The catalog itself lives in github.com/VersoBit/forest-templates.
#
#   tools/fetch-templates.sh [target-dir]    (default: templates/ at the repository root)
set -euo pipefail

root=$(cd "$(dirname "$0")/.." && pwd)
target=${1:-$root/templates}
[[ $target == /* ]] || target="$PWD/$target"
while [[ $target != / && $target == */ ]]; do target=${target%/}; done
marker=".forest-catalog.sha256"
archive=""
stage=""
cleanup() {
    if [ -n "$archive" ]; then rm -f -- "$archive"; fi
    if [ -n "$stage" ]; then rm -rf -- "$stage"; fi
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
trap 'exit 129' HUP

read -r version sha256 <"$root/templates.lock"
version=${version:-}
sha256=${sha256:-}

target_managed() {
    if [ -L "$target" ] || [ ! -d "$target" ]; then return 1; fi
    if [ -L "$target/VERSION" ] || [ ! -f "$target/VERSION" ]; then return 1; fi
    if [ -L "$target/$marker" ] || [ ! -f "$target/$marker" ]; then return 1; fi
    local value
    value="$(cat "$target/$marker" 2>/dev/null)" || return 1
    [ ${#value} -eq 64 ] || return 1
    case $value in *[!0-9a-f]*) return 1 ;; esac
    return 0
}

target_replaceable() {
    if [ -L "$target" ]; then return 1; fi
    if [ ! -e "$target" ]; then return 0; fi
    if [ ! -d "$target" ]; then return 1; fi
    if target_managed; then return 0; fi
    local contents
    contents=$(ls -A -- "$target") || return 1
    [ -z "$contents" ]
}

ensure_target_replaceable() {
    if ! target_replaceable; then
        echo "refusing to replace $target: it is not an empty directory or a previously managed catalog (VERSION and $marker)" >&2
        exit 1
    fi
}

if [[ $version == bootstrap ]]; then
    # No catalog release has been published yet: ship an empty catalog cleanly (panels sync hourly via templates:sync).
    if [[ $sha256 != none ]]; then
        echo "templates.lock: expected exactly 'bootstrap none'" >&2
        exit 1
    fi
    ensure_target_replaceable
    if target_managed; then
        rm -rf -- "$target"
    fi
    mkdir -p -- "$target"
    echo "templates/: bootstrap catalog (empty)"
    exit 0
fi

if [[ ! $version =~ ^[0-9]{1,4}(\.[0-9]{1,9}){1,5}$ || ! $sha256 =~ ^[0-9a-f]{64}$ ]]; then
    echo "templates.lock: expected '<version> <sha256>' or 'bootstrap none'" >&2
    exit 1
fi

if target_managed && [ "$(cat "$target/VERSION")" = "$version" ] && [ "$(cat "$target/$marker")" = "$sha256" ]; then
    exit 0
fi

ensure_target_replaceable

archive=$(mktemp)
curl -fsSL "https://github.com/VersoBit/forest-templates/releases/download/v${version}/catalog.tar.gz" -o "$archive"
if command -v sha256sum >/dev/null; then sum=$(sha256sum "$archive"); else sum=$(shasum -a 256 "$archive"); fi
if [[ ${sum%% *} != "$sha256" ]]; then
    echo "catalog v${version}: sha256 mismatch (templates.lock says $sha256)" >&2
    exit 1
fi

# Extract alongside the destination so publication uses a rename even when TMPDIR is on another filesystem.
mkdir -p -- "$(dirname "$target")"
stage=$(mktemp -d "${target}.stage.XXXXXX")
tar -xzf "$archive" -C "$stage"
chmod 755 "$stage"
if [ -L "$stage/VERSION" ] || [ ! -f "$stage/VERSION" ] || [ "$(cat "$stage/VERSION")" != "$version" ]; then
    echo "catalog v${version}: extracted VERSION does not match templates.lock" >&2
    exit 1
fi
rm -rf -- "${stage:?}/$marker"
printf '%s\n' "$sha256" > "$stage/$marker"

ensure_target_replaceable
backup=""
if [ -e "$target" ]; then
    backup="${target}.previous.$$"
    while [ -e "$backup" ] || [ -L "$backup" ]; do
        backup="${backup}.$$"
    done
    mv "$target" "$backup"
fi
if ! mv "$stage" "$target"; then
    if [ -n "$backup" ] && [ ! -e "$target" ] && [ ! -L "$target" ]; then mv "$backup" "$target"; fi
    echo "could not replace $target" >&2
    exit 1
fi
stage=""
if [ -n "$backup" ]; then rm -rf -- "$backup"; fi
echo "templates/: catalog v${version}"
