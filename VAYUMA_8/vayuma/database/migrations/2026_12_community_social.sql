-- VAYUMA Community social features: opt-in presence and post reactions.
-- Prerequisites: users, farmer_circle_posts (apply the community core/repair
-- migrations first). Run from the application root:
--   php run_migration.php database/migrations/2026_12_community_social.sql
-- Safe to apply repeatedly.

USE vayuma_db;

CREATE TABLE IF NOT EXISTS community_presence (
  user_id INT NOT NULL,
  last_active_at DATETIME DEFAULT NULL,
  is_visible TINYINT(1) NOT NULL DEFAULT 0,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id),
  KEY idx_community_presence_active (is_visible, last_active_at),
  CONSTRAINT fk_community_presence_user
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_post_reactions (
  post_id BIGINT NOT NULL,
  user_id INT NOT NULL,
  reaction_type VARCHAR(16) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (post_id, user_id, reaction_type),
  KEY idx_community_post_reactions_type (post_id, reaction_type),
  CONSTRAINT fk_community_post_reactions_post
    FOREIGN KEY (post_id) REFERENCES farmer_circle_posts(id) ON DELETE CASCADE,
  CONSTRAINT fk_community_post_reactions_user
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
