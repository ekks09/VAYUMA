-- One-time subscription terms only: prevent automatic renewals for every plan.
-- Run after paystack_subscriptions.sql has added user_subscriptions.auto_renew.
ALTER TABLE user_subscriptions
  MODIFY COLUMN auto_renew TINYINT(1) NOT NULL DEFAULT 0;

UPDATE user_subscriptions
SET auto_renew = 0
WHERE auto_renew <> 0;
