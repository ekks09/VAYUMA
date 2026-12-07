// Proactive farm intelligence: endpoint allowlist + guards, dashboard wiring,
// EN/SW dictionary parity and knowledge-base shape. Static asserts run
// everywhere; the PHP-backed checks run where a php binary exists.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const app = path.join(__dirname, '../vayuma');
const read = (p) => fs.readFileSync(path.join(app, p), 'utf8');
const count = (src, re) => (src.match(re) || []).length;

test('intelligence endpoint is allowlisted, guarded and called by the dashboard script', () => {
  const htaccess = read('api/.htaccess');
  assert.match(htaccess, /farm_intelligence/, 'api/.htaccess must allow farm_intelligence.php');
  assert.doesNotMatch(htaccess, /farm_agro/, 'deleted farm_agro.php must leave the allowlist');
  const api = read('api/farm_intelligence.php');
  assert.match(api, /session_start\(\)/, 'session guard');
  assert.match(api, /vayuma_agro_api_denied|logged_in|user_id/, 'ownership guard');
  assert.match(api, /vayuma_csrf_valid/, 'CSRF guard');
  assert.match(api, /todo_status.*nudge_dismiss.*nudge_click.*set_experience/s, 'all actions routed');
  const js = read('assets/js/farm-intelligence.js');
  assert.match(js, /api\/farm_intelligence\.php/, 'dashboard script calls the endpoint');
  assert.match(js, /data-intel-toggle/, 'tick handler');
  assert.match(js, /data-intel-snooze/, 'snooze handler');
  assert.match(js, /data-intel-exp/, 'experience handler');
  assert.match(js, /data-nudge-dismiss/, 'dismiss handler');
});

test('farmer dashboard keeps one actionable Focus task without intelligence accordions', () => {
  const dashboard = read('farmer_dashboard.php');
  assert.match(dashboard, /vayuma_intel_ensure_todos/, 'todos ensured with plan dedup');
  assert.match(dashboard, /'plan_keys' => \$intelPlanKeys/, 'daily-plan tasks are deduplicated');
  assert.match(dashboard, /fd-zone-focus/, 'one concise Focus card is rendered');
  assert.match(dashboard, /data-ai-open/, 'Focus task can open contextual AI');
  assert.doesNotMatch(dashboard, /vayuma_intel_ensure_nudges|vayuma_intel_render_strip|vayuma_intel_render_todos/,
    'removed dashboard panels do not create hidden nudge or checklist work');
  assert.doesNotMatch(dashboard, /assets\/js\/farm-intelligence\.js/, 'unused accordion controls are not loaded');
  const css = read('assets/css/farmer-dashboard.css');
  assert.match(css, /#vy-intel\.vy-intel/, 'to-do card styles');
  assert.match(css, /#vy-intel-strip\.vy-intel-strip/, 'strip styles');
  const drawerAt = css.indexOf('9. Quick-log drawers');
  assert.ok(drawerAt !== -1, 'drawer section exists');
  const intelCss = css.slice(css.indexOf('8. Proactive farm intelligence'), drawerAt);
  assert.doesNotMatch(intelCss, /position:\s*fixed/, 'intel cards stay in flow (single AI launcher owns fixed layers)');
  assert.doesNotMatch(intelCss, /z-index\s*:/, 'no new stacking contexts');
  const drawerCss = css.slice(drawerAt);
  assert.match(drawerCss, /\.vy-drawer\[hidden\] \{ display: none; \}/, 'drawers hidden until invoked');
  assert.match(drawerCss, /width: min\(480px, 100%\)/, 'drawer sheet caps at 480px');
});

test('intel dictionary has full EN/SW parity and no raw bracket placeholders', () => {
  const src = read('includes/lang_intel.php');
  const en = src.slice(src.indexOf("'en' => ["), src.indexOf("'sw' => ["));
  const sw = src.slice(src.indexOf("'sw' => ["));
  const keys = (block) => new Set([...block.matchAll(/'(intel[a-z0-9_]*)'\s*=>/g)].map((m) => m[1]));
  const enKeys = keys(en);
  const swKeys = keys(sw);
  assert.deepEqual([...enKeys].sort(), [...swKeys].sort(), 'every intel key needs EN + SW copy');
  assert.ok(enKeys.size >= 70, 'intel dictionary intact, found ' + enKeys.size);
  for (const m of src.matchAll(/=>\s*'([^']*)'/g)) {
    assert.doesNotMatch(m[1], /\[[A-Z_]+\]|\{[^}]*\}/, 'no raw placeholders in: ' + m[1].slice(0, 60));
  }
  assert.match(read('includes/language.php'), /lang_intel\.php/, 'dictionary merged globally');
});

test('knowledge base covers the Kenyan enterprises with complete rules', () => {
  const kb = read('lib/farm_intel_kb.php');
  assert.equal(count(kb, /'type' => '(?:crop|livestock)'/g), 28, '28 enterprises');
  const rules = count(kb, /'code' => '/g);
  assert.ok(rules >= 70, 'rule catalog intact, found ' + rules);
  for (const field of ['st', 'cad', 'pri', 't', 'beg', 'exp', 'why', 'wx', 'route', 'ai', 'b']) {
    assert.equal(count(kb, new RegExp("'" + field + "' =>", 'g')), rules, `every rule sets ${field}`);
  }
  for (const pest of ['Fall Armyworm', 'Late blight', 'Bacterial wilt', 'mastitis', 'Newcastle', 'Gumboro', 'thrips', 'whitefl', 'aphids', 'ticks']) {
    assert.match(kb, new RegExp(pest, 'i'), pest + ' watch present');
  }
  const seeder = read('database/tools/seed_intel_rules.php');
  assert.match(seeder, /agronomy_checklist_rules/, 'seeder targets the catalog');
  assert.match(seeder, /ON DUPLICATE KEY UPDATE/, 'seeder is idempotent');
  assert.match(seeder, /PHP_SAPI !== 'cli'/, 'seeder is CLI-only');
});

test('daily-plan widget hands off to open intelligence To-Dos', () => {
  const lib = read('lib/farm_daily_plan.php');
  assert.match(lib, /sibling_open/, 'render accepts the sibling count');
  assert.match(lib, /plan_sibling_open/, 'sibling note translated');
  assert.match(lib, /href="#vy-intel"/, 'sibling note jumps to the To-Dos');
});

const php = process.env.VAYUMA_PHP || 'php';
const hasPhp = spawnSync(php, ['-v']).status === 0;

test('php -l passes on every touched PHP file', { skip: !hasPhp }, () => {
  for (const file of ['lib/farm_intelligence.php', 'lib/farm_intel_kb.php', 'lib/farm_daily_plan.php', 'api/farm_intelligence.php', 'includes/lang_intel.php', 'includes/language.php', 'farmer_dashboard.php', 'database/tools/seed_intel_rules.php']) {
    const r = spawnSync(php, ['-l', path.join(app, file)], { encoding: 'utf8' });
    assert.equal(r.status, 0, file + ': ' + (r.stderr || r.stdout));
  }
});

test('knowledge base loads with 28 enterprises and complete rules', { skip: !hasPhp }, () => {
  const r = spawnSync(php, ['-r', `require ${JSON.stringify(path.join(app, 'lib/farm_intel_kb.php'))}; $kb = vayuma_intel_kb(); $n = 0; foreach ($kb as $def) { $n += count($def['rules']); } echo count($kb) . ':' . $n . ':' . VAYUMA_INTEL_KB_VERSION;`], { encoding: 'utf8' });
  assert.equal(r.status, 0, r.stderr);
  assert.match(r.stdout, /^28:\d+:1\.0\.0$/, 'KB loads: ' + r.stdout);
});
