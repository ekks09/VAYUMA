-- ============================================================================
-- VAYUMA — ALL-IN-ONE SQL (copy-paste once, safe to re-run)
-- Consolidates every database change from the claim-accounts fix onward:
--   PART A — schema + seeds for all fixes 1-8 (TIDB_SYNC_2026-12-10.sql),
--            including section 9B community_post_votes (Reddit-style votes)
--            and section 10 verification queries.
--   PART B — Kenyan administrative units catalogue (47 counties, 290
--            sub-counties, ~1,450 wards). OPTIONAL: run only if
--            administrative_units is EMPTY. The app self-seeds the same rows
--            on first use, so you may skip Part B entirely.
-- Every statement is idempotent (IF NOT EXISTS / guarded / INSERT IGNORE).
-- Target: TiDB Cloud & MySQL 8.0+ (utf8mb4, InnoDB).
-- ============================================================================

-- ############################################################################
-- # PART A — SCHEMA + SEEDS FOR ALL FIXES 1-8
-- ############################################################################

-- ============================================================================
-- VAYUMA — TiDB sync script (copy-paste, run once, safe to re-run)
-- For the updates shipped 2026-12-10 (branch arena/399cb16f-vayuma): every
-- schema change since the claim-accounts rework, in dependency order:
--   * Email OTP + 61-day trial (claim accounts)
--   * Staff onboarding ward-level Kenyan locations + record audit events
--   * Weather / Calendar / Subscription suite tables (smart calendar + reminders)
--   * Notification Phase-7 columns (priority / expires_at / action_url)
--   * Soil test records (soil intelligence + TRIX chat grounding)
--   * KALRO soil & practice knowledge seeds
-- HOW TO USE: paste this whole file into the TiDB SQL editor and run it
-- against the VAYUMA database. Idempotent — running it twice changes nothing.
-- If your administrative_units table is EMPTY, also run the companion
-- TIDB_SYNC_2026-12-10_admin_units_seed.sql (47 counties / 290 sub-counties /
-- 1414 wards). Assumes base tables (users, farms, farm_locations,
-- subscriptions) already exist from the main install.
-- ============================================================================

USE vayuma_db;

SET NAMES utf8mb4;

-- ==========================================================================
-- 1. Email OTP (claim accounts / password reset)
-- otp_codes + rate limiting. Idempotent.
-- ==========================================================================

-- VAYUMA: Email OTP (one-time password) tables for password reset.
--
-- Adds otp_codes: 6-digit codes sent by email for password reset and other
-- email-verified actions. Idempotent: safe to re-run. Nothing is dropped.
--
-- Code lifecycle:
--   - generated as a 6-digit numeric code;
--   - only sha256(code) is stored, never the plain code;
--   - single use (used_at set when consumed);
--   - expires after VAYUMA_OTP_TTL_MINUTES (default 10);
--   - requesting a new code voids previous unused codes for the same email.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS otp_codes (
  id INT NOT NULL AUTO_INCREMENT,
  email_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  purpose VARCHAR(20) NOT NULL DEFAULT 'password_reset',
  code_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  request_ip VARCHAR(45) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_otp_codes_email_purpose (email_hash, purpose),
  KEY idx_otp_codes_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Rate-limit for OTP requests (per email hash, per hour). Stores only a hash.
-- Schema matches the existing password_reset_limits table.
CREATE TABLE IF NOT EXISTS otp_rate_limits (
  id INT NOT NULL AUTO_INCREMENT,
  subject_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  window_started_at DATETIME NOT NULL,
  attempts INT NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uk_otp_rate_limits_subject (subject_hash),
  KEY idx_otp_rate_limits_window (window_started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==========================================================================
-- 2. Kenyan administrative units (county / sub-county / ward) — schema
-- TABLE only. The 47 counties + 290 sub-counties + 1414 wards are seeded in the companion file TIDB_SYNC_2026-12-10_admin_units_seed.sql — run that as well if your administrative_units is empty.
-- ==========================================================================

CREATE TABLE IF NOT EXISTS administrative_units (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  parent_id INT UNSIGNED DEFAULT NULL,
  unit_type ENUM('county','sub_county','ward') NOT NULL,
  name VARCHAR(120) NOT NULL,
  normalized_name VARCHAR(120) NOT NULL,
  source_name VARCHAR(120) DEFAULT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_admin_parent_type_name (parent_id, unit_type, normalized_name),
  KEY idx_admin_parent_type (parent_id, unit_type),
  CONSTRAINT fk_admin_parent FOREIGN KEY (parent_id) REFERENCES administrative_units(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==========================================================================
-- 3. Agronomy intelligence core (knowledge base, notifications, rules)
-- agro_knowledge_records (+revisions), agro_scheduling_rules, agro_weather_rules, farm_calendar_activities, farm_notifications. INSERT IGNORE seeds — admin edits are never overwritten.
-- ==========================================================================

-- ============================================================================
-- VAYUMA — Step 4: Agronomic Intelligence, Knowledge Base, Deterministic
-- Farm Scheduling, Weather Integration, Calendar Backend, AI Recommendations.
--
-- Idempotent: safe to re-run. CREATE TABLE IF NOT EXISTS + INSERT IGNORE seeds.
-- Non-destructive: adds new tables only; existing tables are not altered and
-- no data is removed. Seeds never overwrite admin-edited rows (INSERT IGNORE
-- on unique slug / rule_key).
-- ============================================================================

-- ---------------------------------------------------------------------------
-- 1. Agronomic knowledge base
--    verification_status separates institutional guidance, reviewed extension
--    material, VAYUMA-authored education, AI-generated text and pending review.
--    AI-generated material is NEVER labelled as institutional guidance.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS agro_knowledge_records (
  id INT NOT NULL AUTO_INCREMENT,
  slug VARCHAR(120) NOT NULL,
  title VARCHAR(200) NOT NULL,
  category VARCHAR(60) NOT NULL DEFAULT 'general',
  crop_name VARCHAR(120) NULL,
  crop_category VARCHAR(20) NULL,
  growth_stage VARCHAR(60) NULL,
  agroecological_context VARCHAR(200) NULL,
  content MEDIUMTEXT NOT NULL,
  recommendation TEXT NULL,
  prerequisites TEXT NULL,
  warnings TEXT NULL,
  source_institution VARCHAR(150) NOT NULL DEFAULT 'VAYUMA',
  source_document VARCHAR(200) NULL,
  source_url VARCHAR(300) NULL,
  source_date VARCHAR(20) NULL,
  verification_status ENUM('verified_institutional','reviewed_extension','vayuma_authored','ai_generated','pending_review','archived') NOT NULL DEFAULT 'pending_review',
  version INT NOT NULL DEFAULT 1,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_by INT NULL,
  updated_by INT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_agro_knowledge_slug (slug),
  KEY idx_agro_knowledge_crop (crop_name),
  KEY idx_agro_knowledge_category (category),
  KEY idx_agro_knowledge_status (verification_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Version history: every published edit keeps the previous snapshot.
CREATE TABLE IF NOT EXISTS agro_knowledge_revisions (
  id INT NOT NULL AUTO_INCREMENT,
  record_id INT NOT NULL,
  version INT NOT NULL,
  snapshot MEDIUMTEXT NOT NULL,
  change_note VARCHAR(300) NULL,
  changed_by INT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_agro_knowledge_revisions_record (record_id, version),
  CONSTRAINT fk_agro_rev_record FOREIGN KEY (record_id) REFERENCES agro_knowledge_records(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 2. Deterministic scheduling rules (structured data, admin-maintained —
--    never hardcoded in pages; AI never writes these).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS agro_scheduling_rules (
  id INT NOT NULL AUTO_INCREMENT,
  rule_key VARCHAR(120) NOT NULL,
  title VARCHAR(200) NOT NULL,
  crop_name VARCHAR(120) NULL,
  crop_category VARCHAR(20) NULL,
  lifecycle_kind ENUM('annual','perennial','any') NOT NULL DEFAULT 'any',
  growth_stage VARCHAR(60) NULL,
  activity_type VARCHAR(60) NOT NULL,
  activity_category ENUM('land_preparation','planting','establishment','weed_management','fertilisation','irrigation','pest_disease','pruning_maintenance','harvest','post_harvest','general') NOT NULL DEFAULT 'general',
  title_template VARCHAR(160) NOT NULL,
  description_template VARCHAR(400) NULL,
  trigger_type ENUM('anchor_offset','recurring_interval','seasonal_date') NOT NULL DEFAULT 'anchor_offset',
  offset_days INT NULL,
  window_before_days INT NOT NULL DEFAULT 2,
  window_after_days INT NOT NULL DEFAULT 3,
  first_offset_days INT NULL,
  interval_days INT NULL,
  horizon_days INT NULL,
  max_instances INT NULL,
  season_month INT NULL,
  season_day INT NULL,
  requires_weather_check TINYINT(1) NOT NULL DEFAULT 0,
  priority ENUM('low','normal','high') NOT NULL DEFAULT 'normal',
  knowledge_record_id INT NULL,
  source_note VARCHAR(300) NULL,
  rule_version INT NOT NULL DEFAULT 1,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_agro_rule_key (rule_key),
  KEY idx_agro_rule_crop (crop_name),
  KEY idx_agro_rule_active (is_active),
  CONSTRAINT fk_agro_rule_knowledge FOREIGN KEY (knowledge_record_id) REFERENCES agro_knowledge_records(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Configurable weather-sensitive activity triggers (evidence-labelled; never
-- presented as universal agronomic law).
CREATE TABLE IF NOT EXISTS agro_weather_rules (
  id INT NOT NULL AUTO_INCREMENT,
  rule_key VARCHAR(120) NOT NULL,
  applies_category VARCHAR(60) NOT NULL DEFAULT 'any',
  crop_name VARCHAR(120) NULL,
  metric ENUM('precipitation_sum','precipitation_probability','wind_max','temp_max','temp_min','humidity') NOT NULL,
  operator ENUM('gte','lte') NOT NULL,
  threshold DECIMAL(8,2) NOT NULL,
  window_days INT NOT NULL DEFAULT 2,
  alert_title VARCHAR(160) NOT NULL,
  alert_template VARCHAR(400) NOT NULL,
  confidence_note VARCHAR(160) NOT NULL DEFAULT 'Forecast model estimate, not a guaranteed outcome; verify locally.',
  knowledge_record_id INT NULL,
  priority ENUM('low','normal','high') NOT NULL DEFAULT 'normal',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_agro_weather_rule (rule_key),
  KEY idx_agro_weather_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 3. Farm calendar backend
-- ---------------------------------------------------------------------------
-- Audit trail of every schedule generation (idempotency + why).
CREATE TABLE IF NOT EXISTS farm_schedule_generations (
  id INT NOT NULL AUTO_INCREMENT,
  farm_id INT NOT NULL,
  crop_id INT NULL,
  batch_key VARCHAR(48) NOT NULL,
  reason VARCHAR(160) NOT NULL,
  anchor_date DATE NULL,
  rules_applied_count INT NOT NULL DEFAULT 0,
  activities_created INT NOT NULL DEFAULT 0,
  gaps TEXT NULL,
  generated_by INT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_schedule_batch (batch_key),
  KEY idx_schedule_gen_farm (farm_id, crop_id),
  CONSTRAINT fk_schedule_gen_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Persistent farm calendar activities. Historical (completed/skipped) rows are
-- never deleted on regeneration; superseded future rows are cancelled.
CREATE TABLE IF NOT EXISTS farm_calendar_activities (
  id BIGINT NOT NULL AUTO_INCREMENT,
  farm_id INT NOT NULL,
  user_id INT NOT NULL,
  crop_id INT NULL,
  activity_category VARCHAR(60) NOT NULL DEFAULT 'general',
  title VARCHAR(180) NOT NULL,
  description VARCHAR(500) NULL,
  scheduled_date DATE NOT NULL,
  earliest_date DATE NULL,
  latest_date DATE NULL,
  status ENUM('scheduled','due_soon','due_today','overdue','completed','skipped','rescheduled','cancelled') NOT NULL DEFAULT 'scheduled',
  priority ENUM('low','normal','high') NOT NULL DEFAULT 'normal',
  source_rule_id INT NULL,
  source_rule_version INT NULL,
  source_knowledge_id INT NULL,
  weather_dependency VARCHAR(80) NULL,
  generation_batch VARCHAR(48) NULL,
  is_manual TINYINT(1) NOT NULL DEFAULT 0,
  completed_at DATETIME NULL,
  completion_notes VARCHAR(500) NULL,
  skipped_reason VARCHAR(300) NULL,
  rescheduled_from DATE NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_calendar_gen (farm_id, generation_batch, source_rule_id, scheduled_date),
  KEY idx_calendar_farm_date (farm_id, scheduled_date),
  KEY idx_calendar_farm_status (farm_id, status),
  KEY idx_calendar_user_status (user_id, status),
  CONSTRAINT fk_calendar_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE CASCADE,
  CONSTRAINT fk_calendar_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_calendar_crop FOREIGN KEY (crop_id) REFERENCES farm_crops(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Change record for schedule/activity state ("why did this change").
CREATE TABLE IF NOT EXISTS farm_activity_events (
  id BIGINT NOT NULL AUTO_INCREMENT,
  activity_id BIGINT NOT NULL,
  action ENUM('created','completed','skipped','rescheduled','cancelled','status_changed','regenerated') NOT NULL,
  detail VARCHAR(300) NULL,
  actor_user_id INT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_activity_events_activity (activity_id),
  CONSTRAINT fk_activity_events_activity FOREIGN KEY (activity_id) REFERENCES farm_calendar_activities(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 4. Weather cache (server-side; provider-abstracted; never called per page
--    load from random pages).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS weather_cache (
  cache_key VARCHAR(64) NOT NULL,
  provider VARCHAR(40) NOT NULL DEFAULT 'open-meteo',
  latitude DECIMAL(8,4) NOT NULL,
  longitude DECIMAL(8,4) NOT NULL,
  payload MEDIUMTEXT NOT NULL,
  timezone VARCHAR(60) NULL,
  fetched_at DATETIME NOT NULL,
  stale_after_minutes INT NOT NULL DEFAULT 180,
  last_success_at DATETIME NULL,
  last_error VARCHAR(255) NULL,
  last_error_at DATETIME NULL,
  PRIMARY KEY (cache_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 5. Recommendations (deterministic weather/agronomic or AI-explained) and
--    in-app notifications. dedupe_key guarantees no duplicate notifications.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS farm_recommendations (
  id INT NOT NULL AUTO_INCREMENT,
  farm_id INT NOT NULL,
  user_id INT NOT NULL,
  crop_id INT NULL,
  activity_id BIGINT NULL,
  recommendation_type ENUM('weather_alert','agronomic_tip','schedule_change','general') NOT NULL DEFAULT 'general',
  basis ENUM('knowledge_base','weather_rule','ai_rag') NOT NULL,
  title VARCHAR(200) NOT NULL,
  body TEXT NOT NULL,
  suggested_action VARCHAR(400) NULL,
  trigger_condition VARCHAR(200) NULL,
  forecast_period VARCHAR(120) NULL,
  confidence VARCHAR(40) NULL,
  data_freshness VARCHAR(120) NULL,
  source_knowledge_ids VARCHAR(200) NULL,
  source_labels VARCHAR(300) NULL,
  ai_request_ref VARCHAR(64) NULL,
  dedupe_key VARCHAR(140) NOT NULL,
  status ENUM('pending','accepted','dismissed','expired') NOT NULL DEFAULT 'pending',
  weather_fetched_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_recommendation_dedupe (dedupe_key),
  KEY idx_recommendation_farm (farm_id, status),
  KEY idx_recommendation_user (user_id, status),
  CONSTRAINT fk_recommendation_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE CASCADE,
  CONSTRAINT fk_recommendation_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS farm_notifications (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  farm_id INT NULL,
  activity_id BIGINT NULL,
  recommendation_id INT NULL,
  type ENUM('activity_due_soon','activity_due_today','activity_overdue','weather_warning','recommendation_new','schedule_change') NOT NULL,
  title VARCHAR(180) NOT NULL,
  body VARCHAR(500) NOT NULL,
  dedupe_key VARCHAR(160) NOT NULL,
  read_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_notification_dedupe (dedupe_key),
  KEY idx_notifications_user (user_id, read_at),
  CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- SEED KNOWLEDGE (INSERT IGNORE: admin edits are never overwritten).
-- Sources: KALRO-hosted training material (keep.kalro.org), KALRO-cited Kenyan
-- extension guidance, FAO GIEWS Kenya country brief, and VAYUMA's own
-- published crop calendar content. Everything carries an explicit status.
-- ============================================================================
INSERT IGNORE INTO agro_knowledge_records
  (slug, title, category, crop_name, crop_category, content, recommendation, warnings, source_institution, source_document, source_url, source_date, verification_status, version)
VALUES
('maize-crop-profile', 'Maize crop profile (Kenya)', 'crop_profile', 'Maize', 'crop',
 'Maize is Kenya''s most important staple cereal. It performs best in well-drained, fertile soils (commonly pH 5.5-7.5) with dependable moisture during establishment, flowering and grain filling. Season length varies widely by variety: early maturing varieties are ready in about 3-4 months while late, highland varieties can take 5 months or more. Plant at the onset of reliable rains for your area.',
 'Choose a variety suited to your altitude and season length from a certified seed supplier, and plant with the onset of reliable rains.',
 'Variety maturity classes differ; confirm the variety''s expected season length on the seed packet.',
 'KALRO-cited Kenyan extension guidance', 'Kenya maize production extension guidance', 'https://www.standardmedia.co.ke/health/smart-harvest/article/2001480338/try-these-tips-to-increase-your-maize-yield-smart-harvest', '2023-08-28', 'reviewed_extension', 1),
('maize-planting-spacing', 'Maize planting and spacing (Kenya)', 'planting', 'Maize', 'crop',
 'Maize is planted by direct seeding at 2-5 cm depth in moist soil (up to 10 cm in dry conditions). The commonly recommended spacing in Kenya is 75 cm between rows and 25-30 cm between plants (about 44,000 plants per hectare at 75x25 with one seed per hill; wider 90x30 spacing is used in dry areas to reduce moisture competition). A small amount of basal fertiliser placed in the planting hole must be mixed thoroughly with soil so seed never touches undiluted fertiliser.',
 'Plant certified seed at 75x25 to 75x30 cm spacing (adjust for rainfall and variety), with seed rate about 8-10 kg per acre.',
 'Seed touching concentrated basal fertiliser can germinate poorly; always mix fertiliser with soil first.',
 'KALRO-cited Kenyan extension guidance', 'Kenya maize production extension guidance', 'https://aiap.or.ke/index.php/2023/05/17/expert-guide-to-maize-farming-in-kenya/', '2023-05-17', 'reviewed_extension', 1),
('maize-topdressing', 'Maize top-dressing timing (Kenya)', 'fertilisation', 'Maize', 'crop',
 'Top-dressing with CAN (Calcium Ammonium Nitrate) is commonly recommended when the crop is about knee high, roughly 4-6 weeks, placed 10-15 cm away from the stem. In high-rainfall areas a second split is often applied before tasseling (about 8-10 weeks). Growth-stage timing matters more than calendar dates because varieties grow at different speeds.',
 'Plan one CAN top-dress when maize is knee high (about 4-6 weeks) and, where rainfall is good, a second before tasseling. Follow current product and soil-test guidance for rates.',
 'Do not apply fertiliser rates from a calendar without considering soil test results, variety and rainfall; consult your local extension office for rates.',
 'KALRO-cited Kenyan extension guidance', 'Kenya maize production extension guidance', 'https://aiap.or.ke/index.php/2023/05/17/expert-guide-to-maize-farming-in-kenya/', '2023-05-17', 'reviewed_extension', 1),
('maize-harvest-storage', 'Maize harvest and aflatoxin-safe storage', 'post_harvest', 'Maize', 'crop',
 'Harvest when grain reaches physiological maturity (husks dry, black layer forms; about 30-35% moisture then dried). Dry shelled maize to about 13% moisture before storage to reduce mould and aflatoxin risk. KALRO has developed the biocontrol product Aflasafe KE01, applied in the field before flowering, which studies show reduces aflatoxin substantially.',
 'Dry grain properly before storage and store in a clean, dry, pest-proof store; discuss aflatoxin biocontrol with your extension officer.',
 'Storing damp maize encourages aflatoxin, which is a health hazard.',
 'KALRO (Katumai research cited)', 'Kenya maize production extension guidance', 'https://nuasense.com/blog/growing-maize-in-kenya/', '2026-03-19', 'reviewed_extension', 1),
('beans-crop-profile', 'Beans crop profile (Kenya)', 'crop_profile', 'Beans', 'crop',
 'Beans in Kenya commonly take about 2-4 months from planting to dry harvest depending on variety. They need dependable moisture during establishment, flowering and pod formation, and do poorly in waterlogged soil. Beans are frequently intercropped with maize.',
 'Choose a locally adapted variety, plant with the rains, and keep the field weed-free early while avoiding root damage.',
 'Avoid waterlogging; prolonged wet foliage encourages disease.',
 'VAYUMA crop calendar content (existing platform guidance)', 'VAYUMA Crop Calendar page', 'crop_calendar.php', NULL, 'vayuma_authored', 1),
('tomato-crop-profile', 'Tomato crop profile (Kenya)', 'crop_profile', 'Tomato', 'crop',
 'Tomatoes commonly take about 3-5 months from transplanting to productive harvest depending on variety. They need consistent watering, good drainage, staking or support, and careful monitoring for leaf spots, wilting and fruit pests. Prolonged wet foliage should be avoided.',
 'Use healthy seedlings, harden them before transplanting, water consistently and monitor for pests and disease frequently.',
 'Avoid overhead wetting of foliage where possible; tomato diseases spread rapidly in wet conditions.',
 'VAYUMA crop calendar content (existing platform guidance)', 'VAYUMA Crop Calendar page', 'crop_calendar.php', NULL, 'vayuma_authored', 1),
('potato-crop-profile', 'Irish potato crop profile (Kenya)', 'crop_profile', 'Irish Potato', 'crop',
 'Irish potatoes commonly take about 3-4 months to maturity depending on variety. Use loose, well-drained soil and healthy certified seed tubers. Earth up (ridge soil around plants) during early growth to protect developing tubers from light and pests. Keep moisture reasonably steady; potatoes do poorly in waterlogged soil.',
 'Plant certified seed tubers at recommended spacing, earth up during early growth, and monitor for blight symptoms throughout the season.',
 'Potato blight can destroy a crop quickly in wet weather; seek extension advice at the first symptoms.',
 'VAYUMA crop calendar content (existing platform guidance)', 'VAYUMA Crop Calendar page', 'crop_calendar.php', NULL, 'vayuma_authored', 1),
('banana-orchard-maintenance', 'Banana orchard maintenance cycle', 'pruning_maintenance', 'Banana', 'crop',
 'KALRO banana production training covers the recurring management cycle for established bananas: de-suckering (removing excess suckers so the mat keeps a manageable stool), pruning of dead or diseased leaves, propping of bearing plants against wind and bunch weight, basin formation, weeding and water management. These are repeated rounds through the year rather than a single seasonal operation.',
 'Run a regular maintenance round on each banana stool: keep the desired number of followers, remove dead leaves, and prop plants carrying heavy bunches.',
 'Use clean tools between stools; banana bacterial wilt spreads easily via contaminated tools and infected planting material.',
 'KALRO', 'Banana production training manual (climate-smart agriculture module)', 'https://keep.kalro.org/appfiles/media/vc_files/banana-training-manual-8-12-20.pdf', NULL, 'verified_institutional', 1),
('banana-wilt-hygiene', 'Banana bacterial wilt hygiene', 'disease_management', 'Banana', 'crop',
 'KALRO''s banana bacterial wilt factsheet describes the disease as attacking all cultivars with potential for complete loss when unmanaged, spreading through infected planting material, insects visiting the male bud and farm tools. Recommended cultural measures include close monitoring, using clean planting material, removing male flower buds with a forked stick, uprooting and burying affected plants, and disinfecting farm tools (for example with a dilute bleach solution) between plants. There are no recommended chemical cures.',
 'Monitor the plantation routinely, disinfect tools between plants, de-bud male flowers with a clean forked stick, and uproot and bury wilted mats promptly.',
 'Never move suckers from infected fields; report suspected outbreaks to agricultural extension staff.',
 'KALRO / NAVCDP', 'Banana bacterial wilt diagnosis and management factsheet', 'https://navcdp.kalro.org/docs/banana/Diagnosis%20and%20Management%20of%20%20Banana%20Bacterial%20Wilt%20%20factsheet.pdf', '2024', 'verified_institutional', 1),
('tea-plucking-rounds', 'Tea plucking rounds', 'harvest', 'Tea', 'crop',
 'Tea is harvested on repeated plucking rounds rather than a single seasonal harvest. During favourable growing conditions plucking rounds are commonly scheduled about every 7-14 days depending on shoot growth rate, region and season; rounds lengthen in cold or dry periods. Maintaining the plucking table and plucking standard (e.g. two leaves and a bud) sustains yield and quality.',
 'Schedule plucking rounds at the interval your shoot growth indicates (commonly 7-14 days in favourable conditions) and keep the plucking table level.',
 'Over-planking or extended rounds reduce quality and yield; consult your factory or extension officer for your zone''s schedule.',
 'Kenyan tea extension guidance (reviewed)', 'Kenya extension ecosystem guidance', 'https://www.kalro.org/', NULL, 'reviewed_extension', 1),
('coffee-pruning-cycle', 'Coffee pruning and maintenance cycle', 'pruning_maintenance', 'Coffee', 'crop',
 'Coffee is a long-lived perennial with an annual maintenance cycle: pruning is commonly done main harvest, removing old or exhausted branches, suckers and low-hanging growth to keep the bush open and productive. Coffee also needs recurring nutrition, mulching and pest/disease monitoring (including coffee berry disease and leaf rust watches in suitable seasons). Exact local timing varies by region and variety.',
 'Plan an annual pruning round main harvest and monitor for pests and disease through the year; confirm local timing with your county extension office or factory agronomist.',
 'Pruning with contaminated tools can spread disease; do not guess local timing — verify with local extension guidance.',
 'Kenyan coffee extension guidance (reviewed)', 'Kenya extension ecosystem guidance', 'https://www.kalro.org/', NULL, 'reviewed_extension', 1),
('kenya-seasons-context', 'Kenya growing seasons (context, not a schedule)', 'general', NULL, NULL,
 'Kenya has two principal rain-fed seasons: the long rains (roughly March-May), the main planting season in most regions, and the short rains (roughly October-December), important especially in semi-arid eastern and coastal areas. In unimodal high-rainfall areas (Central, Rift Valley, Western) main-season crops planted around March-April are typically harvested from about July (lowland/medium varieties) or October onwards (highland maize). Onset dates, season length and suitability vary substantially by county, altitude and year.',
 'Treat national season windows as background context only; use your actual planting date and local forecasts for planning, and confirm local timing with your extension office.',
 'A national crop calendar is not an exact planting schedule for any individual farm.',
 'FAO GIEWS / UNCTAD Kenya overview', 'FAO GIEWS Kenya country brief; UNCTAD overview of Kenyan agriculture', 'https://www.fao.org/giews/countrybrief/country/KEN/pdf/KEN.pdf', NULL, 'verified_institutional', 1),
('weather-forecast-use', 'Using weather forecasts safely in farm decisions', 'general', NULL, NULL,
 'Forecasts used in VAYUMA are model estimates (Open-Meteo), not measurements from your field. They are most reliable in the next few days and less certain further out. Rainfall in particular can miss or exceed the forecast. Weather-aware suggestions in VAYUMA describe what triggered them, the forecast period, the data age and the source, and always leave the final decision to you.',
 'Check the forecast freshness before acting on a weather suggestion, compare with local observations, and follow official warnings from the Kenya Meteorological Department for severe weather.',
 'Never treat a forecast as a guaranteed outcome; weather data licensing and attribution apply (see open-meteo.com).',
 'VAYUMA (educational)', 'VAYUMA weather integration design', 'https://open-meteo.com/en/docs', NULL, 'vayuma_authored', 1),
('chemical-safety-general', 'Safe handling of farm chemicals', 'safety', NULL, NULL,
 'Any pesticide, fungicide, herbicide or fertiliser application must follow the current product label: correct product for the problem, correct rate, protective clothing, calm dry weather, and safe storage away from children, food and feed. VAYUMA does not recommend specific products or rates.',
 'Read and follow the product label, wear appropriate protection, spray in suitable weather, and dispose of containers safely.',
 'Never reuse chemical containers and never apply products whose label you have not read.',
 'VAYUMA (educational)', 'General farm safety guidance', NULL, NULL, 'vayuma_authored', 1);

-- ============================================================================
-- SEED SCHEDULING RULES (deterministic, conservative, source-referenced).
-- Offsets derive from the sourced guidance above; windows are deliberately
-- wide and each activity tells the farmer why it was scheduled.
-- ============================================================================
INSERT IGNORE INTO agro_scheduling_rules
  (rule_key, title, crop_name, crop_category, lifecycle_kind, growth_stage, activity_type, activity_category,
   title_template, description_template, trigger_type, offset_days, window_before_days, window_after_days,
   first_offset_days, interval_days, horizon_days, max_instances, season_month, season_day,
   requires_weather_check, priority, knowledge_record_id, source_note, rule_version, is_active)
VALUES
-- Maize (annual)
('maize-land-prep', 'Maize: final land preparation', 'Maize', 'crop', 'annual', 'land_preparation', 'land_preparation', 'land_preparation',
 'Prepare the seedbed for planting', 'Clear weeds and prepare a seedbed so planting can start with the rains; ensure drainage.', 'anchor_offset', -14, 3, 4, NULL, NULL, NULL, NULL, NULL, NULL, 0, 'normal',
 (SELECT id FROM agro_knowledge_records WHERE slug='maize-crop-profile'), 'Plant at rain onset; prepare beforehand.', 1, 1),
('maize-gap-filling', 'Maize: check germination and fill gaps', 'Maize', 'crop', 'annual', 'establishment', 'establishment', 'establishment',
 'Check germination and fill gaps', 'Walk the field about a week; where germination failed, refill gaps promptly with the same variety.', 'anchor_offset', 7, 0, 7, NULL, NULL, NULL, NULL, NULL, NULL, 0, 'normal',
 (SELECT id FROM agro_knowledge_records WHERE slug='maize-crop-profile'), 'Early establishment check.', 1, 1),
('maize-weeding-rounds', 'Maize: weed control rounds', 'Maize', 'crop', 'annual', 'vegetative', 'weed_control', 'weed_management',
 'Weed the maize field (round #n)', 'Keep the crop weed-free, especially in the first six weeks; avoid damaging roots.', 'recurring_interval', NULL, 2, 3, 21, 21, 63, 3, NULL, NULL, 0, 'high',
 (SELECT id FROM agro_knowledge_records WHERE slug='maize-crop-profile'), 'Critical early weed control window.', 1, 1),
('maize-topdress-1', 'Maize: first top-dressing (knee height)', 'Maize', 'crop', 'annual', 'vegetative', 'fertiliser_application', 'fertilisation',
 'Top-dress maize (first CAN round)', 'Maize is around knee height now: apply the first CAN top-dress about 10-15 cm from stems. Confirm the rate for your soils with your extension office or soil test.', 'anchor_offset', 32, 7, 10, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'high',
 (SELECT id FROM agro_knowledge_records WHERE slug='maize-topdressing'), 'CAN at knee height, about 4-6 weeks.', 1, 1),
('maize-topdress-2', 'Maize: optional second top-dressing (pre-tasseling)', 'Maize', 'crop', 'annual', 'vegetative', 'fertiliser_application', 'fertilisation',
 'Optional second top-dress before tasseling', 'In high-rainfall areas a second CAN split is often applied before tasseling. Skip if the crop looks oversupplied or rains are poor; confirm locally.', 'anchor_offset', 63, 7, 7, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'normal',
 (SELECT id FROM agro_knowledge_records WHERE slug='maize-topdressing'), 'Second split 8-10 weeks where rainfall allows.', 1, 1),
('maize-pest-scouting', 'Maize: pest and disease scouting rounds', 'Maize', 'crop', 'annual', 'vegetative', 'pest_disease_scouting', 'pest_disease',
 'Scout maize for pests (e.g. fall armyworm)', 'Inspect leaves and whorls for fall armyworm and other pests; act early using label-approved options and record what you find.', 'recurring_interval', NULL, 1, 2, 14, 7, 91, 12, NULL, NULL, 0, 'normal',
 (SELECT id FROM agro_knowledge_records WHERE slug='maize-crop-profile'), 'Regular scouting is standard extension advice.', 1, 1),
('maize-harvest-window', 'Maize: harvest window opens', 'Maize', 'crop', 'annual', 'maturation', 'harvest', 'harvest',
 'Maize harvest window (variety-dependent)', 'Early varieties may be ready from about 4 months; late highland varieties take up to about 5 months. Judge readiness on the crop (dry husks, hard grain) and dry grain properly before storage.', 'anchor_offset', 140, 20, 40, NULL, NULL, NULL, NULL, NULL, NULL, 0, 'high',
 (SELECT id FROM agro_knowledge_records WHERE slug='maize-harvest-storage'), 'Maturity varies 3-5 months by variety; window reflects that range.', 1, 1),
-- Beans (annual)
('beans-weeding', 'Beans: early weed control', 'Beans', 'crop', 'annual', 'vegetative', 'weed_control', 'weed_management',
 'Weed the bean field', 'Remove weeds while plants are small and roots are shallow.', 'anchor_offset', 21, 3, 7, NULL, NULL, NULL, NULL, NULL, NULL, 0, 'high',
 (SELECT id FROM agro_knowledge_records WHERE slug='beans-crop-profile'), 'Early weed control guidance.', 1, 1),
('beans-harvest-window', 'Beans: harvest window opens', 'Beans', 'crop', 'annual', 'maturation', 'harvest', 'harvest',
 'Bean harvest window (variety-dependent)', 'Beans commonly mature between about 2 and 4 months depending on variety. Harvest when pods mature and dry thoroughly before storage.', 'anchor_offset', 75, 15, 25, NULL, NULL, NULL, NULL, NULL, NULL, 0, 'high',
 (SELECT id FROM agro_knowledge_records WHERE slug='beans-crop-profile'), '2-4 month maturity range.', 1, 1),
-- Tomato (annual, transplant anchor)
('tomato-staking', 'Tomato: staking and support', 'Tomato', 'crop', 'annual', 'vegetative', 'crop_maintenance', 'pruning_maintenance',
 'Stake or support tomato plants', 'Support plants and tie stems loosely as they grow to keep fruit off the ground.', 'anchor_offset', 21, 3, 10, NULL, NULL, NULL, NULL, NULL, NULL, 0, 'normal',
 (SELECT id FROM agro_knowledge_records WHERE slug='tomato-crop-profile'), 'Standard tomato maintenance.', 1, 1),
('tomato-scouting', 'Tomato: pest and disease scouting rounds', 'Tomato', 'crop', 'annual', 'vegetative', 'pest_disease_scouting', 'pest_disease',
 'Scout tomatoes for pests and disease', 'Inspect leaves, stems and fruit for leaf spots, wilting and insects; address early per label and local advice.', 'recurring_interval', NULL, 1, 2, 14, 7, 84, 10, NULL, NULL, 0, 'normal',
 (SELECT id FROM agro_knowledge_records WHERE slug='tomato-crop-profile'), 'Frequent inspection is core tomato advice.', 1, 1),
('tomato-harvest-window', 'Tomato: harvest window opens', 'Tomato', 'crop', 'annual', 'fruiting', 'harvest', 'harvest',
 'Tomato harvest begins (variety-dependent)', 'Fruit typically starts ripening about 2-4 months depending on variety; pick at appropriate maturity and handle carefully.', 'anchor_offset', 75, 15, 45, NULL, NULL, NULL, NULL, NULL, NULL, 0, 'normal',
 (SELECT id FROM agro_knowledge_records WHERE slug='tomato-crop-profile'), '3-5 month range to productive harvest.', 1, 1),
-- Irish Potato (annual)
('potato-earthing-up', 'Irish potato: earthing up', 'Irish Potato', 'crop', 'annual', 'vegetative', 'crop_maintenance', 'pruning_maintenance',
 'Earth up potato ridges', 'Ridge soil around plants to protect developing tubers from light and pests.', 'anchor_offset', 28, 7, 7, NULL, NULL, NULL, NULL, NULL, NULL, 0, 'high',
 (SELECT id FROM agro_knowledge_records WHERE slug='potato-crop-profile'), 'Standard potato practice.', 1, 1),
('potato-blight-scouting', 'Irish potato: blight and pest scouting rounds', 'Irish Potato', 'crop', 'annual', 'vegetative', 'pest_disease_scouting', 'pest_disease',
 'Scout potatoes for blight', 'Check leaves for blight symptoms, especially in wet spells; seek extension advice at the first sign.', 'recurring_interval', NULL, 1, 2, 21, 7, 77, 9, NULL, NULL, 1, 'high',
 (SELECT id FROM agro_knowledge_records WHERE slug='potato-crop-profile'), 'Blight risk rises in wet weather.', 1, 1),
('potato-harvest-window', 'Irish potato: harvest window opens', 'Irish Potato', 'crop', 'annual', 'maturation', 'harvest', 'harvest',
 'Potato harvest window (variety-dependent)', 'Potatoes commonly mature in about 3-4 months; harvest when the canopy has died back and cure tubers carefully before storage.', 'anchor_offset', 105, 15, 15, NULL, NULL, NULL, NULL, NULL, NULL, 0, 'high',
 (SELECT id FROM agro_knowledge_records WHERE slug='potato-crop-profile'), '3-4 month maturity range.', 1, 1),
-- Perennials (establishment-date anchored, recurring)
('tea-plucking-rounds', 'Tea: plucking round', 'Tea', 'crop', 'perennial', NULL, 'harvest', 'harvest',
 'Tea plucking round (#n)', 'Regular plucking round; keep the plucking table level and the plucking standard consistent. The suitable interval depends on shoot growth (commonly 7-14 days in favourable conditions).', 'recurring_interval', NULL, 1, 3, 7, 10, 360, 36, NULL, NULL, 0, 'normal',
 (SELECT id FROM agro_knowledge_records WHERE slug='tea-plucking-rounds'), 'Repeated plucking rounds; interval varies with growth.', 1, 1),
('tea-field-maintenance', 'Tea: field maintenance round', 'Tea', 'crop', 'perennial', NULL, 'crop_maintenance', 'pruning_maintenance',
 'Tea field maintenance round (#n)', 'Weed, mulch and inspect the tea field; keep drainage clear.', 'recurring_interval', NULL, 7, 14, 30, 90, 360, 4, NULL, NULL, 0, 'low',
 (SELECT id FROM agro_knowledge_records WHERE slug='tea-plucking-rounds'), 'Routine perennial maintenance.', 1, 1),
('banana-maintenance-round', 'Banana: orchard maintenance round', 'Banana', 'crop', 'perennial', NULL, 'crop_maintenance', 'pruning_maintenance',
 'Banana maintenance round (#n)', 'De-sucker stools to keep a manageable stand, remove dead leaves, prop bearing plants and keep basins clean. Use disinfected tools.', 'recurring_interval', NULL, 7, 14, 30, 60, 360, 6, NULL, NULL, 0, 'normal',
 (SELECT id FROM agro_knowledge_records WHERE slug='banana-orchard-maintenance'), 'KALRO banana training: de-suckering, pruning, propping rounds.', 1, 1),
('banana-wilt-monitoring', 'Banana: bacterial wilt monitoring', 'Banana', 'crop', 'perennial', NULL, 'pest_disease_scouting', 'pest_disease',
 'Monitor bananas for wilt symptoms', 'Check stools for wilt signs (yellowing, wilting leaves, discoloured fruit bunches). Uproot and bury affected mats; disinfect tools.', 'recurring_interval', NULL, 2, 5, 30, 30, 360, 12, NULL, NULL, 0, 'high',
 (SELECT id FROM agro_knowledge_records WHERE slug='banana-wilt-hygiene'), 'KALRO factsheet: close monitoring is a key cultural measure.', 1, 1),
('coffee-pruning-annual', 'Coffee: annual pruning round', 'Coffee', 'crop', 'perennial', NULL, 'crop_maintenance', 'pruning_maintenance',
 'Coffee pruning round', 'Prune main harvest: remove exhausted branches and suckers and keep the bush open. Confirm local timing with your extension office or factory agronomist.', 'seasonal_date', NULL, 20, 40, NULL, NULL, NULL, NULL, 2, 15, 0, 'normal',
 (SELECT id FROM agro_knowledge_records WHERE slug='coffee-pruning-cycle'), 'Annual post-harvest pruning cycle; local timing varies.', 1, 1),
('coffee-monitoring', 'Coffee: pest and disease monitoring', 'Coffee', 'crop', 'perennial', NULL, 'pest_disease_scouting', 'pest_disease',
 'Monitor coffee for pests and disease', 'Regularly inspect for coffee berry disease, leaf rust and pests, especially in suitable weather for disease; follow label and local guidance.', 'recurring_interval', NULL, 2, 5, 30, 30, 360, 12, NULL, NULL, 0, 'normal',
 (SELECT id FROM agro_knowledge_records WHERE slug='coffee-pruning-cycle'), 'Recurring monitoring per extension guidance.', 1, 1),
-- Category-wide (any crop without crop-specific rules)
('any-pest-monitoring', 'Enterprise: general pest and disease walk', NULL, 'crop', 'any', NULL, 'pest_disease_scouting', 'pest_disease',
 'Walk the enterprise and check for pests or disease', 'Regular inspection helps catch problems early. Record anything unusual and consult an extension officer if you cannot identify it.', 'recurring_interval', NULL, 1, 3, 14, 14, 120, 8, NULL, NULL, 0, 'low',
 (SELECT id FROM agro_knowledge_records WHERE slug='chemical-safety-general'), 'Generic monitoring for enterprises without specific rules.', 1, 1);

-- ============================================================================
-- SEED WEATHER RULES (configurable triggers, evidence-labelled).
-- ============================================================================
INSERT IGNORE INTO agro_weather_rules
  (rule_key, applies_category, crop_name, metric, operator, threshold, window_days, alert_title, alert_template, confidence_note, priority, is_active)
VALUES
('spray-wind-caution', 'pest_disease', NULL, 'wind_max', 'gte', 15, 2,
 'Unsuitable spraying wind forecast',
 'Daily wind of {value} km/h is forecast in the next {window} day(s). Spraying in strong wind risks drift onto people, neighbouring crops and water sources. Consider waiting for a calmer day; follow product label conditions.',
 'Forecast model estimate, not a guaranteed outcome; verify local conditions before spraying.', 'high', 1),
('spray-rain-caution', 'pest_disease', NULL, 'precipitation_probability', 'gte', 60, 2,
 'Rain may wash off sprays',
 'Rain probability of {value}% is forecast in the next {window} day(s). Rain soon can wash products off before they work. If you must spray, check the label rain guidance and re-check the forecast.',
 'Forecast model estimate; local showers can differ.', 'normal', 1),
('fertiliser-rain-flag', 'fertilisation', NULL, 'precipitation_sum', 'gte', 20, 2,
 'Heavy rain forecast around a fertiliser activity',
 'About {value} mm of rain is forecast in the next {window} day(s). Heavy rain soon application can wash nutrients away. Where practical, time top-dressing so it is not immediately followed by the heaviest rain.',
 'Forecast model estimate; verify with local observations.', 'normal', 1),
('planting-rain-flag', 'planting', NULL, 'precipitation_probability', 'gte', 70, 2,
 'Rain expected around a planting activity',
 'Rain probability of {value}% is forecast in the next {window} day(s). Planting just ahead of reliable rain can help germination, but waterlogging harms many seeds. Check your soil drainage before proceeding.',
 'Forecast model estimate; do not treat as a guaranteed rainfall event.', 'normal', 1),
('irrigation-heat-flag', 'irrigation', NULL, 'temp_max', 'gte', 32, 2,
 'Very hot days forecast — check water needs',
 'Daytime temperatures of about {value} °C are forecast in the next {window} day(s). Hot, dry conditions raise crop water demand. Check soil moisture before irrigating and water efficiently.',
 'Forecast model estimate; verify field soil moisture.', 'normal', 1);

-- ==========================================================================
-- 4. AI preferences + notification Phase-7 columns
-- farmer_ai_preferences, ai_notification_triggers, ai_suggestions_log, kenya_region_weather_cache, and guarded ALTERs adding farm_notifications.priority / expires_at / action_url + the extended type ENUM (agenda_reminder, ai_alert, …). Information_schema-guarded — safe to re-run on TiDB.
-- ==========================================================================

-- =============================================================================
-- VAYUMA — Farmer-preference AI, free farm weather cache, backend AI triggers
-- and acknowledged AI suggestions.            (2026-11, MySQL 8 / TiDB safe)
--
-- Idempotent: safe to run more than once. Column / ENUM changes are guarded
-- through information_schema + PREPARE, so nothing fails when already applied.
-- No foreign keys on purpose: users/farms use INT ids on some deployments and
-- BIGINT here; ownership is enforced in application code on every query.
--
-- Rollback (manual):
--   DROP TABLE IF EXISTS ai_suggestions_log, ai_notification_triggers,
--                        kenya_region_weather_cache, farmer_ai_preferences;
--   ALTER TABLE farm_locations DROP COLUMN region_code;
--   ALTER TABLE farm_notifications DROP COLUMN action_url;
-- =============================================================================

-- 1. Farmer AI preferences (one row per farmer) -------------------------------
CREATE TABLE IF NOT EXISTS farmer_ai_preferences (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  farm_id BIGINT UNSIGNED NULL,
  preferred_lang VARCHAR(12) NOT NULL DEFAULT 'en',
  focus_areas_json TEXT NULL,
  region_override VARCHAR(40) NULL,
  county_override VARCHAR(60) NULL,
  rain_alert_threshold_pct TINYINT UNSIGNED NOT NULL DEFAULT 60,
  wind_spray_limit_kmh DECIMAL(5,2) NOT NULL DEFAULT 15.00,
  max_temp_alert_c DECIMAL(4,1) NOT NULL DEFAULT 32.0,
  min_temp_alert_c DECIMAL(4,1) NOT NULL DEFAULT 10.0,
  advisory_cadence ENUM('on_trigger','daily','twice_daily') NOT NULL DEFAULT 'daily',
  notifications_enabled TINYINT(1) NOT NULL DEFAULT 1,
  last_check_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_farmer_ai_pref_user (user_id),
  KEY idx_farmer_ai_pref_farm (farm_id),
  KEY idx_farmer_ai_pref_notify (notifications_enabled, last_check_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Regional free-weather cache (Open-Meteo, 45-minute TTL) ------------------
--    cache_key example: region_central_highlands_lat_neg1x17_lon_36x84
--    payload_json.source: open_meteo_live (served later as "cached");
--    the regional seasonal fallback is computed, never stored.
CREATE TABLE IF NOT EXISTS kenya_region_weather_cache (
  cache_key VARCHAR(128) NOT NULL,
  region_name VARCHAR(60) NULL,
  county_name VARCHAR(60) NULL,
  latitude DECIMAL(9,6) NOT NULL,
  longitude DECIMAL(9,6) NOT NULL,
  payload_json LONGTEXT NOT NULL,
  fetched_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  PRIMARY KEY (cache_key),
  KEY idx_kenya_wx_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Backend AI notification triggers (deduplicated by context_hash) ----------
CREATE TABLE IF NOT EXISTS ai_notification_triggers (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  farm_id BIGINT UNSIGNED NULL,
  trigger_type VARCHAR(40) NOT NULL,
  severity ENUM('info','warning','urgent') NOT NULL DEFAULT 'info',
  trigger_summary VARCHAR(255) NOT NULL,
  context_hash CHAR(64) NOT NULL,
  payload_json LONGTEXT NULL,
  status ENUM('pending','dispatched','acknowledged','dismissed') NOT NULL DEFAULT 'pending',
  suggestion_id BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  dispatched_at DATETIME NULL,
  acknowledged_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY idx_ai_trig_user_hash (user_id, context_hash, created_at),
  KEY idx_ai_trig_user_status (user_id, status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Acknowledged AI suggestions -----------------------------------------------
CREATE TABLE IF NOT EXISTS ai_suggestions_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  farm_id BIGINT UNSIGNED NULL,
  trigger_id BIGINT UNSIGNED NULL,
  prompt_mode ENUM('preference_sync','trigger_alert','on_demand') NOT NULL DEFAULT 'on_demand',
  source VARCHAR(12) NOT NULL DEFAULT 'rules',
  lang VARCHAR(12) NOT NULL DEFAULT 'en',
  context_hash CHAR(64) NULL,
  acknowledged_prefs_json TEXT NULL,
  acknowledged_json LONGTEXT NULL,
  location_summary VARCHAR(255) NULL,
  weather_summary TEXT NULL,
  suggestion_text TEXT NOT NULL,
  suggestions_json LONGTEXT NULL,
  alert_json TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_ai_sug_user_created (user_id, created_at),
  KEY idx_ai_sug_user_mode (user_id, prompt_mode, created_at),
  KEY idx_ai_sug_trigger (trigger_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Farm location: region_code (county, sub-county, ward, latitude and -------
--    longitude already live in farm_locations — farms_core.sql).
SET @c := (SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_locations');
SET @d := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_locations' AND COLUMN_NAME='region_code');
SET @s := IF(@c>0 AND @d=0, 'ALTER TABLE farm_locations ADD COLUMN region_code VARCHAR(40) NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @d := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_locations' AND INDEX_NAME='idx_farm_locations_region');
SET @s := IF(@c>0 AND @d=0, 'ALTER TABLE farm_locations ADD INDEX idx_farm_locations_region (region_code)', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- 6. Notifications: priority / expiry (if Phase 7 was skipped), deep link -----
--    column and the new 'ai_alert' type.
SET @c := (SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications');

SET @d := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications' AND COLUMN_NAME='priority');
SET @s := IF(@c>0 AND @d=0, 'ALTER TABLE farm_notifications ADD COLUMN priority ENUM(''normal'',''low'',''high'',''urgent'') NOT NULL DEFAULT ''normal''', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @d := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications' AND COLUMN_NAME='expires_at');
SET @s := IF(@c>0 AND @d=0, 'ALTER TABLE farm_notifications ADD COLUMN expires_at DATETIME NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @d := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications' AND COLUMN_NAME='action_url');
SET @s := IF(@c>0 AND @d=0, 'ALTER TABLE farm_notifications ADD COLUMN action_url VARCHAR(255) NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- Append 'ai_alert' to the type ENUM (appending members is an online,
-- lossless change on MySQL 8 and TiDB). Skipped when already present or when
-- the column is not an ENUM.
SET @d := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications' AND COLUMN_NAME='type'
    AND DATA_TYPE='enum' AND COLUMN_TYPE NOT LIKE '%''ai_alert''%');
SET @s := IF(@c>0 AND @d>0, 'ALTER TABLE farm_notifications MODIFY COLUMN type ENUM(''activity_due_soon'',''activity_due_today'',''activity_overdue'',''weather_warning'',''recommendation_new'',''schedule_change'',''trial_ending'',''trial_ended'',''ai_insight'',''marketplace_opportunity'',''operational_reminder'',''marketplace_bulletin'',''setup_complete'',''daily_checklist'',''agenda_reminder'',''ai_alert'') NOT NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- Verify (optional):
--   SHOW CREATE TABLE farmer_ai_preferences;
--   SELECT COLUMN_TYPE FROM information_schema.COLUMNS
--    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications' AND COLUMN_NAME='type';

-- ==========================================================================
-- 5. Weather + calendar + subscription suite
-- farm_calendar_events, farm_event_reminders, farm_activity_recommendations. Idempotent.
-- ==========================================================================

-- =============================================================================
-- VAYUMA · Weather Intelligence, Smart Calendar & Trial Reconciliation
-- Migration: 2026_12_weather_calendar_subscription_suite.sql
-- Target:    TiDB Cloud & MySQL 8.0+ (UTF8MB4, InnoDB, zero triggers)
-- Idempotent: Safe to run multiple times without errors or destructive changes.
-- =============================================================================

SET NAMES utf8mb4;

-- -----------------------------------------------------------------------------
-- 1. farm_weather_cache
--    Per-farm cached weather payload (Open-Meteo current + hourly + 7-day daily)
--    with explicit fetched_at / expires_at / is_stale fallback flags.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS farm_weather_cache (
  id BIGINT NOT NULL AUTO_INCREMENT,
  farm_id INT NOT NULL,
  user_id INT NOT NULL,
  provider VARCHAR(40) NOT NULL DEFAULT 'open-meteo',
  latitude DECIMAL(9,6) NOT NULL,
  longitude DECIMAL(9,6) NOT NULL,
  timezone VARCHAR(64) NOT NULL DEFAULT 'Africa/Nairobi',
  location_label VARCHAR(160) NOT NULL DEFAULT '',
  approximate_location TINYINT(1) NOT NULL DEFAULT 0,
  payload_json MEDIUMTEXT NOT NULL,
  fetched_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  is_stale TINYINT(1) NOT NULL DEFAULT 0,
  last_error VARCHAR(255) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_farm_weather_cache_farm (farm_id),
  KEY idx_farm_weather_cache_user_exp (user_id, expires_at),
  CONSTRAINT fk_farm_weather_cache_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE CASCADE,
  CONSTRAINT fk_farm_weather_cache_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 2. farm_calendar_events
--    FullCalendar-backed smart agricultural events with recurrence series,
--    detached single-occurrence exceptions (recurrence_parent_id +
--    recurrence_exception_date), reminder offsets, and offline idempotency
--    (client_mutation_id UUID).
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS farm_calendar_events (
  id BIGINT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  farm_id INT NOT NULL,
  crop_id INT DEFAULT NULL,
  legacy_activity_id BIGINT DEFAULT NULL,
  title VARCHAR(180) NOT NULL,
  description VARCHAR(1000) DEFAULT NULL,
  category ENUM('planting','irrigation','fertilizing','spraying','harvesting','scouting','personal_reminder') NOT NULL DEFAULT 'personal_reminder',
  start_at DATETIME NOT NULL,
  end_at DATETIME DEFAULT NULL,
  all_day TINYINT(1) NOT NULL DEFAULT 1,
  recurrence_type ENUM('none','daily','weekly','biweekly','monthly','custom') NOT NULL DEFAULT 'none',
  recurrence_rule VARCHAR(255) DEFAULT NULL,
  recurrence_until DATE DEFAULT NULL,
  recurrence_parent_id BIGINT DEFAULT NULL,
  recurrence_exception_date DATE DEFAULT NULL,
  is_cancelled_occurrence TINYINT(1) NOT NULL DEFAULT 0,
  priority ENUM('low','medium','high','critical') NOT NULL DEFAULT 'medium',
  reminder_offset_minutes INT DEFAULT NULL,
  status ENUM('planned','in_progress','completed','skipped','overdue') NOT NULL DEFAULT 'planned',
  notes VARCHAR(1500) DEFAULT NULL,
  completed_at DATETIME DEFAULT NULL,
  client_mutation_id VARCHAR(64) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_fce_user_mutation (user_id, client_mutation_id),
  UNIQUE KEY uq_fce_legacy_activity (legacy_activity_id),
  KEY idx_fce_user_start (user_id, start_at),
  KEY idx_fce_farm_start (farm_id, start_at),
  KEY idx_fce_farm_status (farm_id, status),
  KEY idx_fce_parent_exdate (recurrence_parent_id, recurrence_exception_date),
  CONSTRAINT fk_fce_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_fce_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE CASCADE,
  CONSTRAINT fk_fce_crop FOREIGN KEY (crop_id) REFERENCES farm_crops(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 3. farm_event_reminders
--    Scheduled reminders per calendar event, processed idempotently by
--    scripts/process_reminders.php across in_app, email, sms, and web_push.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS farm_event_reminders (
  id BIGINT NOT NULL AUTO_INCREMENT,
  event_id BIGINT NOT NULL,
  user_id INT NOT NULL,
  farm_id INT NOT NULL,
  remind_at DATETIME NOT NULL,
  offset_minutes INT NOT NULL DEFAULT 60,
  channel ENUM('in_app','email','sms','web_push') NOT NULL DEFAULT 'in_app',
  status ENUM('pending','sent','skipped','cancelled','failed') NOT NULL DEFAULT 'pending',
  dedupe_key VARCHAR(160) NOT NULL,
  sent_at DATETIME DEFAULT NULL,
  error_note VARCHAR(255) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_fer_dedupe (dedupe_key),
  KEY idx_fer_due (status, remind_at),
  KEY idx_fer_event (event_id),
  KEY idx_fer_user (user_id, status),
  CONSTRAINT fk_fer_event FOREIGN KEY (event_id) REFERENCES farm_calendar_events(id) ON DELETE CASCADE,
  CONSTRAINT fk_fer_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_fer_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 4. farm_activity_recommendations
--    Actionable weather-to-task advisories comparing Open-Meteo thresholds
--    against scheduled farm_calendar_events (Spray wind/rain, Fertilizer leach,
--    Irrigation skip, Heat/ET0 spike, Cold/Frost alert).
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS farm_activity_recommendations (
  id BIGINT NOT NULL AUTO_INCREMENT,
  farm_id INT NOT NULL,
  user_id INT NOT NULL,
  crop_id INT DEFAULT NULL,
  event_id BIGINT DEFAULT NULL,
  rule_code VARCHAR(80) NOT NULL,
  severity ENUM('low','medium','high','critical') NOT NULL DEFAULT 'medium',
  title VARCHAR(200) NOT NULL,
  advisory_text VARCHAR(800) NOT NULL,
  recommended_action VARCHAR(160) DEFAULT NULL,
  metric_summary VARCHAR(160) DEFAULT NULL,
  suggested_date DATE DEFAULT NULL,
  status ENUM('active','rescheduled','dismissed','expired') NOT NULL DEFAULT 'active',
  dedupe_key VARCHAR(160) NOT NULL,
  forecast_fetched_at DATETIME DEFAULT NULL,
  expires_at DATETIME DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_far_dedupe (dedupe_key),
  KEY idx_far_farm_status (farm_id, status),
  KEY idx_far_user_status (user_id, status),
  CONSTRAINT fk_far_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE CASCADE,
  CONSTRAINT fk_far_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 5. Reconcile trial columns on user_subscriptions (existing billing engine)
--    Preserves existing user_subscriptions columns; adds only if absent.
-- -----------------------------------------------------------------------------
SET @has_sub_table := (
  SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_subscriptions'
);

SET @has_used_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_subscriptions' AND COLUMN_NAME = 'has_used_trial'
);
SET @sql_used := IF(
  @has_sub_table > 0 AND @has_used_col = 0,
  'ALTER TABLE user_subscriptions ADD COLUMN has_used_trial TINYINT(1) NOT NULL DEFAULT 0',
  'SELECT 1'
);
PREPARE vayuma_trial_stmt1 FROM @sql_used;
EXECUTE vayuma_trial_stmt1;
DEALLOCATE PREPARE vayuma_trial_stmt1;

SET @has_started_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_subscriptions' AND COLUMN_NAME = 'trial_started_at'
);
SET @sql_started := IF(
  @has_sub_table > 0 AND @has_started_col = 0,
  'ALTER TABLE user_subscriptions ADD COLUMN trial_started_at DATETIME NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE vayuma_trial_stmt2 FROM @sql_started;
EXECUTE vayuma_trial_stmt2;
DEALLOCATE PREPARE vayuma_trial_stmt2;

SET @has_ends_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_subscriptions' AND COLUMN_NAME = 'trial_ends_at'
);
SET @sql_ends := IF(
  @has_sub_table > 0 AND @has_ends_col = 0,
  'ALTER TABLE user_subscriptions ADD COLUMN trial_ends_at DATETIME NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE vayuma_trial_stmt3 FROM @sql_ends;
EXECUTE vayuma_trial_stmt3;
DEALLOCATE PREPARE vayuma_trial_stmt3;

-- ==========================================================================
-- 6. Soil test records (soil intelligence + TRIX chat context)
-- Copied from database/migrations/identity_and_onboarding.sql. Idempotent.
-- ==========================================================================

CREATE TABLE IF NOT EXISTS soil_test_records (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    sample_date DATE NOT NULL,
    location VARCHAR(160) NOT NULL,
    depth_cm DECIMAL(6,2) NOT NULL,
    laboratory VARCHAR(160) NOT NULL,
    method VARCHAR(255) NOT NULL,
    results_json TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_soil_records_user_date (user_id, sample_date),
    CONSTRAINT fk_soil_record_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

-- ==========================================================================
-- 7. Free-plan trial extended to 61 days (claim-accounts rework)
-- Session migration from the claim-accounts work. Idempotent.
-- ==========================================================================

-- =============================================================================
-- VAYUMA · Free plan extended to 61 free days                      2026-12
-- -----------------------------------------------------------------------------
-- The approved free plan for every new account on a paid category is now 61
-- free days (about two months), once per account — up from 30 days. This
-- migration moves the platform to the new standard and increases the counting
-- days of accounts that already claimed their free plan and can still sign in.
--
--   1. subscription_plans.trial_days becomes 61 for paid plans.
--   2. Every claimed free plan (has_used_trial=1) counts 61 days from the
--      moment it was claimed: trial_ends_at moves FORWARD to
--      trial_started_at + 61 days. It never moves backwards, so nobody loses
--      days. Deactivated accounts (password hash locked by Staff Access, i.e.
--      no sign-in option) are not extended.
--   3. A membership that expired only because the old, shorter trial ended is
--      returned to 'trialing' while its extended 61-day period is still
--      running, so already-claimed accounts get their increased days.
--
-- Safe to re-run: every statement is idempotent and only ever extends dates.
-- Requires subscription_trial_paybill.sql (has_used_trial, trial_started_at,
-- trial_ends_at) and subscription_commercial_core.sql (trial_days).
--
-- How to apply:
--   A) TiDB Cloud SQL Editor: select vayuma_db, paste & run this file.
--   B) Repo CLI: php run_migration.php vayuma/database/migrations/2026_12_trial_61_days.sql
--
-- The application performs the same reconciliation in the billing engine
-- (lib/subscription_commercial.php → vayuma_trial_length_reconcile), lazily per
-- member and from the lifecycle tick, so this migration is an accelerator —
-- running it is strongly recommended but a missed run self-heals.
-- =============================================================================

-- 1) Plans carry the new fixed standard (61 free days for paid plans).
UPDATE subscription_plans
   SET trial_days = 61
 WHERE plan_type = 'paid'
   AND (trial_days IS NULL OR trial_days < 61);

-- 2) Already-claimed free plans count 61 days from claim for accounts that can
--    still sign in. Forward-only: rows already past 61 days are untouched.
UPDATE user_subscriptions s
  JOIN users u ON u.id = s.user_id
   SET s.trial_ends_at = DATE_ADD(s.trial_started_at, INTERVAL 61 DAY),
       s.updated_at = NOW()
 WHERE s.has_used_trial = 1
   AND s.trial_started_at IS NOT NULL
   AND (s.trial_ends_at IS NULL OR s.trial_ends_at < DATE_ADD(s.trial_started_at, INTERVAL 61 DAY))
   AND u.password NOT LIKE '!vayuma-disabled:%';

-- 3) Claimed free plans whose extended 61-day period is still running are back
--    on trial. Only memberships that expired with no paid period (i.e. the old
--    trial end) are revived; expired paid periods and suspensions stay as-is.
UPDATE user_subscriptions s
  JOIN users u ON u.id = s.user_id
   SET s.status = 'trialing',
       s.updated_at = NOW()
 WHERE s.has_used_trial = 1
   AND s.status = 'expired'
   AND (s.expires_at IS NULL OR s.expires_at = '')
   AND s.trial_ends_at > UTC_TIMESTAMP()
   AND u.password NOT LIKE '!vayuma-disabled:%';

-- Verify (optional):
--   SELECT COUNT(*) FROM subscription_plans WHERE plan_type='paid' AND trial_days=61;
--   SELECT COUNT(*) FROM user_subscriptions
--    WHERE has_used_trial=1 AND trial_started_at IS NOT NULL
--      AND trial_ends_at = DATE_ADD(trial_started_at, INTERVAL 61 DAY);

-- ==========================================================================
-- 8. Staff Access onboarding locations + audit trail + ward weather
-- administrative_units lat/lon, onboarding_records sub-county/ward/GPS columns, onboarding_record_events audit trail. Guarded ALTERs — safe to re-run.
-- ==========================================================================

-- VAYUMA: staff-onboarding locations + ward-level weather coordinates.
-- 1) administrative_units gains centroid coordinates so ward-level selections
--    resolve to real coordinates for Open-Meteo forecasts.
-- 2) onboarding_records gains the structured Kenyan location (county ->
--    sub-county -> ward) captured by staff, plus optional GPS, so the same
--    location flows into farmer dashboards and weather.
-- 3) onboarding_record_events records who changed what on a record.
-- Idempotent: guarded ALTERs, re-running changes nothing.

SET NAMES utf8mb4;

-- 1. Centroid coordinates on the official catalogue ---------------------------

SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'administrative_units' AND COLUMN_NAME = 'latitude');
SET @s := IF(@i = 0, 'ALTER TABLE administrative_units ADD COLUMN latitude DECIMAL(10,7) NULL', 'SELECT "latitude exists"');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'administrative_units' AND COLUMN_NAME = 'longitude');
SET @s := IF(@i = 0, 'ALTER TABLE administrative_units ADD COLUMN longitude DECIMAL(10,7) NULL', 'SELECT "longitude exists"');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 2. Structured location on staff onboarding records -------------------------

SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'onboarding_records' AND COLUMN_NAME = 'sub_county');
SET @s := IF(@i = 0, 'ALTER TABLE onboarding_records ADD COLUMN sub_county VARCHAR(120) NULL, ADD COLUMN ward VARCHAR(120) NULL, ADD COLUMN county_unit_id INT NULL, ADD COLUMN sub_county_unit_id INT NULL, ADD COLUMN ward_unit_id INT NULL, ADD COLUMN latitude DECIMAL(10,7) NULL, ADD COLUMN longitude DECIMAL(10,7) NULL, ADD COLUMN location_source VARCHAR(20) NULL, ADD COLUMN updated_at TIMESTAMP NULL, ADD COLUMN updated_by_user_id INT NULL', 'SELECT "onboarding location columns exist"');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 3. Accountability: every staff edit of a record is logged ------------------

CREATE TABLE IF NOT EXISTS onboarding_record_events (
  id INT NOT NULL AUTO_INCREMENT,
  record_id INT NOT NULL,
  actor_user_id INT NULL,
  action VARCHAR(40) NOT NULL,
  detail TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_onboarding_record_events_record (record_id),
  KEY idx_onboarding_record_events_actor (actor_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==========================================================================
-- 9. KALRO soil & day-to-day practice knowledge (VAYUMA TRIX)
-- 14 curated knowledge records with provenance. INSERT IGNORE — admin edits preserved.
-- ==========================================================================

-- ============================================================================
-- VAYUMA — KALRO-aligned soil intelligence & day-to-day practice knowledge.
--
-- Extends the agro_knowledge_records seed set with cross-crop records that
-- apply to ALL Kenyan cultivations: soil management, daily farm practices,
-- livestock routine, and smallholder climate-smart agriculture.
--
-- Ingestion policy (docs/ai_knowledge_ingestion_governance.md): every row is a
-- curated summary written for VAYUMA — not copied source text — carrying an
-- explicit source institution, document pointer, URL and verification status.
-- KALRO = Kenya Agricultural and Livestock Research Organization (kalro.org,
-- keep.kalro.org institutional repository, navcdp.kalro.org). Admins edit
-- these via admin_agro_knowledge.php; edits create revisions and INSERT IGNORE
-- never overwrites them. Idempotent: safe to re-run.
-- ============================================================================

INSERT IGNORE INTO agro_knowledge_records
  (slug, title, category, crop_name, crop_category, growth_stage, agroecological_context,
   content, recommendation, prerequisites, warnings, source_institution, source_document,
   source_url, source_date, verification_status, version)
VALUES

-- ---------------------------------------------------------------- soil (4) --
('soil-testing-ph', 'Soil testing and pH management (Kenya)', 'soil', NULL, NULL, NULL, 'Kenya highland and lowland farms',
 'Soil testing is the starting point of soil intelligence: a soil sample sent to an accredited laboratory (or county/NARL office) reveals pH and available nutrients that no calendar can guess. In Kenya many highland soils are acidic (pH below 5.5), which locks up phosphorus and aluminium toxicity even when fertiliser is applied. Lime (dolomite or agricultural lime) corrects acidity gradually; corrective rates depend on the buffer pH of the soil, so apply only from test results. Re-test every 2-3 seasons.',
 'Take a composite soil sample (10-15 sub-samples across the field, 0-20 cm depth) before the season, and let the pH result decide whether lime is needed before any fertiliser plan.',
 'A clean spade, clean bucket and a labelled sample; contact your county extension office or an accredited lab for sampling and interpretation support.',
 'Do not apply lime or fertiliser rates copied from another farm; rates depend on your soil test, crop and local guidance.',
 'KALRO-cited Kenyan soil fertility extension guidance', 'KALRO soil fertility and fertiliser use extension guidance',
 'https://www.kalro.org/', NULL, 'reviewed_extension', 1),

('soil-organic-matter', 'Building soil organic matter with manure and compost', 'soil', NULL, NULL, NULL, 'All Kenyan agro-ecological zones',
 'Soil organic matter is the foundation of soil health: it improves water holding, nutrient supply, and root growth, especially on sandy or degraded soils. Well-decomposed farmyard manure and compost are the cheapest sources for most smallholders. Apply manure during land preparation or as a top-dress mulch placement, and always let it decompose first — fresh manure can burn seedlings and introduce weed seeds. Green manure crops (e.g., desmodium, lablab, mucuna) and retaining crop residues build organic matter while fixing or recycling nitrogen.',
 'Plan one organic-matter input per season (compost, well-decomposed manure, or a green manure/rotation crop) and keep soil covered with residue mulch between seasons.',
 'A compost pit or manure store sited away from the water source; basic hygiene (gloves) when handling manure.',
 'Never apply fresh poultry manure directly to seedlings; it is strong and can scorch roots. Keep manure away from wells and streams.',
 'KALRO-cited Kenyan extension guidance', 'KALRO/FAO integrated soil fertility management guidance',
 'https://www.kalro.org/', NULL, 'reviewed_extension', 1),

('conservation-agriculture', 'Conservation agriculture: minimum tillage, mulch, rotation', 'soil', NULL, NULL, NULL, 'Medium to semi-arid Kenya',
 'Conservation agriculture (CA), promoted in Kenya through KALRO and partner programmes, rests on three linked practices: minimum soil disturbance (rip or plant into previous stubble instead of repeated ploughing), permanent organic soil cover (residue mulch or cover crops), and crop rotation with legumes. On smallholder farms CA reduces erosion and runoff, builds organic matter, and buffers crops in dry spells because mulched soil loses far less moisture. Benefits build over several seasons rather than one.',
 'Start with one plot: plant into rip-lines, leave 30%+ residue cover, and rotate cereals with a legume each season.',
 'A ripping tool or planting hoe; agreement with livestock owners if crop residues are normally grazed (plan an alternative fodder source).',
 'Minimum tillage with poor weed control in the first season can raise weed pressure; plan a weeding round soon.',
 'KALRO', 'KALRO conservation agriculture extension guidance (KALRO-CA programme)',
 'https://www.kalro.org/', NULL, 'reviewed_extension', 1),

('soil-water-conservation', 'Water harvesting and erosion control for smallholders', 'soil', NULL, NULL, NULL, 'Sloping and semi-arid farms',
 'On sloping or semi-arid land, water that runs off is both lost moisture and lost soil. Simple structures — contour bunds and fanya-juu terraces, tied ridges, mulch cover, and small water-harvesting pans — slow runoff so water soaks in and soil stays put. Fanya-juu (throw soil uphill to form a terrace riser) is widely used in Kenyan highlands; tied ridging helps in dryland maize. Zai pits and planting basins concentrate scarce rain at the root zone in very dry areas.',
 'Match the structure to the slope: contours and fanya-juu on slopes, tied ridges on flat dryland fields, mulch everywhere; maintain structures before each rainy season.',
 'Labour for bund/terrace maintenance; basic training from extension on contour alignment.',
 'Poorly aligned terraces can concentrate water and cause gullies; never divert large flows onto a neighbour''s shamba.',
 'KALRO-cited Kenyan extension guidance', 'KALRO soil and water conservation guidance',
 'https://www.kalro.org/', NULL, 'reviewed_extension', 1),

-- ------------------------------------------------------ day-to-day (6) --
('daily-field-routine', 'The daily farm walk: a scouting routine for every crop', 'practice', NULL, NULL, NULL, 'All Kenyan cultivations',
 'A short daily walk through the shamba is the cheapest intelligence tool in farming. Walk at the same time each morning and look, in order: crop colour and height changes, leaf damage or spots (check undersides), pests and beneficial insects, soil moisture at finger depth, weed flushes, and fence/water-point condition. Morning is best because night-active pests and fresh damage are visible, and sprays (if any) dry safely. Small problems found early are cheap; the same problems found a week later are expensive.',
 'Give every plot 5-10 minutes each morning with a notebook or the VAYUMA daily plan; record anything unusual and check it again the next day.',
 'A notebook or the VAYUMA daily plan; knowing each plot''s normal appearance so changes stand out.',
 'Do not wait for visible damage across the whole field before acting; by then yield is already lost.',
 'KALRO-cited Kenyan extension guidance', 'KALRO integrated pest management extension guidance',
 'https://www.kalro.org/', NULL, 'reviewed_extension', 1),

('weed-management-timing', 'Weed management timing (all crops)', 'practice', NULL, NULL, NULL, 'All Kenyan cultivations',
 'Weeds compete hardest while crops are young: the first 3-6 weeks decide most of the yield loss from weeds. Plan at least one clean weeding round in that window (hand-hoe, ox-plough, or herbicide label-cleared for the crop), and a second before canopy closure. Weeding, while soil is moist, pulls roots out completely; weeding dry soil leaves regrowth. Keep field edges and bunds clean — they seed the whole plot.',
 'Schedule the first weeding within 2-3 weeks of emergence and a second before the crop closes; weed edges with the field.',
 'Labour or equipment planned in advance for the critical window; a sharp hoe or cleared herbicide with its label.',
 'Never spray herbicide in wind or without a shield near young crops; follow the product label exactly.',
 'KALRO-cited Kenyan extension guidance', 'Kenyan weed management extension guidance',
 'https://www.kalro.org/', NULL, 'reviewed_extension', 1),

('spray-discipline', 'Spray discipline: windows, calibration, buffers, re-entry', 'practice', NULL, NULL, NULL, 'All Kenyan cultivations',
 'Safe, effective spraying follows routine: spray in the cool early morning or late evening when winds are calm (below about 15 km/h) and bees are less active; never spray before expected rain; calibrate the knapsack (know litres per plot at walking speed); mix only what you need; wear gloves, mask and long sleeves; keep a buffer strip from water points and homesteads; observe the pre-harvest interval on the label before harvest; and lock chemicals away from children and food. Spray records should note date, product, plot, pest and rate.',
 'Before every spray: check the wind, the rain forecast (use the VAYUMA spray weather check), the label rate, and your protective clothing; record the spray afterwards.',
 'A calibrated sprayer, protective clothing, the product label, and the VAYUMA weather check for the spray window.',
 'Pesticide poisoning is a real risk: never eat, drink or smoke while spraying; wash thoroughly afterwards; seek medical help immediately if anyone feels dizzy or nauseous.',
 'KALRO-cited Kenyan extension guidance', 'KALRO/FAO pesticide safety and IPM guidance (extends VAYUMA chemical-safety-general)',
 'https://www.kalro.org/', NULL, 'reviewed_extension', 1),

('irrigation-scheduling', 'Irrigation scheduling from soil moisture and forecast', 'practice', NULL, NULL, NULL, 'Irrigated and kitchen-garden plots',
 'Irrigation intelligence is simple to practise: water when the root zone needs it, not on a fixed calendar. Push a finger or stick 5-10 cm into the soil near the root zone: if it is still moist, skip the round; if dry, water slowly and deeply so moisture reaches the roots. Check the forecast first — skip a round when meaningful rain is expected, and irrigate early morning or late evening to cut evaporation. Mulched beds need far less water.',
 'Base each irrigation round on a soil-moisture feel test plus the VAYUMA rain forecast; prefer deep, less-frequent watering over light daily sprinkles.',
 'A water source, watering can or hose with a gentle flow, and mulch for beds.',
 'Waterlogging invites root disease; never leave plants standing in stagnant water.',
 'VAYUMA (KALRO-aligned practice)', 'VAYUMA irrigation practice guidance',
 'https://www.kalro.org/', NULL, 'vayuma_authored', 1),

('postharvest-hygiene', 'Postharvest hygiene and handling (all produce)', 'practice', NULL, NULL, NULL, 'All Kenyan cultivations',
 'Much of a season''s income is lost. Universal rules: harvest into clean, dry containers (never onto bare soil), handle produce gently to avoid bruises that rot, sort out damaged items immediately, dry grains and pulses thoroughly before storage (maize to about 13% moisture), and store on pallets or shelves against a dry, ventilated wall — not on the floor. Keep stores clean, inspect them weekly, and rotate old stock out first. For fresh produce, harvest in the cool morning and market the same day where possible.',
 'Adopt a clean-container rule and a drying-to-target step for every harvest; inspect stores weekly.',
 'Dry storage space, clean crates or sacks, and a moisture checker or proven drying practice for grain.',
 'Damp grain stored even for a few days can develop aflatoxin, which is a serious health hazard and may be rejected at market.',
 'KALRO-cited Kenyan extension guidance', 'KALRO postharvest and aflatoxin management guidance',
 'https://www.kalro.org/', NULL, 'reviewed_extension', 1),

('farm-records-review', 'Farm records and the season review routine', 'practice', NULL, NULL, NULL, 'All Kenyan cultivations',
 'Record-keeping is farm intelligence that compounds: note each operation (date, plot, activity, input, cost), each sale (buyer, quantity, price), and each rainfall or irrigation event. At the end of every season, review three questions with the records: which plot gave the best margin, which input or timing made the difference, and what will I change next season. Simple notebooks work; VAYUMA keeps expenses, sales and activities for you.',
 'Update your records weekly (activities, inputs, sales) and hold one season-review hour harvest.',
 'A notebook or VAYUMA account; ten honest minutes a week.',
 'Estimating from memory at season end consistently misleads; record at the moment it happens.',
 'VAYUMA', 'VAYUMA farm management guidance',
 'crop_calendar.php', NULL, 'vayuma_authored', 1),

-- ------------------------------------------------------- livestock (2) --
('dairy-feeding-water', 'Dairy feeding and water routine (Kenya)', 'livestock', NULL, 'livestock', NULL, 'Kenya dairy smallholders',
 'Milk is made at the feeding trough: a dairy cow needs a balanced ration (roughly 60-70% forage such as Napier, Boma Rhodes or silage, with concentrate for high yielders), clean water freely available (a milking cow drinks 40-80 litres a day, more in hot weather), and mineral supplementation where local deficiencies are known. Feed at consistent times, offer forage in a clean rack or trough (not the ground), and adjust concentrate to milk yield per the advice of your extension or cooperative. Record daily milk yield — it is the quickest signal that feeding or health has changed.',
 'Keep feeding and milking times consistent, provide water at all times, and track daily milk yield alongside feed changes.',
 'Reliable forage production or supply, clean water, and a feeding record.',
 'Sudden feed changes upset the rumen and drop milk yield; change rations gradually. Never feed mouldy forage — it can abort cows.',
 'KALRO-cited Kenyan livestock extension guidance', 'KALRO livestock (dairy) extension guidance',
 'https://www.kalro.org/', NULL, 'reviewed_extension', 1),

('poultry-biosecurity', 'Poultry biosecurity daily routine (Kenya)', 'livestock', NULL, 'livestock', NULL, 'Kenya poultry keepers',
 'Poultry flocks are protected by daily routine, not by medicine outbreak: keep houses clean and dry with litter changed regularly, control visitors and footbaths at the house entrance, isolate any sick or new bird for at least two weeks before joining the flock, vaccinate against Newcastle disease on schedule (the vaccine is cheap and widely available in Kenya), provide clean water and feed off the ground, and dispose of dead birds by deep burial — never in the open. Wash hands and change clothes/shoes other flocks or markets.',
 'Run the daily check (feed, water, droppings, bird behaviour), isolate new or sick birds immediately, and keep the vaccination schedule current.',
 'A separate isolation pen, foot dip or dedicated shoes for the house, and a vaccination calendar.',
 'Newcastle disease can kill a whole flock within days; vaccinate before the risky seasons and never sell or move sick birds.',
 'KALRO-cited Kenyan livestock extension guidance', 'KALRO livestock (poultry) extension guidance',
 'https://www.kalro.org/', NULL, 'reviewed_extension', 1),

-- ------------------------------------------------- agriculture life (3) --
('kitchen-garden-year-round', 'The year-round kitchen garden', 'practice', NULL, NULL, NULL, 'Homestead kitchen gardens',
 'A small kitchen garden stabilises family nutrition and cash flow across the year. Rotate beds of sukuma wiki (collard greens), spinach, traditional leafy vegetables, tomato, onion and carrot; interplant quick crops (radish, amaranth) between slower ones; compost kitchen waste into the beds; water consistently and mulch heavily; and sow small rounds every 2-3 weeks rather than one big planting so harvests never stop. Indigenous vegetables (managu, terere, saga) are nutritious, drought-tolerant and fetch good prices in many markets.',
 'Split the garden into beds, sow a small round every few weeks, mulch, and feed the beds with compost rather than buying fertiliser for greens.',
 'A fenced plot near the kitchen water source; seed of mixed vegetables; compost space.',
 'Keep manure and compost handling hygienic; wash vegetables with clean water before eating, especially where the garden is near livestock.',
 'KALRO-cited Kenyan horticulture extension guidance', 'KALRO horticulture (vegetables) extension guidance',
 'https://www.kalro.org/', NULL, 'reviewed_extension', 1),

('climate-smart-smallholder', 'Climate-smart practice set for Kenyan smallholders', 'general', NULL, NULL, NULL, 'All Kenyan agro-ecological zones',
 'Climate-smart farming for Kenyan smallholders is a stack of low-cost practices that work together: early-maturing and drought-tolerant varieties matched to the area, planting on time with the first reliable rains, soil cover and conservation agriculture to hold moisture, water harvesting on slopes and drylands, diversified enterprises (crops plus a small livestock or poultry component) to spread risk, and using seasonal forecasts as planning input rather than certainty. KALRO research stations and county extension offices advise on varieties and practices suited to each zone.',
 'Choose varieties for your zone and season length, plant with the first reliable rains, keep soil covered, and use the VAYUMA forecast and advisories as planning inputs each week.',
 'Access to certified seed of zone-suiting varieties; contact with your county extension office or nearest KALRO centre.',
 'Seasonal forecasts are probabilities, not promises; never commit the whole season on one forecast.',
 'KALRO / FAO-cited Kenyan guidance', 'KALRO climate-smart agriculture guidance; FAO Kenya country brief',
 'https://www.kalro.org/', NULL, 'reviewed_extension', 1);


-- ============================================================================
-- 9B. COMMUNITY POST VOTES — Reddit-style up/down votes (community feed fix)
-- Requires: users and farmer_circle_posts (see database/migrations/
-- tidb_farmer_dashboard_weather_community.sql if the community stack is
-- missing). Idempotent: safe to run multiple times.
-- ============================================================================
CREATE TABLE IF NOT EXISTS community_post_votes (
  post_id BIGINT NOT NULL,
  user_id INT NOT NULL,
  value TINYINT NOT NULL DEFAULT 0 COMMENT '-1 down, 0 cleared, 1 up',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (post_id, user_id),
  KEY idx_community_post_votes_user (user_id),
  CONSTRAINT fk_cpvotes_post FOREIGN KEY (post_id) REFERENCES farmer_circle_posts (id) ON DELETE CASCADE,
  CONSTRAINT fk_cpvotes_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 10. VERIFICATION — each SELECT should return rows:
-- ============================================================================
SELECT TABLE_NAME FROM information_schema.TABLES
 WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN
   ('otp_codes','administrative_units','agro_knowledge_records','agro_weather_rules',
    'community_post_votes',
    'farm_notifications','farm_calendar_events','farm_event_reminders','soil_test_records',
    'onboarding_record_events') ORDER BY TABLE_NAME;
SELECT COLUMN_NAME FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications'
   AND COLUMN_NAME IN ('priority','expires_at','action_url');
SELECT COUNT(*) AS kalro_knowledge_rows FROM agro_knowledge_records
 WHERE source_institution LIKE '%KALRO%';
SELECT COUNT(*) AS onboarding_event_rows FROM onboarding_record_events;

-- ############################################################################
-- # PART B — OPTIONAL: KENYAN ADMINISTRATIVE UNITS CATALOGUE
-- # (run only if SELECT COUNT(*) FROM administrative_units returns 0)
-- ############################################################################

-- ============================================================================
-- VAYUMA — companion seed: Kenyan administrative units (47 counties,
-- 290 constituencies/sub-counties, ~1,450 wards). Run ONLY if your
-- administrative_units table is EMPTY, after TIDB_SYNC_2026-12-10.sql.
-- Every row is guarded (WHERE NOT EXISTS) — safe to re-run.
-- Source file: database/migrations/2026_12_kenya_admin_units.sql
-- ============================================================================

-- VAYUMA: official Kenyan location catalogue (IEBC 2012 electoral units).
-- 47 counties, 290 constituencies (stored as unit_type sub_county) and
-- 1,450 county assembly wards, nested county -> constituency -> ward.
-- GENERATED by database/tools/build_kenya_admin_units.py.
-- Requires database/migrations/phase1_location_foundation.sql (the table).
-- Idempotent: re-running inserts nothing new. Counties are matched by
-- normalized_name, children by the UNIQUE key
-- (parent_id, unit_type, normalized_name). Existing rows and ids are never
-- changed, so saved farm locations keep their links.
-- The app also self-seeds the same data on first use (lib/admin_units_seed.php),
-- so this file is for installs that prefer to load it up front.

SET NAMES utf8mb4;

-- Counties (only if missing).
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Mombasa','mombasa','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='mombasa');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Kwale','kwale','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='kwale');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Kilifi','kilifi','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='kilifi');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Tana River','tana river','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='tana river');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Lamu','lamu','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='lamu');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Taita-Taveta','taita-taveta','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='taita-taveta');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Garissa','garissa','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='garissa');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Wajir','wajir','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='wajir');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Mandera','mandera','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='mandera');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Marsabit','marsabit','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='marsabit');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Isiolo','isiolo','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='isiolo');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Meru','meru','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='meru');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Tharaka-Nithi','tharaka-nithi','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='tharaka-nithi');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Embu','embu','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='embu');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Kitui','kitui','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='kitui');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Machakos','machakos','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='machakos');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Makueni','makueni','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='makueni');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Nyandarua','nyandarua','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='nyandarua');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Nyeri','nyeri','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='nyeri');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Kirinyaga','kirinyaga','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='kirinyaga');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Muranga','muranga','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='muranga');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Kiambu','kiambu','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='kiambu');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Turkana','turkana','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='turkana');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','West Pokot','west pokot','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='west pokot');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Samburu','samburu','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='samburu');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Trans Nzoia','trans nzoia','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='trans nzoia');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Uasin Gishu','uasin gishu','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='uasin gishu');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Elgeyo-Marakwet','elgeyo-marakwet','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='elgeyo-marakwet');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Nandi','nandi','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='nandi');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Baringo','baringo','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='baringo');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Laikipia','laikipia','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='laikipia');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Nakuru','nakuru','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='nakuru');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Narok','narok','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='narok');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Kajiado','kajiado','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='kajiado');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Kericho','kericho','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='kericho');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Bomet','bomet','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='bomet');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Kakamega','kakamega','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='kakamega');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Vihiga','vihiga','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='vihiga');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Bungoma','bungoma','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='bungoma');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Busia','busia','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='busia');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Siaya','siaya','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='siaya');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Kisumu','kisumu','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='kisumu');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Homa Bay','homa bay','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='homa bay');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Migori','migori','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='migori');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Kisii','kisii','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='kisii');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Nyamira','nyamira','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='nyamira');
INSERT INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT NULL,'county','Nairobi','nairobi','IEBC 2012 electoral units' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county' AND normalized_name='nairobi');

-- Constituencies, one statement per county.
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Changamwe' AS nm, 'changamwe' AS nn UNION ALL SELECT 'Jomvu' AS nm, 'jomvu' AS nn UNION ALL SELECT 'Kisauni' AS nm, 'kisauni' AS nn UNION ALL SELECT 'Nyali' AS nm, 'nyali' AS nn UNION ALL SELECT 'Likoni' AS nm, 'likoni' AS nn UNION ALL SELECT 'Mvita' AS nm, 'mvita' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='mombasa';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Msambweni' AS nm, 'msambweni' AS nn UNION ALL SELECT 'Lungalunga' AS nm, 'lungalunga' AS nn UNION ALL SELECT 'Matuga' AS nm, 'matuga' AS nn UNION ALL SELECT 'Kinango' AS nm, 'kinango' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kwale';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Kilifi North' AS nm, 'kilifi north' AS nn UNION ALL SELECT 'Kilifi South' AS nm, 'kilifi south' AS nn UNION ALL SELECT 'Kaloleni' AS nm, 'kaloleni' AS nn UNION ALL SELECT 'Rabai' AS nm, 'rabai' AS nn UNION ALL SELECT 'Ganze' AS nm, 'ganze' AS nn UNION ALL SELECT 'Malindi' AS nm, 'malindi' AS nn UNION ALL SELECT 'Magarini' AS nm, 'magarini' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kilifi';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Garsen' AS nm, 'garsen' AS nn UNION ALL SELECT 'Galole' AS nm, 'galole' AS nn UNION ALL SELECT 'Bura' AS nm, 'bura' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='tana river';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Lamu East' AS nm, 'lamu east' AS nn UNION ALL SELECT 'Lamu West' AS nm, 'lamu west' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='lamu';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Taveta' AS nm, 'taveta' AS nn UNION ALL SELECT 'Wundanyi' AS nm, 'wundanyi' AS nn UNION ALL SELECT 'Mwatate' AS nm, 'mwatate' AS nn UNION ALL SELECT 'Voi' AS nm, 'voi' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='taita-taveta';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Garissa Township' AS nm, 'garissa township' AS nn UNION ALL SELECT 'Balambala' AS nm, 'balambala' AS nn UNION ALL SELECT 'Lagdera' AS nm, 'lagdera' AS nn UNION ALL SELECT 'Dadaab' AS nm, 'dadaab' AS nn UNION ALL SELECT 'Fafi' AS nm, 'fafi' AS nn UNION ALL SELECT 'Ijara' AS nm, 'ijara' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='garissa';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Wajir North' AS nm, 'wajir north' AS nn UNION ALL SELECT 'Wajir East' AS nm, 'wajir east' AS nn UNION ALL SELECT 'Tarbaj' AS nm, 'tarbaj' AS nn UNION ALL SELECT 'Wajir West' AS nm, 'wajir west' AS nn UNION ALL SELECT 'Eldas' AS nm, 'eldas' AS nn UNION ALL SELECT 'Wajir South' AS nm, 'wajir south' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='wajir';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Mandera West' AS nm, 'mandera west' AS nn UNION ALL SELECT 'Banissa' AS nm, 'banissa' AS nn UNION ALL SELECT 'Mandera North' AS nm, 'mandera north' AS nn UNION ALL SELECT 'Mandera South' AS nm, 'mandera south' AS nn UNION ALL SELECT 'Mandera East' AS nm, 'mandera east' AS nn UNION ALL SELECT 'Lafey' AS nm, 'lafey' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='mandera';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Moyale' AS nm, 'moyale' AS nn UNION ALL SELECT 'North Horr' AS nm, 'north horr' AS nn UNION ALL SELECT 'Saku' AS nm, 'saku' AS nn UNION ALL SELECT 'Laisamis' AS nm, 'laisamis' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='marsabit';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Isiolo North' AS nm, 'isiolo north' AS nn UNION ALL SELECT 'Isiolo South' AS nm, 'isiolo south' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='isiolo';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Igembe South' AS nm, 'igembe south' AS nn UNION ALL SELECT 'Igembe Central' AS nm, 'igembe central' AS nn UNION ALL SELECT 'Igembe North' AS nm, 'igembe north' AS nn UNION ALL SELECT 'Tigania West' AS nm, 'tigania west' AS nn UNION ALL SELECT 'Tigania East' AS nm, 'tigania east' AS nn UNION ALL SELECT 'North Imenti' AS nm, 'north imenti' AS nn UNION ALL SELECT 'Buuri' AS nm, 'buuri' AS nn UNION ALL SELECT 'Central Imenti' AS nm, 'central imenti' AS nn UNION ALL SELECT 'South Imenti' AS nm, 'south imenti' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='meru';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Maara' AS nm, 'maara' AS nn UNION ALL SELECT 'Chuka/Igambang''ombe' AS nm, 'chuka/igambang''ombe' AS nn UNION ALL SELECT 'Tharaka' AS nm, 'tharaka' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='tharaka-nithi';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Manyatta' AS nm, 'manyatta' AS nn UNION ALL SELECT 'Runyenjes' AS nm, 'runyenjes' AS nn UNION ALL SELECT 'Mbeere South' AS nm, 'mbeere south' AS nn UNION ALL SELECT 'Mbeere North' AS nm, 'mbeere north' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='embu';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Mwingi North' AS nm, 'mwingi north' AS nn UNION ALL SELECT 'Mwingi West' AS nm, 'mwingi west' AS nn UNION ALL SELECT 'Mwingi Central' AS nm, 'mwingi central' AS nn UNION ALL SELECT 'Kitui West' AS nm, 'kitui west' AS nn UNION ALL SELECT 'Kitui Rural' AS nm, 'kitui rural' AS nn UNION ALL SELECT 'Kitui Central' AS nm, 'kitui central' AS nn UNION ALL SELECT 'Kitui East' AS nm, 'kitui east' AS nn UNION ALL SELECT 'Kitui South' AS nm, 'kitui south' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kitui';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Masinga' AS nm, 'masinga' AS nn UNION ALL SELECT 'Yatta' AS nm, 'yatta' AS nn UNION ALL SELECT 'Kangundo' AS nm, 'kangundo' AS nn UNION ALL SELECT 'Matungulu' AS nm, 'matungulu' AS nn UNION ALL SELECT 'Kathiani' AS nm, 'kathiani' AS nn UNION ALL SELECT 'Mavoko' AS nm, 'mavoko' AS nn UNION ALL SELECT 'Machakos Town' AS nm, 'machakos town' AS nn UNION ALL SELECT 'Mwala' AS nm, 'mwala' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='machakos';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Mbooni' AS nm, 'mbooni' AS nn UNION ALL SELECT 'Kilome' AS nm, 'kilome' AS nn UNION ALL SELECT 'Kaiti' AS nm, 'kaiti' AS nn UNION ALL SELECT 'Makueni' AS nm, 'makueni' AS nn UNION ALL SELECT 'Kibwezi West' AS nm, 'kibwezi west' AS nn UNION ALL SELECT 'Kibwezi East' AS nm, 'kibwezi east' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='makueni';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Kinangop' AS nm, 'kinangop' AS nn UNION ALL SELECT 'Kipipiri' AS nm, 'kipipiri' AS nn UNION ALL SELECT 'Ol Kalou' AS nm, 'ol kalou' AS nn UNION ALL SELECT 'Ol Jorok' AS nm, 'ol jorok' AS nn UNION ALL SELECT 'Ndaragwa' AS nm, 'ndaragwa' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nyandarua';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Tetu' AS nm, 'tetu' AS nn UNION ALL SELECT 'Kieni' AS nm, 'kieni' AS nn UNION ALL SELECT 'Mathira' AS nm, 'mathira' AS nn UNION ALL SELECT 'Othaya' AS nm, 'othaya' AS nn UNION ALL SELECT 'Mukurweini' AS nm, 'mukurweini' AS nn UNION ALL SELECT 'Nyeri Town' AS nm, 'nyeri town' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nyeri';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Mwea' AS nm, 'mwea' AS nn UNION ALL SELECT 'Gichugu' AS nm, 'gichugu' AS nn UNION ALL SELECT 'Ndia' AS nm, 'ndia' AS nn UNION ALL SELECT 'Kirinyaga Central' AS nm, 'kirinyaga central' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kirinyaga';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Kangema' AS nm, 'kangema' AS nn UNION ALL SELECT 'Mathioya' AS nm, 'mathioya' AS nn UNION ALL SELECT 'Kiharu' AS nm, 'kiharu' AS nn UNION ALL SELECT 'Kigumo' AS nm, 'kigumo' AS nn UNION ALL SELECT 'Maragwa' AS nm, 'maragwa' AS nn UNION ALL SELECT 'Kandara' AS nm, 'kandara' AS nn UNION ALL SELECT 'Gatanga' AS nm, 'gatanga' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='muranga';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Gatundu South' AS nm, 'gatundu south' AS nn UNION ALL SELECT 'Gatundu North' AS nm, 'gatundu north' AS nn UNION ALL SELECT 'Juja' AS nm, 'juja' AS nn UNION ALL SELECT 'Thika Town' AS nm, 'thika town' AS nn UNION ALL SELECT 'Ruiru' AS nm, 'ruiru' AS nn UNION ALL SELECT 'Githunguri' AS nm, 'githunguri' AS nn UNION ALL SELECT 'Kiambu' AS nm, 'kiambu' AS nn UNION ALL SELECT 'Kiambaa' AS nm, 'kiambaa' AS nn UNION ALL SELECT 'Kabete' AS nm, 'kabete' AS nn UNION ALL SELECT 'Kikuyu' AS nm, 'kikuyu' AS nn UNION ALL SELECT 'Limuru' AS nm, 'limuru' AS nn UNION ALL SELECT 'Lari' AS nm, 'lari' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kiambu';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Turkana North' AS nm, 'turkana north' AS nn UNION ALL SELECT 'Turkana West' AS nm, 'turkana west' AS nn UNION ALL SELECT 'Turkana Central' AS nm, 'turkana central' AS nn UNION ALL SELECT 'Loima' AS nm, 'loima' AS nn UNION ALL SELECT 'Turkana South' AS nm, 'turkana south' AS nn UNION ALL SELECT 'Turkana East' AS nm, 'turkana east' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='turkana';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Kapenguria' AS nm, 'kapenguria' AS nn UNION ALL SELECT 'Sigor' AS nm, 'sigor' AS nn UNION ALL SELECT 'Kacheliba' AS nm, 'kacheliba' AS nn UNION ALL SELECT 'Pokot South' AS nm, 'pokot south' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='west pokot';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Samburu West' AS nm, 'samburu west' AS nn UNION ALL SELECT 'Samburu North' AS nm, 'samburu north' AS nn UNION ALL SELECT 'Samburu East' AS nm, 'samburu east' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='samburu';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Kwanza' AS nm, 'kwanza' AS nn UNION ALL SELECT 'Endebess' AS nm, 'endebess' AS nn UNION ALL SELECT 'Saboti' AS nm, 'saboti' AS nn UNION ALL SELECT 'Kiminini' AS nm, 'kiminini' AS nn UNION ALL SELECT 'Cherangany' AS nm, 'cherangany' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='trans nzoia';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Soy' AS nm, 'soy' AS nn UNION ALL SELECT 'Turbo' AS nm, 'turbo' AS nn UNION ALL SELECT 'Moiben' AS nm, 'moiben' AS nn UNION ALL SELECT 'Ainabkoi' AS nm, 'ainabkoi' AS nn UNION ALL SELECT 'Kapseret' AS nm, 'kapseret' AS nn UNION ALL SELECT 'Kesses' AS nm, 'kesses' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='uasin gishu';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Marakwet East' AS nm, 'marakwet east' AS nn UNION ALL SELECT 'Marakwet West' AS nm, 'marakwet west' AS nn UNION ALL SELECT 'Keiyo North' AS nm, 'keiyo north' AS nn UNION ALL SELECT 'Keiyo South' AS nm, 'keiyo south' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='elgeyo-marakwet';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Tinderet' AS nm, 'tinderet' AS nn UNION ALL SELECT 'Aldai' AS nm, 'aldai' AS nn UNION ALL SELECT 'Nandi Hills' AS nm, 'nandi hills' AS nn UNION ALL SELECT 'Chesumei' AS nm, 'chesumei' AS nn UNION ALL SELECT 'Emgwen' AS nm, 'emgwen' AS nn UNION ALL SELECT 'Mosop' AS nm, 'mosop' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nandi';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Tiaty' AS nm, 'tiaty' AS nn UNION ALL SELECT 'Baringo North' AS nm, 'baringo north' AS nn UNION ALL SELECT 'Baringo Central' AS nm, 'baringo central' AS nn UNION ALL SELECT 'Baringo South' AS nm, 'baringo south' AS nn UNION ALL SELECT 'Mogotio' AS nm, 'mogotio' AS nn UNION ALL SELECT 'Eldama Ravine' AS nm, 'eldama ravine' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='baringo';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Laikipia West' AS nm, 'laikipia west' AS nn UNION ALL SELECT 'Laikipia East' AS nm, 'laikipia east' AS nn UNION ALL SELECT 'Laikipia North' AS nm, 'laikipia north' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='laikipia';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Molo' AS nm, 'molo' AS nn UNION ALL SELECT 'Njoro' AS nm, 'njoro' AS nn UNION ALL SELECT 'Naivasha' AS nm, 'naivasha' AS nn UNION ALL SELECT 'Gilgil' AS nm, 'gilgil' AS nn UNION ALL SELECT 'Kuresoi South' AS nm, 'kuresoi south' AS nn UNION ALL SELECT 'Kuresoi North' AS nm, 'kuresoi north' AS nn UNION ALL SELECT 'Subukia' AS nm, 'subukia' AS nn UNION ALL SELECT 'Rongai' AS nm, 'rongai' AS nn UNION ALL SELECT 'Bahati' AS nm, 'bahati' AS nn UNION ALL SELECT 'Nakuru Town West' AS nm, 'nakuru town west' AS nn UNION ALL SELECT 'Nakuru Town East' AS nm, 'nakuru town east' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nakuru';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Kilgoris' AS nm, 'kilgoris' AS nn UNION ALL SELECT 'Emurua Dikirr' AS nm, 'emurua dikirr' AS nn UNION ALL SELECT 'Narok North' AS nm, 'narok north' AS nn UNION ALL SELECT 'Narok East' AS nm, 'narok east' AS nn UNION ALL SELECT 'Narok South' AS nm, 'narok south' AS nn UNION ALL SELECT 'Narok West' AS nm, 'narok west' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='narok';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Kajiado North' AS nm, 'kajiado north' AS nn UNION ALL SELECT 'Kajiado Central' AS nm, 'kajiado central' AS nn UNION ALL SELECT 'Kajiado East' AS nm, 'kajiado east' AS nn UNION ALL SELECT 'Kajiado West' AS nm, 'kajiado west' AS nn UNION ALL SELECT 'Kajiado South' AS nm, 'kajiado south' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kajiado';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Kipkelion East' AS nm, 'kipkelion east' AS nn UNION ALL SELECT 'Kipkelion West' AS nm, 'kipkelion west' AS nn UNION ALL SELECT 'Ainamoi' AS nm, 'ainamoi' AS nn UNION ALL SELECT 'Bureti' AS nm, 'bureti' AS nn UNION ALL SELECT 'Belgut' AS nm, 'belgut' AS nn UNION ALL SELECT 'Sigowet/Soin' AS nm, 'sigowet/soin' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kericho';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Sotik' AS nm, 'sotik' AS nn UNION ALL SELECT 'Chepalungu' AS nm, 'chepalungu' AS nn UNION ALL SELECT 'Bomet East' AS nm, 'bomet east' AS nn UNION ALL SELECT 'Bomet Central' AS nm, 'bomet central' AS nn UNION ALL SELECT 'Konoin' AS nm, 'konoin' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='bomet';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Lugari' AS nm, 'lugari' AS nn UNION ALL SELECT 'Likuyani' AS nm, 'likuyani' AS nn UNION ALL SELECT 'Malava' AS nm, 'malava' AS nn UNION ALL SELECT 'Lurambi' AS nm, 'lurambi' AS nn UNION ALL SELECT 'Navakholo' AS nm, 'navakholo' AS nn UNION ALL SELECT 'Mumias West' AS nm, 'mumias west' AS nn UNION ALL SELECT 'Mumias East' AS nm, 'mumias east' AS nn UNION ALL SELECT 'Matungu' AS nm, 'matungu' AS nn UNION ALL SELECT 'Butere' AS nm, 'butere' AS nn UNION ALL SELECT 'Khwisero' AS nm, 'khwisero' AS nn UNION ALL SELECT 'Shinyalu' AS nm, 'shinyalu' AS nn UNION ALL SELECT 'Ikolomani' AS nm, 'ikolomani' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kakamega';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Vihiga' AS nm, 'vihiga' AS nn UNION ALL SELECT 'Sabatia' AS nm, 'sabatia' AS nn UNION ALL SELECT 'Hamisi' AS nm, 'hamisi' AS nn UNION ALL SELECT 'Luanda' AS nm, 'luanda' AS nn UNION ALL SELECT 'Emuhaya' AS nm, 'emuhaya' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='vihiga';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Mt.Elgon' AS nm, 'mt.elgon' AS nn UNION ALL SELECT 'Sirisia' AS nm, 'sirisia' AS nn UNION ALL SELECT 'Kabuchai' AS nm, 'kabuchai' AS nn UNION ALL SELECT 'Bumula' AS nm, 'bumula' AS nn UNION ALL SELECT 'Kanduyi' AS nm, 'kanduyi' AS nn UNION ALL SELECT 'Webuye East' AS nm, 'webuye east' AS nn UNION ALL SELECT 'Webuye West' AS nm, 'webuye west' AS nn UNION ALL SELECT 'Kimilili' AS nm, 'kimilili' AS nn UNION ALL SELECT 'Tongaren' AS nm, 'tongaren' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='bungoma';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Teso North' AS nm, 'teso north' AS nn UNION ALL SELECT 'Teso South' AS nm, 'teso south' AS nn UNION ALL SELECT 'Nambale' AS nm, 'nambale' AS nn UNION ALL SELECT 'Matayos' AS nm, 'matayos' AS nn UNION ALL SELECT 'Butula' AS nm, 'butula' AS nn UNION ALL SELECT 'Funyula' AS nm, 'funyula' AS nn UNION ALL SELECT 'Budalangi' AS nm, 'budalangi' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='busia';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Ugenya' AS nm, 'ugenya' AS nn UNION ALL SELECT 'Ugunja' AS nm, 'ugunja' AS nn UNION ALL SELECT 'Alego Usonga' AS nm, 'alego usonga' AS nn UNION ALL SELECT 'Gem' AS nm, 'gem' AS nn UNION ALL SELECT 'Bondo' AS nm, 'bondo' AS nn UNION ALL SELECT 'Rarieda' AS nm, 'rarieda' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='siaya';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Kisumu East' AS nm, 'kisumu east' AS nn UNION ALL SELECT 'Kisumu West' AS nm, 'kisumu west' AS nn UNION ALL SELECT 'Kisumu Central' AS nm, 'kisumu central' AS nn UNION ALL SELECT 'Seme' AS nm, 'seme' AS nn UNION ALL SELECT 'Nyando' AS nm, 'nyando' AS nn UNION ALL SELECT 'Muhoroni' AS nm, 'muhoroni' AS nn UNION ALL SELECT 'Nyakach' AS nm, 'nyakach' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kisumu';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Kasipul' AS nm, 'kasipul' AS nn UNION ALL SELECT 'Kabondo Kasipul' AS nm, 'kabondo kasipul' AS nn UNION ALL SELECT 'Karachuonyo' AS nm, 'karachuonyo' AS nn UNION ALL SELECT 'Rangwe' AS nm, 'rangwe' AS nn UNION ALL SELECT 'Homa Bay Town' AS nm, 'homa bay town' AS nn UNION ALL SELECT 'Ndhiwa' AS nm, 'ndhiwa' AS nn UNION ALL SELECT 'Suba North' AS nm, 'suba north' AS nn UNION ALL SELECT 'Suba South' AS nm, 'suba south' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='homa bay';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Rongo' AS nm, 'rongo' AS nn UNION ALL SELECT 'Awendo' AS nm, 'awendo' AS nn UNION ALL SELECT 'Suna East' AS nm, 'suna east' AS nn UNION ALL SELECT 'Suna West' AS nm, 'suna west' AS nn UNION ALL SELECT 'Uriri' AS nm, 'uriri' AS nn UNION ALL SELECT 'Nyatike' AS nm, 'nyatike' AS nn UNION ALL SELECT 'Kuria West' AS nm, 'kuria west' AS nn UNION ALL SELECT 'Kuria East' AS nm, 'kuria east' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='migori';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Bonchari' AS nm, 'bonchari' AS nn UNION ALL SELECT 'South Mugirango' AS nm, 'south mugirango' AS nn UNION ALL SELECT 'Bomachoge Borabu' AS nm, 'bomachoge borabu' AS nn UNION ALL SELECT 'Bobasi' AS nm, 'bobasi' AS nn UNION ALL SELECT 'Bomachoge Chache' AS nm, 'bomachoge chache' AS nn UNION ALL SELECT 'Nyaribari Masaba' AS nm, 'nyaribari masaba' AS nn UNION ALL SELECT 'Nyaribari Chache' AS nm, 'nyaribari chache' AS nn UNION ALL SELECT 'Kitutu Chache North' AS nm, 'kitutu chache north' AS nn UNION ALL SELECT 'Kitutu Chache South' AS nm, 'kitutu chache south' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kisii';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Kitutu Masaba' AS nm, 'kitutu masaba' AS nn UNION ALL SELECT 'West Mugirango' AS nm, 'west mugirango' AS nn UNION ALL SELECT 'North Mugirango' AS nm, 'north mugirango' AS nn UNION ALL SELECT 'Borabu' AS nm, 'borabu' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nyamira';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT c.id,'sub_county',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units c JOIN (SELECT 'Westlands' AS nm, 'westlands' AS nn UNION ALL SELECT 'Dagoretti North' AS nm, 'dagoretti north' AS nn UNION ALL SELECT 'Dagoretti South' AS nm, 'dagoretti south' AS nn UNION ALL SELECT 'Langata' AS nm, 'langata' AS nn UNION ALL SELECT 'Kibra' AS nm, 'kibra' AS nn UNION ALL SELECT 'Roysambu' AS nm, 'roysambu' AS nn UNION ALL SELECT 'Kasarani' AS nm, 'kasarani' AS nn UNION ALL SELECT 'Ruaraka' AS nm, 'ruaraka' AS nn UNION ALL SELECT 'Embakasi South' AS nm, 'embakasi south' AS nn UNION ALL SELECT 'Embakasi North' AS nm, 'embakasi north' AS nn UNION ALL SELECT 'Embakasi Central' AS nm, 'embakasi central' AS nn UNION ALL SELECT 'Embakasi East' AS nm, 'embakasi east' AS nn UNION ALL SELECT 'Embakasi West' AS nm, 'embakasi west' AS nn UNION ALL SELECT 'Makadara' AS nm, 'makadara' AS nn UNION ALL SELECT 'Kamukunji' AS nm, 'kamukunji' AS nn UNION ALL SELECT 'Starehe' AS nm, 'starehe' AS nn UNION ALL SELECT 'Mathare' AS nm, 'mathare' AS nn) v WHERE c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nairobi';

-- Wards, one statement per constituency.
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='mombasa' JOIN (SELECT 'Port Reitz' AS nm, 'port reitz' AS nn UNION ALL SELECT 'Kipevu' AS nm, 'kipevu' AS nn UNION ALL SELECT 'Airport' AS nm, 'airport' AS nn UNION ALL SELECT 'Changamwe' AS nm, 'changamwe' AS nn UNION ALL SELECT 'Chaani' AS nm, 'chaani' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='changamwe';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='mombasa' JOIN (SELECT 'Jomvu Kuu' AS nm, 'jomvu kuu' AS nn UNION ALL SELECT 'Miritini' AS nm, 'miritini' AS nn UNION ALL SELECT 'Mikindani' AS nm, 'mikindani' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='jomvu';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='mombasa' JOIN (SELECT 'Mjambere' AS nm, 'mjambere' AS nn UNION ALL SELECT 'Junda' AS nm, 'junda' AS nn UNION ALL SELECT 'Bamburi' AS nm, 'bamburi' AS nn UNION ALL SELECT 'Mwakirunge' AS nm, 'mwakirunge' AS nn UNION ALL SELECT 'Mtopanga' AS nm, 'mtopanga' AS nn UNION ALL SELECT 'Magogoni' AS nm, 'magogoni' AS nn UNION ALL SELECT 'Shanzu' AS nm, 'shanzu' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kisauni';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='mombasa' JOIN (SELECT 'Frere Town' AS nm, 'frere town' AS nn UNION ALL SELECT 'Ziwa la Ng''ombe' AS nm, 'ziwa la ng''ombe' AS nn UNION ALL SELECT 'Mkomani' AS nm, 'mkomani' AS nn UNION ALL SELECT 'Kongowea' AS nm, 'kongowea' AS nn UNION ALL SELECT 'Kadzandani' AS nm, 'kadzandani' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='nyali';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='mombasa' JOIN (SELECT 'Mtongwe' AS nm, 'mtongwe' AS nn UNION ALL SELECT 'Shika Adabu' AS nm, 'shika adabu' AS nn UNION ALL SELECT 'Bofu' AS nm, 'bofu' AS nn UNION ALL SELECT 'Likoni' AS nm, 'likoni' AS nn UNION ALL SELECT 'Timbwani' AS nm, 'timbwani' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='likoni';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='mombasa' JOIN (SELECT 'Mji wa Kale/Makadara' AS nm, 'mji wa kale/makadara' AS nn UNION ALL SELECT 'Tudor' AS nm, 'tudor' AS nn UNION ALL SELECT 'Tononoka' AS nm, 'tononoka' AS nn UNION ALL SELECT 'Shimanzi/Ganjoni' AS nm, 'shimanzi/ganjoni' AS nn UNION ALL SELECT 'Majengo' AS nm, 'majengo' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='mvita';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kwale' JOIN (SELECT 'Gombatobongwe' AS nm, 'gombatobongwe' AS nn UNION ALL SELECT 'Ukunda' AS nm, 'ukunda' AS nn UNION ALL SELECT 'Kinondo' AS nm, 'kinondo' AS nn UNION ALL SELECT 'Ramisi' AS nm, 'ramisi' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='msambweni';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kwale' JOIN (SELECT 'Pongwekikoneni' AS nm, 'pongwekikoneni' AS nn UNION ALL SELECT 'Dzombo' AS nm, 'dzombo' AS nn UNION ALL SELECT 'Mwereni' AS nm, 'mwereni' AS nn UNION ALL SELECT 'Vanga' AS nm, 'vanga' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='lungalunga';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kwale' JOIN (SELECT 'Tsimba Golini' AS nm, 'tsimba golini' AS nn UNION ALL SELECT 'Waa' AS nm, 'waa' AS nn UNION ALL SELECT 'Tiwi' AS nm, 'tiwi' AS nn UNION ALL SELECT 'Kubo South' AS nm, 'kubo south' AS nn UNION ALL SELECT 'Mkongani' AS nm, 'mkongani' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='matuga';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kwale' JOIN (SELECT 'Nadavaya' AS nm, 'nadavaya' AS nn UNION ALL SELECT 'Puma' AS nm, 'puma' AS nn UNION ALL SELECT 'Kinango' AS nm, 'kinango' AS nn UNION ALL SELECT 'Mackinnon-Road' AS nm, 'mackinnon-road' AS nn UNION ALL SELECT 'Chengoni/Samburu' AS nm, 'chengoni/samburu' AS nn UNION ALL SELECT 'Mwavumbo' AS nm, 'mwavumbo' AS nn UNION ALL SELECT 'Kasemeni' AS nm, 'kasemeni' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kinango';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kilifi' JOIN (SELECT 'Tezo' AS nm, 'tezo' AS nn UNION ALL SELECT 'Sokoni' AS nm, 'sokoni' AS nn UNION ALL SELECT 'Kibarani' AS nm, 'kibarani' AS nn UNION ALL SELECT 'Dabaso' AS nm, 'dabaso' AS nn UNION ALL SELECT 'Matsangoni' AS nm, 'matsangoni' AS nn UNION ALL SELECT 'Watamu' AS nm, 'watamu' AS nn UNION ALL SELECT 'Mnarani' AS nm, 'mnarani' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kilifi north';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kilifi' JOIN (SELECT 'Junju' AS nm, 'junju' AS nn UNION ALL SELECT 'Mwarakaya' AS nm, 'mwarakaya' AS nn UNION ALL SELECT 'Shimo la Tewa' AS nm, 'shimo la tewa' AS nn UNION ALL SELECT 'Chasimba' AS nm, 'chasimba' AS nn UNION ALL SELECT 'Mtepeni' AS nm, 'mtepeni' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kilifi south';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kilifi' JOIN (SELECT 'Mariakani' AS nm, 'mariakani' AS nn UNION ALL SELECT 'Kayafungo' AS nm, 'kayafungo' AS nn UNION ALL SELECT 'Kaloleni' AS nm, 'kaloleni' AS nn UNION ALL SELECT 'Mwanamwinga' AS nm, 'mwanamwinga' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kaloleni';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kilifi' JOIN (SELECT 'Mwawesa' AS nm, 'mwawesa' AS nn UNION ALL SELECT 'Ruruma' AS nm, 'ruruma' AS nn UNION ALL SELECT 'Kambe/Ribe' AS nm, 'kambe/ribe' AS nn UNION ALL SELECT 'Rabai/Kisurutini' AS nm, 'rabai/kisurutini' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='rabai';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kilifi' JOIN (SELECT 'Ganze' AS nm, 'ganze' AS nn UNION ALL SELECT 'Bamba' AS nm, 'bamba' AS nn UNION ALL SELECT 'Jaribuni' AS nm, 'jaribuni' AS nn UNION ALL SELECT 'Sokoke' AS nm, 'sokoke' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='ganze';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kilifi' JOIN (SELECT 'Jilore' AS nm, 'jilore' AS nn UNION ALL SELECT 'Kakuyuni' AS nm, 'kakuyuni' AS nn UNION ALL SELECT 'Ganda' AS nm, 'ganda' AS nn UNION ALL SELECT 'Malindi Town' AS nm, 'malindi town' AS nn UNION ALL SELECT 'Shella' AS nm, 'shella' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='malindi';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kilifi' JOIN (SELECT 'Marafa' AS nm, 'marafa' AS nn UNION ALL SELECT 'Magarini' AS nm, 'magarini' AS nn UNION ALL SELECT 'Gongoni' AS nm, 'gongoni' AS nn UNION ALL SELECT 'Adu' AS nm, 'adu' AS nn UNION ALL SELECT 'Garashi' AS nm, 'garashi' AS nn UNION ALL SELECT 'Sabaki' AS nm, 'sabaki' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='magarini';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='tana river' JOIN (SELECT 'Kipini East' AS nm, 'kipini east' AS nn UNION ALL SELECT 'Garsen South' AS nm, 'garsen south' AS nn UNION ALL SELECT 'Kipini West' AS nm, 'kipini west' AS nn UNION ALL SELECT 'Garsen Central' AS nm, 'garsen central' AS nn UNION ALL SELECT 'Garsen West' AS nm, 'garsen west' AS nn UNION ALL SELECT 'Garsen North' AS nm, 'garsen north' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='garsen';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='tana river' JOIN (SELECT 'Kinakomba' AS nm, 'kinakomba' AS nn UNION ALL SELECT 'Mikinduni' AS nm, 'mikinduni' AS nn UNION ALL SELECT 'Chewani' AS nm, 'chewani' AS nn UNION ALL SELECT 'Wayu' AS nm, 'wayu' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='galole';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='tana river' JOIN (SELECT 'Chewele' AS nm, 'chewele' AS nn UNION ALL SELECT 'Bura' AS nm, 'bura' AS nn UNION ALL SELECT 'Bangale' AS nm, 'bangale' AS nn UNION ALL SELECT 'Sala' AS nm, 'sala' AS nn UNION ALL SELECT 'Madogo' AS nm, 'madogo' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='bura';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='lamu' JOIN (SELECT 'Faza' AS nm, 'faza' AS nn UNION ALL SELECT 'Kiunga' AS nm, 'kiunga' AS nn UNION ALL SELECT 'Basuba' AS nm, 'basuba' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='lamu east';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='lamu' JOIN (SELECT 'Shella' AS nm, 'shella' AS nn UNION ALL SELECT 'Mkomani' AS nm, 'mkomani' AS nn UNION ALL SELECT 'Hindi' AS nm, 'hindi' AS nn UNION ALL SELECT 'Mkunumbi' AS nm, 'mkunumbi' AS nn UNION ALL SELECT 'Hongwe' AS nm, 'hongwe' AS nn UNION ALL SELECT 'Witu' AS nm, 'witu' AS nn UNION ALL SELECT 'Bahari' AS nm, 'bahari' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='lamu west';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='taita-taveta' JOIN (SELECT 'Chala' AS nm, 'chala' AS nn UNION ALL SELECT 'Mahoo' AS nm, 'mahoo' AS nn UNION ALL SELECT 'Bomeni' AS nm, 'bomeni' AS nn UNION ALL SELECT 'Mboghoni' AS nm, 'mboghoni' AS nn UNION ALL SELECT 'Mata' AS nm, 'mata' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='taveta';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='taita-taveta' JOIN (SELECT 'Wundanyi/Mbale' AS nm, 'wundanyi/mbale' AS nn UNION ALL SELECT 'Werugha' AS nm, 'werugha' AS nn UNION ALL SELECT 'Wumingu/Kishushe' AS nm, 'wumingu/kishushe' AS nn UNION ALL SELECT 'Mwanda/Mgange' AS nm, 'mwanda/mgange' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='wundanyi';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='taita-taveta' JOIN (SELECT 'Rong''e' AS nm, 'rong''e' AS nn UNION ALL SELECT 'Mwatate' AS nm, 'mwatate' AS nn UNION ALL SELECT 'Bura' AS nm, 'bura' AS nn UNION ALL SELECT 'Chawia' AS nm, 'chawia' AS nn UNION ALL SELECT 'Wusi/Kishamba' AS nm, 'wusi/kishamba' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='mwatate';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='taita-taveta' JOIN (SELECT 'Mbololo' AS nm, 'mbololo' AS nn UNION ALL SELECT 'Sagalla' AS nm, 'sagalla' AS nn UNION ALL SELECT 'Kaloleni' AS nm, 'kaloleni' AS nn UNION ALL SELECT 'Marungu' AS nm, 'marungu' AS nn UNION ALL SELECT 'Kasigau' AS nm, 'kasigau' AS nn UNION ALL SELECT 'Ngolia' AS nm, 'ngolia' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='voi';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='garissa' JOIN (SELECT 'Waberi' AS nm, 'waberi' AS nn UNION ALL SELECT 'Galbet' AS nm, 'galbet' AS nn UNION ALL SELECT 'Township' AS nm, 'township' AS nn UNION ALL SELECT 'Iftin' AS nm, 'iftin' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='garissa township';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='garissa' JOIN (SELECT 'Balambala' AS nm, 'balambala' AS nn UNION ALL SELECT 'Danyere' AS nm, 'danyere' AS nn UNION ALL SELECT 'Jara Jara' AS nm, 'jara jara' AS nn UNION ALL SELECT 'Saka' AS nm, 'saka' AS nn UNION ALL SELECT 'Sankuri' AS nm, 'sankuri' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='balambala';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='garissa' JOIN (SELECT 'Modogashe' AS nm, 'modogashe' AS nn UNION ALL SELECT 'Benane' AS nm, 'benane' AS nn UNION ALL SELECT 'Goreale' AS nm, 'goreale' AS nn UNION ALL SELECT 'Maalimin' AS nm, 'maalimin' AS nn UNION ALL SELECT 'Sabena' AS nm, 'sabena' AS nn UNION ALL SELECT 'Baraki' AS nm, 'baraki' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='lagdera';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='garissa' JOIN (SELECT 'Dertu' AS nm, 'dertu' AS nn UNION ALL SELECT 'Dadaab' AS nm, 'dadaab' AS nn UNION ALL SELECT 'Labasigale' AS nm, 'labasigale' AS nn UNION ALL SELECT 'Damajale' AS nm, 'damajale' AS nn UNION ALL SELECT 'Liboi' AS nm, 'liboi' AS nn UNION ALL SELECT 'Abakaile' AS nm, 'abakaile' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='dadaab';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='garissa' JOIN (SELECT 'Bura' AS nm, 'bura' AS nn UNION ALL SELECT 'Dekaharia' AS nm, 'dekaharia' AS nn UNION ALL SELECT 'Jarajila' AS nm, 'jarajila' AS nn UNION ALL SELECT 'Fafi' AS nm, 'fafi' AS nn UNION ALL SELECT 'Nanighi' AS nm, 'nanighi' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='fafi';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='garissa' JOIN (SELECT 'Hulugho' AS nm, 'hulugho' AS nn UNION ALL SELECT 'Sangailu' AS nm, 'sangailu' AS nn UNION ALL SELECT 'Ijara' AS nm, 'ijara' AS nn UNION ALL SELECT 'Masalani' AS nm, 'masalani' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='ijara';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='wajir' JOIN (SELECT 'Gurar' AS nm, 'gurar' AS nn UNION ALL SELECT 'Bute' AS nm, 'bute' AS nn UNION ALL SELECT 'Korondile' AS nm, 'korondile' AS nn UNION ALL SELECT 'Malkagufu' AS nm, 'malkagufu' AS nn UNION ALL SELECT 'Batalu' AS nm, 'batalu' AS nn UNION ALL SELECT 'Danaba' AS nm, 'danaba' AS nn UNION ALL SELECT 'Godoma' AS nm, 'godoma' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='wajir north';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='wajir' JOIN (SELECT 'Wagberi' AS nm, 'wagberi' AS nn UNION ALL SELECT 'Township' AS nm, 'township' AS nn UNION ALL SELECT 'Barwago' AS nm, 'barwago' AS nn UNION ALL SELECT 'Khorof/Harar' AS nm, 'khorof/harar' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='wajir east';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='wajir' JOIN (SELECT 'Elben' AS nm, 'elben' AS nn UNION ALL SELECT 'Sarman' AS nm, 'sarman' AS nn UNION ALL SELECT 'Tarbaj' AS nm, 'tarbaj' AS nn UNION ALL SELECT 'Wargadud' AS nm, 'wargadud' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='tarbaj';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='wajir' JOIN (SELECT 'Arbajahan' AS nm, 'arbajahan' AS nn UNION ALL SELECT 'Hadado/Athibohol' AS nm, 'hadado/athibohol' AS nn UNION ALL SELECT 'Ademasajide' AS nm, 'ademasajide' AS nn UNION ALL SELECT 'Wagalla/Ganyure' AS nm, 'wagalla/ganyure' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='wajir west';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='wajir' JOIN (SELECT 'Eldas' AS nm, 'eldas' AS nn UNION ALL SELECT 'Della' AS nm, 'della' AS nn UNION ALL SELECT 'Lakoley South/Basir' AS nm, 'lakoley south/basir' AS nn UNION ALL SELECT 'Elnur/Tula Tula' AS nm, 'elnur/tula tula' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='eldas';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='wajir' JOIN (SELECT 'Benane' AS nm, 'benane' AS nn UNION ALL SELECT 'Burder' AS nm, 'burder' AS nn UNION ALL SELECT 'Dadaja Bulla' AS nm, 'dadaja bulla' AS nn UNION ALL SELECT 'Habasswein' AS nm, 'habasswein' AS nn UNION ALL SELECT 'Lagboghol South' AS nm, 'lagboghol south' AS nn UNION ALL SELECT 'Ibrahim Ure' AS nm, 'ibrahim ure' AS nn UNION ALL SELECT 'Diif' AS nm, 'diif' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='wajir south';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='mandera' JOIN (SELECT 'Takaba South' AS nm, 'takaba south' AS nn UNION ALL SELECT 'Takaba' AS nm, 'takaba' AS nn UNION ALL SELECT 'Lag Sure' AS nm, 'lag sure' AS nn UNION ALL SELECT 'Dandu' AS nm, 'dandu' AS nn UNION ALL SELECT 'Gither' AS nm, 'gither' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='mandera west';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='mandera' JOIN (SELECT 'Banissa' AS nm, 'banissa' AS nn UNION ALL SELECT 'Derkhale' AS nm, 'derkhale' AS nn UNION ALL SELECT 'Guba' AS nm, 'guba' AS nn UNION ALL SELECT 'Malkamari' AS nm, 'malkamari' AS nn UNION ALL SELECT 'Kiliwehiri' AS nm, 'kiliwehiri' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='banissa';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='mandera' JOIN (SELECT 'Ashabito' AS nm, 'ashabito' AS nn UNION ALL SELECT 'Guticha' AS nm, 'guticha' AS nn UNION ALL SELECT 'Morothile' AS nm, 'morothile' AS nn UNION ALL SELECT 'Rhamu' AS nm, 'rhamu' AS nn UNION ALL SELECT 'Rhamu-Dimtu' AS nm, 'rhamu-dimtu' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='mandera north';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='mandera' JOIN (SELECT 'Wargudud' AS nm, 'wargudud' AS nn UNION ALL SELECT 'Kutulo' AS nm, 'kutulo' AS nn UNION ALL SELECT 'Elwak South' AS nm, 'elwak south' AS nn UNION ALL SELECT 'Elwak North' AS nm, 'elwak north' AS nn UNION ALL SELECT 'Shimbir Fatuma' AS nm, 'shimbir fatuma' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='mandera south';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='mandera' JOIN (SELECT 'Arabia' AS nm, 'arabia' AS nn UNION ALL SELECT 'Bulla Mpya' AS nm, 'bulla mpya' AS nn UNION ALL SELECT 'Khalalio' AS nm, 'khalalio' AS nn UNION ALL SELECT 'Neboi' AS nm, 'neboi' AS nn UNION ALL SELECT 'Township' AS nm, 'township' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='mandera east';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='mandera' JOIN (SELECT 'Libehia' AS nm, 'libehia' AS nn UNION ALL SELECT 'Fino' AS nm, 'fino' AS nn UNION ALL SELECT 'Lafey' AS nm, 'lafey' AS nn UNION ALL SELECT 'Warankara' AS nm, 'warankara' AS nn UNION ALL SELECT 'Alungo Gof' AS nm, 'alungo gof' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='lafey';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='marsabit' JOIN (SELECT 'Butiye' AS nm, 'butiye' AS nn UNION ALL SELECT 'Sololo' AS nm, 'sololo' AS nn UNION ALL SELECT 'Heilu-Manyatta' AS nm, 'heilu-manyatta' AS nn UNION ALL SELECT 'Golbo' AS nm, 'golbo' AS nn UNION ALL SELECT 'Moyale Township' AS nm, 'moyale township' AS nn UNION ALL SELECT 'Uran' AS nm, 'uran' AS nn UNION ALL SELECT 'Obbu' AS nm, 'obbu' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='moyale';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='marsabit' JOIN (SELECT 'Illeret' AS nm, 'illeret' AS nn UNION ALL SELECT 'North Horr' AS nm, 'north horr' AS nn UNION ALL SELECT 'Dukana' AS nm, 'dukana' AS nn UNION ALL SELECT 'Maikona' AS nm, 'maikona' AS nn UNION ALL SELECT 'Turbi' AS nm, 'turbi' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='north horr';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='marsabit' JOIN (SELECT 'Sagante/Jaldesa' AS nm, 'sagante/jaldesa' AS nn UNION ALL SELECT 'Karare' AS nm, 'karare' AS nn UNION ALL SELECT 'Marsabit Central' AS nm, 'marsabit central' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='saku';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='marsabit' JOIN (SELECT 'Loiyangalani' AS nm, 'loiyangalani' AS nn UNION ALL SELECT 'Kargi/South Horr' AS nm, 'kargi/south horr' AS nn UNION ALL SELECT 'Korr/Ngurunit' AS nm, 'korr/ngurunit' AS nn UNION ALL SELECT 'Log Logo' AS nm, 'log logo' AS nn UNION ALL SELECT 'Laisamis' AS nm, 'laisamis' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='laisamis';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='isiolo' JOIN (SELECT 'Wabera' AS nm, 'wabera' AS nn UNION ALL SELECT 'Bulla Pesa' AS nm, 'bulla pesa' AS nn UNION ALL SELECT 'Chari' AS nm, 'chari' AS nn UNION ALL SELECT 'Cherab' AS nm, 'cherab' AS nn UNION ALL SELECT 'Ngare Mara' AS nm, 'ngare mara' AS nn UNION ALL SELECT 'Burat' AS nm, 'burat' AS nn UNION ALL SELECT 'Oldonyiro' AS nm, 'oldonyiro' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='isiolo north';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='isiolo' JOIN (SELECT 'Garbatulla' AS nm, 'garbatulla' AS nn UNION ALL SELECT 'Kinna' AS nm, 'kinna' AS nn UNION ALL SELECT 'Sericho' AS nm, 'sericho' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='isiolo south';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='meru' JOIN (SELECT 'Maua' AS nm, 'maua' AS nn UNION ALL SELECT 'Kiegoi/Antubochiu' AS nm, 'kiegoi/antubochiu' AS nn UNION ALL SELECT 'Athiru Gaiti' AS nm, 'athiru gaiti' AS nn UNION ALL SELECT 'Akachiu' AS nm, 'akachiu' AS nn UNION ALL SELECT 'Kanuni' AS nm, 'kanuni' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='igembe south';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='meru' JOIN (SELECT 'Akirang''ondu' AS nm, 'akirang''ondu' AS nn UNION ALL SELECT 'Athiru Ruujine' AS nm, 'athiru ruujine' AS nn UNION ALL SELECT 'Igembe East' AS nm, 'igembe east' AS nn UNION ALL SELECT 'Njia' AS nm, 'njia' AS nn UNION ALL SELECT 'Kangeta' AS nm, 'kangeta' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='igembe central';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='meru' JOIN (SELECT 'Antuambui' AS nm, 'antuambui' AS nn UNION ALL SELECT 'Ntunene' AS nm, 'ntunene' AS nn UNION ALL SELECT 'Antubetwe Kiongo' AS nm, 'antubetwe kiongo' AS nn UNION ALL SELECT 'Naathu' AS nm, 'naathu' AS nn UNION ALL SELECT 'Amwathi' AS nm, 'amwathi' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='igembe north';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='meru' JOIN (SELECT 'Athwana' AS nm, 'athwana' AS nn UNION ALL SELECT 'Akithii' AS nm, 'akithii' AS nn UNION ALL SELECT 'Kianjai' AS nm, 'kianjai' AS nn UNION ALL SELECT 'Nkomo' AS nm, 'nkomo' AS nn UNION ALL SELECT 'Mbeu' AS nm, 'mbeu' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='tigania west';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='meru' JOIN (SELECT 'Thangatha' AS nm, 'thangatha' AS nn UNION ALL SELECT 'Mikinduri' AS nm, 'mikinduri' AS nn UNION ALL SELECT 'Kiguchwa' AS nm, 'kiguchwa' AS nn UNION ALL SELECT 'Muthara' AS nm, 'muthara' AS nn UNION ALL SELECT 'Karama' AS nm, 'karama' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='tigania east';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='meru' JOIN (SELECT 'Municipality' AS nm, 'municipality' AS nn UNION ALL SELECT 'Ntima East' AS nm, 'ntima east' AS nn UNION ALL SELECT 'Ntima West' AS nm, 'ntima west' AS nn UNION ALL SELECT 'Nyaki West' AS nm, 'nyaki west' AS nn UNION ALL SELECT 'Nyaki East' AS nm, 'nyaki east' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='north imenti';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='meru' JOIN (SELECT 'Timau' AS nm, 'timau' AS nn UNION ALL SELECT 'Kisima' AS nm, 'kisima' AS nn UNION ALL SELECT 'Kiirua/Naari' AS nm, 'kiirua/naari' AS nn UNION ALL SELECT 'Ruiri/Rwarera' AS nm, 'ruiri/rwarera' AS nn UNION ALL SELECT 'Kibirichia' AS nm, 'kibirichia' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='buuri';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='meru' JOIN (SELECT 'Mwanganthia' AS nm, 'mwanganthia' AS nn UNION ALL SELECT 'Abothuguchi Central' AS nm, 'abothuguchi central' AS nn UNION ALL SELECT 'Abothuguchi West' AS nm, 'abothuguchi west' AS nn UNION ALL SELECT 'Kiagu' AS nm, 'kiagu' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='central imenti';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='meru' JOIN (SELECT 'Mitunguu' AS nm, 'mitunguu' AS nn UNION ALL SELECT 'Igoji East' AS nm, 'igoji east' AS nn UNION ALL SELECT 'Igoji West' AS nm, 'igoji west' AS nn UNION ALL SELECT 'Abogeta East' AS nm, 'abogeta east' AS nn UNION ALL SELECT 'Abogeta West' AS nm, 'abogeta west' AS nn UNION ALL SELECT 'Nkuene' AS nm, 'nkuene' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='south imenti';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='tharaka-nithi' JOIN (SELECT 'Mitheru' AS nm, 'mitheru' AS nn UNION ALL SELECT 'Muthambi' AS nm, 'muthambi' AS nn UNION ALL SELECT 'Mwimbi' AS nm, 'mwimbi' AS nn UNION ALL SELECT 'Ganga' AS nm, 'ganga' AS nn UNION ALL SELECT 'Chogoria' AS nm, 'chogoria' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='maara';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='tharaka-nithi' JOIN (SELECT 'Mariani' AS nm, 'mariani' AS nn UNION ALL SELECT 'Karingani' AS nm, 'karingani' AS nn UNION ALL SELECT 'Magumoni' AS nm, 'magumoni' AS nn UNION ALL SELECT 'Mugwe' AS nm, 'mugwe' AS nn UNION ALL SELECT 'Igambang''ombe' AS nm, 'igambang''ombe' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='chuka/igambang''ombe';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='tharaka-nithi' JOIN (SELECT 'Gatunga' AS nm, 'gatunga' AS nn UNION ALL SELECT 'Mukothima' AS nm, 'mukothima' AS nn UNION ALL SELECT 'Nkondi' AS nm, 'nkondi' AS nn UNION ALL SELECT 'Chiakariga' AS nm, 'chiakariga' AS nn UNION ALL SELECT 'Marimanti' AS nm, 'marimanti' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='tharaka';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='embu' JOIN (SELECT 'Ruguru/Ngandori' AS nm, 'ruguru/ngandori' AS nn UNION ALL SELECT 'Kithimu' AS nm, 'kithimu' AS nn UNION ALL SELECT 'Nginda' AS nm, 'nginda' AS nn UNION ALL SELECT 'Mbeti North' AS nm, 'mbeti north' AS nn UNION ALL SELECT 'Kirimari' AS nm, 'kirimari' AS nn UNION ALL SELECT 'Gaturi South' AS nm, 'gaturi south' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='manyatta';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='embu' JOIN (SELECT 'Gaturi North' AS nm, 'gaturi north' AS nn UNION ALL SELECT 'Kagaari South' AS nm, 'kagaari south' AS nn UNION ALL SELECT 'Central Ward' AS nm, 'central ward' AS nn UNION ALL SELECT 'Kagaari North' AS nm, 'kagaari north' AS nn UNION ALL SELECT 'Kyeni North' AS nm, 'kyeni north' AS nn UNION ALL SELECT 'Kyeni South' AS nm, 'kyeni south' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='runyenjes';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='embu' JOIN (SELECT 'Mwea' AS nm, 'mwea' AS nn UNION ALL SELECT 'Makima' AS nm, 'makima' AS nn UNION ALL SELECT 'Mbeti South' AS nm, 'mbeti south' AS nn UNION ALL SELECT 'Mavuria' AS nm, 'mavuria' AS nn UNION ALL SELECT 'Kiambere' AS nm, 'kiambere' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='mbeere south';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='embu' JOIN (SELECT 'Nthawa' AS nm, 'nthawa' AS nn UNION ALL SELECT 'Muminji' AS nm, 'muminji' AS nn UNION ALL SELECT 'Evurore' AS nm, 'evurore' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='mbeere north';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kitui' JOIN (SELECT 'Ngomeni' AS nm, 'ngomeni' AS nn UNION ALL SELECT 'Kyuso' AS nm, 'kyuso' AS nn UNION ALL SELECT 'Mumoni' AS nm, 'mumoni' AS nn UNION ALL SELECT 'Tseikuru' AS nm, 'tseikuru' AS nn UNION ALL SELECT 'Tharaka' AS nm, 'tharaka' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='mwingi north';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kitui' JOIN (SELECT 'Kyome/Thaana' AS nm, 'kyome/thaana' AS nn UNION ALL SELECT 'Nguutani' AS nm, 'nguutani' AS nn UNION ALL SELECT 'Migwani' AS nm, 'migwani' AS nn UNION ALL SELECT 'Kiomo/Kyethani' AS nm, 'kiomo/kyethani' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='mwingi west';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kitui' JOIN (SELECT 'Central' AS nm, 'central' AS nn UNION ALL SELECT 'Kivou' AS nm, 'kivou' AS nn UNION ALL SELECT 'Nguni' AS nm, 'nguni' AS nn UNION ALL SELECT 'Nuu' AS nm, 'nuu' AS nn UNION ALL SELECT 'Mui' AS nm, 'mui' AS nn UNION ALL SELECT 'Waita' AS nm, 'waita' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='mwingi central';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kitui' JOIN (SELECT 'Mutonguni' AS nm, 'mutonguni' AS nn UNION ALL SELECT 'Kauwi' AS nm, 'kauwi' AS nn UNION ALL SELECT 'Matinyani' AS nm, 'matinyani' AS nn UNION ALL SELECT 'Kwa Mutonga/Kithumula' AS nm, 'kwa mutonga/kithumula' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kitui west';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kitui' JOIN (SELECT 'Kisasi' AS nm, 'kisasi' AS nn UNION ALL SELECT 'Mbitini' AS nm, 'mbitini' AS nn UNION ALL SELECT 'Kwavonza/Yatta' AS nm, 'kwavonza/yatta' AS nn UNION ALL SELECT 'Kanyangi' AS nm, 'kanyangi' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kitui rural';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kitui' JOIN (SELECT 'Miambani' AS nm, 'miambani' AS nn UNION ALL SELECT 'Township' AS nm, 'township' AS nn UNION ALL SELECT 'Kyangwithya West' AS nm, 'kyangwithya west' AS nn UNION ALL SELECT 'Mulango' AS nm, 'mulango' AS nn UNION ALL SELECT 'Kyangwithya East' AS nm, 'kyangwithya east' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kitui central';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kitui' JOIN (SELECT 'Zombe/Mwitika' AS nm, 'zombe/mwitika' AS nn UNION ALL SELECT 'Chuluni' AS nm, 'chuluni' AS nn UNION ALL SELECT 'Nzambani' AS nm, 'nzambani' AS nn UNION ALL SELECT 'Voo/Kyamatu' AS nm, 'voo/kyamatu' AS nn UNION ALL SELECT 'Endau/Malalani' AS nm, 'endau/malalani' AS nn UNION ALL SELECT 'Mutito/Kaliku' AS nm, 'mutito/kaliku' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kitui east';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kitui' JOIN (SELECT 'Ikanga/Kyatune' AS nm, 'ikanga/kyatune' AS nn UNION ALL SELECT 'Mutomo' AS nm, 'mutomo' AS nn UNION ALL SELECT 'Mutha' AS nm, 'mutha' AS nn UNION ALL SELECT 'Ikutha' AS nm, 'ikutha' AS nn UNION ALL SELECT 'Kanziko' AS nm, 'kanziko' AS nn UNION ALL SELECT 'Athi' AS nm, 'athi' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kitui south';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='machakos' JOIN (SELECT 'Kivaa' AS nm, 'kivaa' AS nn UNION ALL SELECT 'Masinga Central' AS nm, 'masinga central' AS nn UNION ALL SELECT 'Ekalakala' AS nm, 'ekalakala' AS nn UNION ALL SELECT 'Muthesya' AS nm, 'muthesya' AS nn UNION ALL SELECT 'Ndithini' AS nm, 'ndithini' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='masinga';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='machakos' JOIN (SELECT 'Ndalani' AS nm, 'ndalani' AS nn UNION ALL SELECT 'Matuu' AS nm, 'matuu' AS nn UNION ALL SELECT 'Kithimani' AS nm, 'kithimani' AS nn UNION ALL SELECT 'Ikombe' AS nm, 'ikombe' AS nn UNION ALL SELECT 'Katangi' AS nm, 'katangi' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='yatta';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='machakos' JOIN (SELECT 'Kangundo North' AS nm, 'kangundo north' AS nn UNION ALL SELECT 'Kangundo Central' AS nm, 'kangundo central' AS nn UNION ALL SELECT 'Kangundo East' AS nm, 'kangundo east' AS nn UNION ALL SELECT 'Kangundo West' AS nm, 'kangundo west' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kangundo';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='machakos' JOIN (SELECT 'Tala' AS nm, 'tala' AS nn UNION ALL SELECT 'Matungulu North' AS nm, 'matungulu north' AS nn UNION ALL SELECT 'Matungulu East' AS nm, 'matungulu east' AS nn UNION ALL SELECT 'Matungulu West' AS nm, 'matungulu west' AS nn UNION ALL SELECT 'Kyeleni' AS nm, 'kyeleni' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='matungulu';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='machakos' JOIN (SELECT 'Mitaboni' AS nm, 'mitaboni' AS nn UNION ALL SELECT 'Kathiani Central' AS nm, 'kathiani central' AS nn UNION ALL SELECT 'Upper Kaewa/Iveti' AS nm, 'upper kaewa/iveti' AS nn UNION ALL SELECT 'Lower Kaewa/Kaani' AS nm, 'lower kaewa/kaani' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kathiani';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='machakos' JOIN (SELECT 'Athi River' AS nm, 'athi river' AS nn UNION ALL SELECT 'Kinanie' AS nm, 'kinanie' AS nn UNION ALL SELECT 'Muthwani' AS nm, 'muthwani' AS nn UNION ALL SELECT 'Syokimau/Mulolongo' AS nm, 'syokimau/mulolongo' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='mavoko';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='machakos' JOIN (SELECT 'Kalama' AS nm, 'kalama' AS nn UNION ALL SELECT 'Mua' AS nm, 'mua' AS nn UNION ALL SELECT 'Mutituni' AS nm, 'mutituni' AS nn UNION ALL SELECT 'Machakos Central' AS nm, 'machakos central' AS nn UNION ALL SELECT 'Mumbuni North' AS nm, 'mumbuni north' AS nn UNION ALL SELECT 'Muvuti/Kiima-Kimwe' AS nm, 'muvuti/kiima-kimwe' AS nn UNION ALL SELECT 'Kola' AS nm, 'kola' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='machakos town';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='machakos' JOIN (SELECT 'Mbiuni' AS nm, 'mbiuni' AS nn UNION ALL SELECT 'Makutano/Mwala' AS nm, 'makutano/mwala' AS nn UNION ALL SELECT 'Masii' AS nm, 'masii' AS nn UNION ALL SELECT 'Muthetheni' AS nm, 'muthetheni' AS nn UNION ALL SELECT 'Wamunyu' AS nm, 'wamunyu' AS nn UNION ALL SELECT 'Kibauni' AS nm, 'kibauni' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='mwala';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='makueni' JOIN (SELECT 'Tulimani' AS nm, 'tulimani' AS nn UNION ALL SELECT 'Mbooni' AS nm, 'mbooni' AS nn UNION ALL SELECT 'Kithungo/Kitundu' AS nm, 'kithungo/kitundu' AS nn UNION ALL SELECT 'Kisau/Kiteta' AS nm, 'kisau/kiteta' AS nn UNION ALL SELECT 'Waia/Kako' AS nm, 'waia/kako' AS nn UNION ALL SELECT 'Kalawa' AS nm, 'kalawa' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='mbooni';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='makueni' JOIN (SELECT 'Kasikeu' AS nm, 'kasikeu' AS nn UNION ALL SELECT 'Mukaa' AS nm, 'mukaa' AS nn UNION ALL SELECT 'Kiima Kiu/Kalanzoni' AS nm, 'kiima kiu/kalanzoni' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kilome';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='makueni' JOIN (SELECT 'Ukia' AS nm, 'ukia' AS nn UNION ALL SELECT 'Kee' AS nm, 'kee' AS nn UNION ALL SELECT 'Kilungu' AS nm, 'kilungu' AS nn UNION ALL SELECT 'Ilima' AS nm, 'ilima' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kaiti';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='makueni' JOIN (SELECT 'Wote' AS nm, 'wote' AS nn UNION ALL SELECT 'Muvau/Kikuumini' AS nm, 'muvau/kikuumini' AS nn UNION ALL SELECT 'Mavindini' AS nm, 'mavindini' AS nn UNION ALL SELECT 'Kitise/Kithuki' AS nm, 'kitise/kithuki' AS nn UNION ALL SELECT 'Kathonzweni' AS nm, 'kathonzweni' AS nn UNION ALL SELECT 'Nzaui/Kilili/Kalamba' AS nm, 'nzaui/kilili/kalamba' AS nn UNION ALL SELECT 'Mbitini' AS nm, 'mbitini' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='makueni';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='makueni' JOIN (SELECT 'Makindu' AS nm, 'makindu' AS nn UNION ALL SELECT 'Nguumo' AS nm, 'nguumo' AS nn UNION ALL SELECT 'Kikumbulyu North' AS nm, 'kikumbulyu north' AS nn UNION ALL SELECT 'Kikumbulyu South' AS nm, 'kikumbulyu south' AS nn UNION ALL SELECT 'Nguu/Masumba' AS nm, 'nguu/masumba' AS nn UNION ALL SELECT 'Emali/Mulala' AS nm, 'emali/mulala' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kibwezi west';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='makueni' JOIN (SELECT 'Masongaleni' AS nm, 'masongaleni' AS nn UNION ALL SELECT 'Mtito Andei' AS nm, 'mtito andei' AS nn UNION ALL SELECT 'Thange' AS nm, 'thange' AS nn UNION ALL SELECT 'Ivingoni/Nzambani' AS nm, 'ivingoni/nzambani' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kibwezi east';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nyandarua' JOIN (SELECT 'Engineer' AS nm, 'engineer' AS nn UNION ALL SELECT 'Gathara' AS nm, 'gathara' AS nn UNION ALL SELECT 'North Kinangop' AS nm, 'north kinangop' AS nn UNION ALL SELECT 'Murungaru' AS nm, 'murungaru' AS nn UNION ALL SELECT 'Njabini/Kiburu' AS nm, 'njabini/kiburu' AS nn UNION ALL SELECT 'Nyakio' AS nm, 'nyakio' AS nn UNION ALL SELECT 'Githabai' AS nm, 'githabai' AS nn UNION ALL SELECT 'Magumu' AS nm, 'magumu' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kinangop';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nyandarua' JOIN (SELECT 'Wanjohi' AS nm, 'wanjohi' AS nn UNION ALL SELECT 'Kipipiri' AS nm, 'kipipiri' AS nn UNION ALL SELECT 'Geta' AS nm, 'geta' AS nn UNION ALL SELECT 'Githioro' AS nm, 'githioro' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kipipiri';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nyandarua' JOIN (SELECT 'Karau' AS nm, 'karau' AS nn UNION ALL SELECT 'Kanjuiri Ridge' AS nm, 'kanjuiri ridge' AS nn UNION ALL SELECT 'Mirangine' AS nm, 'mirangine' AS nn UNION ALL SELECT 'Kaimbaga' AS nm, 'kaimbaga' AS nn UNION ALL SELECT 'Rurii' AS nm, 'rurii' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='ol kalou';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nyandarua' JOIN (SELECT 'Gathanji' AS nm, 'gathanji' AS nn UNION ALL SELECT 'Gatimu' AS nm, 'gatimu' AS nn UNION ALL SELECT 'Weru' AS nm, 'weru' AS nn UNION ALL SELECT 'Charagita' AS nm, 'charagita' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='ol jorok';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nyandarua' JOIN (SELECT 'Leshau Pondo' AS nm, 'leshau pondo' AS nn UNION ALL SELECT 'Kiriita' AS nm, 'kiriita' AS nn UNION ALL SELECT 'Central' AS nm, 'central' AS nn UNION ALL SELECT 'Shamata' AS nm, 'shamata' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='ndaragwa';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nyeri' JOIN (SELECT 'Dedan Kimanthi' AS nm, 'dedan kimanthi' AS nn UNION ALL SELECT 'Wamagana' AS nm, 'wamagana' AS nn UNION ALL SELECT 'Aguthi/Gaaki' AS nm, 'aguthi/gaaki' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='tetu';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nyeri' JOIN (SELECT 'Mweiga' AS nm, 'mweiga' AS nn UNION ALL SELECT 'Naromoru Kiamathaga' AS nm, 'naromoru kiamathaga' AS nn UNION ALL SELECT 'Mwiyogo/Endarasha' AS nm, 'mwiyogo/endarasha' AS nn UNION ALL SELECT 'Mugunda' AS nm, 'mugunda' AS nn UNION ALL SELECT 'Gatarakwa' AS nm, 'gatarakwa' AS nn UNION ALL SELECT 'Thegu River' AS nm, 'thegu river' AS nn UNION ALL SELECT 'Kabaru' AS nm, 'kabaru' AS nn UNION ALL SELECT 'Gakawa' AS nm, 'gakawa' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kieni';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nyeri' JOIN (SELECT 'Ruguru' AS nm, 'ruguru' AS nn UNION ALL SELECT 'Magutu' AS nm, 'magutu' AS nn UNION ALL SELECT 'Iriaini' AS nm, 'iriaini' AS nn UNION ALL SELECT 'Konyu' AS nm, 'konyu' AS nn UNION ALL SELECT 'Kirimukuyu' AS nm, 'kirimukuyu' AS nn UNION ALL SELECT 'Karatina Town' AS nm, 'karatina town' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='mathira';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nyeri' JOIN (SELECT 'Mahiga' AS nm, 'mahiga' AS nn UNION ALL SELECT 'Iria-ini' AS nm, 'iria-ini' AS nn UNION ALL SELECT 'Chinga' AS nm, 'chinga' AS nn UNION ALL SELECT 'Karima' AS nm, 'karima' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='othaya';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nyeri' JOIN (SELECT 'Gikondi' AS nm, 'gikondi' AS nn UNION ALL SELECT 'Rugi' AS nm, 'rugi' AS nn UNION ALL SELECT 'Mukurwe-ini West' AS nm, 'mukurwe-ini west' AS nn UNION ALL SELECT 'Mukurwe-ini Central' AS nm, 'mukurwe-ini central' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='mukurweini';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nyeri' JOIN (SELECT 'Kiganjo/Mathari' AS nm, 'kiganjo/mathari' AS nn UNION ALL SELECT 'Rware' AS nm, 'rware' AS nn UNION ALL SELECT 'Gatitu/Muruguru' AS nm, 'gatitu/muruguru' AS nn UNION ALL SELECT 'Ruring''u' AS nm, 'ruring''u' AS nn UNION ALL SELECT 'Kamakwa/Mukaro' AS nm, 'kamakwa/mukaro' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='nyeri town';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kirinyaga' JOIN (SELECT 'Mutithi' AS nm, 'mutithi' AS nn UNION ALL SELECT 'Kangai' AS nm, 'kangai' AS nn UNION ALL SELECT 'Thiba' AS nm, 'thiba' AS nn UNION ALL SELECT 'Wamumu' AS nm, 'wamumu' AS nn UNION ALL SELECT 'Nyangati' AS nm, 'nyangati' AS nn UNION ALL SELECT 'Murinduko' AS nm, 'murinduko' AS nn UNION ALL SELECT 'Gathigiriri' AS nm, 'gathigiriri' AS nn UNION ALL SELECT 'Tebere' AS nm, 'tebere' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='mwea';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kirinyaga' JOIN (SELECT 'Kabare' AS nm, 'kabare' AS nn UNION ALL SELECT 'Baragwi' AS nm, 'baragwi' AS nn UNION ALL SELECT 'Njukiini' AS nm, 'njukiini' AS nn UNION ALL SELECT 'Ngariama' AS nm, 'ngariama' AS nn UNION ALL SELECT 'Karumandi' AS nm, 'karumandi' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='gichugu';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kirinyaga' JOIN (SELECT 'Mukure' AS nm, 'mukure' AS nn UNION ALL SELECT 'Kiine' AS nm, 'kiine' AS nn UNION ALL SELECT 'Kariti' AS nm, 'kariti' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='ndia';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kirinyaga' JOIN (SELECT 'Mutira' AS nm, 'mutira' AS nn UNION ALL SELECT 'Kanyeki-ini' AS nm, 'kanyeki-ini' AS nn UNION ALL SELECT 'Kerugoya' AS nm, 'kerugoya' AS nn UNION ALL SELECT 'Inoi' AS nm, 'inoi' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kirinyaga central';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='muranga' JOIN (SELECT 'Kanyenyaini' AS nm, 'kanyenyaini' AS nn UNION ALL SELECT 'Muguru' AS nm, 'muguru' AS nn UNION ALL SELECT 'Rwathia' AS nm, 'rwathia' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kangema';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='muranga' JOIN (SELECT 'Gitugi' AS nm, 'gitugi' AS nn UNION ALL SELECT 'Kiru' AS nm, 'kiru' AS nn UNION ALL SELECT 'Kamacharia' AS nm, 'kamacharia' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='mathioya';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='muranga' JOIN (SELECT 'Wangu' AS nm, 'wangu' AS nn UNION ALL SELECT 'Mugoiri' AS nm, 'mugoiri' AS nn UNION ALL SELECT 'Mbiri' AS nm, 'mbiri' AS nn UNION ALL SELECT 'Township' AS nm, 'township' AS nn UNION ALL SELECT 'Murarandia' AS nm, 'murarandia' AS nn UNION ALL SELECT 'Gaturi' AS nm, 'gaturi' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kiharu';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='muranga' JOIN (SELECT 'Kahumbu' AS nm, 'kahumbu' AS nn UNION ALL SELECT 'Muthithi' AS nm, 'muthithi' AS nn UNION ALL SELECT 'Kigumo' AS nm, 'kigumo' AS nn UNION ALL SELECT 'Kangari' AS nm, 'kangari' AS nn UNION ALL SELECT 'Kinyona' AS nm, 'kinyona' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kigumo';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='muranga' JOIN (SELECT 'Kimorori/Wempa' AS nm, 'kimorori/wempa' AS nn UNION ALL SELECT 'Makuyu' AS nm, 'makuyu' AS nn UNION ALL SELECT 'Kambiti' AS nm, 'kambiti' AS nn UNION ALL SELECT 'Kamahuha' AS nm, 'kamahuha' AS nn UNION ALL SELECT 'Ichagaki' AS nm, 'ichagaki' AS nn UNION ALL SELECT 'Nginda' AS nm, 'nginda' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='maragwa';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='muranga' JOIN (SELECT 'Ng''araria' AS nm, 'ng''araria' AS nn UNION ALL SELECT 'Muruka' AS nm, 'muruka' AS nn UNION ALL SELECT 'Kagundu-ini' AS nm, 'kagundu-ini' AS nn UNION ALL SELECT 'Gaichanjiru' AS nm, 'gaichanjiru' AS nn UNION ALL SELECT 'Ithiru' AS nm, 'ithiru' AS nn UNION ALL SELECT 'Ruchu' AS nm, 'ruchu' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kandara';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='muranga' JOIN (SELECT 'Ithanga' AS nm, 'ithanga' AS nn UNION ALL SELECT 'Kakuzi/Mitubiri' AS nm, 'kakuzi/mitubiri' AS nn UNION ALL SELECT 'Mugumo-ini' AS nm, 'mugumo-ini' AS nn UNION ALL SELECT 'Kihumbu-ini' AS nm, 'kihumbu-ini' AS nn UNION ALL SELECT 'Gatanga' AS nm, 'gatanga' AS nn UNION ALL SELECT 'Kariara' AS nm, 'kariara' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='gatanga';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kiambu' JOIN (SELECT 'Kiamwangi' AS nm, 'kiamwangi' AS nn UNION ALL SELECT 'Kiganjo' AS nm, 'kiganjo' AS nn UNION ALL SELECT 'Ndarugu' AS nm, 'ndarugu' AS nn UNION ALL SELECT 'Ngenda' AS nm, 'ngenda' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='gatundu south';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kiambu' JOIN (SELECT 'Gituamba' AS nm, 'gituamba' AS nn UNION ALL SELECT 'Githobokoni' AS nm, 'githobokoni' AS nn UNION ALL SELECT 'Chania' AS nm, 'chania' AS nn UNION ALL SELECT 'Mang''u' AS nm, 'mang''u' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='gatundu north';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kiambu' JOIN (SELECT 'Murera' AS nm, 'murera' AS nn UNION ALL SELECT 'Theta' AS nm, 'theta' AS nn UNION ALL SELECT 'Juja' AS nm, 'juja' AS nn UNION ALL SELECT 'Witeithie' AS nm, 'witeithie' AS nn UNION ALL SELECT 'Kalimoni' AS nm, 'kalimoni' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='juja';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kiambu' JOIN (SELECT 'Township' AS nm, 'township' AS nn UNION ALL SELECT 'Kamenu' AS nm, 'kamenu' AS nn UNION ALL SELECT 'Hospital' AS nm, 'hospital' AS nn UNION ALL SELECT 'Gatuanyaga' AS nm, 'gatuanyaga' AS nn UNION ALL SELECT 'Ngoliba' AS nm, 'ngoliba' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='thika town';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kiambu' JOIN (SELECT 'Gitothua' AS nm, 'gitothua' AS nn UNION ALL SELECT 'Biashara' AS nm, 'biashara' AS nn UNION ALL SELECT 'Gatongora' AS nm, 'gatongora' AS nn UNION ALL SELECT 'Kahawa Sukari' AS nm, 'kahawa sukari' AS nn UNION ALL SELECT 'Kahawa Wendani' AS nm, 'kahawa wendani' AS nn UNION ALL SELECT 'Kiuu' AS nm, 'kiuu' AS nn UNION ALL SELECT 'Mwiki' AS nm, 'mwiki' AS nn UNION ALL SELECT 'Mwihoko' AS nm, 'mwihoko' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='ruiru';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kiambu' JOIN (SELECT 'Githunguri' AS nm, 'githunguri' AS nn UNION ALL SELECT 'Githiga' AS nm, 'githiga' AS nn UNION ALL SELECT 'Ikinu' AS nm, 'ikinu' AS nn UNION ALL SELECT 'Ngewa' AS nm, 'ngewa' AS nn UNION ALL SELECT 'Komothai' AS nm, 'komothai' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='githunguri';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kiambu' JOIN (SELECT 'Ting''ang''a' AS nm, 'ting''ang''a' AS nn UNION ALL SELECT 'Ndumberi' AS nm, 'ndumberi' AS nn UNION ALL SELECT 'Riabai' AS nm, 'riabai' AS nn UNION ALL SELECT 'Township' AS nm, 'township' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kiambu';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kiambu' JOIN (SELECT 'Cianda' AS nm, 'cianda' AS nn UNION ALL SELECT 'Karuri' AS nm, 'karuri' AS nn UNION ALL SELECT 'Ndenderu' AS nm, 'ndenderu' AS nn UNION ALL SELECT 'Muchatha' AS nm, 'muchatha' AS nn UNION ALL SELECT 'Kihara' AS nm, 'kihara' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kiambaa';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kiambu' JOIN (SELECT 'Gitaru' AS nm, 'gitaru' AS nn UNION ALL SELECT 'Muguga' AS nm, 'muguga' AS nn UNION ALL SELECT 'Nyadhuna' AS nm, 'nyadhuna' AS nn UNION ALL SELECT 'Kabete' AS nm, 'kabete' AS nn UNION ALL SELECT 'Uthiru' AS nm, 'uthiru' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kabete';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kiambu' JOIN (SELECT 'Karai' AS nm, 'karai' AS nn UNION ALL SELECT 'Nachu' AS nm, 'nachu' AS nn UNION ALL SELECT 'Sigona' AS nm, 'sigona' AS nn UNION ALL SELECT 'Kikuyu' AS nm, 'kikuyu' AS nn UNION ALL SELECT 'Kinoo' AS nm, 'kinoo' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kikuyu';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kiambu' JOIN (SELECT 'Bibirioni' AS nm, 'bibirioni' AS nn UNION ALL SELECT 'Limuru Central' AS nm, 'limuru central' AS nn UNION ALL SELECT 'Ndeiya' AS nm, 'ndeiya' AS nn UNION ALL SELECT 'Limuru East' AS nm, 'limuru east' AS nn UNION ALL SELECT 'Ngecha Tigoni' AS nm, 'ngecha tigoni' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='limuru';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kiambu' JOIN (SELECT 'Kinale' AS nm, 'kinale' AS nn UNION ALL SELECT 'Kijabe' AS nm, 'kijabe' AS nn UNION ALL SELECT 'Nyanduma' AS nm, 'nyanduma' AS nn UNION ALL SELECT 'Kamburu' AS nm, 'kamburu' AS nn UNION ALL SELECT 'Lari/Kirenga' AS nm, 'lari/kirenga' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='lari';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='turkana' JOIN (SELECT 'Kaeris' AS nm, 'kaeris' AS nn UNION ALL SELECT 'Lake Zone' AS nm, 'lake zone' AS nn UNION ALL SELECT 'Lapur' AS nm, 'lapur' AS nn UNION ALL SELECT 'Kaaleng/Kaikor' AS nm, 'kaaleng/kaikor' AS nn UNION ALL SELECT 'Kibish' AS nm, 'kibish' AS nn UNION ALL SELECT 'Nakalale' AS nm, 'nakalale' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='turkana north';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='turkana' JOIN (SELECT 'Kakuma' AS nm, 'kakuma' AS nn UNION ALL SELECT 'Lopur' AS nm, 'lopur' AS nn UNION ALL SELECT 'Letea' AS nm, 'letea' AS nn UNION ALL SELECT 'Songot' AS nm, 'songot' AS nn UNION ALL SELECT 'Kalobeyei' AS nm, 'kalobeyei' AS nn UNION ALL SELECT 'Lokichoggio' AS nm, 'lokichoggio' AS nn UNION ALL SELECT 'Nanaam' AS nm, 'nanaam' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='turkana west';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='turkana' JOIN (SELECT 'Kerio Delta' AS nm, 'kerio delta' AS nn UNION ALL SELECT 'Kang''atotha' AS nm, 'kang''atotha' AS nn UNION ALL SELECT 'Kalokol' AS nm, 'kalokol' AS nn UNION ALL SELECT 'Lodwar Township' AS nm, 'lodwar township' AS nn UNION ALL SELECT 'Kanamkemer' AS nm, 'kanamkemer' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='turkana central';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='turkana' JOIN (SELECT 'Kotaruk/Lobei' AS nm, 'kotaruk/lobei' AS nn UNION ALL SELECT 'Turkwel' AS nm, 'turkwel' AS nn UNION ALL SELECT 'Loima' AS nm, 'loima' AS nn UNION ALL SELECT 'Lokiriama/Lorengippi' AS nm, 'lokiriama/lorengippi' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='loima';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='turkana' JOIN (SELECT 'Kaputir' AS nm, 'kaputir' AS nn UNION ALL SELECT 'Katilu' AS nm, 'katilu' AS nn UNION ALL SELECT 'Lobokat' AS nm, 'lobokat' AS nn UNION ALL SELECT 'Kalapata' AS nm, 'kalapata' AS nn UNION ALL SELECT 'Lokichar' AS nm, 'lokichar' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='turkana south';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='turkana' JOIN (SELECT 'Kapedo/Napeitom' AS nm, 'kapedo/napeitom' AS nn UNION ALL SELECT 'Katilia' AS nm, 'katilia' AS nn UNION ALL SELECT 'Lokori/Kochodin' AS nm, 'lokori/kochodin' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='turkana east';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='west pokot' JOIN (SELECT 'Riwo' AS nm, 'riwo' AS nn UNION ALL SELECT 'Kapenguria' AS nm, 'kapenguria' AS nn UNION ALL SELECT 'Mnagei' AS nm, 'mnagei' AS nn UNION ALL SELECT 'Siyoi' AS nm, 'siyoi' AS nn UNION ALL SELECT 'Endugh' AS nm, 'endugh' AS nn UNION ALL SELECT 'Sook' AS nm, 'sook' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kapenguria';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='west pokot' JOIN (SELECT 'Sekerr' AS nm, 'sekerr' AS nn UNION ALL SELECT 'Masool' AS nm, 'masool' AS nn UNION ALL SELECT 'Lomut' AS nm, 'lomut' AS nn UNION ALL SELECT 'Weiwei' AS nm, 'weiwei' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='sigor';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='west pokot' JOIN (SELECT 'Suam' AS nm, 'suam' AS nn UNION ALL SELECT 'Kodich' AS nm, 'kodich' AS nn UNION ALL SELECT 'Kapckok' AS nm, 'kapckok' AS nn UNION ALL SELECT 'Kasei' AS nm, 'kasei' AS nn UNION ALL SELECT 'Kiwawa' AS nm, 'kiwawa' AS nn UNION ALL SELECT 'Alale' AS nm, 'alale' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kacheliba';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='west pokot' JOIN (SELECT 'Chepareria' AS nm, 'chepareria' AS nn UNION ALL SELECT 'Batei' AS nm, 'batei' AS nn UNION ALL SELECT 'Lelan' AS nm, 'lelan' AS nn UNION ALL SELECT 'Tapach' AS nm, 'tapach' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='pokot south';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='samburu' JOIN (SELECT 'Lodokejek' AS nm, 'lodokejek' AS nn UNION ALL SELECT 'Suguta Marmar' AS nm, 'suguta marmar' AS nn UNION ALL SELECT 'Maralal' AS nm, 'maralal' AS nn UNION ALL SELECT 'Loosuk' AS nm, 'loosuk' AS nn UNION ALL SELECT 'Poro' AS nm, 'poro' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='samburu west';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='samburu' JOIN (SELECT 'El-Barta' AS nm, 'el-barta' AS nn UNION ALL SELECT 'Nachola' AS nm, 'nachola' AS nn UNION ALL SELECT 'Ndoto' AS nm, 'ndoto' AS nn UNION ALL SELECT 'Nyiro' AS nm, 'nyiro' AS nn UNION ALL SELECT 'Angata Nanyokie' AS nm, 'angata nanyokie' AS nn UNION ALL SELECT 'Baawa' AS nm, 'baawa' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='samburu north';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='samburu' JOIN (SELECT 'Waso' AS nm, 'waso' AS nn UNION ALL SELECT 'Wamba West' AS nm, 'wamba west' AS nn UNION ALL SELECT 'Wamba East' AS nm, 'wamba east' AS nn UNION ALL SELECT 'Wamba North' AS nm, 'wamba north' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='samburu east';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='trans nzoia' JOIN (SELECT 'Kapomboi' AS nm, 'kapomboi' AS nn UNION ALL SELECT 'Kwanza' AS nm, 'kwanza' AS nn UNION ALL SELECT 'Keiyo' AS nm, 'keiyo' AS nn UNION ALL SELECT 'Bidii' AS nm, 'bidii' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kwanza';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='trans nzoia' JOIN (SELECT 'Chepchoina' AS nm, 'chepchoina' AS nn UNION ALL SELECT 'Endebess' AS nm, 'endebess' AS nn UNION ALL SELECT 'Matumbei' AS nm, 'matumbei' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='endebess';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='trans nzoia' JOIN (SELECT 'Kinyoro' AS nm, 'kinyoro' AS nn UNION ALL SELECT 'Matisi' AS nm, 'matisi' AS nn UNION ALL SELECT 'Tuwani' AS nm, 'tuwani' AS nn UNION ALL SELECT 'Saboti' AS nm, 'saboti' AS nn UNION ALL SELECT 'Machewa' AS nm, 'machewa' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='saboti';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='trans nzoia' JOIN (SELECT 'Kiminini' AS nm, 'kiminini' AS nn UNION ALL SELECT 'Waitaluk' AS nm, 'waitaluk' AS nn UNION ALL SELECT 'Sirende' AS nm, 'sirende' AS nn UNION ALL SELECT 'Hospital' AS nm, 'hospital' AS nn UNION ALL SELECT 'Sikhendu' AS nm, 'sikhendu' AS nn UNION ALL SELECT 'Nabiswa' AS nm, 'nabiswa' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kiminini';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='trans nzoia' JOIN (SELECT 'Sinyerere' AS nm, 'sinyerere' AS nn UNION ALL SELECT 'Makutano' AS nm, 'makutano' AS nn UNION ALL SELECT 'Kaplamai' AS nm, 'kaplamai' AS nn UNION ALL SELECT 'Motosiet' AS nm, 'motosiet' AS nn UNION ALL SELECT 'Cherangany/Suwerwa' AS nm, 'cherangany/suwerwa' AS nn UNION ALL SELECT 'Chepsiro/Kiptoror' AS nm, 'chepsiro/kiptoror' AS nn UNION ALL SELECT 'Sitatunga' AS nm, 'sitatunga' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='cherangany';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='uasin gishu' JOIN (SELECT 'Moi''s Bridge' AS nm, 'moi''s bridge' AS nn UNION ALL SELECT 'Kapkures' AS nm, 'kapkures' AS nn UNION ALL SELECT 'Ziwa' AS nm, 'ziwa' AS nn UNION ALL SELECT 'Segero/Barsombe' AS nm, 'segero/barsombe' AS nn UNION ALL SELECT 'Kipsomba' AS nm, 'kipsomba' AS nn UNION ALL SELECT 'Soy' AS nm, 'soy' AS nn UNION ALL SELECT 'Kuinet/Kapsuswa' AS nm, 'kuinet/kapsuswa' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='soy';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='uasin gishu' JOIN (SELECT 'Ngenyilel' AS nm, 'ngenyilel' AS nn UNION ALL SELECT 'Tapsagoi' AS nm, 'tapsagoi' AS nn UNION ALL SELECT 'Kamagut' AS nm, 'kamagut' AS nn UNION ALL SELECT 'Kiplombe' AS nm, 'kiplombe' AS nn UNION ALL SELECT 'Kapsaos' AS nm, 'kapsaos' AS nn UNION ALL SELECT 'Huruma' AS nm, 'huruma' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='turbo';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='uasin gishu' JOIN (SELECT 'Tembelio' AS nm, 'tembelio' AS nn UNION ALL SELECT 'Sergoit' AS nm, 'sergoit' AS nn UNION ALL SELECT 'Karuna/Meibeki' AS nm, 'karuna/meibeki' AS nn UNION ALL SELECT 'Moiben' AS nm, 'moiben' AS nn UNION ALL SELECT 'Kimumu' AS nm, 'kimumu' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='moiben';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='uasin gishu' JOIN (SELECT 'Kapsoya' AS nm, 'kapsoya' AS nn UNION ALL SELECT 'Kaptagat' AS nm, 'kaptagat' AS nn UNION ALL SELECT 'Ainabkoi/Olare' AS nm, 'ainabkoi/olare' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='ainabkoi';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='uasin gishu' JOIN (SELECT 'Simat/Kapseret' AS nm, 'simat/kapseret' AS nn UNION ALL SELECT 'Kipkenyo' AS nm, 'kipkenyo' AS nn UNION ALL SELECT 'Ngeria' AS nm, 'ngeria' AS nn UNION ALL SELECT 'Megun' AS nm, 'megun' AS nn UNION ALL SELECT 'Langas' AS nm, 'langas' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kapseret';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='uasin gishu' JOIN (SELECT 'Racecourse' AS nm, 'racecourse' AS nn UNION ALL SELECT 'Cheptiret/Kipchamo' AS nm, 'cheptiret/kipchamo' AS nn UNION ALL SELECT 'Tulwet/Chuiyat' AS nm, 'tulwet/chuiyat' AS nn UNION ALL SELECT 'Tarakwa' AS nm, 'tarakwa' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kesses';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='elgeyo-marakwet' JOIN (SELECT 'Kapyego' AS nm, 'kapyego' AS nn UNION ALL SELECT 'Sambirir' AS nm, 'sambirir' AS nn UNION ALL SELECT 'Endo' AS nm, 'endo' AS nn UNION ALL SELECT 'Embobut/Embulot' AS nm, 'embobut/embulot' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='marakwet east';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='elgeyo-marakwet' JOIN (SELECT 'Lelan' AS nm, 'lelan' AS nn UNION ALL SELECT 'Sengwer' AS nm, 'sengwer' AS nn UNION ALL SELECT 'Cherang''any/Chebororwa' AS nm, 'cherang''any/chebororwa' AS nn UNION ALL SELECT 'Moiben/Kuserwo' AS nm, 'moiben/kuserwo' AS nn UNION ALL SELECT 'Kapsowar' AS nm, 'kapsowar' AS nn UNION ALL SELECT 'Arror' AS nm, 'arror' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='marakwet west';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='elgeyo-marakwet' JOIN (SELECT 'Emsoo' AS nm, 'emsoo' AS nn UNION ALL SELECT 'Kamariny' AS nm, 'kamariny' AS nn UNION ALL SELECT 'Kapchemutwa' AS nm, 'kapchemutwa' AS nn UNION ALL SELECT 'Tambach' AS nm, 'tambach' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='keiyo north';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='elgeyo-marakwet' JOIN (SELECT 'Kaptarakwa' AS nm, 'kaptarakwa' AS nn UNION ALL SELECT 'Chepkorio' AS nm, 'chepkorio' AS nn UNION ALL SELECT 'Soy North' AS nm, 'soy north' AS nn UNION ALL SELECT 'Soy South' AS nm, 'soy south' AS nn UNION ALL SELECT 'Kabiemit' AS nm, 'kabiemit' AS nn UNION ALL SELECT 'Metkei' AS nm, 'metkei' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='keiyo south';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nandi' JOIN (SELECT 'Songhor/Soba' AS nm, 'songhor/soba' AS nn UNION ALL SELECT 'Tindiret' AS nm, 'tindiret' AS nn UNION ALL SELECT 'Chemelil/Chemase' AS nm, 'chemelil/chemase' AS nn UNION ALL SELECT 'Kapsimotwo' AS nm, 'kapsimotwo' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='tinderet';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nandi' JOIN (SELECT 'Kabwareng' AS nm, 'kabwareng' AS nn UNION ALL SELECT 'Terik' AS nm, 'terik' AS nn UNION ALL SELECT 'Kemeloi-Maraba' AS nm, 'kemeloi-maraba' AS nn UNION ALL SELECT 'Kobujoi' AS nm, 'kobujoi' AS nn UNION ALL SELECT 'Kaptumo-Kaboi' AS nm, 'kaptumo-kaboi' AS nn UNION ALL SELECT 'Koyo-Ndurio' AS nm, 'koyo-ndurio' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='aldai';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nandi' JOIN (SELECT 'Nandi Hills' AS nm, 'nandi hills' AS nn UNION ALL SELECT 'Chepkunyuk' AS nm, 'chepkunyuk' AS nn UNION ALL SELECT 'Ol''lessos' AS nm, 'ol''lessos' AS nn UNION ALL SELECT 'Kapchorua' AS nm, 'kapchorua' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='nandi hills';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nandi' JOIN (SELECT 'Chemundu/Kapng''etuny' AS nm, 'chemundu/kapng''etuny' AS nn UNION ALL SELECT 'Kosirai' AS nm, 'kosirai' AS nn UNION ALL SELECT 'Lelmokwo/Ngechek' AS nm, 'lelmokwo/ngechek' AS nn UNION ALL SELECT 'Kaptel/Kamoiywo' AS nm, 'kaptel/kamoiywo' AS nn UNION ALL SELECT 'Kiptuya' AS nm, 'kiptuya' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='chesumei';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nandi' JOIN (SELECT 'Chepkumia' AS nm, 'chepkumia' AS nn UNION ALL SELECT 'Kapkangani' AS nm, 'kapkangani' AS nn UNION ALL SELECT 'Kapsabet' AS nm, 'kapsabet' AS nn UNION ALL SELECT 'Kilibwoni' AS nm, 'kilibwoni' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='emgwen';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nandi' JOIN (SELECT 'Chepterwai' AS nm, 'chepterwai' AS nn UNION ALL SELECT 'Kipkaren' AS nm, 'kipkaren' AS nn UNION ALL SELECT 'Kurgung/Surungai' AS nm, 'kurgung/surungai' AS nn UNION ALL SELECT 'Kabiyet' AS nm, 'kabiyet' AS nn UNION ALL SELECT 'Ndalat' AS nm, 'ndalat' AS nn UNION ALL SELECT 'Kabisaga' AS nm, 'kabisaga' AS nn UNION ALL SELECT 'Sangalo/Kebulonik' AS nm, 'sangalo/kebulonik' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='mosop';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='baringo' JOIN (SELECT 'Tirioko' AS nm, 'tirioko' AS nn UNION ALL SELECT 'Kolowa' AS nm, 'kolowa' AS nn UNION ALL SELECT 'Ribkwo' AS nm, 'ribkwo' AS nn UNION ALL SELECT 'Silale' AS nm, 'silale' AS nn UNION ALL SELECT 'Loiyamorock' AS nm, 'loiyamorock' AS nn UNION ALL SELECT 'Tangulbei/Korossi' AS nm, 'tangulbei/korossi' AS nn UNION ALL SELECT 'Churo/Amaya' AS nm, 'churo/amaya' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='tiaty';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='baringo' JOIN (SELECT 'Barwessa' AS nm, 'barwessa' AS nn UNION ALL SELECT 'Kabartonjo' AS nm, 'kabartonjo' AS nn UNION ALL SELECT 'Saimo/Kipsaraman' AS nm, 'saimo/kipsaraman' AS nn UNION ALL SELECT 'Saimo/Soi' AS nm, 'saimo/soi' AS nn UNION ALL SELECT 'Bartabwa' AS nm, 'bartabwa' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='baringo north';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='baringo' JOIN (SELECT 'Kabarnet' AS nm, 'kabarnet' AS nn UNION ALL SELECT 'Sacho' AS nm, 'sacho' AS nn UNION ALL SELECT 'Tenges' AS nm, 'tenges' AS nn UNION ALL SELECT 'Ewalel Chapchap' AS nm, 'ewalel chapchap' AS nn UNION ALL SELECT 'Kapropita' AS nm, 'kapropita' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='baringo central';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='baringo' JOIN (SELECT 'Marigat' AS nm, 'marigat' AS nn UNION ALL SELECT 'Ilchamus' AS nm, 'ilchamus' AS nn UNION ALL SELECT 'Mochongoi' AS nm, 'mochongoi' AS nn UNION ALL SELECT 'Mukutani' AS nm, 'mukutani' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='baringo south';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='baringo' JOIN (SELECT 'Mogotio' AS nm, 'mogotio' AS nn UNION ALL SELECT 'Emining' AS nm, 'emining' AS nn UNION ALL SELECT 'Kisanana' AS nm, 'kisanana' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='mogotio';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='baringo' JOIN (SELECT 'Lembus' AS nm, 'lembus' AS nn UNION ALL SELECT 'Lembus Kwen' AS nm, 'lembus kwen' AS nn UNION ALL SELECT 'Ravine' AS nm, 'ravine' AS nn UNION ALL SELECT 'Mumberes/Maji Mazuri' AS nm, 'mumberes/maji mazuri' AS nn UNION ALL SELECT 'Lembus/Perkerra' AS nm, 'lembus/perkerra' AS nn UNION ALL SELECT 'Koibatek' AS nm, 'koibatek' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='eldama ravine';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='laikipia' JOIN (SELECT 'Olmoran' AS nm, 'olmoran' AS nn UNION ALL SELECT 'Rumuruti Township' AS nm, 'rumuruti township' AS nn UNION ALL SELECT 'Kinamba' AS nm, 'kinamba' AS nn UNION ALL SELECT 'Marmanet' AS nm, 'marmanet' AS nn UNION ALL SELECT 'Igwamiti' AS nm, 'igwamiti' AS nn UNION ALL SELECT 'Salama' AS nm, 'salama' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='laikipia west';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='laikipia' JOIN (SELECT 'Ngobit' AS nm, 'ngobit' AS nn UNION ALL SELECT 'Tigithi' AS nm, 'tigithi' AS nn UNION ALL SELECT 'Thingithu' AS nm, 'thingithu' AS nn UNION ALL SELECT 'Nanyuki' AS nm, 'nanyuki' AS nn UNION ALL SELECT 'Umande' AS nm, 'umande' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='laikipia east';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='laikipia' JOIN (SELECT 'Sosian' AS nm, 'sosian' AS nn UNION ALL SELECT 'Segera' AS nm, 'segera' AS nn UNION ALL SELECT 'Mukogondo West' AS nm, 'mukogondo west' AS nn UNION ALL SELECT 'Mukogondo East' AS nm, 'mukogondo east' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='laikipia north';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nakuru' JOIN (SELECT 'Mariashoni' AS nm, 'mariashoni' AS nn UNION ALL SELECT 'Elburgon' AS nm, 'elburgon' AS nn UNION ALL SELECT 'Turi' AS nm, 'turi' AS nn UNION ALL SELECT 'Molo' AS nm, 'molo' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='molo';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nakuru' JOIN (SELECT 'Maunarok' AS nm, 'maunarok' AS nn UNION ALL SELECT 'Mauche' AS nm, 'mauche' AS nn UNION ALL SELECT 'Kihingo' AS nm, 'kihingo' AS nn UNION ALL SELECT 'Nessuit' AS nm, 'nessuit' AS nn UNION ALL SELECT 'Lare' AS nm, 'lare' AS nn UNION ALL SELECT 'Njoro' AS nm, 'njoro' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='njoro';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nakuru' JOIN (SELECT 'Biashara' AS nm, 'biashara' AS nn UNION ALL SELECT 'Hells Gate' AS nm, 'hells gate' AS nn UNION ALL SELECT 'Lakeview' AS nm, 'lakeview' AS nn UNION ALL SELECT 'Maai-Mahiu' AS nm, 'maai-mahiu' AS nn UNION ALL SELECT 'Maiella' AS nm, 'maiella' AS nn UNION ALL SELECT 'Olkaria' AS nm, 'olkaria' AS nn UNION ALL SELECT 'Naivasha East' AS nm, 'naivasha east' AS nn UNION ALL SELECT 'Viwandani' AS nm, 'viwandani' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='naivasha';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nakuru' JOIN (SELECT 'Gilgil' AS nm, 'gilgil' AS nn UNION ALL SELECT 'Elementaita' AS nm, 'elementaita' AS nn UNION ALL SELECT 'Mbaruk/Eburu' AS nm, 'mbaruk/eburu' AS nn UNION ALL SELECT 'Malewa West' AS nm, 'malewa west' AS nn UNION ALL SELECT 'Murindati' AS nm, 'murindati' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='gilgil';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nakuru' JOIN (SELECT 'Amalo' AS nm, 'amalo' AS nn UNION ALL SELECT 'Keringet' AS nm, 'keringet' AS nn UNION ALL SELECT 'Kiptagich' AS nm, 'kiptagich' AS nn UNION ALL SELECT 'Tinet' AS nm, 'tinet' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kuresoi south';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nakuru' JOIN (SELECT 'Kiptororo' AS nm, 'kiptororo' AS nn UNION ALL SELECT 'Nyota' AS nm, 'nyota' AS nn UNION ALL SELECT 'Sirikwa' AS nm, 'sirikwa' AS nn UNION ALL SELECT 'Kamara' AS nm, 'kamara' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kuresoi north';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nakuru' JOIN (SELECT 'Subukia' AS nm, 'subukia' AS nn UNION ALL SELECT 'Waseges' AS nm, 'waseges' AS nn UNION ALL SELECT 'Kabazi' AS nm, 'kabazi' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='subukia';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nakuru' JOIN (SELECT 'Menengai West' AS nm, 'menengai west' AS nn UNION ALL SELECT 'Soin' AS nm, 'soin' AS nn UNION ALL SELECT 'Visoi' AS nm, 'visoi' AS nn UNION ALL SELECT 'Mosop' AS nm, 'mosop' AS nn UNION ALL SELECT 'Solai' AS nm, 'solai' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='rongai';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nakuru' JOIN (SELECT 'Dundori' AS nm, 'dundori' AS nn UNION ALL SELECT 'Kabatini' AS nm, 'kabatini' AS nn UNION ALL SELECT 'Kiamaina' AS nm, 'kiamaina' AS nn UNION ALL SELECT 'Lanet/Umoja' AS nm, 'lanet/umoja' AS nn UNION ALL SELECT 'Bahati' AS nm, 'bahati' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='bahati';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nakuru' JOIN (SELECT 'Barut' AS nm, 'barut' AS nn UNION ALL SELECT 'London' AS nm, 'london' AS nn UNION ALL SELECT 'Kaptembwo' AS nm, 'kaptembwo' AS nn UNION ALL SELECT 'Kapkures' AS nm, 'kapkures' AS nn UNION ALL SELECT 'Rhoda' AS nm, 'rhoda' AS nn UNION ALL SELECT 'Shaabab' AS nm, 'shaabab' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='nakuru town west';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nakuru' JOIN (SELECT 'Biashara' AS nm, 'biashara' AS nn UNION ALL SELECT 'Kivumbini' AS nm, 'kivumbini' AS nn UNION ALL SELECT 'Flamingo' AS nm, 'flamingo' AS nn UNION ALL SELECT 'Menengai' AS nm, 'menengai' AS nn UNION ALL SELECT 'Nakuru East' AS nm, 'nakuru east' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='nakuru town east';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='narok' JOIN (SELECT 'Kilgoris Central' AS nm, 'kilgoris central' AS nn UNION ALL SELECT 'Keyian' AS nm, 'keyian' AS nn UNION ALL SELECT 'Angata Barikoi' AS nm, 'angata barikoi' AS nn UNION ALL SELECT 'Shankoe' AS nm, 'shankoe' AS nn UNION ALL SELECT 'Kimintet' AS nm, 'kimintet' AS nn UNION ALL SELECT 'Lolgorian' AS nm, 'lolgorian' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kilgoris';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='narok' JOIN (SELECT 'Ilkerin' AS nm, 'ilkerin' AS nn UNION ALL SELECT 'Ololmasani' AS nm, 'ololmasani' AS nn UNION ALL SELECT 'Mogondo' AS nm, 'mogondo' AS nn UNION ALL SELECT 'Kapsasian' AS nm, 'kapsasian' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='emurua dikirr';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='narok' JOIN (SELECT 'Olpusimoru' AS nm, 'olpusimoru' AS nn UNION ALL SELECT 'Olokurto' AS nm, 'olokurto' AS nn UNION ALL SELECT 'Narok Town' AS nm, 'narok town' AS nn UNION ALL SELECT 'Nkareta' AS nm, 'nkareta' AS nn UNION ALL SELECT 'Olorropil' AS nm, 'olorropil' AS nn UNION ALL SELECT 'Melili' AS nm, 'melili' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='narok north';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='narok' JOIN (SELECT 'Mosiro' AS nm, 'mosiro' AS nn UNION ALL SELECT 'Ildamat' AS nm, 'ildamat' AS nn UNION ALL SELECT 'Keekonyokie' AS nm, 'keekonyokie' AS nn UNION ALL SELECT 'Suswa' AS nm, 'suswa' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='narok east';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='narok' JOIN (SELECT 'Majimoto/Naroosura' AS nm, 'majimoto/naroosura' AS nn UNION ALL SELECT 'Ololulung''a' AS nm, 'ololulung''a' AS nn UNION ALL SELECT 'Melelo' AS nm, 'melelo' AS nn UNION ALL SELECT 'Loita' AS nm, 'loita' AS nn UNION ALL SELECT 'Sogoo' AS nm, 'sogoo' AS nn UNION ALL SELECT 'Sagamian' AS nm, 'sagamian' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='narok south';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='narok' JOIN (SELECT 'Ilmotiok' AS nm, 'ilmotiok' AS nn UNION ALL SELECT 'Mara' AS nm, 'mara' AS nn UNION ALL SELECT 'Siana' AS nm, 'siana' AS nn UNION ALL SELECT 'Naikarra' AS nm, 'naikarra' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='narok west';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kajiado' JOIN (SELECT 'Olkeri' AS nm, 'olkeri' AS nn UNION ALL SELECT 'Ongata Rongai' AS nm, 'ongata rongai' AS nn UNION ALL SELECT 'Nkaimurunya' AS nm, 'nkaimurunya' AS nn UNION ALL SELECT 'Oloolua' AS nm, 'oloolua' AS nn UNION ALL SELECT 'Ngong' AS nm, 'ngong' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kajiado north';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kajiado' JOIN (SELECT 'Purko' AS nm, 'purko' AS nn UNION ALL SELECT 'Ildamat' AS nm, 'ildamat' AS nn UNION ALL SELECT 'Dalalekutuk' AS nm, 'dalalekutuk' AS nn UNION ALL SELECT 'Matapato North' AS nm, 'matapato north' AS nn UNION ALL SELECT 'Matapato South' AS nm, 'matapato south' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kajiado central';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kajiado' JOIN (SELECT 'Kaputiei North' AS nm, 'kaputiei north' AS nn UNION ALL SELECT 'Kitengela' AS nm, 'kitengela' AS nn UNION ALL SELECT 'Oloosirkon/Sholinke' AS nm, 'oloosirkon/sholinke' AS nn UNION ALL SELECT 'Kenyawa-Poka' AS nm, 'kenyawa-poka' AS nn UNION ALL SELECT 'Imaroro' AS nm, 'imaroro' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kajiado east';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kajiado' JOIN (SELECT 'Keekonyokie' AS nm, 'keekonyokie' AS nn UNION ALL SELECT 'Iloodokilani' AS nm, 'iloodokilani' AS nn UNION ALL SELECT 'Magadi' AS nm, 'magadi' AS nn UNION ALL SELECT 'Ewuaso Oonkidong''i' AS nm, 'ewuaso oonkidong''i' AS nn UNION ALL SELECT 'Mosiro' AS nm, 'mosiro' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kajiado west';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kajiado' JOIN (SELECT 'Entonet/Lenkisim' AS nm, 'entonet/lenkisim' AS nn UNION ALL SELECT 'Mbirikani/Eselenkei' AS nm, 'mbirikani/eselenkei' AS nn UNION ALL SELECT 'Kuku' AS nm, 'kuku' AS nn UNION ALL SELECT 'Rombo' AS nm, 'rombo' AS nn UNION ALL SELECT 'Kimana' AS nm, 'kimana' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kajiado south';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kericho' JOIN (SELECT 'Londiani' AS nm, 'londiani' AS nn UNION ALL SELECT 'Kedowa/Kimugul' AS nm, 'kedowa/kimugul' AS nn UNION ALL SELECT 'Chepseon' AS nm, 'chepseon' AS nn UNION ALL SELECT 'Tendeno/Sorget' AS nm, 'tendeno/sorget' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kipkelion east';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kericho' JOIN (SELECT 'Kunyak' AS nm, 'kunyak' AS nn UNION ALL SELECT 'Kamasian' AS nm, 'kamasian' AS nn UNION ALL SELECT 'Kipkelion' AS nm, 'kipkelion' AS nn UNION ALL SELECT 'Chilchila' AS nm, 'chilchila' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kipkelion west';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kericho' JOIN (SELECT 'Kapsoit' AS nm, 'kapsoit' AS nn UNION ALL SELECT 'Ainamoi' AS nm, 'ainamoi' AS nn UNION ALL SELECT 'Kapkugerwet' AS nm, 'kapkugerwet' AS nn UNION ALL SELECT 'Kipchebor' AS nm, 'kipchebor' AS nn UNION ALL SELECT 'Kipchimchim' AS nm, 'kipchimchim' AS nn UNION ALL SELECT 'Kapsaos' AS nm, 'kapsaos' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='ainamoi';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kericho' JOIN (SELECT 'Kisiara' AS nm, 'kisiara' AS nn UNION ALL SELECT 'Tebesonik' AS nm, 'tebesonik' AS nn UNION ALL SELECT 'Cheboin' AS nm, 'cheboin' AS nn UNION ALL SELECT 'Chemosot' AS nm, 'chemosot' AS nn UNION ALL SELECT 'Litein' AS nm, 'litein' AS nn UNION ALL SELECT 'Cheplanget' AS nm, 'cheplanget' AS nn UNION ALL SELECT 'Kapkatet' AS nm, 'kapkatet' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='bureti';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kericho' JOIN (SELECT 'Waldai' AS nm, 'waldai' AS nn UNION ALL SELECT 'Kabianga' AS nm, 'kabianga' AS nn UNION ALL SELECT 'Cheptororiet/Seretut' AS nm, 'cheptororiet/seretut' AS nn UNION ALL SELECT 'Chaik' AS nm, 'chaik' AS nn UNION ALL SELECT 'Kapsuser' AS nm, 'kapsuser' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='belgut';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kericho' JOIN (SELECT 'Sigowet' AS nm, 'sigowet' AS nn UNION ALL SELECT 'Kaplelartet' AS nm, 'kaplelartet' AS nn UNION ALL SELECT 'Soliat' AS nm, 'soliat' AS nn UNION ALL SELECT 'Soin' AS nm, 'soin' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='sigowet/soin';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='bomet' JOIN (SELECT 'Ndanai/Abosi' AS nm, 'ndanai/abosi' AS nn UNION ALL SELECT 'Chemagel' AS nm, 'chemagel' AS nn UNION ALL SELECT 'Kipsonoi' AS nm, 'kipsonoi' AS nn UNION ALL SELECT 'Kapletundo' AS nm, 'kapletundo' AS nn UNION ALL SELECT 'Rongena/Manaret' AS nm, 'rongena/manaret' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='sotik';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='bomet' JOIN (SELECT 'Kong''asis' AS nm, 'kong''asis' AS nn UNION ALL SELECT 'Nyangores' AS nm, 'nyangores' AS nn UNION ALL SELECT 'Sigor' AS nm, 'sigor' AS nn UNION ALL SELECT 'Chebunyo' AS nm, 'chebunyo' AS nn UNION ALL SELECT 'Siongiroi' AS nm, 'siongiroi' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='chepalungu';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='bomet' JOIN (SELECT 'Merigi' AS nm, 'merigi' AS nn UNION ALL SELECT 'Kembu' AS nm, 'kembu' AS nn UNION ALL SELECT 'Longisa' AS nm, 'longisa' AS nn UNION ALL SELECT 'Kipreres' AS nm, 'kipreres' AS nn UNION ALL SELECT 'Chemaner' AS nm, 'chemaner' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='bomet east';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='bomet' JOIN (SELECT 'Silibwet Township' AS nm, 'silibwet township' AS nn UNION ALL SELECT 'Ndaraweta' AS nm, 'ndaraweta' AS nn UNION ALL SELECT 'Singorwet' AS nm, 'singorwet' AS nn UNION ALL SELECT 'Chesoen' AS nm, 'chesoen' AS nn UNION ALL SELECT 'Mutarakwa' AS nm, 'mutarakwa' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='bomet central';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='bomet' JOIN (SELECT 'Chepchabas' AS nm, 'chepchabas' AS nn UNION ALL SELECT 'Kimulot' AS nm, 'kimulot' AS nn UNION ALL SELECT 'Mogogosiek' AS nm, 'mogogosiek' AS nn UNION ALL SELECT 'Boito' AS nm, 'boito' AS nn UNION ALL SELECT 'Embomos' AS nm, 'embomos' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='konoin';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kakamega' JOIN (SELECT 'Mautuma' AS nm, 'mautuma' AS nn UNION ALL SELECT 'Lugari' AS nm, 'lugari' AS nn UNION ALL SELECT 'Lumakanda' AS nm, 'lumakanda' AS nn UNION ALL SELECT 'Chekalini' AS nm, 'chekalini' AS nn UNION ALL SELECT 'Chevaywa' AS nm, 'chevaywa' AS nn UNION ALL SELECT 'Lwandeti' AS nm, 'lwandeti' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='lugari';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kakamega' JOIN (SELECT 'Likuyani' AS nm, 'likuyani' AS nn UNION ALL SELECT 'Sango' AS nm, 'sango' AS nn UNION ALL SELECT 'Kongoni' AS nm, 'kongoni' AS nn UNION ALL SELECT 'Nzoia' AS nm, 'nzoia' AS nn UNION ALL SELECT 'Sinoko' AS nm, 'sinoko' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='likuyani';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kakamega' JOIN (SELECT 'West Kabras' AS nm, 'west kabras' AS nn UNION ALL SELECT 'Chemuche' AS nm, 'chemuche' AS nn UNION ALL SELECT 'East Kabras' AS nm, 'east kabras' AS nn UNION ALL SELECT 'Butali/Chegulo' AS nm, 'butali/chegulo' AS nn UNION ALL SELECT 'Manda-Shivanga' AS nm, 'manda-shivanga' AS nn UNION ALL SELECT 'Shirugu-Mugai' AS nm, 'shirugu-mugai' AS nn UNION ALL SELECT 'South Kabras' AS nm, 'south kabras' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='malava';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kakamega' JOIN (SELECT 'Butsotso East' AS nm, 'butsotso east' AS nn UNION ALL SELECT 'Butsotso South' AS nm, 'butsotso south' AS nn UNION ALL SELECT 'Butsotso Central' AS nm, 'butsotso central' AS nn UNION ALL SELECT 'Sheywe' AS nm, 'sheywe' AS nn UNION ALL SELECT 'Mahiakalo' AS nm, 'mahiakalo' AS nn UNION ALL SELECT 'Shirere' AS nm, 'shirere' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='lurambi';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kakamega' JOIN (SELECT 'Ingostse-Mathia' AS nm, 'ingostse-mathia' AS nn UNION ALL SELECT 'Shinoyi-Shikomari-Esumeyia' AS nm, 'shinoyi-shikomari-esumeyia' AS nn UNION ALL SELECT 'Bunyala West' AS nm, 'bunyala west' AS nn UNION ALL SELECT 'Bunyala East' AS nm, 'bunyala east' AS nn UNION ALL SELECT 'Bunyala Central' AS nm, 'bunyala central' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='navakholo';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kakamega' JOIN (SELECT 'Mumias Central' AS nm, 'mumias central' AS nn UNION ALL SELECT 'Mumias North' AS nm, 'mumias north' AS nn UNION ALL SELECT 'Etenje' AS nm, 'etenje' AS nn UNION ALL SELECT 'Musanda' AS nm, 'musanda' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='mumias west';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kakamega' JOIN (SELECT 'Lubinu/Lusheya' AS nm, 'lubinu/lusheya' AS nn UNION ALL SELECT 'Isongo/Makunga/Malaha' AS nm, 'isongo/makunga/malaha' AS nn UNION ALL SELECT 'East Wanga' AS nm, 'east wanga' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='mumias east';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kakamega' JOIN (SELECT 'Koyonzo' AS nm, 'koyonzo' AS nn UNION ALL SELECT 'Kholera' AS nm, 'kholera' AS nn UNION ALL SELECT 'Khalaba' AS nm, 'khalaba' AS nn UNION ALL SELECT 'Mayoni' AS nm, 'mayoni' AS nn UNION ALL SELECT 'Namamali' AS nm, 'namamali' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='matungu';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kakamega' JOIN (SELECT 'Marama West' AS nm, 'marama west' AS nn UNION ALL SELECT 'Marama Central' AS nm, 'marama central' AS nn UNION ALL SELECT 'Marenyo-Shianda' AS nm, 'marenyo-shianda' AS nn UNION ALL SELECT 'Marama North' AS nm, 'marama north' AS nn UNION ALL SELECT 'Marama South' AS nm, 'marama south' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='butere';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kakamega' JOIN (SELECT 'Kisa North' AS nm, 'kisa north' AS nn UNION ALL SELECT 'Kisa East' AS nm, 'kisa east' AS nn UNION ALL SELECT 'Kisa West' AS nm, 'kisa west' AS nn UNION ALL SELECT 'Kisa Central' AS nm, 'kisa central' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='khwisero';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kakamega' JOIN (SELECT 'Isukha North' AS nm, 'isukha north' AS nn UNION ALL SELECT 'Murhanda' AS nm, 'murhanda' AS nn UNION ALL SELECT 'Isukha Central' AS nm, 'isukha central' AS nn UNION ALL SELECT 'Isukha South' AS nm, 'isukha south' AS nn UNION ALL SELECT 'Isukha East' AS nm, 'isukha east' AS nn UNION ALL SELECT 'Isukha West' AS nm, 'isukha west' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='shinyalu';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kakamega' JOIN (SELECT 'Idakho South' AS nm, 'idakho south' AS nn UNION ALL SELECT 'Idakho East' AS nm, 'idakho east' AS nn UNION ALL SELECT 'Idakho North' AS nm, 'idakho north' AS nn UNION ALL SELECT 'Idakho Central' AS nm, 'idakho central' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='ikolomani';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='vihiga' JOIN (SELECT 'Lugaga-Wamuluma' AS nm, 'lugaga-wamuluma' AS nn UNION ALL SELECT 'South Maragoli' AS nm, 'south maragoli' AS nn UNION ALL SELECT 'Central Maragoli' AS nm, 'central maragoli' AS nn UNION ALL SELECT 'Mungoma' AS nm, 'mungoma' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='vihiga';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='vihiga' JOIN (SELECT 'Lyaduywa/Izava' AS nm, 'lyaduywa/izava' AS nn UNION ALL SELECT 'West Sabatia' AS nm, 'west sabatia' AS nn UNION ALL SELECT 'Chavakali' AS nm, 'chavakali' AS nn UNION ALL SELECT 'North Maragoli' AS nm, 'north maragoli' AS nn UNION ALL SELECT 'Wodanga' AS nm, 'wodanga' AS nn UNION ALL SELECT 'Busali' AS nm, 'busali' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='sabatia';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='vihiga' JOIN (SELECT 'Shiru' AS nm, 'shiru' AS nn UNION ALL SELECT 'Muhudu' AS nm, 'muhudu' AS nn UNION ALL SELECT 'Shamakhokho' AS nm, 'shamakhokho' AS nn UNION ALL SELECT 'Gisambai' AS nm, 'gisambai' AS nn UNION ALL SELECT 'Banja' AS nm, 'banja' AS nn UNION ALL SELECT 'Tambua' AS nm, 'tambua' AS nn UNION ALL SELECT 'Jepkoyai' AS nm, 'jepkoyai' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='hamisi';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='vihiga' JOIN (SELECT 'Luanda Township' AS nm, 'luanda township' AS nn UNION ALL SELECT 'Wemilabi' AS nm, 'wemilabi' AS nn UNION ALL SELECT 'Mwibona' AS nm, 'mwibona' AS nn UNION ALL SELECT 'Luanda South' AS nm, 'luanda south' AS nn UNION ALL SELECT 'Emabungo' AS nm, 'emabungo' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='luanda';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='vihiga' JOIN (SELECT 'North East Bunyore' AS nm, 'north east bunyore' AS nn UNION ALL SELECT 'Central Bunyore' AS nm, 'central bunyore' AS nn UNION ALL SELECT 'West Bunyore' AS nm, 'west bunyore' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='emuhaya';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='bungoma' JOIN (SELECT 'Cheptais' AS nm, 'cheptais' AS nn UNION ALL SELECT 'Chesikaki' AS nm, 'chesikaki' AS nn UNION ALL SELECT 'Chepyuk' AS nm, 'chepyuk' AS nn UNION ALL SELECT 'Kapkateny' AS nm, 'kapkateny' AS nn UNION ALL SELECT 'Kaptama' AS nm, 'kaptama' AS nn UNION ALL SELECT 'Elgon' AS nm, 'elgon' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='mt.elgon';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='bungoma' JOIN (SELECT 'Namwela' AS nm, 'namwela' AS nn UNION ALL SELECT 'Malakisi/South Kulisiru' AS nm, 'malakisi/south kulisiru' AS nn UNION ALL SELECT 'Lwandanyi' AS nm, 'lwandanyi' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='sirisia';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='bungoma' JOIN (SELECT 'Kabuchai/Chwele' AS nm, 'kabuchai/chwele' AS nn UNION ALL SELECT 'West Nalondo' AS nm, 'west nalondo' AS nn UNION ALL SELECT 'Bwake/Luuya' AS nm, 'bwake/luuya' AS nn UNION ALL SELECT 'Mukuyuni' AS nm, 'mukuyuni' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kabuchai';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='bungoma' JOIN (SELECT 'South Bukusu' AS nm, 'south bukusu' AS nn UNION ALL SELECT 'Bumula' AS nm, 'bumula' AS nn UNION ALL SELECT 'Khasoko' AS nm, 'khasoko' AS nn UNION ALL SELECT 'Kabula' AS nm, 'kabula' AS nn UNION ALL SELECT 'Kimaeti' AS nm, 'kimaeti' AS nn UNION ALL SELECT 'West Bukusu' AS nm, 'west bukusu' AS nn UNION ALL SELECT 'Siboti' AS nm, 'siboti' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='bumula';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='bungoma' JOIN (SELECT 'Bukembe West' AS nm, 'bukembe west' AS nn UNION ALL SELECT 'Bukembe East' AS nm, 'bukembe east' AS nn UNION ALL SELECT 'Township' AS nm, 'township' AS nn UNION ALL SELECT 'Khalaba' AS nm, 'khalaba' AS nn UNION ALL SELECT 'Musikoma' AS nm, 'musikoma' AS nn UNION ALL SELECT 'East Sang''alo' AS nm, 'east sang''alo' AS nn UNION ALL SELECT 'Marakaru/Tuuti' AS nm, 'marakaru/tuuti' AS nn UNION ALL SELECT 'Sang''alo West' AS nm, 'sang''alo west' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kanduyi';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='bungoma' JOIN (SELECT 'Mihuu' AS nm, 'mihuu' AS nn UNION ALL SELECT 'Ndivisi' AS nm, 'ndivisi' AS nn UNION ALL SELECT 'Maraka' AS nm, 'maraka' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='webuye east';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='bungoma' JOIN (SELECT 'Misikhu' AS nm, 'misikhu' AS nn UNION ALL SELECT 'Sitikho' AS nm, 'sitikho' AS nn UNION ALL SELECT 'Matulo' AS nm, 'matulo' AS nn UNION ALL SELECT 'Bokoli' AS nm, 'bokoli' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='webuye west';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='bungoma' JOIN (SELECT 'Kimilili' AS nm, 'kimilili' AS nn UNION ALL SELECT 'Kibingei' AS nm, 'kibingei' AS nn UNION ALL SELECT 'Maeni' AS nm, 'maeni' AS nn UNION ALL SELECT 'Kamukuywa' AS nm, 'kamukuywa' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kimilili';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='bungoma' JOIN (SELECT 'Mbakalo' AS nm, 'mbakalo' AS nn UNION ALL SELECT 'Naitiri/Kabuyefwe' AS nm, 'naitiri/kabuyefwe' AS nn UNION ALL SELECT 'Milima' AS nm, 'milima' AS nn UNION ALL SELECT 'Ndalu/Tabani' AS nm, 'ndalu/tabani' AS nn UNION ALL SELECT 'Tongaren' AS nm, 'tongaren' AS nn UNION ALL SELECT 'Soysambu/Mitua' AS nm, 'soysambu/mitua' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='tongaren';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='busia' JOIN (SELECT 'Malaba Central' AS nm, 'malaba central' AS nn UNION ALL SELECT 'Malaba North' AS nm, 'malaba north' AS nn UNION ALL SELECT 'Ang''urai South' AS nm, 'ang''urai south' AS nn UNION ALL SELECT 'Ang''urai North' AS nm, 'ang''urai north' AS nn UNION ALL SELECT 'Ang''urai East' AS nm, 'ang''urai east' AS nn UNION ALL SELECT 'Malaba South' AS nm, 'malaba south' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='teso north';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='busia' JOIN (SELECT 'Ang''orom' AS nm, 'ang''orom' AS nn UNION ALL SELECT 'Chakol South' AS nm, 'chakol south' AS nn UNION ALL SELECT 'Chakol North' AS nm, 'chakol north' AS nn UNION ALL SELECT 'Amukura West' AS nm, 'amukura west' AS nn UNION ALL SELECT 'Amukura East' AS nm, 'amukura east' AS nn UNION ALL SELECT 'Amukura Central' AS nm, 'amukura central' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='teso south';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='busia' JOIN (SELECT 'Nambale Township' AS nm, 'nambale township' AS nn UNION ALL SELECT 'Bukhayo North/Waltsi' AS nm, 'bukhayo north/waltsi' AS nn UNION ALL SELECT 'Bukhayo East' AS nm, 'bukhayo east' AS nn UNION ALL SELECT 'Bukhayo Central' AS nm, 'bukhayo central' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='nambale';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='busia' JOIN (SELECT 'Bukhayo West' AS nm, 'bukhayo west' AS nn UNION ALL SELECT 'Mayenje' AS nm, 'mayenje' AS nn UNION ALL SELECT 'Matayos South' AS nm, 'matayos south' AS nn UNION ALL SELECT 'Busibwabo' AS nm, 'busibwabo' AS nn UNION ALL SELECT 'Burumba' AS nm, 'burumba' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='matayos';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='busia' JOIN (SELECT 'Marachi West' AS nm, 'marachi west' AS nn UNION ALL SELECT 'Kingandole' AS nm, 'kingandole' AS nn UNION ALL SELECT 'Marachi Central' AS nm, 'marachi central' AS nn UNION ALL SELECT 'Marachi East' AS nm, 'marachi east' AS nn UNION ALL SELECT 'Marachi North' AS nm, 'marachi north' AS nn UNION ALL SELECT 'Elugulu' AS nm, 'elugulu' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='butula';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='busia' JOIN (SELECT 'Namboboto Nambuku' AS nm, 'namboboto nambuku' AS nn UNION ALL SELECT 'Nangina' AS nm, 'nangina' AS nn UNION ALL SELECT 'Ageng''a Nanguba' AS nm, 'ageng''a nanguba' AS nn UNION ALL SELECT 'Bwiri' AS nm, 'bwiri' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='funyula';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='busia' JOIN (SELECT 'Bunyala Central' AS nm, 'bunyala central' AS nn UNION ALL SELECT 'Bunyala North' AS nm, 'bunyala north' AS nn UNION ALL SELECT 'Bunyala West' AS nm, 'bunyala west' AS nn UNION ALL SELECT 'Bunyala South' AS nm, 'bunyala south' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='budalangi';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='siaya' JOIN (SELECT 'West Ugenya' AS nm, 'west ugenya' AS nn UNION ALL SELECT 'Ukwala' AS nm, 'ukwala' AS nn UNION ALL SELECT 'North Ugenya' AS nm, 'north ugenya' AS nn UNION ALL SELECT 'East Ugenya' AS nm, 'east ugenya' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='ugenya';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='siaya' JOIN (SELECT 'Sidindi' AS nm, 'sidindi' AS nn UNION ALL SELECT 'Sigomere' AS nm, 'sigomere' AS nn UNION ALL SELECT 'Ugunja' AS nm, 'ugunja' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='ugunja';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='siaya' JOIN (SELECT 'Usonga' AS nm, 'usonga' AS nn UNION ALL SELECT 'West Alego' AS nm, 'west alego' AS nn UNION ALL SELECT 'Central Alego' AS nm, 'central alego' AS nn UNION ALL SELECT 'Siaya Township' AS nm, 'siaya township' AS nn UNION ALL SELECT 'North Alego' AS nm, 'north alego' AS nn UNION ALL SELECT 'South East Alego' AS nm, 'south east alego' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='alego usonga';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='siaya' JOIN (SELECT 'North Gem' AS nm, 'north gem' AS nn UNION ALL SELECT 'West Gem' AS nm, 'west gem' AS nn UNION ALL SELECT 'Central Gem' AS nm, 'central gem' AS nn UNION ALL SELECT 'Yala Township' AS nm, 'yala township' AS nn UNION ALL SELECT 'East Gem' AS nm, 'east gem' AS nn UNION ALL SELECT 'South Gem' AS nm, 'south gem' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='gem';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='siaya' JOIN (SELECT 'West Yimbo' AS nm, 'west yimbo' AS nn UNION ALL SELECT 'Central Sakwa' AS nm, 'central sakwa' AS nn UNION ALL SELECT 'South Sakwa' AS nm, 'south sakwa' AS nn UNION ALL SELECT 'Yimbo East' AS nm, 'yimbo east' AS nn UNION ALL SELECT 'West Sakwa' AS nm, 'west sakwa' AS nn UNION ALL SELECT 'North Sakwa' AS nm, 'north sakwa' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='bondo';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='siaya' JOIN (SELECT 'East Asembo' AS nm, 'east asembo' AS nn UNION ALL SELECT 'West Asembo' AS nm, 'west asembo' AS nn UNION ALL SELECT 'North Uyoma' AS nm, 'north uyoma' AS nn UNION ALL SELECT 'South Uyoma' AS nm, 'south uyoma' AS nn UNION ALL SELECT 'West Uyoma' AS nm, 'west uyoma' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='rarieda';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kisumu' JOIN (SELECT 'Kajulu' AS nm, 'kajulu' AS nn UNION ALL SELECT 'Kolwa East' AS nm, 'kolwa east' AS nn UNION ALL SELECT 'Manyatta ''b''' AS nm, 'manyatta ''b''' AS nn UNION ALL SELECT 'Nyalenda ''a''' AS nm, 'nyalenda ''a''' AS nn UNION ALL SELECT 'Kolwa Central' AS nm, 'kolwa central' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kisumu east';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kisumu' JOIN (SELECT 'South West Kisumu' AS nm, 'south west kisumu' AS nn UNION ALL SELECT 'Central Kisumu' AS nm, 'central kisumu' AS nn UNION ALL SELECT 'Kisumu North' AS nm, 'kisumu north' AS nn UNION ALL SELECT 'West Kisumu' AS nm, 'west kisumu' AS nn UNION ALL SELECT 'North West Kisumu' AS nm, 'north west kisumu' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kisumu west';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kisumu' JOIN (SELECT 'Railways' AS nm, 'railways' AS nn UNION ALL SELECT 'Migosi' AS nm, 'migosi' AS nn UNION ALL SELECT 'Shaurimoyo Kaloleni' AS nm, 'shaurimoyo kaloleni' AS nn UNION ALL SELECT 'Market Milimani' AS nm, 'market milimani' AS nn UNION ALL SELECT 'Kondele' AS nm, 'kondele' AS nn UNION ALL SELECT 'Nyalenda B' AS nm, 'nyalenda b' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kisumu central';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kisumu' JOIN (SELECT 'West Seme' AS nm, 'west seme' AS nn UNION ALL SELECT 'Central Seme' AS nm, 'central seme' AS nn UNION ALL SELECT 'East Seme' AS nm, 'east seme' AS nn UNION ALL SELECT 'North Seme' AS nm, 'north seme' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='seme';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kisumu' JOIN (SELECT 'East Kano/Wawidhi' AS nm, 'east kano/wawidhi' AS nn UNION ALL SELECT 'Awasi/Onjiko' AS nm, 'awasi/onjiko' AS nn UNION ALL SELECT 'Ahero' AS nm, 'ahero' AS nn UNION ALL SELECT 'Kabonyo/Kanyagwal' AS nm, 'kabonyo/kanyagwal' AS nn UNION ALL SELECT 'Kobura' AS nm, 'kobura' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='nyando';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kisumu' JOIN (SELECT 'Miwani' AS nm, 'miwani' AS nn UNION ALL SELECT 'Ombeyi' AS nm, 'ombeyi' AS nn UNION ALL SELECT 'Masogo/Nyang''oma' AS nm, 'masogo/nyang''oma' AS nn UNION ALL SELECT 'Chemelil' AS nm, 'chemelil' AS nn UNION ALL SELECT 'Muhoroni/Koru' AS nm, 'muhoroni/koru' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='muhoroni';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kisumu' JOIN (SELECT 'South West Nyakach' AS nm, 'south west nyakach' AS nn UNION ALL SELECT 'North Nyakach' AS nm, 'north nyakach' AS nn UNION ALL SELECT 'Central Nyakach' AS nm, 'central nyakach' AS nn UNION ALL SELECT 'West Nyakach' AS nm, 'west nyakach' AS nn UNION ALL SELECT 'South East Nyakach' AS nm, 'south east nyakach' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='nyakach';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='homa bay' JOIN (SELECT 'West Kasipul' AS nm, 'west kasipul' AS nn UNION ALL SELECT 'South Kasipul' AS nm, 'south kasipul' AS nn UNION ALL SELECT 'Central Kasipul' AS nm, 'central kasipul' AS nn UNION ALL SELECT 'East Kamagak' AS nm, 'east kamagak' AS nn UNION ALL SELECT 'West Kamagak' AS nm, 'west kamagak' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kasipul';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='homa bay' JOIN (SELECT 'Kabondo East' AS nm, 'kabondo east' AS nn UNION ALL SELECT 'Kabondo West' AS nm, 'kabondo west' AS nn UNION ALL SELECT 'Kokwanyo/Kakelo' AS nm, 'kokwanyo/kakelo' AS nn UNION ALL SELECT 'Kojwach' AS nm, 'kojwach' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kabondo kasipul';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='homa bay' JOIN (SELECT 'West Karachuonyo' AS nm, 'west karachuonyo' AS nn UNION ALL SELECT 'North Karachuonyo' AS nm, 'north karachuonyo' AS nn UNION ALL SELECT 'Central' AS nm, 'central' AS nn UNION ALL SELECT 'Kanyaluo' AS nm, 'kanyaluo' AS nn UNION ALL SELECT 'Kibiri' AS nm, 'kibiri' AS nn UNION ALL SELECT 'Wangchieng' AS nm, 'wangchieng' AS nn UNION ALL SELECT 'Kendu Bay Town' AS nm, 'kendu bay town' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='karachuonyo';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='homa bay' JOIN (SELECT 'West Gem' AS nm, 'west gem' AS nn UNION ALL SELECT 'East Gem' AS nm, 'east gem' AS nn UNION ALL SELECT 'Kagan' AS nm, 'kagan' AS nn UNION ALL SELECT 'Kochia' AS nm, 'kochia' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='rangwe';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='homa bay' JOIN (SELECT 'Homa Bay Central' AS nm, 'homa bay central' AS nn UNION ALL SELECT 'Homa Bay Arujo' AS nm, 'homa bay arujo' AS nn UNION ALL SELECT 'Homa Bay West' AS nm, 'homa bay west' AS nn UNION ALL SELECT 'Homa Bay East' AS nm, 'homa bay east' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='homa bay town';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='homa bay' JOIN (SELECT 'Kwabwai' AS nm, 'kwabwai' AS nn UNION ALL SELECT 'Kanyadoto' AS nm, 'kanyadoto' AS nn UNION ALL SELECT 'Kanyikela' AS nm, 'kanyikela' AS nn UNION ALL SELECT 'North Kabuoch' AS nm, 'north kabuoch' AS nn UNION ALL SELECT 'Kabuoch South/Pala' AS nm, 'kabuoch south/pala' AS nn UNION ALL SELECT 'Kanyamwa Kologi' AS nm, 'kanyamwa kologi' AS nn UNION ALL SELECT 'Kanyamwa Kosewe' AS nm, 'kanyamwa kosewe' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='ndhiwa';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='homa bay' JOIN (SELECT 'Mfangano Island' AS nm, 'mfangano island' AS nn UNION ALL SELECT 'Rusinga Island' AS nm, 'rusinga island' AS nn UNION ALL SELECT 'Kasgunga' AS nm, 'kasgunga' AS nn UNION ALL SELECT 'Gembe' AS nm, 'gembe' AS nn UNION ALL SELECT 'Lambwe' AS nm, 'lambwe' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='suba north';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='homa bay' JOIN (SELECT 'Gwassi South' AS nm, 'gwassi south' AS nn UNION ALL SELECT 'Gwassi North' AS nm, 'gwassi north' AS nn UNION ALL SELECT 'Kaksingri West' AS nm, 'kaksingri west' AS nn UNION ALL SELECT 'Ruma Kaksingri East' AS nm, 'ruma kaksingri east' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='suba south';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='migori' JOIN (SELECT 'North Kamagambo' AS nm, 'north kamagambo' AS nn UNION ALL SELECT 'Central Kamagambo' AS nm, 'central kamagambo' AS nn UNION ALL SELECT 'East Kamagambo' AS nm, 'east kamagambo' AS nn UNION ALL SELECT 'South Kamagambo' AS nm, 'south kamagambo' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='rongo';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='migori' JOIN (SELECT 'North Sakwa' AS nm, 'north sakwa' AS nn UNION ALL SELECT 'South Sakwa' AS nm, 'south sakwa' AS nn UNION ALL SELECT 'West Sakwa' AS nm, 'west sakwa' AS nn UNION ALL SELECT 'Central Sakwa' AS nm, 'central sakwa' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='awendo';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='migori' JOIN (SELECT 'God Jope' AS nm, 'god jope' AS nn UNION ALL SELECT 'Suna Central' AS nm, 'suna central' AS nn UNION ALL SELECT 'Kakrao' AS nm, 'kakrao' AS nn UNION ALL SELECT 'Kwa' AS nm, 'kwa' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='suna east';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='migori' JOIN (SELECT 'Wiga' AS nm, 'wiga' AS nn UNION ALL SELECT 'Wasweta Ii' AS nm, 'wasweta ii' AS nn UNION ALL SELECT 'Ragana-Oruba' AS nm, 'ragana-oruba' AS nn UNION ALL SELECT 'Wasimbete' AS nm, 'wasimbete' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='suna west';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='migori' JOIN (SELECT 'West Kanyamkago' AS nm, 'west kanyamkago' AS nn UNION ALL SELECT 'North Kanyamkago' AS nm, 'north kanyamkago' AS nn UNION ALL SELECT 'Central Kanyamkago' AS nm, 'central kanyamkago' AS nn UNION ALL SELECT 'South Kanyamkago' AS nm, 'south kanyamkago' AS nn UNION ALL SELECT 'East Kanyamkago' AS nm, 'east kanyamkago' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='uriri';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='migori' JOIN (SELECT 'Kachien''g' AS nm, 'kachien''g' AS nn UNION ALL SELECT 'Kanyasa' AS nm, 'kanyasa' AS nn UNION ALL SELECT 'North Kadem' AS nm, 'north kadem' AS nn UNION ALL SELECT 'Macalder/Kanyarwanda' AS nm, 'macalder/kanyarwanda' AS nn UNION ALL SELECT 'Kaler' AS nm, 'kaler' AS nn UNION ALL SELECT 'Got Kachola' AS nm, 'got kachola' AS nn UNION ALL SELECT 'Muhuru' AS nm, 'muhuru' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='nyatike';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='migori' JOIN (SELECT 'Bukira East' AS nm, 'bukira east' AS nn UNION ALL SELECT 'Bukira Centrl/Ikerege' AS nm, 'bukira centrl/ikerege' AS nn UNION ALL SELECT 'Isibania' AS nm, 'isibania' AS nn UNION ALL SELECT 'Makerero' AS nm, 'makerero' AS nn UNION ALL SELECT 'Masaba' AS nm, 'masaba' AS nn UNION ALL SELECT 'Tagare' AS nm, 'tagare' AS nn UNION ALL SELECT 'Nyamosense/Komosoko' AS nm, 'nyamosense/komosoko' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kuria west';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='migori' JOIN (SELECT 'Gokeharaka/Getambwega' AS nm, 'gokeharaka/getambwega' AS nn UNION ALL SELECT 'Ntimaru West' AS nm, 'ntimaru west' AS nn UNION ALL SELECT 'Ntimaru East' AS nm, 'ntimaru east' AS nn UNION ALL SELECT 'Nyabasi East' AS nm, 'nyabasi east' AS nn UNION ALL SELECT 'Nyabasi West' AS nm, 'nyabasi west' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kuria east';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kisii' JOIN (SELECT 'Bomariba' AS nm, 'bomariba' AS nn UNION ALL SELECT 'Bogiakumu' AS nm, 'bogiakumu' AS nn UNION ALL SELECT 'Bomorenda' AS nm, 'bomorenda' AS nn UNION ALL SELECT 'Riana' AS nm, 'riana' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='bonchari';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kisii' JOIN (SELECT 'Tabaka' AS nm, 'tabaka' AS nn UNION ALL SELECT 'Boikang''a' AS nm, 'boikang''a' AS nn UNION ALL SELECT 'Bogetenga' AS nm, 'bogetenga' AS nn UNION ALL SELECT 'Borabu/Chitago' AS nm, 'borabu/chitago' AS nn UNION ALL SELECT 'Moticho' AS nm, 'moticho' AS nn UNION ALL SELECT 'Getenga' AS nm, 'getenga' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='south mugirango';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kisii' JOIN (SELECT 'Bombaba Borabu' AS nm, 'bombaba borabu' AS nn UNION ALL SELECT 'Boochi Borabu' AS nm, 'boochi borabu' AS nn UNION ALL SELECT 'Bokimonge' AS nm, 'bokimonge' AS nn UNION ALL SELECT 'Magenche' AS nm, 'magenche' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='bomachoge borabu';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kisii' JOIN (SELECT 'Masige West' AS nm, 'masige west' AS nn UNION ALL SELECT 'Masige East' AS nm, 'masige east' AS nn UNION ALL SELECT 'Bobasi Central' AS nm, 'bobasi central' AS nn UNION ALL SELECT 'Nyacheki' AS nm, 'nyacheki' AS nn UNION ALL SELECT 'Bobasi Bogetaorio' AS nm, 'bobasi bogetaorio' AS nn UNION ALL SELECT 'Bobasi Chache' AS nm, 'bobasi chache' AS nn UNION ALL SELECT 'Sameta/Mokwerero' AS nm, 'sameta/mokwerero' AS nn UNION ALL SELECT 'Bobasi Boitangare' AS nm, 'bobasi boitangare' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='bobasi';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kisii' JOIN (SELECT 'Majoge Basi' AS nm, 'majoge basi' AS nn UNION ALL SELECT 'Boochi/Tendere' AS nm, 'boochi/tendere' AS nn UNION ALL SELECT 'Bosoti/Sengera' AS nm, 'bosoti/sengera' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='bomachoge chache';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kisii' JOIN (SELECT 'Ichuni' AS nm, 'ichuni' AS nn UNION ALL SELECT 'Nyamasibi' AS nm, 'nyamasibi' AS nn UNION ALL SELECT 'Masimba' AS nm, 'masimba' AS nn UNION ALL SELECT 'Gesusu' AS nm, 'gesusu' AS nn UNION ALL SELECT 'Kiamokama' AS nm, 'kiamokama' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='nyaribari masaba';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kisii' JOIN (SELECT 'Bobaracho' AS nm, 'bobaracho' AS nn UNION ALL SELECT 'Kisii Central' AS nm, 'kisii central' AS nn UNION ALL SELECT 'Keumbu' AS nm, 'keumbu' AS nn UNION ALL SELECT 'Kiogoro' AS nm, 'kiogoro' AS nn UNION ALL SELECT 'Birongo' AS nm, 'birongo' AS nn UNION ALL SELECT 'Ibeno' AS nm, 'ibeno' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='nyaribari chache';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kisii' JOIN (SELECT 'Monyerero' AS nm, 'monyerero' AS nn UNION ALL SELECT 'Sensi' AS nm, 'sensi' AS nn UNION ALL SELECT 'Marani' AS nm, 'marani' AS nn UNION ALL SELECT 'Kegogi' AS nm, 'kegogi' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kitutu chache north';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='kisii' JOIN (SELECT 'Bogusero' AS nm, 'bogusero' AS nn UNION ALL SELECT 'Bogeka' AS nm, 'bogeka' AS nn UNION ALL SELECT 'Nyakoe' AS nm, 'nyakoe' AS nn UNION ALL SELECT 'Kitutu Central' AS nm, 'kitutu central' AS nn UNION ALL SELECT 'Nyatieko' AS nm, 'nyatieko' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kitutu chache south';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nyamira' JOIN (SELECT 'Rigoma' AS nm, 'rigoma' AS nn UNION ALL SELECT 'Gachuba' AS nm, 'gachuba' AS nn UNION ALL SELECT 'Kemera' AS nm, 'kemera' AS nn UNION ALL SELECT 'Magombo' AS nm, 'magombo' AS nn UNION ALL SELECT 'Manga' AS nm, 'manga' AS nn UNION ALL SELECT 'Gesima' AS nm, 'gesima' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kitutu masaba';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nyamira' JOIN (SELECT 'Nyamaiya' AS nm, 'nyamaiya' AS nn UNION ALL SELECT 'Bogichora' AS nm, 'bogichora' AS nn UNION ALL SELECT 'Bosamaro' AS nm, 'bosamaro' AS nn UNION ALL SELECT 'Bonyamatuta' AS nm, 'bonyamatuta' AS nn UNION ALL SELECT 'Township' AS nm, 'township' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='west mugirango';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nyamira' JOIN (SELECT 'Itibo' AS nm, 'itibo' AS nn UNION ALL SELECT 'Bomwagamo' AS nm, 'bomwagamo' AS nn UNION ALL SELECT 'Bokeira' AS nm, 'bokeira' AS nn UNION ALL SELECT 'Magwagwa' AS nm, 'magwagwa' AS nn UNION ALL SELECT 'Ekerenyo' AS nm, 'ekerenyo' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='north mugirango';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nyamira' JOIN (SELECT 'Mekenene' AS nm, 'mekenene' AS nn UNION ALL SELECT 'Kiabonyoru' AS nm, 'kiabonyoru' AS nn UNION ALL SELECT 'Nyansiongo' AS nm, 'nyansiongo' AS nn UNION ALL SELECT 'Esise' AS nm, 'esise' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='borabu';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nairobi' JOIN (SELECT 'Kitisuru' AS nm, 'kitisuru' AS nn UNION ALL SELECT 'Parklands/Highridge' AS nm, 'parklands/highridge' AS nn UNION ALL SELECT 'Karura' AS nm, 'karura' AS nn UNION ALL SELECT 'Kangemi' AS nm, 'kangemi' AS nn UNION ALL SELECT 'Mountain View' AS nm, 'mountain view' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='westlands';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nairobi' JOIN (SELECT 'Kilimani' AS nm, 'kilimani' AS nn UNION ALL SELECT 'Kawangware' AS nm, 'kawangware' AS nn UNION ALL SELECT 'Gatina' AS nm, 'gatina' AS nn UNION ALL SELECT 'Kileleshwa' AS nm, 'kileleshwa' AS nn UNION ALL SELECT 'Kabiro' AS nm, 'kabiro' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='dagoretti north';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nairobi' JOIN (SELECT 'Mutuini' AS nm, 'mutuini' AS nn UNION ALL SELECT 'Ngando' AS nm, 'ngando' AS nn UNION ALL SELECT 'Riruta' AS nm, 'riruta' AS nn UNION ALL SELECT 'Uthiru/Ruthimitu' AS nm, 'uthiru/ruthimitu' AS nn UNION ALL SELECT 'Waithaka' AS nm, 'waithaka' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='dagoretti south';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nairobi' JOIN (SELECT 'Karen' AS nm, 'karen' AS nn UNION ALL SELECT 'Nairobi West' AS nm, 'nairobi west' AS nn UNION ALL SELECT 'Mugumo-ini' AS nm, 'mugumo-ini' AS nn UNION ALL SELECT 'South-C' AS nm, 'south-c' AS nn UNION ALL SELECT 'Nyayo Highrise' AS nm, 'nyayo highrise' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='langata';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nairobi' JOIN (SELECT 'Laini Saba' AS nm, 'laini saba' AS nn UNION ALL SELECT 'Lindi' AS nm, 'lindi' AS nn UNION ALL SELECT 'Makina' AS nm, 'makina' AS nn UNION ALL SELECT 'Woodley/Kenyatta Golf Course' AS nm, 'woodley/kenyatta golf course' AS nn UNION ALL SELECT 'Sarangombe' AS nm, 'sarangombe' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kibra';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nairobi' JOIN (SELECT 'Githurai' AS nm, 'githurai' AS nn UNION ALL SELECT 'Kahawa West' AS nm, 'kahawa west' AS nn UNION ALL SELECT 'Zimmerman' AS nm, 'zimmerman' AS nn UNION ALL SELECT 'Roysambu' AS nm, 'roysambu' AS nn UNION ALL SELECT 'Kahawa' AS nm, 'kahawa' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='roysambu';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nairobi' JOIN (SELECT 'Claycity' AS nm, 'claycity' AS nn UNION ALL SELECT 'Mwiki' AS nm, 'mwiki' AS nn UNION ALL SELECT 'Kasarani' AS nm, 'kasarani' AS nn UNION ALL SELECT 'Njiru' AS nm, 'njiru' AS nn UNION ALL SELECT 'Ruai' AS nm, 'ruai' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kasarani';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nairobi' JOIN (SELECT 'Baba Dogo' AS nm, 'baba dogo' AS nn UNION ALL SELECT 'Utalii' AS nm, 'utalii' AS nn UNION ALL SELECT 'Mathare North' AS nm, 'mathare north' AS nn UNION ALL SELECT 'Lucky Summer' AS nm, 'lucky summer' AS nn UNION ALL SELECT 'Korogocho' AS nm, 'korogocho' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='ruaraka';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nairobi' JOIN (SELECT 'Imara Daima' AS nm, 'imara daima' AS nn UNION ALL SELECT 'Kwa Njenga' AS nm, 'kwa njenga' AS nn UNION ALL SELECT 'Kwa Reuben' AS nm, 'kwa reuben' AS nn UNION ALL SELECT 'Pipeline' AS nm, 'pipeline' AS nn UNION ALL SELECT 'Kware' AS nm, 'kware' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='embakasi south';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nairobi' JOIN (SELECT 'Kariobangi North' AS nm, 'kariobangi north' AS nn UNION ALL SELECT 'Dandora Area I' AS nm, 'dandora area i' AS nn UNION ALL SELECT 'Dandora Area Ii' AS nm, 'dandora area ii' AS nn UNION ALL SELECT 'Dandora Area Iii' AS nm, 'dandora area iii' AS nn UNION ALL SELECT 'Dandora Area Iv' AS nm, 'dandora area iv' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='embakasi north';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nairobi' JOIN (SELECT 'Kayole North' AS nm, 'kayole north' AS nn UNION ALL SELECT 'Kayole Central' AS nm, 'kayole central' AS nn UNION ALL SELECT 'Kayole South' AS nm, 'kayole south' AS nn UNION ALL SELECT 'Komarock' AS nm, 'komarock' AS nn UNION ALL SELECT 'Matopeni/Spring Valley' AS nm, 'matopeni/spring valley' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='embakasi central';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nairobi' JOIN (SELECT 'Upper Savannah' AS nm, 'upper savannah' AS nn UNION ALL SELECT 'Lower Savannah' AS nm, 'lower savannah' AS nn UNION ALL SELECT 'Embakasi' AS nm, 'embakasi' AS nn UNION ALL SELECT 'Utawala' AS nm, 'utawala' AS nn UNION ALL SELECT 'Mihango' AS nm, 'mihango' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='embakasi east';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nairobi' JOIN (SELECT 'Umoja I' AS nm, 'umoja i' AS nn UNION ALL SELECT 'Umoja Ii' AS nm, 'umoja ii' AS nn UNION ALL SELECT 'Mowlem' AS nm, 'mowlem' AS nn UNION ALL SELECT 'Kariobangi South' AS nm, 'kariobangi south' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='embakasi west';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nairobi' JOIN (SELECT 'Makongeni' AS nm, 'makongeni' AS nn UNION ALL SELECT 'Maringo/Hamza' AS nm, 'maringo/hamza' AS nn UNION ALL SELECT 'Harambee' AS nm, 'harambee' AS nn UNION ALL SELECT 'Viwandani' AS nm, 'viwandani' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='makadara';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nairobi' JOIN (SELECT 'Pumwani' AS nm, 'pumwani' AS nn UNION ALL SELECT 'Eastleigh North' AS nm, 'eastleigh north' AS nn UNION ALL SELECT 'Eastleigh South' AS nm, 'eastleigh south' AS nn UNION ALL SELECT 'Airbase' AS nm, 'airbase' AS nn UNION ALL SELECT 'California' AS nm, 'california' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='kamukunji';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nairobi' JOIN (SELECT 'Nairobi Central' AS nm, 'nairobi central' AS nn UNION ALL SELECT 'Ngara' AS nm, 'ngara' AS nn UNION ALL SELECT 'Ziwani/Kariokor' AS nm, 'ziwani/kariokor' AS nn UNION ALL SELECT 'Pangani' AS nm, 'pangani' AS nn UNION ALL SELECT 'Landimawe' AS nm, 'landimawe' AS nn UNION ALL SELECT 'Nairobi South' AS nm, 'nairobi south' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='starehe';
INSERT IGNORE INTO administrative_units (parent_id,unit_type,name,normalized_name,source_name) SELECT s.id,'ward',v.nm,v.nn,'IEBC 2012 electoral units' FROM administrative_units s JOIN administrative_units c ON c.id=s.parent_id AND c.parent_id IS NULL AND c.unit_type='county' AND c.normalized_name='nairobi' JOIN (SELECT 'Hospital' AS nm, 'hospital' AS nn UNION ALL SELECT 'Mabatini' AS nm, 'mabatini' AS nn UNION ALL SELECT 'Huruma' AS nm, 'huruma' AS nn UNION ALL SELECT 'Ngei' AS nm, 'ngei' AS nn UNION ALL SELECT 'Mlango Kubwa' AS nm, 'mlango kubwa' AS nn UNION ALL SELECT 'Kiamaiko' AS nm, 'kiamaiko' AS nn) v WHERE s.unit_type='sub_county' AND s.normalized_name='mathare';

-- ===== END OF ALL-IN-ONE SCRIPT =====

-- ==========================================================================
-- 3. Password recovery (email reset links) - password_reset_tokens +
--    password_reset_limits. Idempotent: safe to re-run. Nothing is dropped.
--    (Was only in database/migrations/, so TiDB syncs never created it and
--    the reset-link flow failed at token storage.)
-- ==========================================================================

-- Replace a legacy one-row-per-user shape (no used_at) if found.
SET @legacy := (SELECT COUNT(*) FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'password_reset_tokens');
SET @modern := (SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'password_reset_tokens' AND COLUMN_NAME = 'used_at');
SET @s := IF(@legacy > 0 AND @modern = 0, 'DROP TABLE password_reset_tokens', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- Single-use, hashed reset tokens (45-minute expiry, set by the app).
-- Only sha256(token) is stored; the plain token only ever exists in the email.
-- Requires users(id) INT.
CREATE TABLE IF NOT EXISTS password_reset_tokens (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  email_snapshot VARCHAR(255) NOT NULL,
  token_hash CHAR(64) NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  request_ip VARCHAR(45) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_password_reset_token_hash (token_hash),
  KEY idx_password_reset_user_active (user_id, used_at, expires_at),
  KEY idx_password_reset_expires (expires_at),
  CONSTRAINT fk_password_reset_user
    FOREIGN KEY (user_id) REFERENCES users(id)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Request-rate limits for reset emails (per IP / per email). Stores only hashes.
CREATE TABLE IF NOT EXISTS password_reset_limits (
  scope VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  subject_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  window_started_at DATETIME NOT NULL,
  attempts INT NOT NULL DEFAULT 0,
  PRIMARY KEY (scope, subject_hash),
  KEY idx_reset_limit_window (window_started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==========================================================================
-- 5. Farmer command deck (dashboard v2) - activity GPS/photo capture,
--    task reminders, in-app market quotes, community karma. Idempotent:
--    safe to re-run. Nothing is dropped.
-- ==========================================================================

-- Activity log capture (GPS + field photo + crop tag + priority).
ALTER TABLE farm_activities ADD COLUMN IF NOT EXISTS gps_lat DECIMAL(10,7) NULL;
ALTER TABLE farm_activities ADD COLUMN IF NOT EXISTS gps_lng DECIMAL(10,7) NULL;
ALTER TABLE farm_activities ADD COLUMN IF NOT EXISTS photo_path VARCHAR(255) NULL;
ALTER TABLE farm_activities ADD COLUMN IF NOT EXISTS crop_id INT NULL;
ALTER TABLE farm_activities ADD COLUMN IF NOT EXISTS priority ENUM('high','normal','low') NOT NULL DEFAULT 'normal';
ALTER TABLE farm_activities ADD COLUMN IF NOT EXISTS completed_at DATETIME NULL;

-- Task reminders (24h in-app) + Done capture.
ALTER TABLE farmer_daily_tasks ADD COLUMN IF NOT EXISTS remind_24h TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE farmer_daily_tasks ADD COLUMN IF NOT EXISTS remind_at DATETIME NULL;
ALTER TABLE farmer_daily_tasks ADD COLUMN IF NOT EXISTS completed_lat DECIMAL(10,7) NULL;
ALTER TABLE farmer_daily_tasks ADD COLUMN IF NOT EXISTS completed_lng DECIMAL(10,7) NULL;
ALTER TABLE farmer_daily_tasks ADD COLUMN IF NOT EXISTS photo_path VARCHAR(255) NULL;

-- In-app buyer quotes (Request Quote -> Accept / Counter / Decline).
-- No FKs by design: the sync must run even when produce_listings.id type
-- differs across deployments. The app joins and validates instead.
CREATE TABLE IF NOT EXISTS market_quotes (
  id BIGINT NOT NULL AUTO_INCREMENT,
  listing_id INT NOT NULL,
  buyer_user_id INT NOT NULL,
  seller_user_id INT NOT NULL,
  quantity DECIMAL(12,2) NULL,
  quote_price DECIMAL(12,2) NOT NULL,
  counter_price DECIMAL(12,2) NULL,
  message VARCHAR(255) NULL,
  status ENUM('pending','accepted','countered','declined','withdrawn') NOT NULL DEFAULT 'pending',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  responded_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY idx_mq_listing (listing_id, status),
  KEY idx_mq_seller (seller_user_id, status),
  KEY idx_mq_buyer (buyer_user_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Community karma + dashboard prefs (notification cadence, selected crop).
CREATE TABLE IF NOT EXISTS user_karma (
  user_id INT NOT NULL PRIMARY KEY,
  karma_points INT NOT NULL DEFAULT 0,
  posts_count INT NOT NULL DEFAULT 0,
  helpful_count INT NOT NULL DEFAULT 0,
  advisor_earned_at DATETIME NULL,
  notification_cadence ENUM('all','high_only') NOT NULL DEFAULT 'all',
  selected_crop_id INT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Community moderation (Flag misinformation / spam alongside Pin).
ALTER TABLE farmer_circle_posts ADD COLUMN IF NOT EXISTS flagged_at DATETIME NULL;
ALTER TABLE farmer_circle_posts ADD COLUMN IF NOT EXISTS flagged_by INT NULL;
ALTER TABLE farmer_circle_posts ADD COLUMN IF NOT EXISTS flag_reason VARCHAR(120) NULL;

-- ============================================================================
-- 002_core_workflows (appended 2026-12-11)
-- ============================================================================
-- 1) farms: setup state + last-known GPS snapshot (source of truth stays
--    farm_locations; these columns are the fast "is setup done?" checks).
ALTER TABLE farms ADD COLUMN IF NOT EXISTS setup_status VARCHAR(20) NOT NULL DEFAULT 'incomplete';
ALTER TABLE farms ADD COLUMN IF NOT EXISTS gps_lat DECIMAL(10,7) NULL;
ALTER TABLE farms ADD COLUMN IF NOT EXISTS gps_lng DECIMAL(10,7) NULL;
ALTER TABLE farms ADD COLUMN IF NOT EXISTS county VARCHAR(80) NULL;

-- 2) farm_activities: immutable field logs — idempotent offline sync and
--    full economics (cost, labor, yield) for the season report.
ALTER TABLE farm_activities ADD COLUMN IF NOT EXISTS client_request_uuid VARCHAR(64) NULL;
ALTER TABLE farm_activities ADD COLUMN IF NOT EXISTS input_cost_kes DECIMAL(10,2) NULL;
ALTER TABLE farm_activities ADD COLUMN IF NOT EXISTS labor_hours DECIMAL(5,2) NULL;
ALTER TABLE farm_activities ADD COLUMN IF NOT EXISTS yield_kg DECIMAL(10,2) NULL;

SET @ix := (SELECT COUNT(*) FROM information_schema.statistics
            WHERE table_schema = DATABASE() AND table_name = 'farm_activities'
              AND index_name = 'uq_farm_activities_uuid');
SET @ddl := IF(@ix = 0,
  'ALTER TABLE farm_activities ADD UNIQUE KEY uq_farm_activities_uuid (client_request_uuid)',
  'SELECT 1');
PREPARE s FROM @ddl; EXECUTE s; DEALLOCATE PREPARE s;

-- 3) farmer_daily_tasks: snooze + reminder bookkeeping.
ALTER TABLE farmer_daily_tasks ADD COLUMN IF NOT EXISTS snoozed_count INT NOT NULL DEFAULT 0;
ALTER TABLE farmer_daily_tasks ADD COLUMN IF NOT EXISTS reminder_sent_at DATETIME NULL;

-- 4) farm_notifications: digest grouping, deep links and contextual tips.
ALTER TABLE farm_notifications ADD COLUMN IF NOT EXISTS group_key VARCHAR(64) NULL;
ALTER TABLE farm_notifications ADD COLUMN IF NOT EXISTS action_url VARCHAR(255) NULL;
ALTER TABLE farm_notifications ADD COLUMN IF NOT EXISTS agronomy_tip TEXT NULL;

SET @ix := (SELECT COUNT(*) FROM information_schema.statistics
            WHERE table_schema = DATABASE() AND table_name = 'farm_notifications'
              AND index_name = 'idx_notifications_group');
SET @ddl := IF(@ix = 0,
  'ALTER TABLE farm_notifications ADD KEY idx_notifications_group (user_id, group_key)',
  'SELECT 1');
PREPARE s FROM @ddl; EXECUTE s; DEALLOCATE PREPARE s;

-- 5) user_karma: stored badge tier (member / consistent_logger /
--    community_advisor) + promotion timestamps.
ALTER TABLE user_karma ADD COLUMN IF NOT EXISTS badge_tier VARCHAR(32) NOT NULL DEFAULT 'member';
ALTER TABLE user_karma ADD COLUMN IF NOT EXISTS logger_earned_at DATETIME NULL;

-- 6) farmer_circle_posts: Q&A accepted answer (moderation: mark solution).
ALTER TABLE farmer_circle_posts ADD COLUMN IF NOT EXISTS accepted_comment_id INT NULL;

-- 7) vayuma_sync_receipts: one row per applied client_request_uuid so an
--    offline queue replay can never double-save anything.
CREATE TABLE IF NOT EXISTS vayuma_sync_receipts (
  client_request_uuid VARCHAR(64) NOT NULL,
  user_id INT NOT NULL,
  endpoint VARCHAR(80) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (client_request_uuid),
  KEY idx_sync_receipts_user (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8) farm_notifications.type: workflow categories (ai_alert stays: earlier
--    guarded migrations added it). Skipped automatically when already wide.
SET @e := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications' AND COLUMN_NAME='type'
    AND DATA_TYPE='enum' AND COLUMN_TYPE NOT LIKE '%''market_quote''%');
SET @s := IF(@e>0, 'ALTER TABLE farm_notifications MODIFY COLUMN type ENUM(''activity_due_soon'',''activity_due_today'',''activity_overdue'',''weather_warning'',''recommendation_new'',''schedule_change'',''ai_alert'',''market_quote'',''price_shift'',''digest'',''pest_risk'') NOT NULL', 'SELECT 1');
PREPARE vayuma_enum_stmt FROM @s; EXECUTE vayuma_enum_stmt; DEALLOCATE PREPARE vayuma_enum_stmt;

-- ============================================================================
-- 003_finance_ledger
-- ============================================================================
CREATE TABLE IF NOT EXISTS farm_expenses (
  id INT NOT NULL AUTO_INCREMENT,
  farm_id INT NOT NULL,
  user_id INT NOT NULL,
  crop_id INT NULL,
  plot_id INT NULL,
  expense_name VARCHAR(120) NOT NULL,
  expense_category ENUM('seed','fertilizer','pesticide','labor','fuel','equipment','irrigation','transport','veterinary','other') NOT NULL DEFAULT 'other',
  amount DECIMAL(12,2) NOT NULL,
  currency VARCHAR(8) NOT NULL DEFAULT 'KES',
  expense_date DATE NOT NULL,
  notes VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_expense_user_date (user_id, expense_date),
  KEY idx_expense_farm (farm_id, expense_date),
  KEY idx_expense_category (expense_category)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS farm_sales (
  id INT NOT NULL AUTO_INCREMENT,
  farm_id INT NOT NULL,
  user_id INT NOT NULL,
  crop_id INT NULL,
  plot_id INT NULL,
  sale_category ENUM('produce','livestock','other') NOT NULL DEFAULT 'produce',
  sale_name VARCHAR(120) NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  currency VARCHAR(8) NOT NULL DEFAULT 'KES',
  quantity DECIMAL(12,2) NULL,
  quantity_unit VARCHAR(40) NULL,
  sale_date DATE NOT NULL,
  notes VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_sale_user_date (user_id, sale_date),
  KEY idx_sale_farm (farm_id, sale_date),
  KEY idx_sale_category (sale_category)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Live databases created before this round carry the 8-value enum: widen it.
SET @e := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_expenses' AND COLUMN_NAME='expense_category'
    AND DATA_TYPE='enum' AND COLUMN_TYPE NOT LIKE '%''veterinary''%');
SET @s := IF(@e>0, 'ALTER TABLE farm_expenses MODIFY COLUMN expense_category ENUM(''seed'',''fertilizer'',''pesticide'',''labor'',''fuel'',''equipment'',''irrigation'',''transport'',''veterinary'',''other'') NOT NULL DEFAULT ''other''', 'SELECT 1');
PREPARE vayuma_fin_stmt FROM @s; EXECUTE vayuma_fin_stmt; DEALLOCATE PREPARE vayuma_fin_stmt;

-- Admin control room: one last-seen timestamp per signed-in account (no IP,
-- session identifier, route, or device data). "Online" means seen in 5 minutes.
CREATE TABLE IF NOT EXISTS user_presence (
  user_id INT NOT NULL,
  last_seen DATETIME NOT NULL,
  PRIMARY KEY (user_id),
  KEY idx_user_presence_last_seen (last_seen)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
