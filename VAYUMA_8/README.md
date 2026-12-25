# VAYUMA

VAYUMA is a PHP and MySQL agribusiness platform that connects farmers, buyers, cooperatives, agricultural service providers, and other stakeholders. It brings together produce listings and orders, stakeholder profiles, subscriptions, payment workflows, and agricultural advice.

## Features

- Role-based registration, stakeholder profiles, and dashboards
- Produce marketplace, orders, and delivery workflows
- Paystack checkout and subscriptions (opt-in, mode-matched; direct M-Pesa and bank-transfer routes retired)
- Subscription management and administration
- Climate, crop, disease, and farming-advice tools
- SMS and USSD integrations

## Technology

- PHP
- MySQL
- HTML, CSS, and JavaScript
- Optional integrations: Safaricom Daraja, Paystack, and Africa's Talking

## Run locally

The application source is in the [`vayuma/`](./vayuma/) directory.

1. Install a local PHP/MySQL stack such as XAMPP.
2. Copy the `vayuma` directory into XAMPP's `htdocs` directory.
3. Start Apache and MySQL.
4. Import [`vayuma/database/fresh_start.sql`](./vayuma/database/fresh_start.sql) using phpMyAdmin. It creates a local starter database; it does not restore production data.
5. Configure the database connection in `vayuma/config/db.php` for your local environment.
6. Apply any additional database migrations required by the features you want to test. See [`VAYUMA_MASTER_INSTALL.md`](./vayuma/VAYUMA_MASTER_INSTALL.md) and the integration guides below.
7. Open `http://localhost/vayuma/` in your browser.

The integration guides below document the current setup and remaining rollout checks. Payment processing is opt-in: it starts only when `PAYMENTS_ENABLED=1` and the complete mode-matched Paystack configuration is present (live keys only with `APP_ENV=production` + `PAYSTACK_ENV=live`; test keys elsewhere), and `PAYMENTS_ENABLED=0` is the emergency stop. Messaging integrations require separate configuration and security review:

- [M-Pesa setup](./vayuma/MPESA_SETUP.md)
- [Paystack setup](./vayuma/PAYSTACK_SETUP.md)
- [SMS and USSD setup](./vayuma/SMS_USSD_SETUP.md)

## Builds and welcome screens

The application ships as two builds of the same PHP codebase, classified at runtime by `vayuma/includes/build_context.php` (server) and `vayuma/assets/js/vayuma-build.js` (client, sets `data-vayuma-build` on `<html>`):

| Build | Entry | Welcome screen workflow | Then |
| --- | --- | --- | --- |
| **Web** (browser) | `welcome.php` | Public landing page (`welcome.php`) with the install-app entry | `join.php` → claim your account or sign in |
| **PWA** (installed app, standalone display mode) | `start.php` | Sliding-tiles welcome workflow (`pwa_welcome.php`): welcome → claim your account (National ID + phone) → register your sign-in (email + password, email OTP) → activate the 61-day free plan | `join.php` → claim or sign in → Subscriptions & Billing |

`start.php` routes each launch to its build's screens: first launch of the app shows the tiles; later launches open the choice screen. Build-aware links use `data-build-web-href` / `data-build-pwa-href` so shared screens (like `join.php`) return to the correct welcome screen for the build the visitor is in.

## Logging overhaul + TRIX for everyone + TiDB sync

The dock's **+Log** sheet and its six drawers (activity, expense/sale, produce,
scouting, livestock, objectives) are rebuilt for farmers: each drawer has a
colour-coded icon badge, **tap-to-fill suggestion chips and datalists** (one
tap instead of typing — common Kenyan farm tasks, inputs and actions),
quick numeric chips for milk/egg records, and an **accountability receipt**
confirming every entry is saved with the farmer's name and chosen date. Save
buttons are sticky inside the drawer and the drawer layers above the bottom
navigation — nothing is hidden behind the dock anymore (full log pages also
keep content clear of the dock).

VAYUMA TRIX AI explicitly welcomes **general questions** (farming, business,
school, health basics, anything) in both English and Kiswahili, with an
"Ask me anything" quick chip — the system prompt already supported this and
now the interface says so too.

**TiDB sync**: `database/TIDB_SYNC_2026-12-10.sql` is a single copy-paste
script (run once, safe to re-run) covering every schema change since the
claim-accounts rework — OTP, 61-day trial, staff ward locations + audit
events, smart calendar + reminders, notification columns, soil test records
and the KALRO knowledge seeds — with verification queries at the end.
`database/TIDB_SYNC_2026-12-10_admin_units_seed.sql` is the companion
county/sub-county/ward catalogue for empty installations.

## Soil intelligence, hourly-first weather & KALRO knowledge (VAYUMA TRIX)

The weather widget is now **hourly-first**: from the main temperature and
condition you immediately get "Today, hour by hour" — an animated hourly strip
(temperature in °C, condition scene, rain chance) — and clicking the
temperature or the **Full week** control reveals the complete 7-day forecast
right inside the widget (progressive enhancement: without JavaScript the whole
page simply shows everything).

**Soil intelligence** interprets live soil temperature/moisture and the
farmer's own `soil_test_records` lab reports into plain actions (dry-soil
planting hold, cold-soil delay, waterlogged no-tillage, acidic-pH lime advice),
and a **Practice of the day** card rotates through curated, KALRO-aligned
day-to-day guidance — scouting routines, weed timing, spray discipline,
irrigation scheduling, postharvest hygiene, dairy/poultry routine and
climate-smart sets that apply to all Kenyan cultivations.

The knowledge arrives as a reviewed seed migration
(`database/migrations/2026_12_kalro_soil_practices.sql`) into
`agro_knowledge_records` with full provenance (source institution, document,
URL, verification status) per `docs/ai_knowledge_ingestion_governance.md` —
KALRO = Kenya Agricultural and Livestock Research Organization. Retrieval is
shared: the Intelligence screen (new Soil / Daily practice / Livestock topic
filters), the daily plan, and now **VAYUMA TRIX AI chat itself**, which
grounds every answer in these curated extracts and cites them as [K1], [K2]…

## Weather avatar + live condition scenes

- The **dashboard weather avatar now shows the current condition** as the live
  animated scene (it previously displayed a generic weather icon regardless of
  the forecast). Falls back to the generic icon only when no weather data is
  available. `components-weather.css` (scene keyframes) now loads on the
  dashboard.
- **Every condition is animated** in `includes/weather_anim.php`: sun with
  rotating ray spokes, pulsing core and breathing halo; rain and showers with
  visibly falling drops, staggered timing and ground splashes; drizzle; snow
  flurries (WMO 71–77, 85–86 — highland frost days); overcast clouds that
  drift; fog bands that slide; thunder with lightning flash + bolt flicker;
  wind streaks; night moon + twinkling stars. Reduced-motion users get the
  static scenes.
- `tests/weather_avatar_anim.test.cjs` pins the avatar wiring and the motion
  set (4 tests).

## Log-page & auth-screen rescue (field bugfix pass)

Fixes for the field-reported defects on the log screens and the auth screens:

- **Dock layering**: the bottom dock (and FABs) hide while a quick-log drawer is
  open, so the sticky save button is never trapped under the nav and the dock
  can't steal taps; the More/Log bottom sheet gets a guaranteed overlay
  (`log-sheets.css`).
- **Activity chips first**: the log forms lead with a labeled chip group
  ("Activity type *" / "Common items *" / "Quick actions *"), tap-to-fill with a
  visible selected state (`is-picked` + `aria-pressed`), above the fields they
  fill — no longer buried under the optional note field.
- **Icons never render empty**: drawer badges ship inline-SVG fallbacks inside
  their `data-lucide` elements (calendar-days, wallet, package, search, egg,
  target, clipboard-list, shield-check); the AI chat "Ask me anything" chip gets
  its missing `sparkles` path.
- **Receipts readable outdoors**: darker text + defined border; drawer forms use
  one even grid gap so padding no longer pushes the save button off-screen.
- **AI chatbot scrolling** is stream-local again (no page-jumping
  `scrollIntoView` behind the drawer).
- **Sign-in page**: the claim card stacks vertically with a full-width CTA (no
  more squeezed 1-word wraps), the header can never be clipped (safe flex
  centering + `100dvh` + safe-area padding), uniform input borders/focus, white
  text on the primary button.
- **Claim page**: "Verify my details" is full-width, the warning text breathes,
  "Back to sign in" is an unboxed high-contrast link, browser autofill stays
  readable in dark mode (forced dark inset + white text fill), and no light gap
  below the card.

`tests/log_page_rescue.test.cjs` pins all of it (7 tests).

## Welcome tour trailer + sign-in modernization

- `vayuma/assets/media/welcome/welcome_trailer.mp4` (≈1:52, ~2 MB) — the narrated
  onboarding trailer assembled from the `docs/welcome_video_tutorial.md` storyboard:
  brand open, install options, the four welcome tiles, getting started, 61 free days,
  the connected dashboard, end card. English narration (`narration_s1..s7.mp3`).
- **welcome.php** gets a `#tour` section ("Watch the 2-minute tour") for first-time
  visitors; **help_support.php** keeps the same video in "Getting started" plus an
  "Explore VAYUMA" quick-link list (weather, calendar, community, marketplace,
  AI advisor, budget planner). Streamed, never precached; web + PWA identical.
- **login.php** opens scroll-focused on the sign-in card (`autofocus` + `scrollIntoView`)
  so the inputs and the "Claim your account" card are what a first-time visitor sees.
  The claim block is now a proper gold-accented destination card with a full-size CTA
  button (`assets/css/signin.css`), replacing the bare-link look. The pinned claim
  anchor attributes are unchanged.
- `tests/platform_routes.test.cjs` verifies every literal `.php` route in the app
  resolves to a real file (root-absolute `/…` URLs resolve at `vayuma/`); journey
  endpoints are spot-checked.
- `tests/welcome_tour_signin.test.cjs` pins the artifacts, both embeds, the help
  links, and the sign-in focus + claim CTA contract (5 tests).

## Signup journey & PWA refinement

The claim-to-dashboard journey (claim_account → register → verify_otp →
complete) now renders one shared bilingual stepper (`includes/flow_steps.php`)
built on the Phase-1 `vy-stepper` component, plus an Install app chip
(`data-pwa-install`) on every step — the same install contract as the welcome
screens, so browsers get the guidance dialog and eligible devices get the
native prompt; nothing is gated behind the installed app. `assets/css/flow.css`
unifies the onboard / login / register / complete page languages additively.
PWA metadata gained `categories`/`lang`/`dir` and a Community shortcut; the
service worker precaches `flow.css` (cache string stays `vayuma-public-v50` —
pinned by the audit suites). Welcome screens keep their download/install
options (pinned by tests/flow_journey.test.cjs).

## Community social feed (Reddit-style)

The Community page is a feed-first social surface: the post composer (text + up to
3 images, no video) sits at the top, followed by the feed with Reddit-style
up/down vote rails, Hot/New/Top sorting, and role flairs for all 19 member
categories. Circles/groups are optional and live in a collapsed Groups section
and the sidebar — nothing about circles blocks the first entry. Voting works
without JavaScript (plain POST forms) and upgrades to optimistic fetch via
`assets/js/community-votes.js` against `api/community/vote.php` (CSRF-gated).
Votes persist in `community_post_votes` — copy the DDL from the chat session or
the appended section of `database/TIDB_SYNC_2026-12-10.sql` before voting.

## Animated weather widgets + Weather↔Calendar linkage

Weather is presented as animated graphical scenes — sun with rotating rays and
pulsing glow, drifting clouds for overcast skies, falling rain, lightning
flashes for thunderstorms, drifting mist for fog, wind streaks on windy days,
and moon-and-star night variants — with the temperature always shown in
degrees Celsius (the metric farmers plan around). The scenes are pure SVG +
CSS keyframes (`includes/weather_anim.php`, `assets/css/components-weather.css`),
respect `prefers-reduced-motion`, and render in the weather hero, the hourly
strip, the 7-day rows, and the Smart Calendar weather panel.

Weather and the Smart Calendar are fully linked:

* every 7-day forecast row has **Add to calendar** — it opens the Smart
  Calendar's task modal with the date, a forecast-aware task suggestion
  (water management when rain is likely, irrigation on hot days, scouting
  otherwise) and a default reminder already filled in;
* the weather hero links **Plan with Smart Calendar** and quick-adds today;
* the calendar's weather panel shows the animated current conditions plus a
  7-day chip strip, each chip one click from adding a task on that day;
* one-click task templates (Spray / Irrigate / Fertilize / Scout / Harvest)
  speed up adding events, with or without JavaScript.

Reminders are delivered in-platform and on the Notifications screen:
`vayuma_calendar_reminders_sweep()` processes due `farm_event_reminders`
rows into `farm_notifications` (`agenda_reminder`, deep-linked to the
calendar) from the AI notifications feed, the Notifications screen itself,
and the `farm_calendar_tick` cron — so delivery never depends on the CLI
reminder script alone (`scripts/process_reminders.php` remains the
multi-channel processor).

The intelligence engine connection: `vayuma_weather_event_conflicts_push()`
compares upcoming calendar events against the forecast and raises
`weather_warning` alerts — spray wind conflicts (≥ 20 km/h), spray wash-off
risk, fertiliser leaching risk, harvest rain risk, and skip-irrigation
advice — deduplicated per event and day, flowing through the same
notification centre and AI feed.

## Staff Access onboarding

`onboarding.php` is the staff workspace (behind the staff passphrase): add people, then manage **every** saved record — the list shows totals ("Showing X–Y of Z"), tab counts, and filters by staff member, county and claim state, so a record is never hidden by an unexplained filter. Each record carries a stable **colour marker for the staff member who captured it**, a full **Preview & edit** screen (`onboarding/record_edit.php`) where every captured detail can be corrected, and an **accountability trail** (`onboarding_record_events`) of who changed what.

Onboarding captures the structured Kenyan location — **county → sub-county → ward** (all 47 counties, 290 constituencies and 1,450 IEBC wards) — plus optional GPS. Ward centroids power **ward-accurate Open-Meteo weather** on farmer dashboards: conditions come from the WMO weather codes Open-Meteo returns (not from tropical rain probabilities, which used to make almost every day read "Rain"), and seasonal-norms fallback days vary realistically instead of repeating one rainy card. Apply `database/migrations/2026_12_staff_locations_weather.sql` (migration step 39) to enable the ward columns and the audit trail.

## Install as a Progressive Web App

VAYUMA remains a PHP/MySQL website. When served over HTTPS (or localhost for development), open `welcome.php` in a supported browser and use **Install app** / **Add to Home screen** from the browser menu. On iPhone or iPad, use Safari’s Share menu and choose **Add to Home Screen**. Browser install prompts and availability vary by device. The manifest uses relative paths, so the app can also be hosted in a subdirectory; ensure Apache serves `.webmanifest` as `application/manifest+json` and serves `sw.js` without long-lived caching.

An initial online visit is required. The service worker provides a simple offline message and can reuse an explicit set of public static assets. Account pages, API responses, payment data, uploads and POST requests are never stored for offline use or queued; signing in, viewing live data and making changes or payments require a connection. Offline mode is not a substitute for server backups or payment reconciliation.

## Staging deployment planning

The Render Blueprint is for staging only. Use an isolated TiDB database and private environment credentials; verify TLS, schema compatibility, backups and restore before use. The SQL files in `staging/sql/` require review and must not be applied blindly. `/health.php` reports liveness only; `/health.php?check=db` performs an on-demand connection and query check, returning only a generic status. Keep Render's health-check path at `/health.php`: the database check is not a schema, authorization or transaction test, and a public probe can generate database traffic.

For temporary debugging only, set `DB_DIAGNOSTICS=1` with `APP_ENV=staging` and trigger the database readiness check. On failure, private server logs report whether DB variables are set, whether the selected CA is readable, and the mysqli error code, SQLSTATE and message when the driver provides them. Configured connection values are redacted, but driver messages may still contain sensitive information: restrict log access and inspect before sharing. No details are returned to the browser. Remove `DB_DIAGNOSTICS` after debugging; this option is ignored outside staging. `DB_SSL_CA` is optional and defaults to the container's system CA bundle; a custom value must be a readable runtime file.

Payment initiation is gated in code (`includes/payment_gate.php`): new checkout requires `PAYMENTS_ENABLED=1` plus complete, mode-matched configuration (live secret/public keys only under `APP_ENV=production` + `PAYSTACK_ENV=live`, test keys in every other environment, KES, confirmed capabilities, valid channels, HTTPS callback/webhook URLs, valid marketplace fee). Anything missing or mismatched fails closed with 503; setting `PAYMENTS_ENABLED=0` stops new initialization while leaving verification/webhook reconciliation available. Keep real credentials only in the deployment environment — never in this repository or the staging Blueprint's test-mode service. See `PAYSTACK_SETUP.md` and `PAYSTACK_PRODUCTION_READINESS.md` for the activation checklist.

Avatar uploads remain disabled unless durable storage is explicitly configured and verified. An opt-in TiDB backend for compressed profile thumbnails is prepared: review and manually apply `staging/sql/09_avatar_storage_REVIEW.sql`, then set `VAYUMA_AVATAR_STORAGE=tidb`. Uploads are limited to 1 MB before processing and stored as cropped JPEGs of at most 80 KiB; access is restricted to the signed-in owner. This backend does not migrate existing filesystem photos. Check TiDB capacity, quotas, backups, and restore before use. It has not been tested against hosted TiDB. Local Render files and default sessions are ephemeral; durable sessions and durable storage for produce images are not implemented. Before enabling profile edits or uploads, audit existing identities, review the manual schema migrations and verify storage, permissions and restart recovery. The MariaDB identity reference in `staging/sql/05_identity_unique_MANUAL.sql` is not TiDB-compatible and must not be applied to TiDB; a TiDB-specific migration and integration test are still required. Test real TiDB login and all roles, Android/iOS installation and narrow-screen layouts before deployment.

## Protect private data

Do not commit API keys, passwords, `.env` files, local config overrides, uploaded user files, or backups. The `.gitignore` excludes common local files, but it does not remove files that are already tracked or erase them from Git history. Check the Git history and current changes before publishing this project.

## License

No license is currently specified. Choose and add a license before presenting the project as open source.
