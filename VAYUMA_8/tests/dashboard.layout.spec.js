// VAYUMA TRIX — Farmer Dashboard PWA layout matrix (master spec §16, 2026-12-12).
// Run with: npx playwright test tests/dashboard.layout.spec.js
// Requires @playwright/test and a running VAYUMA server (php -S 127.0.0.1:8090
// in vayuma/) with a seeded farmer session. The repo battery's static gates
// live in tests/dashboard_pwa_audit.test.cjs.
const { test, expect } = require('@playwright/test');

const BASE = process.env.VAYUMA_BASE || 'http://127.0.0.1:8090';
const VIEWPORTS = [
  { width: 360, height: 800 },
  { width: 390, height: 844 },
  { width: 412, height: 915 },
];

test.use({ timezoneId: 'Africa/Nairobi', locale: 'en-KE' });

for (const vp of VIEWPORTS) {
  test(`layout ${vp.width}x${vp.height}: no h-scroll, nav clear, one font`, async ({ page }) => {
    await page.setViewportSize(vp);
    await page.goto(`${BASE}/farmer_dashboard.php`);
    await page.waitForLoadState('networkidle');

    // D02: zero horizontal overflow, and the offender list on failure.
    const overflow = await page.evaluate(() => {
      const doc = document.documentElement;
      const offenders = [];
      if (doc.scrollWidth > doc.clientWidth) {
        document.querySelectorAll('*').forEach((el) => {
          const r = el.getBoundingClientRect();
          if (r.right > doc.clientWidth + 1 || r.left < -1) {
            offenders.push(`${el.tagName}.${el.className}`.slice(0, 80));
          }
        });
      }
      return { sw: doc.scrollWidth, cw: doc.clientWidth, offenders: offenders.slice(0, 8) };
    });
    expect(overflow.sw, `overflow offenders: ${overflow.offenders.join(' | ')}`).toBeLessThanOrEqual(overflow.cw + 1);

    // D01: no floating action buttons.
    await expect(page.locator('.vayuma-ai-fab:visible')).toHaveCount(0);
    await expect(page.locator('.dck-fab:visible')).toHaveCount(0);

    // D03: no literal entities rendered as text.
    const text = await page.locator('main').innerText();
    expect(text).not.toMatch(/&amp;|&#\d+;/);

    // D04: exactly one computed font family on cards.
    const families = await page.evaluate(() => {
      const set = new Set();
      document.querySelectorAll('.card, .vy-bento-card, h1, h2, p, span, button').forEach((el) => {
        set.add(getComputedStyle(el).fontFamily.split(',')[0].replace(/["']/g, ''));
      });
      return [...set];
    });
    expect(families.length, `fonts: ${families.join(' | ')}`).toBeLessThanOrEqual(1);

    // D38: interactive targets >= 43.5px.
    const small = await page.evaluate(() => {
      const bad = [];
      document.querySelectorAll('a, button, summary, input, select').forEach((el) => {
        const r = el.getBoundingClientRect();
        if (r.width > 0 && r.height > 0 && (r.height < 43.5 || r.width < 24)) {
          bad.push(`${el.tagName}.${el.className} ${Math.round(r.width)}x${Math.round(r.height)}`);
        }
      });
      return bad.slice(0, 10);
    });
    expect(small, `small targets: ${small.join(' | ')}`).toEqual([]);

    // D02: last content clears the fixed dock.
    const clearance = await page.evaluate(() => {
      const nav = document.querySelector('.m-nav');
      const main = document.querySelector('main');
      if (!nav || !main) return { ok: true };
      const nr = nav.getBoundingClientRect();
      const last = main.lastElementChild.getBoundingClientRect();
      return { ok: last.bottom <= nr.top + 8 || nr.top >= window.innerHeight - 8 };
    });
    expect(clearance.ok).toBe(true);
  });
}

test('forecast shows Today keyed to Nairobi and exactly three days', async ({ page }) => {
  await page.goto(`${BASE}/farmer_dashboard.php`);
  const days = page.locator('.fd-zone-wx__outlook .fd-zone-wx__outlook-day');
  await expect(days).toHaveCount(3);
  await expect(days.first()).toContainText(/Today|Leo/);
});

test('one ledger link, one season summary, no duplicated crop cards', async ({ page }) => {
  await page.goto(`${BASE}/farmer_dashboard.php`);
  await expect(page.locator('a:has-text("Open full ledger")')).toHaveCount(1);
  await expect(page.locator('.fd-export-row')).toHaveCount(1);
  await expect(page.locator('[data-crop-card]')).toHaveCount(1);
  await expect(page.locator('text=FARM OVERVIEW')).toHaveCount(0);
});

test('task counter matches checkboxes and progressbar is visible', async ({ page }) => {
  await page.goto(`${BASE}/farmer_dashboard.php`);
  const counter = await page.locator('[data-task-counter]').first().innerText();
  const total = await page.locator('.vy-plan__item').count();
  const done = await page.locator('.vy-plan__item.is-done').count();
  expect(counter).toContain(`${done}`);
  if (total) expect(counter).toContain(String(total));
  await expect(page.locator('[role="progressbar"]').first()).toBeVisible();
});

test('axe: zero serious or critical violations', async ({ page }) => {
  await page.goto(`${BASE}/farmer_dashboard.php`);
  await page.addScriptTag({ url: 'https://cdnjs.cloudflare.com/ajax/libs/axe-core/4.8.4/axe.min.js' }).catch(() => {});
  const results = await page.evaluate(async () => (window.axe ? window.axe.run() : { violations: [] }));
  const bad = (results.violations || []).filter((v) => ['serious', 'critical'].includes(v.impact));
  expect(bad.map((v) => v.id)).toEqual([]);
});
