SET ROLE eg_dbo;
SET search_path = expiryguard, public;

CREATE PROCEDURE sp_add_product(p_sku varchar, p_name varchar, p_category_id int, p_cost numeric,
    p_price numeric, p_reorder int, p_user_id int, INOUT p_product_id int DEFAULT NULL)
LANGUAGE plpgsql SECURITY DEFINER SET search_path = expiryguard, public AS $$
BEGIN
  PERFORM _check_user(p_user_id, ARRAY['OWNER']);
  IF btrim(coalesce(p_sku,'')) = '' OR btrim(coalesce(p_name,'')) = '' THEN
    RAISE EXCEPTION 'SKU and product name are required' USING ERRCODE='22023'; END IF;
  IF p_cost IS NULL OR p_price IS NULL OR p_cost < 0 OR p_price < p_cost THEN
    RAISE EXCEPTION 'Price must be >= cost and both non-negative' USING ERRCODE='22023'; END IF;
  INSERT INTO products(sku, product_name, category_id, unit_cost, unit_price, reorder_level)
  VALUES (btrim(p_sku), btrim(p_name), p_category_id, p_cost, p_price, COALESCE(p_reorder,10))
  RETURNING product_id INTO p_product_id;
EXCEPTION
  WHEN unique_violation THEN RAISE EXCEPTION 'SKU "%" already exists', p_sku USING ERRCODE='23505';
  WHEN foreign_key_violation THEN RAISE EXCEPTION 'Category % does not exist', p_category_id USING ERRCODE='23503';
END $$;

CREATE PROCEDURE sp_update_product(p_product_id int, p_name varchar, p_category_id int, p_cost numeric,
    p_price numeric, p_reorder int, p_is_active boolean, p_user_id int)
LANGUAGE plpgsql SECURITY DEFINER SET search_path = expiryguard, public AS $$
BEGIN
  PERFORM _check_user(p_user_id, ARRAY['OWNER']);
  IF p_cost < 0 OR p_price < p_cost THEN RAISE EXCEPTION 'Price must be >= cost and both non-negative' USING ERRCODE='22023'; END IF;
  UPDATE products SET product_name = btrim(p_name), category_id = p_category_id, unit_cost = p_cost,
         unit_price = p_price, reorder_level = p_reorder, is_active = p_is_active
  WHERE product_id = p_product_id;
  IF NOT FOUND THEN RAISE EXCEPTION 'Product % not found', p_product_id USING ERRCODE='P0002'; END IF;
EXCEPTION
  WHEN foreign_key_violation THEN RAISE EXCEPTION 'Category % does not exist', p_category_id USING ERRCODE='23503';
END $$;

CREATE PROCEDURE sp_delete_product(p_product_id int, p_user_id int)
LANGUAGE plpgsql SECURITY DEFINER SET search_path = expiryguard, public AS $$
BEGIN
  PERFORM _check_user(p_user_id, ARRAY['OWNER']);
  IF EXISTS (SELECT 1 FROM stock_batches WHERE product_id = p_product_id) THEN
    RAISE EXCEPTION 'Product % has stock history; deactivate it instead of deleting', p_product_id USING ERRCODE='23503'; END IF;
  DELETE FROM products WHERE product_id = p_product_id;
  IF NOT FOUND THEN RAISE EXCEPTION 'Product % not found', p_product_id USING ERRCODE='P0002'; END IF;
END $$;

-- Receive a new batch of stock (creates batch + STOCK_IN log, scores risk immediately)
CREATE PROCEDURE sp_receive_batch(p_product_id int, p_qty int, p_expiry date, p_user_id int, INOUT p_batch_id int DEFAULT NULL)
LANGUAGE plpgsql SECURITY DEFINER SET search_path = expiryguard, public AS $$
DECLARE r record;
BEGIN
  PERFORM _check_user(p_user_id, ARRAY['OWNER','STAFF']);
  IF p_qty IS NULL OR p_qty <= 0 THEN RAISE EXCEPTION 'Quantity must be greater than zero' USING ERRCODE='22023'; END IF;
  IF p_expiry IS NULL OR p_expiry <= current_date THEN RAISE EXCEPTION 'Expiry date must be in the future' USING ERRCODE='22023'; END IF;
  IF NOT EXISTS (SELECT 1 FROM products WHERE product_id = p_product_id AND is_active) THEN
    RAISE EXCEPTION 'Product % not found or inactive', p_product_id USING ERRCODE='P0002'; END IF;
  INSERT INTO stock_batches(product_id, qty_received, qty_on_hand, received_date, expiry_date)
  VALUES (p_product_id, p_qty, p_qty, current_date, p_expiry) RETURNING batch_id INTO p_batch_id;
  INSERT INTO inventory_transactions(batch_id, product_id, txn_type, quantity, performed_by)
  VALUES (p_batch_id, p_product_id, 'STOCK_IN', p_qty, p_user_id);
  SELECT * INTO r FROM fn_calc_risk(p_expiry, fn_cover_days(p_product_id));
  UPDATE stock_batches SET risk_score = r.risk_score, risk_level = r.risk_level WHERE batch_id = p_batch_id;
END $$;

-- Record SOLD / MARKDOWN / DISPOSAL. Triggers validate and adjust stock.
CREATE PROCEDURE sp_record_stock_out(p_batch_id int, p_txn_type varchar, p_qty int, p_user_id int)
LANGUAGE plpgsql SECURITY DEFINER SET search_path = expiryguard, public AS $$
DECLARE v_product int;
BEGIN
  PERFORM _check_user(p_user_id, ARRAY['OWNER','STAFF']);
  IF p_txn_type NOT IN ('SOLD','MARKDOWN','DISPOSAL') THEN
    RAISE EXCEPTION 'Type must be SOLD, MARKDOWN or DISPOSAL' USING ERRCODE='22023'; END IF;
  IF p_qty IS NULL OR p_qty <= 0 THEN RAISE EXCEPTION 'Quantity must be greater than zero' USING ERRCODE='22023'; END IF;
  SELECT product_id INTO v_product FROM stock_batches WHERE batch_id = p_batch_id;
  IF NOT FOUND THEN RAISE EXCEPTION 'Batch % not found', p_batch_id USING ERRCODE='P0002'; END IF;
  INSERT INTO inventory_transactions(batch_id, product_id, txn_type, quantity, performed_by)
  VALUES (p_batch_id, v_product, p_txn_type, p_qty, p_user_id);
END $$;

CREATE PROCEDURE sp_update_batch_expiry(p_batch_id int, p_new_expiry date, p_user_id int)
LANGUAGE plpgsql SECURITY DEFINER SET search_path = expiryguard, public AS $$
DECLARE v stock_batches%ROWTYPE; r record;
BEGIN
  PERFORM _check_user(p_user_id, ARRAY['OWNER']);
  UPDATE stock_batches SET expiry_date = p_new_expiry WHERE batch_id = p_batch_id RETURNING * INTO v;
  IF NOT FOUND THEN RAISE EXCEPTION 'Batch % not found', p_batch_id USING ERRCODE='P0002'; END IF;
  SELECT * INTO r FROM fn_calc_risk(v.expiry_date, fn_cover_days(v.product_id));
  UPDATE stock_batches SET risk_score = r.risk_score, risk_level = r.risk_level,
         status = CASE WHEN qty_on_hand = 0 THEN 'DEPLETED' WHEN expiry_date < current_date THEN 'EXPIRED' ELSE 'ACTIVE' END
  WHERE batch_id = p_batch_id;
EXCEPTION
  WHEN check_violation THEN RAISE EXCEPTION 'Expiry date must be after the received date' USING ERRCODE='23514';
END $$;

CREATE PROCEDURE sp_delete_batch(p_batch_id int, p_user_id int)
LANGUAGE plpgsql SECURITY DEFINER SET search_path = expiryguard, public AS $$
BEGIN
  PERFORM _check_user(p_user_id, ARRAY['OWNER']);
  IF EXISTS (SELECT 1 FROM stock_batches WHERE batch_id = p_batch_id AND qty_on_hand <> qty_received) THEN
    RAISE EXCEPTION 'Batch % already has stock movements and cannot be deleted', p_batch_id USING ERRCODE='23503'; END IF;
  DELETE FROM stock_batches WHERE batch_id = p_batch_id;
  IF NOT FOUND THEN RAISE EXCEPTION 'Batch % not found', p_batch_id USING ERRCODE='P0002'; END IF;
END $$;

CREATE PROCEDURE sp_acknowledge_alert(p_alert_id int, p_user_id int)
LANGUAGE plpgsql SECURITY DEFINER SET search_path = expiryguard, public AS $$
BEGIN
  PERFORM _check_user(p_user_id, ARRAY['OWNER','STAFF']);
  UPDATE expiry_alerts SET acknowledged = true, acknowledged_by = p_user_id WHERE alert_id = p_alert_id;
  IF NOT FOUND THEN RAISE EXCEPTION 'Alert % not found', p_alert_id USING ERRCODE='P0002'; END IF;
END $$;

-- Recompute risk for every batch with stock (run daily: pg_cron, OS cron, or app scheduler)
CREATE PROCEDURE sp_refresh_risk()
LANGUAGE plpgsql SECURITY DEFINER SET search_path = expiryguard, public AS $$
DECLARE v_n int;
BEGIN
  WITH rates AS (
    SELECT product_id, SUM(quantity)::numeric / 14 AS rate FROM inventory_transactions
    WHERE txn_type IN ('SOLD','MARKDOWN') AND txn_date >= now() - interval '14 days' GROUP BY product_id),
  stock AS (SELECT product_id, SUM(qty_on_hand) AS oh FROM stock_batches WHERE qty_on_hand > 0 GROUP BY product_id),
  calc AS (
    SELECT b.batch_id, c.risk_score, c.risk_level,
           CASE WHEN b.expiry_date < current_date THEN 'EXPIRED' ELSE 'ACTIVE' END AS new_status
    FROM stock_batches b JOIN stock s ON s.product_id = b.product_id
    LEFT JOIN rates r ON r.product_id = b.product_id
    CROSS JOIN LATERAL fn_calc_risk(b.expiry_date, COALESCE(s.oh / NULLIF(r.rate,0), 9999)) c
    WHERE b.qty_on_hand > 0)
  UPDATE stock_batches b SET risk_score = calc.risk_score, risk_level = calc.risk_level, status = calc.new_status
  FROM calc WHERE b.batch_id = calc.batch_id
    AND (b.risk_score, b.risk_level, b.status) IS DISTINCT FROM (calc.risk_score, calc.risk_level, calc.new_status);
  GET DIAGNOSTICS v_n = ROW_COUNT;
  RAISE NOTICE 'Risk refreshed for % batches', v_n;
END $$;
