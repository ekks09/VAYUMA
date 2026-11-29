# VAYUMA — Screen and Workflow Blueprint

> Phase 1 deliverable. Defines the target screen hierarchy, navigation, journeys, responsive behaviour and state model.
> It respects the existing routes and server-side rules; it does not implement them.

---

## 1. Navigation architecture

### 1.1 Top-level experience map

```
PUBLIC
  Welcome
    ├─ What VAYUMA does (feature explainers: climate, soil, AI)
    ├─ Stakeholder categories (read-only discovery)
    ├─ Marketplace preview
    ├─ Sign in
    └─ Create account

AUTHENTICATION
  Sign in ── Forgot password ── Reset password
  Create account ── (verify/complete) ── Choose category

ONBOARDING
  Choose category ── Role profile ── Review ── Subscription ── Workspace
  (optional) Staff onboarding / claim account

WORKSPACE (role-aware shell)
  Home dashboard
    ├─ Primary operational module(s)
    ├─ Marketplace / Exchange
    ├─ Requests / Orders / Deliveries
    ├─ Advisory / Intelligence
    ├─ Profile & Settings
    └─ Subscription

ADMINISTRATION (separate allowlist)
  Overview ── Verification ── Subscriptions & pricing ── Categories ── Audit

STAFF ACCESS (separate passphrase)
  Unlock ── Records ── Create ── Claim codes ── Export
```

### 1.2 Navigation grammar

| Level | Desktop | Mobile |
| --- | --- | --- |
| Global | Top bar: brand, farm/account switcher, language, notifications, account | Top bar: back/title, language, account |
| Primary | Left sidebar, max 7 visible + More | Bottom navigation, max 4 + More |
| Secondary | Tabs or segmented control within a module | Segmented control or chips |
| Tertiary | Inline links, row actions | Row actions, bottom sheet |
| Contextual | Breadcrumb on admin detail | Back control only |

### 1.3 Route preservation

The redesign keeps existing routes. New screens should be introduced as additions, not renames. Proposed additions (implementation phase) are marked `[new]`.

---

## 2. Screen hierarchy by layer

### Layer 1 — Identity & Account Management

```
/welcome.php
  /feature.php?feature=climate|soil|ai
  /login.php
    /auth/login.php (POST)
    /forgot_password.php
    /reset_password.php
  /register.php
    /auth/register_process.php (POST)
  /profile.php
    /avatar.php
  /role.php
  /choose_stakeholder.php
  /complete.php
```

**Target screens**
- Welcome: value proposition, three proof points, category discovery, sign-in/register.
- Sign in: identifier + password, show/hide, error states, recovery link, language.
- Register: short form, password strength, terms, progress indicator.
- Recovery: request and reset, clear expiry messaging.
- Profile hub: personal details, contact, language, security, avatar, account category, subscription summary.

### Layer 2 — Onboarding & Configuration

```
/role.php (choose category)
  /profile_setup.php            (farmer)
  /buyer_profile.php
  /consumer_profile.php
  /transport_profile.php
  /researcher_profile.php
  /cooperative_profile.php
  /finance_profile.php
  /extension_profile.php
  /veterinary_officer_profile.php
  /<role>_profile.php           (11 generic roles)
  /stakeholder_profile_pending.php
/subscription.php
  /claim_trial.php
  /claim_dashboard_day.php
/stakeholder_profile.php
/onboarding.php                 (staff, gated)
/claim_account.php              (public, gated)
```

**Target flow**
1. Choose category (grouped, searchable, with one-line purpose and plan hint).
2. Role profile (multi-step, resumable, prefilled).
3. Review (show what will be visible to others).
4. Subscription/access (state explained; payment lock stated).
5. Workspace (first-use checklist).

### Layer 3 — Commercial & Subscription Engine

```
/subscription.php
  /subscription_receipt.php
  /subscription_pending.php     (legacy, locked)
  /payment.php                  (locked)
  /payment_success.php          (locked)
  /mpesa_*                      (legacy, locked)
  /paystack_*                   (legacy, locked)
  /bank_payment.php             (locked for new payments)
/admin_subscriptions.php
```

**Target screens**
- Plan overview: plan name, price, interval, access state, what is included, what is not.
- Trial: eligibility, one-time claim, end date, no auto-charge.
- Dashboard window: one per Nairobi month, explicit scope.
- Receipts: list and detail, owner-scoped.
- Payment status: honest "unavailable" with support path.

### Layer 4 — Workspace & Operational Services

```
/dashboard.php (router)
  Farmer
    /farmer_dashboard.php
      /climate.php, /soil_analysis.php, /soil_records.php,
      /farming_score.php, /crop_opportunities.php, /crop_calendar.php,
      /disease_helper.php, /budget_planner.php
      /add_produce.php, /my_produce.php, /my_orders.php, /seller_orders.php
      /feature_access.php?feature=ai → /ai_advisor.php
  Buyer
    /buyer_dashboard.php → /market_connect.php, /produce_details.php, /my_orders.php, /deliveries.php, /request_delivery.php
  Consumer
    /consumer_dashboard.php → /market_connect.php, /produce_details.php, /my_orders.php
  Transport
    /transport_dashboard.php → /transport_deliveries.php
  Cooperative
    /cooperative_dashboard.php → /add_produce.php, /my_produce.php, /market_connect.php, /climate.php
  Researcher
    /researcher_dashboard.php → /climate.php
  Finance
    /finance_dashboard.php → /stakeholder_directory.php
  Extension
    /extension_dashboard.php → /extension_farmers.php, /extension_visits.php, /extension_reports.php, /extension_resources.php, /agricultural_support_requests.php
  Veterinary
    /veterinary_officer_dashboard.php → /agricultural_support_requests.php
  Generic (11 roles)
    /<role>_dashboard.php → /stakeholder_offers.php, /stakeholder_requests.php, /stakeholder_directory.php, /market_connect.php, /deliveries.php, /my_orders.php (some)
  Shared
    /stakeholder_offers.php, /stakeholder_offer.php, /stakeholder_requests.php,
    /stakeholder_directory.php, /agricultural_support_requests.php,
    /request_agricultural_support.php
  Government
    /government_programme_create.php, /government_programme_manage.php,
    /government_programmes.php, /government_programme_register.php
  Admin
    /admin_dashboard.php, /admin_verification.php, /admin_subscriptions.php,
    /admin_categories.php, /admin.php, /farmer_export.php
```

### Layer 5 — Agricultural Intelligence

```
/feature.php?feature=climate|soil|ai
  /climate.php
  /soil_analysis.php
  /ai_advisor.php
/farming_score.php
/crop_opportunities.php
/crop_calendar.php
/disease_helper.php
/budget_planner.php
/ai_chat_api.php (API)
```

---

## 3. User journeys

Each journey lists the screens, the decisions, the states and the success criterion.

### J1 — First-time farmer onboarding

| Step | Screen | User action | System response |
| --- | --- | --- | --- |
| 1 | Welcome | Taps "Create account" | Registration form |
| 2 | Register | Name, phone, optional email, password, terms | Validates, creates account, signs in |
| 3 | Choose category | Selects "Farmer" | Routes to farm profile |
| 4 | Farm profile step 1 | Personal details prefilled | Saves draft |
| 5 | Farm profile step 2 | Farm name, county, sub-county, location, size | Validates county/size |
| 6 | Farm profile step 3 | Experience, crops, soil, irrigation | Saves profile |
| 7 | Review | Confirms details | Profile marked complete |
| 8 | Subscription | Understands plan/trial | Claims trial or dashboard window |
| 9 | TRIX home | Sees readiness checklist and first action | Guides to add crop |

**Success:** farmer reaches the TRIX home with a completed farm profile and a clear first action in under 3 minutes.

**Edge cases:** duplicate phone, invalid county, abandoned step, no data connection, Kiswahili selected.

### J2 — Returning farmer daily use

| Step | Screen | Action |
| --- | --- | --- |
| 1 | Sign in | Phone + password (or existing session) |
| 2 | TRIX home | Sees weather, today's tasks, crop stage, readiness |
| 3 | Task | Opens a task, marks done, adds a note |
| 4 | Advisory | Opens weather/soil/disease if needed |
| 5 | Market | Checks listings/orders |
| 6 | Sign out or close | Session safe; no private page cached |

**Success:** farmer can answer "what should I do today?" in under 60 seconds.

### J3 — Buyer sources produce

| Step | Screen | Action |
| --- | --- | --- |
| 1 | Buyer home | Taps "Find produce" |
| 2 | Marketplace | Searches, filters by category/county/price |
| 3 | Listing detail | Reviews quantity, unit, price, seller, location |
| 4 | Request form | Enters quantity, confirms |
| 5 | Orders | Sees request status "Pending" |
| 6 | Delivery | Requests delivery once accepted |
| 7 | Payment | Sees "Payment unavailable" with support path |

**Success:** a valid produce request is created and visible to both buyer and farmer.

### J4 — Farmer lists produce and handles a request

| Step | Screen | Action |
| --- | --- | --- |
| 1 | My produce | Taps "Add produce" |
| 2 | Add produce | Crop, category, quantity, unit, price, location, harvest date, description |
| 3 | My produce | Listing appears as "Available" |
| 4 | Produce requests | Receives request, reviews buyer and quantity |
| 5 | Request detail | Accepts, declines or asks a question |
| 6 | Delivery | Coordinates delivery |
| 7 | Payment | Arranged offline; UI states this |

**Success:** listing lifecycle (available → requested → accepted/declined → delivered) is clear at every step.

### J5 — Service provider responds to a request

| Step | Screen | Action |
| --- | --- | --- |
| 1 | Stakeholder home | Sees pending incoming requests |
| 2 | Requests | Opens a request |
| 3 | Request detail | Reviews details and requester |
| 4 | Respond | Accepts/declines or replies |
| 5 | Status | Request updates for both parties |

**Success:** provider can respond without leaving the workspace and the requester sees the status change.

### J6 — Extension officer field visit

| Step | Screen | Action |
| --- | --- | --- |
| 1 | Extension home | Sees assigned farmers and upcoming visits |
| 2 | Farmers | Searches assigned farmers |
| 3 | Farmer detail | Reviews farm and crop context |
| 4 | Log visit | Date, type, observations, recommendations, follow-up |
| 5 | Report | Files a report linked to the visit |
| 6 | Requests | Handles incoming support requests |

**Success:** visit and report are recorded atomically and scoped to an assigned farmer.

### J7 — Subscription and trial

| Step | Screen | Action |
| --- | --- | --- |
| 1 | Subscription | Sees plan, price, access state |
| 2 | Trial | Claims one-time 30-day trial (if eligible) |
| 3 | Dashboard window | Claims one 24-hour window per month (if used) |
| 4 | Receipts | Views confirmed payment history |
| 5 | Payment | Sees honest "online payment unavailable" and support path |

**Success:** user understands exactly what access they have and what is unavailable.

### J8 — Government programme

| Step | Screen | Action |
| --- | --- | --- |
| 1 | Government dashboard | Taps "Manage programmes" |
| 2 | Verification check | Must be verified to publish |
| 3 | Create programme | Title, type, summary, description, eligibility, location, dates, visibility |
| 4 | Publish | Gets a public token link |
| 5 | Public page | Citizens register via token |
| 6 | Manage | Views registrations |

**Success:** only verified officers publish; public registration works without an account.

### J9 — Admin verification

| Step | Screen | Action |
| --- | --- | --- |
| 1 | Admin overview | Sees pending counts by role |
| 2 | Verification queue | Filters by role/status |
| 3 | Profile detail | Reviews organisation, registration, licence, contact |
| 4 | Decision | Approves/rejects with a note |
| 5 | Audit | Decision recorded with admin, old/new status, note |

**Success:** every decision is attributable and auditable.

### J10 — Staff onboarding and claim

| Step | Screen | Action |
| --- | --- | --- |
| 1 | Staff Access | Enters passphrase |
| 2 | Workspace | Searches existing records |
| 3 | Create record | Captures farmer details with consent |
| 4 | Claim code | Generates a one-time claim code |
| 5 | Farmer claim | Farmer creates/claims account with phone + ID |
| 6 | Profile | Farmer completes profile |

**Success:** staff create records, not accounts; claiming is one-time and verified.

### J11 — AI assistance

| Step | Screen | Action |
| --- | --- | --- |
| 1 | AI entry | Opens drawer or page |
| 2 | Consent | Sees what is sent externally |
| 3 | Question | Asks in English or Kiswahili |
| 4 | Optional context | Chooses crop/location/soil/weather to attach |
| 5 | Answer | Receives labelled guidance with sources/limits |
| 6 | Escalation | Links to extension officer or relevant tool |

**Success:** user gets useful guidance and knows it is not a verified diagnosis.

### J12 — Password recovery

| Step | Screen | Action |
| --- | --- | --- |
| 1 | Sign in | Taps "Forgot password" |
| 2 | Request | Enters phone/email |
| 3 | Message | Receives a neutral confirmation (no account enumeration) |
| 4 | Reset | Opens token link, sets new password |
| 5 | Sign in | Old sessions invalidated by password fingerprint |

**Success:** recovery works without revealing whether an account exists.

### J13 — Offline use

| Step | Screen | Action |
| --- | --- | --- |
| 1 | Any page | Loses connection |
| 2 | Banner | "You're offline. Showing saved information." |
| 3 | Cached data | Last synced content remains visible with timestamp |
| 4 | Action attempt | Explains it needs a connection; preserves draft |
| 5 | Reconnect | Banner clears; draft offered for submission |

**Success:** no data loss and no false success.

---

## 4. TRIX farmer dashboard blueprint

TRIX is the central farmer operating workspace. The blueprint below is the target; the current schema does not yet support all of it.

### 4.1 Screen anatomy (mobile, top to bottom)

1. **Welcome header and selected farm**
   - Greeting with farmer name.
   - Farm selector (if more than one farm in future; single farm today).
   - Farm name, county, size.
   - Readiness chip: "Ready", "Almost ready", "Setup needed".
   - Language and account access in the top bar.

2. **Farm readiness indicator**
   - A 0–100 meter derived from real criteria.
   - Criteria list with check states (see 4.2).
   - One primary action for the first incomplete criterion.

3. **Today's agricultural tasks**
   - Date, task list, each with crop, action, due state.
   - Mark done, add note, reschedule.
   - Empty state: "No tasks today. Add a crop to generate a task plan."

4. **Local weather**
   - Temperature, rain probability, wind, one-line implication.
   - Source: Open-Meteo; timestamp; "estimate" label.
   - Link to full climate guidance.

5. **Active crops**
   - Crop cards: crop, variety, planting date, age, stage, next task, area.
   - Empty state: "No crops yet — add your first crop."

6. **Crop development journey**
   - Horizontal or vertical stage tracker for the selected crop.
   - Current stage highlighted; completed stages marked; upcoming stages with dates.
   - Each stage shows one practical action and a "learn more" link.

7. **Quick actions**
   - Max 4: Add produce, Record soil result, Ask AI, View market.
   - Contextual: if no crop, "Add crop" replaces "Add produce".

8. **Onboarding checklist**
   - Shown only until complete.
   - Steps: farm registered, location confirmed, crop information, planting date, blueprint, first activity.
   - Dismissible only when all complete.

9. **Contextual agronomic tips**
   - 1–2 tips tied to crop and stage, with source and date.
   - Dismissible; not a feed.
   - No invented local conditions.

10. **Smart calendar**
    - Week view with tasks and crop stages.
    - Month view on desktop.
    - Tap a day to see tasks; add task.

11. **Market snapshot**
    - My active listings and incoming requests (real data only).
    - Empty state with "Add produce".

### 4.2 Readiness criteria (real completion criteria)

| # | Criterion | Data source today | Status |
| --- | --- | --- | --- |
| 1 | Farm registered | `farmer_profiles.farm_name` | Available |
| 2 | Location confirmed | `farmer_profiles.county` + `sub_county` + `farm_location` | Available |
| 3 | Crop information completed | `farmer_profiles.main_crops` | Available |
| 4 | Planting date recorded | **No field today** | Requires new crop record |
| 5 | Crop blueprint generated | **Derived from crop + planting date** | Requires new crop record + blueprint data |
| 6 | First agricultural activity scheduled | **No task entity today** | Requires new task entity |

**Honest interim behaviour (mandatory):**
- Until criteria 4–6 have data, the readiness meter must score only criteria 1–3 and label the rest "Not yet tracked".
- The meter must never show 100% until all six are genuinely satisfied.
- The dashboard must not display crop stage, tasks, calendar entries or farm statistics it cannot source.

### 4.3 Proposed data contract for Phase 2 (not created in Phase 1)

This is a design contract, not a migration. It must be reviewed and implemented with the existing schema conventions.

| Entity | Key fields | Purpose |
| --- | --- | --- |
| `farms` | id, user_id, name, county, sub_county, location, size_value, size_unit, soil_type, irrigation, created_at | One or more farms per farmer |
| `crops` | id, farm_id, crop_key, variety, planting_date, area_value, area_unit, expected_harvest_date, stage, status | Active crop instances |
| `crop_blueprints` | crop_key, stage_order, stage_name, days_from_planting, action, guidance | Stage plan per crop |
| `farm_tasks` | id, user_id, farm_id, crop_id, title, due_date, status, source, notes | Today's tasks and calendar |
| `farm_activities` | id, user_id, crop_id, activity_type, occurred_on, notes | Completed work and history |

Seed blueprints from the existing curated `crop_calendar.php` plans (maize, beans, tomatoes, potatoes) and extend only with reviewed agronomic content.

### 4.4 Desktop composition

- 12-column grid.
- Left: readiness + active crops + journey (8 columns).
- Right: weather + quick actions + market snapshot (4 columns).
- Below: today's tasks and calendar full width.
- Sticky page header with farm selector and primary action.

### 4.5 Mobile composition

- Single column.
- Sticky bottom navigation.
- Readiness and today's tasks above the fold.
- Weather as a compact strip, not a hero.
- Crop cards in a vertical list.
- Calendar as a horizontal week strip.

### 4.6 Empty, loading and error behaviour

| Area | Empty | Loading | Error |
| --- | --- | --- | --- |
| Farm | "Register your farm to start" + CTA | Skeleton header | "Farm details unavailable" + retry |
| Crops | "No crops yet" + Add crop | 2 skeleton cards | "Crops could not load" + retry |
| Tasks | "No tasks today" | 3 skeleton rows | "Tasks unavailable" |
| Weather | "Set your location" | Weather skeleton | "Forecast unavailable" + manual retry |
| Market | "No listings yet" | 2 skeleton cards | "Market unavailable" |
| Readiness | 0% with checklist | Skeleton meter | "Readiness unavailable" |

---

## 5. Stakeholder workspace patterns

### 5.1 Three reusable workspace templates

| Template | Used by | Structure |
| --- | --- | --- |
| **Operator** | Farmer, cooperative | Readiness/status, today's work, records, market |
| **Responder** | Service providers, vet, extension, transport | Incoming requests, queue, respond, history |
| **Institution** | Government, finance, insurance, NGO, researcher, strategic partner | Profile/verification, publish, directory, programmes |

### 5.2 Operator template

- Header: name, organisation/farm, status, primary action.
- Row 1: key metrics (real only) + readiness/status.
- Row 2: today's work / active items.
- Row 3: records (produce, crops, members).
- Row 4: market/opportunities.

### 5.3 Responder template

- Header: organisation, verification, availability.
- Row 1: new requests count, active count, completed count.
- Row 2: request queue with status and age.
- Row 3: service catalogue / coverage.
- Row 4: history and reports.

### 5.4 Institution template

- Header: organisation, verification status, jurisdiction/coverage.
- Row 1: published items, registrations, reach.
- Row 2: create/publish action.
- Row 3: directory and partnerships.
- Row 4: reports and audit.

### 5.5 What must not happen

- Every role receiving an identical dashboard with different labels.
- A role seeing another role's operational data.
- Planned features rendered as working actions.
- More than five primary destinations.

---

## 6. Marketplace and order journey

```
Discover → Filter → Listing detail → Request → Farmer responds → Delivery → Completion
```

### 6.1 Screens

| Screen | Key content | Primary action |
| --- | --- | --- |
| Marketplace | Search, category chips, county/price filters, result count, listing cards | Open listing |
| Listing detail | Crop, quantity, unit, price, location, harvest date, seller, description | Request produce |
| Request form | Quantity (≤ available), buyer contact, note | Send request |
| My orders | Order list with status, counterpart, amount | Open order |
| Seller requests | Incoming requests, buyer details, accept/decline | Respond |
| Delivery | Accepted orders ready for delivery | Request delivery |
| Transport queue | Open deliveries, route, capacity | Accept/decline |

### 6.2 Status model (must be visible)

`pending → accepted → in transit → delivered → completed` plus `declined` and `cancelled`.

### 6.3 Payment honesty

Every payment touchpoint states: "Online payment is currently unavailable. Arrange payment directly with the seller/buyer or contact VAYUMA support." No disabled primary button without explanation.

### 6.4 Empty and error states

- No listings: "No produce matches your filters" + clear filters.
- No orders: "You have not requested produce yet" + browse.
- Seller no requests: "No requests yet. Your listings are visible in the market."
- Load failure: "Marketplace temporarily unavailable" + retry.

---

## 7. Subscription journey (screen-level)

| State | What the user sees | Primary action |
| --- | --- | --- |
| No plan configured | "This category has no plan configured" + support | Contact support |
| Paid, payment due, trial unused | Plan, price, trial offer | Claim 30-day trial |
| Paid, trialing | Trial end date, no auto-charge | Open dashboard |
| Paid, expired, window unused | Price, one 24-hour window offer | Claim dashboard window |
| Paid, expired, window used | Price, payment unavailable | Contact support |
| Active | Expiry date, access active | Open dashboard |
| Free | "No payment required" | Open dashboard |
| Negotiated pending | "Awaiting approval" | Contact support |
| Negotiated approved | Terms active | Open dashboard |

---

## 8. Admin journey (screen-level)

```
Overview → Queue → Detail → Decision → Audit
```

- Overview: pending/verified/rejected counts, government pending, bank reviews.
- Queue: filter by role, status, county; paginated table; mobile stacked cards.
- Detail: organisation, registration, licence, contact, documents, history.
- Decision: approve/reject with mandatory note; confirmation.
- Audit: timestamp, admin, old status, new status, note.
- Subscriptions: plans table, inline price edit, negotiated approvals.
- Categories: add/edit/deactivate; no deletion with active listings.

---

## 9. Responsive behaviour

### 9.1 Screen-family matrix

| Screen family | 360–479 (mobile) | 480–767 | 768–1023 (tablet) | 1024+ (desktop) |
| --- | --- | --- | --- | --- |
| Welcome | Single column, text-first, one image | Single column | Two columns | Two columns, max 1120 |
| Auth | Single card, full width | Single card 420 | Centered 420 | Split brand/form |
| Role picker | 1 column, collapsible groups | 2 columns | 3 columns | 3–4 columns |
| Profile forms | 1 column, sticky save | 1 column | 2 columns | 2 columns, 680 reading |
| TRIX | 1 column, bottom nav | 1 column | 8-col, optional sidebar | 12-col with sidebar |
| Marketplace | 1 column, chips scroll | 2 columns | 3 columns | 4 columns |
| Listing detail | 1 column, sticky CTA | 1 column | 2 columns | 2 columns |
| Orders/requests | Stacked cards | 2 columns | Table | Table |
| Subscription | 1 column | 1 column | 2 columns | 2 columns |
| Admin | Stacked cards, bottom sheet filters | 2 columns | Sidebar + table | Sidebar + table |
| AI | Full-screen drawer | Drawer 400 | Drawer 400 | Page or drawer |
| Staff onboarding | 1 column, sticky actions | 1 column | 2 columns | 2 columns |

### 9.2 Rules

- No horizontal page scroll at 360 px.
- Tables become cards below 768 px.
- Sticky primary action on mobile forms.
- Bottom navigation hidden on desktop; sidebar hidden on mobile.
- Touch targets ≥ 44 px; spacing between targets ≥ 8 px.
- Test at 360 × 640, 390 × 844, 768 × 1024, 1280 × 800.

---

## 10. State model

### 10.1 Global states

| State | Trigger | UI |
| --- | --- | --- |
| Default | Normal | Content |
| Loading | Request in flight | Skeletons/spinner |
| Empty | No records | Empty state + CTA |
| Error | Request failed | Error panel + retry |
| Unavailable | Feature locked | Notice + support path |
| Offline | No connection | Banner + cached content |
| Forbidden | Authorisation failure | Explanation + back |
| Session expired | Guard invalidated | Redirect to sign-in with message |

### 10.2 Per-component state matrix

| Component | Loading | Empty | Error | Disabled | Offline |
| --- | --- | --- | --- | --- | --- |
| Stat card | Skeleton | "No data yet" | "Unavailable" + retry | — | "Last updated …" |
| List/table | Skeleton rows | Empty state | Error row | — | Cached + badge |
| Form | Submit spinner | — | Field + summary | Explain why | Draft saved |
| Button | Spinner | — | — | Tooltip/notice | Disabled + reason |
| Chart | Skeleton | "Not enough data" | "Unavailable" | — | Cached + timestamp |
| AI chat | Typing dots | Welcome prompts | "Unavailable" + retry | — | "Needs connection" |
| Upload | Progress | "No file" | Error + retry | Size/type hint | Queue + sync |

### 10.3 Messaging rules

- Never show a raw exception, SQLSTATE, file path or credential.
- Distinguish "not found" from "not allowed" from "temporarily unavailable".
- Every error names the next action.
- Every offline state names what is cached and when it was last updated.

---

## 11. Data dependencies and honest interim states

| Blueprint area | Existing data | Gap | Interim behaviour |
| --- | --- | --- | --- |
| Farm header | farmer_profiles | None | Show real farm data |
| Readiness | profile fields | Planting date, blueprint, tasks | Score only available criteria; label others "Not yet tracked" |
| Active crops | — | No crop entity | Empty state until Phase 2 data model |
| Crop journey | static crop plans | No planting date/crop instance | Show only as "Crop guide" from calendar, not as personal progress |
| Today's tasks | — | No task entity | Empty state with "Task planning is coming" |
| Weather | Open-Meteo | None | Show estimate with source/time |
| Market snapshot | produce_listings/orders | None | Show real listings/requests |
| Calendar | static plans | No tasks | Show crop guide milestones only, clearly labelled |
| Tips | curated guidance | No crop instance | Show general crop tips, not personalised claims |

> This table is the integrity contract for Phase 1: the redesign must not present the right-hand column as if the middle column existed.

---

## 12. Acceptance checklist for this blueprint

- [ ] Every existing major route appears in the hierarchy.
- [ ] All 19 roles have a defined workspace pattern.
- [ ] Public, auth, onboarding, commercial, workspace and intelligence layers are represented.
- [ ] TRIX has a complete anatomy and readiness model.
- [ ] Desktop and mobile behaviour is defined for every screen family.
- [ ] Empty, loading, error, offline and unavailable states are specified.
- [ ] Data gaps are stated honestly.
- [ ] No existing security or authorisation rule is weakened.
