const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.resolve(__dirname, '../vayuma');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');

test('welcome Get Started opens a login screen with distinct sign-in and claim-account actions', () => {
  const welcome = read('welcome.php');
  const login = read('login.php');
  const styles = read('assets/css/auth-premium.css');

  assert.equal((welcome.match(/class="ld-btn ld-btn--primary ld-btn--lg" href="login\.php">Get Started<\/a>/g) || []).length, 2);
  assert.match(login, /action="auth\/login\.php" method="POST"/);
  assert.match(login, /class="login-create-account__link"[^>]*href="claim_account\.php"/);
  assert.doesNotMatch(login, /href="register\.php"/);
  assert.match(styles, /grid-template-columns: minmax\(0, 0\.92fr\) minmax\(420px, 1\.08fr\)/);
  assert.match(styles, /prefers-reduced-motion: reduce/);
});

test('billing presentation covers each stakeholder and shows current period days and configured price', () => {
  const subscription = read('subscription.php');
  const descriptions = subscription.match(/\$categoryDescriptions = \[([\s\S]*?)\n\];/);
  assert.ok(descriptions, 'category summary descriptions are defined');

  const actualRoles = [...descriptions[1].matchAll(/^\s*'([^']+)'\s*=>/gm)].map(match => match[1]).sort();
  const expectedRoles = [
    'farmer', 'consumer', 'buyer', 'transport_provider', 'input_supplier', 'manufacturer',
    'warehouse_provider', 'retailer', 'agribusiness', 'cooperative', 'researcher',
    'extension_officer', 'veterinary_officer', 'financial_institution', 'insurance_provider',
    'government_officer', 'ngo_partner', 'agricultural_service_provider', 'strategic_partner',
  ].sort();
  assert.deepEqual(actualRoles, expectedRoles);
  assert.match(subscription, /\$accessEndsAt[\s\S]*trial_ends_at[\s\S]*expires_at/);
  assert.match(subscription, /\$remainingDays[\s\S]*ceil\(\(\$accessEndsTs - time\(\)\) \/ 86400\)/);
  assert.match(subscription, /KSh <\?= h\(\$monthlyPriceFormatted\)/);
  assert.match(subscription, /\$priceConfigured = !\$paid \|\| \(is_numeric\(\$priceCandidate\)/);
  assert.doesNotMatch(subscription, /monthly_price'\] \?\? 0/);
  assert.match(subscription, /No active access period/);
  assert.match(subscription, /Nothing is charged automatically; payment must be started and confirmed/);
});
