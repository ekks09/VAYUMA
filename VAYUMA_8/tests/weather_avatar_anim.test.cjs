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
