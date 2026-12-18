-- VAYUMA TRIX — Community feed diversification & exposure tracking (022)
-- Synchronises repo migrations with the live vayuma_db (TiCloud) baseline.
-- Idempotent: safe to re-run. Nothing is dropped or recreated.
-- Starts with USE vayuma_db; per repo migration convention.
-- Apply: mysql vayuma_db < database/migrations/022_community_feed_algorithm.sql

USE vayuma_db;

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------------
-- 1. community_feed_preferences — per-user feed preferences & session state
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS community_feed_preferences (
  user_id INT NOT NULL COMMENT 'matches users.id (signed INT)',
  preferred_circles JSON NULL COMMENT 'array of preferred circle_slug values',
  feed_mode VARCHAR(16) NOT NULL DEFAULT 'ranked' COMMENT 'ranked | latest | shuffle',
  device_id VARCHAR(64) NULL COMMENT 'client-generated device identifier',
  session_nonce VARCHAR(64) NULL COMMENT 'rotated per session / explicit refresh',
  last_open_at TIMESTAMP NULL DEFAULT NULL COMMENT 'last feed open timestamp',
  open_count INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'number of feed opens',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id),
  KEY idx_feed_prefs_device (device_id),
  KEY idx_feed_prefs_session (session_nonce)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 2. community_feed_exposure — per-user exposure ring buffer (anti-repeat)
-- Bounded list of post_keys the user has recently seen, used to deprioritise
-- repeats across sessions. Application layer caps rows per user (e.g. 300).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS community_feed_exposure (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL COMMENT 'matches users.id (signed INT)',
  post_key VARCHAR(64) NOT NULL COMMENT 'sha256(circle|title|date_bucket)',
  seen_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  source VARCHAR(32) NULL COMMENT 'feed | recommendation | notification',
  PRIMARY KEY (id),
  UNIQUE KEY uq_feed_exposure_user_post (user_id, post_key),
  KEY idx_feed_exposure_user_seen (user_id, seen_at),
  KEY idx_feed_exposure_post (post_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 3. community_feed_sessions — per-session feed open tracking
-- Records each feed open for per-session/per-device diversification jitter.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS community_feed_sessions (
  session_nonce VARCHAR(64) NOT NULL,
  user_id INT NULL COMMENT 'NULL for anonymous/guest sessions',
  device_id VARCHAR(64) NULL COMMENT 'client-generated device identifier',
  open_nonce VARCHAR(64) NOT NULL COMMENT 'rotated per open / explicit refresh',
  time_bucket VARCHAR(16) NOT NULL COMMENT 'YYYY-MM-DDTHH hour bucket',
  ip_hash CHAR(64) NULL COMMENT 'sha256 of anonymised IP for geo-diversity',
  opened_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (session_nonce),
  KEY idx_feed_sessions_user (user_id, opened_at),
  KEY idx_feed_sessions_device (device_id, opened_at),
  KEY idx_feed_sessions_time_bucket (time_bucket, opened_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 4. Indexes on existing social tables for feed query performance
-- ---------------------------------------------------------------------------
SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='community_post_metrics' AND INDEX_NAME='idx_metrics_score')=0,
  'CREATE INDEX idx_metrics_score ON community_post_metrics (score DESC, updated_at)',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='community_post_votes' AND INDEX_NAME='idx_votes_post_score')=0,
  'CREATE INDEX idx_votes_post_score ON community_post_votes (post_key, vote)',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
