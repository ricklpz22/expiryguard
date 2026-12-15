-- Demo script. Run as superuser; SET ROLE shows each role's limits.
SELECT count(*) AS total_transactions FROM expiryguard.inventory_transactions;       -- >= 1,000,000
SET ROLE app_staff;
SELECT * FROM expiryguard.products;                                  -- ERROR: permission denied (no direct table access)
CALL expiryguard.sp_delete_product(1, 2);                            -- ERROR: permission denied (staff cannot delete)
SELECT * FROM expiryguard.fn_dashboard_summary();
CALL expiryguard.sp_receive_batch(1, 120, current_date + 2, 2, NULL); -- new batch, 2 days to expiry -> HIGH + alert (trigger)
SELECT * FROM expiryguard.fn_fefo_list(1, 3, 5);   -- the new batch appears, HIGH risk
RESET ROLE;
-- Trigger demos (use a batch id from the FEFO list above)
CALL expiryguard.sp_record_stock_out(20001, 'SOLD', 5, 2);           -- stock drops automatically
CALL expiryguard.sp_record_stock_out(20001, 'SOLD', 99999, 2);       -- ERROR: insufficient stock (validation trigger)
SELECT * FROM expiryguard.fn_alerts(true, 5);
SET ROLE app_owner;
CALL expiryguard.sp_add_product('SKU-TEST','Test Item',1,10,15,20,1,NULL);     -- owner-only; returns new id (91)
CALL expiryguard.sp_update_product(91, 'Test Item (renamed)', 1, 10, 18, 20, true, 1);
SELECT * FROM expiryguard.fn_audit_trail(3);                         -- audit trigger evidence
SELECT * FROM expiryguard.fn_waste_report(current_date-30, current_date) LIMIT 5;
RESET ROLE;

-- Manager access demo (needs 11_permissions.sql)
SET ROLE app_manager;
SELECT * FROM expiryguard.fn_dashboard_summary();                   -- ERROR: permission denied (no access yet)
RESET ROLE;
CALL expiryguard.sp_grant_access('dashboard', 1);                   -- owner grants the Dashboard section
SET ROLE app_manager;
SELECT * FROM expiryguard.fn_dashboard_summary();                   -- now works
RESET ROLE;
SELECT * FROM expiryguard.fn_access_audit(5);                       -- audit trail (written by trigger)
CALL expiryguard.sp_revoke_access('dashboard', 1);
