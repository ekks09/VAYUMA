-- VAYUMA Community: post_key columns for artifact-backed (external) posts.
--
-- External feed posts are served from the validated build artifact and have
-- no community_posts row, so hiding or reporting them must be keyed by the
-- served post_key instead of a numeric id. Additive and idempotent: existing
-- rows are untouched except the reports uniqueness key, which is widened to
-- include the new column (no data loss, no truncation).
USE vayuma_db;

-- Hidden posts: NULL post_key = legacy numeric post_id hiding.
SET @has_hidden_key := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'community_hidden_posts'
    AND COLUMN_NAME = 'post_key'
);
SET @sql := IF(@has_hidden_key = 0,
  'ALTER TABLE community_hidden_posts ADD COLUMN post_key VARCHAR(64) NULL AFTER post_id',
  'SELECT 1');
PREPARE cm_hidden_key_stmt FROM @sql;
EXECUTE cm_hidden_key_stmt;
DEALLOCATE PREPARE cm_hidden_key_stmt;

SET @has_hidden_key_idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'community_hidden_posts'
    AND INDEX_NAME = 'idx_hidden_post_key'
);
SET @sql := IF(@has_hidden_key_idx = 0,
  'ALTER TABLE community_hidden_posts ADD INDEX idx_hidden_post_key (profile_id, post_key)',
  'SELECT 1');
PREPARE cm_hidden_key_idx_stmt FROM @sql;
EXECUTE cm_hidden_key_idx_stmt;
DEALLOCATE PREPARE cm_hidden_key_idx_stmt;

-- Reports: '' = numeric-target report (post/comment/profile id), hex key =
-- artifact-backed external post. The once-per-target uniqueness guarantee is
-- preserved by widening the unique key to include post_key.
SET @has_report_key := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'community_reports'
    AND COLUMN_NAME = 'post_key'
);
SET @sql := IF(@has_report_key = 0,
  'ALTER TABLE community_reports ADD COLUMN post_key VARCHAR(64) NOT NULL DEFAULT '''' AFTER target_id',
  'SELECT 1');
PREPARE cm_report_key_stmt FROM @sql;
EXECUTE cm_report_key_stmt;
DEALLOCATE PREPARE cm_report_key_stmt;

SET @has_new_uq := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'community_reports'
    AND INDEX_NAME = 'uq_once_post_key'
);
SET @has_old_uq := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'community_reports'
    AND INDEX_NAME = 'uq_once'
);
SET @sql := IF(@has_new_uq = 0 AND @has_old_uq > 0,
  'ALTER TABLE community_reports DROP INDEX uq_once, ADD UNIQUE KEY uq_once_post_key (reporter_id, target_type, target_id, post_key)',
  IF(@has_new_uq = 0 AND @has_old_uq = 0,
    'ALTER TABLE community_reports ADD UNIQUE KEY uq_once_post_key (reporter_id, target_type, target_id, post_key)',
    'SELECT 1'));
PREPARE cm_report_uq_stmt FROM @sql;
EXECUTE cm_report_uq_stmt;
DEALLOCATE PREPARE cm_report_uq_stmt;
