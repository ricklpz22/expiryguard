# ExpiryGuard – Database Layer (PostgreSQL 14+)
```bash
createdb -U postgres expiryguard_db
for f in 01_schema 02_functions 03_triggers 04_procedures 05_load_data 06_indexes 07_roles; do
  psql -U postgres -d expiryguard_db -f $f.sql; done      # then 08_demo_tests.sql
```
Data load takes ~1–3 min. Logins: `app_owner` / `app_staff` / `app_manager` (change passwords!).

## High Availability (Docker, streaming replication)
```bash
docker network create pgnet
docker run -d --name pg-primary --network pgnet -e POSTGRES_PASSWORD=secret -p 5433:5432 -v primary_data:/var/lib/postgresql/data postgres:16
docker exec pg-primary psql -U postgres -c "CREATE ROLE replicator REPLICATION LOGIN PASSWORD 'repl_pass';"
docker exec pg-primary bash -c 'echo "host replication replicator all scram-sha-256" >> $PGDATA/pg_hba.conf'
docker exec pg-primary psql -U postgres -c "SELECT pg_reload_conf();"
# (load the database into the primary now: run the SQL files against port 5433, THEN take the base backup)
docker run --rm --network pgnet -u postgres -v standby_data:/var/lib/postgresql/data -e PGPASSWORD=repl_pass \
  postgres:16 pg_basebackup -h pg-primary -U replicator -D /var/lib/postgresql/data -R -X stream -P
docker run -d --name pg-standby --network pgnet -p 5434:5432 -v standby_data:/var/lib/postgresql/data postgres:16
```
**Monitor:** primary → `SELECT client_addr,state,sent_lsn,replay_lsn FROM pg_stat_replication;` ·
standby → `SELECT pg_is_in_recovery(), pg_last_wal_replay_lsn();`
**Prove sync:** CALL a procedure on 5433, SELECT it on 5434. Writes on the standby fail (read-only).
**Failover:** `docker stop pg-primary` → `docker exec pg-standby psql -U postgres -c "SELECT pg_promote();"`
**App reconnect:** use `DB_HOSTS=localhost,localhost` and `DB_PORTS=5433,5434` (PHP PDO `host=localhost,localhost;port=5433,5434;target_session_attrs=read-write`) – the app
automatically connects to whichever server is the writable primary. Roles and data replicate, so logins still work.
