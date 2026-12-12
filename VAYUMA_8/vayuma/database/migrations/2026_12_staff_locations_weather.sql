-- VAYUMA: staff-onboarding locations + ward-level weather coordinates.
-- 1) administrative_units gains centroid coordinates so ward-level selections
--    resolve to real coordinates for Open-Meteo forecasts.
-- 2) onboarding_records gains the structured Kenyan location (county ->
--    sub-county -> ward) captured by staff, plus optional GPS, so the same
--    location flows into farmer dashboards and weather.
-- 3) onboarding_record_events records who changed what on a record.
-- Idempotent: guarded ALTERs, re-running changes nothing.

USE vayuma_db;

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
