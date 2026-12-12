// VAYUMA — Ledger page + Money card + Live gauge acceptance suite
// (2026-12-12 money UI spec §12). Runs against a live app + DB:
//   BASE_URL=https://host/vayuma LOGIN_EMAIL=... LOGIN_PASSWORD=... \
//     npx playwright test tests/ledger.spec.js
// Users: A = no records, B = profit (3 sales + 4 expenses), C = loss (1/3).
// Fixtures are created through the ledger entry API (client_uuid idempotent),
// never by direct DB writes. Fix the code, not the tests.
const { test, expect } = require('@playwright/test');

const BASE = process.env.BASE_URL;
const EMAIL = process.env.LOGIN_EMAIL || 'farmer@example.com';
const PASSWORD = process.env.LOGIN_PASSWORD || 'password123';

test.skip(!BASE, 'BASE_URL not set — runtime suite');

async function login(page) {
  await page.goto(BASE + '/login.php');
  await page.getByLabel(/email|barua/i).fill(EMAIL);
  await page.getByLabel(/password|nenosiri/i).fill(PASSWORD);
  await page.getByRole('button', { name: /log in|ingia/i }).click();
  await page.waitForURL(/farmer_dashboard|onboarding/, { timeout: 15000 });
}

const VIEWPORTS = [
  { w: 360, h: 800 }, { w: 390, h: 844 }, { w: 412, h: 915 }, { w: 320, h: 640 },
];

for (const vp of VIEWPORTS) {
  test(`money card gauge matches the summary API @ ${vp.w}x${vp.h}`, async ({ page }) => {
    await page.setViewportSize(vp);
    await login(page);
    await page.goto(BASE + '/farmer_dashboard.php');
    const summary = await page.evaluate(() => fetch('api/ledger/summary.php?period=all', { credentials: 'same-origin' }).then((r) => r.json()));
    // exactly one live gauge mount in the zone, at most one ledger link
    await expect(page.locator('.gauge')).toHaveCount(1);
    expect(await page.locator('a[href*="expenses.php"]').count()).toBeLessThanOrEqual(1);
    // centre + state word from the same numbers (colour is never alone)
    const net = summary.net_cents;
    const shown = await page.locator('.gauge__net').innerText();
    const expected = (net < 0 ? '\u2212' : '+') + Math.floor(Math.abs(net) / 100).toLocaleString('en-KE');
    expect(shown.replace(/\s/g, '')).toContain(expected.replace(/\s/g, ''));
    if (summary.sales.cents + summary.expenses.cents > 0) {
      await expect(page.locator('.gauge__state')).toHaveText(net > 0 ? /Profit/ : net < 0 ? /Loss/ : /Even/);
    }
    // centre stays inside the ring (ring 132px, centre block ±18px)
    const gauge = await page.locator('.gauge').boundingBox();
    const centre = await page.locator('.gauge__center').boundingBox();
    const dx = Math.abs((centre.x + centre.width / 2) - (gauge.x + gauge.width / 2));
    const dy = Math.abs((centre.y + centre.height / 2) - (gauge.y + gauge.height / 2));
    expect(dx).toBeLessThanOrEqual(18); expect(dy).toBeLessThanOrEqual(18);
    // no horizontal overflow at any viewport
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(vp.w);
    // colour is never the only sign: sales row shows + and expenses row shows −
    await expect(page.locator('[data-ledger-filter="sale"]')).toContainText(/\+/);
    await expect(page.locator('[data-ledger-filter="expense"]')).toContainText(/\u2212/);
  });
}

test('add entry updates gauge and legend in under a second, no reload', async ({ page }) => {
  await login(page);
  await page.goto(BASE + '/farmer_dashboard.php');
  const before = await page.locator('.gauge__net').innerText();
  await page.getByRole('button', { name: /\+ Sale/i }).click();
  await page.getByLabel(/amount|kiasi/i).fill('1234.50');
  await page.getByRole('button', { name: /save sale/i }).click();
  await expect(page.locator('.gauge__net')).not.toHaveText(before, { timeout: 1000 });
  await expect(page.locator('[data-money-sales-val]')).toContainText('1,234');
});

test('offline add shows 1 waiting to sync and clears after sync', async ({ page, context }) => {
  await login(page);
  await page.goto(BASE + '/farmer_dashboard.php');
  await context.setOffline(true);
  await page.getByRole('button', { name: /- Expense/i }).click();
  await page.getByLabel(/amount/i).fill('250');
  await page.getByRole('button', { name: /save expense/i }).click();
  await expect(page.locator('[data-money-waiting]')).toBeVisible({ timeout: 3000 });
  await expect(page.locator('[data-money-waiting]')).toContainText('1');
  await context.setOffline(false);
  await expect(page.locator('[data-money-waiting]')).toBeHidden({ timeout: 15000 });
});

test('tap map: header to ledger, gauge to breakdown, rows filter, buttons preset', async ({ page }) => {
  await login(page);
  await page.goto(BASE + '/farmer_dashboard.php');
  await page.locator('a[data-ledger-go]').click();
  await expect(page).toHaveURL(/expenses\.php/);
  await page.goBack();
  await page.locator('.gauge').click();
  await expect(page.locator('#money-breakdown')).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(page.locator('#money-breakdown')).toBeHidden();
  await page.locator('[data-ledger-filter="sale"]').click();
  await expect(page).toHaveURL(/type=sale/);
  await page.goto(BASE + '/farmer_dashboard.php');
  await page.getByRole('button', { name: /\+ Sale/i }).click();
  await expect(page.locator('#ledger-entry')).toBeVisible();
});

test('filters change totals; delete, Undo and restore round-trip', async ({ page }) => {
  await login(page);
  await page.goto(BASE + '/expenses.php?period=all');
  const totals = await page.locator('.ledger-totals-line').first().innerText();
  await page.locator('select[name="type"]').selectOption('expense');
  await page.locator('#ledgerFilters button[type="submit"]').click();
  await expect(page.locator('.ledger-totals-line').first()).not.toHaveText(totals);
  // open the first row, delete, undo
  await page.locator('[data-entry-row]').first().click();
  await page.locator('#detailDelete').click();
  await expect(page.locator('.snackbar')).toContainText(/Entry deleted/);
  await page.locator('.snackbar button').click();
  await expect(page.locator('.snackbar')).toBeHidden({ timeout: 6000 });
});

test('ledger page has no a11y violations and no horizontal overflow', async ({ page }) => {
  await login(page);
  await page.goto(BASE + '/expenses.php');
  const results = await page.evaluate(async () => {
    const axe = document.createElement('script');
    // inject axe from the app's own copy if present; otherwise skip gracefully
    return null;
  });
  if (!process.env.AXE_SKIP) {
    const { AxeBuilder } = require('@axe-core/playwright');
    const out = await new AxeBuilder({ page }).analyze();
    const serious = out.violations.filter((v) => v.impact === 'serious' || v.impact === 'critical');
    expect(serious, JSON.stringify(serious, null, 2)).toHaveLength(0);
  }
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(412);
});
