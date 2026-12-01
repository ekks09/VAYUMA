// Synthetic DOM test: the next-step card's "Later" control (lib/next_steps.php +
// assets/js/next-steps.js). Urgent steps have no Later; a follow-up disappears in
// place; hiding the main step reloads so the next one moves up; any failure falls
// back to the normal form post. Card HTML comes from the real PHP renderer.
const assert = require('node:assert/strict'), fs = require('node:fs'), path = require('node:path'), { execFileSync } = require('node:child_process'), { JSDOM, VirtualConsole } = require('jsdom');
const app = path.join(__dirname, '../vayuma');
const php = process.env.VAYUMA_PHP || 'php';
const tick = (ms = 30) => new Promise((r) => setTimeout(r, ms));
const render = (signals, lang = 'en') => execFileSync(php, ['-r',
  '$_SESSION=["vayuma_csrf_token"=>"tok"]; require "lib/next_steps.php";'
  + 'echo vayuma_ns_render(vayuma_ns_pick(vayuma_ns_build("farmer", json_decode($argv[1], true), $argv[2])) + ["lang" => $argv[2]], ["return" => "farmer_dashboard.php"]);',
  JSON.stringify(signals), lang], { cwd: app, encoding: 'utf8' });

function page(html) {
  const dom = new JSDOM('<!doctype html><html><body>' + html + '</body></html>', { url: 'https://example.test/farmer_dashboard.php', runScripts: 'outside-only', virtualConsole: new VirtualConsole() /* jsdom cannot reload */ });
  const w = dom.window;
  const calls = [];
  let reply = { ok: true, key: 'x', until: 1 };
  w.fetch = (url, opts) => { calls.push({ url: String(url), opts }); return Promise.resolve({ json: async () => reply }); };
  const posted = [];
  w.HTMLFormElement.prototype.submit = function () { posted.push(this.querySelector('[name=key]').value); };
  w.eval(fs.readFileSync(path.join(app, 'assets/js/next-steps.js'), 'utf8'));
  const later = (key) => {
    const form = w.document.querySelector('form[data-ns-later] input[name=key][value="' + key + '"]').form;
    form.dispatchEvent(new w.Event('submit', { bubbles: true, cancelable: true }));
  };
  return { w, d: w.document, calls, posted, later, setReply: (r) => { reply = r; } };
}

(async () => {
  // 1. Urgent main step (waiting buyers) + two setup follow-ups.
  const a = page(render({ requests: 2, profile: 0, access: false, farms: 1, crops: 1, tasks: 1 }));
  assert.equal(a.d.querySelectorAll('[data-next-steps]').length, 1);
  assert.equal(a.d.querySelector('.vy-ns__main').dataset.nsStep, 'requests');
  assert.equal(a.d.querySelector('.vy-ns__main form[data-ns-later]'), null, 'urgent steps cannot be hidden');
  assert.equal(a.d.querySelectorAll('.vy-ns__list form[data-ns-later]').length, 2);
  assert.equal(a.d.querySelector('script:not([src])'), null, 'card markup carries no inline script');

  // 2. Hiding a follow-up removes just that row, in place.
  a.later('profile'); await tick();
  assert.equal(a.calls.length, 1);
  assert.equal(a.calls[0].url, 'https://example.test/api/next_steps_later.php');
  assert.equal(a.calls[0].opts.method, 'POST');
  assert.equal(a.calls[0].opts.headers.Accept, 'application/json');
  assert.equal(a.calls[0].opts.body.get('key'), 'profile');
  assert.equal(a.calls[0].opts.body.get('csrf_token'), 'tok');
  assert.equal(a.d.querySelector('[data-ns-step="profile"]'), null);
  assert.ok(a.d.querySelector('[data-ns-step="access"]'));
  assert.ok(a.d.querySelector('.vy-ns__then'));

  // 3. Hiding the last follow-up removes the "Then" list; the urgent step stays.
  a.later('access'); await tick();
  assert.equal(a.d.querySelector('.vy-ns__list'), null);
  assert.equal(a.d.querySelector('.vy-ns__then'), null);
  assert.equal(a.d.querySelector('.vy-ns__main').dataset.nsStep, 'requests');
  assert.deepEqual(a.posted, [], 'no fallback post when the request worked');

  // 4. Hiding a non-urgent main step fades the card (the page then reloads to promote the next step).
  const b = page(render({ profile: 0, access: false, farms: 1, crops: 1, tasks: 1 }));
  assert.equal(b.d.querySelector('.vy-ns__main').dataset.nsStep, 'profile');
  b.later('profile'); await tick();
  assert.ok(b.d.querySelector('[data-next-steps]').classList.contains('is-leaving'));

  // 5. A refused request falls back to the normal form post.
  const c = page(render({ profile: 0, farms: 1, crops: 1, tasks: 1 }));
  c.setReply({ ok: false, error: 'Your session expired.' });
  c.later('profile'); await tick();
  assert.deepEqual(c.posted, ['profile']);

  // 6. Kiswahili label.
  const s = page(render({ profile: 0, farms: 1, crops: 1, tasks: 1 }, 'sw'));
  assert.equal(s.d.querySelector('form[data-ns-later] button').textContent, 'Baadaye');
  assert.match(s.d.querySelector('form[data-ns-later] button').getAttribute('aria-label'), /^Ficha hatua hii kwa saa 24: /);

  console.log('next_steps_dom: all checks passed');
})().catch((e) => { console.error(e); process.exit(1); });
