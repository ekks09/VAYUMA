-- VAYUMA Paystack subscription migration. Safe to run on existing vayuma_db.
-- Extends subscription_plans, user_subscriptions, subscription_payments with
-- Paystack references and webhook audit/history fields. Current product billing
-- is one-time per term; run paystack_manual_renewal.sql afterward to disable auto-renew.

-- subscription_plans: add paystack plan code + billing interval + currency
-- Run with the intended application database selected in the SQL Editor.

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subscription_plans' AND COLUMN_NAME='paystack_plan_code')=0,
  'ALTER TABLE subscription_plans ADD COLUMN paystack_plan_code VARCHAR(100) NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subscription_plans' AND COLUMN_NAME='billing_interval')=0,
  'ALTER TABLE subscription_plans ADD COLUMN billing_interval VARCHAR(20) NOT NULL DEFAULT \'monthly\'',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subscription_plans' AND COLUMN_NAME='currency')=0,
  'ALTER TABLE subscription_plans ADD COLUMN currency VARCHAR(3) NOT NULL DEFAULT \'KES\'',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- user_subscriptions: add paystack customer/subscription codes, next billing, grace, auto-renew
SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='user_subscriptions' AND COLUMN_NAME='paystack_customer_code')=0,
  'ALTER TABLE user_subscriptions ADD COLUMN paystack_customer_code VARCHAR(100) NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='user_subscriptions' AND COLUMN_NAME='paystack_subscription_code')=0,
  'ALTER TABLE user_subscriptions ADD COLUMN paystack_subscription_code VARCHAR(100) NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='user_subscriptions' AND COLUMN_NAME='next_billing_date')=0,
  'ALTER TABLE user_subscriptions ADD COLUMN next_billing_date DATE NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='user_subscriptions' AND COLUMN_NAME='grace_period_ends_at')=0,
  'ALTER TABLE user_subscriptions ADD COLUMN grace_period_ends_at TIMESTAMP NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='user_subscriptions' AND COLUMN_NAME='auto_renew')=0,
  'ALTER TABLE user_subscriptions ADD COLUMN auto_renew TINYINT(1) NOT NULL DEFAULT 1',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='user_subscriptions' AND COLUMN_NAME='billing_interval')=0,
  'ALTER TABLE user_subscriptions ADD COLUMN billing_interval VARCHAR(20) NOT NULL DEFAULT \'monthly\'',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- subscription_payments: allow paystack method + paystack fields
-- Currency is snapshotted per checkout so a later plan edit cannot change how
-- an already-started transaction is verified or how its receipt is displayed.
SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subscription_payments' AND COLUMN_NAME='currency')=0,
  'ALTER TABLE subscription_payments ADD COLUMN currency VARCHAR(3) NOT NULL DEFAULT \'KES\' AFTER amount',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subscription_payments' AND COLUMN_NAME='payment_method')>0,
  'ALTER TABLE subscription_payments MODIFY COLUMN payment_method ENUM(\'mpesa\',\'paystack\') NOT NULL DEFAULT \'mpesa\'',
  'ALTER TABLE subscription_payments ADD COLUMN payment_method ENUM(\'mpesa\',\'paystack\') NOT NULL DEFAULT \'mpesa\''
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subscription_payments' AND COLUMN_NAME='paystack_transaction_id')=0,
  'ALTER TABLE subscription_payments ADD COLUMN paystack_transaction_id BIGINT NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subscription_payments' AND COLUMN_NAME='paystack_customer_code')=0,
  'ALTER TABLE subscription_payments ADD COLUMN paystack_customer_code VARCHAR(100) NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subscription_payments' AND COLUMN_NAME='paystack_subscription_code')=0,
  'ALTER TABLE subscription_payments ADD COLUMN paystack_subscription_code VARCHAR(100) NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subscription_payments' AND COLUMN_NAME='channel')=0,
  'ALTER TABLE subscription_payments ADD COLUMN channel VARCHAR(30) NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subscription_payments' AND COLUMN_NAME='raw_payload')=0,
  'ALTER TABLE subscription_payments ADD COLUMN raw_payload LONGTEXT NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- payment_events: webhook audit trail (idempotency)
CREATE TABLE IF NOT EXISTS payment_events (
  id INT NOT NULL AUTO_INCREMENT,
  event_id VARCHAR(100) UNIQUE NULL,
  event_type VARCHAR(100) NOT NULL,
  reference VARCHAR(100) NULL,
  paystack_subscription_code VARCHAR(100) NULL,
  paystack_transaction_id BIGINT NULL,
  payload LONGTEXT NOT NULL,
  processed TINYINT(1) NOT NULL DEFAULT 0,
  processed_at TIMESTAMP NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_payment_events_event_id (event_id),
  KEY idx_payment_events_processed (processed)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Subscription state transitions are written by trial, admin, and payment flows.
CREATE TABLE IF NOT EXISTS subscription_status_history (
  id INT NOT NULL AUTO_INCREMENT,
  user_membership_id INT NOT NULL,
  old_status VARCHAR(30) NULL,
  new_status VARCHAR(30) NOT NULL,
  reason VARCHAR(255) NULL,
  source VARCHAR(30) NOT NULL DEFAULT 'webhook',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_subscription_status_history_membership (user_membership_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
