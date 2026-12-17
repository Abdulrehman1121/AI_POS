# Continuation tasks

## Completed in 0.9.4-dev

- Continue the existing Laravel/React monorepo and restore the verified guest table and order paths.
- Build the offline guest shell, public cache, draft storage, exact-payload retry and stale-price protection.
- Wire guest, cashier, kitchen, waiter, reception and register flows to database-backed routes.
- Add a local Compose demo, seed a recipe-backed ingredient, and implement verified dump restoration.
- Preserve the original requirements and record verification results alongside the source.

## Completed since aecfaf3

- Verified multi-worker order, split and payment retries on MariaDB, plus rollback after an injected ledger write failure. Added unpaid bill voids, pending payment discard, cash and manual digital refund recording, and settlement allocations that preserve invoice totals.
- Added catalog entry creation, branch price and availability editing, Urdu and Roman Urdu dish translations, variants and extras in QR and counter carts, and branch kitchen station routing.
- Added supplier records, purchase drafts, approval and idempotent full receiving. Capture actual stock batch costs on preparation and surface known recipe stock cost in branch reporting.
- Added CLI provisioning for a restaurant and first owner, branch staff creation, password resets and access revocation, and table access renewal.
- Added floor plan editing, reservations with overlap checks and seating, branch notification acknowledgement and a LAN receipt queue with a worker. Verified queue submission and retry identity. Physical printing remains open.
- Added customer records, tracked marketing consent, audited manual loyalty adjustments, expense draft and approval, and branch coupon administration and counter redemption.
- Added outbound order-summary archival with an opt-in HTTPS receiver. Receiver deduplicates by edge identity and sequence, rejects conflicting duplicates, and never imports live order or payment rows.

## Remaining work

1. Add register variance approvals and cash adjustments, fiscal settlement and hardware reconciliation. Expand financial testing to varied tax configurations, register handovers and multi-branch scenarios. Validate on a physical LAN with iOS and Android.
2. Complete menu categories, variation and modifier administration, stock adjustments and expiry handling, partial goods receiving, supplier payments, and accounting-grade profit reports.
3. Expand all branch-role and tenant isolation coverage. Add production onboarding UI, staff attendance, data export and retention.
4. Add floor drag-and-drop and table transfers, kitchen analytics, printer hardware and cash drawers, and per-user notification preferences and escalation.
5. Add customer history and automated loyalty, campaign delivery and attribution, expense reconciliation, delivery workflows and both optional AI integrations. Add a complete Urdu and Roman Urdu experience with RTL QA.
6. Extend optional archival beyond order summaries to operation events and reconciliation, with edge ownership and explicit conflict handling. Validate duplicate recovery during physical WAN flaps.
7. Validate real fiscal requirements, reconcile trial payments and physical receipts, run performance and accessibility checks, and repeat deployment restoration on representative hardware.
