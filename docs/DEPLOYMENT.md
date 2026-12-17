# Edge setup and recovery

The loopback demo in the [README](../README.md) is the verified starting point. For a LAN assessment, plan a dedicated Linux edge host, wired to the router, and store both database volumes and separate backups on persistent media.

## LAN and HTTPS

1. Configure a DHCP reservation or static address for the edge host. Set the edge hostname under a domain you control.
2. Configure the restaurant DNS resolver so that hostname resolves to the edge IP inside the staff and guest networks. Use split DNS if a separate public service uses the same domain.
3. Obtain a publicly trusted certificate for that hostname while WAN is available. DNS-01 allows issuance without exposing the edge application. Put the certificate and intermediate chain in `certs/fullchain.pem` and the restricted private key in `certs/privkey.pem`. Schedule renewal before certificate expiry and reload Nginx after successful renewal.
4. Permit staff LAN and guest Wi-Fi access to TCP 443 on the edge. Block guest-to-guest traffic, access to staff devices and management ports, and public reachability of MariaDB and PHP-FPM. Restrict staff endpoints at the network or proxy layer before live service. Keep customer routes and the local assets accessible from the guest network.
5. Set `APP_URL` to the exact edge HTTPS origin before printing permanent table QR codes. Use a separate Wi-Fi QR sign or provide the network name and password to guests. Test local DNS independently on Android and iOS, including private DNS settings, trust chain, and first-visit navigation during a WAN outage.

## Start the TLS stack

Copy `.env.example` to `.env`, set the hostname and generate independent database passwords and an application key. Use `openssl rand -hex 24` for each database password and `printf 'base64:%s\n' "$(openssl rand -base64 32)"` for the app key. Restrict `.env` and private keys to their administrators.

```sh
docker compose build
docker compose up -d --wait db
docker compose run --rm backend php artisan migrate --force --no-interaction
docker compose up -d
curl -f https://pos.example.com/up
```

The TLS stack can host the app. Production tenant onboarding, staff network policy, certificate renewal and deployment validation still need completion. The demo seeder accepts local or testing environments and should be run only against synthetic data.

## Backup and restoration

```sh
sh scripts/backup/database.sh
sh scripts/restore/verify.sh backups/db-TIMESTAMP.sql
```

The backup creates a consistent MariaDB SQL dump and relative SHA-256 checksum. The verification script restores into a newly created, network-isolated container and checks table integrity and row counts. The script removes only its own disposable container and volume. Back up the deployed certificate files, configuration and uploaded assets separately using encrypted storage under restaurant control.

For actual recovery, stop writes, preserve the failed deployment, set up a clean isolated replacement instance and restore its database using `mariadb` with the backup as standard input. Confirm schema, row counts, payment totals, selected receipts, and restore of dependent files and configuration before switching traffic. For container installs without WAN, pull and build all images on a connected host and transfer them using `docker image save` and `docker image load`.

## Troubleshooting

- First-time QR load fails on Wi-Fi. Check the phone's DNS resolver, guest VLAN firewall access, the QR hostname, and the complete certificate chain.
- A previously loaded menu opens but orders remain pending. Restore access to the edge and keep the original tab open. Check the table session with staff before resubmitting an uncertain order.
- Cash cannot be recorded. Open a register for the current staff user and confirm the invoice is still outstanding.
- Deployment behind a corporate resolver rewrites TLS. Build with its trusted CA as the optional BuildKit secret `proxy_ca`. Keep the CA out of application images and leave verification enabled.

### Provision the first owner

After production migrations, create the first restaurant and owner interactively.

```sh
docker compose run --rm backend php artisan restaurant:provision "Restaurant Name" owner@example.com
```

For unattended setup pass `--password-file` with a protected file mounted into the command container. The command creates one branch, floor, table, station, register, and stock location. An owner can add the first product from **Edit menu** and authorized staff from **Team**.

### LAN receipt delivery

Configure a private IPv4 ESC/POS printer on TCP 9100 under **Printers**, and enable the optional local worker with `docker compose --profile printer up -d`. Queue a paid receipt from its invoice. **Sent** means the worker wrote the receipt bytes to the connection. Inspect **sending** or **uncertain** jobs and confirm the outcome at the printer before deciding whether to print another copy. A failed connection can be retried from the queue. Browser printing remains available for multilingual receipts.

### Optional order-summary archive

Use a separate Laravel installation behind a trusted HTTPS origin. Configure `TRIFOLD_SYNC_RECEIVE=true` only on that archive. Set matching `TRIFOLD_SYNC_SOURCE_ID` and `TRIFOLD_SYNC_TOKEN` on the selected source edge and its receiver. Use a stable UUID per source and a randomly generated token of at least 32 characters. Keep these values in protected deployment settings. On the source, set `TRIFOLD_SYNC_DESTINATION` to the HTTPS archive origin and schedule this command separately from checkout.

```sh
php artisan edge-sync:send restaurant-slug
```

The command sends order number, channel, public order ID and total. Its receiver stores an append-only archive without touching live order, payment or inventory records. A missing acknowledgement leaves events queued with backoff. Keep the same source UUID when retrying or restoring the same edge database. For a new independent edge, use a new source identity. The current receiver configuration accepts one configured source. Multi-entity synchronization remains open.


### Optional Groq advisors

The guest meal suggestion and the staff business-day summary work locally by default. To enable the online actions, configure the server with `TRIFOLD_GROQ_KEY` and set `TRIFOLD_GROQ_DINING=true`, `TRIFOLD_GROQ_BUSINESS=true`, or both. Set `TRIFOLD_GROQ_MODEL` for the model supported by your Groq account. Keep the key in the protected backend environment.

The online action requires an explicit request. Dining sends numeric menu identifiers, prices and serving counts, plus the chosen headcount and budget. Business sends authorized branch report aggregates, the business date, timezone and currency. Groq unavailability leaves the local options available. Checkout and reporting can run with both settings disabled.

### Restaurant catalog

Edit menu manages categories, dish variations and per-dish modifier groups. Category visibility and variation availability apply restaurant-wide. Branch pricing, availability and kitchen station overrides apply only to the active branch. The edge rejects a queued selection if its variation was disabled or its recorded amount no longer matches the current menu.

### Stock adjustments

Open a balance in Stock to review its lots and expiry dates, add counted stock with a unit cost, or discard a quantity from a specific lot with a reason. The balance remains a physical on-hand count until expired lots are discarded. Preparation deductions select unexpired lots using the restaurant’s local date. Warehouses should record stock disposal through the same form to keep the location totals current.

### Dispatch and cash review

In Dispatch, a branch manager can enable staff-managed orders and add delivery zones with fees and minimums. Staff take pickup or delivery orders in POS. A pickup handover requires the customer's code after the kitchen marks the order ready. The dispatch desk is permission-scoped and delivery contact details are encrypted with the backend application key. Retain that key with the protected backup recovery material.

Use Registers to record cash added or removed with a reason and to close a shift with a counted amount. A different staff member with register review permission can approve a discrepancy in the same branch. The adjustment and approval are audited. Sales can download branch ledger postings for the selected business day with amounts in minor currency units.


### Stock expiry alerts

Lots expiring within three restaurant-local calendar days raise a branch alert. Run the scheduled scan to surface later changes as time passes. On Docker Compose, start it with `docker compose --profile scheduler up -d scheduler`. On a native installation, run Laravel’s `php artisan schedule:run` every minute. To scan immediately, run `php artisan inventory:expiry-alerts` on the edge. Each lot can raise one approaching-expiry alert and one expired alert while stock remains in the lot.


### Returning unused stock

In Orders, a staff member with cancellation and inventory permissions can cancel an unbilled order in preparation and return its unused ingredients to their original lots. Record the reason in the return form. Lot balances and the original recorded cost reverse together. A deduction made before lot allocation was recorded requires a separate audited stock adjustment.


### Shift schedules and customer exports

Managers can schedule, reschedule and cancel future shifts in Attendance using the restaurant’s time zone. Employees see their upcoming shifts there. Recorded clock times remain available in the attendance history.

Customers provides a JSON download to staff with both customer-management and backup permissions. The export contains profile and contact details, saved addresses, consent history, loyalty activity and linked order summaries. The audit log records the request.

The same scheduler checks open or accepted guest service requests every minute. Requests that remain overdue after five minutes raise one critical alert for branch managers. Staff can mute optional topics from their own notification panel.

New counter orders linked to a customer snapshot the branch loyalty rate. Verified sales earn points from posted revenue, excluding taxes, service and delivery charges. Refunds recalculate the award and may leave a negative balance if the points were already redeemed.

Sales offers a restaurant-wide JSON download to staff with backup permission. The export includes operational records across the restaurant’s branches, such as catalog, stock, purchasing, customer and financial data. It omits credentials, access tokens and payment references. Keep the export under the restaurant’s normal data-access controls.
