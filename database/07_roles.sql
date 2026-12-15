-- Run as superuser. Principle of least privilege: NO direct table access; only EXECUTE on routines.
CREATE ROLE eg_viewer NOLOGIN;  CREATE ROLE eg_staff NOLOGIN;  CREATE ROLE eg_admin NOLOGIN;
GRANT eg_viewer TO eg_staff;    GRANT eg_staff TO eg_admin;          -- layered permissions
CREATE ROLE app_viewer LOGIN PASSWORD 'Viewer#2026' IN ROLE eg_viewer;
CREATE ROLE app_staff  LOGIN PASSWORD 'Staff#2026'  IN ROLE eg_staff;
CREATE ROLE app_owner  LOGIN PASSWORD 'Owner#2026'  IN ROLE eg_admin;

REVOKE ALL ON ALL TABLES    IN SCHEMA expiryguard FROM PUBLIC, eg_viewer, eg_staff, eg_admin;
REVOKE ALL ON ALL SEQUENCES IN SCHEMA expiryguard FROM PUBLIC, eg_viewer, eg_staff, eg_admin;
REVOKE ALL ON ALL ROUTINES  IN SCHEMA expiryguard FROM PUBLIC;       -- functions default to PUBLIC execute!
GRANT USAGE ON SCHEMA expiryguard TO eg_viewer, eg_staff, eg_admin;

GRANT EXECUTE ON ROUTINE expiryguard.fn_dashboard_summary, expiryguard.fn_fefo_list, expiryguard.fn_fefo_count,
  expiryguard.fn_alerts, expiryguard.fn_search_products, expiryguard.fn_frequently_at_risk,
  expiryguard.fn_waste_report TO eg_viewer;
GRANT EXECUTE ON ROUTINE expiryguard.sp_receive_batch, expiryguard.sp_record_stock_out,
  expiryguard.sp_acknowledge_alert TO eg_staff;
GRANT EXECUTE ON ROUTINE expiryguard.sp_add_product, expiryguard.sp_update_product, expiryguard.sp_delete_product,
  expiryguard.sp_update_batch_expiry, expiryguard.sp_delete_batch, expiryguard.sp_refresh_risk,
  expiryguard.fn_audit_trail TO eg_admin;
