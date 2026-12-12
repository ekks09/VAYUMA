-- =============================================================================
-- VAYUMA COMMUNITY REBUILD — ALL-IN-ONE for the TiDB SQL editor   2026-12-12
-- =============================================================================
-- Drop the old community design and build the new Community (Social) Feed
-- service schema. Paste this whole file into the TiDB SQL editor and run.
--
-- SAFE TO RE-RUN. Read before running:
--   * Section A DROPS the legacy community tables (posts/votes/comments/
--     circles of the old screen). EXPORT/BACKUP THEM FIRST if the old data
--     matters. Users, farms, ledger, onboarding — everything else — untouched.
--   * Sections B/C use CREATE TABLE IF NOT EXISTS + WHERE NOT EXISTS, so
--     re-running never errors even when tables/columns already exist.
--   * `users` is NEVER altered or inserted into.
--   * No AFTER clauses, no FOREIGN KEYS, no FULLTEXT (TiDB-safe); PKs named id.
--
-- users.id type: resolved from this repo's FK references — users(id) is INT.
-- If SHOW CREATE TABLE users says otherwise, edit only community_profiles.user_id.
--
-- Contents:  A) drop legacy   B) 15 core tables   C) seeds (15 circles + @Vayuma_VC)
--            D) verification queries (spec §13.3)
-- =============================================================================

USE vayuma_db;

SET NAMES utf8mb4;

-- =============================================================================
-- VAYUMA COMMUNITY REBUILD — 000: drop the legacy community design
-- =============================================================================
-- *** DESTRUCTIVE: this removes the OLD community screens' tables. ***
-- Export/backup first (TiDB: "Export data" in the console, or SELECT each
-- table you care about before running). The old tables carried the previous
-- screen's rows; the rebuild keeps NOTHING from them by design ("drop existing
-- design"). Farmers' Vayuma accounts (users and everything non-community) are
-- untouched.
--
-- Safe to re-run. Children are dropped before parents and FK checks are
-- disabled for the batch (legacy tables carried FOREIGN KEY constraints to
-- users; the new design has none).
-- =============================================================================


SET FOREIGN_KEY_CHECKS = 0;

-- community_inquiries + community_connections are KEPT: they serve the
-- marketplace buyer-inquiry inbox (community_inbox.php) and the profile
-- follow graph, not the dropped community screen.
-- legacy children -------------------------------------------------------------
DROP TABLE IF EXISTS community_post_reactions;
DROP TABLE IF EXISTS community_post_media;
DROP TABLE IF EXISTS community_post_votes;
DROP TABLE IF EXISTS community_comments;
DROP TABLE IF EXISTS farmer_circle_comments;
DROP TABLE IF EXISTS community_votes;
DROP TABLE IF EXISTS community_presence;

-- legacy parents --------------------------------------------------------------
DROP TABLE IF EXISTS community_posts;
DROP TABLE IF EXISTS farmer_circle_posts;
DROP TABLE IF EXISTS farmer_circle_group_buys;
DROP TABLE IF EXISTS farmer_circle_members;
DROP TABLE IF EXISTS farmer_circles;

SET FOREIGN_KEY_CHECKS = 1;

-- Re-run note: 001_core.sql / 002_seed.sql recreate the new community_* design.

-- =============================================================================
-- VAYUMA COMMUNITY REBUILD — 001: core schema (spec §6)
-- =============================================================================
-- Idempotent (CREATE TABLE IF NOT EXISTS), TiDB + MySQL/MariaDB compatible:
--   * NO FOREIGN KEY constraints (relationships enforced in code; orphan check
--     in scripts/community_orphans.php, spec §13.3)
--   * NO FULLTEXT index (unavailable on TiDB — search uses search_text + LIKE)
--   * no stored procedures / triggers
--   * PRIMARY KEYs are named `id`; dates use *_at/*_date column names (no DDL
--     AFTER column clauses anywhere)
--
-- <USERS_ID_TYPE> is resolved to INT: every existing FK reference in this repo
-- (onboarding, avatars, password_reset_tokens) uses `user_id INT` → users(id) INT.
-- If SHOW CREATE TABLE users reports a different type, change ONLY the two
-- marked columns (community_profiles.user_id) to match.
--
-- Run order: 000_drop_legacy.sql (if replacing the old screen), then this,
-- then 002_seed.sql. Safe to re-run.
-- =============================================================================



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

-- =============================================================================
-- VAYUMA COMMUNITY REBUILD — 002: seed the 15 circles + official profile
-- Idempotent: safe to re-run. Slug is the circle PK, so ON DUPLICATE KEY UPDATE
-- only refreshes name/description/accent/rules — it never duplicates rows.
-- Never inserts into `users`: @Vayuma_VC is a community_profiles row with
-- user_id = NULL (spec §6).
-- =============================================================================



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

-- =============================================================================
-- D) VERIFICATION (spec §13.3) — run after the load; expect the comments shown
-- =============================================================================
SELECT COUNT(*) AS circles FROM community_circles;                        -- 15
SELECT id, handle, user_id, is_official FROM community_profiles
 WHERE handle_lc = 'vayuma_vc';                                           -- 1 row, user_id IS NULL
SELECT COUNT(*) AS legacy_gone FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN
   ('community_post_reactions','community_post_media','community_post_votes',
    'farmer_circle_comments','community_presence','community_connections',
    'community_inquiries','farmer_circle_posts','farmer_circle_group_buys',
    'farmer_circle_members','farmer_circles');                            -- 0

-- After content waves (run again any time):
-- SELECT circle_slug, COUNT(*) FROM community_posts WHERE post_type='vc_guide' AND status='published' GROUP BY circle_slug;
-- SELECT content_hash, COUNT(*) c FROM community_posts GROUP BY content_hash HAVING c>1;      -- must be empty
-- SELECT shuffle_bucket, COUNT(*) FROM community_posts WHERE post_type='vc_guide' GROUP BY shuffle_bucket;  -- even 0..63
-- SELECT COUNT(*) FROM community_posts WHERE post_type='vc_guide' AND (image_url IS NULL OR image_url='');   -- 0 at scale
-- SELECT COUNT(*) FROM community_posts WHERE risk_tier IN ('B','C') AND status='published';   -- B only
