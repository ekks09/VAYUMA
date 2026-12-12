-- VAYUMA — 2026-12-10 Farmer Community rebuild.
--
-- The community page is rebuilt as a pure Reddit-style mobile feed (text
-- posts + images only). This migration drops the legacy community widget
-- tables — farmer circles, group orders, machinery sharing, presence,
-- post media, reactions and trade inquiries — and installs the clean
-- three-table feed schema exactly as specified:
--
--   community_posts    id / user_id / sub_topic / title / body / image_url
--                      / upvotes / downvotes / comment_count / created_at
--   community_votes    one vote per member per post (UNIQUE user_id,post_id)
--   community_comments id / post_id / user_id / parent_comment_id / body
--
-- community_connections (the follow graph used by profile.php and
-- api/field_action.php) is intentionally kept — it is not a feed widget.
-- Legacy tables are dropped outright: the rebuild ships no data import.
--
-- Drop order runs children before parents (community_inquiries,
-- community_post_media, community_post_reactions and farmer_circle_comments
-- all hold foreign keys into farmer_circle_posts; farmer_circle_members and
-- farmer_circle_group_buys point into farmer_circles). FOREIGN_KEY_CHECKS is
-- disabled around the drop block so any constraint ordering on a live
-- database cannot abort the cleanup; every child of the dropped set is
-- itself dropped, so no orphaned constraint is left behind.

USE vayuma_db;

SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS community_inquiries;
DROP TABLE IF EXISTS community_post_media;
DROP TABLE IF EXISTS community_post_reactions;
DROP TABLE IF EXISTS farmer_circle_comments;
DROP TABLE IF EXISTS farmer_circle_group_buys;
DROP TABLE IF EXISTS farmer_circle_members;
DROP TABLE IF EXISTS farmer_circle_posts;
DROP TABLE IF EXISTS farmer_circles;
DROP TABLE IF EXISTS community_presence;

SET FOREIGN_KEY_CHECKS = 1;

CREATE TABLE IF NOT EXISTS community_posts (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  sub_topic VARCHAR(50) NOT NULL,
  title VARCHAR(180) DEFAULT NULL,
  body TEXT NOT NULL,
  image_url VARCHAR(255) DEFAULT NULL,
  upvotes INT NOT NULL DEFAULT 0,
  downvotes INT NOT NULL DEFAULT 0,
  comment_count INT NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_community_posts_feed (sub_topic, created_at),
  KEY idx_community_posts_hot (upvotes, downvotes, created_at),
  CONSTRAINT fk_community_posts_user FOREIGN KEY (user_id)
    REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_votes (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  post_id INT NOT NULL,
  vote_type TINYINT NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uniq_community_vote (user_id, post_id),
  CONSTRAINT fk_community_votes_user FOREIGN KEY (user_id)
    REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_community_votes_post FOREIGN KEY (post_id)
    REFERENCES community_posts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_comments (
  id INT NOT NULL AUTO_INCREMENT,
  post_id INT NOT NULL,
  user_id INT NOT NULL,
  parent_comment_id INT DEFAULT NULL,
  body TEXT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_community_comments_post (post_id, created_at),
  CONSTRAINT fk_community_comments_post FOREIGN KEY (post_id)
    REFERENCES community_posts (id) ON DELETE CASCADE,
  CONSTRAINT fk_community_comments_user FOREIGN KEY (user_id)
    REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
