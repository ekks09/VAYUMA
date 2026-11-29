# VAYUMA — Build Step 5 Implementation Record

PWA premium mobile-first UI/UX redesign: production-quality mobile experience on the
existing PHP/HTML/CSS/JS architecture — no frameworks, no backend rebuild, no fake data.

## Design system

- `frontend/css/mobile-app.css` — mobile layer over `tokens.css` (brand palette preserved): three surface levels (L1 base #F4F8F5, L2 solid content, L3 floating glass), floating **glass bottom navigation** (with `@supports` solid fallback), no-JS-safe **bottom sheets** (`<details class="m-sheet">` with backdrop tap/Escape close via `frontend/js/mobile-ui.js`), compact app header, glass filter bars/chips, date strip, weather surface, intel/verify chips, notification list, safe-area insets throughout, `prefers-reduced-motion` respected, 320px-safe (weather grid collapses to 4, touch targets ≥44px).
- `frontend/js/mobile-ui.js` — progressive enhancement only: sheet dismissal, auto-submit context selects. Every interaction works without JavaScript.

## Navigation architecture

- **Floating bottom navigation** (`includes/mobile_bottom_nav.php`): Home · My Farms · Calendar · Intelligence · Profile — active states, accessible labels, safe-area aware, desktop-hidden (≥1024px keeps the existing sidebar shell).
- Wired into all seven farmer workspace pages + profile (farmer-only) via a `$mobileNav` shell flag (`ui_simple.php` / `ui_simple_close.php` load the CSS/JS).
- The Step 4 suggestions FAB now floats **above** the bottom nav (and drops its label on narrow screens).
- Notifications: bell with real unread count on the dashboard header → new notification centre.

## Screens

1. **Home** (`farmer_dashboard.php`): existing verified content retained; added *Today on the farm* (real due-today / overdue / 7-day priorities from the calendar, honest empty state), *Weather for planning* snapshot (real forecast; precision + freshness labelled; attributed) and *For your attention* (real pending recommendations preview).
2. **My Farms / Farm / Crops / Services / Help**: existing Step 2 experiences preserved, now carried by the mobile shell (bottom nav + sheets).
3. **Farm Calendar** (`calendar.php`): mobile-first day agenda is the default focus — new **horizontal date strip** (activity dots from real data; overdue marked), **filters in a bottom sheet** (active-filter count), month/week/agenda views retained for broader overview; activity detail stays a contextual inline panel with provenance ("why this was planned") and confirmed consequential actions.
4. **Agricultural Intelligence** (`intelligence.php`, new): context chips (farm + focus enterprise, auto-submitting glass bar), insights & recommendations with provenance and **Keep / Dismiss / Add to calendar** actions, grounded AI ask form (consent-gated, throttled; recent advisories), and the knowledge base reading experience (search, topic chips, verification labels: verified institutional / reviewed extension / VAYUMA education / AI-generated / pending) with a solid, readable **article view** showing full source attribution.
5. **Weather** (`weather.php`, new): current conditions, 7-day forecast, precision badge (exact coordinates vs county-centre approximate), stale-cache flag, attribution + licence note, **checks against your plan** (rule triggers name the affected planned activities) and weather-sensitive activities ahead.
6. **Notifications** (`notifications.php`, new): real dedupe-keyed notifications grouped by activities / weather / recommendations (+ schedule changes), unread states, per-item mark-as-read, mark-all, deep links to the related activity/recommendation/farm. In-app only — no delivery claims.
7. **Profile & Settings** (`profile.php`): existing profile hub carried in the mobile shell (farmer-only bottom nav); it already exposes farm setup, app-introduction replay, subscription and sign-out.

## Backend additions (real, no fake data)

- `ai_recommendation_api.php` new action `to_activity`: converts a kept/pending recommendation into an owned manual calendar activity (`generation_batch='rec:<id>'` guard = idempotent), logs the event, marks the recommendation accepted; JSON + no-JS redirect paths, CSRF-protected.
- Everything else reuses existing routes/libraries (calendar engine, weather service, knowledge base, notifications, recommendations).

## PWA engineering

- `manifest.json` / `manifest.webmanifest` / `includes/pwa.php` theme colours aligned to the brand (#087D42 / #F4F8F5) — standalone display mode unchanged.
- Service worker bumped to `vayuma-public-v23`; `mobile-app.css` and `mobile-ui.js` registered as public assets (existing caching rules untouched: no authenticated/private/payment caching, offline fallback preserved, onboarding sequence untouched).

## Accessibility & constraints honoured

WCAG-minded: ≥44px targets, visible focus rings, aria-current navigation, sr-only labels, status conveyed by label + colour (never colour alone), reduced-motion support. No humans in imagery; no fake statistics, weather, testimonials or decorative alerts; glass only on floating/controls (never on articles, forms, tables or warnings); green used strategically.
