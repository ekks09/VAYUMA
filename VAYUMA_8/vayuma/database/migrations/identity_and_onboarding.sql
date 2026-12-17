-- =============================================================================
-- VAYUMA · TiDB identity, onboarding & farmer-ID migration  (RUNNABLE)
-- -----------------------------------------------------------------------------
-- Fixes broken signup and farmer registration.
--
-- Why this is needed:
--   * register_process.php checks duplicates / reads back via users.phone_identity
--     and users.email_identity (generated columns). Those were never created on
--     TiDB, so every signup failed with "Registration check unavailable".
--   * save_farmer.php reads/writes farmer_profiles.farmer_id_ciphertext, which
--     did not exist, so the farmer national ID could never be stored.
--   * Onboarding (enabled via VAYUMA_ONBOARDING_ENABLED / VAYUMA_STAFF_ONBOARD_KEY)
--     needs onboarding_records, onboarding_phone_locks and onboarding_unlock_limits.
--
-- TiDB notes:
--   * Uses VIRTUAL generated columns. TiDB CANNOT add STORED generated columns with
--     ALTER TABLE and does not support NULLIF inside them -- do NOT use the
--     STORED/NULLIF version from staging/sql/05_identity_unique_MANUAL.sql.
--   * All statements are IF NOT EXISTS / CREATE ... IF NOT EXISTS so the file is
--     safe to re-run. Run it ONCE per environment.
--   * BEFORE running, resolve any duplicate normalized phones/emails (see the
--     pre-check queries at the bottom). The unique indexes will fail to build if
--     duplicates exist.
--
-- How to apply:
--   A) TiDB Cloud SQL Editor: select vayuma_db, paste & run this whole file.
--   B) Repo CLI: php run_migration.php vayuma/database/migrations/identity_and_onboarding.sql
--   (Adjust config/db.php / environment variables to point at TiDB first.)
-- =============================================================================

-- -----------------------------------------------------------------------------
-- 1. users.phone_identity  (normalized phone, VIRTUAL generated)
--    Replicates vayuma_onboarding_phone()/login_identity normalization:
--    trims, strips spaces/dashes/parens/tabs, converts +254… / 254… to 0…
-- -----------------------------------------------------------------------------
ALTER TABLE users
  ADD COLUMN IF NOT EXISTS phone_identity VARCHAR(30)
  GENERATED ALWAYS AS (
    CASE
      WHEN phone IS NULL OR REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), '') = ''
        THEN NULL
      WHEN LEFT(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), ''), 4) = '+254'
        AND CHAR_LENGTH(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), '')) = 13
        THEN CONCAT('0', SUBSTRING(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), ''), 5))
      WHEN LEFT(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), ''), 3) = '254'
        AND CHAR_LENGTH(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), '')) = 12
        THEN CONCAT('0', SUBSTRING(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), ''), 4))
      ELSE REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), '')
    END
  ) VIRTUAL;

-- -----------------------------------------------------------------------------
-- 2. users.email_identity  (lower-cased/trimmed email, VIRTUAL generated)
-- -----------------------------------------------------------------------------
ALTER TABLE users
  ADD COLUMN IF NOT EXISTS email_identity VARCHAR(190)
  GENERATED ALWAYS AS (
    CASE
      WHEN email IS NULL OR TRIM(email) = '' THEN NULL
      ELSE LOWER(TRIM(email))
    END
  ) VIRTUAL;

CREATE UNIQUE INDEX IF NOT EXISTS uq_users_phone_identity ON users (phone_identity);
CREATE UNIQUE INDEX IF NOT EXISTS uq_users_email_identity ON users (email_identity);

-- -----------------------------------------------------------------------------
-- 3. users.avatar_url  (referenced by avatar/profile code)
-- -----------------------------------------------------------------------------
ALTER TABLE users ADD COLUMN IF NOT EXISTS avatar_url VARCHAR(255) NULL;

-- -----------------------------------------------------------------------------
-- 4. user_subscriptions trial/free-month columns (part of the TiDB change set)
-- -----------------------------------------------------------------------------
ALTER TABLE user_subscriptions ADD COLUMN IF NOT EXISTS dashboard_free_month CHAR(7) NULL;
ALTER TABLE user_subscriptions ADD COLUMN IF NOT EXISTS dashboard_free_until_utc DATETIME NULL;

-- -----------------------------------------------------------------------------
-- 5. onboarding_phone_locks  (serializes phone writes across signup/profile/staff)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS onboarding_phone_locks (
    phone_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY
);

-- -----------------------------------------------------------------------------
-- 6. onboarding_records  (staff intake; claimed by a real account)
--    Includes farmer_id + legacy ciphertext + farmer_location used by onboarding
--    and the claim/registration flow.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS onboarding_records (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    full_name VARCHAR(100) NOT NULL,
    phone_identity VARCHAR(30) NOT NULL,
    county VARCHAR(100) NOT NULL,
    stakeholder_role VARCHAR(60) NOT NULL,
    activity VARCHAR(255) NOT NULL,
    farm_size DECIMAL(9,2) NULL,
    farm_size_unit VARCHAR(12) NULL,
    preferred_language VARCHAR(5) NOT NULL,
    onboarded_by_user_id INT NOT NULL,
    claim_email VARCHAR(190) NULL,
    farmer_id VARCHAR(32) NULL,
    farmer_id_ciphertext VARCHAR(255) NULL,
    farmer_location VARCHAR(255) NULL,
    claim_code_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    claim_expires_at DATETIME NULL,
    claim_attempts INT NOT NULL DEFAULT 0,
    claimed_by_user_id INT NULL,
    claimed_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_onboarding_phone (phone_identity),
    KEY idx_onboarding_created (created_at, id),
    KEY idx_onboarding_staff (onboarded_by_user_id, created_at),
    UNIQUE KEY uq_onboarding_claimed_user (claimed_by_user_id),
    CONSTRAINT fk_onboarding_claimed_user FOREIGN KEY (claimed_by_user_id) REFERENCES users(id),
    CONSTRAINT fk_onboarding_staff FOREIGN KEY (onboarded_by_user_id) REFERENCES users(id)
);

ALTER TABLE onboarding_records ADD COLUMN IF NOT EXISTS claim_email VARCHAR(190) NULL;
CREATE INDEX IF NOT EXISTS idx_onboarding_claim_email ON onboarding_records (claim_email);

-- -----------------------------------------------------------------------------
-- 7. onboarding_unlock_limits  (account-scoped staff passphrase attempt limit)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS onboarding_unlock_limits (
    user_id INT NOT NULL PRIMARY KEY,
    failures INT NOT NULL DEFAULT 0,
    window_started_at DATETIME NOT NULL,
    CONSTRAINT fk_onboarding_unlock_user FOREIGN KEY (user_id) REFERENCES users(id)
);

-- -----------------------------------------------------------------------------
-- 8. farmer_profiles.farmer_id_ciphertext  (encrypted national ID)
--    Required by save_farmer.php / profile_setup.php / claim_account.php.
-- -----------------------------------------------------------------------------
ALTER TABLE farmer_profiles ADD COLUMN IF NOT EXISTS farmer_id VARCHAR(32) NULL;
ALTER TABLE farmer_profiles ADD COLUMN IF NOT EXISTS farmer_id_ciphertext VARCHAR(255) NULL;

-- -----------------------------------------------------------------------------
-- 9. user_avatars  (JPEG thumbnails; enable with VAYUMA_AVATAR_STORAGE=tidb)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS user_avatars (
    user_id INT NOT NULL PRIMARY KEY,
    jpeg_bytes MEDIUMBLOB NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_user_avatars_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

-- -----------------------------------------------------------------------------
-- 10. soil_test_records  (user-entered lab reports)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS soil_test_records (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    sample_date DATE NOT NULL,
    location VARCHAR(160) NOT NULL,
    depth_cm DECIMAL(6,2) NOT NULL,
    laboratory VARCHAR(160) NOT NULL,
    method VARCHAR(255) NOT NULL,
    results_json TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_soil_records_user_date (user_id, sample_date),
    CONSTRAINT fk_soil_record_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

-- -----------------------------------------------------------------------------
-- 11. ai_daily_usage  (per-user daily request counter)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS ai_daily_usage (
    user_id INT NOT NULL,
    usage_date DATE NOT NULL,
    request_count INT NOT NULL DEFAULT 0,
    PRIMARY KEY (user_id, usage_date),
    CONSTRAINT fk_ai_usage_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

-- =============================================================================
-- PRE-CHECK (run BEFORE applying, on the current schema):
--   Counts rows whose normalized phone/email would collide once the unique
--   indexes are built. If either count > 0, deduplicate first or the CREATE
--   UNIQUE INDEX statements will fail.
-- =============================================================================
-- SELECT COUNT(*) AS duplicate_phones FROM (
--     SELECT phone_identity FROM (
--         SELECT CASE
--             WHEN phone IS NULL OR REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), '') = '' THEN NULL
--             WHEN LEFT(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), ''), 4) = '+254' AND CHAR_LENGTH(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), '')) = 13 THEN CONCAT('0', SUBSTRING(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), ''), 5))
--             WHEN LEFT(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), ''), 3) = '254' AND CHAR_LENGTH(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), '')) = 12 THEN CONCAT('0', SUBSTRING(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), ''), 4))
--             ELSE REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), '')
--         END AS phone_identity FROM users
--     ) t WHERE phone_identity IS NOT NULL
--     GROUP BY phone_identity HAVING COUNT(*) > 1
-- ) d;
--
-- SELECT COUNT(*) AS duplicate_emails FROM (
--     SELECT CASE WHEN email IS NULL OR TRIM(email) = '' THEN NULL ELSE LOWER(TRIM(email)) END AS email_identity
--     FROM users
-- ) t WHERE email_identity IS NOT NULL
-- GROUP BY email_identity HAVING COUNT(*) > 1;
