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
  assert.match(process, /bind_param\('sssss', \$name, \$phone, \$email, \$passwordHash, \$category\)/, 'category bound as role');
  assert.doesNotMatch(process, /VALUES \(\?, \?, \?, \?, ''\)/, 'no blank role on self-service accounts');
});

test('extension officers without a profile are routed to the profile before the dashboard', () => {
  const login = read('auth/login.php');
  assert.match(login, /if \(\$role === 'extension_officer'\)[\s\S]*?SELECT user_id FROM extension_profiles/, 'profile lookup for officers');
  assert.match(login, /header\('Location: \.\.\/extension_profile\.php'\); exit;/, 'redirect to extension profile');
  assert.ok(login.indexOf('extension_profiles') < login.indexOf('Resume-where-you-left-off'), 'gate runs before farmer resume routing');
});

test('extension officer is a recognised self-service role on save, login and routing', () => {
  assert.match(read('role.php'), /\["extension_officer", "va-icon-education"/);
  assert.match(read('auth/login.php'), /"extension_officer"/);
  assert.match(read('includes/role_routes.php'), /'extension_officer' => \['dashboard' => 'extension_dashboard\.php', 'profile' => 'extension_profile\.php'\]/);
});
