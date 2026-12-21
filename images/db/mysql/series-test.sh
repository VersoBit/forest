#!/usr/bin/env bash
# Regression for images/db/mysql/series.sh: MySQL client RPM downloads use the major.minor repository series even
# when the upstream package version has four numeric components (8.4.13.1-1.el9).
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
check() { # check ENGINE_VERSION MYSQL_VERSION WANT_SERIES
	local got
	got="$(sh "$here/series.sh" "$1" "$2")" || fail "$2 should resolve to series $3"
	[ "$got" = "$3" ] || fail "$2 series: got '$got', want '$3'"
}
reject() { # reject ENGINE_VERSION MYSQL_VERSION
	if sh "$here/series.sh" "$1" "$2" >/dev/null 2>&1; then fail "$2 should not match ENGINE_VERSION $1"; fi
}

check 8.4 8.4.13.1-1.el9 8.4
check 8.0 8.0.46-1.el9 8.0
check 8.4 8.4.13-1.el9 8.4
check 8.0 8.0.37-1.el9 8.0
reject 8.0 8.4.13.1-1.el9
reject 8.4 8.0.46-1.el9
echo "ok - MySQL client RPM series parsing for 8.4.13.1-1.el9 and 8.0.46-1.el9"
