const {test} = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');
const fs = require('node:fs');
const root = path.resolve(__dirname, '../vayuma');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');

/* 2026-12-12 T26 staff location rework + welcome install buttons.
 * Contract: staff farm-location capture is an OPTIONAL CHOICE — "Use location"
 * activates the Maps UI and populates county/sub-county/ward from recorded
 * (Kenyan) coordinates; "Enter manually" keeps the typed fields as the
 * fallback for inconsistent map times. The redundant free-text "Village or
 * farm location" field is gone — the recorded location stands as the farmer's
 * farm location (label derived server-side). Welcome keeps always-visible
 * PWA download/install buttons. */

test('staff intake offers Use location vs Enter manually and drops the extra farm location input', () => {
  const ob = read('onboarding.php');
  assert.ok(ob.includes('data-loc-mode-choice="manual"'), 'manual mode choice');
  assert.ok(ob.includes('data-loc-mode-choice="map"'), 'Use location mode choice');
  assert.ok(ob.includes('data-loc-mode-panel="map"'), 'map panel activates on choice');
  assert.ok(ob.includes('<input type="hidden" name="farmer_location"'), 'farmer_location is hidden (derived), never a visible field');
  assert.ok(!/<label[^>]*>[^<]*Village or farm location[^<]*<input name="farmer_location"/.test(ob), 'redundant visible farm-location field removed');
  const edit = read('onboarding/record_edit.php');
  assert.ok(edit.includes('data-loc-mode-choice="manual"') && edit.includes('data-loc-mode-choice="map"'), 'record edit mirrors the mode choice');
  assert.ok(edit.includes('data-loc-mode-panel="map"'), 'record edit map panel activates on choice');
  assert.ok(edit.includes('<input type="hidden" name="farmer_location"'), 'record edit keeps the derived hidden field');
});

test('coordinates resolve to Kenyan ward, sub-county and county', () => {
  const api = read('api/location_options.php');
  assert.match(api, /\?resolve=1&lat=/);
  assert.match(api, /vayuma_onboarding_gps_valid\(\$latRaw, \$lonRaw\)/);
  assert.match(api, /unit_type IN \('ward','sub_county','county'\)/);
  assert.match(api, /'ward_unit_id' => \$ward \? \(int\)\$ward\['id'\] : 0/);
  assert.match(api, /JSON_UNESCAPED_UNICODE/);
});

test('the derived farm-location label falls back to the ward chain, then GPS', () => {
  const policy = read('includes/onboarding_policy.php');
  assert.match(policy, /if \(\$location === '' && \$role === 'farmer'\)/);
  assert.match(policy, /'GPS ' \. \$get\('latitude'\) \. ', ' \. \$get\('longitude'\)/);
  assert.match(policy, /implode\(', ', \$chain\)/);
});

test('onboarding-location.js fills the fields from recorded coordinates and syncs the label', () => {
  const js = read('assets/js/onboarding-location.js');
  assert.match(js, /data-loc-mode-choice/);
  assert.match(js, /vayuma:location-fix/);
  assert.match(js, /\?resolve=1&lat=/);
  assert.match(js, /Matched from your location/);
  assert.match(js, /function syncLocationLabel/);
  // Pinned capture feedback must survive the rework.
  assert.match(js, /function ensureNote/);
  assert.match(js, /err\.code === 1/);
});

test('farm-map-pin announces every fix and keeps its capture contract', () => {
  const js = read('frontend/js/farm-map-pin.js');
  assert.match(js, /vayuma:location-fix/);
  assert.match(js, /function notifyFix/);
  assert.match(js, /L\.map\(/);
  assert.match(js, /openstreetmap\.org/);
  assert.match(js, /draggable: true/);
  assert.match(js, /data-locate-me/);
});

test('welcome keeps visible PWA download buttons in an always-on band', () => {
  const w = read('welcome.php');
  assert.match(w, /id="get-the-app"/);
  assert.match(w, /ld-download-grid/);
  assert.match(w, /ld-download-card/);
  const band = w.split('id="get-the-app"')[1] || '';
  assert.ok((band.match(/data-pwa-install/g) || []).length >= 2, 'both platform cards carry install buttons');
  assert.match(w, /Install VAYUMA TRIX on your phone/);
});

test('install CTAs relabel instead of vanishing after install', () => {
  const pwa = read('frontend/js/pwa.js');
  assert.match(pwa, /persistentCta/);
  assert.match(pwa, /matches\('\[data-pwa-install\]'\)/);
  assert.match(pwa, /entry\.disabled = true/);
  assert.match(pwa, /document\.querySelectorAll\('\[data-pwa-install\]'\)/);
});
