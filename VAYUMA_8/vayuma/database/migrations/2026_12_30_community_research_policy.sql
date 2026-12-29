-- Community external content: persistent policy columns on community_research_sources.
--
-- Purpose: TiDB becomes the authoritative store for harvested external items.
-- This migration ONLY adds columns and one index to the existing table. It does
-- not rewrite, delete or re-approve any existing row, so every current record
-- keeps its present editorial state.
--
-- Additive and idempotent: ADD COLUMN IF NOT EXISTS for columns, and an
-- information_schema guard for the index (name or column list).
-- Applied manually to the hosted TiDB database vayuma_db (reported 29 December 2026).
USE vayuma_db;

SET NAMES utf8mb4;

-- Relevance score from the agricultural vocabulary (0 to 6+). NULL for rows
-- harvested before this migration; those rows are not re-scored automatically.
ALTER TABLE community_research_sources ADD COLUMN IF NOT EXISTS relevance_score DECIMAL(4,1) NULL;

-- 'image' only when the image is permitted (verified_reusable); otherwise 'text'.
ALTER TABLE community_research_sources ADD COLUMN IF NOT EXISTS content_format VARCHAR(16) NOT NULL DEFAULT 'text';

-- Syndication dedupe key: normalised title + publication day, SHA-256 hex.
ALTER TABLE community_research_sources ADD COLUMN IF NOT EXISTS canonical_key CHAR(64) NULL;

-- Why the editorial state was chosen (auto_policy, terms_unreviewed, ...). Audit aid.
ALTER TABLE community_research_sources ADD COLUMN IF NOT EXISTS policy_reason VARCHAR(64) NULL;

-- Where the source's reuse terms were reviewed (publisher terms URL). Audit aid.
ALTER TABLE community_research_sources ADD COLUMN IF NOT EXISTS terms_basis VARCHAR(255) NULL;

-- Credit line shown with a permitted image.
ALTER TABLE community_research_sources ADD COLUMN IF NOT EXISTS image_attribution VARCHAR(300) NULL;

-- Per-image rights metadata. Every value is written from the verified grant in
-- the source manifest, and from the ingest probe for the measured fields. All are
-- NULL for text-only rows.
ALTER TABLE community_research_sources ADD COLUMN IF NOT EXISTS image_host VARCHAR(255) NULL;
ALTER TABLE community_research_sources ADD COLUMN IF NOT EXISTS image_width SMALLINT UNSIGNED NULL;
ALTER TABLE community_research_sources ADD COLUMN IF NOT EXISTS image_height SMALLINT UNSIGNED NULL;
ALTER TABLE community_research_sources ADD COLUMN IF NOT EXISTS image_content_type VARCHAR(32) NULL;
ALTER TABLE community_research_sources ADD COLUMN IF NOT EXISTS image_licence VARCHAR(40) NULL;
ALTER TABLE community_research_sources ADD COLUMN IF NOT EXISTS image_kind VARCHAR(16) NULL;
ALTER TABLE community_research_sources ADD COLUMN IF NOT EXISTS image_rights_basis VARCHAR(255) NULL;
ALTER TABLE community_research_sources ADD COLUMN IF NOT EXISTS image_verified_at DATETIME NULL;

-- Index guard: create idx_research_canonical only if no index has that name or that column list.
SET @tbl_ok := (SELECT COUNT(*) FROM information_schema.tables
                WHERE table_schema = DATABASE() AND table_name = 'community_research_sources');
SET @already := (SELECT COUNT(*) FROM (
    SELECT INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS column_list
    FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'community_research_sources'
    GROUP BY INDEX_NAME) x
  WHERE x.INDEX_NAME = 'idx_research_canonical' OR x.column_list = 'canonical_key');
SET @sql := IF(@tbl_ok = 1 AND @already = 0,
  'CREATE INDEX idx_research_canonical ON community_research_sources (canonical_key)',
  'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
