-- VAYUMA: Control Room console (2026-12-22).
--
-- The operator asked for a dashboard that can actually run the platform: edit any
-- account, change categories, activate a subscription after a payment failure, add
-- produce with its photo to the marketplace, and see who is online — members, staff,
-- and each staff account's onboarding progress.
--
-- Everything here is additive. Nothing is dropped, nothing is rewritten.
-- Every statement is guarded (CREATE TABLE IF NOT EXISTS, information_schema checks before
-- each ALTER), so re-running the file is a no-op instead of a 'Duplicate column name' error.
-- Nothing is dropped or rewritten: the console only adds state.

USE vayuma_db;

SET NAMES utf8mb4;

-- ── marketplace images that survive a Render restart ───────────────────────────
-- produce_listings.image is a VARCHAR path, and files written to Render's disk are
-- deleted at the next spin-down — the same defect that emptied Community photos.
-- The Control Room therefore stores the bytes here, exactly like community_post_media,
-- and serves them through produce_image.php?id=N.
CREATE TABLE IF NOT EXISTS produce_media (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  listing_id INT NULL,                          -- produce_listings.id, back-filled on create
  blob_bytes LONGBLOB NOT NULL,
  mime VARCHAR(40) NOT NULL DEFAULT 'image/jpeg',
  byte_length INT NOT NULL DEFAULT 0,
  content_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  width SMALLINT UNSIGNED NULL,
  height SMALLINT UNSIGNED NULL,
  alt_text VARCHAR(160) NULL,
  created_by INT NULL,                          -- users.id of the admin who uploaded it
  storage_driver VARCHAR(20) NOT NULL DEFAULT 'tidb_blob',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_produce_media_listing (listing_id),
  KEY idx_produce_media_sha (content_sha256)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── every Control Room action, one row each ────────────────────────────────────
-- account_admin_audit already covers Staff Access account administration; this table
-- covers the console's bulkier operations (subscription activation, listing creation,
-- account merge, category changes) where the subject is not a user id.
CREATE TABLE IF NOT EXISTS admin_console_audit (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  actor_user_id INT NOT NULL,
  actor_name VARCHAR(100) NULL,
  action VARCHAR(48) NOT NULL,
  subject_type VARCHAR(32) NOT NULL,             -- user | subscription | listing | category | circle
  subject_id BIGINT NULL,
  summary VARCHAR(500) NOT NULL DEFAULT '',       -- human-readable, shown in the Control Room
  before_json TEXT NULL,
  after_json TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_admin_console_actor (actor_user_id, created_at),
  KEY idx_admin_console_subject (subject_type, subject_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── staff designation the operator controls ────────────────────────────────────
-- Today "staff" is implicit: whoever appears in onboarding_records.onboarded_by_user_id,
-- plus the env allow-list in config/admin.php, plus a 30-minute passphrase unlock.
-- There is no per-account switch an admin can flip. user_account_flags is the table the
-- app already treats as admin-owned state, so the flag lives there rather than on users.
--
-- Guarded through information_schema (the same pattern 002_core_workflows.sql uses) because
-- MySQL 8 rejects ADD COLUMN IF NOT EXISTS while TiDB accepts it — this way one file runs on
-- either engine, twice if you need to.
SET @vayuma_ac_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_account_flags' AND COLUMN_NAME = 'is_staff');
SET @vayuma_ac_ddl := IF(@vayuma_ac_col > 0, 'SELECT 1',
  'ALTER TABLE user_account_flags ADD COLUMN is_staff TINYINT(1) NOT NULL DEFAULT 0,
     ADD COLUMN staff_note VARCHAR(160) NULL,
     ADD COLUMN staff_set_at DATETIME NULL,
     ADD COLUMN staff_set_by INT NULL');
PREPARE vayuma_ac_stmt FROM @vayuma_ac_ddl; EXECUTE vayuma_ac_stmt; DEALLOCATE PREPARE vayuma_ac_stmt;

SET @vayuma_ac_idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_presence' AND INDEX_NAME = 'idx_presence_last_seen');
SET @vayuma_ac_ddl := IF(@vayuma_ac_idx > 0 OR (SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_presence') = 0, 'SELECT 1',
  'ALTER TABLE user_presence ADD INDEX idx_presence_last_seen (last_seen)');
PREPARE vayuma_ac_stmt FROM @vayuma_ac_ddl; EXECUTE vayuma_ac_stmt; DEALLOCATE PREPARE vayuma_ac_stmt;

-- Inspection queries the console itself runs, kept here so the operator can verify by hand:
--   SELECT u.id, u.full_name, u.role, f.is_staff FROM users u
--     LEFT JOIN user_account_flags f ON f.user_id = u.id ORDER BY u.id DESC LIMIT 20;
--   SELECT * FROM admin_console_audit ORDER BY id DESC LIMIT 20;
--   SELECT COLUMN_NAME FROM information_schema.COLUMNS
--     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_account_flags';
