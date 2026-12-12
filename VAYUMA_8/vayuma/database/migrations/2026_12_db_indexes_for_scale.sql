-- VAYUMA: Database indexes for scale.
-- Adds the indexes that auth, subscription, marketplace and admin queries
-- depend on. Idempotent: safe to re-run. Nothing is dropped.
--
-- TiDB / MySQL have no CREATE INDEX IF NOT EXISTS, so each index is guarded
-- by an information_schema check inside a PREPARE/EXECUTE block.

USE vayuma_db;

SET NAMES utf8mb4;

-- users(phone_identity) — login and registration lookups.
SET @i := (SELECT COUNT(*) FROM information_schema.statistics
           WHERE table_schema = DATABASE() AND table_name = 'users' AND index_name = 'idx_users_phone_identity');
SET @s := IF(@i = 0, 'CREATE INDEX idx_users_phone_identity ON users (phone_identity)', 'SELECT "idx_users_phone_identity exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- users(email_identity) — email login and password-reset lookups.
SET @i := (SELECT COUNT(*) FROM information_schema.statistics
           WHERE table_schema = DATABASE() AND table_name = 'users' AND index_name = 'idx_users_email_identity');
SET @s := IF(@i = 0, 'CREATE INDEX idx_users_email_identity ON users (email_identity)', 'SELECT "idx_users_email_identity exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- onboarding_records(phone_identity) — claim lookups.
SET @i := (SELECT COUNT(*) FROM information_schema.statistics
           WHERE table_schema = DATABASE() AND table_name = 'onboarding_records' AND index_name = 'idx_onboarding_records_phone');
SET @s := IF(@i = 0, 'CREATE INDEX idx_onboarding_records_phone ON onboarding_records (phone_identity)', 'SELECT "idx_onboarding_records_phone exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- user_subscriptions(user_id, status) — subscription lookups per member.
SET @i := (SELECT COUNT(*) FROM information_schema.statistics
           WHERE table_schema = DATABASE() AND table_name = 'user_subscriptions' AND index_name = 'idx_user_subscriptions_user_status');
SET @s := IF(@i = 0, 'CREATE INDEX idx_user_subscriptions_user_status ON user_subscriptions (user_id, status)', 'SELECT "idx_user_subscriptions_user_status exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- subscription_payments(user_id, status) — receipt history per member.
SET @i := (SELECT COUNT(*) FROM information_schema.statistics
           WHERE table_schema = DATABASE() AND table_name = 'subscription_payments' AND index_name = 'idx_subscription_payments_user_status');
SET @s := IF(@i = 0, 'CREATE INDEX idx_subscription_payments_user_status ON subscription_payments (user_id, status)', 'SELECT "idx_subscription_payments_user_status exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- sms_messages(phone_number, created_at) — SMS cleanup and per-user lookups.
SET @i := (SELECT COUNT(*) FROM information_schema.statistics
           WHERE table_schema = DATABASE() AND table_name = 'sms_messages' AND index_name = 'idx_sms_messages_phone_created');
SET @s := IF(@i = 0, 'CREATE INDEX idx_sms_messages_phone_created ON sms_messages (phone_number, created_at)', 'SELECT "idx_sms_messages_phone_created exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- farms(user_id) — farmer dashboard farm lists.
SET @i := (SELECT COUNT(*) FROM information_schema.statistics
           WHERE table_schema = DATABASE() AND table_name = 'farms' AND index_name = 'idx_farms_user_id');
SET @s := IF(@i = 0, 'CREATE INDEX idx_farms_user_id ON farms (user_id)', 'SELECT "idx_farms_user_id exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- farm_crops(farm_id) — crop/enterprise lookups per farm.
SET @i := (SELECT COUNT(*) FROM information_schema.statistics
           WHERE table_schema = DATABASE() AND table_name = 'farm_crops' AND index_name = 'idx_farm_crops_farm_id');
SET @s := IF(@i = 0, 'CREATE INDEX idx_farm_crops_farm_id ON farm_crops (farm_id)', 'SELECT "idx_farm_crops_farm_id exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- produce_listings(farmer_id, status) — marketplace listings per farmer.
SET @i := (SELECT COUNT(*) FROM information_schema.statistics
           WHERE table_schema = DATABASE() AND table_name = 'produce_listings' AND index_name = 'idx_produce_listings_farmer_status');
SET @s := IF(@i = 0, 'CREATE INDEX idx_produce_listings_farmer_status ON produce_listings (farmer_id, status)', 'SELECT "idx_produce_listings_farmer_status exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- password_reset_tokens(user_id, token_hash) — reset token lookups.
SET @i := (SELECT COUNT(*) FROM information_schema.statistics
           WHERE table_schema = DATABASE() AND table_name = 'password_reset_tokens' AND index_name = 'idx_password_reset_tokens_user');
SET @s := IF(@i = 0, 'CREATE INDEX idx_password_reset_tokens_user ON password_reset_tokens (user_id)', 'SELECT "idx_password_reset_tokens_user exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- auth_rate_limits table — IP and identity-based rate limits for auth endpoints.
CREATE TABLE IF NOT EXISTS auth_rate_limits (
  id INT NOT NULL AUTO_INCREMENT,
  scope VARCHAR(20) NOT NULL,
  subject_hash CHAR(64) NOT NULL,
  window_started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  attempts INT NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  UNIQUE KEY uk_auth_rate_limits_scope_subject (scope, subject_hash),
  KEY idx_auth_rate_limits_window (window_started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
