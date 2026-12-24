-- 22_community_heartbeat.sql  (2026-12-22)
-- State + lease row for the source-less community engine
-- (lib/community/heartbeat.php). Safe to re-run: IF NOT EXISTS everywhere.
--
-- Why: the ingestion pipeline (GitHub Action + artifact + cron) cannot run on the
-- free tier, so the feed now sustains itself from an approved editorial bank. This
-- table is only the coordinator — it holds the tick lease and today's publish count.

CREATE TABLE IF NOT EXISTS community_heartbeat_state (
  lease_key VARCHAR(32) NOT NULL PRIMARY KEY,
  last_run_at DATETIME NULL,
  day_key CHAR(10) NOT NULL DEFAULT '',
  published_today INT NOT NULL DEFAULT 0,
  last_report TEXT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed the lease row so the first tick claims cleanly.
INSERT INTO community_heartbeat_state (lease_key, last_run_at, day_key, published_today)
SELECT 'community_heartbeat', NULL, '', 0
WHERE NOT EXISTS (SELECT 1 FROM community_heartbeat_state WHERE lease_key = 'community_heartbeat');

-- Heartbeat posts are identified by seed_key = 'hb:<prompt-key>:<YYYY-MM>'.
-- community_posts already has UNIQUE (seed_key), which is the idempotency guard.
-- Inspect what the engine has published:
--   SELECT seed_key, circle_slug, title, created_at FROM community_posts
--    WHERE seed_key LIKE 'hb:%' ORDER BY created_at DESC;
-- Remove the engine's output again (audit only after review):
--   DELETE FROM community_posts WHERE seed_key LIKE 'hb:%';

-- 2026-12-22 (follow-up): the live deployment runs a 16th circle, 'general', that the
-- original rebuild seed omitted. The heartbeat's editorial bank writes prompts into it,
-- and a post whose circle_slug has no row here is invisible to the circle tabs.
-- Safe to re-run; existing rows are untouched.
INSERT IGNORE INTO community_circles (slug, name, description, accent, sort_order)
VALUES ('general', 'General', 'Anything else from the shamba — daily updates, photos and quick questions.',
        '#34D399', 1);

-- What the engine published, and what a member can actually load:
--   SELECT seed_key, circle_slug, title FROM community_posts WHERE seed_key LIKE 'hb:%' ORDER BY id DESC;
--   SELECT COUNT(*) AS feed_visible FROM community_posts p WHERE p.status='published'
--     AND (p.valid_until IS NULL OR p.valid_until >= CURDATE())
--     AND (p.seed_key IS NULL OR p.seed_key NOT LIKE 'vf-%')
--     AND (p.seed_key IS NULL OR p.seed_key NOT LIKE 'kn:%' OR RIGHT(p.seed_key,4)=':1:1');
