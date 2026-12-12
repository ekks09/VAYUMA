-- VAYUMA: Staff Access account administration.
-- Adds the tables behind staff_accounts.php:
--   user_account_flags         test-account flag, admin note, last deactivation reason
--   account_admin_audit        one row for every admin action (who, whom, what, when)
--   staff_admin_unlock_limits  attempt limit for the separate admin passphrase
--                              (VAYUMA_STAFF_ADMIN_KEY), 5 tries per 15 minutes
-- Deactivation itself needs no column: the app prefixes the stored password
-- hash, which blocks sign-in and ends open sessions (see includes/account_admin.php).
-- Idempotent: CREATE TABLE IF NOT EXISTS only. Safe to re-run. Nothing is dropped.
-- account_admin_audit has no foreign key on target_user_id, on purpose: the log
-- must survive the deletion of a test account.

USE vayuma_db;

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS user_account_flags (
  user_id INT NOT NULL,
  is_test TINYINT(1) NOT NULL DEFAULT 0,
  admin_note VARCHAR(255) DEFAULT NULL,
  deactivated_reason VARCHAR(255) DEFAULT NULL,
  updated_by INT DEFAULT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id),
  KEY idx_user_account_flags_test (is_test),
  CONSTRAINT fk_user_account_flags_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS account_admin_audit (
  id BIGINT NOT NULL AUTO_INCREMENT,
  actor_user_id INT NOT NULL,
  target_user_id INT NOT NULL,
  action VARCHAR(40) NOT NULL,
  detail VARCHAR(500) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_account_admin_audit_target (target_user_id, created_at),
  KEY idx_account_admin_audit_actor (actor_user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS staff_admin_unlock_limits (
  user_id INT NOT NULL,
  failures INT NOT NULL DEFAULT 0,
  window_started_at DATETIME NOT NULL,
  PRIMARY KEY (user_id),
  CONSTRAINT fk_staff_admin_unlock_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
