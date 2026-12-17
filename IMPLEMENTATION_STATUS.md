# Requirements matrix

Scope follows [the supplied master specification](docs/MASTER_REQUIREMENTS.txt). Status describes this source release, including existing code. See [Production Readiness](PRODUCTION_READINESS.md) for executed checks and [TASKS.md](TASKS.md) for the continuation queue.

| Section | Status | Implementation and evidence |
|---|---|---|
| 1. Non-negotiables | Partial | Same-origin assets, application authentication, optional external connectivity. Full localization and editable settings remain open. |
| 2. Stack | Partial | Laravel/Sanctum, React/TypeScript/Vite, Dexie, MariaDB, Nginx and Compose. Reverb and all required background integrations remain open. |
| 3. Offline architecture | Partial | `apps/frontend/scripts/service-worker.js`, `src/offline/`, guest routes, LAN guide, edge browser test. An opt-in archive receives order summaries without importing live transactions. Multi-entity cloud sync and physical WAN/LAN checks remain open. |
| 4. Tenancy | Partial | Existing hierarchy, explicit staff/guest route scoping, cross-restaurant table and menu tests. Need branch-role permission coverage across all workflows. |
| 5. Platform super admin | Schema only | Subscription, support, license and administrative models. No working console. |
| 6. Onboarding | Partial | CLI provisions a restaurant, branch, owner and operational defaults. Web onboarding remains open. |
| 7. Digital menu | Partial | `GuestWorkspace.tsx`, branch-specific prices and availability, notes, category search and bundled image. Guest variations, extras and translated product names/descriptions work. Full multilingual controls and administration remain open. |
| 8. QR/table sessions | Partial | Permanent QR export, guest PIN, durable failed-attempt lock, expiry, close and clean. Staff can renew access and rotate the join PIN. Approval UI, device transfer and QR administration remain open. |
| 9. Dining assistant | Partial | Local budget and portion recommendations plus an opt-in Groq suggestion validated against current menu IDs and the stated budget. Multilingual parsing and allergy-aware recommendations remain open. |
| 10. Cashier POS | Partial | Counter order, branch orders, kitchen state, invoice and payment panels. Cash and digital refund recording are available. Held orders, discounts and advanced touch workflows remain open. |
| 11. Floor and tables | Partial | Available, occupied and cleaning states, table order and bill status, table list. Floor editor supports dragging and coordinate inputs. Active sessions can move between available tables in a branch. Table merging remains open. |
| 12. Kitchen display | Partial | Tickets persisted by `OrderService`, preparation, ready and served buttons and local polling. Branch station assignment and filtering are available. Kitchen timing reports show wait and turnaround by station. Kitchen print routing remains open. |
| 13. Waiter/service | Partial | Guest service and bill requests, completion and serve actions. Overdue requests can escalate to branch managers. Assigned waiter views and request acknowledgments remain open. |
| 14. Waiting and reservations | Partial | Add, list, seat or remove waiting parties using branch and capacity checks. Reservations support branch table selection, overlap checks, cancellation and seating. |
| 15. Payments/registers | Partial | Open/close register, exact cash, equal splits, Raast/card/bank/wallet references and manual verification, printable receipt. Unpaid bill void, unverified payment correction and refunds available. Drawer movements and independent variance review are available. Fiscal reconciliation remains open. |
| 16. Menu management | Partial | Restaurant dish creation, category assignment, variation pricing and availability, per-dish modifier authorship, branch details, translations and station assignment. Daily and overnight service windows are supported. Shared groups can be reused and edited with confirmation. Modifier options can be retired and restored. Bulk import remains open. |
| 17. Inventory/recipes | Partial | Recipe stock deduction and idempotency tested with a seeded ingredient. Branch stock balance view works. Approved purchases add stock at their recorded unit cost. Preparation snapshots batch costs. Staff can add stock lots, discard against a specific lot, and see expiry. Preparation deductions select unexpired lots. Expiry alerts and exact lot returns for newly recorded deductions are available. Legacy lot reconciliation and complete profit reports remain open. |
| 18. Purchasing | Partial | Add suppliers, draft and approve purchase orders, and receive full or partial shipments into branch stock with per-ingredient outstanding quantities and retry-safe receipts. Finance staff can record supplier payments against the value received. Supplier credits and general-ledger reconciliation remain open. |
| 19. Finance | Partial | Existing payment ledger and expense schema. Branch sales and approved expense totals are available. Expense drafting and approval are implemented. Financial statements and accounting reconciliation remain open. |
| 20. CRM/loyalty | Partial | Customer records, consent history and bounded manual loyalty adjustments. An authorized customer data export includes linked order summaries. Counter orders can be linked to customers, and CRM shows branch order history and loyalty activity. Verified payments earn points from posted net sales and refunds reverse the corresponding award. |
| 21. Marketing | Partial domain service | Branch coupon setup, enable/disable and counter redemption. Campaign automation, outreach and attribution remain open. |
| 22. Feedback/reviews | Partial | Anonymous guest feedback, recent staff view. Follow-up and Google Reviews surfaces remain open. |
| 23. Staff/permissions | Partial | Sanctum and catalog permissions enforced on staff endpoints. Branch staff provisioning, password reset and revocation are available. Attendance and branch clock review are available. Staff can view upcoming shifts and managers can schedule, reschedule and cancel them. Stronger identity remains open. |
| 24. Remote ordering/delivery | Partial | Staff pickup and delivery checkout, zone fees, restricted contact details and dispatch handover. Public remote checkout, delivery routing, and tracking remain open. |
| 25. Reports | Partial | Branch daily sales ledger totals and date filter. Known recipe stock cost and completeness are displayed. CSV of branch ledger postings by business date is available. Authorized staff can also download a restaurant-wide operational JSON export. Accounting profit remains open. |
| 26. Business assistant | Partial | Local daily sales summary plus opt-in Groq summaries of authorized branch aggregates. Broader analytical and forecasting features remain open. |
| 27. Hardware | Partial | Browser receipt and QR export. Receipt queue and opt-in LAN ESC/POS worker are available. Physical printer and drawer validation remain open. |
| 28. Pakistan settings | Partial | PKR, Asia/Karachi, Raast and manual digital workflows. Urdu and Roman Urdu dish translations are available. Full UI localization, fiscal integrations and statutory validation remain open. |
| 29. Notifications | Partial | Branch alert inbox and acknowledgement over local polling. Per-user preferences and scheduled escalation for overdue guest service requests are available. |
| 30. Design | Partial | Responsive staff and guest views, local fonts, controls, connection and empty states. Dark mode, RTL, advanced keyboard and accessibility coverage remain open. |
| 31. Data architecture | Partial | Existing migrations, edge ER diagram, SQLite and MariaDB migration verification. Full schema review remains open. |
| 32. Demo data | Partial | Three restaurants, eighteen tables, twelve dishes, three accounts, registers, and a recipe/stock fixture. Specified breadth of sample activity remains open. |
| 33. Security | Partial | Scoped roles, token expiry, PIN lockout, local assets and dependency fixes. Full threat model, retention and penetration review remain open. |
| 34. Reliability | Partial | Durable guest retry, idempotent order and payment paths, price and session revalidation, ledger/stock transactions. Concurrent settlement and MariaDB ledger write rollback have been verified. Extended fault testing remains open. |
| 35. Backup/recovery | Partial | Checked database dump and disposable recovery. Automated schedule and full site disaster exercise remain open. |
| 36. Settings | Partial domain service | Existing SettingStore. Settings administration remains open. |
| 37. Required screens | Partial | Staff auth, orders, POS, tables, kitchen, service, registers, waiting list, sales, stock, feedback and guest menu. Additional required screens remain open. |
| 38. Deliverables | Partial | Monorepo, lockfiles, migrations, seeders, container definitions, scripts, architecture, API and operator guidance. Full deliverable set remains open. |
| 39. Installation | Partial | Linux/macOS/WSL Compose demo and operator LAN guide. Windows-native setup, onboarding and supported production rollout remain open. |
| 40. Testing | Partial | Unit, API/database and browser coverage for the edge path. Physical WAN, multiple terminals under load and full role matrix remain open. |
| 41. Acceptance | Partial | Edge browser scenario exercises an operational subset against MariaDB. Full acceptance needs physical LAN, profit reports, cloud sync and the other unimplemented steps. |
| 42. Readiness | In development | See the readiness report for checks and release blockers. |
| 43. Execution | Ongoing | Source continues the supplied Git checkout. See persistent task list. |
| 44. Final delivery | Partial | Working development release with reproducible setup and source. Full commercial completion is outstanding. |
