-- =============================================================================
-- VAYUMA · Farmer stage mastery, location verification, community circles,
--          buyer requests & commodity prices (additive, TiDB-safe, idempotent)
-- -----------------------------------------------------------------------------
--   farm_crops.current_stage / stage_updated_at
--       Manual lifecycle override set by the farmer ("Mark next stage").
--       NULL = derive the stage from planting_date + the crop profile.
--   farm_locations.verification_status / verification_method / verified_at
--       'pending' until the farm is verified (GPS pin + official
--       county/sub-county/ward, or a field-officer decision). Default keeps
--       every existing farm honestly pending.
--   farmer_circles / farmer_circle_members / farmer_circle_posts /
--   farmer_circle_group_buys
--       County & enterprise circles: pest alerts, rainfall notes, agronomy
--       Q&A, pinned extension advisories and pooled input/machinery orders.
--   buyer_requests
--       Open buyer demand matched against a farmer's crops + county on the
--       dashboard ("Offer Produce").
--   commodity_prices
--       Admin-entered market prices (Wakulima, Kongowea, Eldoret, Kisumu…).
--       The dashboard ticker falls back to live produce_listings aggregates
--       while this table is empty — no invented figures.
-- All statements are CREATE/ALTER-if-missing — safe to re-run.
-- =============================================================================

-- ---------------------------------------------------------------- farm_crops
USE vayuma_db;

SET @i := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'farm_crops' AND column_name = 'current_stage');
SET @s := IF(@i = 0, 'ALTER TABLE farm_crops ADD COLUMN current_stage VARCHAR(40) NULL', 'SELECT "current_stage exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'farm_crops' AND column_name = 'stage_updated_at');
SET @s := IF(@i = 0, 'ALTER TABLE farm_crops ADD COLUMN stage_updated_at DATETIME NULL', 'SELECT "stage_updated_at exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ------------------------------------------------------------ farm_locations
SET @i := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'farm_locations' AND column_name = 'verification_status');
SET @s := IF(@i = 0, 'ALTER TABLE farm_locations ADD COLUMN verification_status VARCHAR(20) NOT NULL DEFAULT ''pending''', 'SELECT "verification_status exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'farm_locations' AND column_name = 'verification_method');
SET @s := IF(@i = 0, 'ALTER TABLE farm_locations ADD COLUMN verification_method VARCHAR(60) NULL', 'SELECT "verification_method exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'farm_locations' AND column_name = 'verified_at');
SET @s := IF(@i = 0, 'ALTER TABLE farm_locations ADD COLUMN verified_at DATETIME NULL', 'SELECT "verified_at exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ------------------------------------------------------------------- circles
CREATE TABLE IF NOT EXISTS farmer_circles (
  id BIGINT NOT NULL AUTO_INCREMENT,
  county_name VARCHAR(120) NOT NULL,
  enterprise_key VARCHAR(80) NOT NULL DEFAULT 'general',
  enterprise_label VARCHAR(120) NOT NULL,
  name VARCHAR(160) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_farmer_circles_county_enterprise (county_name, enterprise_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS farmer_circle_members (
  circle_id BIGINT NOT NULL,
  user_id INT NOT NULL,
  farm_id INT NULL,
  joined_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (circle_id, user_id),
  KEY idx_circle_members_user (user_id),
  CONSTRAINT fk_circle_members_circle FOREIGN KEY (circle_id) REFERENCES farmer_circles(id) ON DELETE CASCADE,
  CONSTRAINT fk_circle_members_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_circle_members_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS farmer_circle_posts (
  id BIGINT NOT NULL AUTO_INCREMENT,
  circle_id BIGINT NOT NULL,
  user_id INT NOT NULL,
  kind VARCHAR(24) NOT NULL DEFAULT 'update',
  title VARCHAR(160) NOT NULL,
  body TEXT NULL,
  is_pinned TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_circle_posts_feed (circle_id, is_pinned, created_at),
  CONSTRAINT fk_circle_posts_circle FOREIGN KEY (circle_id) REFERENCES farmer_circles(id) ON DELETE CASCADE,
  CONSTRAINT fk_circle_posts_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS farmer_circle_group_buys (
  id BIGINT NOT NULL AUTO_INCREMENT,
  circle_id BIGINT NOT NULL,
  organizer_id INT NOT NULL,
  item_name VARCHAR(160) NOT NULL,
  quantity DECIMAL(12,2) NULL,
  unit VARCHAR(40) NULL,
  target_price DECIMAL(12,2) NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'open',
  closes_at DATE NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_group_buys_circle_status (circle_id, status),
  CONSTRAINT fk_group_buys_circle FOREIGN KEY (circle_id) REFERENCES farmer_circles(id) ON DELETE CASCADE,
  CONSTRAINT fk_group_buys_organizer FOREIGN KEY (organizer_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------ buyer requests
CREATE TABLE IF NOT EXISTS buyer_requests (
  id BIGINT NOT NULL AUTO_INCREMENT,
  buyer_user_id INT NOT NULL,
  crop_name VARCHAR(120) NOT NULL,
  category VARCHAR(60) NULL,
  county_name VARCHAR(120) NULL,
  quantity DECIMAL(12,2) NULL,
  unit VARCHAR(40) NULL,
  price_offer DECIMAL(12,2) NULL,
  price_unit VARCHAR(40) NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'open',
  expires_at DATE NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_buyer_requests_status_county (status, county_name),
  KEY idx_buyer_requests_crop (crop_name),
  CONSTRAINT fk_buyer_requests_buyer FOREIGN KEY (buyer_user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------- commodity prices
CREATE TABLE IF NOT EXISTS commodity_prices (
  id BIGINT NOT NULL AUTO_INCREMENT,
  commodity VARCHAR(120) NOT NULL,
  market VARCHAR(120) NOT NULL,
  county_name VARCHAR(120) NULL,
  unit VARCHAR(60) NOT NULL,
  price DECIMAL(12,2) NOT NULL,
  as_of DATE NOT NULL,
  source VARCHAR(60) NOT NULL DEFAULT 'manual',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_commodity_prices_lookup (commodity, market, as_of),
  KEY idx_commodity_prices_county (county_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
