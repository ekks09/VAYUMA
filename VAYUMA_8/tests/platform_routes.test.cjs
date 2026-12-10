#!/usr/bin/env node
/*
 * Platform route verification.
 *
 * Scans every PHP file under VAYUMA_8/vayuma for literal local page targets
 * (href=, action=, header("Location: …")) and asserts the target file exists.
 * Dynamic targets that mix PHP into the attribute are skipped — they are
 * covered by the render tests. Also spot-checks the journey endpoints.
 */
const fs = require('fs');
const path = require('path');
const { test } = require('node:test');
const assert = require('node:assert');

const VAYUMA = path.join(__dirname, '..', 'vayuma');

function walk(dir, out = []) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    const p = path.join(dir, e.name);
    if (e.isDirectory()) {
      if (e.name === 'tests') continue; // test harnesses use dummy hrefs
      walk(p, out);
    } else if (e.name.endsWith('.php') && !e.name.endsWith('_tests.php')) out.push(p);
  }
  return out;
}

const files = walk(VAYUMA);
const missing = [];
const checked = new Set();

const attrRe = /(?:href|action)=["']([A-Za-z0-9_\-./]+\.php)(?:[?#][^"']*)?["']/g;
const locRe = /Location:\s*["']?([A-Za-z0-9_\-./]+\.php)/gi;

for (const file of files) {
  const src = fs.readFileSync(file, 'utf8');
  const rel = path.relative(VAYUMA, file);
  for (const re of [attrRe, locRe]) {
    re.lastIndex = 0;
    let m;
    while ((m = re.exec(src))) {
      const target = m[1].replace(/^\//, ''); // root-absolute URLs resolve at vayuma/
      if (target.includes('<?')) continue; // dynamic — skipped
      const key = `${rel}->${target}`;
      if (checked.has(key)) continue;
      checked.add(key);
      const fromFile = path.resolve(path.dirname(file), target);
      const fromRoot = path.resolve(VAYUMA, target);
      if (!fs.existsSync(fromFile) && !fs.existsSync(fromRoot)) {
        missing.push(`${rel} -> ${target}`);
      }
    }
  }
}

test('every literal .php route in the app resolves to a real file', () => {
  assert.ok(checked.size > 200, `expected a broad scan, only checked ${checked.size} links`);
  assert.deepStrictEqual(missing, [], `broken routes:\n${missing.join('\n')}`);
});

test('journey endpoints referenced across the app all exist', () => {
  const journey = ['welcome.php', 'login.php', 'claim_account.php', 'register.php', 'verify_otp.php', 'complete.php', 'dashboard.php', 'help_support.php', 'subscription.php'];
  for (const f of journey) {
    assert.ok(fs.existsSync(path.join(VAYUMA, f)), `${f} missing`);
  }
});
