# Production Readiness Report

**Trifold Restaurant OS 0.9.5-dev is a development release.** Working edge operations are available for synthetic demonstrations. The feature matrix and continuation list show the remaining commercial-release work.

## Verified workflows

- Fresh mobile-sized Chromium context loads the QR menu with non-edge requests blocked. A test relay drops every request to the edge during a later disconnection. The service worker loads the shell, and the cached menu, draft, and pending submission survive reloads. Reconnecting creates one database order with the queued kitchen note.
- Using real MariaDB records, staff start preparation, mark food ready and served, complete a bill request, split an invoice, take cash, verify a Raast reference, and reach the paid receipt screen. Staff can reconcile the cash shift with zero variance.
- A guest submits anonymous feedback. Staff read it, close and clean the table, and seat a party from the waiting list. Branch sales totals and a stock balance display correctly during the browser flow.
- PHP feature tests cover stale prices, guest token expiry, PIN attempts, cross-restaurant access, order idempotency, preparation stock movements, payment replay, split payment, and branch sales totals.
- The pristine SQLite demo snapshot passes `PRAGMA quick_check`. It includes three restaurants, eighteen tables, twelve dishes and three registers. A MariaDB dump from the packaged Compose acceptance run was restored into an isolated container and checked with `mariadb-check`.

## Automated checks

| Check | Result |
|---|---|
| PHP lint and changed-file Pint | Passed |
| PHPUnit | 24 tests, 350 assertions passed |
| Standalone money smoke checks | 5 passed |
| Frontend type check and production bundle | Passed |
| Frontend lint and recommendation tests | Passed, 2 unit tests |
| Chromium edge scenario | Passed against MariaDB |
| Composer and npm dependency audits | Baseline audit passed after updating six Symfony packages |
| Docker build and local service validation | Both 0.9.5-dev images built. A fresh Compose install migrated, seeded and passed the full Chromium acceptance scenario against MariaDB. TLS smoke checks passed on the baseline release. |
| Live LAN outage, hardware and statutory checks | Outstanding |

Provider verification is a manual reference check against an external payment record. The edge app does not transmit electronic payments. The printed receipt is an application document. Fiscal integration and statutory approval remain outstanding. No throughput, latency, peak-load, or cross-device performance claims have been validated.

## Release blockers and operational limits

- Complete production onboarding, hardware integration and certification, historical costing and profit reports, broader role/tenant isolation tests, cloud synchronization, full multilingual RTL, and the advanced management modules.
- Validate first-time Android/iOS access with an actual WAN outage on restaurant Wi-Fi. Validate trusted HTTPS, certificate renewal, guest/staff network boundaries and real-time behavior at restaurant load.
- Test printers, cash drawers, payment reconciliation, backup storage custody and a complete hardware replacement recovery.
- Conduct a full security review and verify statutory tax and fiscal requirements in the intended deployment. Select the software's distribution license before commercial release.

See the [0.9.4-dev validation record](docs/validation/edge-094.md) for environment details. Earlier 0.9.3-dev logs in `docs/validation/` are historical. The development release continues the supplied repository and preserves those records for comparison.

## Continuation from aecfaf3

The extended Chromium scenario also covered branch pricing and translations, category and modifier editing, chosen variations and add-ons through offline checkout, station routing, receipt queue deduplication, reservations, staff access, purchase receiving, stock lot adjustments, loyalty and consent, expense approval, counter coupons, staff pickup handover, independent cash variance approval, and branch ledger CSV download. Multi-worker MariaDB checks raced order, split and payment submissions and confirmed that an injected ledger write failure left payment and drawer state unchanged. Receiver tests covered archive replays, conflicts and retry after a missing acknowledgement. The archive currently contains order summaries only.

The printer worker is opt-in. The browser suite exercised job creation and reuse. Physical printing and drawer control, independent WAN tests, fiscal workflows, and full operational and security review remain outstanding.

The optional advisors use Groq only when enabled and explicitly requested. Automated tests simulate its replies and downtime. No live Groq key or physical payment, printing or delivery hardware was used.
