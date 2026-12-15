-- Run as superuser (postgres) while connected to database expiryguard_db
CREATE ROLE eg_dbo NOLOGIN;                    -- owns all objects (no login = safer)
CREATE SCHEMA expiryguard AUTHORIZATION eg_dbo;
SET ROLE eg_dbo;
SET search_path = expiryguard, public;

CREATE TABLE app_users (
  user_id serial PRIMARY KEY,
  username varchar(50) UNIQUE NOT NULL,
  full_name varchar(100) NOT NULL,
  role varchar(10) NOT NULL CHECK (role IN ('OWNER','STAFF')),
  is_active boolean NOT NULL DEFAULT true);

CREATE TABLE categories (
  category_id serial PRIMARY KEY,
  category_name varchar(50) UNIQUE NOT NULL,
  shelf_life_days int NOT NULL CHECK (shelf_life_days > 0));

CREATE TABLE products (
  product_id serial PRIMARY KEY,
  sku varchar(20) UNIQUE NOT NULL,
  product_name varchar(100) NOT NULL,
  category_id int NOT NULL REFERENCES categories,
  unit_cost numeric(10,2) NOT NULL CHECK (unit_cost >= 0),
  unit_price numeric(10,2) NOT NULL CHECK (unit_price >= 0),
  reorder_level int NOT NULL DEFAULT 10,
  is_active boolean NOT NULL DEFAULT true,
  created_at timestamptz NOT NULL DEFAULT now());

CREATE TABLE stock_batches (
  batch_id serial PRIMARY KEY,
  product_id int NOT NULL REFERENCES products,
  qty_received int NOT NULL CHECK (qty_received > 0),
  qty_on_hand int NOT NULL CHECK (qty_on_hand >= 0),
  received_date date NOT NULL,
  expiry_date date NOT NULL,
  risk_score int NOT NULL DEFAULT 0,
  risk_level varchar(10) NOT NULL DEFAULT 'LOW' CHECK (risk_level IN ('LOW','MODERATE','HIGH')),
  status varchar(10) NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','DEPLETED','EXPIRED')),
  CHECK (expiry_date > received_date));

-- Transactional table (1,000,000+ rows). SOLD = shelf stock-out recorded by staff (no POS in scope)
CREATE TABLE inventory_transactions (
  txn_id bigserial PRIMARY KEY,
  batch_id int NOT NULL REFERENCES stock_batches ON DELETE CASCADE,
  product_id int NOT NULL REFERENCES products,
  txn_type varchar(10) NOT NULL CHECK (txn_type IN ('STOCK_IN','SOLD','MARKDOWN','DISPOSAL')),
  quantity int NOT NULL CHECK (quantity > 0),
  txn_date timestamptz NOT NULL DEFAULT now(),
  performed_by int REFERENCES app_users);

CREATE TABLE expiry_alerts (
  alert_id serial PRIMARY KEY,
  batch_id int NOT NULL REFERENCES stock_batches ON DELETE CASCADE,
  alert_type varchar(12) NOT NULL CHECK (alert_type IN ('HIGH_RISK','EXPIRED')),
  message text NOT NULL,
  created_at timestamptz NOT NULL DEFAULT now(),
  acknowledged boolean NOT NULL DEFAULT false,
  acknowledged_by int REFERENCES app_users,
  UNIQUE (batch_id, alert_type));

CREATE TABLE audit_log (
  audit_id bigserial PRIMARY KEY,
  table_name text, operation text, record_id text,
  old_data jsonb, new_data jsonb,
  changed_by text, changed_at timestamptz NOT NULL DEFAULT now());
