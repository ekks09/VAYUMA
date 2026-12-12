-- VAYUMA — 2026-12-11 Smart Farm Log model.
--
-- Replaces the old long-form logging method with a farmer-aware journal
-- tied to Kenyan planting/harvesting times and KALRO crop science.
--
--   crop_catalog_kalro  KALRO crop/variety reference (zones + windows)
--   farm_log_entries    unified smart journal (activity|expense|income|
--                       harvest|livestock|input|note)
--
-- Legacy logging tables (farm_activities, farmer_daily_tasks, ...) are NOT
-- dropped here: the dashboard/calendar/AI stack still reads them. All new
-- writes flow through farm_log_entries (dual-write keeps them in sync) and
-- the backfill below migrates history into the journal. A later cleanup
-- migration drops the legacy tables once those surfaces are ported.

USE vayuma_db;

CREATE TABLE IF NOT EXISTS crop_catalog_kalro (
  id INT NOT NULL AUTO_INCREMENT,
  crop_name VARCHAR(80) NOT NULL,
  variety_name VARCHAR(80) NOT NULL,
  agro_zones VARCHAR(120) NOT NULL DEFAULT 'highland,midland,semi-arid,coastal',
  planting_start_month TINYINT NOT NULL,
  planting_end_month TINYINT NOT NULL,
  days_to_maturity INT NOT NULL,
  harvest_start_month TINYINT NOT NULL,
  harvest_end_month TINYINT NOT NULL,
  source VARCHAR(60) NOT NULL DEFAULT 'KALRO',
  PRIMARY KEY (id),
  KEY idx_kalro_crop (crop_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS farm_log_entries (
  id INT NOT NULL AUTO_INCREMENT,
  farm_id INT NOT NULL,
  user_id INT NOT NULL,
  crop_id INT DEFAULT NULL,
  entry_type VARCHAR(20) NOT NULL,
  title VARCHAR(160) NOT NULL,
  amount_kes DECIMAL(12,2) DEFAULT NULL,
  quantity DECIMAL(12,2) DEFAULT NULL,
  unit VARCHAR(24) DEFAULT NULL,
  category VARCHAR(40) DEFAULT NULL,
  notes TEXT,
  happened_on DATE NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_farm_log_farm_date (farm_id, happened_on),
  KEY idx_farm_log_type (entry_type),
  CONSTRAINT fk_farm_log_farm FOREIGN KEY (farm_id)
    REFERENCES farms (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- KALRO reference catalog for Kenyan production (varieties grown under
-- KALRO/KEPHIS recommendation across the main agro-ecological zones).
INSERT INTO crop_catalog_kalro (crop_name, variety_name, agro_zones, planting_start_month, planting_end_month, days_to_maturity, harvest_start_month, harvest_end_month) VALUES
  ('Maize', 'H614D', 'highland,midland', 3, 5, 120, 7, 9),
  ('Maize', 'H6213', 'highland', 3, 5, 125, 7, 9),
  ('Maize', 'DK8031', 'midland,semi-arid', 10, 12, 110, 1, 3),
  ('Maize', 'Katumani Composite B', 'semi-arid', 10, 12, 90, 1, 3),
  ('Beans', 'Rosecoco', 'highland,midland', 3, 5, 75, 6, 8),
  ('Beans', 'Mwezi Moja', 'midland,semi-arid', 10, 12, 60, 1, 2),
  ('Beans', 'KAT B1', 'highland', 3, 5, 70, 6, 8),
  ('Beans', 'Yellow Bean', 'highland,midland', 10, 12, 65, 1, 3),
  ('Wheat', 'Kenya Fahari', 'highland', 6, 8, 120, 10, 12),
  ('Sorghum', 'Gadam', 'semi-arid', 10, 12, 105, 2, 4),
  ('Millet', 'KAT/PMI 3', 'semi-arid', 10, 12, 90, 1, 3),
  ('Rice', 'Basmati 370', 'coastal,midland', 4, 6, 150, 9, 11),
  ('Rice', 'IR 2793-80-1', 'coastal', 4, 6, 145, 9, 11),
  ('Potato', 'Shangi', 'highland', 2, 4, 105, 5, 7),
  ('Potato', 'Kenya Mwea', 'highland', 7, 9, 110, 10, 12),
  ('Sweet Potato', 'KSP 20', 'midland,coastal', 3, 6, 120, 7, 10),
  ('Cassava', 'Kibanda Meno', 'midland,coastal', 3, 5, 300, 12, 5),
  ('Arrow Root', 'Dasheen', 'midland,coastal', 3, 5, 240, 12, 4),
  ('Banana', 'Grand Naine', 'highland,midland', 1, 12, 300, 1, 12),
  ('Coffee', 'Ruiru 11', 'highland', 3, 5, 540, 10, 12),
  ('Tea', 'TRFK 306/1', 'highland', 1, 12, 540, 1, 12),
  ('Avocado', 'Hass', 'highland,midland', 2, 4, 480, 8, 11),
  ('Mango', 'Apple Mango', 'midland,coastal', 1, 3, 360, 7, 10),
  ('Tomato', 'Roma VF', 'highland,midland', 1, 3, 85, 4, 6),
  ('Tomato', 'Anna F1', 'midland,coastal', 7, 9, 80, 10, 12),
  ('Onion', 'Red Creole', 'midland,semi-arid', 3, 5, 115, 7, 9),
  ('Kale (Sukuma Wiki)', 'Kale Mzizi', 'highland,midland', 1, 12, 45, 1, 12),
  ('Cabbage', 'Copenhagen Market', 'highland', 2, 4, 90, 5, 7),
  ('Spinach', 'African Spinach', 'highland,midland', 1, 12, 40, 1, 12),
  ('Carrot', 'Nantes', 'highland', 2, 5, 100, 5, 8),
  ('French Bean', 'Serengeti', 'highland', 1, 3, 60, 3, 5),
  ('Groundnuts', 'ICGV-SM 90704', 'midland,semi-arid', 4, 6, 110, 8, 10),
  ('Soybean', 'Nyala', 'midland', 3, 5, 115, 7, 9),
  ('Sunflower', 'Record', 'semi-arid', 10, 12, 105, 2, 4),
  ('Sesame', 'Sikima', 'semi-arid', 10, 12, 100, 2, 4),
  ('Sugarcane', 'CO 421', 'midland,coastal', 1, 12, 360, 1, 12),
  ('Cotton', 'Hart 89M', 'midland,semi-arid', 4, 6, 150, 9, 12),
  ('Cotton', 'Bt Cotton', 'midland,semi-arid', 4, 6, 150, 9, 12)
ON DUPLICATE KEY UPDATE crop_name = VALUES(crop_name), variety_name = VALUES(variety_name),
  agro_zones = VALUES(agro_zones), planting_start_month = VALUES(planting_start_month),
  planting_end_month = VALUES(planting_end_month), days_to_maturity = VALUES(days_to_maturity),
  harvest_start_month = VALUES(harvest_start_month), harvest_end_month = VALUES(harvest_end_month);

-- Backfill: one-time history migration (guarded so re-runs are safe).
INSERT INTO farm_log_entries (farm_id, user_id, entry_type, title, notes, happened_on)
SELECT fa.farm_id, fa.user_id, 'activity', fa.activity_type, fa.description, fa.activity_date
FROM farm_activities fa
WHERE NOT EXISTS (
  SELECT 1 FROM farm_log_entries le
  WHERE le.farm_id = fa.farm_id AND le.happened_on = fa.activity_date
    AND le.title = fa.activity_type AND le.notes = fa.description
);
