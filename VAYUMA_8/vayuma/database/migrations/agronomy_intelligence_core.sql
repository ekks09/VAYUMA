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
 'Top-dressing with CAN (Calcium Ammonium Nitrate) is commonly recommended when the crop is about knee high, roughly 4-6 weeks after planting, placed 10-15 cm away from the stem. In high-rainfall areas a second split is often applied before tasseling (about 8-10 weeks after planting). Growth-stage timing matters more than calendar dates because varieties grow at different speeds.',
 'Plan one CAN top-dress when maize is knee high (about 4-6 weeks after planting) and, where rainfall is good, a second before tasseling. Follow current product and soil-test guidance for rates.',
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
 'Coffee is a long-lived perennial with an annual maintenance cycle: pruning is commonly done after the main harvest, removing old or exhausted branches, suckers and low-hanging growth to keep the bush open and productive. Coffee also needs recurring nutrition, mulching and pest/disease monitoring (including coffee berry disease and leaf rust watches in suitable seasons). Exact local timing varies by region and variety.',
 'Plan an annual pruning round after your main harvest and monitor for pests and disease through the year; confirm local timing with your county extension office or factory agronomist.',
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
 'Check germination and fill gaps', 'Walk the field about a week after planting; where germination failed, refill gaps promptly with the same variety.', 'anchor_offset', 7, 0, 7, NULL, NULL, NULL, NULL, NULL, NULL, 0, 'normal',
 (SELECT id FROM agro_knowledge_records WHERE slug='maize-crop-profile'), 'Early establishment check.', 1, 1),
('maize-weeding-rounds', 'Maize: weed control rounds', 'Maize', 'crop', 'annual', 'vegetative', 'weed_control', 'weed_management',
 'Weed the maize field (round #n)', 'Keep the crop weed-free, especially in the first six weeks; avoid damaging roots.', 'recurring_interval', NULL, 2, 3, 21, 21, 63, 3, NULL, NULL, 0, 'high',
 (SELECT id FROM agro_knowledge_records WHERE slug='maize-crop-profile'), 'Critical early weed control window.', 1, 1),
('maize-topdress-1', 'Maize: first top-dressing (knee height)', 'Maize', 'crop', 'annual', 'vegetative', 'fertiliser_application', 'fertilisation',
 'Top-dress maize (first CAN round)', 'Maize is around knee height now: apply the first CAN top-dress about 10-15 cm from stems. Confirm the rate for your soils with your extension office or soil test.', 'anchor_offset', 32, 7, 10, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'high',
 (SELECT id FROM agro_knowledge_records WHERE slug='maize-topdressing'), 'CAN at knee height, about 4-6 weeks after planting.', 1, 1),
('maize-topdress-2', 'Maize: optional second top-dressing (pre-tasseling)', 'Maize', 'crop', 'annual', 'vegetative', 'fertiliser_application', 'fertilisation',
 'Optional second top-dress before tasseling', 'In high-rainfall areas a second CAN split is often applied before tasseling. Skip if the crop looks oversupplied or rains are poor; confirm locally.', 'anchor_offset', 63, 7, 7, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'normal',
 (SELECT id FROM agro_knowledge_records WHERE slug='maize-topdressing'), 'Second split 8-10 weeks where rainfall allows.', 1, 1),
('maize-pest-scouting', 'Maize: pest and disease scouting rounds', 'Maize', 'crop', 'annual', 'vegetative', 'pest_disease_scouting', 'pest_disease',
 'Scout maize for pests (e.g. fall armyworm)', 'Inspect leaves and whorls for fall armyworm and other pests; act early using label-approved options and record what you find.', 'recurring_interval', NULL, 1, 2, 14, 7, 91, 12, NULL, NULL, 0, 'normal',
 (SELECT id FROM agro_knowledge_records WHERE slug='maize-crop-profile'), 'Regular scouting is standard extension advice.', 1, 1),
('maize-harvest-window', 'Maize: harvest window opens', 'Maize', 'crop', 'annual', 'maturation', 'harvest', 'harvest',
 'Maize harvest window (variety-dependent)', 'Early varieties may be ready from about 4 months after planting; late highland varieties take up to about 5 months. Judge readiness on the crop (dry husks, hard grain) and dry grain properly before storage.', 'anchor_offset', 140, 20, 40, NULL, NULL, NULL, NULL, NULL, NULL, 0, 'high',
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
 'Tomato harvest begins (variety-dependent)', 'Fruit typically starts ripening about 2-4 months after transplanting depending on variety; pick at appropriate maturity and handle carefully.', 'anchor_offset', 75, 15, 45, NULL, NULL, NULL, NULL, NULL, NULL, 0, 'normal',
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
 'Coffee pruning round', 'Prune after the main harvest: remove exhausted branches and suckers and keep the bush open. Confirm local timing with your extension office or factory agronomist.', 'seasonal_date', NULL, 20, 40, NULL, NULL, NULL, NULL, 2, 15, 0, 'normal',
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
 'Rain probability of {value}% is forecast in the next {window} day(s). Rain soon after spraying can wash products off before they work. If you must spray, check the label rain guidance and re-check the forecast.',
 'Forecast model estimate; local showers can differ.', 'normal', 1),
('fertiliser-rain-flag', 'fertilisation', NULL, 'precipitation_sum', 'gte', 20, 2,
 'Heavy rain forecast around a fertiliser activity',
 'About {value} mm of rain is forecast in the next {window} day(s). Heavy rain soon after fertiliser application can wash nutrients away. Where practical, time top-dressing so it is not immediately followed by the heaviest rain.',
 'Forecast model estimate; verify with local observations.', 'normal', 1),
('planting-rain-flag', 'planting', NULL, 'precipitation_probability', 'gte', 70, 2,
 'Rain expected around a planting activity',
 'Rain probability of {value}% is forecast in the next {window} day(s). Planting just ahead of reliable rain can help germination, but waterlogging harms many seeds. Check your soil drainage before proceeding.',
 'Forecast model estimate; do not treat as a guaranteed rainfall event.', 'normal', 1),
('irrigation-heat-flag', 'irrigation', NULL, 'temp_max', 'gte', 32, 2,
 'Very hot days forecast — check water needs',
 'Daytime temperatures of about {value} °C are forecast in the next {window} day(s). Hot, dry conditions raise crop water demand. Check soil moisture before irrigating and water efficiently.',
 'Forecast model estimate; verify field soil moisture.', 'normal', 1);
