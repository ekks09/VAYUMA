'use strict';
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.join(__dirname, '../vayuma');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');

test('weather API preserves missing precipitation and classifies ground observations', () => {
  const api = read('api/weather.php');
  assert.match(api, /\$slot\['precipitation_mm'\] \?\? \$slot\['precip_mm'\]/);
  assert.match(api, /is_numeric\(\$precipRaw\) \? \(float\)\$precipRaw : null/);
  assert.match(api, /\$groundRainObserved/);
  assert.match(api, /\$bundle\['ground_observation'\]/);
  assert.doesNotMatch(api, /\$slot\['precip_mm'\].*\?\?.*0\.0/);
});

test('authenticated rain report endpoint enforces CSRF, bool shape and farm ownership', () => {
  const endpoint = read('api/weather/ground-report.php');
  assert.match(endpoint, /vayuma_api_require_methods\(\['POST'\]\)/);
  assert.match(endpoint, /vayuma_api_require_auth\(\)/);
  assert.match(endpoint, /vayuma_api_require_csrf\(\)/);
  assert.match(endpoint, /is_bool\(\$rainObserved\)/);
  assert.match(endpoint, /getOwnedFarm\(\(int\)\$farmId, \$userId\)/);
  assert.match(endpoint, /saveGroundObservation\(/);
  assert.match(read('api/weather/.htaccess'), /current\|forecast\|refresh\|ground-report/);
  assert.match(read('app/Repositories/WeatherRepository.php'), /reported_at >= DATE_SUB\(UTC_TIMESTAMP\(\), INTERVAL 2 HOUR\)/);
});

test('farmer weather page wires the report controls to the authenticated endpoint', () => {
  const page = read('weather.php');
  const js = read('assets/js/weather-intelligence.js');
  assert.match(page, /data-wx-ground-report/);
  assert.match(page, /data-wx-rain-observed="1"/);
  assert.match(page, /data-wx-rain-observed="0"/);
  assert.match(js, /fetch\('api\/weather\/ground-report\.php'/);
  assert.match(js, /'X-CSRF-Token': csrfToken/);
  assert.match(js, /rain_observed: button\.getAttribute\('data-wx-rain-observed'\) === '1'/);
});

test('ground observation migration is additive and idempotent', () => {
  const migration = fs.readFileSync(path.join(root, 'database/migrations/2026_12_weather_ground_observations.sql'), 'utf8');
  assert.match(migration, /CREATE TABLE IF NOT EXISTS farm_weather_ground_observations/);
  assert.match(migration, /FOREIGN KEY \(farm_id\) REFERENCES farms\(id\) ON DELETE CASCADE/);
  assert.match(migration, /FOREIGN KEY \(user_id\) REFERENCES users\(id\) ON DELETE CASCADE/);
  assert.doesNotMatch(migration, /\bDROP\s+(TABLE|DATABASE)\b/i);
});
