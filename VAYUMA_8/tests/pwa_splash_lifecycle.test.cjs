'use strict';
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require('jsdom');

const appRoot = path.join(__dirname, '../vayuma');
const pwa = fs.readFileSync(path.join(appRoot, 'includes/pwa.php'), 'utf8');
const scriptMatch = pwa.match(/<script>\s*([\s\S]*?)<\/script>/);
assert.ok(scriptMatch, 'shared PWA head contains its inline splash controller');
const source = scriptMatch[1];

function makePage(reducedMotion = false) {
  const dom = new JSDOM('<!doctype html><html lang="en"><head></head><body style="overflow:hidden" class="modal-open"></body></html>', {
    runScripts: 'outside-only',
    pretendToBeVisual: true,
  });
  const timers = new Map();
  let timerId = 0;
  Object.defineProperty(dom.window.document, 'readyState', { configurable: true, value: 'loading' });
  dom.window.matchMedia = () => ({ matches: reducedMotion });
  dom.window.setTimeout = (fn, delay) => {
    const id = ++timerId;
    timers.set(id, { fn, delay });
    return id;
  };
  dom.window.clearTimeout = (id) => timers.delete(id);
  return {
    dom,
    timers,
    runDelay(delay) {
      const due = [...timers.entries()].filter(([, timer]) => timer.delay === delay);
      for (const [id, timer] of due) {
        timers.delete(id);
        timer.fn();
      }
    },
  };
}

test('splash lifecycle handlers are registered before the idempotency guard', () => {
  const registerAt = source.indexOf("window.addEventListener('pageshow', finish)");
  const guardAt = source.indexOf('if (controller.started) return;');
  assert.notEqual(registerAt, -1);
  assert.ok(registerAt < guardAt);
  assert.match(source, /window\.addEventListener\('pageshow', finish\);/);
  assert.match(source, /document\.addEventListener\('DOMContentLoaded', finish, \{ once: true \}\)/);
  assert.match(source, /window\.addEventListener\('load', finish, \{ once: true \}\)/);
  assert.match(source, /setTimeout\(finish, 4000\)/);
});

test('normal load clears the PWA-owned lock but preserves an unrelated body lock', () => {
  const page = makePage(false);
  const { window } = page.dom;
  window.eval(source);
  const root = window.document.documentElement;
  assert.ok(root.classList.contains('va-pwa-loading'));
  assert.equal(root.getAttribute('data-va-pwa-lock-owner'), 'initial-loading');
  assert.ok(root.querySelector('#va-boot'));

  window.document.dispatchEvent(new window.Event('DOMContentLoaded'));
  assert.ok(!root.classList.contains('va-pwa-loading'));
  assert.equal(root.hasAttribute('data-va-pwa-lock-owner'), false);
  assert.equal(root.querySelector('#va-boot'), null);
  assert.equal(window.document.body.style.overflow, 'hidden');
  assert.ok(window.document.body.classList.contains('modal-open'));
  page.dom.window.close();
});

test('persistent pageshow recovers a restored document after the first pageshow', () => {
  const page = makePage(true);
  const { window } = page.dom;
  window.eval(source);
  const root = window.document.documentElement;
  window.dispatchEvent(new window.Event('pageshow'));
  assert.ok(!root.classList.contains('va-pwa-loading'));

  // Model a bfcache-restored page whose owned class was retained at snapshot.
  root.setAttribute('data-va-pwa-lock-owner', 'initial-loading');
  root.classList.add('va-pwa-loading');
  window.dispatchEvent(new window.Event('pageshow'));
  assert.ok(!root.classList.contains('va-pwa-loading'));
  assert.equal(root.hasAttribute('data-va-pwa-lock-owner'), false);
  assert.equal(root.querySelector('#va-boot'), null);
  page.dom.window.close();
});

test('four-second safety cap clears splash when document lifecycle events do not arrive', () => {
  const page = makePage(false);
  const { window } = page.dom;
  window.eval(source);
  const root = window.document.documentElement;
  assert.ok(root.classList.contains('va-pwa-loading'));
  page.runDelay(4000);
  assert.ok(!root.classList.contains('va-pwa-loading'));
  assert.equal(root.querySelector('#va-boot'), null);
  page.dom.window.close();
});

test('duplicate head evaluation does not add duplicate boot surfaces or strand loading', () => {
  const page = makePage(true);
  const { window } = page.dom;
  window.eval(source);
  window.eval(source);
  const root = window.document.documentElement;
  assert.equal(root.querySelectorAll('#va-boot').length, 1);
  root.classList.add('va-pwa-loading');
  window.dispatchEvent(new window.Event('pageshow'));
  assert.ok(!root.classList.contains('va-pwa-loading'));
  page.dom.window.close();
});
