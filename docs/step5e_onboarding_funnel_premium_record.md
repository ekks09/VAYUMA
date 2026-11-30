# VAYUMA — Onboarding Funnel (Safaricom-style) & Premium Theme

Branch `arena/63f476a7-vayuma`. The complete first-run funnel now runs: **loading screens → sliding intro tiles (Next, Next, Getting Started) → signup/login choice ("Start for free") → "Are you a farmer?" category screen → personal details → Billing/Subscription (one-time free claim, registered to the account) → respective dashboards.** No schema changes. CSS/assets changed → SW bumped **v28**.

## The funnel, step by step (all wired)

1. **Loading screens** — the branded splash (`pwa-splash.css`, honest: driven by real page state, no fake progress) refreshed with a premium brand gradient (`#F4F8F5 → #E5F5E9 → #DCE8DD`); busted `?v=3`.
2. **Sliding intro tiles** (`pwa_welcome.php`, PWA first-launch; `start.php` routes standalone un-onboarded visitors there): 4 Safaricom-style image+copy tiles — Agriculture connected / Know your farm (records & calendar) / Sell more, buy better (marketplace, private contacts) / **gold "1 MONTH FREE · NEW MEMBERS" pill + "Start free. Get full access."** Controls: Back, dots, Next → Next → **Getting Started**. Returning visitors skip straight to the choice screen. All 8 slide images remain SW-precached for offline first launch.
3. **Signup/Login choice** — NEW `join.php`: premium hero (deep brand-green gradient + gold tag), two cards — "I am new here → **Start for free**" (`register.php`) and "I already have an account → Log in" (`login.php`) — with honest fine print (one trial per account; free/negotiated categories don't use trials). The web landing (`welcome.php`) "Getting Started" buttons also route here.
4. **"Are you a farmer?"** — `role.php` hero copy for new members; farmer primary card, other categories in the secondary section (SVG icons, no emoji).
5. **Personal details** — guided farm setup then `profile_setup.php` (National ID optional, encryption-gap safe from the previous step).
6. **Billing/Subscription with the one-time free offer** — `auth/save_farmer.php` now redirects to `subscription.php` (not the dashboard) with the notice "Claim your one-time free access… registered to your account". The gold **Claim your 30-day free access** CTA enforces one-time-per-account in SQL (`has_used_trial=0` conditional update — browser state cannot influence it). Signup itself hands off through `login.php?created=1` with a friendly notice (password must be verified before any profile/billing step — no auto-auth bypass).
7. **Respective dashboards** — after claiming, the hero shows **"Get started — go to your … dashboard →"** (gold); dashboards inherit the refreshed UI from the token layer (distinct darker-green links, gold accent CTAs, neutral tertiary buttons).

## Premium theme (brand palette only — no new hues invented)

New tokens on the live token layer (`frontend/css/tokens.css`, cache-busted `?v=20261130-premium` across 77 pages):
- `--va-premium-gradient`: `linear-gradient(135deg, #063B24 0%, #066A36 52%, #087D42 100%)` — deep brand-green for hero surfaces.
- `--va-shadow-premium`: `0 18px 48px rgba(6,59,36,.22)` — elevated cards.
Applied to: `join.php` hero, subscription trial hero (plus gold tag + gold claim/getting-started CTAs from the previous step), intro desktop frame shadow and media gradient overlay. Combined with the existing balance layer (link ≠ button colour, gold reserved for commercial moments, neutral tertiary), the platform reads premium while staying 100% on the approved palette.

## Verification (real PHP 8.2.35 runtime)

- **83/83 changed PHP files compile clean, 0 parse errors** (82 clean-execute; 1 expected runtime stop: the suite).
- **Suite Parts A–O: 209 passed, 0 failed, exit 0.** New Part O (28 checks): 4 image tiles, Next/Back/dots/Getting-Started wiring, intro CTA → join, gold pill + honest offer copy, skip → choice screen, no emoji; join.php CTAs + honest fine print + premium gradient; start.php routing; welcome.php → join; "Start for free" CTA; signup hand-off notice; personal-details → subscription redirect with account-registered wording; SQL-level one-time claim; "Are you a farmer?" copy; premium tokens; splash refresh + bust; SW v28 (v27/26/25 asserted absent) + slide images precached.
- `node --check sw.js` valid.
- **Blocked (environment, unchanged):** live MySQL funnel run (register → login → farm setup → subscription → claim → dashboard against a real DB) and browser/installed-PWA visual checks — no MySQL server or browser in this sandbox.

## Deferred

- Per-slide imagery is reused from the approved Steps 1–3 brand set (landscapes/crops, no identifiable people); bespoke premium imagery would need a design pass.
- Deeper per-dashboard premium restyling beyond token inheritance remains open (dashboards are consistent; a dedicated dashboard-visual pass can follow).
