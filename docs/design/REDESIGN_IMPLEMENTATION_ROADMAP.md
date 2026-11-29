# VAYUMA — Redesign Implementation Roadmap

> Phase 1 deliverable. This roadmap is a plan only. Implementation must not begin until the Phase 1 package is reviewed and approved.

---

## 1. Guiding constraints

1. **Preserve the backend contract.** Existing authentication, server-side authorisation, CSRF, session security, subscription enforcement, routes, API contracts and PWA cache restrictions remain intact.
2. **No framework mandate.** The redesign fits PHP + vanilla HTML/CSS/JS. Any framework proposal requires a separate written technical assessment.
3. **No payment activation.** Payments remain hard-locked through every phase.
4. **No role removal.** All 19 roles and the separate Staff Access system remain.
5. **No fake data.** Every screen ships with real data, an explicit empty state, or an explicit unavailable state.
6. **Security tests stay green.** The existing 141 behavioural tests are a regression gate, not an obstacle.
7. **Mobile is the primary target.** Every phase is tested at 360 px before desktop sign-off.

---

## 2. Workstreams

| Workstream | Responsibility | Outputs |
| --- | --- | --- |
| Design system | Tokens, components, patterns, documentation | `vy-tokens.css`, `vy-base.css`, `vy-layout.css`, `vy-components.css`, component gallery |
| Frontend | Page refactor onto components | Refactored shells and pages |
| Backend | Data model, endpoints, guards | Migrations, queries, server rules |
| Content & i18n | Copy, Kiswahili parity, plain language | Translation keys, tone guide |
| QA | Functional, responsive, accessibility, visual regression | Test suites, reports |
| Security | Review of auth, CSRF, authorisation, PWA | Sign-off per phase |

---

## 3. Phase plan

### Phase 1 — Discovery and design direction (this phase)

**Status:** Complete, pending approval.

**Deliverables**
- `REDESIGN_MASTER_BRIEF.md`
- `CURRENT_UI_INVENTORY.md`
- `DESIGN_REFERENCE_RESEARCH.md`
- `DESIGN_SYSTEM_SPECIFICATION.md`
- `STAKEHOLDER_WORKSPACE_MATRIX.md`
- `SCREEN_AND_WORKFLOW_BLUEPRINT.md`
- `REDESIGN_IMPLEMENTATION_ROADMAP.md`

**Exit criteria**
- All 19 roles documented.
- All major routes mapped.
- Design system specified.
- TRIX blueprint complete.
- References analysed with limitations stated.
- No source code changed.

**Dependencies:** none.

**Approval gate:** human sign-off on design direction, token palette, navigation model and TRIX data contract.

---

### Phase 2 — Design system foundation

**Goal:** Build the visual and component foundation alongside the current UI, without changing existing pages yet.

**Scope**
- Create `vy-tokens.css` (primitive + semantic tokens) with a temporary alias layer mapping `--va-*` → `--vy-*`.
- Create `vy-base.css` (reset, typography, utilities, focus, reduced motion).
- Create `vy-layout.css` (containers, grid, shell dimensions, safe areas).
- Create `vy-components.css` (button, field, card, badge, alert, table, empty/loading/error states).
- Build a component gallery page (non-production, gated or local) for review.
- Add a visual regression harness at 360/768/1280.
- Add axe-core accessibility checks.
- Document usage rules in the design system spec (already drafted).

**Dependencies**
- Phase 1 approval.
- Decision on font strategy (system stack vs self-hosted subset).
- Agreement on the resolved green (`#087D42` action, `#0F5132` dark surface).

**Acceptance criteria**
- A gallery renders every component in every state.
- All text/background pairs meet WCAG AA (verified automatically).
- No production page is modified in this phase.
- Existing tests remain green.
- CSS budget met (≤ 60 KB uncompressed per page once adopted).

**Testing**
- Visual regression snapshots.
- axe-core on the gallery.
- Keyboard and screen-reader pass.
- Contrast audit.

---

### Phase 3 — Identity, authentication and account shell

**Goal:** Unify public entry, sign-in, registration, recovery, profile hub and the app shell.

**Scope**
- Rebuild `welcome.php`, `login.php`, `register.php`, `forgot_password.php`, `reset_password.php` on the new system.
- Rebuild `profile.php` (personal details, language, security, avatar, subscription summary).
- Introduce the shared shell: top bar, bottom navigation, desktop sidebar.
- Unify `includes/ui_simple.php`, `dashboard_generic_sidebar.php` and bespoke dashboard shells into one shell with role-aware navigation.
- Remove emoji from navigation; use the sprite.
- Fix `lang` attributes and the language selector.
- Add skip link and focus management consistently.

**Dependencies**
- Phase 2 components.
- Decision on whether the login form gains a CSRF token (security review).
- Confirmation that no route names change.

**Acceptance criteria**
- Sign-in, registration, recovery and profile work at 360 px with no horizontal scroll.
- All 19 roles render the same shell with role-specific navigation.
- Kiswahili covers all navigation, buttons, errors and empty states on these screens.
- Existing auth, CSRF and session tests pass.
- No private page is cached by the service worker.

**Testing**
- `login.test.cjs`, `registration_integrity.test.cjs`, `password_recovery.test.cjs`, `profile_update.test.cjs`, `role_profile_csrf.test.cjs`.
- Keyboard-only sign-in.
- Screen reader announcement of errors.
- Visual regression at three widths.

---

### Phase 4 — Farmer TRIX data model and dashboard

**Goal:** Make TRIX a real operating workspace, not a profile-completeness page.

**Scope**
- Design and review the farm/crop/task data model (see blueprint §4.3).
- Create migrations (separate review, not part of Phase 1).
- Add farm setup and crop creation flows.
- Seed crop blueprints from the curated `crop_calendar.php` plans.
- Build TRIX dashboard: header, readiness, today's tasks, weather strip, active crops, crop journey, quick actions, checklist, tips, calendar, market snapshot.
- Implement honest readiness scoring (available criteria only until data exists).
- Implement task completion and activity history.

**Dependencies**
- Phase 3 shell.
- Data model approval and migration review.
- Agronomic content review for blueprints.
- Weather integration unchanged.

**Acceptance criteria**
- A farmer without a farm sees no fabricated statistics, crops, tasks or weather recommendations.
- Readiness never shows 100% until all six criteria are genuinely satisfied.
- A farmer can create a farm, add a crop with a planting date, and see a generated stage plan.
- Today's tasks and calendar reflect real records.
- All TRIX states (empty/loading/error/offline) implemented.
- Mobile first: usable at 360 px.
- Existing farmer tests pass.

**Testing**
- New unit tests for readiness scoring and blueprint generation.
- New browser tests for first-use and returning-farmer flows.
- Offline test: cached farm summary, no false success.
- Migration test on an isolated database.

**Risk note:** this is the largest and riskiest phase because it adds domain data. It must not begin until the data model and migration are independently reviewed.

---

### Phase 5 — Commercial and subscription experience

**Goal:** Make plan, trial, access and payment states honest and consistent.

**Scope**
- Rebuild `subscription.php`, `subscription_receipt.php`, subscription states in the account menu and banner.
- Standardise the access-state vocabulary across pages.
- Make the payment lock explicit everywhere; remove any implied working checkout.
- Keep legacy payment pages reachable only as history/notice.
- Rebuild `admin_subscriptions.php` plan/pricing UI on the new system.
- Ensure the subscription guard redirect experience is clear.

**Dependencies**
- Phase 2 components.
- Product decision on whether legacy payment pages are hidden or shown as "unavailable history".
- No change to the hard lock.

**Acceptance criteria**
- Every subscription state has a defined screen and copy.
- No page renders a payment button that appears functional.
- Receipts are owner-scoped and readable.
- Admin can update a price with validation and confirmation.
- Existing subscription tests pass.

**Testing**
- `all_stakeholder_subscriptions.test.cjs`, `subscription_failure_mock.test.cjs`, `subscription_navigation.test.cjs`, `subscription_receipts.test.cjs`, `subscription_transactions.test.cjs`, `subscription_trial_source.test.cjs`, `admin_pricing.test.cjs`.
- State-matrix visual tests for all eight states.

---

### Phase 6 — Marketplace and order workflows

**Goal:** Unify produce discovery, listing, request, order and delivery.

**Scope**
- Rebuild `market_connect.php`, `category.php`, `produce_details.php`, `add_produce.php`, `my_produce.php`, `my_orders.php`, `seller_orders.php`, `deliveries.php`, `request_delivery.php`, `transport_deliveries.php`.
- Consolidate `buy_product.php` into the single listing-detail flow (route preserved, redirect or alias).
- Standardise order status vocabulary and badges.
- Add text-first produce cards with optional thumbnails.
- Implement filters as chips + bottom sheet on mobile.
- Remove duplicate M-Pesa handler from the active flow (keep file, stop linking).

**Dependencies**
- Phase 3 shell.
- Decision on consolidating duplicate order screens.
- No payment changes.

**Acceptance criteria**
- One clear order path from listing to request.
- Marketplace usable at 360 px with no horizontal scroll.
- Order status is consistent across buyer, seller, transport.
- Payment-locked messaging present.
- Existing marketplace/order tests pass.

**Testing**
- `farmer_profile.test.cjs` (listing ownership), `profile_update.test.cjs` (adjacent), `staging_safety.test.cjs`, plus new order-flow browser tests.
- Concurrency test for `place_order.php`.
- Mobile filter and request flow.

---

### Phase 7 — Stakeholder workspaces

**Goal:** Apply the three workspace templates to all 19 roles without forcing identical dashboards.

**Scope**
- Rebuild the 8 dedicated dashboards (buyer, consumer, transport, researcher, cooperative, finance, extension, veterinary).
- Rebuild the 11 generic stakeholder dashboards on the shared operator/responder/institution templates.
- Rebuild shared workflows: exchange, offers, requests, directory, support requests.
- Rebuild government programme pages.
- Implement role-aware bottom navigation.
- Remove placeholder cards or convert them to honest "planned" notices.

**Dependencies**
- Phase 3 shell.
- Phase 6 marketplace for shared trade surfaces.
- Agreement on the workspace template per role (matrix §5).

**Acceptance criteria**
- All 19 roles render on the shared shell.
- Each role has a primary action within one tap.
- No role sees another role's operational data.
- Planned capabilities are labelled.
- Existing role and access tests pass.

**Testing**
- `feature_access_consistency.test.cjs`, `workspace_layout.test.cjs`, `dashboard_*` tests, `extension_*` tests, `stakeholder_presentation_ui.test.cjs`.
- Role-by-role visual matrix at 360/1280.
- Authorisation spot checks for each role.

---

### Phase 8 — Administration and Staff Access

**Goal:** Make admin and staff workflows efficient, auditable and visibly separate.

**Scope**
- Rebuild `admin_dashboard.php`, `admin_verification.php`, `admin_subscriptions.php`, `admin_categories.php`, legacy `admin.php`.
- Build a verification queue with filters, detail, decision and audit trail.
- Build pricing and category management.
- Rebuild `onboarding.php` staff workspace with clear privileged framing, lock-without-sign-out, and CSV export.
- Remove "Staff Access" from public-looking navigation; place it in a clearly separated area with explanation.
- Add global 403/404/500 experiences.

**Dependencies**
- Phase 2 components.
- Phase 5 subscription admin.
- Security review of staff entry visibility.

**Acceptance criteria**
- Every verification decision is attributable and auditable.
- Staff access remains passphrase + allowlist gated.
- Admin and staff navigation are distinct from stakeholder navigation.
- No admin page is reachable without the allowlist.
- Existing admin/staff tests pass.

**Testing**
- `admin_pricing.test.cjs`, `onboarding_*` tests, `dashboard_admin_browser.cjs`, `db_auth_scope.test.cjs`.
- Attempted access by non-admin roles.
- Audit trail verification.

---

### Phase 9 — Agricultural intelligence

**Goal:** Present climate, soil, crop, disease, budgeting and AI as trustworthy decision support.

**Scope**
- Rebuild `climate.php`, `soil_analysis.php`, `soil_records.php`, `farming_score.php`, `crop_opportunities.php`, `crop_calendar.php`, `disease_helper.php`, `budget_planner.php`, `ai_advisor.php`.
- Standardise provenance labels ("Open-Meteo estimate", "user-entered, unverified", "rule-based estimate").
- Add "why am I seeing this?" explanations.
- Make AI suggestions discrete, dismissible and paired with human escalation.
- Add source, timestamp and confidence language.
- Ensure AI consent copy is clear and translated.

**Dependencies**
- Phase 4 crop data (for personalised guidance).
- Content review for agronomic and AI copy.
- No new external data sources.

**Acceptance criteria**
- No screen presents an estimate as a measurement.
- AI never appears as an instruction or diagnosis.
- Every advice screen offers a human escalation path.
- Existing AI and climate tests pass.

**Testing**
- `ai_*` tests, `climate_*` tests, `agricultural_*` tests, `nvidia_welcome.test.cjs`.
- Content review sign-off.
- Low-bandwidth test (images disabled).

---

### Phase 10 — PWA, offline, i18n and accessibility hardening

**Goal:** Complete the cross-cutting quality bar.

**Scope**
- Expand the service worker's public allowlist only where safe; never cache private pages.
- Implement offline banner, cached-data timestamps and draft preservation.
- Complete Kiswahili translation for all UI strings.
- Accessibility remediation: contrast, focus, labels, live regions, target sizes.
- Add 404/500 and session-expired experiences.
- Performance budget enforcement.

**Dependencies**
- All screen phases.
- Translation review by a Kiswahili speaker.
- Security review of any service-worker change.

**Acceptance criteria**
- WCAG 2.2 AA audit passes for core flows.
- Kiswahili covers 100% of navigation, buttons, errors, empty states and help.
- Offline mode never shows false success and never caches private pages.
- Performance budget met on Slow 3G.
- `pwa.test.cjs` and `pwa_manifest.test.cjs` pass.

**Testing**
- axe-core in CI.
- Manual screen reader and keyboard passes.
- Offline simulation.
- Lighthouse on representative pages.

---

### Phase 11 — Regression, pilot and rollout

**Goal:** Ship safely.

**Scope**
- Full regression suite.
- Staging deployment with TiDB.
- Pilot with a small farmer and stakeholder group.
- Monitor errors, drop-off and support contacts.
- Rollback plan.

**Dependencies**
- Phases 2–10.
- Staging environment verified (TLS, schema, backups).
- Human approval.

**Acceptance criteria**
- All existing 141 tests pass.
- New visual/accessibility suites pass.
- Pilot feedback triaged.
- No payment path activated.
- Rollback rehearsed.

---

## 4. Dependency graph

```
Phase 1 (approval)
   │
   ▼
Phase 2 (design system)
   │
   ├──────────────┬──────────────┬──────────────┐
   ▼              ▼              ▼              ▼
Phase 3        Phase 5        Phase 8        Phase 9 (partial)
(shell/auth)   (subscription) (admin/staff)  (intelligence)
   │              │              │
   ▼              ▼              │
Phase 4 (TRIX) ──┘              │
   │                             │
   ▼                             │
Phase 6 (marketplace) ───────────┤
   │                             │
   ▼                             │
Phase 7 (workspaces) ────────────┘
   │
   ▼
Phase 10 (PWA/i18n/a11y)
   │
   ▼
Phase 11 (pilot/rollout)
```

Critical path: Phase 2 → Phase 3 → Phase 4 (data model) → Phase 6 → Phase 7 → Phase 10 → Phase 11.

---

## 5. Acceptance criteria (programme level)

| Area | Criterion |
| --- | --- |
| Roles | All 19 roles present, documented and functional; no silent merge |
| Staff Access | Separate, privileged, passphrase-gated, never granted by public registration |
| Layers | All five architectural layers visible in navigation and journeys |
| TRIX | Complete blueprint with honest readiness and data contract |
| Responsive | Every core flow completable at 360 px with no horizontal scroll |
| Accessibility | WCAG 2.2 AA for core flows |
| i18n | English and Kiswahili parity for UI strings |
| Performance | Budget met on Slow 3G |
| Security | Auth, CSRF, authorisation, subscription enforcement, PWA cache rules unchanged |
| Payments | Hard lock intact; honest messaging |
| Data honesty | No fabricated statistics, crops, tasks or activity |
| Regression | Existing test suite green |
| Maintainability | Pages consume components; no new inline `<style>` blocks |

---

## 6. Testing strategy

### 6.1 Existing tests (regression gate)

- 141 `test(...)` cases across the `.cjs` suite.
- 59 `*.test.cjs` files use `node:test`; 25 `*_browser.cjs` use `puppeteer-core`; 11 `*_dom.cjs` use `jsdom`.
- Security, schema, subscription, onboarding, AI, PWA and dashboard behaviour.

Run commands (once PHP and Chromium are available):
```
VAYUMA_PHP=php node --test VAYUMA_8/tests/*.test.cjs
VAYUMA_CHROMIUM_PATH=/path/to/chrome node VAYUMA_8/tests/<name>_browser.cjs
node VAYUMA_8/tests/<name>_dom.cjs
```

### 6.2 New test layers

| Layer | Tool | Scope |
| --- | --- | --- |
| Unit | `node:test` | Readiness scoring, blueprint generation, status mapping |
| Component | `node:test` + jsdom | Component rendering and states |
| Browser | Puppeteer | Flows at 360/768/1280 |
| Visual | Screenshot diff | Component gallery and key pages |
| Accessibility | axe-core | Core flows |
| Performance | Lighthouse / WebPageTest | Representative pages on Slow 3G |
| Security | Existing tests + manual | Auth, CSRF, role isolation, PWA cache |
| Data | Isolated DB | Migrations, constraints, rollback |

### 6.3 Test matrix per phase

| Phase | Unit | Browser | Visual | A11y | Security |
| --- | --- | --- | --- | --- | --- |
| 2 | — | — | ✓ | ✓ | — |
| 3 | — | ✓ | ✓ | ✓ | ✓ |
| 4 | ✓ | ✓ | ✓ | ✓ | — |
| 5 | ✓ | ✓ | ✓ | ✓ | ✓ |
| 6 | ✓ | ✓ | ✓ | ✓ | ✓ |
| 7 | — | ✓ | ✓ | ✓ | ✓ |
| 8 | ✓ | ✓ | ✓ | ✓ | ✓ |
| 9 | ✓ | ✓ | ✓ | ✓ | ✓ |
| 10 | — | ✓ | ✓ | ✓ | ✓ |
| 11 | ✓ | ✓ | ✓ | ✓ | ✓ |

---

## 7. Risk assessment

| # | Risk | Likelihood | Impact | Mitigation |
| --- | --- | --- | --- | --- |
| R1 | TRIX data model scope expands beyond control | High | High | Approve the data contract before Phase 4; deliver farm/crop/task only; defer advanced precision features |
| R2 | Visual redesign breaks existing security or role behaviour | Medium | High | Keep server rules untouched; run the full regression suite each phase; security review gate |
| R3 | Subscription enforcement regressions | Medium | High | Reuse existing guard; test every state; no client-side gating |
| R4 | Payments accidentally activated or implied | Low | Critical | Keep `payment_gate.php` unchanged; copy review; no payment buttons |
| R5 | Kiswahili translation incomplete at launch | High | Medium | Treat i18n as a phase deliverable; translation review; no hard-coded English in components |
| R6 | Low-bandwidth performance missed | Medium | High | Budget enforcement; system fonts; text-first cards; no hero imagery |
| R7 | Accessibility regressions | Medium | High | axe-core in CI; manual passes; palette already AA-checked |
| R8 | Visual inconsistency returns through page-level CSS | High | Medium | Component gallery; PR rule banning inline `<style>`; design-system governance |
| R9 | Migration failures on TiDB | Medium | High | Isolated review; no blind application; rollback plan; staging verification |
| R10 | Existing tests depend on current markup | Medium | Medium | Update tests alongside components; never delete a security assertion |
| R11 | Staff Access discoverability vs separation | Medium | Medium | Keep entry visible but clearly separated and explained; passphrase gate unchanged |
| R12 | Scope creep into a frontend framework | Low | Medium | Written technical assessment required; default to vanilla |
| R13 | Staging environment not representative | Medium | Medium | Verify TLS, schema, backups, sessions and uploads before pilot |
| R14 | User research absent before visual lock | High | Medium | Run the recommended interviews before Phase 4 sign-off; treat personas as hypotheses |

---

## 8. Definition of done (per phase)

A phase is done when:
1. Scope implemented and reviewed.
2. Acceptance criteria met.
3. Existing and new tests pass.
4. Accessibility check passes.
5. Responsive check at 360/768/1280 passes.
6. Kiswahili strings present for new UI.
7. No new inline `<style>` blocks.
8. Security review signed off.
9. Documentation updated.
10. No payment path activated and no role removed.

---

## 9. Metrics to watch after rollout

| Metric | Target direction |
| --- | --- |
| Registration completion rate | Up |
| Time to first meaningful farmer action | Down |
| Profile completion rate by role | Up |
| Marketplace request completion rate | Up |
| Support contacts about navigation | Down |
| Payment-lock confusion contacts | Down |
| Mobile bounce rate | Down |
| Page weight / load time on 3G | Down |
| Accessibility defects | Down |
| Error rate (5xx) | Flat or down |

---

## 10. Out of scope for the redesign programme

- Activating payments or building a new payment gateway.
- Building satellite mapping, sensor integrations or precision-agriculture hardware features.
- Adding new stakeholder roles.
- Replacing PHP with another backend.
- Introducing a SPA framework without a separate technical assessment.
- Redesigning the USSD/SMS protocol beyond terminology consistency.
- Migrating production data.

---

## 11. Recommended next milestone

**Phase 2 — Design System Foundation**, preceded by:
1. Human approval of this Phase 1 package.
2. A short decision record confirming:
   - action green `#087D42` and dark surface `#0F5132`;
   - font strategy (system stack recommended);
   - navigation model (4 + More bottom nav, 264 px desktop sidebar);
   - TRIX data contract and the honest interim readiness rule;
   - whether `buy_product.php` is consolidated into the listing-detail flow;
   - whether the login form gains CSRF protection.

Do not begin Phase 2 until these decisions are recorded and the Phase 1 documents are approved.
