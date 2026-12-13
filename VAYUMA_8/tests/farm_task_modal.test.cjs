// T37 (2026-12-13) — "Schedule Farm Task" quick-entry rebuild: the whole
// primary form must fit one mobile viewport (category pills, smart-optional
// title, When? chips, crop pills), secondary fields live behind a collapsed
// More-options drawer, no raw RFC 5545 RRULE anywhere in the open UI, no
// status picker and no completion log at creation, and Save is pinned to a
// sticky 48px footer. Blank titles generate "{Category} - {Crop or Farm}".
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const ROOT = path.resolve(__dirname, '..');
const read = (p) => fs.readFileSync(path.join(ROOT, p), 'utf8');

test('quick-entry modal: pills first, smart title, When chips, crop pills', () => {
  const page = read('vayuma/calendar.php');
  const cat = page.indexOf('class="sc-cat-picker"');
  const title = page.indexOf('id="scFieldTitle"');
  const when = page.indexOf('id="scWhenChips"');
  const crops = page.indexOf('id="scCropPills"');
  assert.ok(cat > -1 && title > -1 && when > -1, 'category pills + title + When chips exist');
  assert.ok(cat < title && title < when, 'order: category -> title -> when');
  assert.ok(crops > when, 'crop pills after the When row');
  assert.ok(page.includes('What needs doing? (or leave blank to use category)'), 'spec title placeholder');
  assert.ok(page.includes('data-when="today"') && page.includes('data-when="tomorrow"') && page.includes('data-when="pick"'),
    'Today / Tomorrow / Pick Date segmented row');
  assert.ok(page.indexOf('data-when="today"') < page.indexOf('data-when="tomorrow"'), 'Today first (default)');
  assert.ok(!/required placeholder="What needs doing/.test(page), 'title is optional');
});

test('secondary fields sit behind the collapsed More-options drawer', () => {
  const page = read('vayuma/calendar.php');
  assert.ok(page.includes('id="scMoreToggle"'), 'drawer toggle exists');
  assert.ok(page.includes('More options (Repeat, Priority, Dosage notes)'), 'spec toggle label');
  const toggle = page.indexOf('id="scMoreToggle"');
  const more = page.indexOf('id="scMoreOptions"');
  assert.ok(more > toggle, 'drawer renders after its toggle');
  assert.ok(/id="scMoreOptions" hidden/.test(page), 'collapsed by default');
  for (const id of ['scFieldPriority', 'scFieldRecurrence', 'scFieldReminder', 'scFieldDescription']) {
    assert.ok(page.indexOf('id="' + id + '"') > more, id + ' lives inside the drawer span');
  }
  assert.ok(page.includes('Inputs, application rate, or block...'), 'spec dosage placeholder');
  assert.ok(page.includes('7:00 AM on due date'), 'spec default reminder option');
  assert.ok(page.includes('>One-off<'), 'recurrence starts at One-off');
  assert.ok(page.includes('Every 2 weeks'), 'plain-language recurrence options');
});

test('removed fields: no RRULE UI, no status picker, no completion log at creation', () => {
  const page = read('vayuma/calendar.php');
  // The raw syntax input survives only as a hidden carrier for legacy series.
  const rruleWrap = page.indexOf('id="scCustomRruleWrap"');
  assert.ok(rruleWrap > -1 && /<div id="scCustomRruleWrap" hidden>/.test(page), 'RRULE carrier hidden');
  assert.ok(!page.includes('<option value="custom">Custom RRULE</option>'), 'Custom RRULE option gone');
  assert.ok(/<select id="scFieldStatus" hidden>/.test(page), 'status select hidden (hardcoded planned)');
  assert.ok(/id="scCompleteNotesWrap" hidden/.test(page), 'completion log hidden until Mark Completed');
  assert.ok(page.indexOf('id="scCompleteNotesWrap"') > page.indexOf('id="scMoreOptions"'), 'log is not part of the quick flow');
  const js = read('vayuma/assets/js/smart-calendar.js');
  assert.ok(js.includes("status: isEdit ? undefined : 'planned'"), 'status hardcodes planned on create');
  assert.ok(js.includes('quickTitle()'), 'client title fallback');
  assert.ok(js.includes("quickTitle()") && js.includes("' - '"), 'fallback format "{Category} - {Crop or Farm}"');
  assert.ok(js.includes('Confirm Completed'), 'completion log revealed by the complete action only');
});

test('sticky footer + stock-safe defaults', () => {
  const page = read('vayuma/calendar.php');
  assert.ok(page.includes('sc-btn-save--sticky'), 'sticky save button');
  const css = read('vayuma/assets/css/components-smart-calendar.css');
  assert.ok(css.includes('height:48px'), '48px primary button');
  assert.ok(css.includes('border-radius:12px'), '12px radius');
  assert.ok(css.includes('env(safe-area-inset-bottom)'), 'Android nav bar clearance');
  assert.ok(css.includes('position:sticky'), 'footer pins to the modal');
  const js = read('vayuma/assets/js/smart-calendar.js');
  assert.ok(js.includes("fStart.value = date + 'T08:00'"), 'quick chips default 08:00');
  assert.ok(js.includes('fAllDay.checked = true'), 'quick chips default all-day');
  assert.ok(js.includes("remOptToOffset(fReminder.value)"), 'reminder mapped to offsets server understands');
});

test('server mirrors the blank-title fallback', () => {
  const repo = read('vayuma/app/Repositories/CalendarEventRepository.php');
  assert.ok(repo.includes('$title = mb_substr($catLabel . \' - \' . $contextName, 0, 180);'), 'server generates the title');
  assert.ok(repo.includes('missing_title') === false, 'blank titles never 422');
  assert.ok(repo.includes('SELECT crop_name FROM farm_crops'), 'crop name for the fallback');
  assert.ok(repo.includes('SELECT farm_name FROM farms'), 'farm name for the fallback');
  const lint = spawnSync(path.join(ROOT, 'bin/php'), ['-l', path.join(ROOT, 'vayuma/calendar.php')], { encoding: 'utf8' });
  assert.ok(((lint.stdout || '') + (lint.stderr || '')).includes('No syntax errors'), 'calendar.php lint');
});
