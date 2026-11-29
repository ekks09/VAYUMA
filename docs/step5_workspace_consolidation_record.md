# VAYUMA — Step 5 Workspace & Operational Services Consolidation Record

## Baseline (recorded before changes)

- Branch `arena/e0c452cf-vayuma`, working tree **clean** at commit `4a86141` (Steps 1–4 + mobile redesign).
- Existing tests: `tests/step2_tests.php`, `step3_tests.php`, `step4_tests.php` (pure + read-only DB phases).
- Migration mechanism: idempotent SQL files in `database/migrations/` (no schema changes were required this step).
- PWA: manifest standalone, service worker `vayuma-public-v23` (public-asset cache only).
- Inspection findings: 19 role dashboards exist with server-side role checks; buyer/others use real data sections; `admin_dashboard.php` is the allow-listed staff hub; a mobile bottom nav existed only on farmer pages; the calendar already serves as the single task system (no competing checklist store existed, so none was created).

## What changed

### 1. Shared role-aware navigation (one definition, every shell)
- **`includes/workspace_nav.php`** (new): `vayuma_workspace_nav(role)` returns exactly five primary destinations + a secondary "more" set per role (farmer and buyer have bespoke maps; extension has resources/support links; all other roles use the shared operational spine built from `role_routes.php`). Every href is verified to exist on disk by tests.
- **`includes/mobile_bottom_nav.php`**: now consumes the shared definition and adds a **"More" bottom sheet** (no-JS-safe `<details>`) carrying all secondary services and farmer tools — nothing essential is hidden behind unexplained icons; secondary links are labelled.
- Wired into: all seven farmer workspace pages + profile (already carried the nav; now get the More sheet) and **buyer, cooperative, extension officer, and researcher dashboards** (role-aware nav + mobile CSS/JS). Other roles inherit the same map — wiring a remaining dashboard is a one-line include.
- Mobile: `fw-subnav` becomes a horizontally scrollable chip row on phones (no more multi-row wrap).

### 2. Staff Access portal (admin_dashboard.php)
- Real **operations queues**: knowledge records pending review (counted live, links to the console's pending filter) and negotiated memberships awaiting approval (counted live, links to subscriptions) alongside the existing verification stats.
- Emoji icon removed (brand rule) and replaced with the SVG system; staff sidebar now includes Knowledge Base and Scheduling Rules consoles. Access remains `is_vayuma_admin()` allow-list on every staff page.

### 3. Bug fix / data integrity (regression-tested)
- **`lib/farm_notifications.php`**: `vayuma_notification_push()` read `affected_rows` **before** `execute()`, so the duplicate-detection result was unreliable (cron notification counts could mis-report; dedupe itself was enforced by the DB). Fixed: result derives from post-execute state. Regression test asserts the source order and that no pre-execute read remains.

### 4. PWA
- Service worker bumped to `vayuma-public-v24`; `mobile-app.css` / `mobile-ui.js` cache-busted (`?v=2`). No changes to caching rules, offline fallback, onboarding, or manifest.

### 5. Checklists & notifications consolidation decisions
- **Checklists**: the farm calendar remains the single task/checklist store (deterministic rules generate the entries; farmers act on them); the dashboard carries the completeness checklist. No second task system was created (per the no-duplication rule).
- **Notifications**: the Step 5 notification centre remains the single in-app surface; the mobile "More" sheet now exposes it beside weather and the operational tools.

## Tests
`php tests/step5_tests.php` — pure: per-role nav shape (exactly 5 primary, valid hrefs/icons), **dead-link regression (every nav target must exist on disk)**, icon-symbol existence, notification-bug source regression, wiring assertions, no-emoji check. `--with-db`: read-only verification that the staff queue queries run. All pure tests verified via machine logic-port during development.

## Deliberately not done
- No second dashboards/tables/services; no framework introduction; no destructive migrations; no production data changes; nothing pushed to `main`.
- Remaining stakeholder dashboards (transport, supplier, manufacturer, etc.) keep their working desktop shells and inherit the shared nav map — wiring them is incremental and can follow in a later pass.
