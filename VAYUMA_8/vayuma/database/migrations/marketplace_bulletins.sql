-- VAYUMA — Marketplace bulletins (Phase 7 UX tranche).
-- Admin/staff-curated availability announcements: what produce is available,
-- in what quantity/region. Farmers are alerted through the ONE notification
-- writer when a bulletin is published. Contact details are never stored.
-- Additive and idempotent. Rollback: DROP TABLE marketplace_bulletins;

USE vayuma_db;

CREATE TABLE IF NOT EXISTS marketplace_bulletins (
  id BIGINT NOT NULL AUTO_INCREMENT,
  title VARCHAR(160) NOT NULL,
  produce_name VARCHAR(120) NOT NULL,
  category VARCHAR(60) NULL,
  quantity_available VARCHAR(120) NULL,
  unit VARCHAR(30) NULL,
  price_range VARCHAR(120) NULL,
  region VARCHAR(120) NULL,
  notes VARCHAR(500) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 0,
  created_by INT NOT NULL,
  published_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_bulletins_active (is_active, published_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
