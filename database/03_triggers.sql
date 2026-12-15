SET ROLE eg_dbo;
SET search_path = expiryguard, public;

-- T1 (BEFORE INSERT) validation: batch exists, enough stock, no selling expired goods
CREATE FUNCTION trg_fn_validate_txn() RETURNS trigger LANGUAGE plpgsql SET search_path = expiryguard, public AS $$
DECLARE b stock_batches%ROWTYPE;
BEGIN
  SELECT * INTO b FROM stock_batches WHERE batch_id = NEW.batch_id FOR UPDATE;
  IF NOT FOUND THEN RAISE EXCEPTION 'Batch % does not exist', NEW.batch_id; END IF;
  NEW.product_id := b.product_id;
  IF NEW.txn_type IN ('SOLD','MARKDOWN') AND b.expiry_date < current_date THEN
    RAISE EXCEPTION 'Batch % expired on %. It cannot be sold; record a DISPOSAL.', b.batch_id, b.expiry_date;
  END IF;
  IF NEW.txn_type <> 'STOCK_IN' AND NEW.quantity > b.qty_on_hand THEN
    RAISE EXCEPTION 'Insufficient stock in batch % (on hand %, requested %)', b.batch_id, b.qty_on_hand, NEW.quantity;
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER trg_validate_txn BEFORE INSERT ON inventory_transactions
  FOR EACH ROW EXECUTE FUNCTION trg_fn_validate_txn();

-- T2 (AFTER INSERT) automatic inventory adjustment + risk recalculation
CREATE FUNCTION trg_fn_apply_txn() RETURNS trigger LANGUAGE plpgsql SET search_path = expiryguard, public AS $$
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
CREATE TRIGGER trg_apply_txn AFTER INSERT ON inventory_transactions
  FOR EACH ROW EXECUTE FUNCTION trg_fn_apply_txn();

-- T3 generic audit logging (who = app user id set by procedures, else DB user)
CREATE FUNCTION trg_fn_audit() RETURNS trigger LANGUAGE plpgsql SET search_path = expiryguard, public AS $$
DECLARE v_user text := COALESCE(NULLIF(current_setting('expiryguard.user_id', true),''), session_user);
        v_id text;
BEGIN
  v_id := CASE WHEN TG_OP = 'DELETE' THEN to_jsonb(OLD)->>TG_ARGV[0] ELSE to_jsonb(NEW)->>TG_ARGV[0] END;
  INSERT INTO audit_log(table_name, operation, record_id, old_data, new_data, changed_by)
  VALUES (TG_TABLE_NAME, TG_OP, v_id,
          CASE WHEN TG_OP <> 'INSERT' THEN to_jsonb(OLD) END,
          CASE WHEN TG_OP <> 'DELETE' THEN to_jsonb(NEW) END, v_user);
  RETURN NULL;
END $$;
CREATE TRIGGER trg_audit_products AFTER INSERT OR UPDATE OR DELETE ON products
  FOR EACH ROW EXECUTE FUNCTION trg_fn_audit('product_id');
CREATE TRIGGER trg_audit_batches AFTER INSERT OR DELETE OR UPDATE OF expiry_date ON stock_batches
  FOR EACH ROW EXECUTE FUNCTION trg_fn_audit('batch_id');

-- T4 automated expiry alerts when a batch turns HIGH risk or EXPIRED
CREATE FUNCTION trg_fn_batch_alert() RETURNS trigger LANGUAGE plpgsql SET search_path = expiryguard, public AS $$
DECLARE v_name text;
BEGIN
  SELECT product_name INTO v_name FROM products WHERE product_id = NEW.product_id;
  INSERT INTO expiry_alerts(batch_id, alert_type, message)
  VALUES (NEW.batch_id, CASE WHEN NEW.status='EXPIRED' THEN 'EXPIRED' ELSE 'HIGH_RISK' END,
          format('%s (batch #%s): %s units, expires %s, risk score %s',
                 v_name, NEW.batch_id, NEW.qty_on_hand, NEW.expiry_date, NEW.risk_score))
  ON CONFLICT (batch_id, alert_type) DO NOTHING;
  RETURN NULL;
END $$;
CREATE TRIGGER trg_batch_alert AFTER INSERT OR UPDATE OF risk_level, status ON stock_batches
  FOR EACH ROW WHEN (NEW.qty_on_hand > 0 AND (NEW.risk_level = 'HIGH' OR NEW.status = 'EXPIRED'))
  EXECUTE FUNCTION trg_fn_batch_alert();
