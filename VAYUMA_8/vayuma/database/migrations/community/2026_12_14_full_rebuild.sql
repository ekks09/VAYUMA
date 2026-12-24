-- ============================================================================
-- VAYUMA COMMUNITY — FULL DROP + REBUILD  (2026-12-14)
-- Copy everything below into the TiDB SQL editor and run it ONCE.
--
-- WHY: the live database carried a mix of two community eras (legacy
-- farmer_circles-era shapes + the new community_* core). That mix made the
-- post importer silently skip rows and the feed fail on missing columns.
-- This script removes EVERY current community_* table and rebuilds one
-- correct schema that matches the application code exactly, then seeds the
-- 16 feed circles and the official @Vayuma_VC profile.
--
-- It does NOT touch: users, produce_listings, orders, farms, payments, or the
-- legacy farmer_circles tables (the value-chain + buyer-inquiry inbox use
-- those). After it finishes: open Staff Access > Database Setup > Import
-- community posts to reload the 52,800-post corpus (the import detects an
-- empty database and starts from the first post automatically).
-- ============================================================================

-- ----------------------------------------------------------------------------
-- 1. REMOVE the current community schema (every shape we have ever shipped).
-- ----------------------------------------------------------------------------
USE vayuma_db;
SET NAMES utf8mb4;

DROP TABLE IF EXISTS community_seed_log;
DROP TABLE IF EXISTS community_hidden_posts;
DROP TABLE IF EXISTS community_blocks;
DROP TABLE IF EXISTS community_reports;
DROP TABLE IF EXISTS community_notifications;
DROP TABLE IF EXISTS community_comments;
DROP TABLE IF EXISTS community_bookmarks;
DROP TABLE IF EXISTS community_votes;
DROP TABLE IF EXISTS community_follows;
DROP TABLE IF EXISTS community_post_views;
DROP TABLE IF EXISTS community_rate;
DROP TABLE IF EXISTS community_circle_members;
DROP TABLE IF EXISTS community_post_media;
DROP TABLE IF EXISTS community_inquiries;
DROP TABLE IF EXISTS community_posts;
DROP TABLE IF EXISTS community_circles;
DROP TABLE IF EXISTS community_profiles;
-- legacy-era leftovers seen on older databases:
DROP TABLE IF EXISTS community_post_reactions;
-- community_post_votes is NOT dropped here. It belongs to the decoupled post_key era
-- (020_community_social_decoupled.sql), this script never recreates it, and
-- api/community/vote.php writes it on every vote — so dropping it here left hosts with a
-- broken vote path and no migration that restored it. Its legacy (post_id) shape is
-- cleaned up by 000_drop_legacy.sql, which sorts before the restore. Hosts that already
-- ran the earlier version of this file get the table back from
-- community/003_restore_decoupled_votes.sql.
DROP TABLE IF EXISTS community_presence;

-- ----------------------------------------------------------------------------
-- 1b. One users column the community inbox reads (avatar on the sender row).
--     Guarded ALTER: adds it only when missing, never touches existing data.
-- ----------------------------------------------------------------------------
SET @has_avatar = (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'avatar_url');
SET @ddl = IF(@has_avatar = 0, 'ALTER TABLE users ADD COLUMN avatar_url VARCHAR(255) NULL', 'SELECT "users.avatar_url exists"');
PREPARE st FROM @ddl; EXECUTE st; DEALLOCATE PREPARE st;

-- ----------------------------------------------------------------------------
-- 2. THE CORRECT SCHEMA — community core (15 tables).
-- ----------------------------------------------------------------------------

USE vayuma_db;

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS community_profiles (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id INT NULL,                                -- <USERS_ID_TYPE>; NULL = official @Vayuma_VC
  handle VARCHAR(20) NULL,
  handle_lc VARCHAR(20) NULL,
  display_name VARCHAR(60) NOT NULL DEFAULT '',
  bio VARCHAR(160) NOT NULL DEFAULT '',
  county VARCHAR(48) NULL,
  is_official TINYINT(1) NOT NULL DEFAULT 0,
  is_banned TINYINT(1) NOT NULL DEFAULT 0,
  is_trusted TINYINT(1) NOT NULL DEFAULT 0,        -- Field Reporter (spec §9.12)
  handle_changes TINYINT UNSIGNED NOT NULL DEFAULT 0,
  handle_dismissals TINYINT UNSIGNED NOT NULL DEFAULT 0,
  data_saver TINYINT(1) NOT NULL DEFAULT 0,
  lang CHAR(2) NOT NULL DEFAULT 'en',
  post_karma INT NOT NULL DEFAULT 0,
  comment_karma INT NOT NULL DEFAULT 0,
  followers_count INT UNSIGNED NOT NULL DEFAULT 0,
  following_count INT UNSIGNED NOT NULL DEFAULT 0,
  onboarded_at TIMESTAMP NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_user (user_id),
  UNIQUE KEY uq_handle (handle_lc)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_circles (
  slug VARCHAR(32) NOT NULL PRIMARY KEY,
  name VARCHAR(48) NOT NULL,
  description VARCHAR(160) NOT NULL DEFAULT '',
  accent CHAR(7) NOT NULL DEFAULT '#34D399',
  rules_json TEXT NULL,
  member_count INT UNSIGNED NOT NULL DEFAULT 0,
  sort_order SMALLINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_circle_members (
  profile_id BIGINT UNSIGNED NOT NULL,
  circle_slug VARCHAR(32) NOT NULL,
  muted TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (profile_id, circle_slug),
  KEY idx_circle (circle_slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_posts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  author_id BIGINT UNSIGNED NOT NULL,              -- community_profiles.id
  post_type ENUM('vc_guide','vc_alert','vc_market','farmer_live') NOT NULL DEFAULT 'vc_guide',
  circle_slug VARCHAR(32) NOT NULL,
  flair ENUM('question','guide','alert','success','market','tip') NOT NULL DEFAULT 'guide',
  county_tag VARCHAR(48) NULL,                     -- NULL or 'All Kenya' = national
  title VARCHAR(220) NOT NULL,
  body TEXT NOT NULL,
  search_text VARCHAR(1200) NOT NULL DEFAULT '',
  image_url VARCHAR(512) NULL,
  image_w SMALLINT UNSIGNED NULL,
  image_h SMALLINT UNSIGNED NULL,
  image_color CHAR(7) NULL,
  image_kind ENUM('photo','card') NULL,
  image_credit VARCHAR(160) NULL,
  image_license VARCHAR(40) NULL,
  source_name VARCHAR(120) NULL,
  source_title VARCHAR(220) NULL,
  source_url VARCHAR(512) NULL,
  source_license VARCHAR(40) NULL,
  source_year SMALLINT UNSIGNED NULL,
  content_hash CHAR(40) NULL,                      -- sha1(normalized title+body); dedupe
  seed_key VARCHAR(64) NULL,                       -- pipeline idempotency key
  risk_tier CHAR(1) NOT NULL DEFAULT 'A',          -- A safe / B doses+chemicals / C health claims
  quality_score FLOAT NOT NULL DEFAULT 0.5,
  shuffle_bucket TINYINT UNSIGNED NOT NULL DEFAULT 0,  -- 0..63, random at insert
  upvotes INT NOT NULL DEFAULT 0,
  downvotes INT NOT NULL DEFAULT 0,
  score INT NOT NULL DEFAULT 0,
  comment_count INT NOT NULL DEFAULT 0,
  report_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  status ENUM('published','pending_review','hidden','removed') NOT NULL DEFAULT 'pending_review',
  valid_until DATE NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_hash (content_hash),
  UNIQUE KEY uq_seed (seed_key),
  KEY idx_pool (post_type, circle_slug, status, shuffle_bucket, id),
  KEY idx_pool_county (post_type, county_tag, status, shuffle_bucket, id),
  KEY idx_fresh (post_type, status, created_at),
  KEY idx_circle_new (circle_slug, status, id),
  KEY idx_top (status, score, quality_score, id),
  KEY idx_author (author_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_post_views (
  profile_id BIGINT UNSIGNED NOT NULL,
  post_id BIGINT UNSIGNED NOT NULL,
  viewed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (profile_id, post_id),
  KEY idx_recycle (profile_id, viewed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_votes (
  profile_id BIGINT UNSIGNED NOT NULL,
  target_type ENUM('post','comment') NOT NULL,
  target_id BIGINT UNSIGNED NOT NULL,
  vote TINYINT NOT NULL,                           -- 1 or -1 (row deleted when cleared)
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (profile_id, target_type, target_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_bookmarks (
  profile_id BIGINT UNSIGNED NOT NULL,
  post_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (profile_id, post_id),
  KEY idx_recent (profile_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_follows (
  follower_id BIGINT UNSIGNED NOT NULL,
  following_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (follower_id, following_id),
  KEY idx_following (following_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_comments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  post_id BIGINT UNSIGNED NOT NULL,
  author_id BIGINT UNSIGNED NOT NULL,
  parent_id BIGINT UNSIGNED NULL,
  depth TINYINT UNSIGNED NOT NULL DEFAULT 0,
  body VARCHAR(1000) NOT NULL,
  upvotes INT NOT NULL DEFAULT 0,
  downvotes INT NOT NULL DEFAULT 0,
  score INT NOT NULL DEFAULT 0,
  reply_count INT NOT NULL DEFAULT 0,
  request_id CHAR(26) NULL,                        -- client idempotency key
  status ENUM('published','hidden','removed','deleted') NOT NULL DEFAULT 'published',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_req (author_id, request_id),
  KEY idx_post (post_id, parent_id, id),
  KEY idx_post_top (post_id, score)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_notifications (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  profile_id BIGINT UNSIGNED NOT NULL,
  type ENUM('reply_post','reply_comment','follow','milestone','mod_action') NOT NULL,
  actor_id BIGINT UNSIGNED NULL,
  post_id BIGINT UNSIGNED NULL,
  post_key VARCHAR(64) NULL,
  comment_id BIGINT UNSIGNED NULL,
  meta VARCHAR(255) NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_inbox (profile_id, is_read, id),
  KEY idx_notification_post_key (post_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_reports (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  reporter_id BIGINT UNSIGNED NOT NULL,
  target_type ENUM('post','comment','profile') NOT NULL,
  target_id BIGINT UNSIGNED NOT NULL,
  reason ENUM('spam','scam','harmful_advice','abuse','wrong_info','other') NOT NULL,
  note VARCHAR(255) NULL,
  status ENUM('open','actioned','dismissed') NOT NULL DEFAULT 'open',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_once (reporter_id, target_type, target_id),
  KEY idx_open (status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_blocks (
  blocker_id BIGINT UNSIGNED NOT NULL,
  blocked_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (blocker_id, blocked_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_hidden_posts (
  profile_id BIGINT UNSIGNED NOT NULL,
  post_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (profile_id, post_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_rate (
  profile_id BIGINT UNSIGNED NOT NULL,
  action VARCHAR(24) NOT NULL,
  window_start INT UNSIGNED NOT NULL,              -- unix time floored to the window
  n SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (profile_id, action, window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_seed_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  seed_key VARCHAR(64) NOT NULL,
  source_url VARCHAR(512) NULL,
  source_license VARCHAR(40) NULL,
  outcome ENUM('published','pending_review','rejected') NOT NULL,
  reject_reason VARCHAR(120) NULL,
  post_id BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_seed (seed_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- ----------------------------------------------------------------------------
-- 2b. Value-chain + buyer-inquiry tables (community_inbox.php keeps its
--     buyer-inquiry inbox). community_post_media carries NO cross-era foreign
--     key on purpose: both the new community posts and the legacy value-chain
--     posts reference it by id.
-- ----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS community_post_media (
  id BIGINT NOT NULL AUTO_INCREMENT,
  post_id BIGINT NULL,
  user_id INT NOT NULL,
  storage_driver VARCHAR(16) NOT NULL DEFAULT 'local_disk',
  storage_key VARCHAR(255) NOT NULL,
  url VARCHAR(512) NOT NULL,
  mime VARCHAR(64) NOT NULL DEFAULT 'image/jpeg',
  width INT NULL,
  height INT NULL,
  file_size INT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_post_media_post (post_id, created_at),
  KEY idx_post_media_user (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_inquiries (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  from_user_id INT NOT NULL,
  to_user_id INT NOT NULL,
  post_id BIGINT UNSIGNED NULL,
  subject VARCHAR(160) NOT NULL DEFAULT '',
  message TEXT NOT NULL,
  status ENUM('sent','replied','closed') NOT NULL DEFAULT 'sent',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_inq_to (to_user_id, created_at),
  KEY idx_inq_from (from_user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ----------------------------------------------------------------------------
-- 3. SEED: 16 feed circles + the official @Vayuma_VC profile.
-- ----------------------------------------------------------------------------

INSERT INTO community_circles (slug, name, description, accent, rules_json, sort_order) VALUES
('maize','Maize','Planting, top-dressing, pests and harvest for mahindi.','#FBBF24','["Share what you have actually tried on your shamba.","Name the variety and the stage (weeks after planting).","Read the label before using any chemical.","No selling or phone numbers in posts."]',10),
('dairy','Dairy','Maziwa: feeding, breeds, milk hygiene and coops.','#60A5FA','["Say the breed and litres if you are asking about milk.","Feed and drug advice must mention the label or a vet.","Never post another farmer''s photo without permission."]',20),
('poultry','Poultry','Kienyeji and layers: brooding, feeds, vaccination.','#FB923C','["Give the age of the birds in every question.","Vaccination dates must come from a real schedule.","No fake remedies — say if you are not sure."]',30),
('livestock','Goats, Sheep, Pigs & Beef','Breeds, grazing, housing and health.','#F59E0B','["State the animal type, age and weight where it matters.","Health claims need a vet or a cited source.","Be respectful in disagreements."]',40),
('potatoes','Potatoes','Seed, spacing, blight and storage for Irish potatoes.','#C4B5FD','["Certified seed only — say where you got yours.","Include altitude or county when it matters.","No selling in posts."]',50),
('legumes','Beans & Legumes','Beans, groundnuts, pigeon peas and soil fertility.','#F9A8D4','["One practice per post.","Numbers (kg, spacing) must be things you used.","Help beginners without ridicule."]',60),
('vegetables','Vegetables','Onions, tomatoes, sukuma and kitchen gardens.','#4ADE80','["Photos help — one clear photo of the problem.","Use only PCPB-registered products.","Do not post other people''s photos."]',70),
('fruits','Fruits','Mangoes, avocados, bananas and citrus.','#FDA4AF','["Say the variety and stage (flowering, fruiting).","Post-harvest tips must be practical for smallholders.","No brand pushing."]',80),
('cash-crops','Coffee, Tea & Cash Crops','Coffee, tea, pyrethrum and macadamia.','#A3E635','["Quality and timing matter — be specific.","Cooperative and price talk goes to r/market.","Share what actually worked."]',90),
('pests','Pests & Diseases','Scouting, identification and safe control.','#F87171','["A photo of the damage is worth a hundred words.","Name products only if PCPB-registered, and always say read the label.","When unsure, ask your county extension officer."]',100),
('soil','Soil & Fertilizer','Soil tests, manure, lime and fertiliser placement.','#D6A67A','["Say what your soil test showed before asking for rates.","Rates depend on soil — never copy blindly.","Gypsum, lime and fertiliser advice must cite a source or your own test."]',110),
('irrigation','Irrigation & Water','Drip, furrow, water pans and scheduling.','#22D3EE','["Give plot size when asking about water.","Costs must be real quotes you received.","Help with sizing, do not sell."]',120),
('weather','Weather & Seasons','Rain forecasts, planting windows and dry spells.','#38BDF8','["Forecasts must link or cite Kenya Met Department.","Share how you prepared, not just the forecast.","No doom-mongering."]',130),
('market','Market & Prices','Prices, buyers, storage and transport.','#FACC15','["Never send money before you see the produce.","Always say the county and the date of the price.","No phone numbers until your account is 3 days old."]',140),
('fish-bees','Fish & Bees','Fish ponds, beekeeping and honey handling.','#2DD4BF','["Say the scale (number of hives, pond size).","Harvest and handling tips must be safe.","No selling in posts."]',150)
ON DUPLICATE KEY UPDATE
  name = VALUES(name),
  description = VALUES(description),
  accent = VALUES(accent),
  rules_json = VALUES(rules_json),
  sort_order = VALUES(sort_order);

-- Official account: separate profile row, NEVER a users row (spec §6).
INSERT INTO community_profiles (user_id, handle, handle_lc, display_name, bio, county, is_official, onboarded_at)
SELECT NULL,'Vayuma_VC','vayuma_vc','Vayuma Agronomist',
 'Practical Kenyan farming guides adapted from open research by KALRO, ILRI, CIMMYT and icipe. Always check your county extension officer for local advice.',
 'Nairobi',1,NOW()
WHERE NOT EXISTS (SELECT 1 FROM community_profiles WHERE handle_lc='vayuma_vc');

-- Counter sanity: member_count stays 0 until real joins; never fabricate members.
-- Verification (spec §13.3 style):
SELECT COUNT(*) AS circles_seeded FROM community_circles;                    -- expect 15
SELECT id, handle, is_official FROM community_profiles WHERE handle_lc='vayuma_vc';  -- 1 row, user_id NULL

-- r/general (composer strip-down 2026-12-13): everything untagged lands here.
INSERT INTO community_circles (slug, name, description, accent, rules_json, sort_order) VALUES
  ('general', 'General', 'Anything else from the shamba — daily updates, photos and quick questions.', '#34D399', '["Share what is happening on your farm.","Photos help — one clear photo.","Be kind to beginners."]', 5)
ON DUPLICATE KEY UPDATE
  name = VALUES(name),
  description = VALUES(description);

-- ============================================================
-- 3c. Starter field notes (40 curated posts, @Vayuma_VC)
-- Fresh 2026-12-15 content path: TiDB-first, no corpus files.
-- Idempotent: INSERT IGNORE on the seed_key UNIQUE key.
-- ============================================================
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','maize','guide','Uasin Gishu','Harvest window: when the cob itself tells you it is time','The husk turns papery and the kernels press hard under a thumbnail. Miss it and birds eat your profit, rush it and you lose weight in the store. We harvest in two passes now, ready rows first. Which pass works on your shamba?','harvest window: when the cob itself tells you it is time the husk turns papery and the kernels press hard under a thumbnail. miss it and birds eat your profit, rush it and you lose weight in the store. we harvest in two passes now, ready rows first. which pass works on your shamba?','assets/images/field/field-03-maize-harvest.jpg',800,600,'#4f7d3a','photo','Photo: web search, credited source','Editorial — credited source','VAYUMA field notes','Harvest window: when the cob itself tells you it is time','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-maize-01'),'vf-maize-01','A',1.0,5,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 2 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','maize','guide','Bungoma','Storing maize: three mistakes our village stopped making','Drying on bare ground, bagging before the kernel snaps clean, and stores touching the damp wall. We now dry on tarps, test with a bite, and leave an air gap. What store-room trick works in your area?','storing maize: three mistakes our village stopped making drying on bare ground, bagging before the kernel snaps clean, and stores touching the damp wall. we now dry on tarps, test with a bite, and leave an air gap. what store-room trick works in your area?','assets/images/field/field-03-maize-harvest.jpg',800,600,'#4f7d3a','photo','Photo: web search, credited source','Editorial — credited source','VAYUMA field notes','Storing maize: three mistakes our village stopped making','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-maize-02'),'vf-maize-02','A',1.0,12,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 5 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','maize','question','Kakamega','Question: how close is too close when planting maize?','I planted at one elbow spacing last season and the cobs were thin. A neighbour swears by wider spacing with two seeds per hole. What spacing has given you the best cob size?','question: how close is too close when planting maize? i planted at one elbow spacing last season and the cobs were thin. a neighbour swears by wider spacing with two seeds per hole. what spacing has given you the best cob size?',NULL,NULL,NULL,NULL,NULL,NULL,NULL,'VAYUMA field notes','Question: how close is too close when planting maize?','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-maize-03'),'vf-maize-03','A',1.0,19,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 8 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','maize','tip','Machakos','Scout every Tuesday: the armyworm habit that saved my crop','Ten minutes walking the rows, checking the whorls of ten random plants. Early damage means cultural control still works — hand-picking and crushing the affected whorls. What is your scouting routine?','scout every tuesday: the armyworm habit that saved my crop ten minutes walking the rows, checking the whorls of ten random plants. early damage means cultural control still works — hand-picking and crushing the affected whorls. what is your scouting routine?',NULL,NULL,NULL,NULL,NULL,NULL,NULL,'VAYUMA field notes','Scout every Tuesday: the armyworm habit that saved my crop','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-maize-04'),'vf-maize-04','A',1.0,26,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 11 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','vegetables','tip','Kiambu','Weeding day math: two hours now beats two days later','A weed allowed to seed becomes fifty next month. I walk the kale plot every Saturday morning with a jembe and the crop never knows competition. Try the Saturday walk and tell me how it goes.','weeding day math: two hours now beats two days later a weed allowed to seed becomes fifty next month. i walk the kale plot every saturday morning with a jembe and the crop never knows competition. try the saturday walk and tell me how it goes.','assets/images/field/field-02-weeding-greens.jpg',800,600,'#4f7d3a','photo','Photo: web search, credited source','Editorial — credited source','VAYUMA field notes','Weeding day math: two hours now beats two days later','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-veg-01'),'vf-veg-01','A',1.0,33,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 1 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','vegetables','question','Nyandarua','Question: my cabbages stalled after transplanting, what do I check first?','Three weeks after transplant the leaves are the same size. I checked drainage first and found the lower beds waterlogged after the short rains. What is your checklist when a young crop refuses to move?','question: my cabbages stalled after transplanting, what do i check first? three weeks after transplant the leaves are the same size. i checked drainage first and found the lower beds waterlogged after the short rains. what is your checklist when a young crop refuses to move?','assets/images/field/field-02-weeding-greens.jpg',800,600,'#4f7d3a','photo','Photo: web search, credited source','Editorial — credited source','VAYUMA field notes','Question: my cabbages stalled after transplanting, what do I check first?','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-veg-02'),'vf-veg-02','A',1.0,40,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 4 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','vegetables','tip','Murang-a','Kale in the dry spell: mulch first, water second','A 5cm mulch of dry grass cut my watering from twice daily to once. The soil stays cool and the leaves stay tender. What mulch material do you use around your vegetables?','kale in the dry spell: mulch first, water second a 5cm mulch of dry grass cut my watering from twice daily to once. the soil stays cool and the leaves stay tender. what mulch material do you use around your vegetables?',NULL,NULL,NULL,NULL,NULL,NULL,NULL,'VAYUMA field notes','Kale in the dry spell: mulch first, water second','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-veg-03'),'vf-veg-03','A',1.0,47,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 7 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','vegetables','guide','Kirinyaga','Staking tomatoes the cheap way: one string, one season','We tie each plant to a single trellis string instead of individual stakes. The cost is one ball of twine per 100 plants and the fruit stays clean after rains. Has anyone tried the string method?','staking tomatoes the cheap way: one string, one season we tie each plant to a single trellis string instead of individual stakes. the cost is one ball of twine per 100 plants and the fruit stays clean after rains. has anyone tried the string method?',NULL,NULL,NULL,NULL,NULL,NULL,NULL,'VAYUMA field notes','Staking tomatoes the cheap way: one string, one season','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-veg-04'),'vf-veg-04','A',1.0,54,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 10 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','fruits','tip','Murang-a','Avocado harvest: pick hard, ripen soft','The fruit must come off hard and ripen on the shelf, not the branch. We pick with a pole and net, lay them single-layer in the crate, and shade them within the hour. How do you handle fruit between tree and buyer?','avocado harvest: pick hard, ripen soft the fruit must come off hard and ripen on the shelf, not the branch. we pick with a pole and net, lay them single-layer in the crate, and shade them within the hour. how do you handle fruit between tree and buyer?','assets/images/field/field-07-avocado-harvest.jpg',800,600,'#4f7d3a','photo','Photo: web search, credited source','Editorial — credited source','VAYUMA field notes','Avocado harvest: pick hard, ripen soft','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-fruit-01'),'vf-fruit-01','A',1.0,9,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 3 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','fruits','question','Nyeri','Question: why are my avocado flowers dropping?','A quarter of the flowers fell this week. A neighbour says water stress, another says it is normal fruit set. What has your experience been with flowering avocado trees?','question: why are my avocado flowers dropping? a quarter of the flowers fell this week. a neighbour says water stress, another says it is normal fruit set. what has your experience been with flowering avocado trees?','assets/images/field/field-07-avocado-harvest.jpg',800,600,'#4f7d3a','photo','Photo: web search, credited source','Editorial — credited source','VAYUMA field notes','Question: why are my avocado flowers dropping?','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-fruit-02'),'vf-fruit-02','A',1.0,16,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 6 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','fruits','tip','Kisii','Banana circles: the mulch ring that doubles bunch weight','We cut trash from the mother plants into a ring around the stool and let it rot down. The stools hold moisture through January and the bunches are visibly heavier. Who else does circle mulching?','banana circles: the mulch ring that doubles bunch weight we cut trash from the mother plants into a ring around the stool and let it rot down. the stools hold moisture through january and the bunches are visibly heavier. who else does circle mulching?',NULL,NULL,NULL,NULL,NULL,NULL,NULL,'VAYUMA field notes','Banana circles: the mulch ring that doubles bunch weight','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-fruit-03'),'vf-fruit-03','A',1.0,23,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 9 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','dairy','guide','Murang-a','Napier grass: the cow bank that survives the dry spell','One stool, cut at the right height, feeds a cow for years. We plant along the fence line and it stops erosion AND becomes the reserve when rains fail. What fodder mix keeps your animals green?','napier grass: the cow bank that survives the dry spell one stool, cut at the right height, feeds a cow for years. we plant along the fence line and it stops erosion and becomes the reserve when rains fail. what fodder mix keeps your animals green?','assets/images/field/field-06-napier-fodder.jpg',800,600,'#4f7d3a','photo','Photo: web search, credited source','Editorial — credited source','VAYUMA field notes','Napier grass: the cow bank that survives the dry spell','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-dairy-01'),'vf-dairy-01','A',1.0,2,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 2 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','dairy','question','Nyeri','Question: how much Napier does one cow eat in a day?','My heifer goes through one big bunch daily, more in milk. In the wet season I lose surplus to rot. Do you wilt it, bag it as silage, or cut fresh daily? Looking for the simplest method.','question: how much napier does one cow eat in a day? my heifer goes through one big bunch daily, more in milk. in the wet season i lose surplus to rot. do you wilt it, bag it as silage, or cut fresh daily? looking for the simplest method.','assets/images/field/field-06-napier-fodder.jpg',800,600,'#4f7d3a','photo','Photo: web search, credited source','Editorial — credited source','VAYUMA field notes','Question: how much Napier does one cow eat in a day?','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-dairy-02'),'vf-dairy-02','A',1.0,30,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 6 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','dairy','tip','Kiambu','The 5am milking rhythm that raised my yield','Same time, same order, same quiet routine. Milk yield responded to consistency more than to any feed change. What does your milking rhythm look like?','the 5am milking rhythm that raised my yield same time, same order, same quiet routine. milk yield responded to consistency more than to any feed change. what does your milking rhythm look like?',NULL,NULL,NULL,NULL,NULL,NULL,NULL,'VAYUMA field notes','The 5am milking rhythm that raised my yield','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-dairy-03'),'vf-dairy-03','A',1.0,37,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 9 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','poultry','success','Machakos','My twelve-hen morning routine, and what it earns by Friday','Feed measured, water changed, coop door open at 6:40. Twelve layers give about 9-10 eggs on a good day and the Friday market takes all of them. Small numbers, steady money. How many hens carry your household?','my twelve-hen morning routine, and what it earns by friday feed measured, water changed, coop door open at 6:40. twelve layers give about 9-10 eggs on a good day and the friday market takes all of them. small numbers, steady money. how many hens carry your household?','assets/images/field/field-04-village-poultry.jpg',800,600,'#4f7d3a','photo','Photo: web search, credited source','Editorial — credited source','VAYUMA field notes','My twelve-hen morning routine, and what it earns by Friday','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-poultry-01'),'vf-poultry-01','A',1.0,6,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 2 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','poultry','question','Kiambu','Question: layers or broilers for a small backyard with a day job?','Space for fifteen birds and two hours a day. Layers pay slowly and steadily, broilers pay once and demand feed. Which did you start with and what surprised you?','question: layers or broilers for a small backyard with a day job? space for fifteen birds and two hours a day. layers pay slowly and steadily, broilers pay once and demand feed. which did you start with and what surprised you?','assets/images/field/field-04-village-poultry.jpg',800,600,'#4f7d3a','photo','Photo: web search, credited source','Editorial — credited source','VAYUMA field notes','Question: layers or broilers for a small backyard with a day job?','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-poultry-02'),'vf-poultry-02','A',1.0,13,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 5 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','poultry','alert','Kakamega','Newcastle season is coming: the week our group never skips','Two seasons ago we lost birds to a preventable outbreak. Now every household marks the vaccination week and books the vet early. Ask your county vet for the current calendar and share when your group does its week.','newcastle season is coming: the week our group never skips two seasons ago we lost birds to a preventable outbreak. now every household marks the vaccination week and books the vet early. ask your county vet for the current calendar and share when your group does its week.','assets/images/field/field-05-free-range-chickens.jpg',800,600,'#4f7d3a','photo','Photo: web search, credited source','Editorial — credited source','VAYUMA field notes','Newcastle season is coming: the week our group never skips','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-poultry-03'),'vf-poultry-03','A',1.0,20,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 8 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','livestock','guide','Nyeri','Zero-grazing pen design from three pallets and poles','Raised floor keeps the goat dry, sloped for easy cleaning, roof overhang a metre. Total cash cost was nails and wire. What local materials did you use for your housing?','zero-grazing pen design from three pallets and poles raised floor keeps the goat dry, sloped for easy cleaning, roof overhang a metre. total cash cost was nails and wire. what local materials did you use for your housing?',NULL,NULL,NULL,NULL,NULL,NULL,NULL,'VAYUMA field notes','Zero-grazing pen design from three pallets and poles','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-livestock-01'),'vf-livestock-01','A',1.0,27,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 10 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','livestock','question','Embu','Question: is a morning-only grazing routine enough for one cow?','I tether for two hours at dawn then stall-feed the rest. The condition is holding but I wonder about the long dry season. What routine works for your animals?','question: is a morning-only grazing routine enough for one cow? i tether for two hours at dawn then stall-feed the rest. the condition is holding but i wonder about the long dry season. what routine works for your animals?',NULL,NULL,NULL,NULL,NULL,NULL,NULL,'VAYUMA field notes','Question: is a morning-only grazing routine enough for one cow?','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-livestock-02'),'vf-livestock-02','A',1.0,34,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 12 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','soil','guide','Kiambu','Compost in eight weeks: the turn that makes the difference','Layer trash, manure, and ash, keep it damp like a wrung cloth, and turn at week three. The heat kills weed seeds and the smell tells you it is working. What is your compost recipe?','compost in eight weeks: the turn that makes the difference layer trash, manure, and ash, keep it damp like a wrung cloth, and turn at week three. the heat kills weed seeds and the smell tells you it is working. what is your compost recipe?',NULL,NULL,NULL,NULL,NULL,NULL,NULL,'VAYUMA field notes','Compost in eight weeks: the turn that makes the difference','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-soil-01'),'vf-soil-01','A',1.0,41,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 4 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','soil','question','Uasin Gishu','Question: should I test my soil before buying fertiliser?','A soil test costs less than one bag of fertiliser and stopped me buying what my plot did not need. Who has tested, and did it change your plan?','question: should i test my soil before buying fertiliser? a soil test costs less than one bag of fertiliser and stopped me buying what my plot did not need. who has tested, and did it change your plan?',NULL,NULL,NULL,NULL,NULL,NULL,NULL,'VAYUMA field notes','Question: should I test my soil before buying fertiliser?','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-soil-02'),'vf-soil-02','A',1.0,48,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 7 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','soil','tip','Bungoma','Mulch is not waste: the January lesson','I used to burn crop trash. The season I stopped, the plot held moisture two weeks longer and the earthworms came back. What do you do with your crop residues?','mulch is not waste: the january lesson i used to burn crop trash. the season i stopped, the plot held moisture two weeks longer and the earthworms came back. what do you do with your crop residues?',NULL,NULL,NULL,NULL,NULL,NULL,NULL,'VAYUMA field notes','Mulch is not waste: the January lesson','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-soil-03'),'vf-soil-03','A',1.0,55,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 11 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','legumes','guide','Kakamega','Beans between the maize: the spacing that worked','One bean row between every two maize rows, planted a week apart. The beans fix nitrogen and the maize gives light shade. What intercrop pattern is working for you?','beans between the maize: the spacing that worked one bean row between every two maize rows, planted a week apart. the beans fix nitrogen and the maize gives light shade. what intercrop pattern is working for you?','assets/images/field/field-01-shamba-agroforestry.jpg',800,600,'#4f7d3a','photo','Photo: web search, credited source','Editorial — credited source','VAYUMA field notes','Beans between the maize: the spacing that worked','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-legumes-01'),'vf-legumes-01','A',1.0,10,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 3 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','legumes','question','Machakos','Question: which bean variety handles the short rains best?','My plot drains fast and the short rains are unpredictable. Neighbours mention Rosecoco and Mwezi Moja. What has survived your dry spells?','question: which bean variety handles the short rains best? my plot drains fast and the short rains are unpredictable. neighbours mention rosecoco and mwezi moja. what has survived your dry spells?',NULL,NULL,NULL,NULL,NULL,NULL,NULL,'VAYUMA field notes','Question: which bean variety handles the short rains best?','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-legumes-02'),'vf-legumes-02','A',1.0,17,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 6 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','irrigation','guide','Kajiado','Drip lines from old buckets: the 20-litre kit','A bucket on a stand, a perforated hose, and gravity does the rest. Two buckets cover a 10m bed and watering takes minutes. What low-cost irrigation are you using?','drip lines from old buckets: the 20-litre kit a bucket on a stand, a perforated hose, and gravity does the rest. two buckets cover a 10m bed and watering takes minutes. what low-cost irrigation are you using?',NULL,NULL,NULL,NULL,NULL,NULL,NULL,'VAYUMA field notes','Drip lines from old buckets: the 20-litre kit','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-irrigation-01'),'vf-irrigation-01','A',1.0,24,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 8 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','irrigation','tip','Machakos','Water at sunrise, not at noon','Morning watering loses less to evaporation and leaves the canopy dry by evening, which keeps fungal problems down. Who else switched to morning watering?','water at sunrise, not at noon morning watering loses less to evaporation and leaves the canopy dry by evening, which keeps fungal problems down. who else switched to morning watering?',NULL,NULL,NULL,NULL,NULL,NULL,NULL,'VAYUMA field notes','Water at sunrise, not at noon','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-irrigation-02'),'vf-irrigation-02','A',1.0,31,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 10 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','pests','tip','Kirinyaga','Scouting beats spraying: the weekly walk','Walk the plot at the same time each week, look under ten leaves, and record what you see. Most pest bills start as a missed observation. What does your walk look like?','scouting beats spraying: the weekly walk walk the plot at the same time each week, look under ten leaves, and record what you see. most pest bills start as a missed observation. what does your walk look like?',NULL,NULL,NULL,NULL,NULL,NULL,NULL,'VAYUMA field notes','Scouting beats spraying: the weekly walk','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-pests-01'),'vf-pests-01','A',1.0,38,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 5 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','pests','question','Kiambu','Question: how do you deal with aphids without buying chemicals?','Soapy water worked on my kale but I worry about ladybirds. What gentle methods have worked in your shamba?','question: how do you deal with aphids without buying chemicals? soapy water worked on my kale but i worry about ladybirds. what gentle methods have worked in your shamba?',NULL,NULL,NULL,NULL,NULL,NULL,NULL,'VAYUMA field notes','Question: how do you deal with aphids without buying chemicals?','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-pests-02'),'vf-pests-02','A',1.0,45,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 9 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','weather','guide','Nakuru','Reading the season: what the first rains are telling you','When the first showers wet 10cm of soil and stop, that is planting moisture for the early plot. When they come heavy and short, wait for the second wave. What signals do you read?','reading the season: what the first rains are telling you when the first showers wet 10cm of soil and stop, that is planting moisture for the early plot. when they come heavy and short, wait for the second wave. what signals do you read?',NULL,NULL,NULL,NULL,NULL,NULL,NULL,'VAYUMA field notes','Reading the season: what the first rains are telling you','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-weather-01'),'vf-weather-01','A',1.0,52,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 4 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','weather','question','Laikipia','Question: how are you preparing for a dry January?','Fodder reserves, mulch, and a water plan. What is on your dry-season checklist this year?','question: how are you preparing for a dry january? fodder reserves, mulch, and a water plan. what is on your dry-season checklist this year?',NULL,NULL,NULL,NULL,NULL,NULL,NULL,'VAYUMA field notes','Question: how are you preparing for a dry January?','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-weather-02'),'vf-weather-02','A',1.0,7,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 12 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','cash-crops','guide','Nyeri','Coffee under shade: the banana rows that pay twice','Bananas between coffee rows gave us food while the coffee matured and cut the wind damage. What shade crops do you use with your cash crop?','coffee under shade: the banana rows that pay twice bananas between coffee rows gave us food while the coffee matured and cut the wind damage. what shade crops do you use with your cash crop?',NULL,NULL,NULL,NULL,NULL,NULL,NULL,'VAYUMA field notes','Coffee under shade: the banana rows that pay twice','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-cash-01'),'vf-cash-01','A',1.0,14,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 6 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','cash-crops','question','Meru','Question: is it worth joining a cooperative for a small cash-crop plot?','My plot is under half an acre. The coop says quality in numbers, but I worry about delayed payment. What has your experience been?','question: is it worth joining a cooperative for a small cash-crop plot? my plot is under half an acre. the coop says quality in numbers, but i worry about delayed payment. what has your experience been?',NULL,NULL,NULL,NULL,NULL,NULL,NULL,'VAYUMA field notes','Question: is it worth joining a cooperative for a small cash-crop plot?','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-cash-02'),'vf-cash-02','A',1.0,21,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 9 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','potatoes','tip','Nyandarua','Seed potato or market potato? The difference is your harvest','I once planted sprouted market tubers and harvested marble-size potatoes. Certified seed costs more and returns fourfold. What seed source do you trust?','seed potato or market potato? the difference is your harvest i once planted sprouted market tubers and harvested marble-size potatoes. certified seed costs more and returns fourfold. what seed source do you trust?',NULL,NULL,NULL,NULL,NULL,NULL,NULL,'VAYUMA field notes','Seed potato or market potato? The difference is your harvest','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-potato-01'),'vf-potato-01','A',1.0,28,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 5 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','potatoes','guide','Nyandarua','Hilling at week three: one jembe, double the tubers','Drawing soil up around the stems protects developing tubers from light and wind. We hill once at week three and the grade improves every season. When do you hill?','hilling at week three: one jembe, double the tubers drawing soil up around the stems protects developing tubers from light and wind. we hill once at week three and the grade improves every season. when do you hill?',NULL,NULL,NULL,NULL,NULL,NULL,NULL,'VAYUMA field notes','Hilling at week three: one jembe, double the tubers','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-potato-02'),'vf-potato-02','A',1.0,35,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 8 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','fish-bees','guide','Machakos','Beehive placement: the three-metre rule','Hives three metres apart, morning sun on the entrance, wind at the back, water within flight range. Our colony losses dropped when we spaced them properly. Where did you place yours?','beehive placement: the three-metre rule hives three metres apart, morning sun on the entrance, wind at the back, water within flight range. our colony losses dropped when we spaced them properly. where did you place yours?',NULL,NULL,NULL,NULL,NULL,NULL,NULL,'VAYUMA field notes','Beehive placement: the three-metre rule','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-fish-01'),'vf-fish-01','A',1.0,42,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 7 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','fish-bees','question','Kisumu','Question: how deep should a small fish pond be for the dry season?','My pond shrank to mud last January and I lost fingerlings. Is deeper always better, or should I plan a drain-down harvest?','question: how deep should a small fish pond be for the dry season? my pond shrank to mud last january and i lost fingerlings. is deeper always better, or should i plan a drain-down harvest?',NULL,NULL,NULL,NULL,NULL,NULL,NULL,'VAYUMA field notes','Question: how deep should a small fish pond be for the dry season?','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-fish-02'),'vf-fish-02','A',1.0,49,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 11 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','market','market','Nairobi','Selling the harvest: clean, grade, and price for the buyer you want','Buyers pay for consistency. We grade by size, keep stems short, and never mix cracked fruit into the good crate. Naming our price per grade made the same middleman pay more. Which market rewarded your grading?','selling the harvest: clean, grade, and price for the buyer you want buyers pay for consistency. we grade by size, keep stems short, and never mix cracked fruit into the good crate. naming our price per grade made the same middleman pay more. which market rewarded your grading?','assets/images/field/field-07-avocado-harvest.jpg',800,600,'#4f7d3a','photo','Photo: web search, credited source','Editorial — credited source','VAYUMA field notes','Selling the harvest: clean, grade, and price for the buyer you want','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-market-01'),'vf-market-01','A',1.0,3,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 1 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','market','success','Nairobi','The crate trick: why buyers come back','Same crate size, same grade, same delivery time every week. Predictability made our buyer skip the broker. What reliability habit kept your buyers?','the crate trick: why buyers come back same crate size, same grade, same delivery time every week. predictability made our buyer skip the broker. what reliability habit kept your buyers?',NULL,NULL,NULL,NULL,NULL,NULL,NULL,'VAYUMA field notes','The crate trick: why buyers come back','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-market-02'),'vf-market-02','A',1.0,11,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 4 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','market','question','Nakuru','Question: how do you find fair prices before walking to the market?','I ask three buyers by phone before I transport. What price-finding method works for you?','question: how do you find fair prices before walking to the market? i ask three buyers by phone before i transport. what price-finding method works for you?',NULL,NULL,NULL,NULL,NULL,NULL,NULL,'VAYUMA field notes','Question: how do you find fair prices before walking to the market?','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-market-03'),'vf-market-03','A',1.0,18,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 7 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';
INSERT IGNORE INTO community_posts (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text, image_url, image_w, image_h, image_color, image_kind, image_credit, image_license, source_name, source_title, source_url, source_license, source_year, content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, upvotes, downvotes, score, comment_count, status, valid_until, created_at)
  SELECT id,'vc_guide','general','tip','Kiambu','The one-page farm plan that changed my season','Plot map, planting calendar, and a cash flow line per crop. One page taped to the store door. What does your farm plan look like?','the one-page farm plan that changed my season plot map, planting calendar, and a cash flow line per crop. one page taped to the store door. what does your farm plan look like?',NULL,NULL,NULL,NULL,NULL,NULL,NULL,'VAYUMA field notes','The one-page farm plan that changed my season','https://vayuma.app/','CC-BY-4.0',2026,SHA1('vf-general-01'),'vf-general-01','A',1.0,25,0,0,0,0,'published',NULL,UTC_TIMESTAMP() - INTERVAL 10 DAY FROM community_profiles WHERE handle_lc = 'vayuma_vc';

-- ----------------------------------------------------------------------------
-- 4. VERIFICATION — the result pane should show:
--      tables_created: 17   (15 core incl. seed log + post_media + inquiries)
--      circles_seeded: 16
--      one @Vayuma_VC row (user_id NULL, is_official 1)
-- ----------------------------------------------------------------------------
SELECT COUNT(*) AS tables_created FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'community_%';
SELECT COUNT(*) AS circles_seeded FROM community_circles;
SELECT id, handle, is_official, user_id FROM community_profiles WHERE handle_lc = 'vayuma_vc';
