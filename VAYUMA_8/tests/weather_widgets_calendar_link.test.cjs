/**
 * Weather widgets + Weather↔Calendar linkage suite — animated condition
 * scenes, degrees-Celsius temperature widget, calendar prefill/quick-add
 * links, reminder delivery to the Notifications screen, and the
 * weather-vs-event intelligence bridge.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.resolve(__dirname, '..', 'vayuma');
const read = (p) => fs.readFileSync(path.join(ROOT, p), 'utf8');

test('1. Animated weather scenes: sun, clouds, rain, lightning, mist and wind keyframes with reduced-motion fallback', () => {
  const css = read('assets/css/components-weather.css');
  const anim = read('includes/weather_anim.php');

  for (const token of [
    '@keyframes wxSpin', '@keyframes wxGlow', '@keyframes wxDrift',
    '@keyframes wxFall', '@keyframes wxFlash', '@keyframes wxBolt',
    '@keyframes wxMist', '@keyframes wxWind', '@keyframes wxTwinkle',
    'wx-a-rot', 'wx-a-drift', 'wx-a-fall', 'wx-a-flash', 'wx-a-mist', 'wx-a-wind',
    'prefers-reduced-motion: reduce',
  ]) {
    assert.ok(css.includes(token), 'components-weather.css missing ' + token);
  }
  // Each farmer-facing condition has its own animated scene class.
  for (const scene of ['wx-scene--sunny', 'wx-scene--partly', 'wx-scene--overcast', 'wx-scene--fog',
    'wx-scene--drizzle', 'wx-scene--rain', 'wx-scene--showers', 'wx-scene--thunder']) {
    assert.ok(anim.includes(scene), 'weather_anim.php missing ' + scene);
  }
  // Night variant (moon + stars) and wind streaks for farmers' planning.
  assert.match(anim, /\$isNight|moon/);
  assert.ok(anim.includes('wx-a-wind'));
  assert.ok(anim.includes('function vayuma_wx_dimensional_glyph'));
  assert.ok(anim.includes('function vayuma_wx_temp_widget'));
});

test('2. Temperature is displayed in degrees Celsius — the farmers headline metric', () => {
  const wx = read('weather.php');
  const anim = read('includes/weather_anim.php');
  const css = read('assets/css/components-weather.css');

  assert.match(anim, /°C/);
  assert.ok(anim.includes('wx-anim-widget__unit'));
  assert.ok(css.includes('.wx-anim-widget__temp'));
  assert.ok(css.includes('font-variant-numeric: tabular-nums'));
  assert.match(wx, /wx-hero__temp-unit/);
  assert.match(wx, /°C/);
});

test('3. weather.php renders animated scenes in the hero and links every day to the Smart Calendar', () => {
  const wx = read('weather.php');

  // Hero: night/wind-aware animated glyph + explicit °C + calendar CTA.
  assert.match(wx, /vayuma_wx_dimensional_glyph\(\$wmoNow, false,/);
  assert.match(wx, /wx-hero__temp-unit/);
  assert.match(wx, /wx-cal-cta/);
  assert.match(wx, /href="calendar\.php\?focus=weather"/);

  // 7-day rows: per-day "Add to calendar" prefill with a smart task suggestion.
  assert.match(wx, /wx-day-add/);
  assert.match(wx, /calendar\.php\?wx_date=/);
  assert.match(wx, /wx_title=/);
  assert.match(wx, /wx_cat=/);
  assert.match(wx, /wx_reminder=/);
  // Smart suggestion logic keyed on the forecast itself.
  assert.match(wx, /\$dSugCat/);
  assert.match(wx, /water management|Water management|Irrigation|Scout fields/i);
});

test('4. Smart Calendar consumes weather prefill and offers one-click task templates', () => {
  const cal = read('calendar.php');
  const js = read('assets/js/smart-calendar.js');

  // Prefill intake (JS modal + no-JS quick add form) — gated so the modal only
  // opens on actual prefill requests.
  assert.match(cal, /wxCalPrefill/);
  assert.match(cal, /wxPrefillActive/);
  assert.match(cal, /\$wxPrefill\['title'\]/);
  assert.match(cal, /\$wxPrefill\['date'\]/);
  assert.match(cal, /value="<\?= h\(\$wxPrefill\['title'\]\) \?>"/);

  // Animated current-weather widget inside the calendar weather panel.
  assert.match(cal, /includes\/weather_anim\.php/);
  assert.match(cal, /vayuma_wx_dimensional_glyph/);
  assert.match(cal, /wx-anim-widget/);
  assert.match(cal, /°C/);
  assert.match(cal, /wx-quick-chip/);

  // smart-calendar.js applies the prefill through the custom modal (still zero prompt()).
  assert.match(js, /vayumaCalApplyWeatherPrefill/);
  assert.match(js, /openTaskModalForCreate/);
  assert.match(js, /wxCalPrefill/);
  assert.doesNotMatch(js, /window\.prompt\s*\(|(?<![a-zA-Z0-9_])prompt\s*\(/);
});

test('5. Reminder delivery reaches the Notifications screen in-platform', () => {
  const lib = read('lib/farm_notifications.php');
  const feed = read('api/ai_notifications_feed.php');
  const screen = read('notifications.php');
  const tick = read('cron/farm_calendar_tick.php');

  assert.match(lib, /function vayuma_calendar_reminders_sweep/);
  assert.ok(lib.includes('farm_event_reminders'));
  assert.ok(lib.includes("'agenda_reminder'"));
  assert.ok(lib.includes('smart_cal_rem_'));
  assert.ok(lib.includes("action_url"));
  // Idempotent delivery: pending -> sent, push deduplicated.
  assert.ok(lib.includes("status='sent'"));

  // Sweeps run where farmers look: AI notifications feed, Notifications screen, cron tick.
  assert.match(feed, /vayuma_calendar_reminders_sweep\(\$conn, \$userId\)/);
  assert.match(screen, /vayuma_calendar_reminders_sweep\(\$conn, \$userId\)/);
  assert.match(tick, /vayuma_calendar_reminders_sweep/);
});

test('6. Intelligence engine bridge: forecast-vs-event conflicts become weather alerts', () => {
  const lib = read('lib/farm_notifications.php');
  const cal = read('calendar.php');

  assert.match(lib, /function vayuma_weather_event_conflicts_push/);
  for (const rule of [
    'Spray wind conflict',        // spray + wind >= 20 km/h
    'Spray wash-off risk',        // spray + rain
    'Fertiliser leaching risk',   // fertiliser + heavy rain
    'Harvest weather risk',       // harvest + rain
    'Skip irrigation',            // irrigation + rain
    'wx_event_',
    "'weather_warning'",
  ]) {
    assert.ok(lib.includes(rule), 'conflict engine missing: ' + rule);
  }
  assert.match(cal, /vayuma_weather_event_conflicts_push/);
});
