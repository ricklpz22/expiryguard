SET ROLE eg_dbo;
SET search_path = expiryguard, public;
\timing on
-- BEFORE: note the Seq Scan and execution time
EXPLAIN (ANALYZE, BUFFERS) SELECT SUM(quantity) FROM inventory_transactions
 WHERE product_id = 10 AND txn_date >= now() - interval '14 days';
EXPLAIN (ANALYZE, BUFFERS) SELECT * FROM inventory_transactions WHERE batch_id = 500;
EXPLAIN (ANALYZE, BUFFERS) SELECT batch_id, expiry_date FROM stock_batches
 WHERE qty_on_hand > 0 AND status <> 'DEPLETED' ORDER BY expiry_date LIMIT 50;

RESET ROLE;
CREATE EXTENSION IF NOT EXISTS pg_trgm;
SET ROLE eg_dbo;

CREATE INDEX IF NOT EXISTS idx_txn_product_date   ON inventory_transactions (product_id, txn_date DESC);  -- sales-rate lookups
CREATE INDEX IF NOT EXISTS idx_txn_batch          ON inventory_transactions (batch_id);                   -- FK + batch history
CREATE INDEX IF NOT EXISTS idx_txn_date_type      ON inventory_transactions (txn_date, txn_type);         -- waste reports
CREATE INDEX IF NOT EXISTS idx_batches_product    ON stock_batches (product_id);                          -- FK
CREATE INDEX IF NOT EXISTS idx_batches_fefo       ON stock_batches (expiry_date) WHERE qty_on_hand > 0;   -- FEFO list
CREATE INDEX IF NOT EXISTS idx_batches_risk       ON stock_batches (risk_level)  WHERE qty_on_hand > 0;   -- risk filters
CREATE INDEX IF NOT EXISTS idx_alerts_open        ON expiry_alerts (alert_id)    WHERE NOT acknowledged;  -- open alerts
CREATE INDEX IF NOT EXISTS idx_products_name_trgm ON products USING GIN (product_name gin_trgm_ops);     -- ILIKE '%...%' search
CREATE INDEX IF NOT EXISTS idx_products_sku_trgm  ON products USING GIN (sku gin_trgm_ops);              -- SKU trigram search
CREATE INDEX IF NOT EXISTS idx_audit_table_time   ON audit_log (table_name, changed_at DESC);             -- audit trail filter
ANALYZE products; ANALYZE stock_batches; ANALYZE inventory_transactions; ANALYZE expiry_alerts; ANALYZE audit_log;

-- AFTER: expect Index/Bitmap scans and much lower execution time
EXPLAIN (ANALYZE, BUFFERS) SELECT SUM(quantity) FROM inventory_transactions
 WHERE product_id = 10 AND txn_date >= now() - interval '14 days';
EXPLAIN (ANALYZE, BUFFERS) SELECT * FROM inventory_transactions WHERE batch_id = 500;
EXPLAIN (ANALYZE, BUFFERS) SELECT batch_id, expiry_date FROM stock_batches
 WHERE qty_on_hand > 0 AND status <> 'DEPLETED' ORDER BY expiry_date LIMIT 50;
EXPLAIN (ANALYZE) SELECT * FROM fn_waste_report(current_date - 30, current_date);
