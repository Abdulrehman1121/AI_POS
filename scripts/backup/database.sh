#!/bin/sh
set -eu
cd "$(dirname "$0")/../.."
umask 077
mkdir -p backups
temp=$(mktemp backups/.db-XXXXXX)
name="db-$(date -u +%Y%m%dT%H%M%SZ)-${temp##*-}.sql"
file="backups/$name"
trap 'rm -f "$temp"' EXIT

docker compose "$@" exec -T db sh -c 'exec mariadb-dump --single-transaction --quick -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE"' > "$temp"
test -s "$temp"
mv "$temp" "$file"
(cd backups && sha256sum "$name" > "$name.sha256")
printf '%s\n' "$file"
