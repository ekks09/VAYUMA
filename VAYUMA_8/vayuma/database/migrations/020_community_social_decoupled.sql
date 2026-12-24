-- VAYUMA TRIX — Decoupled community social schema (zero external links, no FK to community_posts)
-- Idempotent: safe to re-run. Nothing is dropped.
-- Run: php run_migration.php database/migrations/020_community_social_decoupled.sql
--   or pipe into mysql: mysql vayuma_db < database/migrations/020_community_social_decoupled.sql

USE vayuma_db;

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------------
-- 1. community_post_votes — decoupled by post_key, no FK to community_posts
-- user_id matches users.id (INT). Idempotent upsert key on (post_key, user_id)
-- plus idempotency key on (user_id, client_mutation_id, post_key) for offline
-- dedup. The mutation key MUST include post_key (2026-12-24 repair, see
-- 025_community_post_votes_repair.sql): keyed without it, a reused mutation
-- id on a second post collided with the first post's vote row. Existing
-- databases created with the 2-column key are widened by 025, because
-- CREATE TABLE IF NOT EXISTS never alters a table that already exists.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS community_post_votes (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  post_key VARCHAR(64) NOT NULL COMMENT 'sha256(canonical_circle|canonical_title|date_bucket), 16-64 hex',
  user_id INT NOT NULL COMMENT 'matches users.id (INT); no FK to community_posts',
  vote TINYINT NOT NULL COMMENT '1 = upvote, -1 = downvote',
  client_mutation_id VARCHAR(64) NULL COMMENT 'client-generated idempotency key for offline dedup',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_post_user (post_key, user_id),
  UNIQUE KEY uq_vote_mutation (user_id, client_mutation_id, post_key),
  KEY idx_post_vote (post_key, vote),
  KEY idx_user_id (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 2. community_post_comments — decoupled by post_key, no FK to community_posts
-- body VARCHAR(1500) (no LONGBLOB/binary). Threaded via parent_id self-reference.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS community_post_comments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  post_key VARCHAR(64) NOT NULL COMMENT 'references post_key, not community_posts.id',
  parent_id BIGINT UNSIGNED NULL COMMENT 'nullable thread parent (self-referential)',
  depth TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'thread depth, capped by API',
  user_id INT NOT NULL COMMENT 'matches users.id (INT); no FK to community_posts',
  author_display VARCHAR(120) NOT NULL COMMENT 'display name rendered in-app',
  body VARCHAR(1500) NOT NULL COMMENT 'sanitized plain text, 1..1500 chars',
  client_mutation_id VARCHAR(64) NULL COMMENT 'client-generated idempotency key for offline dedup',
  status ENUM('published','hidden','flagged') NOT NULL DEFAULT 'published',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_comment_mutation (user_id, client_mutation_id),
  KEY idx_post_status_created (post_key, status, created_at),
  KEY idx_parent_id (parent_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 3. community_post_metrics — aggregated counters for batched IN(...) reads
-- Cuts TiDB RU burn on feed loads: 1-2 queries per page instead of N+1.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS community_post_metrics (
  post_key VARCHAR(64) NOT NULL,
  upvotes INT UNSIGNED NOT NULL DEFAULT 0,
  downvotes INT UNSIGNED NOT NULL DEFAULT 0,
  score INT NOT NULL DEFAULT 0,
  comment_count INT UNSIGNED NOT NULL DEFAULT 0,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (post_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 4. community_post_bookmarks — user bookmarks keyed by post_key
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS community_post_bookmarks (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  post_key VARCHAR(64) NOT NULL COMMENT 'references post_key, not community_posts.id',
  user_id INT NOT NULL COMMENT 'matches users.id (INT); no FK to community_posts',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_bookmark_user (post_key, user_id),
  KEY idx_bookmark_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 5. community_seed_log — lean audit table for refresh_feed.py runs
-- No raw LONGTEXT payload dumps; error_summary capped at 1000 chars.
-- 60-day prune: DELETE FROM community_seed_log WHERE created_at < NOW() - INTERVAL 60 DAY;
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS community_seed_log (
  run_id VARCHAR(64) NOT NULL,
  source_count INT UNSIGNED NOT NULL DEFAULT 0,
  items_staged INT UNSIGNED NOT NULL DEFAULT 0,
  mirrored_images INT UNSIGNED NOT NULL DEFAULT 0,
  status ENUM('ok','partial','failed') NOT NULL DEFAULT 'ok',
  error_summary VARCHAR(1000) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (run_id),
  KEY idx_seed_log_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
