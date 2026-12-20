#!/bin/sh
# Print the MySQL yum series (major.minor) for MYSQL_VERSION, validating ENGINE_VERSION.
# Four-part upstream versions such as 8.4.13.1-1.el9 belong to series 8.4; the client RPM keeps the full version.
set -eu
engine=${1:?ENGINE_VERSION}
version=${2:?MYSQL_VERSION}
major=${version%%.*}
rest=${version#*.}
minor=${rest%%.*}
series="${major}.${minor}"
case "$version" in
	"$engine".*) ;;
	*)
		echo "MySQL version $version does not match ENGINE_VERSION $engine" >&2
		exit 1
		;;
esac
if [ "$series" != "$engine" ]; then
	echo "MySQL version $version belongs to series $series, expected $engine" >&2
	exit 1
fi
printf '%s\n' "$series"
