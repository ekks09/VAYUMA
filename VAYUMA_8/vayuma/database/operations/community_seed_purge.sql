-- PERMANENT seeded-post purge for the current rebuilt community schema.
-- Backup first. Run once with @confirm_seed_purge = 0 to inspect the preview.
-- If and only if the selected rows are exactly the obsolete seeded posts,
-- edit the variable to 1 and run again. Member-authored posts are excluded by
-- the official-profile + non-NULL seed_key selector. Child interactions on
-- those seeded posts (comments, votes, reports, bookmarks, views, media and
-- notifications) are deleted too. This cannot be rolled back after COMMIT.
-- STOP if any table/column is missing; do not adapt this against an older schema
-- without a separate review.
USE vayuma_db;

SET @confirm_seed_purge := 0;
SET @seeded_post_count := (
  SELECT COUNT(*)
    FROM community_posts p
    JOIN community_profiles a ON a.id = p.author_id
   WHERE a.handle_lc = 'vayuma_vc'
     AND p.seed_key IS NOT NULL
);

SELECT @seeded_post_count AS candidate_seeded_posts,
       SUM(p.image_url IS NULL OR p.image_url = '') AS candidates_without_image
FROM community_posts p
JOIN community_profiles a ON a.id = p.author_id
WHERE a.handle_lc = 'vayuma_vc'
  AND p.seed_key IS NOT NULL;

SELECT p.id, p.seed_key, p.title, p.status, p.image_url
FROM community_posts p
JOIN community_profiles a ON a.id = p.author_id
WHERE a.handle_lc = 'vayuma_vc'
  AND p.seed_key IS NOT NULL
ORDER BY p.id
LIMIT 200;

-- First run: leave confirmation at 0, review the SELECT output, and stop.
-- Second run: after confirming/backup, change the setting above to 1.
START TRANSACTION;

DELETE FROM community_votes
 WHERE @confirm_seed_purge = 1
   AND target_type = 'comment'
   AND target_id IN (
     SELECT c.id FROM community_comments c
      WHERE c.post_id IN (
        SELECT p.id FROM community_posts p
        JOIN community_profiles a ON a.id = p.author_id
        WHERE a.handle_lc = 'vayuma_vc' AND p.seed_key IS NOT NULL
      )
   );
DELETE FROM community_votes
 WHERE @confirm_seed_purge = 1
   AND target_type = 'post'
   AND target_id IN (
     SELECT p.id FROM community_posts p
     JOIN community_profiles a ON a.id = p.author_id
     WHERE a.handle_lc = 'vayuma_vc' AND p.seed_key IS NOT NULL
   );
DELETE FROM community_reports
 WHERE @confirm_seed_purge = 1
   AND ((target_type = 'post' AND target_id IN (
         SELECT p.id FROM community_posts p JOIN community_profiles a ON a.id = p.author_id
         WHERE a.handle_lc = 'vayuma_vc' AND p.seed_key IS NOT NULL
       ))
     OR (target_type = 'comment' AND target_id IN (
         SELECT c.id FROM community_comments c WHERE c.post_id IN (
           SELECT p.id FROM community_posts p JOIN community_profiles a ON a.id = p.author_id
           WHERE a.handle_lc = 'vayuma_vc' AND p.seed_key IS NOT NULL
         )
       )));
DELETE FROM community_notifications
 WHERE @confirm_seed_purge = 1
   AND (post_id IN (
         SELECT p.id FROM community_posts p JOIN community_profiles a ON a.id = p.author_id
         WHERE a.handle_lc = 'vayuma_vc' AND p.seed_key IS NOT NULL
       )
     OR comment_id IN (
         SELECT c.id FROM community_comments c WHERE c.post_id IN (
           SELECT p.id FROM community_posts p JOIN community_profiles a ON a.id = p.author_id
           WHERE a.handle_lc = 'vayuma_vc' AND p.seed_key IS NOT NULL
         )
       ));
DELETE FROM community_hidden_posts
 WHERE @confirm_seed_purge = 1
   AND post_id IN (
     SELECT p.id FROM community_posts p JOIN community_profiles a ON a.id = p.author_id
     WHERE a.handle_lc = 'vayuma_vc' AND p.seed_key IS NOT NULL
   );
DELETE FROM community_bookmarks
 WHERE @confirm_seed_purge = 1
   AND post_id IN (
     SELECT p.id FROM community_posts p JOIN community_profiles a ON a.id = p.author_id
     WHERE a.handle_lc = 'vayuma_vc' AND p.seed_key IS NOT NULL
   );
DELETE FROM community_post_views
 WHERE @confirm_seed_purge = 1
   AND post_id IN (
     SELECT p.id FROM community_posts p JOIN community_profiles a ON a.id = p.author_id
     WHERE a.handle_lc = 'vayuma_vc' AND p.seed_key IS NOT NULL
   );
DELETE FROM community_post_media
 WHERE @confirm_seed_purge = 1
   AND post_id IN (
     SELECT p.id FROM community_posts p JOIN community_profiles a ON a.id = p.author_id
     WHERE a.handle_lc = 'vayuma_vc' AND p.seed_key IS NOT NULL
   );
DELETE FROM community_seed_log
 WHERE @confirm_seed_purge = 1
   AND (post_id IN (
         SELECT p.id FROM community_posts p JOIN community_profiles a ON a.id = p.author_id
         WHERE a.handle_lc = 'vayuma_vc' AND p.seed_key IS NOT NULL
       )
     OR seed_key IN (
         SELECT p.seed_key FROM community_posts p JOIN community_profiles a ON a.id = p.author_id
         WHERE a.handle_lc = 'vayuma_vc' AND p.seed_key IS NOT NULL
       ));
DELETE FROM community_comments
 WHERE @confirm_seed_purge = 1
   AND post_id IN (
     SELECT p.id FROM community_posts p JOIN community_profiles a ON a.id = p.author_id
     WHERE a.handle_lc = 'vayuma_vc' AND p.seed_key IS NOT NULL
   );
DELETE p FROM community_posts p
JOIN community_profiles a ON a.id = p.author_id
WHERE @confirm_seed_purge = 1
  AND a.handle_lc = 'vayuma_vc'
  AND p.seed_key IS NOT NULL;

COMMIT;

SELECT COUNT(*) AS seeded_posts_left
FROM community_posts p
JOIN community_profiles a ON a.id = p.author_id
WHERE a.handle_lc = 'vayuma_vc'
  AND p.seed_key IS NOT NULL;
