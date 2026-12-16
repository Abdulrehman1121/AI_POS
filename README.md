# Restaurant OS — development increment 0.9.1-dev
Continuation of the supplied Laravel/React repository. Not production-ready. See IMPLEMENTATION_STATUS.md, TASKS.md and docs/validation/ before deployment.

## Local development (two terminals)
Prerequisites: PHP compatible with composer.lock (including PDO SQLite or MySQL, mbstring, DOM, XML, XMLWriter, curl, GD as dependencies require), Composer, a supported Node release compatible with the lockfile, npm. Install platform-native dependencies, not the Windows node_modules supplied in the input archive.

Terminal 1 (Linux/macOS shell):
```sh
cd apps/backend
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
# Configure DB_CONNECTION=sqlite, remove other DB_* overrides if needed.
php artisan migrate
RESTAURANT_DEMO_PASSWORD='choose-a-long-unique-demo-password' php artisan db:seed --class=RestaurantDemoSeeder
php artisan serve --host=127.0.0.1 --port=8000
```
Terminal 2:
```sh
cd apps/frontend
npm ci
npm run dev
```
Open http://localhost:5173. Demo accounts: owner1@demo.test, owner2@demo.test, owner3@demo.test with the password you supplied. In Tables, open a session and use the displayed PIN with the customer menu link. This is development HTTP, not a secure restaurant deployment. No real customer or financial data should be entered. `crypto.randomUUID()` requires a secure context (localhost or trusted HTTPS). For LAN testing use trusted HTTPS and an appropriate reverse proxy. The Vite proxy expects the PHP server on the same host.

Do not expose the dev server publicly. No payment gateway is included. Payment API is not a full cashier workflow. Do not use for actual settlements.

## Checks
`php tests/unit/money.php` from repository root; `php artisan route:list --path=api` and `php vendor/bin/phpunit` from backend; `npm run build` from frontend. Actual results from this environment are in docs/validation.
