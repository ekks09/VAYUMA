-- VAYUMA Paystack marketplace split settlement (manual seller onboarding).
-- Apply AFTER 2026_12_marketplace_store.sql and before any Paystack sandbox test.
-- This migration prepares storage only; payment initiation remains hard locked.
-- Run against vayuma_db. ALTER guards keep this re-runnable on MySQL/TiDB.
USE vayuma_db;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mp_seller_profiles' AND COLUMN_NAME='paystack_subaccount_code')=0,
  'ALTER TABLE mp_seller_profiles ADD COLUMN paystack_subaccount_code VARCHAR(100) NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mp_seller_profiles' AND COLUMN_NAME='paystack_subaccount_status')=0,
  'ALTER TABLE mp_seller_profiles ADD COLUMN paystack_subaccount_status ENUM(\'unconfigured\',\'pending\',\'verified\',\'disabled\') NOT NULL DEFAULT \'unconfigured\'',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Preserve all existing store payment values while adding online settlement states.
SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mp_orders' AND COLUMN_NAME='payment_status')>0,
  'ALTER TABLE mp_orders MODIFY COLUMN payment_status ENUM(\'unpaid\',\'pending\',\'paid\',\'refund_pending\',\'refunded\') NOT NULL DEFAULT \'unpaid\'',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mp_orders' AND COLUMN_NAME='payment_method')>0,
  'ALTER TABLE mp_orders MODIFY COLUMN payment_method ENUM(\'cash\',\'mpesa\',\'paystack\') NOT NULL DEFAULT \'cash\'',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS mp_paystack_payments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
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
  UNIQUE KEY uq_mp_paystack_reference (reference),
  KEY idx_mp_paystack_order (order_id, id),
  KEY idx_mp_paystack_buyer (buyer_id, created_at),
  KEY idx_mp_paystack_status (status, updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mp_seller_paystack_audit (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  seller_id BIGINT UNSIGNED NOT NULL,
  actor_id BIGINT UNSIGNED NOT NULL,
  old_subaccount_code VARCHAR(100) NULL,
  new_subaccount_code VARCHAR(100) NULL,
  old_status VARCHAR(20) NULL,
  new_status VARCHAR(20) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_mp_seller_paystack_audit_seller (seller_id, created_at),
  KEY idx_mp_seller_paystack_audit_actor (actor_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mp_paystack_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  event_hash CHAR(64) NOT NULL,
  event_type VARCHAR(80) NOT NULL,
  reference VARCHAR(100) NULL,
  processed TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  processed_at DATETIME NULL,
  UNIQUE KEY uq_mp_paystack_event_hash (event_hash),
  KEY idx_mp_paystack_event_pending (processed, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
