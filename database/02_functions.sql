SET ROLE eg_dbo;
SET search_path = expiryguard, public;

-- Internal: validates the acting user + role, tags the session for audit logging
CREATE FUNCTION _check_user(p_user_id int, p_roles text[]) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = expiryguard, public AS $$
DECLARE v app_users%ROWTYPE;
BEGIN
  SELECT * INTO v FROM app_users WHERE user_id = p_user_id AND is_active;
  IF NOT FOUND THEN RAISE EXCEPTION 'Unknown or inactive user %', p_user_id USING ERRCODE='28000'; END IF;
  IF NOT (v.role = ANY(p_roles)) THEN RAISE EXCEPTION 'Role % is not allowed to do this', v.role USING ERRCODE='42501'; END IF;
  PERFORM set_config('expiryguard.user_id', p_user_id::text, true);
END $$;

-- Average units moved per day for a product, last 14 days
CREATE FUNCTION fn_daily_rate(p_product_id int) RETURNS numeric
LANGUAGE sql STABLE SET search_path = expiryguard, public AS $$
  SELECT COALESCE(SUM(quantity),0)::numeric / 14 FROM inventory_transactions
  WHERE product_id = p_product_id AND txn_type IN ('SOLD','MARKDOWN') AND txn_date >= now() - interval '14 days' $$;

-- Days of cover = total on-hand / daily rate (9999 when the product is not moving)
CREATE FUNCTION fn_cover_days(p_product_id int) RETURNS numeric
LANGUAGE sql STABLE SET search_path = expiryguard, public AS $$
  SELECT COALESCE((SELECT SUM(qty_on_hand) FROM stock_batches WHERE product_id = p_product_id AND qty_on_hand > 0)::numeric
         / NULLIF(fn_daily_rate(p_product_id),0), 9999) $$;

-- RISK SCORING: time pressure (max 60) + slow-sales pressure (max 40). >=60 HIGH, >=35 MODERATE
CREATE FUNCTION fn_calc_risk(p_expiry date, p_cover_days numeric)
RETURNS TABLE(risk_score int, risk_level text)
LANGUAGE plpgsql STABLE SET search_path = expiryguard, public AS $$
DECLARE d int := p_expiry - current_date; t int; w int; sp numeric := 0; s int;
BEGIN
  IF d <= 0 THEN RETURN QUERY SELECT 100, 'HIGH'::text; RETURN; END IF;
  t := CASE WHEN d<=3 THEN 60 WHEN d<=7 THEN 45 WHEN d<=14 THEN 30 WHEN d<=30 THEN 15 ELSE 0 END;
  w := CASE WHEN d<=60 THEN 40 WHEN d<=120 THEN 20 ELSE 0 END;
  IF p_cover_days > d THEN sp := w * (1 - d / p_cover_days); END IF;
  s := LEAST(100, t + round(sp)::int);
  RETURN QUERY SELECT s, (CASE WHEN s>=60 THEN 'HIGH' WHEN s>=35 THEN 'MODERATE' ELSE 'LOW' END)::text;
END $$;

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
    LEFT JOIN stock_batches b ON b.product_id = p.product_id AND b.qty_on_hand > 0
    WHERE p.is_active AND (p_term IS NULL OR p.product_name ILIKE '%'||p_term||'%' OR p.sku ILIKE p_term||'%')
      AND (p_category_id IS NULL OR p.category_id = p_category_id)
    GROUP BY p.product_id, c.category_name) x
  WHERE p_risk IS NULL OR x.highest_risk = upper(p_risk)
  ORDER BY x.product_name $$;

-- FEFO list: nearest-expiry first. Optional product filter / "expiring within N days"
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

CREATE FUNCTION fn_fefo_count(p_product_id int DEFAULT NULL, p_within_days int DEFAULT NULL)
RETURNS bigint
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = expiryguard, public AS $$
  SELECT count(*)
  FROM stock_batches b
  WHERE b.qty_on_hand > 0 AND b.status <> 'DEPLETED'
    AND (p_product_id IS NULL OR b.product_id = p_product_id)
    AND (p_within_days IS NULL OR b.expiry_date <= current_date + p_within_days) $$;

CREATE FUNCTION fn_dashboard_summary()
RETURNS TABLE(total_products bigint, active_batches bigint, high_risk bigint, moderate_risk bigint,
              low_risk bigint, expired_on_shelf bigint, value_at_risk numeric, open_alerts bigint)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = expiryguard, public AS $$
  SELECT (SELECT count(*) FROM products WHERE is_active),
         count(*),
         count(*) FILTER (WHERE b.risk_level='HIGH'), count(*) FILTER (WHERE b.risk_level='MODERATE'),
         count(*) FILTER (WHERE b.risk_level='LOW'),  count(*) FILTER (WHERE b.status='EXPIRED'),
         COALESCE(SUM(b.qty_on_hand * p.unit_cost) FILTER (WHERE b.risk_level='HIGH'),0),
         (SELECT count(*) FROM expiry_alerts WHERE NOT acknowledged)
  FROM stock_batches b JOIN products p ON p.product_id = b.product_id WHERE b.qty_on_hand > 0 $$;

CREATE FUNCTION fn_alerts(p_only_open boolean DEFAULT true, p_limit int DEFAULT 100)
RETURNS TABLE(alert_id int, alert_type text, message text, created_at timestamptz, acknowledged boolean)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = expiryguard, public AS $$
  SELECT a.alert_id, a.alert_type::text, a.message, a.created_at, a.acknowledged FROM expiry_alerts a
  WHERE (NOT p_only_open OR NOT a.acknowledged)
  ORDER BY (a.alert_type = 'EXPIRED') DESC, a.alert_id LIMIT p_limit $$;

-- Waste report from the 1M-row log (uses txn_date index)
CREATE FUNCTION fn_waste_report(p_from date, p_to date)
RETURNS TABLE(category_name text, product_name text, units_disposed bigint, loss_value numeric,
              units_moved bigint, waste_rate_pct numeric)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = expiryguard, public AS $$
  SELECT c.category_name::text, p.product_name::text,
         COALESCE(SUM(t.quantity) FILTER (WHERE t.txn_type='DISPOSAL'),0)::bigint,
         COALESCE(SUM(t.quantity * p.unit_cost) FILTER (WHERE t.txn_type='DISPOSAL'),0),
         COALESCE(SUM(t.quantity) FILTER (WHERE t.txn_type IN ('SOLD','MARKDOWN')),0)::bigint,
         COALESCE(ROUND(100.0 * SUM(t.quantity) FILTER (WHERE t.txn_type='DISPOSAL') / NULLIF(SUM(t.quantity),0), 2), 0)
  FROM inventory_transactions t
  JOIN products p ON p.product_id = t.product_id JOIN categories c ON c.category_id = p.category_id
  WHERE t.txn_type <> 'STOCK_IN' AND t.txn_date >= p_from AND t.txn_date < p_to + 1
  GROUP BY c.category_name, p.product_id ORDER BY 4 DESC $$;

-- Products that repeatedly reach high risk -> reconsider ordering/stocking
CREATE FUNCTION fn_frequently_at_risk(p_limit int DEFAULT 10)
RETURNS TABLE(product_id int, product_name text, alert_count bigint)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = expiryguard, public AS $$
  SELECT p.product_id, p.product_name::text, COUNT(*)::bigint
  FROM expiry_alerts a JOIN stock_batches b ON b.batch_id = a.batch_id JOIN products p ON p.product_id = b.product_id
  GROUP BY p.product_id ORDER BY 3 DESC LIMIT p_limit $$;

CREATE FUNCTION fn_audit_trail(p_limit int DEFAULT 50)
RETURNS TABLE(audit_id bigint, table_name text, operation text, record_id text, changed_by text,
              changed_at timestamptz, new_data jsonb)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = expiryguard, public AS $$
  SELECT a.audit_id, a.table_name, a.operation, a.record_id, a.changed_by, a.changed_at, a.new_data
  FROM audit_log a ORDER BY a.audit_id DESC LIMIT p_limit $$;
