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
npm test
npm run build
npx playwright install chromium
RESTAURANT_DEMO_PASSWORD='your-demo-password' npm run test:edge
```

Use `TRIFOLD_TEST_URL` for a different running demo origin and `TRIFOLD_CHROMIUM` for an installed Chromium executable. The browser test uses a first-visit guest context and a local relay that drops every request during the outage. It checks the missing backend order, loads the saved shell, and restores the edge connection. Treat this as an automated browser and edge simulation. A physical router WAN disconnect with a fresh mobile client remains a separate acceptance check.

For database recovery, make a backup on the disposable instance and run `sh scripts/restore/verify.sh FILE.sql`. Inspect the restored counts and integrity checks against the source snapshot.

## Concurrent requests and rollback

Run the concurrency test against a disposable MariaDB installation served by multiple PHP workers.

```sh
TRIFOLD_TEST_URL=http://localhost:13000 RESTAURANT_DEMO_PASSWORD='your-demo-password' npm run test:concurrency
```

The suite sends concurrent duplicate order and split requests and races cash payment submissions. For rollback verification in a disposable database, create a temporary `BEFORE INSERT` trigger on `ledger_entries` that raises SQLSTATE 45000. Set `TRIFOLD_EXPECT_LEDGER_FAILURE=1` for the same suite, verify the invoice is open with no payment and that cash movements are unchanged, then remove the trigger.

The browser scenario verifies catalog category, variation and modifier updates, the pickup handover code, drawer adjustment and approval using separate branch accounts, and the downloaded branch ledger CSV. PHP tests exercise delivery repricing and contact visibility, CSV date and tenant boundaries, and the online advisors with simulated Groq replies and outages.


The browser scenario transfers a table while its guest browser has a queued order. It then verifies the new table label and a single order at the destination, before continuing through kitchen and settlement. It also verifies split supplier receipts, payments against the received value, attendance, expiry alerts and exact return of unused stock. PHPUnit covers distinct tax and service-charge rules across branches and checks each branch’s ledger and register totals.

The suite schedules, edits and cancels a shift with a manager account, checks an employee’s personal schedule, and verifies the downloaded customer record. PHP coverage checks overlapping assignments, stale edits and tenant boundaries for exports.


Set `TRIFOLD_TEST_REGISTER_HANDOVER=1` when running the concurrency suite against a freshly seeded disposable edge. The test uses two separate cashier accounts to race opening the same drawer and verifies that the second cashier can open it after the first closes an exact count.
