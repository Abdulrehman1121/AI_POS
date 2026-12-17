# Edge verification for 0.9.4-dev

## Execution environment

- Linux with rootless Docker Engine 29.9.2 and Docker Compose 2.40.3
- Node 24.22.3 on the host, Node 22 for the image build
- PHP 8.5.13 for PHPUnit and PHP 8.4.28 via PHP-FPM
- Chromium 156 headless, MariaDB 11.4.14 and SQLite

## Checks

- A fresh MariaDB Compose project migrated all six migration files and seeded the demo. Its Nginx health endpoint returned HTTP 200. A separate disposable TLS listener returned HTTP 200 for health and the service worker using an explicitly trusted test certificate. The lab certificate and private key are excluded from the release.
- The reproducible `test:edge` scenario passed using the Compose Nginx, Laravel FPM and MariaDB services. The scenario checked an edge-only first visit, loss of the edge connection, service-worker reloads, queued order replay, kitchen transitions, checkout, sales and stock reads, and table turnover.
- PHP lint and Pint checks passed. PHPUnit returned 9 passed tests and 81 assertions. The standalone money smoke suite passed five checks. Frontend type checking, lint, production bundle and two Vitest cases passed.
- Both lockfile audits completed with zero reported advisories after patching six Symfony components. Both container images compiled with the environment's CA supplied as a BuildKit secret.
- The clean Compose browser run produced one order and two payments. The database-only backup passed its SHA-256 check, restored into a fresh network-isolated MariaDB container and passed `mariadb-check`. The restored counts matched the three restaurants, one order and two payments created by that run.
- A separately seeded SQLite snapshot passed `PRAGMA quick_check` with three restaurants, eighteen tables and twelve dishes. It contains zero orders and payments.
- The built JavaScript entry was 366,451 bytes before compression. No throughput or peak-service benchmark was performed.

Physical router WAN interruption, fresh iOS/Android visits on customer Wi-Fi, hardware printing, concurrency/load, real bank payments, fiscal integration, and cross-edge cloud replication were outside this verification.
