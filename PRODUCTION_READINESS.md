# Production readiness — NOT READY
Environment: PHP 8.4.24, Laravel 13.46.0, Node 22.16.0. Docker and Composer executables absent; uploaded dependencies included Windows native npm packages.
- PHP lint: 130 files passed (see logs).
- Route registration: 18 API endpoints listed successfully.
- TypeScript: global tsc -b returned 0; locked native compiler and production bundle not verified.
- Money smoke checks: 5 passed (standalone PHP).
- Migration: blocked by missing PDO SQLite driver; no database records were created or verified.
- PHPUnit: blocked by missing DOM, mbstring and XMLWriter.
- Frontend build: blocked by executable permissions and missing Linux Rolldown native binding.
- Full WAN/LAN tests, concurrent ordering, security review, fiscal compliance, backup/restore, hardware and performance: not executed.
- Payment UI, safe offline queue and full recommendation algorithm are incomplete. Do not deploy for commercial service. No claim of fiscal certification.

## v0.9.3-dev deployment increment
Added Compose, PHP-FPM and frontend build definitions, Nginx TLS configuration, database backup script and deployment instructions. These are untested deployment configurations, not a production release. YAML parsing, shell syntax and five money smoke tests passed. Docker build, migrations, production onboarding, restore, hardware and security validation remain blocked or outstanding. No remaining business modules were completed in this increment.
