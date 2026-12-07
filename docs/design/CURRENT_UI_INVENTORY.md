# VAYUMA — Current UI and Route Inventory

> Phase 1 discovery output. Based on direct inspection of the PHP application in `VAYUMA_8/vayuma/`.
> Filenames are not treated as proof of function; each entry reflects the code that was read.

---

## 1. Method and scope

- Inspected: 139 top-level PHP pages, 31 `auth/` handlers, 46 `includes/`, 14 `config/`, 7 `lib/`, 3 `api/` endpoints, 24 migrations, `database/fresh_start.sql`, the staging reference schema (38 tables), 26 CSS files and 20 JS files.
- Read authentication, session guard, CSRF, role routing, subscription, feature-access, payment gate, AI, avatar and onboarding code.
- Did not run the application: PHP is not installed in this environment and the repository is a shallow clone.
- Route names below are filesystem paths relative to the application root (`VAYUMA_8/vayuma/`), which is the Apache document root.

### Route and access conventions observed

- Pages are plain PHP files; there is no front controller or router. `dashboard.php` is the only redirector of consequence.
- Each page performs its own session check. Most write `header('Location: login.php')` when unauthenticated.
- Role checks are repeated inline: `strtolower(trim($_SESSION['role'])) !== '<role>'`.
- Subscription enforcement is applied by `subscription_guard.php` on dashboards and by `includes/feature_access_policy.php` on gated features.
- `includes/role_routes.php` is the single role → dashboard/profile map.
- `includes/auth_session_guard.php` is auto-prepended on every request in the production PHP config and invalidates sessions when the password hash changes.

---

## 2. Layer 1 — Public experience and identity

| Route | Access | Purpose | Notes |
| --- | --- | --- | --- |
| `index.php` | Public | Branded splash screen, 3-second redirect | Redirects to `welcome.php` or the role dashboard |
| `welcome.php` | Public | Landing page, platform introduction, entry points | Corporate lockup, language selector, sign-in/register |
| `login.php` | Public | Sign-in form | Redirects authenticated users to their dashboard |
| `auth/login.php` | Public (POST) | Authentication handler | Phone/email identity lookup, `password_verify`, session regeneration, pending-feature redirect |
| `register.php` | Public | Account creation form | Labelled "Step 1 of 3" but is a single form; role selection happens later in `role.php` |
| `auth/register_process.php` | Public (POST) | Creates the account | CSRF, phone normalisation, password rules, phone lock, transaction |
| `forgot_password.php` | Public | Password recovery request | Uses `includes/password_recovery.php` |
| `reset_password.php` | Public (token) | Set a new password | Recovery token validation |
| `claim_account.php` | Public, feature-gated | Claim a pre-registered farmer record | Requires `VAYUMA_ONBOARDING_ENABLED=1` and `VAYUMA_CLAIM_ENABLED=1` |
| `feature.php` | Public | Bilingual explainer for climate/soil/AI | Allowlisted `feature` values |
| `category.php` | Public | Browse a produce category | Redirects if category missing/inactive |
| `market_connect.php` | Public / signed-in | Produce marketplace with search, filters, sorting | Guest view; signed-in view adds sidebar |
| `produce_details.php` | Public | Listing detail and order form | Public, unlike `buy_product.php` |
| `government_programmes.php` | Public (token) | Public programme page | Token-based, published only |
| `government_programme_register.php` | Public (POST) | Programme registration | No CSRF (public form); token scoped |
| `health.php` | Public | Liveness/readiness JSON | `/health.php?check=db` optional DB probe |
| `offline.html`, `sw.js`, `manifest.json`, `manifest.webmanifest` | Public | PWA shell and offline fallback | Service worker caches only allowlisted static assets |

### Identity / account pages (signed-in)

| Route | Access | Purpose |
| --- | --- | --- |
| `role.php` | Any signed-in account | Choose/change stakeholder category; grouped role picker |
| `choose_stakeholder.php` | Any signed-in account | Alternative stakeholder/pricing selection view |
| `complete.php` | Signed-in | Post-registration completion screen |
| `profile.php` | Signed-in | Personal details, avatar, subscription summary, staff entry |
| `profile_setup.php` | Farmer | Farm profile form (personal, farm, crops/soil sections) |
| `avatar.php` | Signed-in owner | Serves the user's own compressed avatar |
| `onboarding.php` | Signed-in staff allowlist + passphrase | Staff onboarding workspace (search, create record, claim codes, export) |
| `claim_trial.php`, `claim_dashboard_day.php` | Signed-in | Trial and monthly dashboard-window claims |

---

## 3. Layer 2 — Onboarding and configuration

| Route | Role | Purpose | Onboarding fields |
| --- | --- | --- | --- |
| `profile_setup.php` | Farmer | Farm registration | `farm_name`, `county`, `sub_county`, `farm_location`, `farm_size`, `farm_size_unit`, `farming_experience`, `main_crops`, `secondary_crop`, `soil_type`, `irrigation` |
| `buyer_profile.php` | Buyer | Buyer profile | `business_name`, `business_type`, `buyer_type`, `county_id`, `location`, `products_interested`, `expected_volume`, `delivery_preference`, `preferred_product`, `payment_method`, `full_name` |
| `consumer_profile.php` | Consumer | Consumer profile | `county_id`, `location`, `favorite_products`, `preferred_product`, `preferred_delivery`, `shopping_frequency`, `shopping_preference`, `full_name` |
| `transport_profile.php` | Transport | Transport profile | `business_name`, `county`, `operating_area`, `phone`, `registration_number`, `service_type`, `vehicle_type`, `vehicle_capacity` |
| `researcher_profile.php` | Researcher | Researcher profile | `institution`, `qualification`, `research_area`, `bio`, `location` |
| `cooperative_profile.php` | Cooperative | Cooperative profile | `cooperative_name`, `cooperative_type`, `registration_number`, `member_count`, `contact_person`, `county`, `location`, `description` |
| `finance_profile.php` | Financial institution | Finance profile | `institution_name`, `institution_type`, `registration_number`, `services`, `contact_person`, `location`, `description` |
| `extension_profile.php` | Extension officer | Extension profile | `organization`, `qualification`, `specialization`, `experience_years`, `county`, `sub_county`, `coverage_area`, `location`, `bio` |
| `veterinary_officer_profile.php` | Veterinary officer | Veterinary profile | `organization_name`, `organization_type`, `registration_number`, `license_number`, `service_focus`, `service_area`, `animals_handled`, `county`, `location`, `description` |
| `<role>_profile.php` (11 generic roles) | Input supplier, manufacturer, warehouse, retailer, agribusiness, insurance, government, NGO, agri-service, strategic partner | Shared stakeholder profile form | `organization_name`, `organization_type`, `county`, `location`, `contact_phone`, `service_focus`, `license_number`, `registration_number`, `capacity`, `service_area`, `description` |
| `stakeholder_profile_pending.php` | Stakeholder | Pending-verification notice | — |

**Save/resume:** `auth/save_farmer.php`, `auth/save_buyer.php`, `auth/save_consumer.php`, `auth/save_transport.php`, `auth/save_researcher.php`, `auth/save_cooperative.php`, `auth/save_finance.php`, `auth/save_extension.php`, `auth/save_veterinary_profile.php`, `auth/save_stakeholder_profile.php`, `auth/save_profile.php`.

**Staff onboarding:** `onboarding.php` is a separate privileged workspace. It uses an allowlist of phone numbers (`VAYUMA_ONBOARDING_PHONES`; legacy aliases remain supported) plus a staff passphrase (`VAYUMA_STAFF_ONBOARD_KEY`), a per-account unlock, and CSRF. It creates `onboarding_records`, not accounts, and does not grant admin rights.

---

## 4. Layer 3 — Commercial and subscription engine

| Route | Access | Purpose | State |
| --- | --- | --- | --- |
| `subscription.php` | Signed-in | Plan, trial, access state, receipts | Shows "1 month free" hero, trial claim, 24-hour dashboard window, receipt list |
| `subscription_guard.php` | Included | Redirects unpaid/expired users to `subscription.php` | Enforcement on by default (`SUBSCRIPTION_ENFORCEMENT`) |
| `subscription_pending.php` | Signed-in | Legacy M-Pesa subscription pending screen | Payment locked |
| `subscription_receipt.php` | Signed-in owner | Receipt detail | Owner-scoped |
| `subscription_stkpush.php` | Signed-in | Legacy M-Pesa STK initiation | Locked |
| `claim_trial.php`, `claim_dashboard_day.php` | Signed-in | Trial / dashboard-day claim handlers | CSRF, one-time |
| `payment.php` | Signed-in buyer | Payment method selection for an order | Payment locked |
| `payment_success.php` | Signed-in | Payment status screen | Payment locked |
| `mpesa_pending.php`, `mpesa_receipt.php`, `mpesa_callback.php`, `mpesa_stkpush.php`, `mpesa_stkush.php`, `mpesa_payment.php`, `mpesa_lib.php` | Mixed | Legacy M-Pesa integration | Locked by `includes/payment_gate.php` |
| `paystack_*.php` (8 files), `lib/paystack*.php` (4 files) | Mixed | Legacy Paystack integration | Locked |
| `bank_payment.php`, `bank_submit.php` | Signed-in | Bank transfer instructions and proof | Locked for new payments; admin review exists |
| `process_payment.php` | Signed-in | Legacy order payment processor | Locked |

**Plans seeded** (`staging/sql/02_catalog_seeds.sql`): farmer 299, consumer 199, buyer 499, transport 399, input supplier 999, manufacturer 999, warehouse 799, retailer 499, agribusiness 699, cooperative 999, researcher 999, extension officer free, veterinary 499, financial institution 2999, insurance 1999, government free, NGO 1499, agri-service 799, strategic partner negotiated.

**Payment gate:** `includes/payment_gate.php` returns `false` unconditionally. No environment variable can enable it. History and receipts remain readable.

---

## 5. Layer 4 — Workspaces and operational services

### 5.1 Farmer workspace

| Route | Purpose |
| --- | --- |
| `farmer_dashboard.php` | Farmer home: greeting, quick links, listing counts by category, feature cards, produce tabs, AI call-to-action |
| `climate.php` / `get_climate.php` | Weather guidance via Open-Meteo; client and server fetch |
| `soil_analysis.php` | Record/interpret soil results |
| `soil_records.php` | Saved soil test history |
| `farming_score.php` | Estimate derived from farm profile (explicitly not a field measurement) |
| `crop_opportunities.php` | Rule-based crop suitability from profile |
| `crop_calendar.php` | Static crop plans for maize, beans, tomatoes, potatoes |
| `disease_helper.php` | Crop-health guidance |
| `budget_planner.php` | Farm budget/expense planner (largest page, 892 lines) |
| `ai_advisor.php` | Full-page VAYUMA TRIX AI chat |
| `feature_access.php` | Gateway enforcing profile/subscription before climate, soil, AI |
| `profile.php` | Personal details and avatar |

### 5.2 Marketplace and orders

| Route | Purpose |
| --- | --- |
| `market_connect.php` | Marketplace search/filter/sort |
| `category.php` | Category listing |
| `produce_details.php` | Listing detail + order request (public) |
| `buy_product.php` | Alternative order screen (signed-in only) |
| `place_order.php` | Creates an `orders` row in a transaction, notifies the farmer by SMS |
| `add_produce.php` | Create a produce listing |
| `my_produce.php` | Farmer's listings and removal |
| `my_orders.php` | Buyer/seller order list |
| `seller_orders.php` | Incoming produce requests; status updates |
| `update_order_status.php` | Order status transition handler |
| `deliveries.php` | Accepted buyer orders |
| `request_delivery.php` / `auth/create_delivery_request.php` | Delivery request creation |
| `transport_deliveries.php` | Transport provider delivery queue and actions |
| `recommended.php` | Recent available listings |

### 5.3 Dedicated stakeholder workspaces

| Role | Dashboard | Supporting pages |
| --- | --- | --- |
| Buyer | `buyer_dashboard.php` | `buyer_profile.php`, `market_connect.php`, `my_orders.php`, `deliveries.php`, `feature_access.php?feature=ai` |
| Consumer | `consumer_dashboard.php` | `consumer_profile.php`, `market_connect.php`, `my_orders.php` |
| Transport provider | `transport_dashboard.php` | `transport_profile.php`, `transport_deliveries.php` |
| Researcher | `researcher_dashboard.php` | `researcher_profile.php`, `climate.php` |
| Cooperative | `cooperative_dashboard.php` | `cooperative_profile.php`, `add_produce.php`, `my_produce.php`, `market_connect.php`, `climate.php`, AI |
| Financial institution | `finance_dashboard.php` | `finance_profile.php`, `stakeholder_directory.php`, `market_connect.php` |
| Extension officer | `extension_dashboard.php` | `extension_farmers.php`, `extension_visits.php`, `extension_reports.php`, `extension_resources.php`, `extension_profile.php`, `agricultural_support_requests.php` |
| Veterinary officer | `veterinary_officer_dashboard.php` | `veterinary_officer_profile.php`, `agricultural_support_requests.php` |

### 5.4 Generic stakeholder workspaces (11 roles)

These roles share `stakeholder_dashboard_core.php` and `stakeholder_profile_form.php`:
input supplier, manufacturer, warehouse provider, retailer, agribusiness, veterinary officer, insurance provider, government officer, NGO partner, agricultural service provider, strategic partner.

`stakeholder_dashboard.php` is the strategic-partner route; the other ten use six-line wrapper files that set `$expected_role` and include the shared core.

Shared workflow pages:
- `stakeholder_offers.php` — VAYUMA Exchange (browse/manage offers)
- `stakeholder_offer.php` — offer detail and request form
- `stakeholder_requests.php` — incoming/outgoing offer requests
- `stakeholder_directory.php` — verified stakeholder directory
- `agricultural_support_requests.php` — sent/received veterinary and extension requests
- `request_agricultural_support.php` — create a support request

Government-specific:
- `government_programme_create.php`, `government_programme_manage.php`, `government_programme_register.php`, `government_programmes.php`.

### 5.5 Administration

| Route | Access | Purpose |
| --- | --- | --- |
| `admin.php` | Admin allowlist | Legacy verification centre and bank-transfer reviews |
| `admin_dashboard.php` | Admin allowlist | Verification counts, government review, audit-trail notice |
| `admin_verification.php` | Admin allowlist | Stakeholder verification queue |
| `admin_subscriptions.php` | Admin allowlist | Plans, pricing, negotiated memberships |
| `admin_categories.php` | Admin allowlist | Produce category management |
| `farmer_export.php` | Staff/onboarding | Farmer CSV preview/export |
| `auth/admin_verify.php`, `auth/admin_update_verification.php`, `auth/admin_bank_verify.php`, `auth/bank_proof.php` | Admin allowlist | Verification, bank proof, audit actions |
| `run_migration.php`, `test_db.php` | Blocked by `.htaccess` | CLI-only utilities |

### 5.6 Messaging and telephony

| Route | Purpose |
| --- | --- |
| `ussd.php` | Africa's Talking USSD menu (unauthenticated telco callback) |
| `ussd_backup.php` | Older 621-line USSD implementation (unused duplicate) |
| `sms_inbound.php` | Inbound SMS commands (HELP/CROP/MARKET/STOP) |
| `sms_callback.php` | Delivery callback |
| `lib/VayumaSms.php` | SMS send/normalisation helper |

---

## 6. Layer 5 — Agricultural intelligence

| Capability | Route | Data source | Honesty note |
| --- | --- | --- | --- |
| Weather | `climate.php`, `get_climate.php` | Open-Meteo | Forecast is an estimate; page says so |
| Soil | `soil_analysis.php`, `soil_records.php` | User-entered lab results | Not independently verified |
| Crop guidance | `crop_calendar.php` | Static curated plans | Four crops only |
| Crop suitability | `crop_opportunities.php` | Rule-based on profile | Preliminary estimate |
| Farming score | `farming_score.php` | Profile-based estimate | Not a field measurement |
| Disease help | `disease_helper.php` | Curated guidance | Not a diagnosis |
| Budget | `budget_planner.php` | User input | Planning aid |
| AI | `ai_advisor.php`, `ai_chat_api.php`, `includes/nvidia_advisor.php`, `includes/ai_navigation.php`, `includes/ai_platform_guide.php` | NVIDIA chat completions | Consent, daily/session caps, minimised context, human escalation wording |

---

## 7. Shared UI components and shells (current state)

### 7.1 Page shells

| Shell | Used by | Behaviour |
| --- | --- | --- |
| `includes/ui_simple.php` + `ui_simple_close.php` | Farmer dashboard, marketplace, subscription, many tool pages | Topbar, optional sidebar, language selector, user menu, skip link |
| `includes/dashboard_sidebar.php` + `dashboard_topbar.php` | Farmer dashboard, marketplace | Simple sidebar with role nav links and icon partial |
| `includes/dashboard_generic_sidebar.php` | 11 generic stakeholder dashboards, admin dashboard | Generic sidebar; callers supply `$dashboardLinks` |
| Bespoke inline shells | Buyer, consumer, transport, researcher, cooperative, finance, extension dashboards | Each dashboard writes its own sidebar/header markup and inline CSS |
| Auth-specific shells | `login.php`, `register.php` | Two-column brand/form layout |

### 7.2 Component and token files

| File | Lines | Role | Usage |
| --- | --- | --- | --- |
| `frontend/css/tokens.css` | 641 | Active design tokens, reset, utilities, skip link | 76 pages |
| `frontend/css/components.css` | 160 | Section headings, plan cards, skeletons, toasts | 69 pages |
| `frontend/css/layout.css` | 492 | Topbar, sidebar, page layout | 67 pages |
| `frontend/css/components_addition.css` | 479 | Buttons, fields, alerts | 67 pages |
| `frontend/css/pages.css` | 436 | Page-specific composition | 64 pages |
| `frontend/css/design-tokens.css` | 178 | Alternative token set | **Unused** |
| `frontend/css/profile_forms.css` | 264 | Profile form layout | 11 pages |
| `assets/css/style.css` | 3,016 | Legacy global styles, splash, auth, dashboards | 9 pages |
| `assets/css/dashboard-layout.css` | 184 | Generic dashboard grid | 9 pages |
| `assets/css/vayuma-ui.css` | 106 | Small utility layer | 8 pages |
| `assets/css/farmer_dashboard.css` | 1,229 | Farmer dashboard styles | **Unused** |
| `assets/css/farmer_profiles.css` | 497 | Farmer profile styles | **Unused** |
| `frontend/css/ai-chat.css` | 123 | AI drawer/page chat | 2 pages |
| `frontend/css/onboarding.css` | 120 | Staff onboarding | 3 pages |
| Other page-specific CSS | — | user menu, PWA, extension, profile hub | 1–7 pages each |

### 7.3 JavaScript

| File | Purpose | Usage |
| --- | --- | --- |
| `assets/js/vayuma-language.js` | Language selector behaviour | 52 pages |
| `frontend/js/vayuma-ui.js` | Sidebar, overlay, focus trap, toasts, validation | 10 pages |
| `frontend/js/ai-chat.js` | AI drawer/page chat | 2 pages |
| `assets/js/claim-phone.js` | Claim flow phone handling | 3 pages |
| `frontend/js/pwa.js` | Install prompt | Included by `includes/pwa.php` (site-wide) |
| `frontend/js/profile-photo.js` | Avatar preview | 1 page |
| `frontend/js/feedback.js` | Feedback capture | Included by `includes/pwa.php` (site-wide) |
| `frontend/js/user-menu.js` | Account menu | Included by `includes/pwa.php` (site-wide) |
| `frontend/js/climate-guidance.js` | Climate UI | 1 page |
| `frontend/js/dashboard-sidebar-icons.js` | Icon injection | Included by `includes/pwa.php` (site-wide) |
| `assets/js/onboarding-workspace.js` | Staff onboarding UI | 1 page |
| `frontend/js/app.js`, `navigation.js`, `marketplace.js`, `notifications.js`, `subscriptions.js`, `ai-shortcut.js` | Legacy helpers | **Unused** |

### 7.4 Icons

- `frontend/images/icons.svg` — 60 symbols (agriculture, transport, finance, AI, status, extension-specific set).
- Emoji are also used as icons in `role.php` and some dashboards (🌾 🤝 🛒 🏭 📦 etc.) and as the mobile menu glyph (`☰`).

---

## 8. Role → route map (current)

| # | Role | Dashboard | Profile | Subscription |
| --- | --- | --- | --- | --- |
| 1 | Farmer | `farmer_dashboard.php` | `profile_setup.php` | paid 299 |
| 2 | Buyer | `buyer_dashboard.php` | `buyer_profile.php` | paid 499 |
| 3 | Consumer | `consumer_dashboard.php` | `consumer_profile.php` | paid 199 |
| 4 | Transport Provider | `transport_dashboard.php` | `transport_profile.php` | paid 399 |
| 5 | Researcher | `researcher_dashboard.php` | `researcher_profile.php` | paid 999 |
| 6 | Extension Officer | `extension_dashboard.php` | `extension_profile.php` | free |
| 7 | Cooperative | `cooperative_dashboard.php` | `cooperative_profile.php` | paid 999 |
| 8 | Financial Institution | `finance_dashboard.php` | `finance_profile.php` | paid 2999 |
| 9 | Input Supplier | `input_supplier_dashboard.php` | `input_supplier_profile.php` | paid 999 |
| 10 | Manufacturer | `manufacturer_dashboard.php` | `manufacturer_profile.php` | paid 999 |
| 11 | Warehouse Provider | `warehouse_provider_dashboard.php` | `warehouse_provider_profile.php` | paid 799 |
| 12 | Retailer | `retailer_dashboard.php` | `retailer_profile.php` | paid 499 |
| 13 | Agribusiness / Trader | `agribusiness_dashboard.php` | `agribusiness_profile.php` | paid 699 |
| 14 | Veterinary Officer | `veterinary_officer_dashboard.php` | `veterinary_officer_profile.php` | paid 499 |
| 15 | Insurance Provider | `insurance_provider_dashboard.php` | `insurance_provider_profile.php` | paid 1999 |
| 16 | Government Officer | `government_officer_dashboard.php` | `government_officer_profile.php` | free |
| 17 | NGO / Development Partner | `ngo_partner_dashboard.php` | `ngo_partner_profile.php` | paid 1499 |
| 18 | Agricultural Service Provider | `agricultural_service_provider_dashboard.php` | `agricultural_service_provider_profile.php` | paid 799 |
| 19 | Strategic Partner | `stakeholder_dashboard.php` | `stakeholder_profile.php` | negotiated |

`includes/role_routes.php` is the authoritative map. `dashboard.php` redirects to the mapped dashboard; unknown roles are logged out.

---

## 9. Data model summary (current)

- `database/fresh_start.sql` creates 10 tables: `users`, `buyer_profiles`, `consumer_profiles`, `farmer_profiles`, `transport_profiles`, `researcher_profiles`, `extension_profiles`, `cooperative_profiles`, `financial_profiles`, `stakeholder_profiles`.
- The staging reference schema (`staging/sql/01_attached_schema_REFERENCE.sql`) defines 38 tables including `administrative_units`, `subscription_plans`, `user_subscriptions`, `subscription_payments`, `stakeholder_verification_logs`, `stakeholder_offers`, `stakeholder_offer_requests`, `user_locations`, `produce_listings`, `orders`, `payments`, `delivery_requests`, `extension_field_visits`, `extension_field_reports`, `extension_support_requests`, `veterinary_service_requests`, `government_programmes`, `government_programme_registrations`, `climate_data`, `soil_analysis`, `sms_messages`, `sms_subscriptions`, `ussd_requests`.
- **There is no farm, crop-instance, planting-date, crop-stage, task or activity entity.** `farmer_profiles` stores a single `farm_name`, location, size, `main_crops` (free text), `secondary_crop`, `soil_type` and `irrigation`.
- Identity uses generated columns `email_identity` and `phone_identity` in the staging schema; `fresh_start.sql` does not create them, so a fresh local install cannot use the current login query until the staging identity migration is applied.

---

## 10. Identified problems

Problems are grouped and evidenced. Each becomes an input to the design system or the roadmap.

### A. Visual and structural inconsistency

1. **Three competing primary greens.** `tokens.css` uses `#0F5132`, `design-tokens.css` uses `#087d42`, `manifest.json` uses `#144e32`, and `style.css` hard-codes a `#063b24 → #0b9b54` gradient. The same button can look different across pages.
2. **Two token files, one unused.** `design-tokens.css` is referenced by zero pages; `tokens.css` is the de facto source but is incomplete.
3. **68 pages contain their own `<style>` block.** Styling is duplicated per page, which is the main reason screens diverge.
4. **Three dashboard shell patterns.** `ui_simple`, `dashboard_generic_sidebar`, and bespoke inline shells coexist. Buyer, consumer, transport, researcher, cooperative and finance dashboards each rebuild the sidebar/header.
5. **Duplicate include files.** `ui-header.php`/`ui_header.php` and `ui-sidebar.php`/`ui_sidebar.php` are case-variant dead files; `dashboard_sidebar.php` and `dashboard_generic_sidebar.php` overlap.
6. **Unused assets.** 5 CSS files and 7 JS files are referenced by no page (`farmer_dashboard.css`, `farmer_profiles.css`, `design-tokens.css`, `ai-assistant.css`, `ai-shortcut.css`; `app.js`, `navigation.js`, `marketplace.js`, `notifications.js`, `subscriptions.js`, `ai-shortcut.js`, `farmer_dashboard.js`).
7. **Inconsistent breakpoints.** Media queries use 390, 420, 430, 480, 500, 520, 550, 600, 640, 650, 700, 767, 768, 800, 850, 1024 and 1280 px. There is no single responsive scale.
8. **Emoji as interface.** `role.php` uses emoji for role categories; dashboards and menus use emoji glyphs (🌾, 🛒, ☰). Rendering varies by device and looks informal.
9. **`Inter` is declared but never loaded.** No `@font-face` or web-font link exists, so most Android devices silently fall back to the system font. Typography is therefore unpredictable.

### B. Information architecture and navigation

10. **Farmer sidebar has 15 items.** `farmer_dashboard.php` lists Dashboard, Climate, Soil, Farming Score, Crop Opportunities, Crop Calendar, Disease Helper, Budget Planner, Market Connect, Add Produce, My Produce, My Orders, Produce Requests, AI, Profile. This is the opposite of progressive disclosure.
11. **No consistent mobile navigation.** Some pages use a sidebar drawer, some a topbar, some neither. The mobile menu breakpoint differs between shells (650 px vs 767 px vs 1024 px).
12. **"Staff Access" appears in the public user menu and profile menu.** The passphrase gate protects it, but the entry is visible to every signed-in user, blurring the separation the brief requires.
13. **Role selection is detached from registration.** `register.php` says "Step 1 of 3", but steps 2 and 3 are separate pages (`role.php`, profile) reached after login, with no progress indicator.
14. **Duplicate marketplace entry points.** `produce_details.php` (public) and `buy_product.php` (signed-in) both submit to `place_order.php`; users can reach two different order screens.
15. **Duplicate M-Pesa handler.** `mpesa_stkpush.php` and `mpesa_stkush.php` (typo) are near-identical 160-line files.

### C. Honesty and data integrity

16. **Farmer dashboard shows listing counts, not farm operations.** It has no farm summary, crops, tasks or readiness because the data model does not support them. The redesign must not fake these.
17. **Strategic-partner dashboard contains placeholder cards** ("Dedicated partnership coordination tools are not available yet", "Planned").
18. **Several role dashboards describe planned services as if they exist** (e.g. finance "Agricultural Finance Services · Planned", extension "VAYUMA TRIX Mission"). Labels must distinguish live, planned and unavailable.
19. **Static crop calendar for four crops only**, presented as a general crop calendar.
20. **`crop_opportunities.php` and `farming_score.php` are rule-based estimates**; the pages do say so, but the visual treatment does not distinguish estimate from fact strongly enough.

### D. Accessibility and content

21. **Muted text `#8c958e` on white is 3.09:1**, below WCAG AA for normal text. Secondary text `#69786e` on the `#f4f8f5` background is 4.34:1, also below AA. Danger `#cf4b4b` is 4.41:1.
22. **Only ~100 translation keys.** Most page copy, headings, errors and form labels are hard-coded English, so the Kiswahili experience is partial.
23. **Inconsistent `lang` attributes.** Some pages hard-code `lang="en"` even when the language selector is set to Kiswahili.
24. **Limited live-region use.** 11 files use `aria-live`; status changes (payment, form save, verification) are not consistently announced.
25. **Focus styles are inconsistent.** Some components define `:focus-visible`, others rely on browser defaults; inline-styled pages often lose them.
26. **Inline styles break contrast and theming.** Hard-coded hex values inside page `<style>` blocks bypass the token system (e.g. gradient AI card, status colours).

### E. Mobile and low bandwidth

27. **Desktop-first dashboard composition.** Several dashboards use fixed 260 px sidebars and multi-column grids with page-level media queries.
28. **No offline data or sync model.** `sw.js` caches only static assets and `offline.html`. Forms lose progress on navigation or connection loss; there is no pending-sync indicator.
29. **No draft persistence.** Long forms (farm profile, budget planner, programme creation) do not save drafts client-side.
30. **Image handling is unconstrained.** Produce images and brand imagery are served without responsive sizes or lazy loading on some pages.

### F. Technical and security-adjacent UX

31. **Login depends on identity columns absent from `fresh_start.sql`.** Local installs cannot log in until the staging identity migration is applied.
32. **`sms_inbound.php` fails open when no inbound token is configured.**
33. **USSD is an unauthenticated write path** (by design) and silently ignores a missing `ussd_requests` table.
34. **`auth/login.php` has no CSRF token** (login CSRF risk is low but worth documenting); the page-level form also lacks one.
35. **Error pages are inconsistent.** Some return plain text (`'Access unavailable'`, `'Forbidden.'`), some render a styled page, some redirect silently.
36. **No global 404/500 experience.** Missing routes fall through to Apache defaults.

### G. Maintainability

37. **Business logic is embedded in page markup.** Many pages mix SQL, authorisation, HTML and inline CSS in one file (e.g. `stakeholder_dashboard_core.php`, `farmer_dashboard.php`).
38. **No component documentation.** There is no inventory of reusable partials beyond filenames.
39. **Test coverage is behavioural but not visual.** 141 Node tests assert security and schema behaviour; none assert layout, contrast or responsive behaviour outside a few Puppeteer checks.

---

## 11. Existing automated tests (baseline to protect)

- 141 `test(...)` cases across the `.cjs` suite.
- 59 `*.test.cjs` files use `node:test`.
- 25 `*_browser.cjs` files use `puppeteer-core` (require `VAYUMA_CHROMIUM_PATH`).
- 11 `*_dom.cjs` files use `jsdom`.
- Coverage includes: authentication, session revocation, CSRF, registration integrity, subscription enforcement, onboarding claim, staff access, AI consent/limits, PWA cache rules, database failure handling, schema safety, avatar storage, dashboard navigation and responsive sidebar behaviour.
- No `package.json`. The `node:test` files run with `node --test VAYUMA_8/tests/*.test.cjs`; browser and DOM scripts are executed separately and require PHP for the cases that shell out to `php`.

The redesign must keep these tests green. New UI work should add visual/responsive tests rather than weaken existing behavioural tests.

---

## 12. What is missing or unverified today

- No farm/crop/task domain, so no true TRIX operational dashboard.
- No durable session or upload storage in the Render staging configuration.
- TiDB identity migration not integration-tested.
- Real Render–TiDB TLS, backups and restore unverified.
- Sub-county and ward data incomplete (counties only in seeds).
- Payments locked and untested end to end.
- Kiswahili coverage partial.
- Narrow-screen horizontal overflow reported in the root README.
- No license file.
