# ExpiryGuard
Web-based expiry risk scoring and alert system for a local convenience store (PHP + HTML/CSS + JavaScript + Bootstrap + PostgreSQL).
The PHP pages contain no SQL logic: every read is a database **function**, every write is a **stored procedure**,
and the site logs in as a least-privilege database role (`app_owner` / `app_staff` / `app_manager`).

## Requirements
PostgreSQL 14+ and PHP 8+ with the `pdo_pgsql` extension enabled (XAMPP: in `C:\xampp\php\php.ini` remove the `;`
before `extension=pdo_pgsql` and `extension=pgsql`). Check with `php -m | findstr pgsql`.

## Setup
```bash
createdb -U postgres expiryguard_db
cd database
for f in 01_schema 02_functions 03_triggers 04_procedures 05_load_data 06_indexes 07_roles 09_app_support 10_transactions 11_permissions; do
  psql -U postgres -d expiryguard_db -f $f.sql; done      # 05 loads 1,000,000+ rows (1-3 min)
cd ..
php -S localhost:8000                                       # http://localhost:8000
```
Loaded the database before the product filters were added? Also run `psql -U postgres -d expiryguard_db -f 12_product_filters.sql` (safe to repeat).

Logins: `owner01` / `Owner#2026` (full access), `staff01` / `Staff#2026` (receive stock, record stock-outs, alerts),
`manager01` / `Manager#2026` (read-only, sees only the sections the owner grants under **Permissions**; every change is listed under **Audit**).
Optional env vars: `DB_HOSTS`, `DB_PORTS`, `DB_NAME`, `OWNER_DB_PASSWORD`, `STAFF_DB_PASSWORD`, `MANAGER_DB_PASSWORD`.
For failover: `DB_HOSTS=192.168.1.10,192.168.1.20` and `DB_PORTS=5432,5432` (HA steps in `database/README.md`).

## Structure
`*.php` pages · `includes/` shared helpers, header and footer · `assets/` Bootstrap 5 (bundled, works offline), `app.js`, `style.css` (Green/White/Gold theme and font sizes, editable in the variables at the top) ·
`database/` SQL scripts in run order, plus `08_demo_tests.sql` for the database demo.
