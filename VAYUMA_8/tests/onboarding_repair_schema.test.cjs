const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..');
const read = (p) => fs.readFileSync(path.join(root, p), 'utf8');

test('standalone onboarding repair provides every farmer_id column required by staff intake and claim code', () => {
  const migration = read('vayuma/database/migrations/2026_12_onboarding_repair.sql');
  const bundle = read('TIDB_COPYPASTE.sql');
  const config = read('vayuma/includes/onboarding_config.php');
  const intake = read('vayuma/onboarding.php');
  const claim = read('vayuma/claim_account.php');

  assert.match(migration, /CREATE TABLE IF NOT EXISTS onboarding_records[\s\S]*?farmer_id VARCHAR\(32\) NULL/);
  assert.match(migration, /ALTER TABLE onboarding_records ADD COLUMN IF NOT EXISTS farmer_id VARCHAR\(32\) NULL/);
  assert.match(migration, /ALTER TABLE farmer_profiles ADD COLUMN IF NOT EXISTS farmer_id VARCHAR\(32\) NULL/);
  assert.match(bundle, /ALTER TABLE onboarding_records ADD COLUMN IF NOT EXISTS farmer_id VARCHAR\(32\) NULL/);
  assert.match(bundle, /ALTER TABLE farmer_profiles ADD COLUMN IF NOT EXISTS farmer_id VARCHAR\(32\) NULL/);
  assert.match(migration, /\('onboarding_records','farmer_id'\)/);
  assert.match(migration, /\('farmer_profiles','farmer_id'\)/);
  assert.ok(config.includes("'onboarding_records' => ['farmer_id', 'claim_attempts', 'claimed_by_user_id']"));
  assert.ok(config.includes("$columns['farmer_profiles'] = ['farmer_id'];"));
  assert.match(intake, /INSERT INTO onboarding_records[\s\S]*?farmer_id_ciphertext,farmer_id,farmer_location/);
  assert.match(claim, /SELECT id, farmer_id, farmer_id_ciphertext/);
});
