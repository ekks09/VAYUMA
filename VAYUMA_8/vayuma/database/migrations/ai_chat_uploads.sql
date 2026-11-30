-- VAYUMA — AI chat image uploads (Phase 7 hardening+, migration 21).
-- Additive and idempotent. Tracks farmer-attached crop photos used for
-- vision-assisted advice. Only metadata is stored here; the image files
-- themselves live under uploads/ai/ with random names. Rollback:
-- DROP TABLE ai_chat_uploads; (and delete the uploads/ai directory).

CREATE TABLE IF NOT EXISTS ai_chat_uploads (
  id BIGINT NOT NULL AUTO_INCREMENT,
  attachment_id CHAR(32) NOT NULL,
  user_id INT NOT NULL,
  stored_name VARCHAR(80) NOT NULL,
  mime_type VARCHAR(40) NOT NULL,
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
