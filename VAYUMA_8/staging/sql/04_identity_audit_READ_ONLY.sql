-- ============================================================================
-- VAYUMA identity audit
-- READ-ONLY. This file contains SELECT and SHOW statements only.
-- Run on the intended database only after verifying DATABASE().
-- Do not commit result sets: they can contain account identifiers.
-- ============================================================================
--
-- Normalization used below is identical to the generated-column contract in
-- 15_account_signup_tidb_READY.sql and to includes/onboarding_policy.php:
--   * trim phone
--   * remove space, dot, hyphen, parentheses and ASCII whitespace
--   * map +254XXXXXXXXX and 254XXXXXXXXX to 0XXXXXXXXX
--   * email: blank -> NULL, otherwise LOWER(TRIM(email))
--
-- This audit intentionally reports normalized values and user IDs. It does not
-- report passwords, names, national IDs, ciphertext or session data.
-- ============================================================================

SELECT DATABASE() AS selected_database, VERSION() AS server_version;

-- ----------------------------------------------------------------------------
-- 1. Missing / blank source identities
-- ----------------------------------------------------------------------------
SELECT COUNT(*) AS phone_rows_null
FROM users
WHERE phone IS NULL;

SELECT COUNT(*) AS phone_rows_blank
FROM users
WHERE phone IS NOT NULL
  AND REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '.', ''), '-', ''), '(', ''), ')', ''), CHAR(9), ''), CHAR(10), ''), CHAR(11), ''), CHAR(12), ''), CHAR(13), '') = '';

SELECT COUNT(*) AS email_rows_null
FROM users
WHERE email IS NULL;

SELECT COUNT(*) AS email_rows_blank
FROM users
WHERE email IS NOT NULL AND TRIM(email) = '';

SELECT COUNT(*) AS legacy_phone_rows_with_dots
FROM users
WHERE phone IS NOT NULL AND phone LIKE '%.%';

-- ----------------------------------------------------------------------------
-- 2. Duplicate normalized phone and email identities
-- These are the groups that block unique-index creation. Resolve them through
-- an approved account-ownership process; do not delete accounts to force DDL.
-- Onboarding phone/claim duplicate checks run in 15 Section 4 after the
-- onboarding tables exist; this audit only reports their schema.
-- ----------------------------------------------------------------------------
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
SELECT 'phone' AS identity_type,
       phone_identity AS normalized_value,
       COUNT(*) AS users_in_group,
       GROUP_CONCAT(id ORDER BY id) AS user_ids
FROM normalized
WHERE phone_identity IS NOT NULL
GROUP BY phone_identity
HAVING COUNT(*) > 1
UNION ALL
SELECT 'email' AS identity_type,
       email_identity AS normalized_value,
       COUNT(*) AS users_in_group,
       GROUP_CONCAT(id ORDER BY id) AS user_ids
FROM normalized
WHERE email_identity IS NOT NULL
GROUP BY email_identity
HAVING COUNT(*) > 1;

-- ----------------------------------------------------------------------------
-- 3. Existing generated identity columns and definitions
-- Expected after 15: phone_identity and email_identity, VIRTUAL, with a
-- generation_expression. Empty result means the migration has not run.
-- ----------------------------------------------------------------------------
SELECT table_name, column_name, column_type, is_nullable, extra,
       generation_expression
FROM information_schema.columns
WHERE table_schema = DATABASE()
  AND table_name = 'users'
  AND column_name IN ('phone_identity', 'email_identity')
ORDER BY column_name;

-- Any generated columns on the affected tables, including unexpected ones.
SELECT table_name, column_name, column_type, extra, generation_expression
FROM information_schema.columns
WHERE table_schema = DATABASE()
  AND table_name IN ('users', 'farmer_profiles', 'onboarding_records')
  AND generation_expression <> ''
ORDER BY table_name, ordinal_position;

-- ----------------------------------------------------------------------------
-- 4. Existing identity indexes
-- Expected after 15: uq_users_phone_identity and uq_users_email_identity,
-- each non_unique = 0.
-- ----------------------------------------------------------------------------
SELECT index_name, non_unique, seq_in_index, column_name
FROM information_schema.statistics
WHERE table_schema = DATABASE()
  AND table_name = 'users'
ORDER BY index_name, seq_in_index;

-- ----------------------------------------------------------------------------
-- 5. Farmer profile encryption column
-- Expected after 15: farmer_profiles.farmer_id_ciphertext.
-- ----------------------------------------------------------------------------
SELECT table_name, column_name, column_type, is_nullable, column_default
FROM information_schema.columns
WHERE table_schema = DATABASE()
  AND table_name IN ('farmer_profiles', 'onboarding_records')
  AND column_name IN ('farmer_id_ciphertext', 'farmer_location')
ORDER BY table_name, column_name;

-- ----------------------------------------------------------------------------
-- 6. Onboarding tables, indexes and constraints
-- ----------------------------------------------------------------------------
SELECT table_name, table_type
FROM information_schema.tables
WHERE table_schema = DATABASE()
  AND table_name IN ('onboarding_records', 'onboarding_phone_locks',
                     'onboarding_unlock_limits')
ORDER BY table_name;

SELECT table_name, index_name, non_unique, seq_in_index, column_name
FROM information_schema.statistics
WHERE table_schema = DATABASE()
  AND table_name IN ('onboarding_records', 'onboarding_phone_locks',
                     'onboarding_unlock_limits')
ORDER BY table_name, index_name, seq_in_index;

SELECT table_name, constraint_name, constraint_type
FROM information_schema.table_constraints
WHERE table_schema = DATABASE()
  AND table_name IN ('onboarding_records', 'onboarding_phone_locks',
                     'onboarding_unlock_limits')
ORDER BY table_name, constraint_name;

SELECT table_name, column_name, referenced_table_name, referenced_column_name
FROM information_schema.key_column_usage
WHERE table_schema = DATABASE()
  AND table_name IN ('onboarding_records', 'onboarding_unlock_limits')
  AND referenced_table_name IS NOT NULL
ORDER BY table_name, constraint_name, ordinal_position;

-- ----------------------------------------------------------------------------
-- 7. Ready / not-ready summary
-- All six values should be 1 after a complete migration. Onboarding tables
-- value should be 3. Any 0 identifies the missing object.
-- ----------------------------------------------------------------------------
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
