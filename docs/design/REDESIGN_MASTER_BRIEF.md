# VAYUMA — Redesign Master Brief

> Phase 1 deliverable. Discovery and design direction only.
> No application source, CSS, JavaScript, routes, database schema or dependencies were changed.

| Field | Value |
| --- | --- |
| Product | VAYUMA TRIX AGRITECH INNOVATIONS KENYA |
| Platform | PHP 8.3 + MySQL/TiDB, Apache, vanilla HTML/CSS/JS, PWA |
| Scope | Whole product: public, identity, onboarding, farmer, stakeholder, commercial, marketplace, administration, agricultural intelligence |
| Roles | 19 stakeholder roles + separate privileged Staff Access |
| Document status | Proposal for human review |
| Date | 2026-11-29 |

---

## 1. Product design direction

VAYUMA should read as **one operating platform for Kenyan agriculture**, not as 139 loosely related PHP pages. The redesign unifies the experience around five architectural layers and makes each layer feel like part of the same product:

1. **Identity & Account Management** — who you are, how you sign in, how your account is protected.
2. **Onboarding & Configuration** — choosing a category, completing a role profile, setting up a farm, verification.
3. **Commercial & Subscription Engine** — plans, trials, access state, receipts, administration of pricing.
4. **Workspace & Operational Services** — the day-to-day work surface: dashboards, marketplace, orders, delivery, exchange, requests, programmes, field visits.
5. **Agricultural Intelligence** — climate, soil, crop guidance, disease assistance, budgeting, AI support.

The visual and interaction language must be **calm, agricultural and operational**. It should feel closer to a well-run farm office than to a generic SaaS admin template: clear records, honest status, strong actions, restrained colour, and information that survives a weak connection.

### Product positioning statement

> VAYUMA is the operating platform where Kenyan farmers, buyers, service providers and institutions manage agricultural work, trade and advice in one trusted place.

### What "mature platform" means here

- A user can tell, within five seconds, **where they are, what state their account is in, and what to do next**.
- Every number on a screen is real, sourced and explainable.
- The same action looks and behaves the same way on every role.
- A farmer on a KES 8,000 Android phone gets a first-class experience, not a squeezed desktop one.
- When data is missing, the product says so and offers the next step. It never invents activity.

---

## 2. Target users

### 2.1 Primary user groups

| Group | Who they are | Digital reality | Core need |
| --- | --- | --- | --- |
| Smallholder farmers | 0.5–10 acre producers, often cooperative members | Shared or low-end Android, intermittent data, mixed literacy, comfortable with WhatsApp and M-Pesa | Know what to do on the farm this week, sell produce, get trustworthy advice |
| Buyers and consumers | Individual and business buyers | Smartphone-first, urban and peri-urban | Find real produce, request quantities, track orders |
| Cooperatives and aggregators | Member organisations, produce aggregation | Desktop and smartphone, moderate digital confidence | Manage members, collective produce and market access |
| Service providers | Transport, input suppliers, warehouses, manufacturers, retailers, agri-service providers, vets, extension officers | Mixed devices, field use, often sunlight and gloves | Receive requests, respond, publish capacity or services |
| Institutions | Financial institutions, insurers, government, NGOs, researchers, strategic partners | Desktop-first, formal processes | Publish programmes, verify stakeholders, reach farmers credibly |
| VAYUMA staff | Administrators, verification staff, onboarding staff | Desktop | Verify accounts, manage pricing, onboard farmers, audit decisions |

### 2.2 Accessibility and literacy spectrum

The design must work for:
- a farmer who reads slowly and prefers Kiswahili;
- a cooperative clerk on a laptop with a stable connection;
- a government officer who needs an auditable record;
- a field agent onboarding several farmers in one visit.

Design decisions therefore favour **plain language, visible labels, large touch targets, progressive disclosure and recognisable patterns** over density and cleverness.

### 2.3 Non-users / anti-personas

- A user who wants a generic social feed. VAYUMA is an operating platform, not a social network.
- A user who expects automated financial transactions today. Payments are intentionally locked and the UI must say so plainly.
- An administrator who expects public registration to grant admin rights. It never does.

---

## 3. UX principles

These principles are the decision rules for the whole redesign.

### P1 — Truth before decoration
Every metric, badge and progress indicator must be traceable to real data or an explicit user action. If the data does not exist, show an honest empty state with the next step. No fabricated statistics, no dummy crops, no fake weather, no invented activity.

### P2 — One platform, many workspaces
All 19 roles share the same shell, navigation grammar, components and tone. Role differences appear in **content and actions**, not in a different design language. A stakeholder should be able to move between roles and still recognise the product.

### P3 — The next action is always obvious
Each screen has one primary action and a small number of secondary actions. The primary action is visually dominant, keyboard reachable and labelled with a verb ("Add produce", "Request delivery", "Confirm attendance").

### P4 — Mobile-first, not mobile-forced
Layouts are designed at 360 px first. Desktop gains columns, not complexity. No horizontal scrolling for core tasks. Touch targets are at least 44 × 44 px. Body text is 16 px minimum.

### P5 — Low-bandwidth by default
Pages should be usable on a slow 3G connection. Prefer text and system icons over photography. Lazy-load images. Avoid heavy background video, large hero imagery and web-font blocking. Show explicit offline and sync states.

### P6 — Familiar over novel
Use patterns people already know from WhatsApp, M-Pesa and common Android apps: bottom navigation, clear back behaviour, large primary buttons, simple lists, visible confirmation. Novel interaction is a cost, not a feature.

### P7 — Progressive disclosure
Show the essential first. Put advanced filters, secondary fields and rarely used tools behind "More", expandable sections or secondary screens. Do not present 15 navigation items at once.

### P8 — Language is part of the interface
English and Kiswahili are first-class. Navigation, empty states, errors, buttons and form help must be translatable. Never hard-code English inside a component that a Kiswahili user will see.

### P9 — Respect the user's work
Never lose a form draft, never discard a partially completed profile, never force a re-login unnecessarily, and never make a farmer re-enter data the platform already has.

### P10 — Security is visible, not theatrical
Explain why data is requested when it matters (phone verification, external AI processing, staff access). Do not weaken authentication, CSRF, authorisation, subscription enforcement or PWA cache rules to make a screen prettier.

### P11 — Agricultural rhythm
The product follows the season: land preparation, planting, growth, harvest. Dates, weather and tasks are presented in the order a farmer experiences them. Advice arrives at the right time, not as a generic feed.

### P12 — AI is an adviser, not an authority
AI output is labelled as guidance, separated from verified data, and always paired with a path to a qualified human (extension officer, vet, admin). It never looks like an instruction or a diagnosis.

---

## 4. Brand direction

### 4.1 What to keep

The existing VAYUMA green identity is the strongest brand asset. It signals agriculture, trust and Kenya. Keep:
- a deep agricultural green as the primary action colour;
- a light green surface tint for positive and selected states;
- a warm gold accent for attention and highlights;
- a near-white green-tinted background;
- the shield/app icon and the "VAYUMA TRIX · AGRITECH INNOVATIONS KENYA" lockup.

### 4.2 What to fix

The codebase currently contains **three competing greens** and **two token files**:

| Source | Primary green | Notes |
| --- | --- | --- |
| Brief / `design-tokens.css` | `#087d42` | Unused token file, but matches the stated brand |
| Active `frontend/css/tokens.css` | `#0F5132` | What most pages actually use |
| `manifest.json` theme | `#144e32` | PWA chrome |
| `assets/css/style.css` | `#063b24` → `#087a42` → `#0b9b54` | Splash gradient, hard-coded |

The redesign must collapse these into **one authoritative palette** (see `DESIGN_SYSTEM_SPECIFICATION.md`). The recommended anchor is `#087D42` because it matches the stated brand, passes AA on white (5.22:1), and reads as agricultural rather than corporate.

### 4.3 Brand personality

| Trait | Expression |
| --- | --- |
| Trustworthy | Honest states, clear provenance, visible verification |
| Grounded | Earthy green, warm gold, paper-like surfaces, no neon |
| Capable | Dense but organised operational data, not decorative dashboards |
| Kenyan | Local counties, crops, languages, KES pricing, M-Pesa awareness |
| Human | Plain language, farmer names, local place references, no jargon |

### 4.4 What to avoid

- Glassmorphism, blurred photo heroes, gradient text, neon accents.
- Emoji used as navigation or status icons.
- Oversized rounded cards and floating pill clusters.
- Decorative charts with no decision behind them.
- Stock photography of perfect farms used as filler.
- Generic "Welcome back, User" dashboards with no operational content.

---

## 5. Experience goals

### 5.1 Product-level goals

| Goal | Measure of success |
| --- | --- |
| Coherent platform | All 19 roles use the same shell, tokens and component set; no page defines its own primary colour |
| Honest dashboards | Zero fabricated metrics; every stat is either live, explicitly unavailable, or an empty state |
| Fast first use | A new farmer reaches a meaningful next action in under 3 minutes on a mid-range Android phone |
| Operational clarity | A user can find the primary task for their role within one screen and one tap |
| Mobile parity | Every core workflow is completable at 360 px with no horizontal scroll |
| Low bandwidth | Core pages render useful content without images or web fonts; offline fallback is clear |
| Trust | Verification, subscription and payment states are unambiguous and consistent across pages |
| Maintainability | New pages are built from documented components, not new inline `<style>` blocks |

### 5.2 Layer-level goals

**Identity & Account**
- One recognisable sign-in and registration experience.
- Clear recovery path and clear session-expiry behaviour.
- Staff Access visibly separate from public registration.

**Onboarding & Configuration**
- A guided, resumable role setup.
- Farmer farm setup treated as the foundation of the whole farmer experience.
- Verification status always visible and explainable.

**Commercial & Subscription**
- Plan, trial, access and payment states explained in plain language.
- Payment lock stated honestly, never disguised as a broken button.
- Receipts and history readable without finance knowledge.

**Workspace & Operational Services**
- Role-specific dashboards that share structure but differ in purpose.
- Marketplace, orders, delivery and requests presented as connected workflows.
- Admin work organised around decisions, not database tables.

**Agricultural Intelligence**
- Climate, soil, crop and disease tools framed as decision support with sources and limits.
- AI visibly an assistant, with human escalation.

### 5.3 What "done" looks like for the redesign

A user of any role can:
1. understand what VAYUMA is and whether it is for them;
2. create an account and choose a category without confusion;
3. complete the information their role needs, and resume later;
4. understand their subscription/access state;
5. reach their workspace and complete the main task for their role;
6. find help, advice and a human when needed;
7. use the product on a phone, on a weak connection, in English or Kiswahili.

---

## 6. Guardrails and non-goals

### 6.1 Non-negotiable guardrails

- Do not remove, rename or silently merge any of the 19 roles.
- Staff Access remains a separate privileged system with its own passphrase and allowlist.
- Public registration never grants administrative privileges.
- Existing authentication, server-side authorisation, CSRF, session security, subscription enforcement, routes, API contracts and PWA cache restrictions are preserved.
- Payments remain locked; the redesign must not imply they work.
- No new frontend framework, build tool or runtime dependency in this phase.

### 6.2 Non-goals for Phase 1

- Implementing screens, components, CSS or JavaScript.
- Changing routes, controllers, database schema or migrations.
- Designing new payment mechanics.
- Adding new agricultural data sources.
- Replacing PHP or introducing a SPA framework.

### 6.3 Known constraints from the current build

- The farmer domain has **no farm, crop, planting-date or task entities**. The TRIX dashboard blueprint therefore defines a data contract and an honest interim state (see `SCREEN_AND_WORKFLOW_BLUEPRINT.md`).
- The active token file and the manifest disagree on green; the design system resolves this.
- 68 PHP pages embed their own `<style>` block; the component system must absorb these.
- The product uses a hand-built SVG sprite (60 symbols) plus emoji in places; the redesign standardises on the sprite and retires emoji from navigation/status.
- Inter is declared but never loaded; most devices fall back to system sans.

---

## 7. Document map

| Document | Purpose |
| --- | --- |
| `CURRENT_UI_INVENTORY.md` | What exists today: pages, routes, roles, components, problems |
| `DESIGN_REFERENCE_RESEARCH.md` | Reference analysis and what to adapt, with access limitations |
| `DESIGN_SYSTEM_SPECIFICATION.md` | Tokens, type, layout, components, states, accessibility |
| `STAKEHOLDER_WORKSPACE_MATRIX.md` | All 19 roles: objectives, onboarding, dashboard, permissions |
| `SCREEN_AND_WORKFLOW_BLUEPRINT.md` | Navigation, screen hierarchy, journeys, responsive and state behaviour |
| `REDESIGN_IMPLEMENTATION_ROADMAP.md` | Sequence, dependencies, acceptance criteria, tests, risks |
