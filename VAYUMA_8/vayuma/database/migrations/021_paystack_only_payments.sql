-- VAYUMA TRIX — Paystack-only payments schema sync (021)
-- Synchronises repo migrations with the live vayuma_db (TiCloud) baseline.
-- Idempotent: safe to re-run. Nothing is dropped or recreated.
-- Starts with USE vayuma_db; per repo migration convention.
-- Apply: mysql vayuma_db < database/migrations/021_paystack_only_payments.sql
--   or via Admin → Database Setup → Apply Database Setup.

USE vayuma_db;

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------------
-- 1. payments — fix payment_method default to 'paystack' (was 'demo')
--    and add any Paystack columns missing from the live baseline.
-- ---------------------------------------------------------------------------
SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payments' AND COLUMN_NAME='payment_method')>0,
  'ALTER TABLE payments MODIFY COLUMN payment_method ENUM(''demo'',''mpesa'',''bank'',''paystack'') NOT NULL DEFAULT ''paystack''',
  'ALTER TABLE payments ADD COLUMN payment_method ENUM(''demo'',''mpesa'',''bank'',''paystack'') NOT NULL DEFAULT ''paystack'''
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payments' AND COLUMN_NAME='paystack_reference')=0,
  'ALTER TABLE payments ADD COLUMN paystack_reference VARCHAR(100) NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payments' AND INDEX_NAME='uq_payments_paystack_reference')=0,
  'CREATE UNIQUE INDEX uq_payments_paystack_reference ON payments (paystack_reference)',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payments' AND COLUMN_NAME='paystack_transaction_id')=0,
  'ALTER TABLE payments ADD COLUMN paystack_transaction_id BIGINT NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payments' AND COLUMN_NAME='paystack_authorization_url')=0,
  'ALTER TABLE payments ADD COLUMN paystack_authorization_url VARCHAR(500) NULL',
  'ALTER TABLE payments MODIFY COLUMN paystack_authorization_url VARCHAR(500) NULL'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payments' AND COLUMN_NAME='channel')=0,
  'ALTER TABLE payments ADD COLUMN channel VARCHAR(30) NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payments' AND COLUMN_NAME='return_to')=0,
  'ALTER TABLE payments ADD COLUMN return_to VARCHAR(255) NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payments' AND COLUMN_NAME='transaction_reference')=0,
  'ALTER TABLE payments ADD COLUMN transaction_reference VARCHAR(100) NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payments' AND COLUMN_NAME='paystack_fees')=0,
  'ALTER TABLE payments ADD COLUMN paystack_fees DECIMAL(12,2) NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payments' AND COLUMN_NAME='paid_at')=0,
  'ALTER TABLE payments ADD COLUMN paid_at DATETIME NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payments' AND COLUMN_NAME='callback_received_at')=0,
  'ALTER TABLE payments ADD COLUMN callback_received_at TIMESTAMP NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 2. subscription_payments — fix payment_method default to 'paystack'
--    (was 'mpesa') and add missing Paystack columns.
-- ---------------------------------------------------------------------------
SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subscription_payments' AND COLUMN_NAME='payment_method')>0,
  'ALTER TABLE subscription_payments MODIFY COLUMN payment_method ENUM(''mpesa'',''paystack'') NOT NULL DEFAULT ''paystack''',
  'ALTER TABLE subscription_payments ADD COLUMN payment_method ENUM(''mpesa'',''paystack'') NOT NULL DEFAULT ''paystack'''
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subscription_payments' AND COLUMN_NAME='paystack_reference')=0,
  'ALTER TABLE subscription_payments ADD COLUMN paystack_reference VARCHAR(100) NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subscription_payments' AND COLUMN_NAME='paystack_authorization_url')=0,
  'ALTER TABLE subscription_payments ADD COLUMN paystack_authorization_url VARCHAR(500) NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subscription_payments' AND COLUMN_NAME='return_to')=0,
  'ALTER TABLE subscription_payments ADD COLUMN return_to VARCHAR(255) NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subscription_payments' AND COLUMN_NAME='subscription_expires_at')=0,
  'ALTER TABLE subscription_payments ADD COLUMN subscription_expires_at DATETIME NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subscription_payments' AND COLUMN_NAME='billing_interval')=0,
  'ALTER TABLE subscription_payments ADD COLUMN billing_interval VARCHAR(20) NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 3. payment_events — add Paystack event ledger columns from live baseline.
-- ---------------------------------------------------------------------------
SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payment_events' AND COLUMN_NAME='flow')=0,
  'ALTER TABLE payment_events ADD COLUMN flow ENUM(''subscription'',''marketplace'',''order'') NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payment_events' AND COLUMN_NAME='entity_id')=0,
  'ALTER TABLE payment_events ADD COLUMN entity_id BIGINT UNSIGNED NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payment_events' AND COLUMN_NAME='user_id')=0,
  'ALTER TABLE payment_events ADD COLUMN user_id INT NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payment_events' AND COLUMN_NAME='amount_kobo')=0,
  'ALTER TABLE payment_events ADD COLUMN amount_kobo BIGINT NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payment_events' AND COLUMN_NAME='currency')=0,
  'ALTER TABLE payment_events ADD COLUMN currency VARCHAR(8) NOT NULL DEFAULT ''KES'' AFTER amount_kobo',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payment_events' AND COLUMN_NAME='return_to')=0,
  'ALTER TABLE payment_events ADD COLUMN return_to VARCHAR(255) NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 4. mp_paystack_payments — ensure the marketplace Paystack ledger exists
--    (used by paystack_marketplace.php, paystack_webhook.php,
--     paystack_return.php, api/order_payment_status.php, payment.php).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS mp_paystack_payments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_id BIGINT UNSIGNED NOT NULL,
  buyer_id BIGINT UNSIGNED NOT NULL,
  seller_id BIGINT UNSIGNED NOT NULL,
  reference VARCHAR(100) NOT NULL,
  transaction_id BIGINT UNSIGNED NULL,
  channel VARCHAR(40) NULL,
  currency CHAR(3) NOT NULL DEFAULT 'KES',
  gross_amount DECIMAL(12,2) NOT NULL,
  platform_fee DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  seller_amount DECIMAL(12,2) NOT NULL,
  subaccount_code VARCHAR(100) NOT NULL,
  authorization_url TEXT NULL,
  status ENUM('pending','paid','failed','refund_pending','refunded') NOT NULL DEFAULT 'pending',
  refund_reference VARCHAR(100) NULL,
  refund_requested_at DATETIME NULL,
  refunded_at DATETIME NULL,
  failure_reason VARCHAR(255) NULL,
  safe_payload TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_mp_paystack_reference (reference),
  KEY idx_mp_paystack_order (order_id, id),
  KEY idx_mp_paystack_buyer (buyer_id, created_at),
  KEY idx_mp_paystack_status (status, updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 5. Indexes for paystack lookup performance (idempotent).
-- ---------------------------------------------------------------------------
SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subscription_payments' AND INDEX_NAME='idx_subscription_payments_paystack_ref')=0,
  'CREATE INDEX idx_subscription_payments_paystack_ref ON subscription_payments (paystack_reference)',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payment_events' AND INDEX_NAME='idx_payment_events_flow_entity')=0,
  'CREATE INDEX idx_payment_events_flow_entity ON payment_events (flow, entity_id, created_at)',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
