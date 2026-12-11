#!/usr/bin/env node
/*
 * Weather avatar + live-scene pins (2026-12-10).
 *
 * The dashboard weather avatar shows the CURRENT condition as a live
 * animated scene (not a generic icon), every condition carries visible
 * motion (sun rays + pulsing core, raindrops with splashes, snow flurries,
 * fog, lightning), and the shared renderer stays the single source.
 */
const fs = require('fs');
const path = require('path');
const { test } = require('node:test');
const assert = require('node:assert');

const ROOT = path.join(__dirname, '..', 'vayuma');
const read = (p) => fs.readFileSync(path.join(ROOT, p), 'utf8');

test('dashboard weather avatar renders the live condition scene', () => {
  const dash = read('farmer_dashboard.php');
  assert.match(dash, /require_once __DIR__ \. '\/includes\/weather_anim\.php'/, 'scene renderer loaded');
  assert.match(dash, /components-weather\.css/, 'scene keyframes loaded on the dashboard');
  assert.match(dash, /vayuma_wx_dimensional_glyph\(\(int\)\$fdZoneWx\['code'\], true/, 'avatar uses the live WMO code');
  assert.match(dash, /\$fdZoneMoneyIcon\('weather'\)/, 'generic icon remains the no-data fallback');
});

test('scenes carry visible motion: rays, drops with splashes, snow, halo', () => {
  const anim = read('includes/weather_anim.php');
  assert.match(anim, /wx-a-rot/, 'sun rays rotate');
  assert.match(anim, /wx-a-pulse/, 'sun core pulses');
  assert.match(anim, /wx-a-halo/, 'sun halo breathes');
  assert.match(anim, /wx-a-splash/, 'rain splashes');
  assert.match(anim, /wx-a-flake/, 'snow flakes');
  assert.match(anim, /wx-scene--snow/, 'snow scene exists');
  assert.match(anim, /animation-delay/, 'drops/flakes are staggered');
  // pinned legacy contract intact
  for (const scene of ['wx-scene--sunny', 'wx-scene--partly', 'wx-scene--overcast', 'wx-scene--fog',
    'wx-scene--drizzle', 'wx-scene--rain', 'wx-scene--showers', 'wx-scene--thunder']) {
    assert.ok(anim.includes(scene), 'missing ' + scene);
  }
  assert.ok(anim.includes('function vayuma_wx_dimensional_glyph'));
  assert.ok(anim.includes('function vayuma_wx_temp_widget'));
});

test('new keyframes exist with a reduced-motion fallback', () => {
  const css = read('assets/css/components-weather.css');
  for (const token of ['@keyframes wxHalo', '@keyframes wxPulse', '@keyframes wxSplash', '@keyframes wxFlake',
    '.wx-a-halo', '.wx-a-pulse', '.wx-a-splash', '.wx-a-flake']) {
    assert.ok(css.includes(token), 'components-weather.css missing ' + token);
  }
  assert.match(css, /prefers-reduced-motion: reduce/, 'reduced motion honoured');
  assert.match(css, /\.fd-zone-wx__icon \.wx-scene/, 'avatar slot sizes the scene');
});

test('snow covers highland frost codes; rain keeps its drop rhythm', () => {
  const anim = read('includes/weather_anim.php');
  assert.match(anim, /\$wmoCode >= 71 && \$wmoCode <= 77/, 'snow codes mapped');
  assert.match(anim, /\$wmoCode === 85 \|\| \$wmoCode === 86/, 'snow showers mapped');
  assert.match(anim, /stroke="#60A5FA" stroke-width="2\.8"/, 'raindrops visible');
});

test('today-hub condition graphics use the live scenes with an alias bridge', () => {
  const hub = read('lib/today_hub.php');
  // Producers emit 'partly'/'showers'; the old icon map keyed 'partly_cloudy'/'drizzle'
  // so real conditions fell through to a blank "unknown" cloud. The bridge maps every
  // spelling to a WMO code and the shared renderer draws the scene.
  assert.ok(hub.includes('function vayuma_td_condition_to_wmo'), 'condition -> WMO bridge');
  assert.ok(hub.includes("'partly' => 2"), 'partly alias');
  assert.ok(hub.includes("'showers' => 63"), 'showers alias');
  assert.ok(hub.includes("'thunder' => 95"), 'thunder alias');
  assert.ok(hub.includes('function vayuma_td_wx_scene'), 'hub scene renderer');
  assert.ok(hub.includes('vayuma_td_wx_scene($cond, 40)'), 'hero current-condition scene');
  assert.ok(hub.includes("vayuma_td_wx_scene((string)$day['condition'], 22)"), '7-day row scene');
  assert.ok(hub.includes("vayuma_td_wx_scene((string)$h['condition'], 20)"), 'hourly scene');
  assert.ok(hub.includes("'wxScenes'"), 'boot ships pre-rendered scenes for the JS preview');
  assert.ok(hub.includes('vayuma_td_icon($key === \'seasonal\' ? \'seasonal\' : \'unknown\', $size)'), 'unknown/seasonal keep static icons');
  const js = read('assets/js/today-hub.js');
  assert.ok(js.includes('boot.wxScenes'), 'day preview injects the scene');
  assert.ok(js.includes('td-preview__cond'), 'preview scene slot');
});
