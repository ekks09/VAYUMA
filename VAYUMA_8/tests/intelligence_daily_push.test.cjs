const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..', 'vayuma');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');

test('daily target is 2-3 and the platform hard cap of 4 is enforced', () => {
  const src = read('lib/farm_intelligence.php');
  assert.match(src, /const VAYUMA_INTEL_DAILY_MIN = 2;/);
  assert.match(src, /const VAYUMA_INTEL_DAILY_MAX = 3;/);
  assert.match(src, /vayuma_notification_daily_cap\(\) - vayuma_intel_total_day_count/);
  assert.match(src, /return max\(0, min\(\$intelLeft, \$hardLeft\)\);/);
  assert.match(read('lib/farm_notifications.php'), /function vayuma_notification_daily_cap\(\): int\s*\{\s*return 4;/);
});

test('nudges and follow-up steps push as separate deduped notifications', () => {
  const src = read('lib/farm_intelligence.php');
  assert.match(src, /'intel_nudge:' \. \$userId \. ':' \. \$today/);
  assert.match(src, /'intel_todo:' \. \$userId \. ':' \. \$today/);
  assert.match(src, /'priority' => 'high'/);
  assert.doesNotMatch(src, /'priority' => 'urgent'/);
});

test('notification taps land on the recommendations insights section that exists', () => {
  const src = read('lib/farm_intelligence.php');
  assert.match(src, /#insights'/);
  assert.match(read('intelligence.php'), /id="insights"/);
});

test('daily pusher is wired into the recommendations page, dashboard and API', () => {
  assert.match(read('intelligence.php'), /vayuma_intel_push_daily\(/);
  assert.match(read('farmer_dashboard.php'), /vayuma_intel_push_daily\(/);
  assert.match(read('api/farm_intelligence.php'), /vayuma_intel_push_daily\(/);
});
