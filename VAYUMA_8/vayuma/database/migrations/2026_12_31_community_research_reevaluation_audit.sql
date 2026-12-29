-- Audit trail for editorial re-evaluation of community_research_sources.
-- Additive only: creates one new table. Does not change any existing row.
-- Applied manually to the hosted TiDB database vayuma_db (reported 29 December 2026).
USE vayuma_db;

CREATE TABLE IF NOT EXISTS community_research_policy_audit (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  external_id CHAR(64) NOT NULL,
  policy_version VARCHAR(32) NOT NULL,
  actor_user_id INT NOT NULL COMMENT 'users.id (INT)',
  before_state JSON NOT NULL,
  after_state JSON NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_policy_audit_external (external_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
