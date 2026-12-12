-- VAYUMA: Email OTP (one-time password) tables for password reset.
--
-- Adds otp_codes: 6-digit codes sent by email for password reset and other
-- email-verified actions. Idempotent: safe to re-run. Nothing is dropped.
--
-- Code lifecycle:
--   - generated as a 6-digit numeric code;
--   - only sha256(code) is stored, never the plain code;
--   - single use (used_at set when consumed);
--   - expires after VAYUMA_OTP_TTL_MINUTES (default 10);
--   - requesting a new code voids previous unused codes for the same email.

USE vayuma_db;

SET NAMES utf8mb4;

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

-- Rate-limit for OTP requests (per email hash, per hour). Stores only a hash.
-- Schema matches the existing password_reset_limits table.
CREATE TABLE IF NOT EXISTS otp_rate_limits (
  id INT NOT NULL AUTO_INCREMENT,
  subject_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  window_started_at DATETIME NOT NULL,
  attempts INT NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uk_otp_rate_limits_subject (subject_hash),
  KEY idx_otp_rate_limits_window (window_started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
