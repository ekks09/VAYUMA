-- Private research-source staging table for editorial review.
-- This is NOT the public community feed and must never be copied directly into
-- community_posts. Run against the intended VAYUMA TiDB schema after backup.
USE vayuma_db;

CREATE TABLE IF NOT EXISTS community_research_sources (
  external_id CHAR(64) NOT NULL,
  source_name VARCHAR(120) NOT NULL,
  source_url VARCHAR(1000) NOT NULL,
  title VARCHAR(300) NOT NULL,
  excerpt VARCHAR(500) NOT NULL DEFAULT '',
  published_at DATETIME NULL,
  category VARCHAR(32) NOT NULL DEFAULT 'general',
  county_mentions JSON NULL,
  crop_mentions JSON NULL,
  discussion_prompt VARCHAR(300) NOT NULL DEFAULT '',
  source_image_url VARCHAR(1200) NULL,
  source_terms_status ENUM('unknown','reviewed_allowed','not_allowed') NOT NULL DEFAULT 'unknown',
  image_rights_status ENUM('not_provided','unverified','verified_reusable','not_reusable') NOT NULL DEFAULT 'unverified',
  editorial_status ENUM('needs_review','approved','rejected') NOT NULL DEFAULT 'needs_review',
  public_feed_eligible TINYINT(1) NOT NULL DEFAULT 0,
  harvested_at DATETIME NOT NULL,
  reviewed_by INT NULL,
  reviewed_at DATETIME NULL,
  review_note VARCHAR(500) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (external_id),
  KEY idx_research_review (editorial_status, source_terms_status, image_rights_status),
  KEY idx_research_category (category, harvested_at),
  KEY idx_research_published (published_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
