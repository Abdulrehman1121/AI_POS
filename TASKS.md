# Next development tasks (resume this repository)
1. Install native Linux PHP extensions and native npm dependencies; run clean migrations, seed and full frontend build. Correct schema/model mismatches and test the full guest order path before expanding.
2. Write database-backed tests for role and branch isolation, session expiry/revocation, concurrent order replay, payment idempotency and inventory. Review all existing domain services for security and financial consistency.
3. Implement secure session lifecycle UI, QR export, modifiers, accurate branch-specific menu pricing, cashier register opening and settlement, receipt and refunds, service status and waiting queue.
4. Implement HTTPS LAN deployment, offline PWA shell and IndexedDB durable queue, reconnect revalidation, local polling/WebSockets and WAN-outage acceptance.
5. Implement remaining admin, stock/purchasing, reporting, CRM, feedback, settings, printing, fiscal interfaces and cloud sync modules, multilingual offline and Groq assistants.
6. Build complete demo data, deployment scripts, ERD, OpenAPI, user guides, automated acceptance and restore tests; audit dependencies and verify on real hardware before release.

v0.9.3-dev: validate new Compose build and Nginx configuration, implement production onboarding and staff network segregation, test database backup and isolated restore. Continue all previous outstanding tasks.
