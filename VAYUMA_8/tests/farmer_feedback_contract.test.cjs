'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

function loadFeedback(lang) {
  const listeners = {};
  const document = {
    documentElement: { lang },
    addEventListener(name, fn) { listeners[name] = fn; },
    querySelector() { return null; },
    createElement() { return { classList: { add() {}, remove() {}, contains() { return false; } }, setAttribute() {}, appendChild() {}, querySelector() { return { textContent: '' }; } }; },
    body: { appendChild() {} },
    readyState: 'loading'
  };
  const window = { addEventListener() {} };
  vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../vayuma/frontend/js/shell-feedback.js'), 'utf8'), { window, document, navigator: { onLine: true }, setTimeout, clearTimeout });
  return window.VayumaFeedback;
}

test('shared farmer feedback never exposes backend messages or status numbers', () => {
  const ui = loadFeedback('en');
  for (const failure of [
    { code: 'database', message: 'SQLSTATE[42000] select private data' },
    { code: 'server', message: 'PHP Fatal error in /var/www/app.php', status: 503 },
    { code: 'provider', message: 'Open-Meteo returned 429', status: 429 }
  ]) {
    const text = ui.responseText({ error: failure, status: failure.status }, failure.code);
    assert.doesNotMatch(text, /SQLSTATE|Fatal|Open-Meteo|\b(?:403|429|500|503)\b|\.php|database/i);
    assert.ok(text.length < 100);
  }
  assert.match(ui.failureText('auth_required', 403), /sign in/i);
  assert.match(ui.failureText('offline', 0), /Connection interrupted/i);
});

test('shared farmer feedback provides Swahili recovery language', () => {
  const ui = loadFeedback('sw');
  assert.match(ui.failureText('offline', 0), /Muunganisho/);
  assert.match(ui.failureText('auth_required', 401), /ingia tena/);
  assert.match(ui.failureText('validation', 422), /kagua taarifa/);
});

test('targeted surfaces preserve content and only mark confirmed or locally queued work', () => {
  const read = (file) => fs.readFileSync(path.join(__dirname, '../vayuma', file), 'utf8');
  const ledger = read('assets/js/ledger-live.js');
  assert.doesNotMatch(ledger, /renderAll\(optimistic\)/, 'failed ledger writes never invent balances');
  assert.match(ledger, /result\.response\.ok && j && j\.ok/, 'ledger save requires server confirmation');
  assert.match(ledger, /data-ledger-refresh-status/, 'stale ledger figures have a last-confirmed label and retry');
  const market = read('assets/js/market-store.js');
  assert.match(market, /autoLoadPaused = true/, 'automatic feed retries pause after failure');
  assert.match(market, /grid\.insertAdjacentHTML\('beforeend', data\.html\)/, 'existing marketplace listings remain mounted');
  assert.match(market, /Try again/, 'market feed has an explicit retry');
  const weatherPage = read('weather.php');
  assert.match(weatherPage, /\$wxPageSw/);
  assert.doesNotMatch(weatherPage, /Open-Meteo could not be reached|temporarily unreachable/);
  assert.match(weatherPage, /EAT/ , 'stale weather includes a local saved-at time');
  const weatherUi = read('assets/js/weather-intelligence.js');
  assert.match(weatherUi, /friendlyFailure/);
  assert.doesNotMatch(weatherUi, /offlineBannerText\.textContent = \(json && json\.error\)/);
  const taskApi = read('api/calendar_task.php');
  assert.match(taskApi, /vayuma_sync_seen\(\$conn, \$userId, \$syncKey\)/);
  assert.match(taskApi, /vayuma_sync_record\(\$conn, \$userId, \$syncKey/);
  assert.match(taskApi, /\$activity\['status'\] === 'completed'[\s\S]*?'replayed' => true/);
  assert.match(taskApi, /\$activity\['status'\] === 'scheduled'[\s\S]*?'replayed' => true/);
  const focus = read('assets/js/farmer-focus.js');
  assert.match(focus, /Saved on this device/);
  assert.match(focus, /vayuma:queuesynced/);
  const shell = read('frontend/js/shell-feedback.js');
  assert.match(shell, /Your details are still on this page/);
  assert.match(shell, /data-offline-queue/);
});
