-- VAYUMA Community: persisted post preferences (Interested / Show more like this).
-- Applied manually to the hosted TiDB database vayuma_db (reported 29 December 2026).
-- This file matches that applied schema: profile_id is BIGINT UNSIGNED, matching community_profiles.id.
-- Additive; no existing data changed.
CREATE TABLE IF NOT EXISTS community_post_signals (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  profile_id BIGINT UNSIGNED NOT NULL COMMENT 'community_profiles.id (BIGINT UNSIGNED) of the signalling member',
  post_key VARCHAR(64) NOT NULL COMMENT 'farmer 16-hex key or artifact 64-hex post_key',
  signal VARCHAR(24) NOT NULL COMMENT 'interested | more_like_this',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_post_signal (profile_id, post_key, signal),
  KEY idx_post_signal_post (post_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
