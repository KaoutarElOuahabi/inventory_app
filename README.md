# Suprajit Inventory App — Deployment Guide

## Stack
- **PHP 8.x** (Hostinger shared hosting compatible)
- **MySQL 8.x**
- **No framework** — plain PHP, zero dependencies except PhpSpreadsheet for label import

---

## 1. Create Database

In phpMyAdmin (or CLI):
```sql
CREATE DATABASE suprajit_inventory CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Run `db/schema.sql` to create all tables.

For an existing database, run `db/migrate_inventories.sql` once before deploying
the multi-inventory version. It creates a legacy inventory and attaches all
existing labels and records to it, preserving history.

---

## 2. Configure

Edit `config.php`:
```php
define('DB_HOST', 'localhost');
define('DB_NAME', 'suprajit_inventory');
define('DB_USER', 'your_db_user');
define('DB_PASS', 'your_db_password');
```

---

## 3. Install PhpSpreadsheet (for label import)

```bash
composer require phpoffice/phpspreadsheet
```

Or upload the vendor/ folder if Composer isn't available.

---

## 4. Import Labels

Copy `List.xlsx` to `db/` folder, then run:
```bash
php db/import_labels.php
```

The import uses the active inventory. To choose a specific inventory, pass its
database ID: `php db/import_labels.php 2`.

## Inventory Cycles

Admins use **Inventories** to create a physical inventory or cycle count, activate
one cycle, and close it when finished. Use **Label Ranges** from that inventory to
generate labels. Data Entry and Control automatically work against the active
inventory, while Dashboard, Records, and Export can be filtered by historical
inventory cycles.

---

## 5. Upload to Hostinger

Upload all files to `public_html/inventory/` (or root).

Set correct permissions:
```bash
chmod 755 directories
chmod 644 php/css/js files
```

## Deploy to Railway

1. Push this project to a GitHub repository.
2. In Railway, create a new project and deploy the repository as a service.
3. Add a Railway MySQL service to the same project.
4. Railway detects `composer.json` and uses `railway.toml` to start PHP on Railway's assigned port.
5. In the web service Variables tab, reference the MySQL service variables:
	- `MYSQLHOST` → `${{MySQL.MYSQLHOST}}`
	- `MYSQLPORT` → `${{MySQL.MYSQLPORT}}`
	- `MYSQLDATABASE` → `${{MySQL.MYSQLDATABASE}}`
	- `MYSQLUSER` → `${{MySQL.MYSQLUSER}}`
	- `MYSQLPASSWORD` → `${{MySQL.MYSQLPASSWORD}}`
6. Connect to the Railway MySQL service and run `db/schema.sql` once.
7. Generate a public domain in the web service's Networking settings, then open `/login.php`.

The Railway database variables are read automatically by `config.php`; local `localhost` defaults remain available for development.

---

## 6. Create the First Administrator

The schema does not create a shared default account. Generate a unique password hash:

```bash
php -r "echo password_hash('CHOOSE-A-UNIQUE-PASSWORD', PASSWORD_DEFAULT), PHP_EOL;"
```

Insert the resulting hash into the database:

```sql
INSERT INTO users (name, login, password, role)
VALUES ('Administrator', 'admin', 'PASTE_HASH_HERE', 'admin');
```

---

## 7. First Steps (Admin)

1. Log in as admin
2. Go to **Master Data** → import your Part Numbers CSV
3. Go to **Users** → create operator accounts
4. Assign Areas and permissions per user
5. Users can now log in and start Data Entry / Control

---

## Pages

| URL | Role | Description |
|-----|------|-------------|
| `/login.php` | All | Login |
| `/index.php` | All | Home |
| `/entry/` | User (entry perm) | Data Entry |
| `/control/` | User (control perm) | Control |
| `/admin/dashboard.php` | Admin | KPI Dashboard |
| `/admin/records.php` | Admin | All records |
| `/admin/users.php` | Admin | User management |
| `/admin/master.php` | Admin | Part master data |
| `/admin/export.php` | Admin | Export CSV |
| `/admin/audit.php` | Admin | Audit log |

---

## Barcode Scanner

- USB/Bluetooth HID scanners: work out of the box (they type the barcode then Enter)
- Camera scanning: works on Chrome/Edge on Android and desktop (uses BarcodeDetector API)
- Safari iOS: BarcodeDetector not supported — type manually or use a HID scanner
