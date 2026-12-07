// Functional DOM proof for the floating AI trigger + Ask AI wiring and the
// dock Log-sheet -> quick-drawer flow. Executes the real frontend/js/
// ai-chat.js and assets/js/quick-drawers.js inside jsdom. Skips cleanly
// when jsdom is not installed (run: npm i -D jsdom, or NODE_PATH=...).
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

let JSDOM = null;
try { ({ JSDOM } = require('jsdom')); } catch (e) { JSDOM = null; }

const root = path.join(__dirname, '..', 'vayuma');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');

function makeDom(bodyHtml) {
  const dom = new JSDOM(`<!DOCTYPE html><html lang="en"><head>
    <meta name="vayuma-ai-csrf" content="test-token">
    <meta name="vayuma-ui-lang" content="en">
    <title>fixture</title></head><body>${bodyHtml}</body></html>`, {
    url: 'https://example.test/farmer_dashboard.php',
    runScripts: 'outside-only',
    pretendToBeVisual: true,
  });
  // jsdom has no network; park every fetch so boot code never rejects.
  dom.window.fetch = () => new Promise(() => {});
  return dom;
}

test('floating AI launcher exists, opens and closes the drawer', { skip: !JSDOM && 'jsdom not installed' }, () => {
  const dom = makeDom('<main><p>dashboard</p></main>');
  const { window } = dom;
  window.eval(read('frontend/js/ai-chat.js'));
  const doc = window.document;
  const launcher = doc.querySelector('.vayuma-ai-fab');
  assert.ok(launcher, 'AI launcher button was created');
  assert.ok(launcher.getAttribute('aria-label'), 'launcher carries an aria-label');
  assert.equal(launcher.getAttribute('aria-expanded'), 'false');
  launcher.click();
  assert.equal(doc.body.classList.contains('vy-chat-open'), true, 'drawer opens on launcher click');
  const overlay = doc.querySelector('.vy-chat-overlay');
  assert.ok(overlay && !overlay.hidden, 'overlay visible');
  assert.equal(launcher.getAttribute('aria-expanded'), 'true');
  doc.querySelector('.vy-chat-close').click();
  assert.equal(doc.body.classList.contains('vy-chat-open'), false, 'drawer closes');
  assert.equal(overlay.hidden, true, 'overlay hidden after close');
});

test('Ask AI pill opens the drawer and prefills the task prompt', { skip: !JSDOM && 'jsdom not installed' }, () => {
  const dom = makeDom('<button type="button" data-ai-open data-ai-prompt="Maize: Confirm planting readiness">Ask AI</button>');
  const { window } = dom;
  window.eval(read('frontend/js/ai-chat.js'));
  const doc = window.document;
  assert.ok(doc.querySelector('.vayuma-ai-fab'), 'launcher present');
  doc.querySelector('[data-ai-open]').click();
  assert.equal(doc.body.classList.contains('vy-chat-open'), true, 'Ask AI opens the drawer');
  const input = doc.getElementById('vy-prompt-input');
  assert.ok(input, 'composer input exists');
  assert.equal(input.value, 'Maize: Confirm planting readiness', 'task prompt prefilled');
});

test('dock Log sheet drawer trigger opens the drawer and closes the sheet', { skip: !JSDOM && 'jsdom not installed' }, () => {
  const dom = makeDom(`
    <details class="m-sheet" open>
      <summary>+ Log</summary>
      <div class="m-sheet--panel">
        <a href="expenses.php" data-drawer="money">Record Expense</a>
      </div>
    </details>
    <div class="vy-drawer" id="vy-drawer-money" hidden>
      <div class="vy-drawer__panel" tabindex="-1"><form id="vyMoneyForm"></form></div>
    </div>`);
  const { window } = dom;
  window.eval(read('assets/js/quick-drawers.js'));
  const doc = window.document;
  const sheet = doc.querySelector('.m-sheet');
  const drawer = doc.getElementById('vy-drawer-money');
  assert.equal(sheet.hasAttribute('open'), true, 'sheet starts open');
  assert.equal(drawer.hasAttribute('hidden'), true, 'drawer starts hidden');
  doc.querySelector('[data-drawer="money"]').click();
  assert.equal(drawer.hasAttribute('hidden'), false, 'drawer opened');
  assert.equal(sheet.hasAttribute('open'), false, 'sheet closed when drawer opened');
});

test('crop quick actions preselect the drawer mode and enterprise', { skip: !JSDOM && 'jsdom not installed' }, () => {
  const dom = makeDom(`
    <a href="expenses.php" data-drawer="money" data-money-mode="sale" data-crop-id="23">Record sale</a>
    <a href="calendar.php" data-drawer="activity" data-crop-id="23">Plan activity</a>
    <div class="vy-drawer" id="vy-drawer-money" hidden>
      <div class="vy-drawer__panel"><button data-drawer-close>Close</button>
        <form id="vyMoneyForm">
          <input type="hidden" id="vyMoneyAction" name="expense_action">
          <input type="radio" name="entry_type" value="expense" checked>
          <input type="radio" name="entry_type" value="sale">
          <select id="vyMoneyCrop"><option value="">Whole farm</option><option value="23">Avocado</option></select>
          <select id="vyMoneyCatExp"></select><select id="vyMoneyCatSale"></select>
          <div id="vyMoneyQty"></div><input id="vyMoneyName"><input id="vyMoneyDate">
        </form>
      </div>
    </div>
    <div class="vy-drawer" id="vy-drawer-activity" hidden>
      <div class="vy-drawer__panel"><select id="vyActCrop"><option value="">Whole farm</option><option value="23">Avocado</option></select></div>
    </div>`);
  const { window } = dom;
  window.eval(read('assets/js/quick-drawers.js'));
  const doc = window.document;
  doc.querySelector('[data-drawer="money"]').click();
  assert.equal(doc.querySelector('input[name="entry_type"][value="sale"]').checked, true);
  assert.equal(doc.getElementById('vyMoneyCrop').value, '23');
  assert.equal(doc.getElementById('vyMoneyAction').getAttribute('name'), 'sale_action');
  doc.querySelector('#vy-drawer-money [data-drawer-close]').click();
  doc.querySelector('[data-drawer="activity"]').click();
  assert.equal(doc.getElementById('vyActCrop').value, '23');
});
