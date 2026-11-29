-- ============================================================================
-- VAYUMA account signup / login identity + farmer profile encryption
-- Target: TiDB Cloud (MySQL-compatible), deployed VAYUMA database
-- File:   15_account_signup_tidb_READY.sql
-- Status: REVIEWED SQL FOR OPERATOR EXECUTION. NOT YET EXECUTED AGAINST TiDB.
-- ============================================================================
--
-- WHY THIS FILE EXISTS
--   The PHP registration and login paths query users.phone_identity and
--   users.email_identity. The deployed/fresh schemas did not define them.
--   Farmer profile setup also needs farmer_profiles.farmer_id_ciphertext.
--   Registration and profile edits conditionally use the onboarding tables.
--
-- WHAT THIS FILE DOES
--   1. Reads the current schema and exposes duplicate normalized identities.
--   2. Adds users.phone_identity and users.email_identity as VIRTUAL generated
--      columns using the same normalization as includes/onboarding_policy.php.
--   3. Adds farmer_profiles.farmer_id_ciphertext.
--   4. Creates or completes the onboarding lock/claim tables required by the
--      current staff-onboarding and farmer-claim code paths.
--   5. Creates the unique identity indexes only after the duplicate report is
--      clear.
--   6. Verifies the resulting schema.
--
-- WHAT THIS FILE DOES NOT DO
--   * It does not rewrite, delete, merge or normalize any existing account row.
--   * It does not change users.id, AUTO_INCREMENT, passwords, roles, payment
--     tables, subscriptions or session handling.
--   * It does not disable or weaken a unique constraint.
--   * It does not add a fallback that hides a missing identity schema.
--
-- TiDB DDL IS NOT ONE ROLLBACKABLE TRANSACTION
--   Each DDL statement commits independently. If a statement fails, STOP.
--   Run the read-only verification queries, inspect the exact object that
--   failed, fix it, and resume from the failed section. The file is written
--   with IF NOT EXISTS so a resumed run is safe for objects already created.
--
-- NORMALIZATION CONTRACT (must stay identical to PHP)
--   Phone: trim; remove space, dot, hyphen, parentheses and ASCII whitespace
--          (tab, LF, VT, FF, CR); map +254XXXXXXXXX or 254XXXXXXXXX to
--          0XXXXXXXXX; leave other 9-15 digit forms as entered.
--   Email: NULL/blank -> NULL; otherwise LOWER(TRIM(email)).
--   NULL and blank values are not indexed. Multiple NULLs are allowed by the
--   unique indexes, which is intentional for accounts without an email.
--
-- PREREQUISITES
--   * A current backup / TiDB snapshot.
--   * The operator has ALTER, CREATE TABLE and CREATE INDEX privileges.
--   * The selected database is the intended VAYUMA database.
--   * Section 4 duplicate reports must return zero rows before Section 5.
-- ============================================================================

-- ----------------------------------------------------------------------------
-- SECTION 1 - PREFLIGHT (READ-ONLY)
-- Run first. Do not continue if the selected database or server is unexpected.
-- ----------------------------------------------------------------------------
SELECT DATABASE() AS selected_database, VERSION() AS server_version;

SELECT table_name, table_type
FROM information_schema.tables
WHERE table_schema = DATABASE()
  AND table_name IN ('users', 'farmer_profiles', 'onboarding_records',
                     'onboarding_phone_locks', 'onboarding_unlock_limits')
ORDER BY table_name;

SELECT table_name, column_name, column_type, is_nullable, column_default,
       extra, generation_expression
FROM information_schema.columns
WHERE table_schema = DATABASE()
  AND table_name IN ('users', 'farmer_profiles', 'onboarding_records')
ORDER BY table_name, ordinal_position;

SELECT table_name, index_name, non_unique, seq_in_index, column_name
FROM information_schema.statistics
WHERE table_schema = DATABASE()
  AND table_name IN ('users', 'farmer_profiles', 'onboarding_records')
ORDER BY table_name, index_name, seq_in_index;

SELECT table_name, constraint_name, constraint_type
FROM information_schema.table_constraints
WHERE table_schema = DATABASE()
  AND table_name IN ('users', 'farmer_profiles', 'onboarding_records',
                     'onboarding_unlock_limits')
ORDER BY table_name, constraint_name;

-- Preflight duplicate report from the source columns. This runs before the
-- generated columns exist, so it is safe on the current deployed schema.
WITH cleaned AS (
  SELECT id,
         REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '.', ''), '-', ''), '(', ''), ')', ''), CHAR(9), ''), CHAR(10), ''), CHAR(11), ''), CHAR(12), ''), CHAR(13), '') AS phone_clean,
         CASE WHEN email IS NULL OR TRIM(email) = '' THEN NULL
              ELSE LOWER(TRIM(email)) END AS email_identity
  FROM users
), normalized AS (
  SELECT id,
         CASE
           WHEN phone_clean IS NULL OR phone_clean = '' THEN NULL
           WHEN LEFT(phone_clean, 4) = '+254' AND CHAR_LENGTH(phone_clean) = 13
             THEN CONCAT('0', SUBSTRING(phone_clean, 5))
           WHEN LEFT(phone_clean, 3) = '254' AND CHAR_LENGTH(phone_clean) = 12
             THEN CONCAT('0', SUBSTRING(phone_clean, 4))
           ELSE phone_clean
         END AS phone_identity,
         email_identity
  FROM cleaned
)
SELECT 'phone' AS identity_type, phone_identity AS normalized_value,
       COUNT(*) AS users_in_group, GROUP_CONCAT(id ORDER BY id) AS user_ids
FROM normalized
WHERE phone_identity IS NOT NULL
GROUP BY phone_identity
HAVING COUNT(*) > 1
UNION ALL
SELECT 'email' AS identity_type, email_identity AS normalized_value,
       COUNT(*) AS users_in_group, GROUP_CONCAT(id ORDER BY id) AS user_ids
FROM normalized
WHERE email_identity IS NOT NULL
GROUP BY email_identity
HAVING COUNT(*) > 1;

SELECT COUNT(*) AS phone_rows_null FROM users WHERE phone IS NULL;
SELECT COUNT(*) AS phone_rows_blank
FROM users WHERE phone IS NOT NULL AND REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '.', ''), '-', ''), '(', ''), ')', ''), CHAR(9), ''), CHAR(10), ''), CHAR(11), ''), CHAR(12), ''), CHAR(13), '') = '';
SELECT COUNT(*) AS email_rows_null FROM users WHERE email IS NULL;
SELECT COUNT(*) AS email_rows_blank
FROM users WHERE email IS NOT NULL AND TRIM(email) = '';

-- ----------------------------------------------------------------------------
-- SECTION 2 - GENERATED IDENTITY COLUMNS (SCHEMA CHANGE)
-- TiDB requires VIRTUAL for generated columns added with ALTER TABLE.
-- IF NOT EXISTS is supported by TiDB for ADD COLUMN and makes a resumed run
-- safe. It does NOT repair an existing column with a different expression;
-- Section 6 detects that case.
-- ----------------------------------------------------------------------------
ALTER TABLE users
  ADD COLUMN IF NOT EXISTS phone_identity VARCHAR(30)
  GENERATED ALWAYS AS (
    CASE
    WHEN phone IS NULL OR REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '.', ''), '-', ''), '(', ''), ')', ''), CHAR(9), ''), CHAR(10), ''), CHAR(11), ''), CHAR(12), ''), CHAR(13), '') = '' THEN NULL
    WHEN LEFT(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '.', ''), '-', ''), '(', ''), ')', ''), CHAR(9), ''), CHAR(10), ''), CHAR(11), ''), CHAR(12), ''), CHAR(13), ''), 4) = '+254' AND CHAR_LENGTH(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '.', ''), '-', ''), '(', ''), ')', ''), CHAR(9), ''), CHAR(10), ''), CHAR(11), ''), CHAR(12), ''), CHAR(13), '')) = 13
      THEN CONCAT('0', SUBSTRING(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '.', ''), '-', ''), '(', ''), ')', ''), CHAR(9), ''), CHAR(10), ''), CHAR(11), ''), CHAR(12), ''), CHAR(13), ''), 5))
    WHEN LEFT(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '.', ''), '-', ''), '(', ''), ')', ''), CHAR(9), ''), CHAR(10), ''), CHAR(11), ''), CHAR(12), ''), CHAR(13), ''), 3) = '254' AND CHAR_LENGTH(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '.', ''), '-', ''), '(', ''), ')', ''), CHAR(9), ''), CHAR(10), ''), CHAR(11), ''), CHAR(12), ''), CHAR(13), '')) = 12
      THEN CONCAT('0', SUBSTRING(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '.', ''), '-', ''), '(', ''), ')', ''), CHAR(9), ''), CHAR(10), ''), CHAR(11), ''), CHAR(12), ''), CHAR(13), ''), 4))
    ELSE REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '.', ''), '-', ''), '(', ''), ')', ''), CHAR(9), ''), CHAR(10), ''), CHAR(11), ''), CHAR(12), ''), CHAR(13), '')
  END
  ) VIRTUAL;

ALTER TABLE users
  ADD COLUMN IF NOT EXISTS email_identity VARCHAR(190)
  GENERATED ALWAYS AS (
    CASE WHEN email IS NULL OR TRIM(email) = '' THEN NULL ELSE LOWER(TRIM(email)) END
  ) VIRTUAL;

-- ----------------------------------------------------------------------------
-- SECTION 3 - FARMER PROFILE AND ONBOARDING SCHEMA (SCHEMA CHANGE)
-- These objects are required by auth/save_farmer.php, profile_setup.php,
-- claim_account.php and onboarding.php when onboarding/claim is enabled.
-- Existing tables are completed with ADD COLUMN IF NOT EXISTS. Existing
-- incompatible column types are not rewritten; Section 6 exposes them.
-- ----------------------------------------------------------------------------
ALTER TABLE farmer_profiles
  ADD COLUMN IF NOT EXISTS farmer_id_ciphertext VARCHAR(255) NULL;

CREATE TABLE IF NOT EXISTS onboarding_phone_locks (
  phone_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (phone_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS onboarding_records (
  id BIGINT NOT NULL AUTO_INCREMENT,
  full_name VARCHAR(100) NOT NULL,
  phone_identity VARCHAR(30) NOT NULL,
  county VARCHAR(100) NOT NULL,
  stakeholder_role VARCHAR(60) NOT NULL,
  activity VARCHAR(255) NOT NULL,
  farm_size DECIMAL(9,2) NULL,
  farm_size_unit VARCHAR(12) NULL,
  preferred_language VARCHAR(5) NOT NULL,
  onboarded_by_user_id INT NOT NULL,
  claim_code_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  claim_expires_at DATETIME NULL,
  claim_attempts INT NOT NULL DEFAULT 0,
  claimed_by_user_id INT NULL,
  claimed_at DATETIME NULL,
  farmer_id_ciphertext VARCHAR(255) NULL,
  farmer_location VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_onboarding_phone (phone_identity),
  KEY idx_onboarding_created (created_at, id),
  KEY idx_onboarding_staff (onboarded_by_user_id, created_at),
  UNIQUE KEY uq_onboarding_claimed_user (claimed_by_user_id),
  CONSTRAINT fk_onboarding_claimed_user
    FOREIGN KEY (claimed_by_user_id) REFERENCES users(id),
  CONSTRAINT fk_onboarding_staff
    FOREIGN KEY (onboarded_by_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Complete an earlier onboarding_records table. These are the exact fields
-- read or written by the current claim, reset and staff-intake code.
ALTER TABLE onboarding_records
  ADD COLUMN IF NOT EXISTS claim_code_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL;
ALTER TABLE onboarding_records
  ADD COLUMN IF NOT EXISTS claim_expires_at DATETIME NULL;
ALTER TABLE onboarding_records
  ADD COLUMN IF NOT EXISTS claim_attempts INT NOT NULL DEFAULT 0;
ALTER TABLE onboarding_records
  ADD COLUMN IF NOT EXISTS claimed_by_user_id INT NULL;
ALTER TABLE onboarding_records
  ADD COLUMN IF NOT EXISTS claimed_at DATETIME NULL;
ALTER TABLE onboarding_records
  ADD COLUMN IF NOT EXISTS farmer_id_ciphertext VARCHAR(255) NULL;
ALTER TABLE onboarding_records
  ADD COLUMN IF NOT EXISTS farmer_location VARCHAR(255) NULL;

CREATE INDEX IF NOT EXISTS idx_onboarding_created
  ON onboarding_records (created_at, id);
CREATE INDEX IF NOT EXISTS idx_onboarding_staff
  ON onboarding_records (onboarded_by_user_id, created_at);

CREATE TABLE IF NOT EXISTS onboarding_unlock_limits (
  user_id INT NOT NULL,
  failures INT NOT NULL DEFAULT 0,
  window_started_at DATETIME NOT NULL,
  PRIMARY KEY (user_id),
  CONSTRAINT fk_onboarding_unlock_user
    FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- SECTION 4 - POST-COLUMN DUPLICATE GATE (READ-ONLY)
-- STOP HERE IF ANY QUERY RETURNS A ROW.
--
-- Do not delete, merge or rewrite accounts to force the index through.
-- Investigate each user_ids/record_ids group manually: which account is real,
-- which is a duplicate, whether either account owns data, and whether the person
-- can verify ownership. Resolve through an approved support/identity process,
-- then rerun Section 4. Only zero rows permits Section 5.
-- ----------------------------------------------------------------------------
SELECT phone_identity AS normalized_phone,
       COUNT(*) AS users_in_group,
       GROUP_CONCAT(id ORDER BY id) AS user_ids
FROM users
WHERE phone_identity IS NOT NULL
GROUP BY phone_identity
HAVING COUNT(*) > 1;

SELECT email_identity AS normalized_email,
       COUNT(*) AS users_in_group,
       GROUP_CONCAT(id ORDER BY id) AS user_ids
FROM users
WHERE email_identity IS NOT NULL
GROUP BY email_identity
HAVING COUNT(*) > 1;

SELECT phone_identity AS normalized_onboarding_phone,
       COUNT(*) AS records_in_group,
       GROUP_CONCAT(id ORDER BY id) AS record_ids
FROM onboarding_records
WHERE phone_identity IS NOT NULL
GROUP BY phone_identity
HAVING COUNT(*) > 1;

SELECT claimed_by_user_id,
       COUNT(*) AS records_in_group,
       GROUP_CONCAT(id ORDER BY id) AS record_ids
FROM onboarding_records
WHERE claimed_by_user_id IS NOT NULL
GROUP BY claimed_by_user_id
HAVING COUNT(*) > 1;

-- ----------------------------------------------------------------------------
-- SECTION 5 - UNIQUE IDENTITY INDEXES (SCHEMA CHANGE)
-- Run only after Section 4 returns zero rows. If a duplicate still exists,
-- TiDB rejects the index and leaves the schema unchanged for that statement;
-- this is the intended safe failure. Resolve the duplicate and resume here.
-- ----------------------------------------------------------------------------
CREATE UNIQUE INDEX IF NOT EXISTS uq_users_phone_identity
  ON users (phone_identity);
CREATE UNIQUE INDEX IF NOT EXISTS uq_users_email_identity
  ON users (email_identity);
CREATE UNIQUE INDEX IF NOT EXISTS uq_onboarding_phone
  ON onboarding_records (phone_identity);
CREATE UNIQUE INDEX IF NOT EXISTS uq_onboarding_claimed_user
  ON onboarding_records (claimed_by_user_id);

-- ----------------------------------------------------------------------------
-- SECTION 6 - POST-MIGRATION VERIFICATION (READ-ONLY)
-- Expected:
--   * phone_identity and email_identity each appear once, with VIRTUAL and a
--     generation_expression.
--   * uq_users_phone_identity and uq_users_email_identity each appear with
--     non_unique = 0.
--   * farmer_profiles.farmer_id_ciphertext appears once.
--   * all three onboarding tables appear.
--   * duplicate_phone_groups = 0 and duplicate_email_groups = 0.
--   * nonblank_phone_without_identity = 0 and nonblank_email_without_identity = 0.
-- ----------------------------------------------------------------------------
SELECT column_name, column_type, is_nullable, extra, generation_expression
FROM information_schema.columns
WHERE table_schema = DATABASE() AND table_name = 'users'
  AND column_name IN ('phone_identity', 'email_identity')
ORDER BY column_name;

SELECT index_name, non_unique, seq_in_index, column_name
FROM information_schema.statistics
WHERE table_schema = DATABASE() AND table_name = 'users'
  AND index_name IN ('uq_users_phone_identity', 'uq_users_email_identity')
ORDER BY index_name, seq_in_index;

SELECT column_name, column_type, is_nullable
FROM information_schema.columns
WHERE table_schema = DATABASE() AND table_name = 'farmer_profiles'
  AND column_name = 'farmer_id_ciphertext';

SELECT table_name
FROM information_schema.tables
WHERE table_schema = DATABASE()
  AND table_name IN ('onboarding_records', 'onboarding_phone_locks',
                     'onboarding_unlock_limits')
ORDER BY table_name;

SELECT COUNT(*) AS duplicate_phone_groups
FROM (
  SELECT phone_identity
  FROM users
  WHERE phone_identity IS NOT NULL
  GROUP BY phone_identity
  HAVING COUNT(*) > 1
) AS duplicate_phone;

SELECT COUNT(*) AS duplicate_email_groups
FROM (
  SELECT email_identity
  FROM users
  WHERE email_identity IS NOT NULL
  GROUP BY email_identity
  HAVING COUNT(*) > 1
) AS duplicate_email;

SELECT COUNT(*) AS duplicate_onboarding_phone_groups
FROM (
  SELECT phone_identity
  FROM onboarding_records
  WHERE phone_identity IS NOT NULL
  GROUP BY phone_identity
  HAVING COUNT(*) > 1
) AS duplicate_onboarding_phone;

SELECT COUNT(*) AS duplicate_onboarding_claimed_groups
FROM (
  SELECT claimed_by_user_id
  FROM onboarding_records
  WHERE claimed_by_user_id IS NOT NULL
  GROUP BY claimed_by_user_id
  HAVING COUNT(*) > 1
) AS duplicate_onboarding_claimed;

SELECT COUNT(*) AS nonblank_phone_without_identity
FROM users
WHERE phone_identity IS NULL AND REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '.', ''), '-', ''), '(', ''), ')', ''), CHAR(9), ''), CHAR(10), ''), CHAR(11), ''), CHAR(12), ''), CHAR(13), '') <> '';

SELECT COUNT(*) AS nonblank_email_without_identity
FROM users
WHERE email_identity IS NULL AND email IS NOT NULL AND TRIM(email) <> '';

-- Final one-row readiness summary. All values must be 1 (or 3 for tables).
SELECT
  (SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'users'
      AND column_name = 'phone_identity' AND extra LIKE '%VIRTUAL%') AS phone_identity_ready,
  (SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'users'
      AND column_name = 'email_identity' AND extra LIKE '%VIRTUAL%') AS email_identity_ready,
  (SELECT COUNT(*) FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'users'
      AND index_name = 'uq_users_phone_identity' AND non_unique = 0) AS phone_index_ready,
  (SELECT COUNT(*) FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'users'
      AND index_name = 'uq_users_email_identity' AND non_unique = 0) AS email_index_ready,
  (SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'farmer_profiles'
      AND column_name = 'farmer_id_ciphertext') AS farmer_ciphertext_ready,
  (SELECT COUNT(*) FROM information_schema.tables
    WHERE table_schema = DATABASE()
      AND table_name IN ('onboarding_records', 'onboarding_phone_locks',
                         'onboarding_unlock_limits')) AS onboarding_tables_ready;
