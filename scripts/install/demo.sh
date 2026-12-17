#!/bin/sh
set -eu
cd "$(dirname "$0")/../.."

for command in docker openssl; do
    command -v "$command" >/dev/null || { printf '%s is required\n' "$command" >&2; exit 1; }
done
docker compose version >/dev/null
file=.env.demo
if [ ! -f "$file" ]; then
    umask 077
    (
        set -C
        printf 'APP_URL=http://localhost:3000\nAPP_KEY=base64:%s\nDB_PASSWORD=%s\nDB_ROOT_PASSWORD=%s\nRESTAURANT_DEMO_PASSWORD=%s\n' \
            "$(openssl rand -base64 32)" "$(openssl rand -hex 24)" "$(openssl rand -hex 24)" "$(openssl rand -hex 12)" > "$file"
    )
fi

compose() {
    docker compose -p trifold-demo --env-file "$file" -f compose.yaml -f compose.demo.yaml "$@"
}

compose build
compose up -d --wait db
compose run --rm backend php artisan migrate --seed --seeder=RestaurantDemoSeeder --force --no-interaction
compose up -d
printf 'Demo URL http://localhost:3000/\nStaff account owner1@demo.test\nThe demo password is in %s under RESTAURANT_DEMO_PASSWORD.\n' "$file"
