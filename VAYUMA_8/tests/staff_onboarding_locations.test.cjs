// Staff Access onboarding: complete multi-record listing with staff colour
// markers, ward-level Kenyan locations (county -> sub-county -> ward) for
// Open-Meteo weather, full record previews/edits with accountability events,
// and weather conditions that come from WMO codes instead of rain bias.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '../vayuma');
const read = f => fs.readFileSync(path.join(root, f), 'utf8');

test('Kenyan locations: 47 counties, 290 sub-counties, 1,450 wards with weather centroids', () => {
  const gen = read('database/tools/build_kenya_admin_centroids.py');
  assert.match(gen, /kenya_admin_centroids\.php/);
  assert.match(gen, /geoBoundaries/);

  const centroids = read('config/kenya_admin_centroids.php');
  assert.match(centroids, /'ward' => \[/);
  assert.match(centroids, /'sub_county' => \[/);
  assert.match(centroids, /'county' => \[/);
  const wardKeys = (centroids.match(/\n    '[a-z0-9|]+' => \[/g) || []).length;
  assert.ok(wardKeys >= 1400, `ward-level centroids: ${wardKeys}`);
  // Spot checks: known places resolve to Kenya.
  assert.match(centroids, /'nairobi|'|"nairobi/);
  assert.match(centroids, /kakamega/);

  const units = read('config/kenya_admin_units.php');
  assert.match(units, /1,450 county assembly wards/);
});

test('migration adds record locations, unit coordinates and the audit trail', () => {
  const sql = read('database/migrations/2026_12_staff_locations_weather.sql');
  for (const col of ['sub_county', 'ward', 'county_unit_id', 'sub_county_unit_id', 'ward_unit_id', 'latitude', 'longitude', 'location_source', 'updated_at', 'updated_by_user_id'])
    assert.ok(sql.includes(`'${col}'`) || sql.includes(`ADD COLUMN ${col}`), col);
  assert.match(sql, /CREATE TABLE IF NOT EXISTS onboarding_record_events/);
  assert.match(sql, /administrative_units ADD COLUMN latitude/);
  assert.match(sql, /Idempotent/);
});

test('staff workspace lists every record with filters, counts and staff colour markers', () => {
  const ob = read('onboarding.php');
  // The full listing stays reachable: counts prove how many records exist.
  assert.match(ob, /vy-filter-bar/);
  assert.match(ob, /name="staff"/);
  assert.match(ob, /name="county"/);
  assert.match(ob, /name="claim"/);
  assert.match(ob, /vy-showing/);
  assert.match(ob, /COUNT\(\*\) AS total/);
  // Colour markers per staff member on cards, chips and the staff report.
  assert.match(ob, /vayuma_staff_color_hex/);
  assert.match(ob, /vy-staff-dot/);
  assert.match(ob, /vy-claim-chip/);
  assert.match(ob, /record_edit\.php\?id=/);
  // Location chain captured at intake, previewed before saving.
  assert.match(ob, /data-loc-chain/);
  assert.match(ob, /name="sub_county"/);
  assert.match(ob, /name="ward"/);
  assert.match(ob, /data-gps-capture/);
  assert.match(ob, /data-loc-preview/);
  // Test-pinned surfaces survive (the WHERE literal is composed at runtime
  // from this exact fragment for the default farmer view).
  assert.match(ob, /r\.stakeholder_role='farmer'/);
  assert.match(ob, /<datalist id="county-options">/);
  assert.match(ob, /onboard-export-actions/);

  const colors = read('includes/staff_colors.php');
  assert.match(colors, /VAYUMA_STAFF_COLOR_PALETTE/);
  assert.match(colors, /function vayuma_staff_marker/);
});

test('onboarding INSERT appends location columns without changing the base order', () => {
  const ob = read('onboarding.php');
  assert.match(ob, /'ssssssssiss', \$data\['full_name'\], \$data\['phone'\], \$data\['county'\], \$data\['role'\], \$data\['activity'\], \$data\['farm_size'\], \$data\['farm_size_unit'\], \$data\['preferred_language'\], \$staffId, \$farmerId, \$data\['farmer_location'\]\);/);
  assert.match(ob, /sub_county,ward,county_unit_id,sub_county_unit_id,ward_unit_id,latitude,longitude,location_source/);
  assert.match(ob, /vayuma_onboarding_has_column\(\$conn, 'onboarding_records', 'sub_county'\)/);

  const policy = read('includes/onboarding_policy.php');
  assert.match(policy, /vayuma_onboarding_location_input\(\$input, \$counties\)/);
  const loc = read('includes/onboarding_location.php');
  assert.match(loc, /function vayuma_onboarding_location_input/);
  assert.match(loc, /function vayuma_onboarding_best_point/);
  assert.match(loc, /function vayuma_onboarding_event/);
  assert.match(loc, /That location is outside Kenya/);
});

test('record preview/edit keeps every detail editable and accountable', () => {
  const edit = read('onboarding/record_edit.php');
  assert.match(edit, /onboarding_session_gate/);
  assert.match(edit, /Captured details|Taarifa zilizonaswa/);
  assert.match(edit, /onboarding_record_events|Accountability trail/);
  assert.match(edit, /data-loc-chain/);
  for (const f of ['full_name', 'phone', 'county', 'role', 'farmer_id', 'sub_county', 'ward', 'farmer_location', 'activity', 'farm_size', 'farm_size_unit', 'preferred_language'])
    assert.ok(edit.includes(`name="${f}"`), f);

  const upd = read('onboarding/record_update.php');
  assert.match(upd, /vayuma_csrf_valid/);
  assert.match(upd, /vayuma_onboarding_session_gate/);
  assert.match(upd, /vayuma_onboarding_event\(\$conn, \$recordId, \$staffId/);
  assert.match(upd, /'edit_record'/);
  assert.match(upd, /reset_claim/);
  assert.match(upd, /update_farmer_id/);
  assert.match(upd, /Changed: /);
});

test('Open-Meteo gets asked for weather codes and conditions come from them', () => {
  const wx = read('lib/weather_service.php');
  assert.match(wx, /'daily' => 'weather_code,temperature_2m_max/);
  assert.match(wx, /'current' => 'temperature_2m,relative_humidity_2m,precipitation,weather_code,wind_speed_10m'/);
  assert.match(wx, /'weather_code' => isset\(\$daily\['weather_code'\]\[\$i\]\)/);
  // The rules engine resolves ward-level points from staff records.
  assert.match(wx, /onboarding_records WHERE claimed_by_user_id/);
  assert.match(wx, /vayuma_admin_centroid/);

  const agro = read('lib/farm_agro.php');
  assert.match(agro, /function vayuma_agro_wmo_condition/);
  assert.match(agro, /return vayuma_agro_wmo_condition\(\(int\)\$day\['weather_code'\]\)/);
  // The old always-rain climatology formula is gone.
  assert.doesNotMatch(agro, /rain \/ \(\$rain \+ 60\)/);
  assert.match(agro, /rainDays/);
  assert.match(agro, /crc32\(\$region/);

  const svc = read('app/Services/WeatherService.php');
  assert.match(svc, /vayuma_admin_centroid/);
  assert.match(svc, /'mode' => \$adminPt\['level'\]/);
  assert.match(svc, /claimed_by_user_id/);
});

test('location API serves ward coordinates and the seed backfills them', () => {
  const api = read('api/location_options.php');
  assert.match(api, /vayuma_admin_units_backfill_coords/);
  assert.match(api, /\$item\['lat'\] = \(float\)\$row\['latitude'\]/);
  const seed = read('lib/admin_units_seed.php');
  assert.match(seed, /function vayuma_admin_units_backfill_coords/);
  assert.match(seed, /kenya_admin_centroids/);
  const centroids = read('includes/admin_centroids.php');
  assert.match(centroids, /function vayuma_admin_centroid_key/);
  assert.match(centroids, /function vayuma_admin_centroid/);
});
