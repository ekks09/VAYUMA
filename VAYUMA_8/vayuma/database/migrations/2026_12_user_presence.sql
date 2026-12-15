-- VAYUMA: privacy-minimal admin dashboard presence for active account counts.
-- Stores one last-seen timestamp per account; no session IDs, IPs, URLs, or
-- device data. Dashboard defines "online" as activity in the last five minutes.
-- Idempotent; safe to re-run and safe for the app to operate without it.

USE vayuma_db;
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS user_presence (
  user_id INT NOT NULL,
  last_seen DATETIME NOT NULL,
  PRIMARY KEY (user_id),
  KEY idx_user_presence_last_seen (last_seen)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
