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
