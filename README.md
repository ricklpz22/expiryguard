# ExpiryGuard
Web-based expiry risk scoring and alert system for a local convenience store (PostgreSQL + Flask).
The app contains no SQL logic: every read is a database **function**, every write is a **stored procedure**,
and the app logs in as a least-privilege database role (`app_owner` / `app_staff`).

## Setup
```bash
createdb -U postgres expiryguard_db
cd database
for f in 01_schema 02_functions 03_triggers 04_procedures 05_load_data 06_indexes 07_roles 09_app_support 10_transactions 11_permissions; do
  psql -U postgres -d expiryguard_db -f $f.sql; done      # 05 loads 1,000,000+ rows (1-3 min)
cd .. && python -m venv .venv && source .venv/bin/activate   # Windows: .venv\Scripts\activate
pip install -r requirements.txt
python app.py                                               # http://127.0.0.1:5000
```
Logins: `owner01` / `Owner#2026` (full access), `staff01` / `Staff#2026` (receive stock, record stock-outs, alerts), `manager01` / `Manager#2026` (read-only, sees only the sections the owner grants under **Permissions**; every change is listed under **Audit**).
Configure with env vars: `SECRET_KEY`, `DB_HOSTS`, `DB_PORTS`, `DB_NAME`, `OWNER_DB_PASSWORD`, `STAFF_DB_PASSWORD`, `MANAGER_DB_PASSWORD`.
For failover set `DB_HOSTS=localhost,localhost DB_PORTS=5433,5434` (see `database/README.md` for the HA setup).

## Structure
`app.py` routes · `templates/` pages · `static/style.css` responsive styles · `database/` SQL scripts, in run order
and `08_demo_tests.sql` for the database demo.

## Push to GitHub
```bash
git init && git add . && git commit -m "ExpiryGuard: initial commit"
git branch -M main
git remote add origin https://github.com/<your-username>/expiryguard.git
git push -u origin main
```
