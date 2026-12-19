-- Shared weather-provider cooldowns prevent concurrent dashboard requests
-- from stampeding Open-Meteo after a 429 or transient outage. This is additive
-- and stores no forecast data or user-visible location text.
CREATE TABLE IF NOT EXISTS farm_weather_retry_state (
  farm_id INT NOT NULL,
  user_id INT NOT NULL,
  location_key CHAR(64) NOT NULL,
  failure_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  retry_after DATETIME NOT NULL,
  last_status SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (farm_id),
  KEY idx_weather_retry_user (user_id, retry_after)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
