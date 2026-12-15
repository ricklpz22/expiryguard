-- Functions for the Transactions tab. Run after 07_roles.sql, as superuser.
SET ROLE eg_dbo;
SET search_path = expiryguard, public;

CREATE FUNCTION fn_transactions(p_product_id int DEFAULT NULL, p_txn_type text DEFAULT NULL,
                                p_limit int DEFAULT 25, p_offset int DEFAULT 0)
RETURNS TABLE(txn_id bigint, txn_date timestamptz, product_name text, batch_id int,
              txn_type text, quantity int, performed_by text)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = expiryguard, public AS $$
  SELECT t.txn_id, t.txn_date, p.product_name::text, t.batch_id, t.txn_type::text, t.quantity, u.username::text
  FROM inventory_transactions t
  JOIN products p ON p.product_id = t.product_id
  LEFT JOIN app_users u ON u.user_id = t.performed_by
  WHERE (p_product_id IS NULL OR t.product_id = p_product_id) AND (p_txn_type IS NULL OR t.txn_type = p_txn_type)
  ORDER BY t.txn_date DESC, t.txn_id DESC LIMIT p_limit OFFSET p_offset $$;

CREATE FUNCTION fn_transaction_count(p_product_id int DEFAULT NULL, p_txn_type text DEFAULT NULL)
RETURNS bigint LANGUAGE sql STABLE SECURITY DEFINER SET search_path = expiryguard, public AS $$
  SELECT count(*) FROM inventory_transactions t
  WHERE (p_product_id IS NULL OR t.product_id = p_product_id) AND (p_txn_type IS NULL OR t.txn_type = p_txn_type) $$;

REVOKE ALL ON ROUTINE fn_transactions, fn_transaction_count FROM PUBLIC;
GRANT EXECUTE ON ROUTINE fn_transactions, fn_transaction_count TO eg_viewer;   -- staff and admin inherit
