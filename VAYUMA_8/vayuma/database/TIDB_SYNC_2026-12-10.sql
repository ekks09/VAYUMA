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
