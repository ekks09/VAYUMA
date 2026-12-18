-- Additive, idempotent weather ground-truth reports.
-- This migration creates one new table; it does not alter or remove existing data.
CREATE TABLE IF NOT EXISTS farm_weather_ground_observations (
  id BIGINT NOT NULL AUTO_INCREMENT,
  farm_id INT NOT NULL,
  user_id INT NOT NULL,
  rain_observed TINYINT(1) NOT NULL,
  reported_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_fwgo_farm_recent (farm_id, reported_at, id),
  KEY idx_fwgo_user_recent (user_id, reported_at),
  CONSTRAINT fk_fwgo_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE CASCADE,
  CONSTRAINT fk_fwgo_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
