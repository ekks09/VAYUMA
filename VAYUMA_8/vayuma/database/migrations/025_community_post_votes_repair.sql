-- ============================================================================
-- VAYUMA — community_post_votes repair (2026-12-24)
--
-- WHY: database/migrations/community/2026_12_14_full_rebuild.sql DROPS
-- community_post_votes (it belongs to the decoupled 020 layer, not the core
-- rebuild) but does not recreate it. A database taken through the rebuild
-- therefore has no vote table at all, and api/community/vote.php fails on
-- every tap. This script is idempotent — safe to run in the TiDB SQL editor
-- any number of times, and safe on hosts where 020 already created the
-- table: every change is guarded by an INFORMATION_SCHEMA check.
--
-- It also widens uq_vote_mutation from 020's original 2-column shape
-- (user_id, client_mutation_id) to include post_key, matching vote.php's
-- per-post idempotency check, and recovers per-member votes that still
-- exist in the profile_id-era community_votes table. Displayed scores are
-- NEVER rebuilt here: community_post_metrics remains authoritative.
--
-- Companion code fixes shipped with this migration: vote.php toggle-off
-- metrics, community.js mutation-id length, post.php guarded legacy joins.
-- ============================================================================

USE vayuma_db;

-- ============================================================================
-- SECTION 0 (read-only). What this host actually has, before you change it.
-- ============================================================================
SELECT t.table_name,
       IF(t.table_name IS NULL, 'MISSING', 'present') AS state
  FROM (SELECT 'community_post_votes' AS table_name) x
  LEFT JOIN INFORMATION_SCHEMA.TABLES t
    ON t.TABLE_SCHEMA = DATABASE() AND t.TABLE_NAME = x.table_name;

SELECT TABLE_NAME, INDEX_NAME,
       GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS columns_in_index
  FROM INFORMATION_SCHEMA.STATISTICS
 WHERE TABLE_SCHEMA = DATABASE()
   AND TABLE_NAME IN ('community_post_votes', 'community_post_metrics', 'community_votes')
 GROUP BY TABLE_NAME, INDEX_NAME
 ORDER BY TABLE_NAME, INDEX_NAME;

SELECT 'community_votes rows (recovery source)' AS what, COUNT(*) AS n
  FROM community_votes WHERE target_type = 'post'
UNION ALL SELECT 'community_post_metrics rows (authoritative counters)', COUNT(*) FROM community_post_metrics;


-- ============================================================================
-- SECTION 0b. Wrong-shape guard. database/TIDB_SYNC_2026-12-10.sql creates
--             a DIFFERENT community_post_votes (post_id + value, FK to
--             farmer_circle_posts). CREATE TABLE IF NOT EXISTS below would
--             silently keep that shape and vote.php would fail on the
--             missing post_key column. If that shape is present, rename it
--             aside (never drop) so Section 1 creates the decoupled table;
--             its votes are copied over in Section 1b. Drop the renamed
--             table yourself once you have verified the copy.
-- ============================================================================
SET @vayuma_wrong_shape = (SELECT COUNT(*) FROM (
    SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'community_post_votes') a);
SET @vayuma_has_post_key = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'community_post_votes' AND COLUMN_NAME = 'post_key');
SET @vayuma_has_post_id = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'community_post_votes' AND COLUMN_NAME = 'post_id');
SET @vayuma_has_backup = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'community_post_votes_pre020_backup');

SET @vayuma_sql = IF(@vayuma_wrong_shape = 1 AND @vayuma_has_post_key = 0 AND @vayuma_has_post_id = 1 AND @vayuma_has_backup = 0,
  'RENAME TABLE community_post_votes TO community_post_votes_pre020_backup',
  'SELECT ''community_post_votes absent, already post_key-shaped, or backup already exists - no rename''');
PREPARE vayuma_stmt FROM @vayuma_sql; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;


-- ============================================================================
-- SECTION 1. Restore the table. post_key is the source of truth.
--            Identical to 020_community_social_decoupled.sql, with the
--            idempotency key widened to include post_key.
-- ============================================================================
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

-- One vote per member per post. api/community/vote.php's
--   INSERT ... ON DUPLICATE KEY UPDATE vote = VALUES(vote)
-- depends on this; without it a double-tapped button inserts a second row.
SET @vayuma_sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'community_post_votes' AND INDEX_NAME = 'uq_post_user') = 0,
  'ALTER TABLE community_post_votes ADD UNIQUE KEY uq_post_user (post_key, user_id)',
  'SELECT ''uq_post_user already present''');
PREPARE vayuma_stmt FROM @vayuma_sql; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- Widen the idempotency key if this host has 020's 2-column shape.
-- Both counts are taken up front: TiDB applies index changes asynchronously, so
-- re-reading INFORMATION_SCHEMA between DROP and ADD can race.
SET @vayuma_mutation_legacy = (SELECT COUNT(*) FROM (
    SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'community_post_votes' AND INDEX_NAME = 'uq_vote_mutation'
     GROUP BY INDEX_NAME HAVING COUNT(DISTINCT COLUMN_NAME) = 2) a);
SET @vayuma_mutation_wide = (SELECT COUNT(*) FROM (
    SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'community_post_votes' AND INDEX_NAME = 'uq_vote_mutation'
     GROUP BY INDEX_NAME HAVING COUNT(DISTINCT COLUMN_NAME) = 3) b);

SET @vayuma_sql = IF(@vayuma_mutation_legacy = 1,
  'ALTER TABLE community_post_votes DROP INDEX uq_vote_mutation',
  'SELECT ''no 2-column uq_vote_mutation to drop''');
PREPARE vayuma_stmt FROM @vayuma_sql; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @vayuma_sql = IF(@vayuma_mutation_legacy = 0 AND @vayuma_mutation_wide = 0,
  'ALTER TABLE community_post_votes ADD UNIQUE KEY uq_vote_mutation (user_id, client_mutation_id, post_key)',
  'SELECT ''uq_vote_mutation already post-scoped''');
PREPARE vayuma_stmt FROM @vayuma_sql; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @vayuma_sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'community_post_votes' AND INDEX_NAME = 'idx_post_vote') = 0,
  'CREATE INDEX idx_post_vote ON community_post_votes (post_key, vote)', 'SELECT 1');
PREPARE vayuma_stmt FROM @vayuma_sql; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @vayuma_sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'community_post_votes' AND INDEX_NAME = 'idx_user_id') = 0,
  'CREATE INDEX idx_user_id ON community_post_votes (user_id)', 'SELECT 1');
PREPARE vayuma_stmt FROM @vayuma_sql; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;


-- ============================================================================
-- SECTION 1b. Copy votes out of a renamed TIDB_SYNC-era table (Section 0b),
--             if one was set aside. value 0 rows were cleared votes in that
--             shape and are skipped. INSERT IGNORE keeps any newer vote
--             already recorded in the restored table.
-- ============================================================================
SET @vayuma_backup_votes = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'community_post_votes_pre020_backup');
SET @vayuma_backup_value = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'community_post_votes_pre020_backup' AND COLUMN_NAME = 'value');
SET @vayuma_sql = IF(@vayuma_backup_votes = 1 AND @vayuma_backup_value = 1,
  'INSERT IGNORE INTO community_post_votes (post_key, user_id, vote, created_at)
   SELECT LPAD(LOWER(HEX(post_id)), 16, ''0''), user_id, value, created_at
     FROM community_post_votes_pre020_backup
    WHERE value IN (1, -1)',
  'SELECT ''no renamed pre-020 community_post_votes backup to copy from''');
PREPARE vayuma_stmt FROM @vayuma_sql; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;


-- ============================================================================
-- SECTION 2. Recover votes that still exist in the profile_id-era table.
--            community_votes was keyed (profile_id, target_type, target_id).
--            post_key for a farmer post is sprintf('%016x', community_posts.id).
--            On the host that ran 2026_12_14_full_rebuild this imports ZERO rows
--            (that script dropped community_votes too). That is the honest
--            outcome, not a failure — the per-member votes are gone, the scores
--            in community_post_metrics are not.
-- ============================================================================
SET @vayuma_legacy_votes = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME IN ('community_votes', 'community_profiles', 'community_posts'));
SET @vayuma_sql = IF(@vayuma_legacy_votes = 3,
  'INSERT IGNORE INTO community_post_votes (post_key, user_id, vote, created_at)
   SELECT LPAD(LOWER(HEX(v.target_id)), 16, ''0''), p.user_id, v.vote, v.created_at
     FROM community_votes v
     JOIN community_profiles p ON p.id = v.profile_id
     JOIN community_posts cpo ON cpo.id = v.target_id
    WHERE v.target_type = ''post'' AND v.vote IN (1, -1) AND p.user_id IS NOT NULL',
  'SELECT ''community_votes era tables not all present - nothing to recover''');
PREPARE vayuma_stmt FROM @vayuma_sql; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;


-- ============================================================================
-- SECTION 3. Verify, then look for drift. Do NOT rebuild the counters: they are
--            authoritative for displayed scores and this table only holds
--            per-member vote state.
-- ============================================================================
SELECT 'community_post_votes' AS table_name,
       IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'community_post_votes'), 'present', 'STILL MISSING') AS exists_now,
       (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'community_post_votes' AND INDEX_NAME = 'uq_post_user') AS uq_post_user_columns,
       (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'community_post_votes' AND INDEX_NAME = 'uq_vote_mutation') AS uq_vote_mutation_columns,
       (SELECT COUNT(*) FROM community_post_votes) AS votes_now;

SELECT v.post_key,
       SUM(v.vote = 1)  AS votes_up,
       SUM(v.vote = -1) AS votes_down,
       SUM(v.vote)      AS votes_score,
       m.upvotes AS metrics_upvotes, m.downvotes AS metrics_downvotes, m.score AS metrics_score
  FROM community_post_votes v
  LEFT JOIN community_post_metrics m ON m.post_key = v.post_key
 GROUP BY v.post_key, m.upvotes, m.downvotes, m.score
HAVING votes_score <> COALESCE(metrics_score, 0)
 LIMIT 200;
