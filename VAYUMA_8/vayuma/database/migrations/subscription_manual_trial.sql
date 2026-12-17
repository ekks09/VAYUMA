-- One-time Paystack billing: the 61-day manual trial fields without enabling
-- the retired direct-Paybill collection tables.
-- Run after subscriptions.sql and subscription_commercial_core.sql.
USE vayuma_db;

ALTER TABLE user_subscriptions
  MODIFY COLUMN status ENUM('active','trialing','payment_due','expired','free_account','negotiated_plan','suspended')
  NOT NULL DEFAULT 'payment_due';

ALTER TABLE user_subscriptions ADD COLUMN IF NOT EXISTS has_used_trial TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE user_subscriptions ADD COLUMN IF NOT EXISTS trial_started_at DATETIME NULL;
ALTER TABLE user_subscriptions ADD COLUMN IF NOT EXISTS trial_ends_at DATETIME NULL;
