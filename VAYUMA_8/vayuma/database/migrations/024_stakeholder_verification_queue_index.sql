-- Phase 7 (2026-12-19): index the verification review-queue access pattern.
-- admin_verification.php counts by status (GROUP BY) and lists by
-- (status filter) ORDER BY updated_at DESC — both are served by these
-- composite keys. Additive and idempotent: guarded through
-- information_schema so a fresh schema that already shipped the index is a
-- no-op. Never drops or rewrites existing keys or data.
USE vayuma_db;

SET @has_queue_idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'stakeholder_profiles'
    AND INDEX_NAME = 'idx_verification_status_updated'
);
SET @sql := IF(@has_queue_idx = 0,
  'ALTER TABLE stakeholder_profiles ADD INDEX idx_verification_status_updated (verification_status, updated_at)',
  'SELECT 1');
PREPARE vf_queue_idx_stmt FROM @sql;
EXECUTE vf_queue_idx_stmt;
DEALLOCATE PREPARE vf_queue_idx_stmt;

SET @has_role_idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'stakeholder_profiles'
    AND INDEX_NAME = 'idx_verification_role_status'
);
SET @sql := IF(@has_role_idx = 0,
  'ALTER TABLE stakeholder_profiles ADD INDEX idx_verification_role_status (role, verification_status)',
  'SELECT 1');
PREPARE vf_role_idx_stmt FROM @sql;
EXECUTE vf_role_idx_stmt;
DEALLOCATE PREPARE vf_role_idx_stmt;
