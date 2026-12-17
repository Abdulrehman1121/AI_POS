# Trifold Restaurant OS

Version **0.9.6-dev**. The edge workflow supports table QR ordering, an offline guest cart and queue, kitchen and service operations, equal invoice splits, cash and manual digital payments, register reconciliation, feedback, and waitlist seating. See [implementation status](IMPLEMENTATION_STATUS.md) and the [readiness report](PRODUCTION_READINESS.md) for release scope and verification.

## Local demo

On Linux, macOS, or Windows with WSL, install Docker Desktop or Docker Engine with Compose 2.24.4 or newer, then run:

```sh
sh scripts/install/demo.sh
```

Open **http://localhost:3000/** on that machine. Sign in as `owner1@demo.test` with the `RESTAURANT_DEMO_PASSWORD` generated in `.env.demo`. The other demo restaurants use `owner2@demo.test` and `owner3@demo.test`. The script uses the isolated `trifold-demo` Compose project and preserves its database across restarts.

Open **Tables** and start a table session. Use **Customer menu** and the displayed PIN to join. For cash testing, open **Registers** before taking cash. The [staff guide](docs/STAFF_GUIDE.md) walks through a full shift.

## Native development

Use PHP 8.4 or newer as required by `composer.lock`, Composer, PDO SQLite or MySQL, and Node 22.16 or newer. Run in two terminals:

```sh
cd apps/backend
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
export RESTAURANT_DEMO_PASSWORD='choose-a-unique-demo-password'
php artisan migrate --seed --seeder=RestaurantDemoSeeder
php artisan serve --host=127.0.0.1 --port=8000
```

```sh
cd apps/frontend
npm ci
npm run dev
```

Open **http://localhost:5173/** for development. Set the backend's `APP_URL` to the browser origin if you intend to export QR codes. To exercise the production service worker locally, run `npm run build && npm run preview -- --host 127.0.0.1 --port 3000 --strictPort` from the frontend folder.

- [Architecture and ER diagram](ARCHITECTURE.md)
- [LAN deployment and backup](docs/DEPLOYMENT.md)
- [Edge API reference](docs/API.md)
- [Testing](docs/TESTING.md)
- [Security review](SECURITY.md)

### Optional SQLite demo snapshot

The standalone demo database uses synthetic catalog data and ships without active orders, sessions, or payments. For a fresh native demo, copy it to a new SQLite file and set the backend's `DB_DATABASE` to that absolute path. Use `owner1@demo.test` with the **snapshot-only** password `trifold-sqlite-demo-096`. Keep the snapshot out of production deployments.
