-- Community seed cleanup (review-first; not run automatically).
-- Intended only for the current community_profiles/community_posts schema.
-- It never targets member-authored posts: candidates must be authored by the
-- official Vayuma profile AND have a non-NULL seed_key.
--
-- Step 1: run the read-only preview below. Confirm the count and examples are
-- exactly the old generated seed posts you intend to remove. Export a TiDB
-- backup first. If the query returns an unknown table/column, STOP; the live
-- DB is on a different schema version and this cleanup does not apply.
USE vayuma_db;

SELECT p.status,
       COUNT(*) AS seeded_posts,
       SUM(p.image_url IS NULL OR p.image_url = '') AS without_image,
       SUM(p.comment_count) AS stored_comment_count,
       MIN(p.id) AS first_post_id,
       MAX(p.id) AS last_post_id
FROM community_posts p
JOIN community_profiles a ON a.id = p.author_id
WHERE a.handle_lc = 'vayuma_vc'
  AND p.seed_key IS NOT NULL
GROUP BY p.status
ORDER BY p.status;

SELECT p.id, p.seed_key, p.title, p.status, p.image_url, p.source_name, p.source_url
FROM community_posts p
JOIN community_profiles a ON a.id = p.author_id
WHERE a.handle_lc = 'vayuma_vc'
  AND p.seed_key IS NOT NULL
ORDER BY p.id
LIMIT 100;

-- Step 2 (manual, only after reviewing the preview and taking a backup):
-- Uncomment the following UPDATE to remove these seeded rows from the public
-- feed. This is a reversible soft-removal; it preserves comments/votes for
-- audit and recovery. Ordinary member-authored posts are not touched.
-- UPDATE community_posts p
-- JOIN community_profiles a ON a.id = p.author_id
-- SET p.status = 'removed'
-- WHERE a.handle_lc = 'vayuma_vc'
--   AND p.seed_key IS NOT NULL
--   AND p.status IN ('published','pending_review');
