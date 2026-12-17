-- VAYUMA TiDB schema repair + Paystack one-time checkout migrations.
-- Use only in the intended existing VAYUMA database after a backup; test staging first.
-- Confirm the schema is named vayuma_db (source migrations explicitly select it).
-- DDL auto-commits. Run in order. If the SQL editor rejects multiple statements,
-- execute one marked migration section at a time.
-- The existing users, farmer_profiles, produce_categories and core app tables are prerequisites.
-- Resolve duplicate normalized phone/email identities before the unique-index migration.
-- Never put API keys, passphrases, or other credentials in this SQL.

-- ===== BEGIN profile_onboarding_tables.sql =====
-- Profile tables used by the active stakeholder onboarding forms.
-- Safe to apply to an existing VAYUMA account database.

USE vayuma_db;

CREATE TABLE IF NOT EXISTS farmer_profiles (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  farm_name VARCHAR(150) NOT NULL,
  county VARCHAR(120) NOT NULL,
  sub_county VARCHAR(120) NOT NULL,
  farm_location VARCHAR(180) NOT NULL,
  farm_size VARCHAR(40) NOT NULL,
  farm_size_unit VARCHAR(40) NOT NULL,
  farming_experience VARCHAR(60) NOT NULL,
  main_crops VARCHAR(255) NOT NULL,
  soil_type VARCHAR(100) NOT NULL,
  irrigation VARCHAR(100) NOT NULL,
  secondary_crop VARCHAR(255) DEFAULT NULL,
  farmer_id VARCHAR(32) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_farmer_profiles_user (user_id),
  CONSTRAINT fk_farmer_profiles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS transport_profiles (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  business_name VARCHAR(150) NOT NULL,
  county VARCHAR(120) NOT NULL,
  vehicle_type VARCHAR(100) NOT NULL,
  vehicle_capacity VARCHAR(100) NOT NULL,
  registration_number VARCHAR(100) DEFAULT NULL,
  operating_area VARCHAR(255) NOT NULL,
  service_type VARCHAR(120) NOT NULL,
  phone VARCHAR(30) NOT NULL,
  vehicle_registration VARCHAR(100) DEFAULT NULL,
  load_capacity VARCHAR(100) DEFAULT NULL,
  verification_status ENUM('pending','verified','rejected') NOT NULL DEFAULT 'pending',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_transport_profiles_user (user_id),
  KEY idx_transport_profiles_county (county),
  CONSTRAINT fk_transport_profiles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS researcher_profiles (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  institution VARCHAR(180) NOT NULL,
  research_area VARCHAR(180) NOT NULL,
  qualification VARCHAR(180) NOT NULL,
  location VARCHAR(180) NOT NULL,
  bio TEXT DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_researcher_profiles_user (user_id),
  CONSTRAINT fk_researcher_profiles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS extension_profiles (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  organization VARCHAR(180) NOT NULL,
  county VARCHAR(120) NOT NULL,
  sub_county VARCHAR(120) DEFAULT NULL,
  specialization VARCHAR(180) NOT NULL,
  years_experience INT NOT NULL DEFAULT 0,
  coverage_area VARCHAR(180) DEFAULT NULL,
  qualification VARCHAR(180) NOT NULL,
  location VARCHAR(180) DEFAULT NULL,
  bio TEXT DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_extension_profiles_user (user_id),
  CONSTRAINT fk_extension_profiles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cooperative_profiles (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  cooperative_name VARCHAR(180) NOT NULL,
  registration_number VARCHAR(100) DEFAULT NULL,
  cooperative_type VARCHAR(120) NOT NULL,
  location VARCHAR(180) NOT NULL,
  member_count INT NOT NULL DEFAULT 0,
  contact_person VARCHAR(150) NOT NULL,
  description TEXT DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cooperative_profiles_user (user_id),
  CONSTRAINT fk_cooperative_profiles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS financial_profiles (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  institution_name VARCHAR(180) NOT NULL,
  institution_type VARCHAR(120) NOT NULL,
  registration_number VARCHAR(100) DEFAULT NULL,
  location VARCHAR(180) NOT NULL,
  services TEXT DEFAULT NULL,
  contact_person VARCHAR(150) NOT NULL,
  description TEXT DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_financial_profiles_user (user_id),
  CONSTRAINT fk_financial_profiles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== END profile_onboarding_tables.sql =====

-- ===== BEGIN stakeholder_profiles.sql =====
-- VAYUMA stakeholder profile foundation. Run once in vayuma_db.
USE vayuma_db;

CREATE TABLE IF NOT EXISTS stakeholder_profiles (
 id INT UNSIGNED NOT NULL AUTO_INCREMENT,
 user_id INT NOT NULL,
 role VARCHAR(100) NOT NULL,
 organization_name VARCHAR(180) NOT NULL,
 organization_type VARCHAR(120) DEFAULT NULL,
 county VARCHAR(100) NOT NULL,
 location VARCHAR(180) DEFAULT NULL,
 contact_phone VARCHAR(30) DEFAULT NULL,
 service_focus VARCHAR(180) DEFAULT NULL,
 description TEXT DEFAULT NULL,
 license_number VARCHAR(100) DEFAULT NULL,
 registration_number VARCHAR(100) DEFAULT NULL,
 capacity VARCHAR(180) DEFAULT NULL,
 service_area VARCHAR(180) DEFAULT NULL,
 tags VARCHAR(255) DEFAULT NULL,
 sub_county VARCHAR(120) DEFAULT NULL,
 ward VARCHAR(120) DEFAULT NULL,
 verification_status ENUM('pending','verified','rejected') NOT NULL DEFAULT 'pending',
 profile_completed TINYINT(1) NOT NULL DEFAULT 1,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 UNIQUE KEY uq_stakeholder_user (user_id),
 KEY idx_stakeholder_role (role),
 KEY idx_stakeholder_county (county),
 CONSTRAINT fk_stakeholder_profile_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ===== END stakeholder_profiles.sql =====

-- ===== BEGIN buyer_consumer_profiles.sql =====
-- Buyer and consumer onboarding tables for an existing VAYUMA account database.
USE vayuma_db;

CREATE TABLE IF NOT EXISTS buyer_profiles (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  business_name VARCHAR(150) DEFAULT NULL,
  business_type VARCHAR(100) DEFAULT NULL,
  county VARCHAR(120) NOT NULL,
  location VARCHAR(255) NOT NULL,
  products_interested TEXT DEFAULT NULL,
  expected_volume VARCHAR(100) DEFAULT NULL,
  delivery_preference VARCHAR(100) DEFAULT NULL,
  full_name VARCHAR(150) NOT NULL,
  buyer_type VARCHAR(60) NOT NULL,
  preferred_product VARCHAR(120) NOT NULL,
  payment_method VARCHAR(60) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_buyer_profiles_user (user_id),
  CONSTRAINT fk_buyer_profiles_user
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS consumer_profiles (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  county VARCHAR(120) NOT NULL,
  location VARCHAR(255) NOT NULL,
  favorite_products TEXT DEFAULT NULL,
  shopping_frequency VARCHAR(60) DEFAULT NULL,
  preferred_delivery VARCHAR(100) DEFAULT NULL,
  full_name VARCHAR(150) NOT NULL,
  preferred_product VARCHAR(120) NOT NULL,
  shopping_preference VARCHAR(100) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_consumer_profiles_user (user_id),
  CONSTRAINT fk_consumer_profiles_user
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

-- ===== END buyer_consumer_profiles.sql =====

-- ===== BEGIN subscriptions.sql =====
-- VAYUMA subscriptions. Run once in phpMyAdmin against vayuma_db.
USE vayuma_db;

CREATE TABLE IF NOT EXISTS subscription_plans (
  id INT NOT NULL AUTO_INCREMENT,
  role_key VARCHAR(60) NOT NULL,
  stakeholder_name VARCHAR(120) NOT NULL,
  monthly_price DECIMAL(12,2) NULL,
  plan_type ENUM('paid','free','negotiated') NOT NULL DEFAULT 'paid',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id), UNIQUE KEY uq_subscription_plan_role (role_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS user_subscriptions (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  plan_id INT NOT NULL,
  status ENUM('active','payment_due','expired','free_account','negotiated_plan') NOT NULL DEFAULT 'payment_due',
  starts_at DATETIME NULL,
  expires_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id), UNIQUE KEY uq_user_subscription (user_id),
  KEY idx_subscription_status_expiry (status, expires_at),
  CONSTRAINT fk_user_subscriptions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_user_subscriptions_plan FOREIGN KEY (plan_id) REFERENCES subscription_plans(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS subscription_payments (
  id INT NOT NULL AUTO_INCREMENT,
  subscription_id INT NOT NULL,
  user_id INT NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  payment_method ENUM('mpesa') NOT NULL DEFAULT 'mpesa',
  phone_number VARCHAR(30) NULL,
  merchant_request_id VARCHAR(100) NULL,
  checkout_request_id VARCHAR(100) NULL,
  transaction_reference VARCHAR(100) NULL,
  mpesa_receipt_number VARCHAR(100) NULL,
  status ENUM('pending','paid','failed','cancelled') NOT NULL DEFAULT 'pending',
  result_code INT NULL,
  result_description VARCHAR(255) NULL,
  callback_received_at DATETIME NULL,
  paid_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id), UNIQUE KEY uq_subscription_checkout (checkout_request_id),
  KEY idx_subscription_payment_subscription (subscription_id),
  CONSTRAINT fk_subscription_payments_subscription FOREIGN KEY (subscription_id) REFERENCES user_subscriptions(id) ON DELETE CASCADE,
  CONSTRAINT fk_subscription_payments_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO subscription_plans (role_key, stakeholder_name, monthly_price, plan_type) VALUES
('farmer','Farmer',299,'paid'),('consumer','Consumer',199,'paid'),('buyer','Buyer',499,'paid'),('transport_provider','Transport Provider',399,'paid'),('input_supplier','Input Supplier',999,'paid'),('manufacturer','Manufacturer',999,'paid'),('warehouse_provider','Warehouse Provider',799,'paid'),('retailer','Retailer',499,'paid'),('agribusiness','Agribusiness / Trader',699,'paid'),('cooperative','Cooperative',999,'paid'),('researcher','Researcher / Research Institution',999,'paid'),('extension_officer','Agricultural Extension Officer',NULL,'free'),('veterinary_officer','Veterinary Officer',499,'paid'),('financial_institution','Financial Institution',2999,'paid'),('insurance_provider','Insurance Provider',1999,'paid'),('government_officer','Government Officer',NULL,'free'),('ngo_partner','NGO / Development Partner',1499,'paid'),('agricultural_service_provider','Agricultural Service Provider',799,'paid'),('strategic_partner','Strategic Partner',NULL,'negotiated')
ON DUPLICATE KEY UPDATE stakeholder_name=VALUES(stakeholder_name);

-- ===== END subscriptions.sql =====

-- ===== BEGIN paystack_subscriptions.sql =====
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

-- ===== END paystack_subscriptions.sql =====

-- ===== BEGIN subscription_commercial_core.sql =====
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

-- ===== END subscription_commercial_core.sql =====

-- ===== BEGIN subscription_manual_trial.sql =====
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

-- ===== END subscription_manual_trial.sql =====

-- ===== BEGIN 2026_12_trial_61_days.sql =====
-- =============================================================================
-- VAYUMA · Free plan extended to 61 free days                      2026-12
-- -----------------------------------------------------------------------------
-- The approved free plan for every new account on a paid category is now 61
-- free days (about two months), once per account — up from 30 days. This
-- migration moves the platform to the new standard and increases the counting
-- days of accounts that already claimed their free plan and can still sign in.
--
--   1. subscription_plans.trial_days becomes 61 for paid plans.
--   2. Every claimed free plan (has_used_trial=1) counts 61 days from the
--      moment it was claimed: trial_ends_at moves FORWARD to
--      trial_started_at + 61 days. It never moves backwards, so nobody loses
--      days. Deactivated accounts (password hash locked by Staff Access, i.e.
--      no sign-in option) are not extended.
--   3. A membership that expired only because the old, shorter trial ended is
--      returned to 'trialing' while its extended 61-day period is still
--      running, so already-claimed accounts get their increased days.
--
-- Safe to re-run: every statement is idempotent and only ever extends dates.
-- Requires subscription_manual_trial.sql (or the legacy subscription_trial_paybill.sql)
-- for has_used_trial, trial_started_at and trial_ends_at, plus
-- subscription_commercial_core.sql (trial_days).
--
-- How to apply:
--   A) TiDB Cloud SQL Editor: select vayuma_db, paste & run this file.
--   B) Repo CLI: php run_migration.php vayuma/database/migrations/2026_12_trial_61_days.sql
--
-- The application performs the same reconciliation in the billing engine
-- (lib/subscription_commercial.php → vayuma_trial_length_reconcile), lazily per
-- member and from the lifecycle tick, so this migration is an accelerator —
-- running it is strongly recommended but a missed run self-heals.
-- =============================================================================

-- 1) Plans carry the new fixed standard (61 free days for paid plans).
USE vayuma_db;

UPDATE subscription_plans
   SET trial_days = 61
 WHERE plan_type = 'paid'
   AND (trial_days IS NULL OR trial_days < 61);

-- 2) Already-claimed free plans count 61 days from claim for accounts that can
--    still sign in. Forward-only: rows already past 61 days are untouched.
UPDATE user_subscriptions s
  JOIN users u ON u.id = s.user_id
   SET s.trial_ends_at = DATE_ADD(s.trial_started_at, INTERVAL 61 DAY),
       s.updated_at = NOW()
 WHERE s.has_used_trial = 1
   AND s.trial_started_at IS NOT NULL
   AND (s.trial_ends_at IS NULL OR s.trial_ends_at < DATE_ADD(s.trial_started_at, INTERVAL 61 DAY))
   AND u.password NOT LIKE '!vayuma-disabled:%';

-- 3) Claimed free plans whose extended 61-day period is still running are back
--    on trial. Only memberships that expired with no paid period (i.e. the old
--    trial end) are revived; expired paid periods and suspensions stay as-is.
UPDATE user_subscriptions s
  JOIN users u ON u.id = s.user_id
   SET s.status = 'trialing',
       s.updated_at = NOW()
 WHERE s.has_used_trial = 1
   AND s.status = 'expired'
   AND (s.expires_at IS NULL OR s.expires_at = '')
   AND s.trial_ends_at > UTC_TIMESTAMP()
   AND u.password NOT LIKE '!vayuma-disabled:%';

-- Verify (optional):
--   SELECT COUNT(*) FROM subscription_plans WHERE plan_type='paid' AND trial_days=61;
--   SELECT COUNT(*) FROM user_subscriptions
--    WHERE has_used_trial=1 AND trial_started_at IS NOT NULL
--      AND trial_ends_at = DATE_ADD(trial_started_at, INTERVAL 61 DAY);

-- ===== END 2026_12_trial_61_days.sql =====

-- ===== BEGIN 2026_12_onboarding_repair.sql =====
-- ============================================================================
-- VAYUMA ONBOARDING REPAIR — COPY THIS ENTIRE FILE INTO THE SQL EDITOR
-- Target: the existing VAYUMA TiDB Cloud database/schema.
-- ============================================================================
-- Prerequisites: the core `users` and `farmer_profiles` tables already exist.
-- This script is idempotent and safe to re-run. It does not delete user data.
--
-- It installs/repairs:
--   1. users.phone_identity / users.email_identity + unique indexes
--   2. farmer_profiles.farmer_id_ciphertext
--   3. onboarding_phone_locks / onboarding_records / onboarding_unlock_limits
--   4. farms / farm_locations / farm_crops / farm_activities /
--      farmer_onboarding_progress
--   5. farmer_intelligence_profiles / enterprise_stage_states + the rest of
--      the farm-intelligence schema they depend on
--   6. persisted setup lifecycle columns + farmer_daily_tasks dashboard sync
--
-- BEFORE RUNNING: resolve duplicate normalized phones/emails if the unique
-- index statements report duplicates. Keep a backup. DDL is not rolled back
-- as one transaction on TiDB; if a statement fails, fix it and re-run this
-- whole file. Existing rows are preserved.
--
-- After running, check the verification queries at the bottom. Then set the
-- environment variables documented in VAYUMA_MASTER_INSTALL.md and redeploy.
-- ============================================================================

USE vayuma_db;

SET NAMES utf8mb4;

-- ============================================================================
-- 1. IDENTITY, STAFF INTAKE AND CLAIM TABLES
-- ============================================================================

-- -----------------------------------------------------------------------------
-- 1. users.phone_identity  (normalized phone, VIRTUAL generated)
--    Replicates vayuma_onboarding_phone()/login_identity normalization:
--    trims, strips spaces/dashes/parens/tabs, converts +254… / 254… to 0…
-- -----------------------------------------------------------------------------
ALTER TABLE users
  ADD COLUMN IF NOT EXISTS phone_identity VARCHAR(30)
  GENERATED ALWAYS AS (
    CASE
      WHEN phone IS NULL OR REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), '') = ''
        THEN NULL
      WHEN LEFT(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), ''), 4) = '+254'
        AND CHAR_LENGTH(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), '')) = 13
        THEN CONCAT('0', SUBSTRING(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), ''), 5))
      WHEN LEFT(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), ''), 3) = '254'
        AND CHAR_LENGTH(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), '')) = 12
        THEN CONCAT('0', SUBSTRING(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), ''), 4))
      ELSE REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), '')
    END
  ) VIRTUAL;

-- -----------------------------------------------------------------------------
-- 2. users.email_identity  (lower-cased/trimmed email, VIRTUAL generated)
-- -----------------------------------------------------------------------------
ALTER TABLE users
  ADD COLUMN IF NOT EXISTS email_identity VARCHAR(190)
  GENERATED ALWAYS AS (
    CASE
      WHEN email IS NULL OR TRIM(email) = '' THEN NULL
      ELSE LOWER(TRIM(email))
    END
  ) VIRTUAL;

CREATE UNIQUE INDEX IF NOT EXISTS uq_users_phone_identity ON users (phone_identity);
CREATE UNIQUE INDEX IF NOT EXISTS uq_users_email_identity ON users (email_identity);

-- -----------------------------------------------------------------------------
-- 3. users.avatar_url  (referenced by avatar/profile code)
-- -----------------------------------------------------------------------------
ALTER TABLE users ADD COLUMN IF NOT EXISTS avatar_url VARCHAR(255) NULL;

-- -----------------------------------------------------------------------------
-- 5. onboarding_phone_locks  (serializes phone writes across signup/profile/staff)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS onboarding_phone_locks (
    phone_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY
);

-- -----------------------------------------------------------------------------
-- 6. onboarding_records  (staff intake; claimed by a real account)
--    Includes farmer_id_ciphertext + farmer_location used by farmer onboarding
--    and the claim/registration flow.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS onboarding_records (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    full_name VARCHAR(100) NOT NULL,
    phone_identity VARCHAR(30) NOT NULL,
    county VARCHAR(100) NOT NULL,
    stakeholder_role VARCHAR(60) NOT NULL,
    activity VARCHAR(255) NOT NULL,
    farm_size DECIMAL(9,2) NULL,
    farm_size_unit VARCHAR(12) NULL,
    preferred_language VARCHAR(5) NOT NULL,
    onboarded_by_user_id INT NOT NULL,
    farmer_id VARCHAR(32) NULL,
    farmer_id_ciphertext VARCHAR(255) NULL,
    farmer_location VARCHAR(255) NULL,
    claim_attempts INT NOT NULL DEFAULT 0,
    claimed_by_user_id INT NULL,
    claimed_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_onboarding_phone (phone_identity),
    KEY idx_onboarding_created (created_at, id),
    KEY idx_onboarding_staff (onboarded_by_user_id, created_at),
    UNIQUE KEY uq_onboarding_claimed_user (claimed_by_user_id),
    CONSTRAINT fk_onboarding_claimed_user FOREIGN KEY (claimed_by_user_id) REFERENCES users(id),
    CONSTRAINT fk_onboarding_staff FOREIGN KEY (onboarded_by_user_id) REFERENCES users(id)
);
-- CREATE TABLE IF NOT EXISTS does not repair an older table definition.
ALTER TABLE onboarding_records ADD COLUMN IF NOT EXISTS farmer_id VARCHAR(32) NULL;

-- -----------------------------------------------------------------------------
-- 7. onboarding_unlock_limits  (account-scoped staff passphrase attempt limit)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS onboarding_unlock_limits (
    user_id INT NOT NULL PRIMARY KEY,
    failures INT NOT NULL DEFAULT 0,
    window_started_at DATETIME NOT NULL,
    CONSTRAINT fk_onboarding_unlock_user FOREIGN KEY (user_id) REFERENCES users(id)
);

-- -----------------------------------------------------------------------------
-- 8. farmer_profiles National ID fields. The legacy normalized value is kept
--    nullable for compatibility; new IDs are stored in ciphertext only.
-- -----------------------------------------------------------------------------
ALTER TABLE farmer_profiles ADD COLUMN IF NOT EXISTS farmer_id VARCHAR(32) NULL;
ALTER TABLE farmer_profiles ADD COLUMN IF NOT EXISTS farmer_id_ciphertext VARCHAR(255) NULL;

-- ============================================================================
-- 2. FARM SETUP TABLES
-- ============================================================================

-- =============================================================================
-- VAYUMA · Farms core data model  (RUNNABLE, TiDB-safe)
-- -----------------------------------------------------------------------------
-- Foundation for farmer onboarding and the future TRIX workspace:
--   farms                     one farmer may own MANY farms
--   farm_locations            1:1 geographic record per farm
--   farm_crops                crops/livestock cultivated on each farm
--   farm_activities           farm operations log (structure for future modules)
--   farmer_onboarding_progress saved farm-setup wizard state per account
--
-- Design notes:
--   * Ownership is always through farms.user_id (single source of truth);
--     every child row resolves to an owning account via farms.
--   * farm_locations stores catalogue ids when chosen from administrative_units
--     (phase1_location_foundation.sql) AND plain names for the clearly labelled
--     manual fallback, so the wizard never pretends manual text is a verified
--     lookup. No hard FK on administrative_units keeps this migration
--     order-independent; referential integrity is enforced in application code.
--   * All tables are CREATE IF NOT EXISTS — safe to re-run.
-- =============================================================================

CREATE TABLE IF NOT EXISTS farms (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  farm_name VARCHAR(150) NOT NULL,
  farm_size DECIMAL(10,2) NULL,
  farm_size_unit VARCHAR(40) NOT NULL DEFAULT 'acres',
  land_tenure VARCHAR(60) NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'active',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_farms_user (user_id),
  CONSTRAINT fk_farms_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS farm_locations (
  farm_id INT NOT NULL,
  county_id INT NULL,
  sub_county_id INT NULL,
  ward_id INT NULL,
  county_name VARCHAR(120) NULL,
  sub_county_name VARCHAR(120) NULL,
  ward_name VARCHAR(120) NULL,
  village VARCHAR(150) NULL,
  latitude DECIMAL(9,6) NULL,
  longitude DECIMAL(9,6) NULL,
  location_source VARCHAR(20) NOT NULL DEFAULT 'catalogue',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (farm_id),
  KEY idx_farm_locations_county (county_id),
  CONSTRAINT fk_farm_locations_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS farm_crops (
  id INT NOT NULL AUTO_INCREMENT,
  farm_id INT NOT NULL,
  crop_name VARCHAR(120) NOT NULL,
  crop_category VARCHAR(20) NOT NULL DEFAULT 'crop',
  production_type VARCHAR(20) NOT NULL DEFAULT 'seasonal',
  is_primary TINYINT(1) NOT NULL DEFAULT 0,
  planting_date DATE NULL,
  plantation_type VARCHAR(80) NULL,
  establishment_date DATE NULL,
  variety VARCHAR(120) NULL,
  acreage DECIMAL(10,4) NULL,
  harvest_start DATE NULL,
  harvest_end DATE NULL,
  target_yield DECIMAL(12,2) NULL,
  target_yield_unit VARCHAR(12) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_farm_crops_farm (farm_id),
  CONSTRAINT fk_farm_crops_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS farm_activities (
  id BIGINT NOT NULL AUTO_INCREMENT,
  farm_id INT NOT NULL,
  user_id INT NOT NULL,
  activity_type VARCHAR(60) NOT NULL,
  description VARCHAR(255) NULL,
  activity_date DATE NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_farm_activities_farm (farm_id, activity_date),
  CONSTRAINT fk_farm_activities_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE CASCADE,
  CONSTRAINT fk_farm_activities_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS farmer_onboarding_progress (
  user_id INT NOT NULL,
  current_step VARCHAR(20) NOT NULL DEFAULT 'welcome',
  identity_done TINYINT(1) NOT NULL DEFAULT 0,
  location_done TINYINT(1) NOT NULL DEFAULT 0,
  baseline_done TINYINT(1) NOT NULL DEFAULT 0,
  review_done TINYINT(1) NOT NULL DEFAULT 0,
  active_farm_id INT NULL,
  agronomic_consent_at DATETIME NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id),
  CONSTRAINT fk_farm_onboarding_progress_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 3. FARM INTELLIGENCE BASE SCHEMA
-- ============================================================================

-- ============================================================================
-- VAYUMA — Proactive Farm Intelligence Engine & Daily To-Dos Schema (TiDB / MySQL)
-- TiDB Cloud / MySQL 8 safe and idempotent: CREATE TABLE IF NOT EXISTS plus
-- information_schema-guarded FK backfill, so the whole file can be pasted
-- into the SQL editor and re-run. Run with: php run_migration.php
-- database/migrations/2026_12_farm_intelligence.sql
--
--   1. farmer_intelligence_profiles — experience level + nudge preferences.
--   2. enterprise_stage_states      — per-enterprise stage / reference dates.
--   3. agronomy_checklist_rules     — Kenyan crop & livestock KB rule catalog
--      (seeded from lib/farm_intel_kb.php by database/tools/seed_intel_rules.php).
--   4. daily_farm_todos             — materialized daily checklist (Nairobi date).
--   5. intelligence_nudges          — "Check out / New Updates" + "Explore".
--   6. intelligence_feedback_events — completion / snooze / nudge engagement log.
--
-- Type notes: user_id / farm_id / enterprise_id are INT to match the existing
-- users / farms / farm_crops primary keys (farm_crops holds crops AND
-- livestock; crop_category distinguishes them). Rule/todo/nudge surrogate
-- keys are BIGINT UNSIGNED per the engine spec.
-- ============================================================================

-- ---------------------------------------------------------------------------
-- 1. Farmer Experience & Intelligence Preferences
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS farmer_intelligence_profiles (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  experience_level ENUM('beginner', 'intermediate', 'experienced') NOT NULL DEFAULT 'beginner',
  preferred_language ENUM('en', 'sw') NOT NULL DEFAULT 'en',
  daily_reminder_time TIME NOT NULL DEFAULT '06:30:00',
  timezone VARCHAR(64) NOT NULL DEFAULT 'Africa/Nairobi',
  show_explore_nudges TINYINT(1) NOT NULL DEFAULT 1,
  show_update_strip TINYINT(1) NOT NULL DEFAULT 1,
  ai_context_sharing TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  UNIQUE KEY uq_fip_user (user_id),
  KEY idx_fip_experience (experience_level),
  CONSTRAINT fk_fip_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 2. Enterprise Stage & Cycle Tracking
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS enterprise_stage_states (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  farm_id INT NOT NULL,
  enterprise_id INT NOT NULL,
  enterprise_type ENUM('crop', 'livestock') NOT NULL DEFAULT 'crop',
  enterprise_key VARCHAR(64) NOT NULL,
  enterprise_label VARCHAR(120) NOT NULL,
  stage_code VARCHAR(64) NOT NULL DEFAULT 'planned',
  stage_label VARCHAR(120) NOT NULL DEFAULT 'Planned',
  reference_date DATE NULL,
  agro_zone VARCHAR(80) NULL,
  experience_override ENUM('beginner', 'intermediate', 'experienced') NULL,
  last_evaluated_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  UNIQUE KEY uq_ess_enterprise (enterprise_id),
  KEY idx_ess_farm_type (farm_id, enterprise_type),
  KEY idx_ess_key_stage (enterprise_key, stage_code),
  CONSTRAINT fk_ess_farm FOREIGN KEY (farm_id) REFERENCES farms (id) ON DELETE CASCADE,
  CONSTRAINT fk_ess_enterprise FOREIGN KEY (enterprise_id) REFERENCES farm_crops (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 3. Agronomy & Husbandry Knowledge Rules Catalog
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS agronomy_checklist_rules (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  rule_code VARCHAR(80) NOT NULL,
  enterprise_type ENUM('crop', 'livestock', 'general') NOT NULL,
  enterprise_key VARCHAR(64) NOT NULL,
  stage_code VARCHAR(64) NOT NULL DEFAULT '*',
  cadence ENUM('daily_morning', 'daily_midday', 'daily_evening', 'every_3_days', 'weekly', 'stage_triggered') NOT NULL DEFAULT 'daily_morning',
  priority_score SMALLINT UNSIGNED NOT NULL DEFAULT 50,
  title_en VARCHAR(180) NOT NULL,
  title_sw VARCHAR(180) NULL,
  action_beginner_en TEXT NOT NULL,
  action_beginner_sw TEXT NULL,
  action_experienced_en TEXT NOT NULL,
  action_experienced_sw TEXT NULL,
  why_matters_en VARCHAR(255) NOT NULL,
  why_matters_sw VARCHAR(255) NULL,
  weather_conditions_json JSON NULL,
  target_route VARCHAR(160) NULL,
  ai_prompt_template VARCHAR(255) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  UNIQUE KEY uq_acr_rule_code (rule_code),
  KEY idx_acr_lookup (enterprise_type, enterprise_key, stage_code, is_active),
  KEY idx_acr_priority (priority_score)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 4. Daily Personalized To-Dos (materialized per farmer, farm & Nairobi date)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS daily_farm_todos (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  farm_id INT NOT NULL,
  enterprise_id INT NULL,
  rule_id BIGINT UNSIGNED NULL,
  todo_date DATE NOT NULL,
  source_type ENUM('knowledge_rule', 'calendar_plan', 'weather_advisory', 'custom_objective') NOT NULL DEFAULT 'knowledge_rule',
  dedup_key VARCHAR(191) NOT NULL,
  title VARCHAR(200) NOT NULL,
  description TEXT NOT NULL,
  why_today VARCHAR(255) NULL,
  badge_label VARCHAR(80) NULL,
  priority_rank SMALLINT UNSIGNED NOT NULL DEFAULT 50,
  weather_status_note VARCHAR(160) NULL,
  target_route VARCHAR(160) NULL,
  ai_prefill_prompt VARCHAR(255) NULL,
  status ENUM('pending', 'completed', 'snoozed', 'dismissed') NOT NULL DEFAULT 'pending',
  snoozed_until_date DATE NULL,
  completed_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  UNIQUE KEY uq_dft_user_date_dedup (user_id, todo_date, dedup_key),
  KEY idx_dft_user_date_status (user_id, todo_date, status, priority_rank),
  KEY idx_dft_farm_date (farm_id, todo_date),
  CONSTRAINT fk_dft_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_dft_farm FOREIGN KEY (farm_id) REFERENCES farms (id) ON DELETE CASCADE,
  CONSTRAINT fk_dft_enterprise FOREIGN KEY (enterprise_id) REFERENCES farm_crops (id) ON DELETE SET NULL,
  CONSTRAINT fk_dft_rule FOREIGN KEY (rule_id) REFERENCES agronomy_checklist_rules (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 5. Proactive Intelligence Nudges ("Check out / New Updates" & "Explore")
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS intelligence_nudges (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  farm_id INT NULL,
  nudge_kind ENUM('check_out_update', 'explore_next') NOT NULL,
  nudge_key VARCHAR(160) NOT NULL,
  title VARCHAR(180) NOT NULL,
  body TEXT NOT NULL,
  cta_label VARCHAR(80) NOT NULL,
  target_route VARCHAR(160) NOT NULL,
  priority_rank SMALLINT UNSIGNED NOT NULL DEFAULT 50,
  valid_for_date DATE NOT NULL,
  expires_at DATETIME(6) NULL,
  is_seen TINYINT(1) NOT NULL DEFAULT 0,
  is_dismissed TINYINT(1) NOT NULL DEFAULT 0,
  clicked_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  UNIQUE KEY uq_in_user_date_key (user_id, valid_for_date, nudge_key),
  KEY idx_in_user_kind_date (user_id, nudge_kind, valid_for_date, is_dismissed, priority_rank),
  KEY idx_in_farm (farm_id),
  CONSTRAINT fk_in_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_in_farm FOREIGN KEY (farm_id) REFERENCES farms (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 6. Daily To-Do & Nudge Engagement Audit Log
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS intelligence_feedback_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  farm_id INT NULL,
  todo_id BIGINT UNSIGNED NULL,
  nudge_id BIGINT UNSIGNED NULL,
  event_type ENUM('todo_completed', 'todo_reopened', 'todo_snoozed', 'nudge_clicked', 'nudge_dismissed', 'ai_task_asked') NOT NULL,
  meta_json JSON NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  KEY idx_ife_user_created (user_id, created_at),
  KEY idx_ife_todo (todo_id),
  KEY idx_ife_nudge (nudge_id),
  CONSTRAINT fk_ife_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_ife_farm FOREIGN KEY (farm_id) REFERENCES farms (id) ON DELETE SET NULL,
  CONSTRAINT fk_ife_todo FOREIGN KEY (todo_id) REFERENCES daily_farm_todos (id) ON DELETE SET NULL,
  CONSTRAINT fk_ife_nudge FOREIGN KEY (nudge_id) REFERENCES intelligence_nudges (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 4. PERSISTED SETUP LIFECYCLE AND DASHBOARD SYNC
-- ============================================================================

-- ============================================================================
-- VAYUMA — Persisted Setup Flow, Profile Settings & Dashboard Sync Schema
-- (TiDB Cloud / MySQL 8 safe and idempotent)
-- ----------------------------------------------------------------------------
-- Realizes the 3-phase lifecycle (setup_wizard.php gate → return-login
-- bypass → profile/sidebar edits with immediate sync):
--
--   1. farmer_intelligence_profiles  + setup lifecycle columns
--        (primary_farm_id, setup_current_step, setup_completed_at,
--         last_synced_at + index). Created by 2026_12_farm_intelligence.sql;
--        every ADD COLUMN here is information_schema-guarded, so this file
--        is safe to re-run and safe to apply before OR after that migration
--        (guards no-op when the table is absent).
--   2. enterprise_stage_states       + dashboard-sync columns
--        (user_id [backfilled from farms], enterprise_category, anchor_type,
--         next_recommended_action + index). The spec's enterprise_code and
--        cycle_anchor_date reuse the existing enterprise_key / reference_date
--        columns (aliased at the SQL layer in includes/dashboard_sync.php)
--        so the intelligence engine and the sync engine never disagree.
--   3. farmer_daily_tasks            NEW — materialized daily checklist and
--        the single source of truth read by farmer_dashboard.php,
--        calendar.php (FullCalendar feed) and notifications.php deep-links.
--
-- Key types are signed INT to match the existing users / farms / farm_crops
-- primary keys (UNSIGNED keys would refuse the foreign keys below).
-- Run with: php run_migration.php database/migrations/2026_12_setup_wizard_sync.sql
-- ============================================================================

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------------
-- 1. Setup lifecycle columns on farmer_intelligence_profiles
-- ---------------------------------------------------------------------------
SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'farmer_intelligence_profiles' AND COLUMN_NAME = 'primary_farm_id');
SET @s := IF(@i = 0, 'ALTER TABLE farmer_intelligence_profiles ADD COLUMN primary_farm_id INT NULL', 'SELECT "primary_farm_id exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'farmer_intelligence_profiles' AND COLUMN_NAME = 'setup_current_step');
SET @s := IF(@i = 0, 'ALTER TABLE farmer_intelligence_profiles ADD COLUMN setup_current_step TINYINT UNSIGNED NOT NULL DEFAULT 1', 'SELECT "setup_current_step exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'farmer_intelligence_profiles' AND COLUMN_NAME = 'setup_completed_at');
SET @s := IF(@i = 0, 'ALTER TABLE farmer_intelligence_profiles ADD COLUMN setup_completed_at DATETIME NULL DEFAULT NULL', 'SELECT "setup_completed_at exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'farmer_intelligence_profiles' AND COLUMN_NAME = 'last_synced_at');
SET @s := IF(@i = 0, 'ALTER TABLE farmer_intelligence_profiles ADD COLUMN last_synced_at DATETIME NULL DEFAULT NULL', 'SELECT "last_synced_at exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM information_schema.STATISTICS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'farmer_intelligence_profiles' AND INDEX_NAME = 'idx_setup_completed');
SET @s := IF(@i = 0, 'CREATE INDEX idx_setup_completed ON farmer_intelligence_profiles (setup_completed_at)', 'SELECT "idx_setup_completed exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 2. Dashboard-sync columns on enterprise_stage_states
-- ---------------------------------------------------------------------------
SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enterprise_stage_states' AND COLUMN_NAME = 'user_id');
SET @s := IF(@i = 0, 'ALTER TABLE enterprise_stage_states ADD COLUMN user_id INT NULL', 'SELECT "ess user_id exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enterprise_stage_states' AND COLUMN_NAME = 'enterprise_category');
SET @s := IF(@i = 0, 'ALTER TABLE enterprise_stage_states ADD COLUMN enterprise_category ENUM(''cereals_staples'',''horticulture'',''tree_perennial'',''livestock_poultry'') NULL', 'SELECT "enterprise_category exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enterprise_stage_states' AND COLUMN_NAME = 'anchor_type');
SET @s := IF(@i = 0, 'ALTER TABLE enterprise_stage_states ADD COLUMN anchor_type ENUM(''planting'',''calving'',''batch_start'',''manual_stage'') NOT NULL DEFAULT ''manual_stage''', 'SELECT "anchor_type exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enterprise_stage_states' AND COLUMN_NAME = 'next_recommended_action');
SET @s := IF(@i = 0, 'ALTER TABLE enterprise_stage_states ADD COLUMN next_recommended_action VARCHAR(255) NULL DEFAULT NULL', 'SELECT "next_recommended_action exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM information_schema.STATISTICS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enterprise_stage_states' AND INDEX_NAME = 'idx_ess_user_farm');
SET @s := IF(@i = 0, 'CREATE INDEX idx_ess_user_farm ON enterprise_stage_states (user_id, farm_id)', 'SELECT "idx_ess_user_farm exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Backfill user_id from the owning farm (ownership is always via farms.user_id).
-- Guarded: runs only when both the table and the new column exist.
SET @t := (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enterprise_stage_states');
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enterprise_stage_states' AND COLUMN_NAME = 'user_id');
SET @s := IF(@t = 1 AND @c = 1, 'UPDATE enterprise_stage_states ess INNER JOIN farms f ON f.id = ess.farm_id SET ess.user_id = f.user_id WHERE ess.user_id IS NULL', 'SELECT "ess user_id backfill skipped"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 3. Daily Actionable Checklist Tasks (single source of truth)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS farmer_daily_tasks (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  farm_id INT NOT NULL,
  enterprise_id INT NULL,
  task_date DATE NOT NULL,
  title VARCHAR(180) NOT NULL,
  guidance_note TEXT NULL,
  task_source ENUM('stage_engine', 'weather_advisory', 'setup_nudge', 'custom_objective') NOT NULL DEFAULT 'stage_engine',
  priority ENUM('high', 'normal', 'low') NOT NULL DEFAULT 'normal',
  is_completed TINYINT(1) NOT NULL DEFAULT 0,
  completed_at DATETIME NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_daily_task_dedup (user_id, farm_id, task_date, title),
  KEY idx_user_date (user_id, task_date),
  CONSTRAINT fk_fdt_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_fdt_farm FOREIGN KEY (farm_id) REFERENCES farms (id) ON DELETE CASCADE,
  CONSTRAINT fk_fdt_enterprise FOREIGN KEY (enterprise_id) REFERENCES farm_crops (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 7. VERIFICATION (run these SELECTs after the script finishes)
-- ============================================================================

SELECT 'required_tables' AS check_name, COUNT(*) AS found,
       (SELECT COUNT(*) FROM (
           SELECT 'onboarding_phone_locks' AS table_name UNION ALL
           SELECT 'onboarding_records' UNION ALL
           SELECT 'onboarding_unlock_limits' UNION ALL
           SELECT 'farms' UNION ALL
           SELECT 'farm_locations' UNION ALL
           SELECT 'farm_crops' UNION ALL
           SELECT 'farm_activities' UNION ALL
           SELECT 'farmer_onboarding_progress' UNION ALL
           SELECT 'farmer_intelligence_profiles' UNION ALL
           SELECT 'enterprise_stage_states' UNION ALL
           SELECT 'farmer_daily_tasks'
       ) required) AS expected
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('onboarding_phone_locks','onboarding_records','onboarding_unlock_limits',
                     'farms','farm_locations','farm_crops','farm_activities',
                     'farmer_onboarding_progress','farmer_intelligence_profiles',
                     'enterprise_stage_states','farmer_daily_tasks');

SELECT 'required_columns' AS check_name, COUNT(*) AS found,
       (SELECT COUNT(*) FROM (
           SELECT 'users.phone_identity' AS column_name UNION ALL
           SELECT 'users.email_identity' UNION ALL
           SELECT 'farmer_profiles.farmer_id' UNION ALL
           SELECT 'farmer_profiles.farmer_id_ciphertext' UNION ALL
           SELECT 'onboarding_records.farmer_id' UNION ALL
           SELECT 'onboarding_records.farmer_id_ciphertext' UNION ALL
           SELECT 'onboarding_records.claim_attempts' UNION ALL
           SELECT 'onboarding_records.claimed_by_user_id' UNION ALL
           SELECT 'farmer_intelligence_profiles.primary_farm_id' UNION ALL
           SELECT 'farmer_intelligence_profiles.setup_current_step' UNION ALL
           SELECT 'farmer_intelligence_profiles.setup_completed_at' UNION ALL
           SELECT 'farmer_intelligence_profiles.last_synced_at' UNION ALL
           SELECT 'enterprise_stage_states.user_id' UNION ALL
           SELECT 'enterprise_stage_states.enterprise_category' UNION ALL
           SELECT 'enterprise_stage_states.anchor_type' UNION ALL
           SELECT 'enterprise_stage_states.next_recommended_action'
       ) required) AS expected
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND (TABLE_NAME, COLUMN_NAME) IN (
      ('users','phone_identity'), ('users','email_identity'),
      ('farmer_profiles','farmer_id'), ('farmer_profiles','farmer_id_ciphertext'),
      ('onboarding_records','farmer_id'), ('onboarding_records','farmer_id_ciphertext'),
      ('onboarding_records','claim_attempts'),
      ('onboarding_records','claimed_by_user_id'),
      ('farmer_intelligence_profiles','primary_farm_id'),
      ('farmer_intelligence_profiles','setup_current_step'),
      ('farmer_intelligence_profiles','setup_completed_at'),
      ('farmer_intelligence_profiles','last_synced_at'),
      ('enterprise_stage_states','user_id'),
      ('enterprise_stage_states','enterprise_category'),
      ('enterprise_stage_states','anchor_type'),
      ('enterprise_stage_states','next_recommended_action')
  );

-- Expected: found = expected (11 tables and 16 columns).

-- ===== END 2026_12_onboarding_repair.sql =====

-- ===== BEGIN 2026_12_marketplace_store.sql =====
-- VAYUMA Marketplace — online store completion (2026-12-13 spec: VAYUMA_MARKETPLACE_SPEC.md)
-- Additive only (spec rule 5): new mp_* tables + category top-up. Nothing
-- existing is altered or dropped. TiDB / MySQL compatible:
--   * utf8mb4, AUTO_INCREMENT primary keys
--   * no FOREIGN KEY constraints (relationships enforced in code, spec §6)
--   * CREATE TABLE IF NOT EXISTS everywhere — safe to re-run
-- Apply in the TiDB SQL editor (starts with USE vayuma_db) or via mysql client.

USE vayuma_db;

-- 1) Seller / shop profile (spec §6). One per user; created on first listing.
CREATE TABLE IF NOT EXISTS mp_seller_profiles (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL UNIQUE,
  shop_name VARCHAR(120) NOT NULL,
  bio VARCHAR(500) NULL,
  phone VARCHAR(20) NOT NULL,
  whatsapp VARCHAR(20) NULL,
  county VARCHAR(60) NOT NULL,
  town VARCHAR(80) NULL,
  logo_url VARCHAR(255) NULL,
  is_verified TINYINT(1) NOT NULL DEFAULT 0,
  rating_avg DECIMAL(3,2) NOT NULL DEFAULT 0,
  rating_count INT NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2) Orders (spec §6/§8): Request-to-Buy engine with price snapshot,
--    order_code, fulfilment and the pending/accepted/declined/completed/
--    cancelled state machine. Listings stay in produce_listings (existing
--    store table) — listing_id references produce_listings.id.
CREATE TABLE IF NOT EXISTS mp_orders (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  order_code VARCHAR(16) NOT NULL UNIQUE,
  listing_id BIGINT UNSIGNED NOT NULL,
  buyer_id BIGINT UNSIGNED NOT NULL,
  seller_id BIGINT UNSIGNED NOT NULL,
  quantity DECIMAL(10,2) NOT NULL,
  unit_price DECIMAL(10,2) NOT NULL,
  total_amount DECIMAL(12,2) NOT NULL,
  unit VARCHAR(30) NOT NULL DEFAULT 'kg',
  fulfilment ENUM('pickup','delivery') NOT NULL DEFAULT 'pickup',
  delivery_address VARCHAR(255) NULL,
  buyer_note VARCHAR(300) NULL,
  status ENUM('pending','accepted','declined','completed','cancelled') NOT NULL DEFAULT 'pending',
  payment_status ENUM('unpaid','paid','refunded') NOT NULL DEFAULT 'unpaid',
  payment_method ENUM('cash','mpesa') NOT NULL DEFAULT 'cash',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_seller_status (seller_id, status),
  INDEX idx_buyer (buyer_id, status),
  INDEX idx_listing (listing_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3) Per-listing store extras (spec §7.8 optional fields) — 1:1 with
--    produce_listings.id (kept separate so no existing table is altered).
CREATE TABLE IF NOT EXISTS mp_listing_meta (
  listing_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  min_order_qty DECIMAL(10,2) NOT NULL DEFAULT 1,
  delivery_option ENUM('pickup','delivery','both') NOT NULL DEFAULT 'pickup',
  is_organic TINYINT(1) NOT NULL DEFAULT 0,
  views INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4) Extra listing photos (spec §6/§7.4) — produce_listings.image stays the
--    cover for compatibility; this table powers the detail gallery.
CREATE TABLE IF NOT EXISTS mp_listing_images (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  listing_id BIGINT UNSIGNED NOT NULL,
  image_url VARCHAR(255) NOT NULL,
  thumb_url VARCHAR(255) NULL,
  sort_order TINYINT NOT NULL DEFAULT 0,
  INDEX idx_listing (listing_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5) Reports / moderation (spec §14).
CREATE TABLE IF NOT EXISTS mp_reports (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  listing_id BIGINT UNSIGNED NOT NULL,
  reporter_id BIGINT UNSIGNED NOT NULL,
  reason VARCHAR(60) NOT NULL,
  details VARCHAR(300) NULL,
  status ENUM('open','reviewed','actioned') NOT NULL DEFAULT 'open',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_status (status),
  INDEX idx_listing (listing_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6) In-app notifications (spec §15 MVP): new order, order status changes.
CREATE TABLE IF NOT EXISTS mp_notifications (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  type VARCHAR(40) NOT NULL,
  message VARCHAR(255) NOT NULL,
  link VARCHAR(255) NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_user_read (user_id, is_read)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7) M-Pesa (Phase 2, spec §11): Daraja STK Push receipts. Created now so
--    the payment callback lands in a real table later; keys stay in env vars.
CREATE TABLE IF NOT EXISTS mp_payments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT UNSIGNED NOT NULL,
  merchant_request_id VARCHAR(64) NULL,
  checkout_request_id VARCHAR(64) NULL,
  mpesa_receipt_number VARCHAR(32) NULL,
  phone VARCHAR(20) NULL,
  amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  status ENUM('pending','success','failed') NOT NULL DEFAULT 'pending',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_order (order_id),
  INDEX idx_checkout (checkout_request_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8) Category top-up (spec §6 seed list) — idempotent via slug.
INSERT IGNORE INTO produce_categories (name, slug, description, color_hex, sort_order) VALUES
  ('Vegetables', 'vegetables', 'Leafy greens, tomatoes, onions, cabbage, kale and other vegetables.', '#0a8746', 2),
  ('Fruits', 'fruits', 'Mangoes, oranges, bananas, avocados, pineapples and other fruits.', '#0b9950', 3),
  ('Cereals & Grains', 'cereals-grains', 'Maize, wheat, rice, sorghum, millet and other cereal crops.', '#247a3b', 1),
  ('Legumes', 'legumes', 'Beans, green grams, groundnuts, pigeon peas and other pulses.', '#2f7a3a', 4),
  ('Tubers & Roots', 'tubers-roots', 'Potatoes, sweet potatoes, cassava, yams and arrowroot.', '#7a5c2e', 5),
  ('Dairy', 'dairy', 'Milk, yoghurt, cheese and other dairy produce.', '#3d6e8f', 6),
  ('Eggs & Poultry', 'eggs-poultry', 'Chicken, eggs, ducks and other poultry products.', '#8f6b3d', 7),
  ('Livestock', 'livestock', 'Cattle, goats, sheep and other live animals.', '#6b4f2e', 8),
  ('Fish', 'fish', 'Fresh and dried fish from farms and lakes.', '#2e6b7a', 9),
  ('Honey', 'honey', 'Raw and processed honey and bee products.', '#a5771b', 10),
  ('Spices & Herbs', 'herbs-spices', 'Coriander, chillies, garlic, ginger, mint and spices.', '#4b7a2e', 11),
  ('Seeds & Seedlings', 'seeds-seedlings', 'Certified seeds, seedlings, cuttings and planting material.', '#247a3b', 12),
  ('Flowers', 'flowers', 'Cut flowers, ornamentals and seedlings.', '#8f3d6e', 13),
  ('Farm Inputs', 'farm-inputs', 'Fertilizers, tools, irrigation equipment and other inputs.', '#5c5c5c', 14);

-- ===== END 2026_12_marketplace_store.sql =====

-- ===== BEGIN subscription_billing_hardening.sql =====
-- Apply after subscriptions.sql, paystack_subscriptions.sql, and
-- paystack_provider_separation.sql.
-- Adds a durable Paystack reference and an explicit manual approval state for
-- negotiated memberships without changing existing M-Pesa payment records.

USE vayuma_db;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subscription_payments'
     AND COLUMN_NAME='paystack_reference')=0,
  'ALTER TABLE subscription_payments ADD COLUMN paystack_reference VARCHAR(100) NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

UPDATE subscription_payments
SET status='failed',
    result_description=COALESCE(result_description, 'Legacy Paystack checkout superseded during subscription migration.')
WHERE payment_method='paystack'
  AND status='pending'
  AND paystack_reference IS NULL;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subscription_payments'
     AND COLUMN_NAME='billing_interval')=0,
  'ALTER TABLE subscription_payments ADD COLUMN billing_interval VARCHAR(20) NOT NULL DEFAULT \'monthly\'',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subscription_payments'
     AND COLUMN_NAME='paystack_authorization_url')=0,
  'ALTER TABLE subscription_payments ADD COLUMN paystack_authorization_url VARCHAR(500) NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subscription_payments'
     AND COLUMN_NAME='subscription_expires_at')=0,
  'ALTER TABLE subscription_payments ADD COLUMN subscription_expires_at DATETIME NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subscription_payments'
     AND INDEX_NAME='uq_subscription_paystack_reference')=0,
  'ALTER TABLE subscription_payments ADD UNIQUE KEY uq_subscription_paystack_reference (paystack_reference)',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='user_subscriptions'
     AND COLUMN_NAME='negotiated_approved')=0,
  'ALTER TABLE user_subscriptions ADD COLUMN negotiated_approved TINYINT(1) NOT NULL DEFAULT 0',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='user_subscriptions'
     AND COLUMN_NAME='negotiated_approved_by')=0,
  'ALTER TABLE user_subscriptions ADD COLUMN negotiated_approved_by INT NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='user_subscriptions'
     AND COLUMN_NAME='negotiated_approved_at')=0,
  'ALTER TABLE user_subscriptions ADD COLUMN negotiated_approved_at DATETIME NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ===== END subscription_billing_hardening.sql =====

-- ===== BEGIN paystack_provider_separation.sql =====
-- VAYUMA Paystack + M-Pesa provider separation migration.
-- Adds payment_provider to user_subscriptions so each provider owns its own
-- subscription state and cannot silently overwrite the other.
--
-- Precedence rule (documented):
--   A provider's webhook may update user_subscriptions only when:
--     payment_provider IS NULL          (first-ever activation)
--   OR payment_provider = 'this provider'  (same provider renewing)
--   OR status = 'expired' / expires_at <= NOW()
--                                      (expired subscriptions can switch providers)
--   When activating, the provider sets payment_provider = 'itself'.

USE vayuma_db;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='user_subscriptions' AND COLUMN_NAME='payment_provider')=0,
  'ALTER TABLE user_subscriptions ADD COLUMN payment_provider ENUM(\'mpesa\',\'paystack\') NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='user_subscriptions' AND INDEX_NAME='idx_payment_provider')=0,
  'CREATE INDEX idx_payment_provider ON user_subscriptions (payment_provider)',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Prevent duplicate pending Paystack payments for the same subscription
-- Uses a generated column (MySQL doesn't support partial indexes)
UPDATE subscription_payments older
JOIN subscription_payments newer
  ON newer.subscription_id=older.subscription_id
 AND newer.payment_method='paystack'
 AND newer.status='pending'
 AND (newer.created_at>older.created_at
      OR (newer.created_at=older.created_at AND newer.id>older.id))
SET older.status='failed',
    older.result_description=COALESCE(older.result_description, 'Superseded by a newer pending Paystack checkout.')
WHERE older.payment_method='paystack'
  AND older.status='pending';

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subscription_payments' AND COLUMN_NAME='pending_paystack_flag')=0,
  'ALTER TABLE subscription_payments ADD COLUMN pending_paystack_flag TINYINT(1) AS (CASE WHEN payment_method=''paystack'' AND status=''pending'' THEN 1 ELSE NULL END) VIRTUAL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subscription_payments' AND INDEX_NAME='uq_pending_paystack')=0,
  'ALTER TABLE subscription_payments ADD UNIQUE KEY uq_pending_paystack (subscription_id, pending_paystack_flag)',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ===== END paystack_provider_separation.sql =====

-- ===== BEGIN paystack_manual_renewal.sql =====
-- One-time subscription terms only: prevent automatic renewals for every plan.
-- Run after paystack_subscriptions.sql has added user_subscriptions.auto_renew.
ALTER TABLE user_subscriptions
  MODIFY COLUMN auto_renew TINYINT(1) NOT NULL DEFAULT 0;

UPDATE user_subscriptions
SET auto_renew = 0
WHERE auto_renew <> 0;

-- ===== END paystack_manual_renewal.sql =====

-- ===== BEGIN paystack_marketplace_split.sql =====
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

-- ===== END paystack_marketplace_split.sql =====

-- Verification queries (review expected tables/columns and empty/non-empty payment states).
SELECT TABLE_NAME FROM information_schema.TABLES
WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (
 'farmer_profiles','buyer_profiles','consumer_profiles','stakeholder_profiles',
 'onboarding_records','onboarding_phone_locks','onboarding_unlock_limits',
 'subscription_plans','user_subscriptions','subscription_payments',
 'subscription_status_history','mp_seller_profiles','mp_orders','mp_paystack_payments',
 'mp_seller_paystack_audit','mp_paystack_events'
) ORDER BY TABLE_NAME;
SELECT COLUMN_NAME,COLUMN_DEFAULT,IS_NULLABLE FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='user_subscriptions'
AND COLUMN_NAME IN ('auto_renew','has_used_trial','trial_started_at','trial_ends_at');
SELECT status,COUNT(*) AS row_count FROM mp_paystack_payments GROUP BY status ORDER BY status;
SELECT paystack_subaccount_status,COUNT(*) AS seller_count FROM mp_seller_profiles GROUP BY paystack_subaccount_status ORDER BY paystack_subaccount_status;
