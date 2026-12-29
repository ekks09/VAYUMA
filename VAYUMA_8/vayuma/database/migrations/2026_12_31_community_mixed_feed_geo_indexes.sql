-- Mixed Community feed: verified research geography and keyset/trending indexes.
--
-- Additive only. Adds nullable/defaulted columns and indexes. Does NOT modify, delete or
-- re-approve any existing row. Existing research rows get geo_verification='unverified',
-- so none of them enter the Kenya filter until an editor verifies them.
-- Applied manually to the hosted TiDB database vayuma_db (reported 29 December 2026).
USE vayuma_db;

SET NAMES utf8mb4;

-- Geography for research rows. Set only by an editorial action (or a verified source
-- manifest), never inferred from article text. 'unverified' is the default.
ALTER TABLE community_research_sources ADD COLUMN IF NOT EXISTS geo_country_code CHAR(2) NULL;
ALTER TABLE community_research_sources ADD COLUMN IF NOT EXISTS geo_county VARCHAR(48) NULL;
ALTER TABLE community_research_sources ADD COLUMN IF NOT EXISTS geo_verification VARCHAR(16) NOT NULL DEFAULT 'unverified';
ALTER TABLE community_research_sources ADD COLUMN IF NOT EXISTS geo_basis VARCHAR(255) NULL;
ALTER TABLE community_research_sources ADD COLUMN IF NOT EXISTS geo_verified_at DATETIME NULL;

-- Index guards: each index is created only if no index has its name or its column list.
-- idx_research_mixed_time
SET @tbl_ok := (SELECT COUNT(*) FROM information_schema.tables
                WHERE table_schema = DATABASE() AND table_name = 'community_research_sources');
SET @already := (SELECT COUNT(*) FROM (
    SELECT INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS column_list
    FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'community_research_sources'
    GROUP BY INDEX_NAME) x
  WHERE x.INDEX_NAME = 'idx_research_mixed_time' OR x.column_list = 'editorial_status,public_feed_eligible,published_at,harvested_at');
SET @sql := IF(@tbl_ok = 1 AND @already = 0,
  'CREATE INDEX idx_research_mixed_time ON community_research_sources (editorial_status,public_feed_eligible,published_at,harvested_at)',
  'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- idx_research_geo
SET @tbl_ok := (SELECT COUNT(*) FROM information_schema.tables
                WHERE table_schema = DATABASE() AND table_name = 'community_research_sources');
SET @already := (SELECT COUNT(*) FROM (
    SELECT INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS column_list
    FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'community_research_sources'
    GROUP BY INDEX_NAME) x
  WHERE x.INDEX_NAME = 'idx_research_geo' OR x.column_list = 'geo_country_code,geo_verification');
SET @sql := IF(@tbl_ok = 1 AND @already = 0,
  'CREATE INDEX idx_research_geo ON community_research_sources (geo_country_code,geo_verification)',
  'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- Farmer-post chronological keyset (created_at, id) and trending window (status, created_at, score).
-- idx_mixed_chrono
SET @tbl_ok := (SELECT COUNT(*) FROM information_schema.tables
                WHERE table_schema = DATABASE() AND table_name = 'community_posts');
SET @already := (SELECT COUNT(*) FROM (
    SELECT INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS column_list
    FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'community_posts'
    GROUP BY INDEX_NAME) x
  WHERE x.INDEX_NAME = 'idx_mixed_chrono' OR x.column_list = 'status,created_at,id');
SET @sql := IF(@tbl_ok = 1 AND @already = 0,
  'CREATE INDEX idx_mixed_chrono ON community_posts (status,created_at,id)',
  'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- idx_mixed_trend
SET @tbl_ok := (SELECT COUNT(*) FROM information_schema.tables
                WHERE table_schema = DATABASE() AND table_name = 'community_posts');
SET @already := (SELECT COUNT(*) FROM (
    SELECT INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS column_list
    FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'community_posts'
    GROUP BY INDEX_NAME) x
  WHERE x.INDEX_NAME = 'idx_mixed_trend' OR x.column_list = 'status,created_at,score,comment_count');
SET @sql := IF(@tbl_ok = 1 AND @already = 0,
  'CREATE INDEX idx_mixed_trend ON community_posts (status,created_at,score,comment_count)',
  'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
