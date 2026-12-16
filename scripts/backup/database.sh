#!/bin/sh
set -eu
cd "$(dirname "$0")/../.."
umask 077
mkdir -p backups
file="backups/db-$(date -u +%Y%m%dT%H%M%SZ).sql"
trap 'rm -f "$file.tmp"' EXIT
 docker compose exec -T db sh -c 'exec mariadb-dump --single-transaction --quick -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE"' > "$file.tmp"
test -s "$file.tmp"
mv "$file.tmp" "$file"
sha256sum "$file" > "$file.sha256"
printf '%s\n' "$file"
