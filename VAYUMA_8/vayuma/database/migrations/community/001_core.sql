-- =============================================================================
-- VAYUMA COMMUNITY REBUILD — 001: core schema (spec §6)
-- =============================================================================
-- Idempotent (CREATE TABLE IF NOT EXISTS), TiDB + MySQL/MariaDB compatible:
--   * NO FOREIGN KEY constraints (relationships enforced in code; orphan check
--     in scripts/community_orphans.php, spec §13.3)
--   * NO FULLTEXT index (unavailable on TiDB — search uses search_text + LIKE)
--   * no stored procedures / triggers
--   * PRIMARY KEYs are named `id`; dates use *_at/*_date column names (no DDL
--     AFTER column clauses anywhere)
--
-- <USERS_ID_TYPE> is resolved to INT: every existing FK reference in this repo
-- (onboarding, avatars, password_reset_tokens) uses `user_id INT` → users(id) INT.
-- If SHOW CREATE TABLE users reports a different type, change ONLY the two
-- marked columns (community_profiles.user_id) to match.
--
-- Run order: 000_drop_legacy.sql (if replacing the old screen), then this,
-- then 002_seed.sql. Safe to re-run.
-- =============================================================================

USE vayuma_db;

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS community_profiles (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id INT NULL,                                -- <USERS_ID_TYPE>; NULL = official @Vayuma_VC
  handle VARCHAR(20) NULL,
  handle_lc VARCHAR(20) NULL,
  display_name VARCHAR(60) NOT NULL DEFAULT '',
  bio VARCHAR(160) NOT NULL DEFAULT '',
  county VARCHAR(48) NULL,
  is_official TINYINT(1) NOT NULL DEFAULT 0,
  is_banned TINYINT(1) NOT NULL DEFAULT 0,
  is_trusted TINYINT(1) NOT NULL DEFAULT 0,        -- Field Reporter (spec §9.12)
  handle_changes TINYINT UNSIGNED NOT NULL DEFAULT 0,
  handle_dismissals TINYINT UNSIGNED NOT NULL DEFAULT 0,
  data_saver TINYINT(1) NOT NULL DEFAULT 0,
  lang CHAR(2) NOT NULL DEFAULT 'en',
  post_karma INT NOT NULL DEFAULT 0,
  comment_karma INT NOT NULL DEFAULT 0,
  followers_count INT UNSIGNED NOT NULL DEFAULT 0,
  following_count INT UNSIGNED NOT NULL DEFAULT 0,
  onboarded_at TIMESTAMP NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_user (user_id),
  UNIQUE KEY uq_handle (handle_lc)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_circles (
  slug VARCHAR(32) NOT NULL PRIMARY KEY,
  name VARCHAR(48) NOT NULL,
  description VARCHAR(160) NOT NULL DEFAULT '',
  accent CHAR(7) NOT NULL DEFAULT '#34D399',
  rules_json TEXT NULL,
  member_count INT UNSIGNED NOT NULL DEFAULT 0,
  sort_order SMALLINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_circle_members (
  profile_id BIGINT UNSIGNED NOT NULL,
  circle_slug VARCHAR(32) NOT NULL,
  muted TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (profile_id, circle_slug),
  KEY idx_circle (circle_slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_posts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  author_id BIGINT UNSIGNED NOT NULL,              -- community_profiles.id
  post_type ENUM('vc_guide','vc_alert','vc_market','farmer_live') NOT NULL DEFAULT 'vc_guide',
  circle_slug VARCHAR(32) NOT NULL,
  flair ENUM('question','guide','alert','success','market','tip') NOT NULL DEFAULT 'guide',
  county_tag VARCHAR(48) NULL,                     -- NULL or 'All Kenya' = national
  title VARCHAR(220) NOT NULL,
  body TEXT NOT NULL,
  search_text VARCHAR(1200) NOT NULL DEFAULT '',
  image_url VARCHAR(512) NULL,
  image_w SMALLINT UNSIGNED NULL,
  image_h SMALLINT UNSIGNED NULL,
  image_color CHAR(7) NULL,
  image_kind ENUM('photo','card') NULL,
  image_credit VARCHAR(160) NULL,
  image_license VARCHAR(40) NULL,
  source_name VARCHAR(120) NULL,
  source_title VARCHAR(220) NULL,
  source_url VARCHAR(512) NULL,
  source_license VARCHAR(40) NULL,
  source_year SMALLINT UNSIGNED NULL,
  content_hash CHAR(40) NULL,                      -- sha1(normalized title+body); dedupe
  seed_key VARCHAR(64) NULL,                       -- pipeline idempotency key
  risk_tier CHAR(1) NOT NULL DEFAULT 'A',          -- A safe / B doses+chemicals / C health claims
  quality_score FLOAT NOT NULL DEFAULT 0.5,
  shuffle_bucket TINYINT UNSIGNED NOT NULL DEFAULT 0,  -- 0..63, random at insert
  upvotes INT NOT NULL DEFAULT 0,
  downvotes INT NOT NULL DEFAULT 0,
  score INT NOT NULL DEFAULT 0,
  comment_count INT NOT NULL DEFAULT 0,
  report_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  status ENUM('published','pending_review','hidden','removed') NOT NULL DEFAULT 'pending_review',
  valid_until DATE NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_hash (content_hash),
  UNIQUE KEY uq_seed (seed_key),
  KEY idx_pool (post_type, circle_slug, status, shuffle_bucket, id),
  KEY idx_pool_county (post_type, county_tag, status, shuffle_bucket, id),
  KEY idx_fresh (post_type, status, created_at),
  KEY idx_circle_new (circle_slug, status, id),
  KEY idx_top (status, score, quality_score, id),
  KEY idx_author (author_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_post_views (
  profile_id BIGINT UNSIGNED NOT NULL,
  post_id BIGINT UNSIGNED NOT NULL,
  viewed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (profile_id, post_id),
  KEY idx_recycle (profile_id, viewed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_votes (
  profile_id BIGINT UNSIGNED NOT NULL,
  target_type ENUM('post','comment') NOT NULL,
  target_id BIGINT UNSIGNED NOT NULL,
  vote TINYINT NOT NULL,                           -- 1 or -1 (row deleted when cleared)
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (profile_id, target_type, target_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_bookmarks (
  profile_id BIGINT UNSIGNED NOT NULL,
  post_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (profile_id, post_id),
  KEY idx_recent (profile_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_follows (
  follower_id BIGINT UNSIGNED NOT NULL,
  following_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (follower_id, following_id),
  KEY idx_following (following_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_comments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  post_id BIGINT UNSIGNED NOT NULL,
  author_id BIGINT UNSIGNED NOT NULL,
  parent_id BIGINT UNSIGNED NULL,
  depth TINYINT UNSIGNED NOT NULL DEFAULT 0,
  body VARCHAR(1000) NOT NULL,
  upvotes INT NOT NULL DEFAULT 0,
  downvotes INT NOT NULL DEFAULT 0,
  score INT NOT NULL DEFAULT 0,
  reply_count INT NOT NULL DEFAULT 0,
  request_id CHAR(26) NULL,                        -- client idempotency key
  status ENUM('published','hidden','removed','deleted') NOT NULL DEFAULT 'published',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_req (author_id, request_id),
  KEY idx_post (post_id, parent_id, id),
  KEY idx_post_top (post_id, score)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_notifications (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  profile_id BIGINT UNSIGNED NOT NULL,
  type ENUM('reply_post','reply_comment','follow','milestone','mod_action') NOT NULL,
  actor_id BIGINT UNSIGNED NULL,
  post_id BIGINT UNSIGNED NULL,
  post_key VARCHAR(64) NULL,
  comment_id BIGINT UNSIGNED NULL,
  meta VARCHAR(255) NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_inbox (profile_id, is_read, id),
  KEY idx_notification_post_key (post_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_reports (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  reporter_id BIGINT UNSIGNED NOT NULL,
  target_type ENUM('post','comment','profile') NOT NULL,
  target_id BIGINT UNSIGNED NOT NULL,
  reason ENUM('spam','scam','harmful_advice','abuse','wrong_info','other') NOT NULL,
  note VARCHAR(255) NULL,
  status ENUM('open','actioned','dismissed') NOT NULL DEFAULT 'open',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_once (reporter_id, target_type, target_id),
  KEY idx_open (status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_blocks (
  blocker_id BIGINT UNSIGNED NOT NULL,
  blocked_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (blocker_id, blocked_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_hidden_posts (
  profile_id BIGINT UNSIGNED NOT NULL,
  post_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (profile_id, post_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_rate (
  profile_id BIGINT UNSIGNED NOT NULL,
  action VARCHAR(24) NOT NULL,
  window_start INT UNSIGNED NOT NULL,              -- unix time floored to the window
  n SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (profile_id, action, window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_seed_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  seed_key VARCHAR(64) NOT NULL,
  source_url VARCHAR(512) NULL,
  source_license VARCHAR(40) NULL,
  outcome ENUM('published','pending_review','rejected') NOT NULL,
  reject_reason VARCHAR(120) NULL,
  post_id BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_seed (seed_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
