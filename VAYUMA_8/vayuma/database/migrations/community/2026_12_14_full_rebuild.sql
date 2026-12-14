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
DROP TABLE IF EXISTS community_post_votes;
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
  comment_id BIGINT UNSIGNED NULL,
  meta VARCHAR(255) NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_inbox (profile_id, is_read, id)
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
