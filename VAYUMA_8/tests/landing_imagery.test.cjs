// Static landing-imagery audit: HD matching (never upscale), scrim/mask CSS,
// glass fallbacks, loading attrs, Nairobi year, and no-people alt text.
// No browser, no PHP, no network.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs'), path = require('node:path');
const root = path.join(__dirname, '../vayuma');
const read = f => fs.readFileSync(path.join(root, f), 'utf8');
const welcome = read('welcome.php'), css = read('assets/css/landing.css');

function jpgSize(buf) {
  let i = 2;
  while (i < buf.length) {
    if (buf[i] !== 0xFF) { i++; continue; }
    const m = buf[i + 1];
    if (m === 0xC0 || m === 0xC1 || m === 0xC2) return [buf.readUInt16BE(i + 7), buf.readUInt16BE(i + 5)];
    if (m === 0xD8) { i += 2; continue; }
    if ((m >= 0xD0 && m <= 0xD9) || m === 0x01) { i += 2; continue; }
    i += 2 + buf.readUInt16BE(i + 2);
  }
  return null;
}
function webpSize(buf) {
  const four = buf.subarray(12, 16).toString();
  if (four === 'VP8 ') return [buf.readUInt16LE(26) & 0x3FFF, buf.readUInt16LE(28) & 0x3FFF];
  if (four === 'VP8L') {
    const b = buf.subarray(21, 25);
    return [(b[0] | ((b[1] & 0x3F) << 8)) + 1, ((((b[1] >> 6) & 3) | (b[2] << 2) | ((b[3] & 0xF) << 10))) + 1];
  }
  if (four === 'VP8X') return [buf.readUIntLE(24, 3) + 1, buf.readUIntLE(27, 3) + 1];
  return null;
}
function pngSize(buf) { return [buf.readUInt32BE(16), buf.readUInt32BE(20)]; }
const nativeSize = f => {
  const buf = fs.readFileSync(path.join(root, f));
  if (f.endsWith('.jpg')) return jpgSize(buf);
  if (f.endsWith('.png')) return pngSize(buf);
  return webpSize(buf);
};
const imgs = [...welcome.matchAll(/<img\s[^>]*>/g)].map(m => m[0]);
const attr = (tag, name) => (tag.match(new RegExp(name + '="([^"]*)"')) || [])[1];

test('every landing image resolves and declares honest dimensions', () => {
  assert.ok(imgs.length >= 7, `expected 7+ imgs, saw ${imgs.length}`);
  for (const tag of imgs) {
    const src = attr(tag, 'src');
    assert.ok(src && fs.existsSync(path.join(root, src)), `missing file ${src}`);
    const [nw, nh] = nativeSize(src);
    assert.equal(String(nw), attr(tag, 'width'), `${src} width`);
    assert.equal(String(nh), attr(tag, 'height'), `${src} height`);
    assert.ok(attr(tag, 'alt') !== undefined, `${src} alt`);
    assert.ok(['eager', 'lazy'].includes(attr(tag, 'loading')), `${src} loading`);
    assert.equal(attr(tag, 'decoding'), 'async', `${src} decoding`);
  }
});

test('display sizes never upscale natives (HD rule)', () => {
  // Medallions: 160px natives capped at 128px display.
  assert.match(css, /\.ld-medallion img \{[^}]*clamp\(96px, 12vw, 128px\)/s);
  for (const crop of ['maize', 'kale', 'coffee', 'beans'])
    assert.deepEqual(nativeSize(`assets/images/agro/crop-${crop}.webp`), [160, 160]);
  // Band bg: 1200px native inside the 1180px wrap; blend: 1408px native.
  assert.match(css, /\.ld-wrap \{[^}]*min\(1180px/s);
  assert.deepEqual(nativeSize('assets/images/agro/hero-highland-weather.jpg'), [1200, 669]);
  assert.deepEqual(nativeSize('assets/images/pwa/slide-2-aerial-crop-rows.jpg'), [1408, 768]);
  // Hero: 1376px native in a ~half-wrap column with object-fit cover.
  assert.match(css, /\.ld-hero-media img \{[^}]*object-fit: cover/s);
  assert.deepEqual(nativeSize('assets/images/landing/hero-tea-plantation-kenya.jpg'), [1376, 768]);
  assert.match(welcome, /hero-tea-plantation-kenya\.jpg"[^>]*fetchpriority="high"/);
});

test('scrim panels, medallion rings and blended edges are wired', () => {
  for (const cls of ['ld-medallions', 'ld-medallion-row', 'ld-medallion', 'ld-blend', 'ld-blend--light', 'ld-blend-chip', 'ld-band-bg'])
    assert.ok(welcome.includes(cls) && css.includes('.' + cls), cls);
  assert.match(css, /\.ld-hero-media::after \{[^}]*linear-gradient/s);
  assert.match(css, /\.ld-medallion img \{[^}]*aspect-ratio: 1 \/ 1[^}]*border-radius: 50%/s);
  assert.match(css, /\.ld-blend--light::after \{[^}]*linear-gradient\(90deg[^}]*linear-gradient\(180deg/s);
  // CTA copy zone stays on solid brand green; image only reveals right.
  assert.match(css, /\.ld-band::after \{[^}]*#0F5132 0%, #0F5132 34%/s);
  assert.match(css, /\.ld-band \{[^}]*overflow: hidden/s);
  assert.match(css, /\.ld-about > \.ld-blend \{[^}]*grid-column: 1 \/ -1/s);
});

test('glass accents keep solid fallbacks; imagery is never blur-filtered', () => {
  assert.match(css, /\.ld-hero-caption \{[^}]*background: rgba\(15, 81, 50, \.90\)/s);
  assert.match(css, /\.ld-blend-chip \{[^}]*background: rgba\(15, 81, 50, \.92\)/s);
  assert.ok(css.includes('@supports ((backdrop-filter: blur(8px))'));
  const noGlass = css.split('\n').filter(l => !l.includes('backdrop-filter')).join('\n');
  assert.doesNotMatch(noGlass, /blur\(/);
});

test('solution cards carry photo thumbs, never upscaled', () => {
  const thumbs = [...welcome.matchAll(/ld-cap-photo"[^>]*><img src="([^"]+)" alt="([^"]*)"/g)];
  assert.equal(thumbs.length, 6);
  assert.ok(!welcome.includes('ld-cap-icon') && !css.includes('.ld-cap-icon'), 'svg icons retired');
  assert.match(css, /\.ld-cap-photo img \{[^}]*width: 56px[^}]*border-radius: 50%/s);
  for (const [, src] of thumbs) assert.deepEqual(nativeSize(src), [160, 160]);
});

test('refined welcome copy is exact', () => {
  for (const s of [
    'KENYA AGRICULTURAL PLATFORM', '<h1>Everything farming needs, in one place.</h1>',
    'Manage your farm, get daily crop and weather guidance, reach buyers, and book agricultural services on VAYUMA TRIX.',
    '>Get Started</a>', '>Explore</a>', '<h2>Built for how agriculture really works.</h2>',
    'brings farmers, buyers, service providers, and institutions together under one roof',
    'Role-based workspaces', 'Works like an app', 'Everyday farm tools', 'Quick start, built to grow',
    'English &amp; Kiswahili friendly', '<h2>Tools on VAYUMA TRIX</h2>', 'Start with the tools ready for you today.',
    'Claim your account', 'Browse market', 'Budget planner', 'Ask VAYUMA TRIX AI after sign-in',
    '<h2>Everyone in the value chain</h2>', 'Four groups connected on one platform',
    'Growers and cooperatives', 'Buyers, retailers, traders, and consumers',
    'Suppliers of inputs, transport, storage, processing, and field services',
    'Extension and vet officers, researchers, financiers, insurers, and partners',
    '<h2>Set up in minutes</h2>', 'Pick your role', 'Fill in your details', 'Open your workspace', 'Start using VAYUMA TRIX',
    '<h2>Ready to get started?</h2>', 'Start free in minutes—set up your farm or business once',
    '>Login</a>', 'Connecting Kenya’s farms, markets, and agricultural services.',
    'href="subscription.php">Subscription</a>',
  ]) assert.ok(welcome.includes(s), s.slice(0, 60));
});

test('mobile and standalone PWA rules are present', () => {
  assert.match(css, /\.ld-body \{[^}]*overflow-x: hidden; overflow-x: clip/s);
  assert.ok(css.includes('env(safe-area-inset-left, 0px)') && css.includes('env(safe-area-inset-right, 0px)') && css.includes('env(safe-area-inset-bottom, 0px)'));
  assert.match(css, /\.ld-btn--sm \{[^}]*min-height: 44px/s);
  assert.match(css, /\.ld-mobile-menu a \{[^}]*min-height: 44px/s);
  assert.ok(css.includes('@media (display-mode: standalone)'));
});

test('landing stays honest, branded and Nairobi-anchored', () => {
  const alts = [...welcome.matchAll(/alt="([^"]*)"/g)].map(m => m[1]).join(' | ');
  assert.doesNotMatch(alts, /farmer|person|people|face|hand|worker|child|man |woman/i);
  assert.ok(welcome.includes("new DateTimeZone('Africa/Nairobi')"));
  assert.ok(welcome.includes('landing.css?v=6') /* 2026-12-12 T26: download band styles; 2026-12-19 P6: mobile header no-overflow */);
  assert.ok(welcome.includes('claim_account.php') && welcome.includes('login.php'));
  assert.equal((welcome.match(/class="ld-btn ld-btn--primary ld-btn--lg" href="login\.php">Get Started<\/a>/g) || []).length, 2);
});
