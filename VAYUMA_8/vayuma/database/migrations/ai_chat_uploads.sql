-- VAYUMA — AI chat uploads: photos and documents (Phase 7 hardening+, migration 21).
-- Additive and idempotent. Tracks farmer-attached crop photos used for
-- vision-assisted advice. Only metadata is stored here; the image files
-- themselves live under uploads/ai/ with random names. Rollback:
-- DROP TABLE ai_chat_uploads; (and delete the uploads/ai directory).

USE vayuma_db;

CREATE TABLE IF NOT EXISTS ai_chat_uploads (
  id BIGINT NOT NULL AUTO_INCREMENT,
  attachment_id CHAR(32) NOT NULL,
  user_id INT NOT NULL,
  stored_name VARCHAR(80) NOT NULL,
  mime_type VARCHAR(100) NOT NULL,
  size_bytes INT UNSIGNED NOT NULL,
  width_px INT UNSIGNED NULL,
  height_px INT UNSIGNED NULL,
  used_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ai_upload_attachment (attachment_id),
  KEY idx_ai_upload_user (user_id),
  CONSTRAINT fk_ai_upload_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Document attachments (PDF, Word, TXT, CSV, Markdown) arrived after this
-- table was first created. The Word mime type is 71 characters, so widen
-- mime_type on existing installs. Guarded and idempotent; widening a VARCHAR
-- never truncates or rewrites existing values. Rollback: not needed (a wider
-- column is backward compatible).
SET @col_len := (SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ai_chat_uploads' AND COLUMN_NAME='mime_type');
SET @stmt := IF(@col_len IS NOT NULL AND @col_len < 100,
  'ALTER TABLE ai_chat_uploads MODIFY COLUMN mime_type VARCHAR(100) NOT NULL',
  'SELECT 1');
PREPARE vayuma_stmt FROM @stmt; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

