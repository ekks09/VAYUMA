-- VAYUMA — Farm season objectives (Phase 7 UX tranche).
-- Motivating, farmer-owned objectives to track per farm/season. Honest and
-- self-reported: progress is entered by the farmer, never estimated.
-- Additive and idempotent. Rollback: DROP TABLE farm_objectives;

USE vayuma_db;

CREATE TABLE IF NOT EXISTS farm_objectives (
  id BIGINT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  farm_id INT NULL,
  title VARCHAR(160) NOT NULL,
  target_note VARCHAR(300) NULL,
  due_date DATE NULL,
  progress TINYINT UNSIGNED NOT NULL DEFAULT 0,
  status ENUM('open','achieved','closed') NOT NULL DEFAULT 'open',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_objectives_user (user_id, status),
  KEY idx_objectives_farm (farm_id),
  CONSTRAINT fk_objectives_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
