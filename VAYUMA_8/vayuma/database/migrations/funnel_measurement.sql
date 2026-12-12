-- VAYUMA — Privacy-respecting funnel measurement (aggregate only).
-- Counts FIRST-STEP arrivals per day. No user identifiers, no sessions, no
-- cookies, no third-party trackers: a single daily counter per funnel step.
-- Read with: SELECT day, step, `count` FROM vayuma_funnel_counts ORDER BY day, step;

USE vayuma_db;

CREATE TABLE IF NOT EXISTS vayuma_funnel_counts (
  day DATE NOT NULL,
  step VARCHAR(32) NOT NULL,
  `count` INT UNSIGNED NOT NULL DEFAULT 0,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (day, step)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
