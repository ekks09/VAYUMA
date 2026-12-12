-- VAYUMA — Community posts schema repair (idempotent, safe to re-run).
--
-- Why this exists: 2026_12_community_media_profiles.sql ALTERs
-- farmer_circle_posts (trade_*) and 2026_12_value_chain_community.sql
-- ALTERs it too (category/visibility), and community_post_media FKs to it.
-- If farmer_circle_posts was created by hand with a simplified shape
-- (id, user_id, content, trade_*, created_at) those migrations fail or the
-- app breaks: posting writes circle_id/kind/title/body/is_pinned and the
-- feed JOINs farmer_circles. This repair converges ANY starting state —
-- missing table, simplified table, or canonical table — to the shape the
-- app actually uses:
--   farmer_circles + farmer_circle_members created if absent,
--   farmer_circle_posts created canonically if absent, otherwise every
--   missing column added (nullable where pre-existing rows could block a
--   NOT NULL add; the app always supplies values on insert),
--   foreign keys added only when absent AND no orphan rows would violate them,
--   community_post_media created if absent.
-- Run order going forward: this file BEFORE 2026_12_community_media_profiles.sql
-- (re-running that file afterwards is safe — it is fully guarded).

USE vayuma_db;

CREATE TABLE IF NOT EXISTS farmer_circles (
  id BIGINT NOT NULL AUTO_INCREMENT,
  county_name VARCHAR(120) NOT NULL,
  enterprise_key VARCHAR(80) NOT NULL DEFAULT 'general',
  enterprise_label VARCHAR(120) NOT NULL,
  name VARCHAR(160) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_farmer_circles_county_enterprise (county_name, enterprise_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS farmer_circle_members (
  circle_id BIGINT NOT NULL,
  user_id INT NOT NULL,
  farm_id INT NULL,
  joined_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (circle_id, user_id),
  KEY idx_circle_members_user (user_id),
  CONSTRAINT fk_circle_members_circle FOREIGN KEY (circle_id) REFERENCES farmer_circles(id) ON DELETE CASCADE,
  CONSTRAINT fk_circle_members_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_circle_members_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS farmer_circle_posts (
  id BIGINT NOT NULL AUTO_INCREMENT,
  circle_id BIGINT NOT NULL,
  user_id INT NOT NULL,
  kind VARCHAR(24) NOT NULL DEFAULT 'update',
  title VARCHAR(160) NOT NULL,
  body TEXT NULL,
  is_pinned TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_circle_posts_feed (circle_id, is_pinned, created_at),
  CONSTRAINT fk_circle_posts_circle FOREIGN KEY (circle_id) REFERENCES farmer_circles(id) ON DELETE CASCADE,
  CONSTRAINT fk_circle_posts_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Missing-column guards (simplified hand-created tables land here).
SET @i := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'farmer_circle_posts' AND column_name = 'circle_id');
SET @s := IF(@i = 0, 'ALTER TABLE farmer_circle_posts ADD COLUMN circle_id BIGINT NULL', 'SELECT "circle_id exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'farmer_circle_posts' AND column_name = 'kind');
SET @s := IF(@i = 0, 'ALTER TABLE farmer_circle_posts ADD COLUMN kind VARCHAR(24) NOT NULL DEFAULT ''update''', 'SELECT "kind exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'farmer_circle_posts' AND column_name = 'title');
SET @s := IF(@i = 0, 'ALTER TABLE farmer_circle_posts ADD COLUMN title VARCHAR(160) NULL', 'SELECT "title exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'farmer_circle_posts' AND column_name = 'body');
SET @s := IF(@i = 0, 'ALTER TABLE farmer_circle_posts ADD COLUMN body TEXT NULL', 'SELECT "body exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'farmer_circle_posts' AND column_name = 'is_pinned');
SET @s := IF(@i = 0, 'ALTER TABLE farmer_circle_posts ADD COLUMN is_pinned TINYINT(1) NOT NULL DEFAULT 0', 'SELECT "is_pinned exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'farmer_circle_posts' AND column_name = 'category');
SET @s := IF(@i = 0, 'ALTER TABLE farmer_circle_posts ADD COLUMN category VARCHAR(32) NOT NULL DEFAULT ''field_reports''', 'SELECT "category exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'farmer_circle_posts' AND column_name = 'visibility');
SET @s := IF(@i = 0, 'ALTER TABLE farmer_circle_posts ADD COLUMN visibility VARCHAR(16) NOT NULL DEFAULT ''circle''', 'SELECT "visibility exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'farmer_circle_posts' AND column_name = 'trade_commodity');
SET @s := IF(@i = 0, 'ALTER TABLE farmer_circle_posts ADD COLUMN trade_commodity VARCHAR(120) NULL, ADD COLUMN trade_quantity VARCHAR(80) NULL, ADD COLUMN trade_price_kes DECIMAL(12,2) NULL, ADD COLUMN trade_window VARCHAR(120) NULL', 'SELECT "trade cols exist"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Foreign keys: add only when missing AND existing rows would not violate them.
SET @fk := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
            WHERE table_schema = DATABASE() AND table_name = 'farmer_circle_posts' AND constraint_name = 'fk_circle_posts_circle');
SET @orphans := (SELECT COUNT(*) FROM farmer_circle_posts p
                 LEFT JOIN farmer_circles c ON c.id = p.circle_id
                 WHERE p.circle_id IS NOT NULL AND c.id IS NULL);
SET @s := IF(@fk = 0 AND @orphans = 0,
  'ALTER TABLE farmer_circle_posts ADD CONSTRAINT fk_circle_posts_circle FOREIGN KEY (circle_id) REFERENCES farmer_circles(id) ON DELETE CASCADE',
  'SELECT "fk_circle_posts_circle ok"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @fk := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
            WHERE table_schema = DATABASE() AND table_name = 'farmer_circle_posts' AND constraint_name = 'fk_circle_posts_user');
SET @orphans := (SELECT COUNT(*) FROM farmer_circle_posts p
                 LEFT JOIN users u ON u.id = p.user_id
                 WHERE u.id IS NULL);
SET @s := IF(@fk = 0 AND @orphans = 0,
  'ALTER TABLE farmer_circle_posts ADD CONSTRAINT fk_circle_posts_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE',
  'SELECT "fk_circle_posts_user ok"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Child media table (no-op when the hand-created version already matches).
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
