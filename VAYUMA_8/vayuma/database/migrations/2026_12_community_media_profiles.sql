-- VAYUMA — Community media + rich profiles (production acceptance spec).
-- Idempotent: every ALTER is guarded by an information_schema check, every
-- CREATE uses IF NOT EXISTS. Safe to re-run. Pairs with
-- lib/media_storage.php (STORAGE_DRIVER=s3|supabase|local_disk) and
-- api/profile/avatar.php / api/community/upload_media.php.
--
-- Table-name mapping to the acceptance spec (existing tables keep their
-- circle-scoped names; they ARE the spec's tables):
--   community_posts    -> farmer_circle_posts   (+ trade_* columns below)
--   community_comments -> farmer_circle_comments
--   community_follows  -> community_connections
--   community_post_media (new, below)

-- ---------------------------------------------------------------------------
-- 1. users.avatar_url (already added by identity_and_onboarding.sql; re-guarded
--    here so a fresh database that skipped that file still gets the column).
-- ---------------------------------------------------------------------------
USE vayuma_db;

SET @has_avatar_url = (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'avatar_url');
SET @sql = IF(@has_avatar_url = 0,
  'ALTER TABLE users ADD COLUMN avatar_url VARCHAR(255) NULL',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 2. community_post_media — photos attached to community posts (max 3/post).
--    Rows are created by api/community/upload_media.php with post_id NULL and
--    linked when the post is published. storage_key/url point at whichever
--    STORAGE_DRIVER backend holds the bytes (local_disk uploads/, S3, Supabase).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS community_post_media (
  id BIGINT NOT NULL AUTO_INCREMENT,
  post_id BIGINT NULL,
  user_id INT NOT NULL,
  storage_driver VARCHAR(16) NOT NULL DEFAULT 'local_disk',
  storage_key VARCHAR(255) NOT NULL,
  url VARCHAR(512) NOT NULL,
  mime VARCHAR(64) NOT NULL DEFAULT 'image/jpeg',
  width INT NULL,
  height INT NULL,
  file_size INT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_post_media_post (post_id, created_at),
  KEY idx_post_media_user (user_id, created_at),
  CONSTRAINT fk_post_media_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_post_media_post FOREIGN KEY (post_id) REFERENCES farmer_circle_posts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 3. Optional structured trade card on farmer_circle_posts
--    (commodity, quantity, KES price, availability window).
-- ---------------------------------------------------------------------------
SET @has_trade = (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'farmer_circle_posts' AND COLUMN_NAME = 'trade_commodity');
SET @sql = IF(@has_trade = 0,
  'ALTER TABLE farmer_circle_posts ADD COLUMN trade_commodity VARCHAR(120) NULL, ADD COLUMN trade_quantity VARCHAR(80) NULL, ADD COLUMN trade_price_kes DECIMAL(12,2) NULL, ADD COLUMN trade_window VARCHAR(120) NULL',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 4. Richer stakeholder profiles: commodity/service tags + explicit
--    sub-county and ward (county already exists; location free-text stays).
-- ---------------------------------------------------------------------------
SET @has_tags = IF((SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stakeholder_profiles') = 0, 1,
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stakeholder_profiles' AND COLUMN_NAME = 'tags'));
SET @sql = IF(@has_tags = 0,
  'ALTER TABLE stakeholder_profiles ADD COLUMN tags VARCHAR(255) NULL',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_sub = IF((SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stakeholder_profiles') = 0, 1,
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stakeholder_profiles' AND COLUMN_NAME = 'sub_county'));
SET @sql = IF(@has_sub = 0,
  'ALTER TABLE stakeholder_profiles ADD COLUMN sub_county VARCHAR(120) NULL',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_ward = IF((SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stakeholder_profiles') = 0, 1,
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stakeholder_profiles' AND COLUMN_NAME = 'ward'));
SET @sql = IF(@has_ward = 0,
  'ALTER TABLE stakeholder_profiles ADD COLUMN ward VARCHAR(120) NULL',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 5. Widen farm_notifications.type so community inquiry notifications
--    ('community_inquiry', pushed by lib/farm_notifications.php) can persist
--    even on databases created from the original ENUM definition.
-- ---------------------------------------------------------------------------
SET @has_notif = (SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'farm_notifications');
SET @sql = IF(@has_notif > 0,
  'ALTER TABLE farm_notifications MODIFY type VARCHAR(40) NOT NULL',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
