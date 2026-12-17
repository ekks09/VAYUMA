-- =============================================================================
-- VAYUMA · Subscription commercial core (Step 3)  (RUNNABLE, TiDB-safe)
-- -----------------------------------------------------------------------------
-- Extends the EXISTING subscription system (subscriptions.sql,
-- paystack_subscriptions.sql, paystack_provider_separation.sql and
-- subscription_billing_hardening.sql). The current manual-trial model uses
-- subscription_manual_trial.sql instead of the retired direct-Paybill migration.
-- It does NOT create competing state machines or duplicate tables.
--
-- Adds:
--   1. 'suspended' subscription status (admin-imposed, inaccessible).
--   2. subscription_plans.trial_days (fixed 30 days for paid plans; 0 otherwise).
--   3. subscription_plan_price_history   — price changes never rewrite history.
--   4. subscription_provider_events      — callback/webhook replay protection
--                                          (M-Pesa + future providers; Paystack
--                                          keeps its existing payment_events).
--   5. subscription_negotiated_agreements — approved custom commercial terms.
--   6. subscription_entitlement_rules     — per-plan feature permissions.
--   7. subscription_audit_log             — administrative/system action trail.
--
-- Safe to re-run (INFORMATION_SCHEMA guards, CREATE IF NOT EXISTS).
-- Do NOT run against production without a backup; DDL commits independently.
-- =============================================================================

-- 1. suspended status ---------------------------------------------------------
USE vayuma_db;

SET @enum = (
  SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='user_subscriptions' AND COLUMN_NAME='status'
);
SET @sql = IF(
  @enum IS NOT NULL AND @enum NOT LIKE '%suspended%',
  'ALTER TABLE user_subscriptions MODIFY COLUMN status ENUM(''active'',''trialing'',''payment_due'',''expired'',''free_account'',''negotiated_plan'',''suspended'') NOT NULL DEFAULT ''payment_due''',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. admin-configurable trial length (30-day default for PAID plans only) -----
SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subscription_plans' AND COLUMN_NAME='trial_days')=0,
  'ALTER TABLE subscription_plans ADD COLUMN trial_days INT NOT NULL DEFAULT 30',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Free and negotiated plans never offer a trial; paid plans default to 30 days.
UPDATE subscription_plans SET trial_days = 30 WHERE plan_type = 'paid';
UPDATE subscription_plans SET trial_days = 0  WHERE plan_type IN ('free','negotiated');

-- 3. plan price history --------------------------------------------------------
CREATE TABLE IF NOT EXISTS subscription_plan_price_history (
  id INT NOT NULL AUTO_INCREMENT,
  plan_id INT NOT NULL,
  old_amount DECIMAL(12,2) NULL,
  new_amount DECIMAL(12,2) NULL,
  currency VARCHAR(3) NOT NULL DEFAULT 'KES',
  billing_interval VARCHAR(20) NOT NULL DEFAULT 'monthly',
  changed_by INT NULL,
  reason VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_plan_price_history_plan (plan_id, created_at),
  CONSTRAINT fk_plan_price_history_plan FOREIGN KEY (plan_id) REFERENCES subscription_plans(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Seed the baseline so the CURRENT approved prices are preserved as history.
INSERT INTO subscription_plan_price_history (plan_id, old_amount, new_amount, currency, billing_interval, changed_by, reason)
SELECT id, monthly_price, monthly_price, COALESCE(currency,'KES'), COALESCE(billing_interval,'monthly'), NULL,
       'Initial baseline recorded before commercial-core migration (existing approved value preserved).'
FROM subscription_plans p
WHERE NOT EXISTS (SELECT 1 FROM subscription_plan_price_history h WHERE h.plan_id = p.id);

-- 4. provider events (M-Pesa callbacks + future providers; replay protection) --
CREATE TABLE IF NOT EXISTS subscription_provider_events (
  id BIGINT NOT NULL AUTO_INCREMENT,
  provider VARCHAR(20) NOT NULL,
  event_key VARCHAR(150) NOT NULL,
  reference VARCHAR(150) NULL,
  payment_id INT NULL,
  payload LONGTEXT NULL,
  processed TINYINT(1) NOT NULL DEFAULT 0,
  processed_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_provider_event (provider, event_key),
  KEY idx_provider_events_reference (provider, reference)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 5. negotiated agreements ------------------------------------------------------
CREATE TABLE IF NOT EXISTS subscription_negotiated_agreements (
  id INT NOT NULL AUTO_INCREMENT,
  subscription_id INT NOT NULL,
  user_id INT NOT NULL,
  amount DECIMAL(12,2) NULL,
  currency VARCHAR(3) NOT NULL DEFAULT 'KES',
  billing_interval VARCHAR(20) NOT NULL DEFAULT 'monthly',
  starts_at DATETIME NULL,
  ends_at DATETIME NULL,
  entitlements_note VARCHAR(500) NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'active',
  approved_by INT NULL,
  approved_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_negotiated_agreements_subscription (subscription_id),
  CONSTRAINT fk_negotiated_agreements_subscription FOREIGN KEY (subscription_id) REFERENCES user_subscriptions(id),
  CONSTRAINT fk_negotiated_agreements_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 6. entitlement rules ----------------------------------------------------------
-- No matching rule row ⇒ the feature remains allowed (default-allow) so this
-- table can only ever NARROW access, never silently broaden it.
CREATE TABLE IF NOT EXISTS subscription_entitlement_rules (
  id INT NOT NULL AUTO_INCREMENT,
  plan_id INT NULL,
  role_key VARCHAR(60) NULL,
  feature_key VARCHAR(80) NOT NULL,
  allowed TINYINT(1) NOT NULL DEFAULT 1,
  updated_by INT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_entitlement_plan_feature (plan_id, feature_key),
  KEY idx_entitlement_role_feature (role_key, feature_key),
  CONSTRAINT fk_entitlement_plan FOREIGN KEY (plan_id) REFERENCES subscription_plans(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 7. subscription audit log -----------------------------------------------------
CREATE TABLE IF NOT EXISTS subscription_audit_log (
  id BIGINT NOT NULL AUTO_INCREMENT,
  actor_user_id INT NULL,
  action VARCHAR(60) NOT NULL,
  subject_type VARCHAR(30) NOT NULL,
  subject_id INT NULL,
  details VARCHAR(500) NULL,
  source VARCHAR(30) NOT NULL DEFAULT 'admin',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_subscription_audit_subject (subject_type, subject_id, created_at),
  KEY idx_subscription_audit_actor (actor_user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
