-- ============================================================================
-- VAYUMA COMMUNITY — restore the decoupled post_key vote table (2026-12-24)
--
-- Run ONCE in the TiDB SQL editor. Every statement is idempotent: re-running
-- this file changes nothing on a host that already has the table.
--
-- WHY THIS FILE EXISTS
--   020_community_social_decoupled.sql created community_post_votes, keyed by
--   post_key. Two later scripts drop it and NOTHING recreates it:
--     database/migrations/community/000_drop_legacy.sql:27
--     database/migrations/community/2026_12_14_full_rebuild.sql:44
--   The same rebuild drops the profile_id-era community_votes, so the drop was
--   never a swap to a replacement table — the per-member vote store simply went
--   away while api/community/vote.php kept reading and writing it. That is the
--   origin of the "Voting is temporarily unavailable" / non-JSON 500 behaviour:
--   mysqli::prepare() returns false for a missing table and the next
--   bind_param() call is a fatal Error.
--
-- SOURCE OF TRUTH
--   post_key, not post_id and not profile_id. Farmer-created posts derive a
--   deterministic 16-hex key from community_posts.id — sprintf('%016x', id) in
--   api/community/vote.php, mirrored here as LPAD(LOWER(HEX(id)), 16, '0').
--   64-hex keys belong to artifact-backed external posts, which have no
--   community_posts row and are deliberately not backfilled.
--
--   community_post_metrics stays the authoritative counter for the score a
--   member sees; this table stores per-member vote state only. The rebuild never
--   dropped community_post_metrics, so displayed scores survived the outage and
--   restoring an empty vote table cannot change them. This file therefore does
--   NOT recompute any counter — it ends with a read-only drift report instead.
--
-- ORDERING (why 003 and not a later number)
--   scripts/auto_migrate.php sorts full paths, so every file in
--   database/migrations/ root is applied before this subdirectory file, and
--   community/000_drop_legacy.sql (which drops the legacy shape) is applied
--   before 003 restores it. community/2026_12_14_full_rebuild.sql sorts AFTER
--   this file and used to drop the table again, which would undo 003 on a fresh
--   host; that DROP was removed in this same change and replaced by a pointer
--   here. lib/setup_databases.php also lists this file immediately after 020 for
--   the Admin Setup path, which runs the rebuild through a CREATE-only converger
--   that never drops.
--
-- TIDB NOTES
--   No stored procedures, no CHECK constraints, no delimiter blocks. Conditional
--   DDL uses the repository's existing idiom: a count from INFORMATION_SCHEMA
--   into a user variable, then SET @sql = IF(...) / PREPARE / EXECUTE, exactly as
--   022_community_feed_algorithm.sql does.
-- ============================================================================

-- ----------------------------------------------------------------------------
-- 1. The table, matching 020_community_social_decoupled.sql statement for
--    statement (lower-case name and column spellings everywhere, so the SQL,
--    includes/schema_guard.php and health.php all agree on one identifier).
-- ----------------------------------------------------------------------------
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

-- ----------------------------------------------------------------------------
-- 2. One vote per member per post.
--    uq_post_user is what api/community/vote.php's
--      INSERT INTO community_post_votes (...) VALUES (...)
--      ON DUPLICATE KEY UPDATE vote = VALUES(vote), ...
--    depends on: without it a double-tapped button inserts a second row and the
--    score drifts by +2. Created above for fresh hosts; re-created here for a
--    host that already had the table from an older 020 run without the key.
-- ----------------------------------------------------------------------------
SET @vayuma_uq_post_user = (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'community_post_votes' AND INDEX_NAME = 'uq_post_user'
);
SET @vayuma_sql = IF(
  @vayuma_uq_post_user = 0,
  'ALTER TABLE community_post_votes ADD UNIQUE KEY uq_post_user (post_key, user_id)',
  'SELECT ''uq_post_user already present'''
);
PREPARE vayuma_stmt FROM @vayuma_sql; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- ----------------------------------------------------------------------------
-- 3. Idempotency index, scoped to the post.
--    020 created uq_vote_mutation as (user_id, client_mutation_id). The write
--    path cannot rely on that shape: assets/js/community.js sends a
--    client_mutation_id per queued action and api/community/vote.php looks the
--    row up with WHERE user_id = ? AND client_mutation_id = ? AND post_key = ?,
--    so one id reused across two posts would land on the OTHER post's row and
--    ON DUPLICATE KEY UPDATE would silently move a vote instead of recording it.
--    (user_id, client_mutation_id, post_key) is what the lookup actually assumes,
--    and it is implied by uq_post_user, so converting can never fail on
--    duplicate data.
--    Both counts are taken up front: TiDB applies index changes asynchronously,
--    so re-reading INFORMATION_SCHEMA between DROP and ADD could race.
-- ----------------------------------------------------------------------------
SET @vayuma_mutation_legacy = (
  SELECT COUNT(*) FROM (
    SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'community_post_votes' AND INDEX_NAME = 'uq_vote_mutation'
    GROUP BY INDEX_NAME HAVING COUNT(DISTINCT COLUMN_NAME) = 2
  ) vayuma_legacy
);
SET @vayuma_mutation_wide = (
  SELECT COUNT(*) FROM (
    SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'community_post_votes' AND INDEX_NAME = 'uq_vote_mutation'
    GROUP BY INDEX_NAME HAVING COUNT(DISTINCT COLUMN_NAME) = 3
  ) vayuma_wide
);
SET @vayuma_sql = IF(
  @vayuma_mutation_legacy = 1,
  'ALTER TABLE community_post_votes DROP INDEX uq_vote_mutation',
  'SELECT ''no 2-column uq_vote_mutation to drop'''
);
PREPARE vayuma_stmt FROM @vayuma_sql; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @vayuma_sql = IF(
  @vayuma_mutation_legacy = 0 AND @vayuma_mutation_wide = 0,
  'ALTER TABLE community_post_votes ADD UNIQUE KEY uq_vote_mutation (user_id, client_mutation_id, post_key)',
  'SELECT ''uq_vote_mutation already post-scoped or just dropped'''
);
PREPARE vayuma_stmt FROM @vayuma_sql; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- ----------------------------------------------------------------------------
-- 4. Supporting reads (guarded; 022 may already have created them).
-- ----------------------------------------------------------------------------
SET @vayuma_sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'community_post_votes' AND INDEX_NAME = 'idx_post_vote') = 0,
  'CREATE INDEX idx_post_vote ON community_post_votes (post_key, vote)',
  'SELECT ''idx_post_vote present'''
);
PREPARE vayuma_stmt FROM @vayuma_sql; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @vayuma_sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'community_post_votes' AND INDEX_NAME = 'idx_user_id') = 0,
  'CREATE INDEX idx_user_id ON community_post_votes (user_id)',
  'SELECT ''idx_user_id present'''
);
PREPARE vayuma_stmt FROM @vayuma_sql; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- ----------------------------------------------------------------------------
-- 5. Recover any votes still held by the profile_id-era table.
--    On hosts that ran community/2026_12_14_full_rebuild.sql the rebuild also
--    dropped and recreated community_votes, so this normally imports zero rows —
--    that is the honest outcome, not a failure. On hosts that only ran
--    000_drop_legacy.sql (or an older 020-era database) it recovers real data.
--    Guarded because community_votes may not exist at all here.
-- ----------------------------------------------------------------------------
SET @vayuma_legacy_votes = (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('community_votes', 'community_profiles', 'community_posts')
);
SET @vayuma_sql = IF(
  @vayuma_legacy_votes = 3,
  'INSERT IGNORE INTO community_post_votes (post_key, user_id, vote, created_at)
   SELECT LPAD(LOWER(HEX(v.target_id)), 16, ''0''), p.user_id, v.vote, v.created_at
   FROM community_votes v
   JOIN community_profiles p ON p.id = v.profile_id
   JOIN community_posts cpo ON cpo.id = v.target_id
   WHERE v.target_type = ''post'' AND v.vote IN (1, -1) AND p.user_id IS NOT NULL',
  'SELECT ''community_votes era table not present — nothing to recover'''
);
PREPARE vayuma_stmt FROM @vayuma_sql; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- ----------------------------------------------------------------------------
-- 6. Verification: the state the diagnostics now report.
-- ----------------------------------------------------------------------------
SELECT
  'community_post_votes' AS table_name,
  IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'community_post_votes'), 'present', 'MISSING') AS exists_now,
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'community_post_votes' AND INDEX_NAME = 'uq_post_user') AS uq_post_user_columns,
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'community_post_votes' AND INDEX_NAME = 'uq_vote_mutation') AS uq_vote_mutation_columns,
  (SELECT COUNT(*) FROM community_post_votes) AS restored_votes;

-- Read-only drift report. A post_key that has votes whose agreed score does not
-- match community_post_metrics is a counter that was written while the vote
-- table was gone. Review these before changing anything; do not blanket-rebuild
-- the counters from an empty or partially-restored vote table.
SELECT
  v.post_key,
  SUM(v.vote = 1) AS votes_up,
  SUM(v.vote = -1) AS votes_down,
  SUM(v.vote) AS votes_score,
  m.upvotes AS metrics_upvotes,
  m.downvotes AS metrics_downvotes,
  m.score AS metrics_score
FROM community_post_votes v
LEFT JOIN community_post_metrics m ON m.post_key = v.post_key
GROUP BY v.post_key, m.upvotes, m.downvotes, m.score
HAVING votes_score <> COALESCE(metrics_score, 0)
LIMIT 200;
