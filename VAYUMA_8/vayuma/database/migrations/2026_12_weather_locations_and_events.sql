-- VAYUMA: Saved weather locations and personal calendar events.
-- Adds the tables behind the dashboard "Today" hub (lib/today_hub.php):
--   user_weather_locations  extra places a member checks weather for (second
--                           plot, ward, market town). The registered farm is
--                           always listed first and is NOT stored here; a row
--                           with is_primary = 1 replaces it as the default.
--                           coord_source says how the point was found:
--                           gps (device, opt-in), ward / subcounty (place-name
--                           lookup inside the chosen county) or county (county
--                           centre; shown as approximate).
--   user_calendar_events    events a member adds from the date strip or the
--                           calendar drawer (api/calendar_events.php).
-- Idempotent: CREATE TABLE IF NOT EXISTS only. Safe to re-run. Nothing is dropped.
-- Works on MySQL 8 and TiDB Cloud. Before it runs, the hub still shows farm
-- weather and the date strip; adding locations or events shows a clear
-- "needs a database update" message.

USE vayuma_db;

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS user_weather_locations (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  label VARCHAR(60) NOT NULL,
  county VARCHAR(80) NOT NULL,
  subcounty VARCHAR(100) DEFAULT NULL,
  ward VARCHAR(100) DEFAULT NULL,
  latitude DECIMAL(9,6) NOT NULL,
  longitude DECIMAL(9,6) NOT NULL,
  coord_source VARCHAR(12) NOT NULL DEFAULT 'county',
  is_primary TINYINT(1) NOT NULL DEFAULT 0,
  sort_order INT NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_user_weather_locations_user (user_id, sort_order),
  CONSTRAINT fk_user_weather_locations_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_calendar_events (
  id BIGINT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  title VARCHAR(120) NOT NULL,
  event_date DATE NOT NULL,
  event_time TIME DEFAULT NULL,
  category VARCHAR(20) NOT NULL DEFAULT 'general',
  location_label VARCHAR(120) DEFAULT NULL,
  notes VARCHAR(1000) DEFAULT NULL,
  is_completed TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_user_calendar_events_day (user_id, event_date, event_time),
  CONSTRAINT fk_user_calendar_events_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
