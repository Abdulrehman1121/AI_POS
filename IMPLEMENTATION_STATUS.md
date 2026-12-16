# Requirements matrix

Scope follows [the supplied master specification](docs/MASTER_REQUIREMENTS.txt). Status describes this source release, including existing code. See [Production Readiness](PRODUCTION_READINESS.md) for executed checks and [TASKS.md](TASKS.md) for the continuation queue.

| Section | Status | Implementation and evidence |
|---|---|---|
| 1. Non-negotiables | Partial | Same-origin assets, application authentication, optional external connectivity. Full localization and editable settings remain open. |
| 2. Stack | Partial | Laravel/Sanctum, React/TypeScript/Vite, Dexie, MariaDB, Nginx and Compose. Reverb and all required background integrations remain open. |
| 3. Offline architecture | Partial | `apps/frontend/scripts/service-worker.js`, `src/offline/`, guest routes, LAN guide, edge browser test. Cloud sync and physical WAN/LAN checks remain open. |
| 4. Tenancy | Partial | Existing hierarchy, explicit staff/guest route scoping, cross-restaurant table and menu tests. Need branch-role permission coverage across all workflows. |
| 5. Platform super admin | Schema only | Subscription, support, license and administrative models. No working console. |
| 6. Onboarding | Open | Seeder exists for demos. A production provisioning wizard and progress state remain open. |
| 7. Digital menu | Partial | `GuestWorkspace.tsx`, branch-specific prices and availability, notes, category search and bundled image. Full modifier UI and translations remain open. |
| 8. QR/table sessions | Partial | Permanent QR export, guest PIN, durable failed-attempt lock, expiry, close and clean. PIN rotation, approval UI, session transfer and QR administration remain open. |
| 9. Dining assistant | Partial | Local budget/portion recommendation in `offline/meal.ts`. No Groq provider, multilingual parsing, or allergy-aware recommendations. |
| 10. Cashier POS | Partial | Counter order, branch orders, kitchen state, invoice and payment panels. Held orders, discounts, refunds UI, and advanced touch workflows remain open. |
| 11. Floor and tables | Partial | Available, occupied and cleaning states, table order and bill status, table list. Interactive floor editor and transfer/merge remain open. |
| 12. Kitchen display | Partial | Tickets persisted by `OrderService`, preparation, ready and served buttons and local polling. Station views, print routing and timing analytics remain open. |
| 13. Waiter/service | Partial | Guest service and bill requests, completion and serve actions. Assigned waiter views, acknowledgments and escalation remain open. |
| 14. Waiting and reservations | Partial | Add, list, seat or remove waiting parties using branch and capacity checks. Reservation workflow remains open. |
| 15. Payments/registers | Partial | Open/close register, exact cash, equal splits, Raast/card/bank/wallet references and manual verification, printable receipt. Refunds UI, cash adjustments and fiscal reconciliation remain open. |
| 16. Menu management | Schema and reads | Branch catalog and pricing. Full menu editor, availability scheduling UI and bulk import remain open. |
| 17. Inventory/recipes | Partial | Recipe stock deduction and idempotency tested with a seeded ingredient. Branch stock balance view works. Receiving, adjustments, expiry and historical costing remain open. |
| 18. Purchasing | Schema only | Supplier, purchase and receipt models. Procurement workflows remain open. |
| 19. Finance | Partial | Existing payment ledger and expense schema. A branch daily sales ledger view is available. Expense management and financial statements remain open. |
| 20. CRM/loyalty | Schema only | Customer, consent and loyalty models. CRM workflows remain open. |
| 21. Marketing | Partial domain service | Existing promotion rules. Staff campaign and promotion tools remain open. |
| 22. Feedback/reviews | Partial | Anonymous guest feedback, recent staff view. Follow-up and Google Reviews surfaces remain open. |
| 23. Staff/permissions | Partial | Sanctum and catalog permissions enforced on staff endpoints. Staff admin, stronger identity and recovery remain open. |
| 24. Remote ordering/delivery | Schema and partial service | Some channel fields. Remote ordering and fulfillment UI remain open. |
| 25. Reports | Partial | Branch daily sales ledger totals and date filter. Historical costs, profits and exports remain open. |
| 26. Business assistant | Open | No report-backed assistant. |
| 27. Hardware | Partial | Browser receipt and QR export. ESC/POS, spooler integration, drawer and physical validation remain open. |
| 28. Pakistan settings | Partial | PKR, Asia/Karachi, Raast and manual digital workflows. Urdu, Roman Urdu, fiscal integrations and statutory validation remain open. |
| 29. Notifications | Partial domain service | Existing activity notifications. Staff notification center, delivery and preferences remain open. |
| 30. Design | Partial | Responsive staff and guest views, local fonts, controls, connection and empty states. Dark mode, RTL, advanced keyboard and accessibility coverage remain open. |
| 31. Data architecture | Partial | Existing migrations, edge ER diagram, SQLite and MariaDB migration verification. Full schema review remains open. |
| 32. Demo data | Partial | Three restaurants, eighteen tables, twelve dishes, three accounts, registers, and a recipe/stock fixture. Specified breadth of sample activity remains open. |
| 33. Security | Partial | Scoped roles, token expiry, PIN lockout, local assets and dependency fixes. Full threat model, retention and penetration review remain open. |
| 34. Reliability | Partial | Durable guest retry, idempotent order and payment paths, price and session revalidation, ledger/stock transactions. Concurrent failure testing remains open. |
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
