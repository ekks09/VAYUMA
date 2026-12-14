'use strict';
// 2026-12-14 (user: "Welcome farmer UI barner never dismisses / 0 community
// posts are uploading from Staff Access / email for password recovery sends
// nothing never works"). Pins the four fixes:
//   banner  — dashboard info strips are dismissable; the welcome toast has a
//             working Dismiss button;
//   import  — the corpus importer reports scanned rows and the REAL failure
//             (missing corpus file / first SQL error) instead of a silent 0;
//   recovery — the reset/OTP tables are part of the self-heal migration list
//             (they were missing, so every recovery died silently at the
//             rate-limit step on fresh databases);
//   mailtest — the admin email test exercises the production path (template
//             first, inline fallback) and reports both attempts.
const fs = require('fs');
const path = require('path');
const assert = require('assert');

const root = path.join(__dirname, '..', 'vayuma');
const read = (p) => fs.readFileSync(path.join(root, p), 'utf8');

// ---------------- banner dismissal ----------------
const ui = read('includes/components/ui_kit.php');
assert.ok(ui.includes('$dismissableState = true;'), 'trial strip is dismissable');
assert.ok(ui.includes("$dismissableState = $dismissFree;"), 'free strip keeps its opt-in dismiss');
assert.ok(ui.includes("data-dismiss-free-banner hidden"), 'dismiss button wired to the shared mechanism');

const dash = read('farmer_dashboard.php');
assert.ok(dash.includes("render_subscription_banner($conn, $userId, true, ['hide_active_trial' => true])"), 'dashboard banner is dismissable');
assert.ok(dash.includes('id="fdWelcomeDismiss"'), 'welcome toast has a dismiss button');
assert.ok(dash.includes("b.closest('.vy-toast-banner')"), 'welcome dismiss removes the toast');

// ---------------- seeding diagnostics ----------------
// Pin override (2026-12-15 fresh start (user): file corpus retired — community
// content ships as TiDB SQL): import diagnostics replaced by SQL seed honesty.
const setup = read('lib/setup_databases.php');
assert.ok(setup.includes("$converge['errors']"), 'convergence failures are reported');
assert.ok(setup.includes('vayuma_setup_community_converge($conn)'), 'autoload converges');
const rebuild = read('database/migrations/community/2026_12_14_full_rebuild.sql');
assert.ok(rebuild.includes('INSERT INTO community_profiles'), 'official profile self-heals');
const admin = read('includes/admin_console.php');
assert.ok(admin.includes("function vayuma_ac_seed_starter"), 'seed starter reports real counts');
const staff = read('staff_accounts.php');
assert.ok(staff.includes("Starter content seeded from SQL"), 'staff flash reports honest counts');

// ---------------- recovery self-heal + mail test ----------------
assert.ok(setup.includes("'database/migrations/password_recovery.sql'"), 'reset tables in the self-heal list');
assert.ok(setup.includes("'database/migrations/2026_12_otp_codes.sql'"), 'otp tables in the self-heal list');
assert.ok(!setup.includes("'database/migrations/2026_12_password_reset_tokens.sql'"), 'no duplicate reset migration (identical shape)');

const setupPage = read('admin_setup.php');
assert.ok(setupPage.includes('$tplBody'), 'mail test tries the production template first');
assert.ok(setupPage.includes('inline fallback HTTP'), 'mail test reports the fallback attempt too');

const forgot = read('forgot_password.php');
assert.ok(forgot.includes("$recoveryError->getMessage()"), 'recovery failures log the real reason');

console.log('recovery_import_banner: OK');
