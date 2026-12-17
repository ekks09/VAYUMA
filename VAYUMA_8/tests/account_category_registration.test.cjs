// Create Account offers the account category up front: Farmer first, then
// Agricultural Extension Officer, saved as the account role at creation.
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '..', 'vayuma');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');

test('self-service Create Account shows Farmer first and Agricultural Extension Officer second', () => {
  const page = read('register.php');
  const farmer = page.indexOf('name="account_category" value="farmer"');
  const officer = page.indexOf('name="account_category" value="extension_officer"');
  assert.ok(farmer > 0 && officer > farmer, 'farmer option precedes the officer option');
  assert.ok(page.indexOf('account-category"') < page.indexOf('name="full_name"'), 'picker sits above the name field');
  assert.match(page, /name="account_category" value="farmer" <\?= \$categoryValue === 'farmer' \? 'checked' : '' \?>/, 'farmer is preselected');
  assert.match(page, /\$tr\('Agricultural Extension Officer','Afisa Ugani wa Kilimo'\)/, 'bilingual officer label');
  assert.match(page, /<\?php if \(!\$claimMode\): \?>\s*<fieldset class="account-category"/, 'picker is self-service only');
});

test('registration validates the category and saves it as the account role', () => {
  const process = read('auth/register_process.php');
  assert.match(process, /in_array\(\$category, \['farmer', 'extension_officer'\], true\)/, 'allowlist of self-service categories');
  assert.match(process, /INSERT INTO users \(full_name, phone, email, password, role\) VALUES \(\?, \?, \?, \?, \?\)/, 'role written at creation');
  assert.match(process, /bind_param\('sssss', \$name, \$phone, \$emailKey, \$passwordHash, \$category\)/, 'category bound as role');
  assert.doesNotMatch(process, /VALUES \(\?, \?, \?, \?, ''\)/, 'no blank role on self-service accounts');
});

test('extension officers land on their dashboard; profile completion is prompted, not enforced', () => {
  const login = read('auth/login.php');
  assert.doesNotMatch(login, /extension_profile\.php/, 'sign-in does not force the profile first');
  assert.match(login, /header\('Location: ' \. \(\$role === '' \? '\.\.\/role\.php' : '\.\.\/dashboard\.php'\)\)/, 'signed-in roles route through dashboard.php');
  assert.match(read('dashboard.php'), /vayuma_role_route\(\$role, 'dashboard'\)/, 'dashboard.php routes officers to their dashboard');
  const dash = read('extension_dashboard.php');
  assert.match(dash, /SELECT user_id FROM extension_profiles WHERE user_id = \? LIMIT 1/, 'profile completion check');
  assert.match(dash, /\$extProfileMissing \? \?>|if \(\$extProfileMissing\)/, 'non-blocking completion prompt');
  assert.match(dash, /href="extension_profile\.php\?from=extension_dashboard\.php"/, 'prompt links to the profile form');
});

test('extension officer is a recognised self-service role on save, login and routing', () => {
  assert.match(read('role.php'), /\["extension_officer", "va-icon-education"/);
  assert.match(read('auth/login.php'), /"extension_officer"/);
  assert.match(read('includes/role_routes.php'), /'extension_officer' => \['dashboard' => 'extension_dashboard\.php', 'profile' => 'extension_profile\.php'\]/);
});
