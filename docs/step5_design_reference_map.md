# VAYUMA — Step 5 Design Reference Map

How real-product interaction patterns were studied and adapted to VAYUMA's existing
PHP/HTML/CSS architecture during the Workspace & Operational Services consolidation.
Patterns are adapted, never copied; no third-party branding or assets are used.

## 1. Linear (linear.app) — task management clarity

**Pattern studied:** tight status systems (coloured label + text, never colour alone),
one obvious primary action per view, keyboard-free progressive disclosure.

**Adapted to:** Farm Calendar agenda and dashboard priorities — statuses derive
centrally and always render a text label with the colour; each priority row leads to
its actual destination; consequential actions (skip/cancel) require explicit
confirmation rather than hidden menus.

## 2. Shopify Admin — marketplace operations

**Pattern studied:** consistent list/table treatments for orders, listings and
enquiries; counts surfaced in navigation; operational queues on the admin home.

**Adapted to:** the staff hub (`admin_dashboard.php`) now shows real pending-work
queues (verification counts it already had, plus knowledge-review and
negotiated-approval counts queried live), with links into the existing consoles;
buyer navigation keeps Marketplace/Orders/Deliveries as primary destinations exactly
because that is the buyer's operational spine.

## 3. Stripe Dashboard — status communication

**Pattern studied:** calm neutral surfaces, restrained accent use, precise
timestamps/freshness on every important number.

**Adapted to:** weather surfaces (freshness + attribution + precision badge),
subscription status rendering, and the notification centre's unread treatment —
green reserved for primary actions and positive states, neutral surfaces elsewhere.

## 4. Notion — progressive disclosure / workspace nav

**Pattern studied:** secondary destinations live behind an intentional "More"
surface rather than permanent clutter; contextual content near the object.

**Adapted to:** the mobile bottom navigation carries exactly five role-specific
primary destinations; all secondary services and tools (weather, notifications,
climate, soil, crop calendar, disease helper, farming score, marketplace, AI,
subscription) open in a **bottom sheet** from a "More" item. Activity explanations
and sources render with the activity (calendar detail card), not on a separate page.

## 5. Material Design 3 / Apple HIG — mobile navigation & sheets

**Patterns studied:** bottom navigation with clear active states and touch targets
≥44px; bottom sheets for secondary interactions with accessible dismissal;
safe-area handling; restrained motion with reduced-motion respect.

**Adapted to:** `includes/mobile_bottom_nav.php` + `frontend/css/mobile-app.css`
(floating glass bar with solid fallback, safe-area insets, `prefers-reduced-motion`),
no-JS-safe `<details>` bottom sheets with backdrop tap/Escape dismissal.

## 6. Sproot (field officers in Kenya) / OneFarm / Faarm — agricultural field reality

**Patterns studied:** mobile-first operational flows tolerant of unreliable
networks; farm overview → priorities → records hierarchy; role-specific workspaces
(field officer ≠ farmer ≠ buyer).

**Adapted to:** honest offline states and server-authoritative data everywhere
(no fabricated metrics when records are missing); the dashboard hierarchy
(priorities → weather → recommendations → records); role-aware navigation maps in
`includes/workspace_nav.php` so a buyer, extension officer, cooperative or farmer
each sees their own five primary destinations from ONE shared definition.

## 7. Clerk Organizations — role-oriented access concepts

**Pattern studied:** membership/role determines what a workspace shows, while
permissions stay server-enforced.

**Adapted to:** navigation visibility is data (`workspace_nav`), never
authorisation — every destination and state change keeps its existing server-side
role checks (19 roles unchanged, `role_routes.php` untouched as the source of truth).
