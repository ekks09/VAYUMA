// Synthetic DOM test for the dashboard Today hub: real PHP markup (fixture
// state, no DB) + assets/js/today-hub.js in jsdom with a scripted fetch.
//   NODE_PATH=<dir with jsdom> node tests/today_hub_dom.cjs   (VAYUMA_PHP=php)
const assert = require('node:assert/strict'), fs = require('node:fs'), path = require('node:path'), { spawnSync } = require('node:child_process'), { JSDOM } = require('jsdom');
const root = path.resolve(__dirname, '../vayuma'), php = process.env.VAYUMA_PHP || 'php';
const tick = (ms = 30) => new Promise(r => setTimeout(r, ms));

function render(lang) {
  const code = `
    date_default_timezone_set('UTC'); $_SESSION = [];
    require ${JSON.stringify(root + '/lib/today_hub.php')};
    $days = [];
    for ($i = 0; $i < 7; $i++) $days[] = ['date' => date('Y-m-d', strtotime("2026-12-03 +$i day")), 'condition' => 'clear', 't_max' => 26, 't_min' => 14, 'rain_prob' => 10, 'rain_mm' => 0, 'wind_max' => 9];
    $farm = ['id' => 'farm', 'kind' => 'farm', 'label' => 'Kamau Farm', 'place' => 'Nyeri', 'precision' => 'county', 'approximate' => true, 'fallback' => false, 'primary' => true,
      'point' => ['lat' => -0.42, 'lon' => 36.95, 'county' => 'Nyeri', 'region_code' => 'central_highlands']];
    $locs = ['items' => [$farm], 'primary' => 'farm', 'saved_ok' => true, 'saved_error' => null, 'prefs' => vayuma_aip_defaults(1)];
    $wx = ['location' => $farm, 'locations' => $locs, 'wx' => ['current' => ['temp_c' => 22, 'humidity_pct' => 60, 'wind_kmh' => 8, 'condition' => 'clear'], 'days' => $days,
      'source' => 'cached', 'stale' => true, 'fetched_at' => '2026-12-02 18:00:00'], 'thresholds' => vayuma_td_thresholds($locs['prefs']), 'lang' => '${lang}', 'now' => '2026-12-03 09:00'];
    echo vayuma_td_render_hub(['lang' => '${lang}', 'today' => '2026-12-03', 'now' => '2026-12-03 09:00', 'dates' => vayuma_td_strip_dates('2026-12-03'),
      'events' => [['id' => 5, 'title' => 'Spray beans', 'date' => '2026-12-03', 'time' => '07:00', 'category' => 'spraying', 'location' => null, 'notes' => null, 'done' => false]],
      'events_ok' => true, 'events_error' => null, 'farm' => [['id' => 9, 'title' => 'Weed maize', 'date' => '2026-12-04', 'category' => 'Weeding', 'status' => 'scheduled', 'farm' => 'Kamau Farm', 'href' => 'calendar.php?view=day&date=2026-12-04']],
      'counts' => ['2026-12-03' => 1, '2026-12-04' => 1], 'locations' => $locs, 'weather' => $wx, 'csrf' => 'tok123']);`;
  const r = spawnSync(php, ['-d', 'display_errors=stderr', '-r', code], { encoding: 'utf8' });
  assert.equal(r.status, 0, r.stderr + r.stdout);
  assert.equal(r.stderr.trim(), '', 'render emits no PHP warnings');
  return r.stdout;
}

(async () => {
  for (const lang of ['en', 'sw', 'sheng']) {
    const hubHtml = render(lang);
    const dom = new JSDOM(`<!doctype html><html lang="en"><head></head><body><main>${hubHtml}</main></body></html>`, { url: 'https://example.test/farmer_dashboard.php', runScripts: 'outside-only', pretendToBeVisual: true });
    const w = dom.window, d = w.document, q = s => d.querySelector(s), qa = s => [...d.querySelectorAll(s)];
    w.confirm = () => true;
    w.HTMLElement.prototype.scrollIntoView = function () {};
    const calls = [];
    let nextId = 50;
    const server = {
      events: [{ id: 5, title: 'Spray beans', date: '2026-12-03', time: '07:00', category: 'spraying', location: null, notes: null, done: false }],
      farm: [{ id: 9, title: 'Weed maize', date: '2026-12-04', category: 'Weeding', status: 'scheduled', farm: 'Kamau Farm', href: 'calendar.php?view=day&date=2026-12-04' }]
    };
    const places = [{ id: 'farm', kind: 'farm', label: 'Kamau Farm', place: 'Nyeri', primary: true, approximate: true, fallback: false, precision: 'county centre (approximate)' }];
    w.fetch = (url, opts) => {
      const data = Object.fromEntries(opts.body.entries());
      calls.push({ url, data });
      const ok = (json, status = 200) => Promise.resolve({ ok: true, status, json: async () => ({ ok: true, ...json }) });
      assert.equal(data.csrf_token, 'tok123', 'every request carries the CSRF token');
      if (url === 'api/calendar_events.php') {
        if (data.action === 'list') {
          const inRange = x => x.date >= data.from && x.date <= data.to;
          return ok({ events: server.events.filter(inRange), farm: server.farm.filter(inRange), counts: {} });
        }
        if (data.action === 'create') {
          if (!data.title) return Promise.resolve({ ok: false, status: 422, json: async () => ({ ok: false, field: 'title', error: 'Give the event a title' }) });
          const ev = { id: ++nextId, title: data.title, date: data.event_date, time: data.event_time || null, category: data.category, location: data.location_label || null, notes: data.notes || null, done: false };
          server.events.push(ev);
          return ok({ event: ev, message: 'Event saved.' }, 201);
        }
        if (data.action === 'toggle') { const ev = server.events.find(e => e.id === +data.id); ev.done = data.done === '1'; return ok({ event: { ...ev }, message: 'Marked as done.' }); }
        if (data.action === 'delete') { server.events = server.events.filter(e => e.id !== +data.id); return ok({ id: +data.id, message: 'Event deleted.' }); }
      }
      if (url === 'api/weather_locations.php') {
        if (data.action === 'weather') return ok({ id: data.id, html: `<div class="td-wx__panel" data-td-panel data-td-loc-id="${data.id}" data-needs-refresh="0"><p class="td-src">Live for ${data.id}</p><button type="button" data-td-refresh>r</button></div>`, locations: places, primary: 'farm' });
        if (data.action === 'units') return ok({ county: data.county, subcounties: [{ name: 'Nyeri Town', wards: ['Rware', 'Kamakwa/Mukaro'] }] });
        if (data.action === 'create') { places.push({ id: '77', kind: 'saved', label: data.label, place: [data.ward, data.subcounty, data.county].filter(Boolean).join(', '), primary: false, approximate: false, fallback: false, precision: 'ward' }); return ok({ id: '77', locations: places, primary: 'farm', message: 'Location saved.' }, 201); }
        if (data.action === 'set_primary') { places.forEach(p => { p.primary = p.id === data.id; }); return ok({ locations: places, primary: data.id, message: 'ok' }); }
        if (data.action === 'delete') { places.splice(places.findIndex(p => p.id === data.id), 1); places[0].primary = true; return ok({ locations: places, primary: 'farm', message: 'Location removed.' }); }
      }
      return Promise.reject(new Error('unexpected ' + url + ' ' + JSON.stringify(data)));
    };
    w.eval(fs.readFileSync(path.join(root, 'assets/js/today-hub.js'), 'utf8'));
    await tick(1100); // after-paint refresh of the cached panel

    // 0. Stale cached panel refreshed once after paint, without any GPS prompt.
    assert.ok(calls.some(c => c.data.action === 'weather' && c.data.id === 'farm'), `${lang}: stale weather refreshes after paint`);
    assert.match(q('[data-td-wx-body]').textContent, /Live for farm/);
    assert.equal(q('.td-layer [data-td-sheet="cal"]') !== null, true, 'drawers moved to a body-level layer');

    // 1. Strip: today highlighted; tapping a date opens the drawer on that date.
    assert.equal(q('.td-date.is-today').getAttribute('data-td-date'), '2026-12-03');
    q('[data-td-date="2026-12-04"]').dispatchEvent(new w.MouseEvent('click', { bubbles: true, cancelable: true }));
    await tick();
    const cal = q('[data-td-sheet="cal"]');
    assert.equal(cal.hidden, false, `${lang}: calendar opens`);
    assert.equal(q('[data-td-cell="2026-12-04"]').getAttribute('aria-selected'), 'true', 'drawer anchored to the tapped date');
    assert.match(q('[data-td-day-list]').textContent, /Weed maize/, 'farm-calendar task listed for that day');
    assert.equal(qa('[data-td-cell]').length, 42, 'month grid has 6 weeks');
    assert.ok(calls.some(c => c.data.action === 'list' && c.data.from === '2026-11-30' && c.data.to === '2027-01-10'), 'month range fetched');

    // 2. Today's event is listed; toggle complete without a reload.
    q('[data-td-cell="2026-12-03"]').click();
    await tick();
    assert.match(q('[data-td-day-list]').textContent, /Spray beans/);
    q('[data-td-ev-toggle="5"]').click();
    await tick();
    assert.ok(q('[data-td-ev="5"]').classList.contains('is-done'), 'toggled to done');
    assert.equal(calls.filter(c => c.data.action === 'toggle').pop().data.done, '1');

    // 3. Add an event: validation, then save → listed + strip dot.
    q('[data-td-add-toggle]').click();
    const form = q('[data-td-ev-form]');
    assert.equal(form.hidden, false);
    assert.equal(form.elements.event_date.value, '2026-12-03', 'date prefilled from the selected day');
    form.dispatchEvent(new w.Event('submit', { bubbles: true, cancelable: true }));
    await tick();
    assert.equal(q('[data-td-form-error]').hidden, false, 'empty title blocked client-side');
    form.elements.title.value = 'Co-op meeting';
    form.elements.event_date.value = '2026-12-05';
    form.elements.event_time.value = '14:00';
    form.elements.category.value = 'meeting';
    form.elements.location_label.value = 'Karatina';
    form.elements.notes.value = '<img src=x onerror=alert(1)>';
    form.dispatchEvent(new w.Event('submit', { bubbles: true, cancelable: true }));
    await tick(60);
    const created = calls.filter(c => c.data.action === 'create' && c.url === 'api/calendar_events.php').pop().data;
    assert.deepEqual([created.title, created.event_date, created.event_time, created.category, created.location_label], ['Co-op meeting', '2026-12-05', '14:00', 'meeting', 'Karatina']);
    assert.equal(form.hidden, true, 'form closes after save');
    assert.equal(q('[data-td-cell="2026-12-05"]').getAttribute('aria-selected'), 'true', 'jumps to the new event day');
    assert.match(q('[data-td-day-list]').textContent, /Co-op meeting/);
    assert.equal(q('[data-td-day-list] img'), null, 'notes rendered as text, not HTML');
    assert.equal(q('.td-strip [data-td-date="2026-12-05"] [data-td-dots]').children.length, 1, 'strip dot added');

    // 4. Delete it.
    q(`[data-td-ev-delete="${nextId}"]`).click();
    await tick();
    assert.doesNotMatch(q('[data-td-day-list]').textContent, /Co-op meeting/, 'deleted without reload');
    assert.equal(q('.td-strip [data-td-date="2026-12-05"] [data-td-dots]').children.length, 0);

    // 5. Escape closes the drawer.
    d.dispatchEvent(new w.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    await tick(300);
    assert.equal(cal.hidden, true, 'Escape closes');

    // 6. Add a second weather place (county → sub-county → ward), then it loads.
    q('[data-td-loc-add]').click();
    await tick();
    const lf = q('[data-td-loc-form]');
    lf.elements.label.value = 'Second plot';
    lf.elements.county.value = 'Nyeri';
    lf.elements.county.dispatchEvent(new w.Event('change', { bubbles: true }));
    await tick();
    assert.equal(lf.elements.subcounty.disabled, false, 'sub-counties loaded from the IEBC list');
    lf.elements.subcounty.value = 'Nyeri Town';
    lf.elements.subcounty.dispatchEvent(new w.Event('change', { bubbles: true }));
    lf.elements.ward.value = 'Rware';
    lf.dispatchEvent(new w.Event('submit', { bubbles: true, cancelable: true }));
    await tick(80);
    const pc = calls.filter(c => c.data.action === 'create' && c.url === 'api/weather_locations.php').pop().data;
    assert.deepEqual([pc.label, pc.county, pc.subcounty, pc.ward, pc.latitude], ['Second plot', 'Nyeri', 'Nyeri Town', 'Rware', '']);
    assert.ok(q('[data-td-loc="77"]'), 'new chip shown');
    assert.equal(q('[data-td-loc="77"]').getAttribute('aria-pressed'), 'true', 'new place becomes active');
    assert.match(q('[data-td-wx-body]').textContent, /Live for 77/, 'weather for the new place loaded');

    // 7. Switch back with a chip; make the place open first; remove it.
    q('[data-td-loc="farm"]').click();
    await tick();
    assert.match(q('[data-td-wx-body]').textContent, /Live for farm/);
    q('[data-td-loc-manage]').click();
    await tick();
    q('[data-td-primary="77"]').click();
    await tick();
    assert.ok(q('[data-td-loc="77"] .td-loc__star'), 'star moves to the chosen place');
    q('[data-td-remove="77"]').click();
    await tick();
    assert.equal(q('[data-td-loc="77"]'), null, 'place removed');

    // 8. The device location was never requested.
    assert.equal(calls.some(c => c.data.latitude && c.data.latitude !== ''), false, 'no coordinates sent');
    w.close();
    console.log(`ok - today hub DOM flow (${lang})`);
  }
})().catch(e => { console.error(e); process.exit(1); });
