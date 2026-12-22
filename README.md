# Guest Wi-Fi & PMS Integration Services (PHP / Laravel Excerpt)

A focused, sanitized excerpt from a production hospitality guest-access and billing platform (Spotiva) written in PHP 8.2+ and Laravel. All credentials, hostnames, customer data, and region-specific vendor names have been replaced with generic interfaces and placeholders.

## What This Module Does

This module bridges a local MySQL/MariaDB application database with four external systems:

1. **Hotel PMS REST API (`PmsClient`, `GuestSyncService`)**
   - Polls the hotel Property Management System for in-house residents and reconciles check-ins, stay extensions, VIP upgrades, and check-outs.
   - Falls back to a real-time lookup on guest login so newly checked-in guests can connect immediately before the next scheduled sync.
   - Tracks sync freshness (`STALE_MINUTES = 30`) so a failing PMS endpoint never silently extends expired guest sessions indefinitely.

2. **External SQL Server Write-Back (`HotelDbWriter`)**
   - Uses raw `PDO` (`pdo_dblib` / FreeTDS) with parameterized queries and strict identifier whitelisting to push each guest's generated Wi-Fi credentials back into the hotel's reception database.
   - Tracks pending rows (`hoteldb_pushed_at`) and halts the batch cleanly on connection failures for automatic retry on the next sync.

3. **RADIUS / MikroTik Session Control (`RadiusClient`, `AccessService`)**
   - Manages RADIUS account lifecycles (package assignment, checkout grace periods, quota/expiry enforcement).
   - Sends RFC 5176 RADIUS `Disconnect-Request` (CoA) packets to MikroTik NAS routers via `radclient` using argument-array process execution (no shell interpolation), with local `radacct` fallback if an Accounting-Stop packet is lost.

4. **Transactional Payment Workflow (`PurchaseService`, `PaymentGatewayInterface`)**
   - Implements a two-phase redirect payment flow (`payRequest` -> `verify` / `inquiry` -> `settle`, with automatic `reversal` on post-callback errors).
   - Uses `DB::transaction`, `lockForUpdate()`, and constant-time `hash_equals()` reference checks so duplicate callbacks or browser refreshes are strictly idempotent.
   - Dispatches SMS receipts inside `DB::afterCommit()` so notifications are never sent for rolled-back transactions.

5. **Encrypted Runtime Configuration (`Settings`)**
   - Database-backed key/value settings with transparent caching and `APP_KEY` encryption for secret keys (`pms.token`, `radius.secret`, `hoteldb.password`, `payment_gateway.password`, `sms.token`).

## Structure

```text
app/
├── Models/
│   ├── Guest.php                   # In-house guest model with encrypted Wi-Fi password & dirty-state reset
│   ├── Nas.php                     # RADIUS NAS router registry
│   ├── NetAccount.php              # RADIUS account, quota scopes, status & speed/data formatting
│   ├── Order.php                   # Payment order state & gateway reference fields
│   ├── Package.php                 # Internet plans (resident, paid, voucher) with VAT calculation
│   └── RadAcct.php                 # FreeRADIUS accounting session model
├── Services/
│   ├── AccessService.php           # RADIUS identity lifecycle & checkout grace-period logic
│   ├── Payment/
│   │   ├── PaymentGatewayInterface.php
│   │   └── PurchaseService.php     # Idempotent transactional payment verification & settlement
│   ├── Pms/
│   │   ├── GuestSyncService.php    # Batch reconciliation, live lookup fallback, checkout revocation
│   │   ├── HotelDbWriter.php       # Parameterized PDO write-back to external SQL Server
│   │   └── PmsClient.php           # Bearer-authenticated REST client for hotel PMS
│   ├── Radius/
│   │   └── RadiusClient.php        # RFC 5176 CoA Disconnect-Request client for MikroTik/FreeRADIUS
│   └── Sms/
│       └── SmsSenderInterface.php
└── Support/
    └── Settings.php                # Cached DB settings with automatic encryption of secret keys
```

## Note on Running

This repository is an **architectural code sample** extracted from a larger Laravel application rather than a standalone bootable app (application bootstrap, migrations, controllers, and vendor packages are omitted). Every PHP file passes `php -l` syntax verification on PHP 8.2+. See `.env.example` for the expected environment configuration.
