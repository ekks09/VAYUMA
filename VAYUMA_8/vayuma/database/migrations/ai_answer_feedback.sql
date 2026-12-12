-- VAYUMA — AI answer feedback (Phase 7, Milestone 7.2).
-- Additive and idempotent. Persists the existing in-chat helpful/not-helpful
-- ratings (previously session-only) as anonymous per-answer rows for the
-- administrator quality dashboard. No conversation text is stored — only the
-- response identifier, the rating, and which member gave it (for abuse
-- accounting). Rollback: DROP TABLE ai_answer_feedback;

USE vayuma_db;

CREATE TABLE IF NOT EXISTS ai_answer_feedback (
  id BIGINT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  message_id CHAR(32) NOT NULL,
  helpful TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ai_feedback_message (user_id, message_id),
  KEY idx_ai_feedback_helpful (helpful),
  CONSTRAINT fk_ai_feedback_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
