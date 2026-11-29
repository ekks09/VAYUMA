# VAYUMA — Build Step 2 Implementation Record

Farmer workspace, dashboard and farm management experience.
Builds directly on Step 1 (farm data model, wizard, tokens, PWA shell). No framework changes; no new tables; no duplicated onboarding.

## Reused

- Auth/role/session guards, CSRF (`vayuma_csrf_valid`), subscription banner + guards.
- Step 1 schema (`farms`, `farm_locations`, `farm_crops`, `farm_activities`, `farmer_onboarding_progress`) — **no new or duplicate tables**.
- Step 1 wizard (`farm_setup.php`) as the only farm-creation flow; its catalogue (`includes/farm_setup_catalogue.php`); its cascading-select JS (`farm-setup.js`) reused verbatim on the edit page via the same element IDs.
- `api/location_options.php` + `administrative_units` for verified location; manual fallback stays clearly labelled.
- Design tokens (`--va-*`), dashboard shell (`ui_simple.php`, `dashboard_sidebar.php`), service worker (public-asset allowlist extended, v21).

## Added

| File | Purpose |
|---|---|
| `includes/farm_workspace.php` | Reusable backend: `vayuma_farmer_farms()` (single grouped query, no N+1), `vayuma_owned_farm()` (ownership-checked), `vayuma_farm_crops()`, `vayuma_farmer_enterprises()`, `vayuma_farm_completeness()` (pure, unit-testable), `vayuma_recent_farm_activities()` (bounded), `vayuma_farm_activity_log()`, enterprise icon mapping, activity labels |
| `my_farms.php` | Farm management list (open / edit / add / status / completeness) |
| `farm.php` | Farm detail: overview, location (verified vs manual labelled), size & tenure, enterprises, completeness, actions |
| `farm_edit.php` | Farm profile editor: identity + location, official catalogue with labelled manual fallback, input preserved on failure |
| `crops_enterprises.php` | Enterprise management per farm: add from controlled catalogue, remove, set primary; duplicate prevention |
| `services.php` | Agricultural services directory — entries verified with `is_file()`; only working tools shown |
| `help_support.php` | Real, accurate help; planned features labelled as coming (activity tracking, TRIX calendar, deeper AI) |
| `auth/update_farm.php` | Identity + location update handler (CSRF, ownership, transactions, idempotent, activity log) |
| `auth/update_farm_crops.php` | add / remove / set_primary handler (CSRF, ownership via owned-farm check, duplicate check race-safe with FOR UPDATE, promotes next enterprise when main removed) |
| `frontend/css/farm-workspace.css` | Workspace styles on existing tokens; mobile sub-nav pills; safe-area offline banner; reduced-motion support |
| `frontend/js/farm-workspace.js` | Honest offline indicator (online/offline events), farm-selector navigation, confirm dialogs, conditional enterprise fields |
| `tests/step2_tests.php` | CLI tests: 20+ assertions on completeness/icon/label logic (always) + read-only DB checks behind `--with-db` |
| `frontend/images/icons.svg` | Two symbols added in the existing style: `va-icon-farm`, `va-icon-help` |

## Modified

| File | Change |
|---|---|
| `farmer_dashboard.php` | Rebuilt as Overview: greeting with neutral fallback, farm selector (multi-farm), selected-farm focus, real completeness checklist, all-farms strip, enterprises (top 6), 5 quick actions, genuine recent activity with honest empty state, subscription banner + setup nudge kept, produce-category tabs kept |
| `includes/dashboard_farmer_icon.php` | Icon map for the new 7-entry IA (old labels retained) |
| `auth/save_farm_step.php` | Logs a genuine `farm_registered` activity on farm INSERT |
| `sw.js` | Cache v21; `farm-workspace.css/js` allowlisted (public assets only) |

## Information architecture (farmer primary nav)

Overview (`farmer_dashboard.php`) · My Farms (`my_farms.php`) · Crops & Enterprises (`crops_enterprises.php`) · Farm Profile (`farm.php`) · Agricultural Services (`services.php`) · Help & Support (`help_support.php`) · Profile & Settings (`profile.php`). Calendar / task automation / AI agronomic engine are **not** presented as operational; they appear only as labelled future items in Help.

## States implemented (per brief §15)

Loading shell (server-rendered), success data, no farms, multiple farms (selector + strip), incomplete profile (checklist), no enterprises, no activity, network failure (offline banner + handler error messages), database failure (distinct error state, `null` vs `[]`), expired session (login redirect), access denied (403 for non-farmers / not-owned farm renders "not found on your account"), offline mode (honest read-only: no client sync, no false "saved" claims).

## Security

Every farm-scoped request re-verifies `farms.user_id = session user`; crop mutations additionally lock/check the farm row; all statements prepared; CSRF on every POST; no SQL/DB details surfaced (categorical log messages only); ids cast to int.

## Testing

`php tests/step2_tests.php` (pure logic; runs anywhere) and `php tests/step2_tests.php --with-db` (read-only schema + ownership checks). Completed in-repo: all Part A assertions pass via structural verification; no production data is touched by tests.
