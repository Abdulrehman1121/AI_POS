# Continuation tasks

## Completed in 0.9.4-dev

- Continue the existing Laravel/React monorepo and restore the verified guest table and order paths.
- Build the offline guest shell, public cache, draft storage, exact-payload retry and stale-price protection.
- Wire guest, cashier, kitchen, waiter, reception and register flows to database-backed routes.
- Add a local Compose demo, seed a recipe-backed ingredient, and implement verified dump restoration.
- Preserve the original requirements and record verification results alongside the source.

## Completed in 0.9.5-dev since aecfaf3

- Verified multi-worker order, split and payment retries on MariaDB, plus rollback after an injected ledger write failure. Added unpaid bill voids, pending payment discard, cash and manual digital refund recording, and settlement allocations that preserve invoice totals.
- Added catalog entry creation, branch price and availability editing, Urdu and Roman Urdu dish translations, variants and extras in QR and counter carts, and branch kitchen station routing. Staff can create, edit and hide categories and variations, and create or update per-dish modifier groups.
- Added supplier records, purchase drafts, approval and idempotent full receiving. Capture actual stock batch costs on preparation and surface known recipe stock cost in branch reporting.
- Added CLI provisioning for a restaurant and first owner, branch staff creation, password resets and access revocation, and table access renewal.
- Added floor plan editing, reservations with overlap checks and seating, branch notification acknowledgement and a LAN receipt queue with a worker. Verified queue submission and retry identity. Physical printing remains open.
- Added customer records, tracked marketing consent, audited manual loyalty adjustments, expense draft and approval, and branch coupon administration and counter redemption.
- Added outbound order-summary archival with an opt-in HTTPS receiver. Receiver deduplicates by edge identity and sequence, rejects conflicting duplicates, and never imports live order or payment rows.
- Added cashier-entered drawer adjustments, independent approval of closing variances, and a download of branch ledger postings by business date.
- Added staff-managed pickup and delivery zones with server-quoted delivery fees, restricted contact details, and pickup-code handover.
- Added optional Groq dining and business advisors. The local recommendation and sales summary remain available with Groq disabled or unavailable.
- Added auditable stock lot additions and discards, visible lot expiry, and expiry-aware selection for recipe deductions.

## Completed in 0.9.6-dev since 5cd78a0

- Goods receiving supports partial shipments, retry-safe receipts, and outstanding quantities per ingredient.
- Finance staff can record supplier payments against the unpaid value of received stock, with replay protection and a purchase-level balance.
- Categories can specify daily service hours, including overnight windows. Checkout revalidates availability against the restaurant’s local time.
- Staff can clock in and out. Managers can review branch attendance and close another employee’s shift with a recorded reason.
- Modifier groups can be shared across dishes. Staff can retire and restore options without changing historical orders.
- Staff can transfer an active party within its branch. The same session, open service requests and orders move with the party, including queued guest checkout after reconnect.
- Floor markers can be dragged and saved. The coordinate inputs remain available for keyboard use.
- Stock lots raise a branch alert as expiry approaches and again once expired. The scheduled scan deduplicates each phase.
- Unused stock from eligible order cancellations returns to the original lots at their recorded cost. Older deductions without lot records require an audited adjustment.
- Financial acceptance covers branch-specific inclusive and exclusive tax, service-charge tax treatment, three-way invoice splits, separate drawers, and branch ledger totals.

- Managers can schedule, reschedule and cancel individual shifts. Staff see their upcoming assignments in Attendance.

- Authorized staff can download a customer’s recorded profile, addresses, consent, loyalty and linked order summaries as JSON. The request is audited.

## Completed in 0.9.7-dev since 1269662

- Kitchen timing reports show per-station ticket counts and recorded wait and turnaround averages by business date.

- Staff can mute optional notifications in their own inbox. The scheduler escalates overdue service requests to branch managers once.

- POS can link a customer by exact contact. Customer profiles show linked orders from the current branch and recent loyalty activity.

- Verified payments on newly linked orders earn points from recorded net sales. Refunds reverse points once, including across split invoices.

- Finance administrators can stream an audited, tenant-wide operational JSON export across the restaurant’s branches.

- Competing register opens serialize by drawer and staff account. Multi-worker testing verifies exclusive ownership and a balanced handover to a second cashier.

## Remaining work

1. Add fiscal settlement and hardware reconciliation. Validate fiscal treatment in the intended deployment. Validate on a physical LAN with iOS and Android.
2. Complete accounting-grade profit reports and reconcile legacy deductions that lack lot records.
3. Expand all branch-role and tenant isolation coverage. Add production onboarding UI and retention controls.
4. Add table merge, printer hardware and cash drawers.
5. Add campaign delivery and attribution, expense reconciliation, public ordering, delivery routing and driver tracking, and multilingual dining advice. Add a complete Urdu and Roman Urdu experience with RTL QA.
6. Extend optional archival beyond order summaries to operation events and reconciliation, with edge ownership and explicit conflict handling. Validate duplicate recovery during physical WAN flaps.
7. Validate real fiscal requirements, reconcile trial payments and physical receipts, run performance and accessibility checks, and repeat deployment restoration on representative hardware.
