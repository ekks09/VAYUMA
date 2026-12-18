-- ============================================================================
-- VAYUMA — TiDB Admin & Staff Management Migration
-- Copy-paste this entire block into your TiDB SQL client (phpMyAdmin, TiDB
-- Cloud console, or any MySQL-compatible client).
--
-- What it does:
--   1. Creates staff account admin tables (idempotent — safe to re-run)
--   2. Adds is_staff flag to users table (marks staff-exempt accounts)
--   3. Provides example UPDATE statements to promote/demote staff
--   4. No data is dropped; existing tables are preserved
-- ============================================================================

USE vayuma_db;

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------------
-- 1) STAFF ACCOUNT ADMIN TABLES
--    Required by staff_accounts.php for: audit log, test flags, admin notes,
--    deactivation reasons, and admin passphrase attempt limits.
-- ---------------------------------------------------------------------------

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

-- ---------------------------------------------------------------------------
-- 2) is_staff COLUMN ON USERS TABLE
--    Optional but recommended: explicitly marks an account as staff so the
--    subscription exemption in subscription_lib.php can use it directly
--    instead of relying only on session state.
-- ---------------------------------------------------------------------------

ALTER TABLE users
  ADD COLUMN IF NOT EXISTS is_staff TINYINT(1) NOT NULL DEFAULT 0
  AFTER role;

CREATE INDEX IF NOT EXISTS idx_users_is_staff ON users (is_staff);

-- ---------------------------------------------------------------------------
-- 3) EXAMPLE: PROMOTE YOURSELF TO STAFF
--    Replace <your_user_id> with your actual user ID from the users table.
--    Run: SELECT id, full_name, email, role FROM users WHERE email = 'your@email.com';
-- ---------------------------------------------------------------------------

-- UPDATE users SET is_staff = 1 WHERE id = <your_user_id>;

-- ---------------------------------------------------------------------------
-- 4) EXAMPLE: PROMOTE ANOTHER ACCOUNT TO STAFF
-- ---------------------------------------------------------------------------

-- UPDATE users SET is_staff = 1 WHERE id = <target_user_id>;

-- ---------------------------------------------------------------------------
-- 5) EXAMPLE: REMOVE STAFF STATUS (back to regular subscriber)
-- ---------------------------------------------------------------------------

-- UPDATE users SET is_staff = 0 WHERE id = <target_user_id>;

-- ---------------------------------------------------------------------------
-- 6) EXAMPLE: SET SITE ADMIN (for config/admin.php allow-list)
--    Add your user ID to config/admin.php $ADMIN_USER_IDS array, or set
--    VAYUMA_ADMIN_USER_IDS environment variable with comma-separated IDs.
-- ---------------------------------------------------------------------------

-- Example: your user ID is 42
-- In config/admin.php:  $ADMIN_USER_IDS = [42];
-- Or env var:          VAYUMA_ADMIN_USER_IDS=42

-- ---------------------------------------------------------------------------
-- 7) VERIFICATION QUERIES
-- ---------------------------------------------------------------------------

-- See all staff accounts:
-- SELECT id, full_name, email, role, is_staff FROM users WHERE is_staff = 1;

-- See all accounts with roles:
-- SELECT id, full_name, email, role FROM users ORDER BY role, id;

-- See audit log of admin actions:
-- SELECT * FROM account_admin_audit ORDER BY created_at DESC LIMIT 50;

-- See test accounts:
-- SELECT u.id, u.full_name, u.email, f.admin_note
-- FROM users u JOIN user_account_flags f ON f.user_id = u.id
-- WHERE f.is_test = 1;

-- ============================================================================
