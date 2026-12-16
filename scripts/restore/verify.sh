#!/bin/sh
# Restore a checked dump into a disposable container to verify recovery.
set -eu
dump=${1:?Usage: sh scripts/restore/verify.sh BACKUP.sql}
[ -s "$dump" ] || { printf 'Backup is empty or unreadable\n' >&2; exit 1; }
directory=$(dirname "$dump")
filename=$(basename "$dump")
(cd "$directory" && sha256sum -c "$filename.sha256")

password=$(openssl rand -hex 24)
container=$(docker run -d --network none --label com.trifold.restore-test=true -e "MARIADB_ROOT_PASSWORD=$password" \
    -e MARIADB_DATABASE=restore_check mariadb:11.4)
trap 'docker rm -fv "$container" >/dev/null' EXIT
attempts=0
until docker exec "$container" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1; do
    attempts=$((attempts + 1))
    [ "$attempts" -lt 60 ] || { printf 'Restore database did not become ready\n' >&2; exit 1; }
    sleep 1
done

docker exec -i "$container" sh -c 'exec mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" restore_check' < "$dump"
docker exec "$container" sh -c 'exec mariadb-check -uroot -p"$MARIADB_ROOT_PASSWORD" restore_check'
docker exec "$container" sh -c 'exec mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" restore_check -e "SELECT COUNT(*) AS restaurants FROM restaurants; SELECT COUNT(*) AS orders FROM orders; SELECT COUNT(*) AS payments FROM payments;"'
