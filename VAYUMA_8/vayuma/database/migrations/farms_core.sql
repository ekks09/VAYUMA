-- =============================================================================
-- VAYUMA · Farms core data model  (RUNNABLE, TiDB-safe)
-- -----------------------------------------------------------------------------
-- Foundation for farmer onboarding and the future TRIX workspace:
--   farms                     one farmer may own MANY farms
--   farm_locations            1:1 geographic record per farm
--   farm_crops                crops/livestock cultivated on each farm
--   farm_activities           farm operations log (structure for future modules)
--   farmer_onboarding_progress saved farm-setup wizard state per account
--
-- Design notes:
--   * Ownership is always through farms.user_id (single source of truth);
--     every child row resolves to an owning account via farms.
--   * farm_locations stores catalogue ids when chosen from administrative_units
--     (phase1_location_foundation.sql) AND plain names for the clearly labelled
--     manual fallback, so the wizard never pretends manual text is a verified
--     lookup. No hard FK on administrative_units keeps this migration
--     order-independent; referential integrity is enforced in application code.
--   * All tables are CREATE IF NOT EXISTS — safe to re-run.
-- =============================================================================

USE vayuma_db;

CREATE TABLE IF NOT EXISTS farms (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  farm_name VARCHAR(150) NOT NULL,
  farm_size DECIMAL(10,2) NULL,
  farm_size_unit VARCHAR(40) NOT NULL DEFAULT 'acres',
  land_tenure VARCHAR(60) NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'active',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_farms_user (user_id),
  CONSTRAINT fk_farms_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS farm_locations (
  farm_id INT NOT NULL,
  county_id INT NULL,
  sub_county_id INT NULL,
  ward_id INT NULL,
  county_name VARCHAR(120) NULL,
  sub_county_name VARCHAR(120) NULL,
  ward_name VARCHAR(120) NULL,
  village VARCHAR(150) NULL,
  latitude DECIMAL(9,6) NULL,
  longitude DECIMAL(9,6) NULL,
  location_source VARCHAR(20) NOT NULL DEFAULT 'catalogue',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (farm_id),
  KEY idx_farm_locations_county (county_id),
  CONSTRAINT fk_farm_locations_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS farm_crops (
  id INT NOT NULL AUTO_INCREMENT,
  farm_id INT NOT NULL,
  crop_name VARCHAR(120) NOT NULL,
  crop_category VARCHAR(20) NOT NULL DEFAULT 'crop',
  production_type VARCHAR(20) NOT NULL DEFAULT 'seasonal',
  is_primary TINYINT(1) NOT NULL DEFAULT 0,
  planting_date DATE NULL,
  plantation_type VARCHAR(80) NULL,
  establishment_date DATE NULL,
  variety VARCHAR(120) NULL,
  acreage DECIMAL(10,4) NULL,
  harvest_start DATE NULL,
  harvest_end DATE NULL,
  target_yield DECIMAL(12,2) NULL,
  target_yield_unit VARCHAR(12) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_farm_crops_farm (farm_id),
  CONSTRAINT fk_farm_crops_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS farm_activities (
  id BIGINT NOT NULL AUTO_INCREMENT,
  farm_id INT NOT NULL,
  user_id INT NOT NULL,
  activity_type VARCHAR(60) NOT NULL,
  description VARCHAR(255) NULL,
  activity_date DATE NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_farm_activities_farm (farm_id, activity_date),
  CONSTRAINT fk_farm_activities_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE CASCADE,
  CONSTRAINT fk_farm_activities_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS farmer_onboarding_progress (
  user_id INT NOT NULL,
  current_step VARCHAR(20) NOT NULL DEFAULT 'welcome',
  identity_done TINYINT(1) NOT NULL DEFAULT 0,
  location_done TINYINT(1) NOT NULL DEFAULT 0,
  baseline_done TINYINT(1) NOT NULL DEFAULT 0,
  review_done TINYINT(1) NOT NULL DEFAULT 0,
  active_farm_id INT NULL,
  agronomic_consent_at DATETIME NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id),
  CONSTRAINT fk_farm_onboarding_progress_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
