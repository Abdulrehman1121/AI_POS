# Security review for 0.9.4-dev

This release uses Sanctum bearer tokens for staff, hashed table-device credentials, hashed table PINs and per-session lockouts. Branch-scoped route queries and permissions constrain staff operations. Guest order identifiers are bound to the authenticated table/device and request payload. Server-side totals use the current price and the browser can require the displayed unit price. The service worker precaches known public assets, and the browser holds its guest bearer token in tab session storage. No provider secrets or production data are included in demo source.

The initial Composer audit found advisories in six Symfony components. The lockfile updates those six to 8.2.2. Composer and npm audit results are tracked in the readiness report.

Before commercial exposure, validate tenant filtering on every role and route, database access and TLS configuration, network segregation, account recovery, access to receipts, data retention, session expiry and auth logging. Assess browser storage persistence on shared devices. Clear a lost-device pending submission only after staff reconciles it. A broader security review, penetration test and physical deployment assessment remain outstanding.
