-- =============================================================================
-- VAYUMA SQL UPDATE PACK — 21: OTP + password-reset tables (safe top-up)
-- =============================================================================
-- Everything the T17/T18/T21/T23 mail flows need. Fully idempotent — safe to
-- run even when some tables/columns already exist (the user-visible rule for
-- this pack). Nothing is dropped except a legacy password_reset_tokens shape
-- that lacks `used_at` (those rows are short-lived links only; outstanding old
-- links simply stop working).
--
-- Matches vayuma/includes/otp.php + vayuma/includes/password_recovery.php:
--   otp_codes(email_hash, purpose, code_hash, expires_at, used_at, request_ip)
--   otp_rate_limits(subject_hash, window_started_at, attempts)
--   password_reset_tokens(id, user_id, email_snapshot, token_hash, expires_at,
--                         request_ip, used_at, created_at)
--   password_reset_limits(scope, subject_hash, window_started_at, attempts)
-- Requires users(id) INT. Run after identity_and_onboarding.sql.
-- =============================================================================

USE vayuma_db;

SET NAMES utf8mb4;

-- 1) Replace a legacy password_reset_tokens only if it exists AND lacks used_at.
SET @legacy := (SELECT COUNT(*) FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'password_reset_tokens');
SET @modern := (SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'password_reset_tokens' AND COLUMN_NAME = 'used_at');
SET @s := IF(@legacy > 0 AND @modern = 0, 'DROP TABLE password_reset_tokens', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- 2) Email OTP (sha256 of the 6-digit code only; single use; TTL set by the app).
CREATE TABLE IF NOT EXISTS otp_codes (
  id INT NOT NULL AUTO_INCREMENT,
  email_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  purpose VARCHAR(20) NOT NULL DEFAULT 'password_reset',
  code_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  request_ip VARCHAR(45) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_otp_codes_email_purpose (email_hash, purpose),
  KEY idx_otp_codes_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS otp_rate_limits (
  id INT NOT NULL AUTO_INCREMENT,
  subject_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  window_started_at DATETIME NOT NULL,
  attempts INT NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uk_otp_rate_limits_subject (subject_hash),
  KEY idx_otp_rate_limits_window (window_started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3) Single-use hashed reset tokens (45-minute TTL enforced in app code).
CREATE TABLE IF NOT EXISTS password_reset_tokens (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  email_snapshot VARCHAR(190) NOT NULL,
  token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  request_ip VARCHAR(45) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_prt_token (token_hash),
  KEY idx_prt_user (user_id, id),
  KEY idx_prt_email (email_snapshot, id),
  KEY idx_prt_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4) Shared request-rate limit (per scope: 'email' / 'phone').
CREATE TABLE IF NOT EXISTS password_reset_limits (
  id INT NOT NULL AUTO_INCREMENT,
  scope VARCHAR(12) NOT NULL DEFAULT 'email',
  subject_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  window_started_at DATETIME NOT NULL,
  attempts INT NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uk_prl_scope_subject (scope, subject_hash),
  KEY idx_prl_window (window_started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Verification:
SELECT COUNT(*) AS otp_ready FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('otp_codes','otp_rate_limits','password_reset_tokens','password_reset_limits');  -- expect 4
