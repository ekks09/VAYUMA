-- =============================================================================
-- VAYUMA · Value-chain community (addendum): feed categories & visibility,
-- follow/connect, comments/replies, direct inquiries (additive, idempotent)
-- -----------------------------------------------------------------------------
--   farmer_circle_posts.category    pest_disease | field_reports |
--                                   produce_offtake | inputs_groupbuy |
--                                   logistics_storage | livestock_vet |
--                                   finance_insurance | extension_research |
--                                   schemes_grants
--   farmer_circle_posts.visibility  circle | county | nationwide
--   community_connections           follow graph across all 19 roles
--   farmer_circle_comments          structured comments + one-level replies
--   community_inquiries             role-appropriate direct inquiry/request
-- =============================================================================

USE vayuma_db;

SET @i := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'farmer_circle_posts' AND column_name = 'category');
SET @s := IF(@i = 0, 'ALTER TABLE farmer_circle_posts ADD COLUMN category VARCHAR(32) NOT NULL DEFAULT ''field_reports''', 'SELECT "category exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'farmer_circle_posts' AND column_name = 'visibility');
SET @s := IF(@i = 0, 'ALTER TABLE farmer_circle_posts ADD COLUMN visibility VARCHAR(16) NOT NULL DEFAULT ''circle''', 'SELECT "visibility exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
           WHERE table_schema = DATABASE() AND table_name = 'farmer_circle_posts' AND index_name = 'idx_circle_posts_category');
SET @s := IF(@i = 0, 'ALTER TABLE farmer_circle_posts ADD KEY idx_circle_posts_category (category, visibility, is_pinned, created_at)', 'SELECT "category index exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Backfill categories from the legacy kind values (safe to re-run).
UPDATE farmer_circle_posts SET category = 'pest_disease' WHERE kind = 'alert' AND category = 'field_reports';
UPDATE farmer_circle_posts SET category = 'extension_research' WHERE kind = 'advisory' AND category = 'field_reports';

CREATE TABLE IF NOT EXISTS community_connections (
  follower_id INT NOT NULL,
  following_id INT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (follower_id, following_id),
  KEY idx_community_connections_following (following_id),
  CONSTRAINT fk_community_connections_follower FOREIGN KEY (follower_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_community_connections_following FOREIGN KEY (following_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS farmer_circle_comments (
  id BIGINT NOT NULL AUTO_INCREMENT,
  post_id BIGINT NOT NULL,
  user_id INT NOT NULL,
  parent_id BIGINT NULL,
  body TEXT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_circle_comments_post (post_id, created_at),
  CONSTRAINT fk_circle_comments_post FOREIGN KEY (post_id) REFERENCES farmer_circle_posts(id) ON DELETE CASCADE,
  CONSTRAINT fk_circle_comments_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_circle_comments_parent FOREIGN KEY (parent_id) REFERENCES farmer_circle_comments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_inquiries (
  id BIGINT NOT NULL AUTO_INCREMENT,
  from_user_id INT NOT NULL,
  to_user_id INT NOT NULL,
  post_id BIGINT NULL,
  subject VARCHAR(160) NOT NULL,
  message TEXT NOT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'sent',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_community_inquiries_to (to_user_id, status, created_at),
  KEY idx_community_inquiries_from (from_user_id, created_at),
  CONSTRAINT fk_community_inquiries_from FOREIGN KEY (from_user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_community_inquiries_to FOREIGN KEY (to_user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_community_inquiries_post FOREIGN KEY (post_id) REFERENCES farmer_circle_posts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
