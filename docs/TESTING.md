# Verification

Run these on an isolated synthetic installation. The browser scenario creates and settles a demo order, records feedback, and changes table/register state.

```sh
cd apps/backend
composer install
vendor/bin/phpunit
cd ../..
php tests/unit/money.php
cd apps/frontend
npm ci
npm run lint
npm run build
npx playwright install chromium
RESTAURANT_DEMO_PASSWORD='your-demo-password' npm run test:edge
```

Use `TRIFOLD_TEST_URL` for a different running demo origin and `TRIFOLD_CHROMIUM` for an installed Chromium executable. The browser test uses a first-visit guest context and a local relay that drops every request during the outage. It checks the missing backend order, loads the saved shell, and restores the edge connection. Treat this as an automated browser and edge simulation. A physical router WAN disconnect with a fresh mobile client remains a separate acceptance check.

For database recovery, make a backup on the disposable instance and run `sh scripts/restore/verify.sh FILE.sql`. Inspect the restored counts and integrity checks against the source snapshot.
