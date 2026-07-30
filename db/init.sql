-- ============================================================
-- order_db
-- ============================================================
CREATE DATABASE IF NOT EXISTS order_db;
USE order_db;

CREATE TABLE IF NOT EXISTS orders (
  id VARCHAR(64) PRIMARY KEY,
  customer VARCHAR(255) NOT NULL,
  items JSON NOT NULL,
  status ENUM('CREATED','CANCELLED') NOT NULL DEFAULT 'CREATED',
  created_at DATETIME NOT NULL,
  cancelled_at DATETIME NULL
);

CREATE TABLE IF NOT EXISTS idempotency_keys (
  idem_key VARCHAR(160) PRIMARY KEY,
  order_id VARCHAR(64) NOT NULL,
  action VARCHAR(16) NOT NULL,
  result JSON NOT NULL,
  created_at DATETIME NOT NULL,
  INDEX idx_order (order_id)
);

-- ============================================================
-- inventory_db
-- ============================================================
CREATE DATABASE IF NOT EXISTS inventory_db;
USE inventory_db;

CREATE TABLE IF NOT EXISTS stock (
  sku VARCHAR(64) PRIMARY KEY,
  available_qty INT NOT NULL,
  reserved_qty INT NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS reservations (
  order_id VARCHAR(64) PRIMARY KEY,
  items JSON NOT NULL,
  status ENUM('RESERVED','RELEASED') NOT NULL DEFAULT 'RESERVED',
  created_at DATETIME NOT NULL,
  released_at DATETIME NULL
);

CREATE TABLE IF NOT EXISTS idempotency_keys (
  idem_key VARCHAR(160) PRIMARY KEY,
  order_id VARCHAR(64) NOT NULL,
  action VARCHAR(16) NOT NULL,
  result JSON NOT NULL,
  created_at DATETIME NOT NULL,
  INDEX idx_order (order_id)
);

-- ============================================================
-- payment_db
-- ============================================================
CREATE DATABASE IF NOT EXISTS payment_db;
USE payment_db;

CREATE TABLE IF NOT EXISTS payments (
  order_id VARCHAR(64) PRIMARY KEY,
  amount DECIMAL(12,2) NOT NULL,
  status ENUM('CHARGED','REFUNDED') NOT NULL DEFAULT 'CHARGED',
  charged_at DATETIME NOT NULL,
  refunded_at DATETIME NULL
);

CREATE TABLE IF NOT EXISTS idempotency_keys (
  idem_key VARCHAR(160) PRIMARY KEY,
  order_id VARCHAR(64) NOT NULL,
  action VARCHAR(16) NOT NULL,
  result JSON NOT NULL,
  created_at DATETIME NOT NULL,
  INDEX idx_order (order_id)
);

-- ============================================================
-- shipping_db
-- ============================================================
CREATE DATABASE IF NOT EXISTS shipping_db;
USE shipping_db;

CREATE TABLE IF NOT EXISTS shipments (
  order_id VARCHAR(64) PRIMARY KEY,
  address VARCHAR(255) NOT NULL,
  status ENUM('ARRANGED','CANCELLED') NOT NULL DEFAULT 'ARRANGED',
  arranged_at DATETIME NOT NULL,
  cancelled_at DATETIME NULL
);

CREATE TABLE IF NOT EXISTS idempotency_keys (
  idem_key VARCHAR(160) PRIMARY KEY,
  order_id VARCHAR(64) NOT NULL,
  action VARCHAR(16) NOT NULL,
  result JSON NOT NULL,
  created_at DATETIME NOT NULL,
  INDEX idx_order (order_id)
);

-- ============================================================
-- coordinator_db
-- ============================================================
CREATE DATABASE IF NOT EXISTS coordinator_db;
USE coordinator_db;

CREATE TABLE IF NOT EXISTS orders (
  id VARCHAR(64) PRIMARY KEY,
  customer VARCHAR(255) NOT NULL,
  sku VARCHAR(64) NOT NULL,
  qty INT NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  address VARCHAR(255) NOT NULL,
  fail_at VARCHAR(32) NULL,
  comp_fail_at VARCHAR(32) NULL,
  status ENUM('PENDING','IN_PROGRESS','PLACED','CANCELLING','CANCELLED','NEEDS_ATTENTION','SHIPPED')
    NOT NULL DEFAULT 'PENDING',
  claimed_by VARCHAR(64) NULL,
  claim_expires_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  INDEX idx_status (status),
  INDEX idx_claim (status, claim_expires_at)
);

CREATE TABLE IF NOT EXISTS order_steps (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  order_id VARCHAR(64) NOT NULL,
  step_name ENUM('order','stock','payment','shipping') NOT NULL,
  action ENUM('do','undo') NOT NULL,
  status ENUM('PENDING','SUCCESS','FAILED','RETRYING') NOT NULL DEFAULT 'PENDING',
  attempt_count INT NOT NULL DEFAULT 0,
  last_error TEXT NULL,
  started_at DATETIME NULL,
  finished_at DATETIME NULL,
  UNIQUE KEY uniq_step (order_id, step_name, action),
  INDEX idx_order (order_id)
);

CREATE TABLE IF NOT EXISTS order_events (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  order_id VARCHAR(64) NOT NULL,
  event_type VARCHAR(64) NOT NULL,
  message TEXT NOT NULL,
  created_at DATETIME NOT NULL,
  INDEX idx_order (order_id)
);

-- ============================================================
-- notification_db
-- ============================================================
CREATE DATABASE IF NOT EXISTS notification_db;
USE notification_db;

CREATE TABLE IF NOT EXISTS notifications (
  order_id VARCHAR(64) PRIMARY KEY,
  sent_at DATETIME NOT NULL
);

CREATE TABLE IF NOT EXISTS notification_cursor (
  id INT PRIMARY KEY DEFAULT 1,
  last_run_at DATETIME NULL
);
