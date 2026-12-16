# Edge API

All paths below use the `/api` prefix and use JSON except no-content responses. Staff requests use an expiring Sanctum bearer token. Guest requests use the tab's table-session bearer token. Monetary values use integer minor units.

| Method and path | Purpose and request fields |
|---|---|
| POST `/login` | Staff sign-in with `email` and `password` |
| POST `/logout` | Revoke current staff token |
| GET `/menu/{qr}` | Public branch menu, restaurant and table identity |
| POST `/menu/{qr}/join` | Join with a four-digit `pin` and obtain a guest token |
| GET, POST `/guest/orders` | List table orders or submit `lines` and UUID `idempotency_key`. A line accepts `product_id`, `qty`, `note` and optional `expected_unit_price_minor` |
| POST `/guest/service` | Request waiter, water, tissues, cutlery, bill, or assistance using `type` |
| POST `/guest/feedback` | Anonymous `overall` rating from 1 to 5 and optional `comments` |
| GET `/staff/menu`, `/staff/tables`, `/staff/orders` | Read branch-scoped catalog and operation state |
| POST `/staff/tables/{id}/open`, `/close`, `/available` | Start with `guests`, close when settled, or finish cleaning |
| GET `/staff/tables/{id}/qr` | Return an SVG image data URI and configured menu URL |
| POST `/staff/orders` | Place a counter order with the same line and key format |
| POST `/staff/orders/{id}/transition` | Set `status` for supplied `item_ids` or all active items |
| POST `/staff/orders/{id}/invoice`, `/split` | Open a bill or create 2–12 equal invoices using `guests` |
| GET `/staff/invoices/{id}` | Read invoice details, line snapshots, and payment records |
| POST `/staff/invoices/{id}/pay` | Record `method`, `amount_minor`, UUID `idempotency_key`, and `tendered_minor` or provider `reference` |
| POST `/staff/payments/{id}/verify` | Manually verify pending digital payment |
| GET `/staff/registers` | Get active branch registers and the current user's sessions |
| POST `/staff/registers/{id}/open`, `/staff/register-sessions/{id}/close` | Open with `opening_minor` or reconcile with `actual_minor` |
| GET `/staff/service`, POST `/staff/service/{id}/complete` | List and complete open service requests |
| GET, POST `/staff/waitlist` | List waiting parties or create one using `guest_name` and `adults` |
| POST `/staff/waitlist/{id}/seat`, `/remove` | Seat at `table_id` or remove from the queue |
| GET `/staff/reports/sales?date=YYYY-MM-DD` | Branch ledger totals and verified payments for a local business date |
| GET `/staff/inventory/balances` | Branch inventory balances by ingredient and location |
| GET `/staff/feedback` | List recent branch feedback |

The guest submission response has `order` and `replay` fields. Retries use the same credential, key and payload. A changed or unavailable line yields HTTP 422 without writing the order. An unrelated submission using the same key yields HTTP 409. Other statuses include 401 for expired credentials, 403 for a denied role, 404 for unavailable or out-of-scope resources, and 429 for request limits.
