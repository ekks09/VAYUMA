-- =============================================================================
-- VAYUMA · TiDB password-recovery tables  (RUNNABLE, OPTIONAL)
-- -----------------------------------------------------------------------------
-- Part of the broader TiDB change set. Only needed when password recovery is
-- enabled. Requires users.email_identity (created by identity_and_onboarding.sql).
--
-- Safe to re-run (CREATE TABLE IF NOT EXISTS). Apply with the same method as the
-- other migrations, AFTER identity_and_onboarding.sql.
-- =============================================================================

CREATE TABLE IF NOT EXISTS password_reset_tokens (
    user_id INT NOT NULL PRIMARY KEY,
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    email_identity VARCHAR(190) NOT NULL,
    created_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    UNIQUE KEY uq_reset_token_hash (token_hash),
    KEY idx_reset_expires (expires_at),
    CONSTRAINT fk_password_reset_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS password_reset_limits (
    scope VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    subject_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    window_started_at DATETIME NOT NULL,
    attempts INT NOT NULL DEFAULT 0,
    PRIMARY KEY (scope, subject_hash),
    KEY idx_reset_limit_window (window_started_at)
);
