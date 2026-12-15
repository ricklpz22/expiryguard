-- Two small lookups used by the web app's edit form and category dropdown. Run after 07_roles.sql, as superuser.
SET ROLE eg_dbo;
SET search_path = expiryguard, public;

CREATE FUNCTION fn_categories() RETURNS TABLE(category_id int, category_name text)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = expiryguard, public AS $$
  SELECT c.category_id, c.category_name::text FROM categories c ORDER BY 2 $$;

CREATE FUNCTION fn_get_product(p_id int)
RETURNS TABLE(product_id int, sku text, product_name text, category_id int, unit_cost numeric, unit_price numeric,
              reorder_level int, is_active boolean)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = expiryguard, public AS $$
  SELECT p.product_id, p.sku::text, p.product_name::text, p.category_id, p.unit_cost, p.unit_price, p.reorder_level, p.is_active
  FROM products p WHERE p.product_id = p_id $$;

REVOKE ALL ON ROUTINE fn_categories, fn_get_product FROM PUBLIC;
GRANT EXECUTE ON ROUTINE fn_categories TO eg_viewer;
GRANT EXECUTE ON ROUTINE fn_get_product TO eg_admin;
