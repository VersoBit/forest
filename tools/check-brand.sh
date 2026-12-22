#!/usr/bin/env bash
# Fails when a tracked file path or content still names the product's previous
# name (either historical token, case-insensitive).
# Only content in the three exact NOTICE paths and five exact attribution lines
# is allowed.
#   tools/check-brand.sh
set -euo pipefail
export LC_ALL=C
cd "$(git rev-parse --show-toplevel)"

old='k[i]ln|f[a]lak'
status=0

abort() {
    echo "check-brand: $*" >&2
    exit 2
}

tmp="$(mktemp "${TMPDIR:-/tmp}/check-brand.XXXXXX")" || abort "could not create temporary file"
trap 'rm -f "$tmp"' EXIT

files="$(git ls-files)" || abort "git ls-files failed"
if [ -n "$files" ]; then
    if printf '%s\n' "$files" | grep -i -E "$old"; then
        status=1
    else
        rc=$?
        [ "$rc" -eq 1 ] || abort "path check failed (grep exit $rc)"
    fi
fi

# Everything except these exact paths is scanned as text, including binary files.
excluded=(
    ':(exclude,literal)NOTICE'
    ':(exclude,literal)packages/apm-laravel/NOTICE'
    ':(exclude,literal)packages/apm-node/NOTICE'
    ':(exclude,literal)README.md'
    ':(exclude,literal)packages/apm-laravel/README.md'
    ':(exclude,literal)packages/apm-laravel/composer.json'
    ':(exclude,literal)packages/apm-node/README.md'
    ':(exclude,literal)packages/apm-node/package.json'
)

if git grep -a -i -l -E "$old" -- . "${excluded[@]}"; then
    status=1
else
    rc=$?
    [ "$rc" -eq 1 ] || abort "git grep failed (exit $rc)"
fi

# The five text files above may contain only the exact attribution line below.
# Matching lines are copied to a temp file so binary bytes are never stored in
# shell variables or printed.
check_attribution() {
    local file="$1" pattern="$2" rc
    if grep -a -i -E "$old" "$file" > "$tmp"; then
        :
    else
        rc=$?
        [ "$rc" -eq 1 ] || abort "could not scan $file (grep exit $rc)"
        return 0
    fi

    if grep -a -E -v -x -e "$pattern" "$tmp" > /dev/null; then
        echo "check-brand: legacy token outside the allowed attribution line in $file" >&2
        status=1
    else
        rc=$?
        [ "$rc" -eq 1 ] || abort "could not check attribution lines in $file (grep exit $rc)"
    fi
}

check_attribution README.md \
    '^Forest is a fork of [Ff]alak \(https://github\.com/[Ff]alak-sh/[Ff]alak\), originally created by Othman Haba and the [Ff]alak contributors \(including Abdurahman Ibrahem\), licensed under the Apache License, Version 2\.0\. We are grateful for their work\.$'
check_attribution packages/apm-laravel/README.md \
    '^Forest APM for Laravel is a derivative work of \[[Ff]alak APM for Laravel\]\(https://github\.com/[Ff]alak-sh/[Ff]alak-apm-laravel\), originally created by Othman Haba and the [Ff]alak contributors, including Abdurahman Ibrahem, and licensed under the Apache License 2\.0\. We gratefully acknowledge their past work\.$'
check_attribution packages/apm-laravel/composer.json \
    '^            "role": "Original Author, [Ff]alak"$'
check_attribution packages/apm-node/README.md \
    '^Forest APM for Node\.js is a fork of [Ff]alak \(https://github\.com/[Ff]alak-sh/[Ff]alak\), originally created by Othman Haba and the [Ff]alak contributors \(including Abdurahman Ibrahem\), licensed under the Apache License, Version 2\.0\. We are grateful for their work\.$'
check_attribution packages/apm-node/package.json \
    '^    "Othman Haba \(Original Author, [Ff]alak\)"$'

[ "$status" -eq 0 ] || echo "check-brand: the old product name is still present (see above)" >&2
exit "$status"
