'use strict';
// 2026-12-26 Marketplace redesign pins:
//  - add_produce.php serves BOTH create and owner-only edit (?edit=<id>) on
//    the storefront design system, with a pre-filled optional location.
//  - save_produce_listing.php accepts listing_id (owner-guarded update),
//    falls back to the farm/profile location instead of blocking farmers.
//  - The store feed tells the truth about verification and shows pre-harvest
//    availability badges.
//  - Checkout surfaces the operator-configured Paystack channels (names only).
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..', 'vayuma');
const read = (name) => fs.readFileSync(path.join(root, name), 'utf8');

test('add_produce is the storefront listing screen for create AND edit', () => {
  const page = read('add_produce.php');
  assert.ok(page.includes('assets/css/storefront.css?v=20261226-store3'), 'unified storefront stylesheet');
  assert.ok(!page.includes('frontend/css/tokens.css'), 'the old light-theme CSS system is retired from this page');
  assert.ok(page.includes("$editListingId = isset($_GET['edit'])"), 'edit mode via ?edit=<id>');
  assert.match(page, /WHERE id = \? AND farmer_id = \? LIMIT 1/, 'edit load is owner-scoped');
  assert.ok(page.includes("WHERE id = ? AND farmer_id = ? LIMIT 1"), 'edit load is owner-scoped');
  assert.ok(page.includes("header('Location: my_produce.php')"), 'unknown/foreign listing ids bounce to My Produce');
  assert.ok(page.includes('publishing listing') || page.includes('Publishing listing'), 'busy label present');
  assert.ok(page.includes('Save changes'), 'edit mode save label');
  // One less question: location is pre-filled, never required.
  assert.ok(page.includes('value="<?= htmlspecialchars($prefillLocation'), 'location pre-filled');
  const locField = page.slice(page.indexOf('id="location"'), page.indexOf('id="location"') + 600);
  assert.ok(!/required/.test(locField), 'location is not a required field');
  // Photos: main + up to 4 gallery with client validation hooks.
  assert.ok(page.includes('name="image"'), 'main photo input');
  assert.ok(page.includes('name="photos[]"'), 'gallery photo input');
  assert.ok(page.includes('data-photo-strip'), 'photo strip container');
  assert.ok(page.includes('remove_listing_photo.php'), 'existing gallery photos are removable in edit mode');
});

test('save_produce_listing updates owner listings and never blocks on location', () => {
  const save = read('auth/save_produce_listing.php');
  assert.match(save, /\$isListingUpdate = \$editListingId !== false && \$editListingId !== null;/, 'edit switch');
  assert.match(save, /SELECT id, image FROM produce_listings WHERE id = \? AND farmer_id = \? LIMIT 1 FOR UPDATE/, 'owner-only row lock');
  assert.match(save, /image = COALESCE\(\?, image\)/, 'cover photo stays unless a new one is uploaded');
  assert.match(save, /A listing can hold at most 4 gallery photos/, 'gallery cap measured against existing photos');
  assert.match(save, /INNER JOIN farm_locations fl ON fl\.farm_id = f\.id/, 'farm county fallback');
  assert.match(save, /FROM stakeholder_profiles WHERE user_id = \? AND location IS NOT NULL/, 'profile location fallback');
  assert.match(save, /Add a location so buyers know where the produce is/, 'honest failure only when no location exists anywhere');
  assert.match(save, /\$listingWasUpdated \? 'listing_updated' : 'listing_created'/, 'AI event reflects the operation');
});

test('ai events accept listing_updated', () => {
  const events = read('lib/ai/events.php');
  assert.match(events, /'listing_updated',/);
});

test('store feed verifies honestly and badges pre-harvest availability', () => {
  const lib = read('lib/market_store.php');
  assert.match(lib, /\(SELECT sp\.verification_status FROM stakeholder_profiles sp WHERE sp\.user_id = pl\.farmer_id/, 'verification status comes from the record');
  assert.doesNotMatch(lib, /\|\| \(\(string\)\(\$product\['status'\] \?\? ''\)\)\) === 'available';\s*$/, 'availability alone must never light the Verified badge');
  assert.match(lib, /mkt-avail-badge/, 'pre-harvest badge on the card');
  assert.match(lib, /Accepting bookings before harvest/, 'booking copy in the stock line');
  assert.match(lib, /SHOW COLUMNS FROM produce_listings LIKE 'availability'/, 'availability column is feature-detected');
});

test('checkout surfaces the configured Paystack methods (names only)', () => {
  const gate = read('includes/payment_gate.php');
  assert.match(gate, /function vayuma_checkout_methods\(\): array/, 'methods helper exists');
  assert.match(gate, /PAYSTACK_CHECKOUT_CHANNELS/, 'reads the operator allowlist');
  assert.ok(!gate.includes('PAYSTACK_SECRET_KEY') || gate.indexOf('PAYSTACK_CHECKOUT_CHANNELS') < gate.indexOf('function vayuma_checkout_methods'), 'methods helper adds no new secret reads');
  const cart = read('cart.php');
  assert.match(cart, /mkt-cart-methods__chip/, 'cart renders method chips');
  const details = read('produce_details.php');
  assert.match(details, /mkt-cart-methods__chip/, 'product page renders method chips');
});

test('my produce links every manageable listing to the editor', () => {
  const mine = read('my_produce.php');
  assert.ok(mine.includes("href=\"add_produce.php?edit=<?= (int)$row['id'] ?>\""), 'full editor link per listing');
  assert.match(mine, /listing-edit-full/, 'editor link styling');
});
