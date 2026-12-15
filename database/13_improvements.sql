-- Incremental improvements (safe to run more than once). Run as superuser after 11_permissions.sql.
SET ROLE eg_dbo;
SET search_path = expiryguard, public;

-- 1. Lightweight product list for dropdowns (avoids aggregating 20,000+ stock_batches)
CREATE OR REPLACE FUNCTION fn_product_options()
RETURNS TABLE(product_id int, product_name text)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = expiryguard, public AS $$
  SELECT p.product_id, p.product_name::text
  FROM products p
  WHERE p.is_active
  ORDER BY p.product_name $$;

-- 2. Optimized fn_search_products: filter qty_on_hand > 0 in the JOIN to skip depleted batches
CREATE OR REPLACE FUNCTION fn_search_products(p_term text DEFAULT NULL, p_category_id int DEFAULT NULL, p_risk text DEFAULT NULL)
RETURNS TABLE(product_id int, sku text, product_name text, category_name text, unit_price numeric,
              total_on_hand bigint, nearest_expiry date, highest_risk text)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = expiryguard, public AS $$
  SELECT x.* FROM (
    SELECT p.product_id, p.sku::text AS sku, p.product_name::text AS product_name, c.category_name::text AS category_name,
           p.unit_price, COALESCE(SUM(b.qty_on_hand),0)::bigint AS total_on_hand,
           MIN(b.expiry_date) FILTER (WHERE b.qty_on_hand > 0) AS nearest_expiry,
           (CASE MAX(CASE b.risk_level WHEN 'HIGH' THEN 3 WHEN 'MODERATE' THEN 2 ELSE 1 END) FILTER (WHERE b.qty_on_hand > 0)
              WHEN 3 THEN 'HIGH' WHEN 2 THEN 'MODERATE' WHEN 1 THEN 'LOW' ELSE 'NONE' END)::text AS highest_risk
    FROM products p JOIN categories c ON c.category_id = p.category_id
    LEFT JOIN stock_batches b ON b.product_id = p.product_id AND b.qty_on_hand > 0
    WHERE p.is_active AND (p_term IS NULL OR p.product_name ILIKE '%'||p_term||'%' OR p.sku ILIKE p_term||'%')
      AND (p_category_id IS NULL OR p.category_id = p_category_id)
    GROUP BY p.product_id, c.category_name) x
  WHERE p_risk IS NULL OR x.highest_risk = upper(p_risk)
  ORDER BY x.product_name $$;

-- 3. Auto-acknowledge open expiry alerts when a batch is depleted to 0 units
CREATE OR REPLACE FUNCTION trg_fn_apply_txn() RETURNS trigger LANGUAGE plpgsql SET search_path = expiryguard, public AS $$
DECLARE v stock_batches%ROWTYPE; r record;
BEGIN
  IF NEW.txn_type = 'STOCK_IN' THEN RETURN NULL; END IF;
  UPDATE stock_batches SET qty_on_hand = qty_on_hand - NEW.quantity,
         status = CASE WHEN qty_on_hand - NEW.quantity = 0 THEN 'DEPLETED' ELSE status END
  WHERE batch_id = NEW.batch_id RETURNING * INTO v;
  IF v.qty_on_hand > 0 THEN
    SELECT * INTO r FROM fn_calc_risk(v.expiry_date, fn_cover_days(v.product_id));
    UPDATE stock_batches SET risk_score = r.risk_score, risk_level = r.risk_level WHERE batch_id = v.batch_id;
  ELSE
    UPDATE expiry_alerts SET acknowledged = true, acknowledged_by = NEW.performed_by
    WHERE batch_id = v.batch_id AND NOT acknowledged;
  END IF;
  RETURN NULL;
END $$;

-- 4. Permissions for fn_product_options and manager section mapping
REVOKE ALL ON ROUTINE fn_product_options FROM PUBLIC;
GRANT EXECUTE ON ROUTINE fn_product_options TO eg_viewer;

UPDATE access_sections
SET routines = ARRAY['fn_fefo_list', 'fn_search_products', 'fn_product_options']
WHERE section = 'batches' AND NOT ('fn_product_options' = ANY(routines));

UPDATE access_sections
SET routines = ARRAY['fn_transactions', 'fn_transaction_count', 'fn_search_products', 'fn_product_options']
WHERE section = 'transactions' AND NOT ('fn_product_options' = ANY(routines));

SELECT _sync_manager_grants();

-- 5. Trigram search & audit trail indexes (matching VeriScholar's pg_trgm + audit indexing)
RESET ROLE;
CREATE EXTENSION IF NOT EXISTS pg_trgm;
SET ROLE eg_dbo;
CREATE INDEX IF NOT EXISTS idx_products_name_trgm ON products USING GIN (product_name gin_trgm_ops);
CREATE INDEX IF NOT EXISTS idx_products_sku_trgm  ON products USING GIN (sku gin_trgm_ops);
CREATE INDEX IF NOT EXISTS idx_audit_table_time   ON audit_log (table_name, changed_at DESC);
ANALYZE products; ANALYZE audit_log;

-- 6. Paginated FEFO batch list (adds p_offset + fn_fefo_count)
DROP FUNCTION IF EXISTS fn_fefo_list(int, int, int);
DROP FUNCTION IF EXISTS fn_fefo_list(int, int, int, int);
CREATE FUNCTION fn_fefo_list(p_product_id int DEFAULT NULL, p_within_days int DEFAULT NULL, p_limit int DEFAULT 50, p_offset int DEFAULT 0)
RETURNS TABLE(batch_id int, product_id int, product_name text, qty_on_hand int, expiry_date date,
              days_left int, risk_score int, risk_level text, status text)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = expiryguard, public AS $$
  SELECT b.batch_id, b.product_id, p.product_name::text, b.qty_on_hand, b.expiry_date,
         (b.expiry_date - current_date)::int, b.risk_score, b.risk_level::text, b.status::text
  FROM stock_batches b JOIN products p ON p.product_id = b.product_id
  WHERE b.qty_on_hand > 0 AND b.status <> 'DEPLETED'
    AND (p_product_id IS NULL OR b.product_id = p_product_id)
    AND (p_within_days IS NULL OR b.expiry_date <= current_date + p_within_days)
  ORDER BY b.expiry_date, b.batch_id LIMIT p_limit OFFSET p_offset $$;

CREATE OR REPLACE FUNCTION fn_fefo_count(p_product_id int DEFAULT NULL, p_within_days int DEFAULT NULL)
RETURNS bigint
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = expiryguard, public AS $$
  SELECT count(*)
  FROM stock_batches b
  WHERE b.qty_on_hand > 0 AND b.status <> 'DEPLETED'
    AND (p_product_id IS NULL OR b.product_id = p_product_id)
    AND (p_within_days IS NULL OR b.expiry_date <= current_date + p_within_days) $$;

REVOKE ALL ON ROUTINE fn_fefo_list, fn_fefo_count FROM PUBLIC;
GRANT EXECUTE ON ROUTINE fn_fefo_list, fn_fefo_count TO eg_viewer;

UPDATE access_sections
SET routines = ARRAY['fn_fefo_list', 'fn_fefo_count', 'fn_search_products', 'fn_product_options']
WHERE section = 'batches';

SELECT _sync_manager_grants();
