/**
 * KALRO knowledge + Soil intelligence + hourly-first weather widget suite.
 * Pins the hourly ribbon → click-for-week widget, the KALRO-attributed
 * knowledge seed migration, the soil/practice intelligence engine, and the
 * VAYUMA TRIX AI knowledge grounding.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.resolve(__dirname, '..', 'vayuma');
const read = (p) => fs.readFileSync(path.join(ROOT, p), 'utf8');

test('1. Weather widget is hourly-first: hero ribbon from the main temp, click reveals the full week', () => {
  const wx = read('weather.php');
  const css = read('assets/css/components-weather.css');

  // Hourly ribbon anchored at the hero (day-to-day forecast).
  assert.match(wx, /wx-hero-hours/);
  assert.match(wx, /Today, hour by hour/);
  assert.match(wx, /wx-hero-hour__temp/);
  assert.match(wx, /°C/);

  // Click inside the widget (temp block + Full week control) opens the week panel.
  assert.match(wx, /data-wx-open-week/);
  assert.match(wx, /id="wxWeekPanel"/);
  assert.match(wx, /Full week/);
  assert.match(wx, /aria-controls="wxWeekPanel"/);
  assert.match(wx, /#week/);
  // Progressive enhancement: JS collapses the panel; no-JS keeps the full page.
  assert.match(wx, /<script>[\s\S]*wxWeekPanel[\s\S]*<\/script>/);

  // Existing weather surfaces survive (subscription-suite pins).
  assert.match(wx, /components-weather\.css\?v=weather-3/);
  assert.match(wx, /wx-daily-list/);
  assert.match(wx, /wx-hourly-track/);
  assert.match(wx, /data-lucide="sprout"/);
  assert.doesNotMatch(wx, /data-lucide="[A-Z]/);
  assert.ok(css.includes('.wx-hero-hours__track'));
});

test('2. KALRO knowledge seed migration: soil + day-to-day practice records with honest provenance', () => {
  const sql = read('database/migrations/2026_12_kalro_soil_practices.sql');
  const rb = read('database/migrations/2026_12_kalro_soil_practices_rollback.sql');

  assert.ok(sql.includes('INSERT IGNORE INTO agro_knowledge_records'));
  for (const slug of [
    'soil-testing-ph', 'soil-organic-matter', 'conservation-agriculture',
    'soil-water-conservation', 'daily-field-routine', 'weed-management-timing',
    'spray-discipline', 'irrigation-scheduling', 'postharvest-hygiene',
    'dairy-feeding-water', 'poultry-biosecurity', 'kitchen-garden-year-round',
    'climate-smart-smallholder',
  ]) {
    assert.ok(sql.includes("'" + slug + "'"), 'missing slug ' + slug);
  }
  // Categories the Intelligence screen now filters on.
  assert.ok(sql.includes("'soil'"));
  assert.ok(sql.includes("'practice'"));
  assert.ok(sql.includes("'livestock'"));
  // Provenance + verification governance.
  assert.ok(sql.includes('KALRO'));
  assert.ok(sql.includes('reviewed_extension'));
  assert.ok(sql.includes('source_url'));
  // Rollback removes only untouched seeded rows.
  assert.ok(rb.includes('version = 1'));
});

test('3. Soil intelligence engine: live conditions + lab reports become farmer actions', () => {
  const lib = read('lib/farm_soil_intelligence.php');

  assert.match(lib, /function vayuma_soil_intel/);
  assert.match(lib, /function vayuma_soil_lab_intel/);
  assert.match(lib, /function vayuma_practice_of_day/);
  // Threshold honesty: dry < 0.15, wet >= 0.35, cold < 10 °C, acidic pH < 5.5.
  for (const tok of ['0.15', '0.35', '10.0', '5.5']) {
    assert.ok(lib.includes(tok), 'missing threshold ' + tok);
  }
  // Every insight deep-links to a knowledge record.
  assert.match(lib, /'kb' =>/);
  // Practice of the day pulls from the curated base with day-stable rotation.
  assert.match(lib, /vayuma_knowledge_score/);
  assert.match(lib, /date\('z'\)/);
});

test('4. Weather page renders soil intelligence and the KALRO-backed practice of the day', () => {
  const wx = read('weather.php');

  assert.match(wx, /farm_soil_intelligence\.php/);
  assert.match(wx, /vayuma_soil_intel\(/);
  assert.match(wx, /vayuma_soil_lab_intel/);
  assert.match(wx, /vayuma_practice_of_day/);
  assert.match(wx, /Practice of the day/);
  assert.match(wx, /soil_test_records/);
  assert.match(wx, /wx-soil-intel/);
});

test('5. VAYUMA TRIX AI answers are grounded in the curated knowledge base', () => {
  const chat = read('ai_chat_api.php');

  assert.match(chat, /vayuma_knowledge_search/);
  assert.match(chat, /vayuma_knowledge_for_crop/);
  assert.match(chat, /cite as \[K1\]/);
  assert.match(chat, /Curated agronomy knowledge base/);
  assert.match(chat, /agronomy_knowledge\.php/);
  // Degradation is graceful: knowledge never blocks the chat.
  assert.match(chat, /Curated agronomy knowledge base: unavailable/);
});

test('6. Intelligence screen surfaces the new soil / daily-practice / livestock categories', () => {
  const page = read('intelligence.php');
  assert.match(page, /'soil' => 'Soil'/);
  assert.match(page, /'practice' => 'Daily practice'/);
  assert.match(page, /'livestock' => 'Livestock'/);
});
