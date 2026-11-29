const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const sqlDir = path.resolve(__dirname, '../staging/sql');
const read = name => fs.readFileSync(path.join(sqlDir, name), 'utf8');
const readApp = name => fs.readFileSync(path.resolve(__dirname, '../vayuma', name), 'utf8');

const migration = read('15_account_signup_tidb_READY.sql');
const audit = read('04_identity_audit_READ_ONLY.sql');
const legacy = read('08_tidb_identity_REVIEW.sql');
const onboardingLegacy = read('12_onboarding_REVIEW.sql');
const fresh = readApp('database/fresh_start.sql');

test('15 defines the complete TiDB identity, farmer and onboarding contract', () => {
  for (const fragment of [
    'ADD COLUMN IF NOT EXISTS phone_identity VARCHAR(30)',
    'ADD COLUMN IF NOT EXISTS email_identity VARCHAR(190)',
    'GENERATED ALWAYS AS',
    'VIRTUAL',
    'CREATE UNIQUE INDEX IF NOT EXISTS uq_users_phone_identity',
    'CREATE UNIQUE INDEX IF NOT EXISTS uq_users_email_identity',
    'ALTER TABLE farmer_profiles',
    'ADD COLUMN IF NOT EXISTS farmer_id_ciphertext VARCHAR(255)',
    'CREATE TABLE IF NOT EXISTS onboarding_phone_locks',
    'CREATE TABLE IF NOT EXISTS onboarding_records',
    'CREATE TABLE IF NOT EXISTS onboarding_unlock_limits',
    'farmer_location VARCHAR(255)',
    'uq_onboarding_phone',
    'uq_onboarding_claimed_user',
    'idx_onboarding_created',
    'idx_onboarding_staff',
  ]) assert.ok(migration.includes(fragment), fragment);
});

test('15 matches PHP phone/email normalization, including dots and ASCII whitespace', () => {
  for (const fragment of ["'.'", "'-'", "'('", "')'", 'CHAR(9)', 'CHAR(10)', 'CHAR(11)',
    'CHAR(12)', 'CHAR(13)', "+254", "'254'", "CONCAT('0'", 'LOWER(TRIM(email))']) {
    assert.ok(migration.includes(fragment), fragment);
  }
  assert.doesNotMatch(migration, /NULLIF\s*\(/i, 'TiDB generated columns do not support NULLIF');
  assert.doesNotMatch(migration, /\bSTORED\b/i, 'ALTER TABLE generated columns must be VIRTUAL');
});

test('15 exposes duplicates and stops before unique-index creation', () => {
  const duplicateGate = migration.indexOf('SECTION 4');
  const indexSection = migration.indexOf('SECTION 5');
  assert.ok(duplicateGate > 0 && indexSection > duplicateGate);
  assert.match(migration.slice(duplicateGate, indexSection), /HAVING COUNT\(\*\) > 1/);
  assert.match(migration.slice(duplicateGate, indexSection), /STOP HERE IF ANY QUERY RETURNS A ROW/);
  assert.match(migration.slice(duplicateGate, indexSection), /GROUP_CONCAT\(id ORDER BY id\)/);
  assert.match(migration.slice(duplicateGate, indexSection), /normalized_onboarding_phone/);
  assert.match(migration.slice(duplicateGate, indexSection), /claimed_by_user_id/);
  assert.match(migration, /does not rewrite, delete, merge or normalize any existing account row/i);
});

test('15 is idempotent and avoids unsafe conditional DDL patterns', () => {
  assert.match(migration, /ADD COLUMN IF NOT EXISTS/);
  assert.match(migration, /CREATE TABLE IF NOT EXISTS/);
  assert.match(migration, /CREATE UNIQUE INDEX IF NOT EXISTS/);
  assert.match(migration, /CREATE INDEX IF NOT EXISTS/);
  assert.doesNotMatch(migration, /ADD CONSTRAINT IF NOT EXISTS/i, 'TiDB does not support this form');
  assert.doesNotMatch(migration, /DELIMITER|CREATE PROCEDURE|CREATE FUNCTION/i);
  assert.doesNotMatch(migration, /^\s*(DELETE|DROP|TRUNCATE|RENAME)\b/im);
});

test('15 does not mutate account rows or secrets', () => {
  assert.doesNotMatch(migration, /UPDATE\s+users\s+SET/i);
  assert.doesNotMatch(migration, /DELETE\s+FROM\s+users/i);
  assert.doesNotMatch(migration, /\bpassword\s+(VARCHAR|CHAR|TEXT)\b/i);
  assert.doesNotMatch(migration, /VAYUMA_FARMER_ID_KEY|VAYUMA_APP_SECRET/i);
});

test('04 audit is read-only and reports the same duplicate groups', () => {
  const executable = audit.split('\n')
    .map(line => line.replace(/--.*$/, '').trim())
    .filter(Boolean);
  for (const line of executable) {
    assert.doesNotMatch(line, /^(ALTER|CREATE|UPDATE|DELETE|INSERT|DROP|TRUNCATE|RENAME|GRANT|REVOKE)\b/i, line);
  }
  assert.match(audit, /WITH cleaned AS/);
  assert.match(audit, /HAVING COUNT\(\*\) > 1/);
  assert.match(audit, /legacy_phone_rows_with_dots/);
  assert.match(audit, /phone_identity_ready/);
  assert.match(audit, /onboarding_tables_ready/);
  assert.match(audit, /national IDs, ciphertext or session data/i);
});

test('08 is a non-executable pointer to 15, not an overlapping migration', () => {
  assert.match(legacy, /SUPERSEDED - DO NOT RUN THIS FILE/);
  assert.match(legacy, /15_account_signup_tidb_READY\.sql/);
  assert.doesNotMatch(legacy, /^\s*(ALTER|CREATE|UPDATE|DELETE|INSERT|DROP|TRUNCATE)\b/im);
});

test('12 is a non-executable pointer and no staging file duplicates onboarding DDL', () => {
  assert.match(onboardingLegacy, /SUPERSEDED - DO NOT RUN THIS FILE/);
  assert.match(onboardingLegacy, /15_account_signup_tidb_READY\.sql/);
  assert.doesNotMatch(onboardingLegacy, /^\s*(ALTER|CREATE|UPDATE|DELETE|INSERT|DROP|TRUNCATE)\b/im);
  for (const name of fs.readdirSync(sqlDir).filter(name => name.endsWith('.sql') && name !== '15_account_signup_tidb_READY.sql')) {
    const source = fs.readFileSync(path.join(sqlDir, name), 'utf8');
    assert.doesNotMatch(source, /CREATE TABLE(?: IF NOT EXISTS)?\s+`?onboarding_(?:records|phone_locks|unlock_limits)/i, name);
  }
});

test('fresh install produces the same identity, farmer and onboarding objects', () => {
  for (const fragment of [
    'phone_identity VARCHAR(30) GENERATED ALWAYS AS',
    'email_identity VARCHAR(190) GENERATED ALWAYS AS',
    'UNIQUE KEY uq_users_phone_identity',
    'UNIQUE KEY uq_users_email_identity',
    'farmer_id_ciphertext VARCHAR(255)',
    'CREATE TABLE IF NOT EXISTS onboarding_records',
    'CREATE TABLE IF NOT EXISTS onboarding_phone_locks',
    'CREATE TABLE IF NOT EXISTS onboarding_unlock_limits',
  ]) assert.ok(fresh.includes(fragment), fragment);
});
