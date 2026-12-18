-- VAYUMA unified Paystack checkout integrity (additive, rerunnable).
-- Apply after paystack_marketplace_split.sql and subscription_payments exists.
-- No historic rows are deleted or rewritten. Existing references are indexed
-- uniquely only when the existing data contains no duplicates.
--
-- Review/application notes: this migration is admin-triggered and must be
-- trialed against a disposable copy of the deployed TiDB/MySQL schema first.
-- DDL may implicitly commit, so there is no automatic atomic rollback. Before
-- rollout, take a backup and record existing row counts/references. If rollback
-- is needed after traffic, stop checkout first and reconcile rows that received
-- checkout_token or customer_email; remove only new indexes/columns after a
-- backup and only if application code no longer reads them. Never delete or
-- rewrite payment/order rows as part of rollback. A unique index is skipped if
-- duplicate keys exist; inspect and reconcile those rows manually.
USE vayuma_db;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mp_paystack_payments' AND COLUMN_NAME='customer_email')=0,
  'ALTER TABLE mp_paystack_payments ADD COLUMN customer_email VARCHAR(254) NULL AFTER currency',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subscription_payments' AND COLUMN_NAME='customer_email')=0,
  'ALTER TABLE subscription_payments ADD COLUMN customer_email VARCHAR(254) NULL AFTER billing_interval',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mp_orders' AND COLUMN_NAME='checkout_token')=0,
  'ALTER TABLE mp_orders ADD COLUMN checkout_token VARCHAR(64) NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mp_orders' AND COLUMN_NAME='stock_reserved')=0,
  'ALTER TABLE mp_orders ADD COLUMN stock_reserved TINYINT(1) NOT NULL DEFAULT 0',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @duplicates = (
  SELECT COUNT(*) FROM (
    SELECT buyer_id, checkout_token, listing_id FROM mp_orders
    WHERE checkout_token IS NOT NULL
    GROUP BY buyer_id, checkout_token, listing_id HAVING COUNT(*)>1
  ) AS duplicate_checkout_lines
);
SET @sql = IF(
  @duplicates=0 AND (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mp_orders' AND INDEX_NAME='uq_mp_checkout_line')=0,
  'CREATE UNIQUE INDEX uq_mp_checkout_line ON mp_orders (buyer_id, checkout_token, listing_id)',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @duplicates = (
  SELECT COUNT(*) FROM (
    SELECT paystack_reference FROM subscription_payments
    WHERE payment_method='paystack' AND paystack_reference IS NOT NULL
    GROUP BY paystack_reference HAVING COUNT(*)>1
  ) AS duplicate_refs
);
SET @sql = IF(
  @duplicates=0 AND (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subscription_payments' AND INDEX_NAME='uq_subscription_paystack_reference')=0,
  'CREATE UNIQUE INDEX uq_subscription_paystack_reference ON subscription_payments (paystack_reference)',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @duplicates = (
  SELECT COUNT(*) FROM (
    SELECT paystack_transaction_id FROM subscription_payments
    WHERE payment_method='paystack' AND paystack_transaction_id IS NOT NULL
    GROUP BY paystack_transaction_id HAVING COUNT(*)>1
  ) AS duplicate_tx
);
SET @sql = IF(
  @duplicates=0 AND (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subscription_payments' AND INDEX_NAME='uq_subscription_paystack_transaction')=0,
  'CREATE UNIQUE INDEX uq_subscription_paystack_transaction ON subscription_payments (paystack_transaction_id)',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @duplicates = (
  SELECT COUNT(*) FROM (
    SELECT transaction_id FROM mp_paystack_payments
    WHERE transaction_id IS NOT NULL
    GROUP BY transaction_id HAVING COUNT(*)>1
  ) AS duplicate_tx
);
SET @sql = IF(
  @duplicates=0 AND (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mp_paystack_payments' AND INDEX_NAME='uq_mp_paystack_transaction')=0,
  'CREATE UNIQUE INDEX uq_mp_paystack_transaction ON mp_paystack_payments (transaction_id)',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
