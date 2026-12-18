-- ============================================================================
-- VAYUMA — Schema migration tracking table
-- Records which migration files have been applied so the auto-runner
-- (scripts/auto_migrate.php) only applies each migration once.
-- Safe to re-run: CREATE TABLE IF NOT EXISTS.
-- ============================================================================

CREATE TABLE IF NOT EXISTS schema_migrations (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  migration VARCHAR(255) NOT NULL,
  applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  checksum CHAR(40) NULL,           -- sha1 of the migration file contents
  UNIQUE KEY uq_schema_migrations (migration)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
