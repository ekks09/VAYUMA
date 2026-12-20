-- Persist farmer-uploaded Community images in the existing media table.
-- Run after 2026_12_community_posts_repair.sql (which creates community_post_media)
-- and before deploying the create_post.php database-blob writer. This filename
-- sorts after the existing Community repair migrations in auto_migrate.php.
-- Existing local_disk rows and image URLs are intentionally preserved.
USE vayuma_db;

SET @has_blob := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='community_post_media' AND COLUMN_NAME='blob_bytes');
SET @ddl := IF(@has_blob=0, 'ALTER TABLE community_post_media ADD COLUMN blob_bytes MEDIUMBLOB NULL', 'SELECT 1');
PREPARE community_stmt FROM @ddl; EXECUTE community_stmt; DEALLOCATE PREPARE community_stmt;

SET @has_driver := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='community_post_media' AND COLUMN_NAME='storage_driver');
SET @ddl := IF(@has_driver=0, 'ALTER TABLE community_post_media ADD COLUMN storage_driver VARCHAR(16) NOT NULL DEFAULT ''local_disk''', 'SELECT 1');
PREPARE community_stmt FROM @ddl; EXECUTE community_stmt; DEALLOCATE PREPARE community_stmt;

SET @has_hash := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='community_post_media' AND COLUMN_NAME='content_sha256');
SET @ddl := IF(@has_hash=0, 'ALTER TABLE community_post_media ADD COLUMN content_sha256 CHAR(64) NULL', 'SELECT 1');
PREPARE community_stmt FROM @ddl; EXECUTE community_stmt; DEALLOCATE PREPARE community_stmt;

SET @has_lookup := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='community_post_media' AND INDEX_NAME='idx_community_media_blob');
SET @ddl := IF(@has_lookup=0, 'CREATE INDEX idx_community_media_blob ON community_post_media (storage_driver, id)', 'SELECT 1');
PREPARE community_stmt FROM @ddl; EXECUTE community_stmt; DEALLOCATE PREPARE community_stmt;

-- scripts/auto_migrate.php records this file's relative migration path,
-- checksum, and applied_at in schema_migrations after successful execution.
