# Architecture

The restaurant edge server is the authority for menu availability, table sessions, orders, tickets, payments and inventory. The React production bundle, service worker, Laravel API and MariaDB database are served together on the restaurant network. Checkout and kitchen actions use same-origin HTTP with local polling. The service worker caches only the built shell and bundled menu media. IndexedDB keeps public menu snapshots, guest carts and pending submissions. Staff responses and payment actions use the live API.

```mermaid
flowchart LR
    guest[Guest phone] -->|LAN HTTPS| nginx[Nginx on the edge]
    staff[Staff terminals] -->|LAN HTTPS| nginx
    nginx -->|Bundled frontend assets| shell[React application]
    nginx -->|FastCGI| app[Laravel API]
    app --> sql[(MariaDB)]
    guest --- browser[(IndexedDB and shell cache)]
    app --> worker[Database queue and worker]
```

```mermaid
erDiagram
    RESTAURANTS ||--o{ BRANCHES : operates
    RESTAURANTS ||--o{ PRODUCTS : offers
    BRANCHES ||--o{ FLOORS : contains
    FLOORS ||--o{ DINING_TABLES : contains
    DINING_TABLES ||--o{ TABLE_SESSIONS : hosts
    TABLE_SESSIONS ||--o{ SESSION_DEVICES : authorizes
    TABLE_SESSIONS o|--o{ ORDERS : groups
    BRANCHES ||--o{ ORDERS : handles
    ORDERS ||--o{ ORDER_ITEMS : contains
    PRODUCTS ||--o{ ORDER_ITEMS : records
    ORDERS ||--o{ KITCHEN_TICKETS : routes
    ORDERS ||--o{ INVOICES : bills
    INVOICES ||--o{ PAYMENTS : settles
    PAYMENTS ||--o{ LEDGER_ENTRIES : posts
    PRODUCTS ||--o{ RECIPES : uses
    RECIPES ||--o{ RECIPE_ITEMS : contains
    BRANCHES ||--o{ INVENTORY_LOCATIONS : stocks
    INVENTORY_LOCATIONS ||--o{ INVENTORY_MOVEMENTS : records
    BRANCHES ||--o{ WAITING_ENTRIES : queues
    TABLE_SESSIONS ||--o{ SERVICE_REQUESTS : receives
    TABLE_SESSIONS ||--o{ FEEDBACK : receives
```

## Architecture decisions

1. **The edge database owns live transactions.** An ordinary LAN request reaches it with or without WAN. The existing transaction outbox records domain events. A cloud counterpart and replication protocol remain open.
2. **A browser submits the same key after an uncertain outcome.** Queued guest records have an immutable payload and device binding once submitted. The browser keeps the guest credential in tab session storage. A reload can retry that submission. If the original tab or session is lost, the order needs human reconciliation. Menu unit prices are checked again inside the transaction.
3. **Use service-worker cache versions tied to build content.** An updated worker waits for old tabs to close. API traffic remains live. A first visit requires the edge server to be available.
4. **Use stock and billing domain services for staff actions.** Existing transactional services remain the authority for ledger and inventory writes. Equal split invoice records carry allocated amounts and party labels. The order keeps the item breakdown.
