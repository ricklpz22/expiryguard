-- Upgrade for databases loaded BEFORE the product filters were added (safe to run more than once).
-- Run as superuser, after 11_permissions.sql. Adds the risk-level filter to fn_search_products.
SET ROLE eg_dbo;
SET search_path = expiryguard, public;

DROP FUNCTION IF EXISTS fn_search_products(text, int);
DROP FUNCTION IF EXISTS fn_search_products(text, int, text);

CREATE FUNCTION fn_search_products(p_term text DEFAULT NULL, p_category_id int DEFAULT NULL, p_risk text DEFAULT NULL)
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
    LEFT JOIN stock_batches b ON b.product_id = p.product_id
    WHERE p.is_active AND (p_term IS NULL OR p.product_name ILIKE '%'||p_term||'%' OR p.sku ILIKE p_term||'%')
      AND (p_category_id IS NULL OR p.category_id = p_category_id)
    GROUP BY p.product_id, c.category_name) x
  WHERE p_risk IS NULL OR x.highest_risk = upper(p_risk)
  ORDER BY x.product_name $$;

REVOKE ALL ON ROUTINE fn_search_products FROM PUBLIC;
GRANT EXECUTE ON ROUTINE fn_search_products TO eg_viewer;
SELECT _sync_manager_grants();      -- restore any manager access that depended on this function
