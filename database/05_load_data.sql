SET ROLE eg_dbo;
SET search_path = expiryguard, public;
SELECT setseed(0.42);
ALTER TABLE stock_batches DISABLE TRIGGER USER;          -- bulk load: skip row triggers
ALTER TABLE inventory_transactions DISABLE TRIGGER USER;

INSERT INTO app_users(username, full_name, role) VALUES
  ('owner01','Store Owner','OWNER'), ('staff01','Store Staff 1','STAFF'), ('staff02','Store Staff 2','STAFF');

INSERT INTO categories(category_name, shelf_life_days) VALUES
  ('Dairy',14),('Bakery',5),('Beverages',180),('Canned Goods',365),
  ('Snacks',120),('Frozen',90),('Condiments',240),('Instant Noodles',180);

-- 30 base items x 3 sizes = 90 products
INSERT INTO products(sku, product_name, category_id, unit_cost, unit_price, reorder_level)
SELECT 'SKU-' || lpad((row_number() OVER (ORDER BY v.n, s.label))::text, 4, '0'),
       v.n || ' ' || s.label, c.category_id,
       round(v.cost * s.mult, 2), round(v.cost * s.mult * 1.25, 2), 20
FROM (VALUES
 ('Fresh Milk','Dairy',45),('Yogurt Drink','Dairy',25),('Cheese Slices','Dairy',60),('Chocolate Milk','Dairy',30),
 ('Pandesal Pack','Bakery',20),('Ensaymada','Bakery',18),('Loaf Bread','Bakery',40),
 ('Cola','Beverages',20),('Orange Juice','Beverages',28),('Bottled Water','Beverages',10),('Iced Tea','Beverages',22),('Energy Drink','Beverages',30),
 ('Sardines','Canned Goods',22),('Corned Beef','Canned Goods',45),('Tuna Flakes','Canned Goods',35),('Luncheon Meat','Canned Goods',70),
 ('Potato Chips','Snacks',25),('Cracker Sandwich','Snacks',8),('Chocolate Bar','Snacks',30),('Corn Snack','Snacks',12),
 ('Hotdog','Frozen',80),('Chicken Nuggets','Frozen',120),('Ice Cream Cup','Frozen',35),
 ('Soy Sauce','Condiments',15),('Vinegar','Condiments',12),('Banana Ketchup','Condiments',25),('Cooking Oil','Condiments',40),
 ('Pancit Canton','Instant Noodles',14),('Cup Noodles','Instant Noodles',22),('Instant Mami','Instant Noodles',11)
) v(n, cat, cost)
JOIN categories c ON c.category_name = v.cat
CROSS JOIN (VALUES ('Small',1.0),('Regular',1.6),('Large',2.4)) s(label, mult);

-- 20,000 stock batches (expiry depends on category shelf life)
WITH pr AS (SELECT p.product_id, c.shelf_life_days, row_number() OVER (ORDER BY p.product_id) rn, count(*) OVER () cnt
            FROM products p JOIN categories c ON c.category_id = p.category_id),
     gen AS (SELECT g, 100 + floor(random()*200)::int AS qty, random() AS r1, random() AS r2 FROM generate_series(1,20000) g)
INSERT INTO stock_batches(product_id, qty_received, qty_on_hand, received_date, expiry_date)
SELECT pr.product_id, gen.qty, gen.qty,
       current_date - floor(gen.r1 * LEAST(60, pr.shelf_life_days))::int,
       current_date - floor(gen.r1 * LEAST(60, pr.shelf_life_days))::int + round(pr.shelf_life_days * (0.8 + gen.r2*0.4))::int
FROM gen JOIN pr ON pr.rn = 1 + (gen.g % pr.cnt);

INSERT INTO inventory_transactions(batch_id, product_id, txn_type, quantity, txn_date, performed_by)
SELECT batch_id, product_id, 'STOCK_IN', qty_received, received_date::timestamptz, 1 FROM stock_batches;

-- 1,000,000 stock-out transactions (50 per batch; max 2 units each, so never exceeds qty_received)
INSERT INTO inventory_transactions(batch_id, product_id, txn_type, quantity, txn_date, performed_by)
SELECT b.batch_id, b.product_id,
       CASE WHEN x.t < 0.90 THEN 'SOLD' WHEN x.t < 0.97 THEN 'MARKDOWN' ELSE 'DISPOSAL' END,
       1 + floor(x.q * 2)::int,
       b.received_date::timestamptz + x.d * (LEAST(now(), b.expiry_date::timestamptz) - b.received_date::timestamptz),
       2 + floor(x.u * 2)::int
FROM (SELECT g, random() t, random() q, random() d, random() u FROM generate_series(1,1000000) g) x
CROSS JOIN (SELECT min(batch_id) base, count(*) nb FROM stock_batches) m
JOIN stock_batches b ON b.batch_id = m.base + (x.g % m.nb);

UPDATE stock_batches b SET qty_on_hand = b.qty_received - s.used,
       status = CASE WHEN b.qty_received - s.used = 0 THEN 'DEPLETED' ELSE 'ACTIVE' END
FROM (SELECT batch_id, SUM(quantity) used FROM inventory_transactions WHERE txn_type <> 'STOCK_IN' GROUP BY batch_id) s
WHERE s.batch_id = b.batch_id;

ALTER TABLE stock_batches ENABLE TRIGGER USER;
ALTER TABLE inventory_transactions ENABLE TRIGGER USER;
CALL sp_refresh_risk();            -- scores batches; alert trigger fires for HIGH/EXPIRED
ANALYZE stock_batches; ANALYZE inventory_transactions; ANALYZE expiry_alerts;
SELECT (SELECT count(*) FROM inventory_transactions) AS transactions,
       (SELECT count(*) FROM stock_batches) AS batches, (SELECT count(*) FROM expiry_alerts) AS alerts;
