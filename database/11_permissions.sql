-- Manager account + owner-controlled access. Run after 10_transactions.sql, as superuser.
CREATE ROLE eg_manager NOLOGIN;                                     -- starts with NO access
CREATE ROLE app_manager LOGIN PASSWORD 'Manager#2026' IN ROLE eg_manager;

SET ROLE eg_dbo;
SET search_path = expiryguard, public;

ALTER TABLE app_users DROP CONSTRAINT app_users_role_check,
  ADD CONSTRAINT app_users_role_check CHECK (role IN ('OWNER','STAFF','MANAGER'));
INSERT INTO app_users(username, full_name, role) VALUES ('manager01', 'Store Manager', 'MANAGER');

-- Sections the owner can open to the manager, and the database routines each one unlocks
CREATE TABLE access_sections (
  section varchar(20) PRIMARY KEY, ord int NOT NULL, description text NOT NULL, routines text[] NOT NULL);
INSERT INTO access_sections VALUES
  ('dashboard',    1, 'Risk summary cards and open alerts',            ARRAY['fn_dashboard_summary','fn_alerts']),
  ('products',     2, 'Product list, categories and stock levels',      ARRAY['fn_search_products','fn_categories']),
  ('batches',      3, 'Batch list sorted by nearest expiry (FEFO)',      ARRAY['fn_fefo_list','fn_search_products']),
  ('transactions', 4, 'Full transaction history (1,000,000+ records)',   ARRAY['fn_transactions','fn_transaction_count','fn_search_products']),
  ('reports',      5, 'Waste report and most-at-risk products',         ARRAY['fn_waste_report','fn_frequently_at_risk']);

CREATE TABLE manager_access (                                       -- current grants
  section varchar(20) PRIMARY KEY REFERENCES access_sections,
  granted_by int NOT NULL REFERENCES app_users,
  granted_at timestamptz NOT NULL DEFAULT now());

CREATE TABLE access_audit (                                         -- permanent history (written by trigger)
  log_id bigserial PRIMARY KEY,
  action varchar(6) NOT NULL CHECK (action IN ('GRANT','REVOKE')),
  section varchar(20) NOT NULL,
  manager_id int REFERENCES app_users,
  owner_id int REFERENCES app_users,
  logged_at timestamptz NOT NULL DEFAULT now());

CREATE FUNCTION trg_fn_access_audit() RETURNS trigger LANGUAGE plpgsql SET search_path = expiryguard, public AS $$
BEGIN
  INSERT INTO access_audit(action, section, manager_id, owner_id)
  VALUES (CASE TG_OP WHEN 'INSERT' THEN 'GRANT' ELSE 'REVOKE' END,
          CASE WHEN TG_OP = 'INSERT' THEN NEW.section ELSE OLD.section END,
          (SELECT user_id FROM app_users WHERE role = 'MANAGER' AND is_active ORDER BY user_id LIMIT 1),
          NULLIF(current_setting('expiryguard.user_id', true), '')::int);
  RETURN NULL;
END $$;
CREATE TRIGGER trg_access_audit AFTER INSERT OR DELETE ON manager_access
  FOR EACH ROW EXECUTE FUNCTION trg_fn_access_audit();

-- Rebuilds the manager's real PostgreSQL privileges from manager_access (shared routines stay granted)
CREATE FUNCTION _sync_manager_grants() RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = expiryguard, public AS $$
DECLARE r text;
BEGIN
  FOR r IN SELECT DISTINCT unnest(routines) FROM access_sections LOOP
    EXECUTE format('REVOKE EXECUTE ON ROUTINE expiryguard.%I FROM eg_manager', r);
  END LOOP;
  FOR r IN SELECT DISTINCT unnest(s.routines) FROM access_sections s JOIN manager_access m ON m.section = s.section LOOP
    EXECUTE format('GRANT EXECUTE ON ROUTINE expiryguard.%I TO eg_manager', r);
  END LOOP;
END $$;

CREATE PROCEDURE sp_grant_access(p_section varchar, p_owner_id int)
LANGUAGE plpgsql SECURITY DEFINER SET search_path = expiryguard, public AS $$
BEGIN
  PERFORM _check_user(p_owner_id, ARRAY['OWNER']);
  IF NOT EXISTS (SELECT 1 FROM access_sections WHERE section = p_section) THEN
    RAISE EXCEPTION 'Unknown section "%"', p_section USING ERRCODE = '22023'; END IF;
  INSERT INTO manager_access(section, granted_by) VALUES (p_section, p_owner_id);
  PERFORM _sync_manager_grants();
EXCEPTION
  WHEN unique_violation THEN RAISE EXCEPTION 'Access to "%" is already granted', p_section USING ERRCODE = '23505';
END $$;

CREATE PROCEDURE sp_revoke_access(p_section varchar, p_owner_id int)
LANGUAGE plpgsql SECURITY DEFINER SET search_path = expiryguard, public AS $$
BEGIN
  PERFORM _check_user(p_owner_id, ARRAY['OWNER']);
  DELETE FROM manager_access WHERE section = p_section;
  IF NOT FOUND THEN RAISE EXCEPTION 'Access to "%" is not currently granted', p_section USING ERRCODE = 'P0002'; END IF;
  PERFORM _sync_manager_grants();
END $$;

CREATE FUNCTION fn_my_sections() RETURNS TABLE(section text)      -- what the manager can open
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = expiryguard, public AS $$
  SELECT m.section::text FROM manager_access m JOIN access_sections s ON s.section = m.section ORDER BY s.ord $$;

CREATE FUNCTION fn_manager_permissions()
RETURNS TABLE(section text, description text, is_granted boolean, granted_at timestamptz, granted_by text)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = expiryguard, public AS $$
  SELECT s.section::text, s.description, m.section IS NOT NULL, m.granted_at, u.username::text
  FROM access_sections s LEFT JOIN manager_access m ON m.section = s.section
  LEFT JOIN app_users u ON u.user_id = m.granted_by ORDER BY s.ord $$;

CREATE FUNCTION fn_access_audit(p_limit int DEFAULT 100)
RETURNS TABLE(log_id bigint, logged_at timestamptz, action text, section text, manager text, owner text)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = expiryguard, public AS $$
  SELECT a.log_id, a.logged_at, a.action::text, a.section::text, m.username::text, o.username::text
  FROM access_audit a LEFT JOIN app_users m ON m.user_id = a.manager_id LEFT JOIN app_users o ON o.user_id = a.owner_id
  ORDER BY a.log_id DESC LIMIT p_limit $$;

REVOKE ALL ON ROUTINE _sync_manager_grants, sp_grant_access, sp_revoke_access, fn_my_sections,
  fn_manager_permissions, fn_access_audit FROM PUBLIC;
GRANT EXECUTE ON ROUTINE sp_grant_access, sp_revoke_access, fn_manager_permissions, fn_access_audit TO eg_admin;
GRANT EXECUTE ON ROUTINE fn_my_sections TO eg_manager;
GRANT USAGE ON SCHEMA expiryguard TO eg_manager;
