# Continuation tasks

## Completed in 0.9.4-dev

- Continue the existing Laravel/React monorepo and restore the verified guest table and order paths.
- Build the offline guest shell, public cache, draft storage, exact-payload retry and stale-price protection.
- Wire guest, cashier, kitchen, waiter, reception and register flows to database-backed routes.
- Add a local Compose demo, seed a recipe-backed ingredient, and implement verified dump restoration.
- Preserve the original requirements and record verification results alongside the source.

## Next development work

1. Expand the order model tests to concurrent clients and production MariaDB failure injection. Cover payment and split retries, invoice void/refund, payment correction, register approvals, and ledger rounding. Add physical LAN, iOS/Android, outage and resumed-service sign-off.
2. Add menu editor and translations, variation/modifier selection, inventory operations and purchasing. Add historical costing and branch profit reports before any production assessment.
3. Add safe production provisioning, a full permission and tenant-isolation matrix, session recovery, staff and hardware configuration, data export and retention.
4. Implement floor editing, station routing, reservation handling, notification delivery, receipt spooler and printer-agent integration.
5. Complete CRM, loyalty, marketing, expenses, delivery and both optional AI integrations. Add a complete Urdu and Roman Urdu experience with RTL QA.
6. Implement optional outbox replication with explicit edge ownership and conflict handling. Validate duplicate recovery during WAN flaps.
7. Validate real fiscal requirements, reconcile trial payments and physical receipts, run performance and accessibility checks, and repeat deployment restoration on representative hardware.
