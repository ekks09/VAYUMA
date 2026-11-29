# VAYUMA — Build Step 1 Implementation Record

Platform foundation, public welcome experiences and complete farmer onboarding.
Scope: reuse-first, additive, no business logic destroyed. Stack unchanged (PHP/MySQL–TiDB).

## Reused (unchanged, verified working)

| Area | What | Notes |
|---|---|---|
| Auth | `auth/register_process.php`, `auth/login.php`, `auth/logout.php`, CSRF, sessions | Existing secure flow kept; web + PWA share it |
| Roles | `role.php` (farmer-first redesign, prior step), `auth/save_role.php`, `includes/role_routes.php` | 19 roles intact; privileged roles never exposed publicly |
| Location data | `administrative_units` tables (`database/migrations/phase1_location_foundation.sql`), `api/location_options.php` | Authoritative county → sub-county → ward catalogue, cascading selects |
| Design system | `frontend/css/tokens.css` (`--va-*`), `assets/css/brand.css`, brand assets | All new UI consumes the same tokens |
| PWA core | `includes/pwa.php`, `manifest.json`, `sw.js` (strict public allowlist, offline.html), install JS | Extended, not replaced |

## Added

| File | Purpose |
|---|---|
| `database/migrations/farms_core.sql` | `farms`, `farm_locations`, `farm_crops`, `farm_activities`, `farmer_onboarding_progress` (TiDB-safe, re-runnable) |
| `includes/farm_setup_catalogue.php` | Controlled crop/livestock catalogue, land tenure, plantation types, unit options, static 47-county fallback (Constitution of Kenya 2010), validators |
| `farm_setup.php` | Farmer onboarding wizard: welcome + 4 steps + review, multi-farm list, resume |
| `auth/save_farm_step.php` | Per-step handler: CSRF, ownership checks, idempotent upserts, transactional crop replace, progress flags |
| `frontend/js/farm-setup.js` | Cascading location selects (manual fallback), conditional perennial/seasonal fields, secondary-crop cap |
| `frontend/css/farm-setup.css` | Wizard UI on shared tokens |
| `pwa_welcome.php` | 4-slide first-launch introduction (Safaricom-style pattern): swipe, skip, keyboard, dots, aria-live, safe-areas, resume, replay |
| `start.php` | PWA `start_url` router: logged-in → workspace; standalone + not onboarded → introduction; browser → public site |
| `welcome.php` (replaced) | Public web landing: nav, hero, about, capabilities (live features linked; future labelled), grouped ecosystem, how-it-works, honest footer |
| `assets/css/landing.css` | Landing styles |
| `assets/images/landing/*`, `assets/images/pwa/*` | AI-generated agricultural photography (WebP + JPG), **no humans** — see `vayuma/assets/images/README.md` |

## Modified

| File | Change |
|---|---|
| `manifest.json` / `manifest.webmanifest` | `start_url` → `./start.php`; app shortcuts (Farm setup, Market) |
| `sw.js` | Cache bumped v20; farm-setup CSS/JS, landing CSS and the 5 public images allowlisted (public assets only; no authed pages cached) |
| `includes/pwa.php` | Manifest link version bumped (`brand-3`) |
| `auth/save_role.php` | First-time farmer selection now routes into guided farm setup |
| `farmer_dashboard.php` | "Finish setting up your farm" banner until wizard completed |
| `profile.php` | Adds "Farms & farm setup" and "Replay app introduction" links |

## Deliberate decisions

- **Manual location fallback is labelled**, never presented as a verified lookup; verified path validates the county→sub-county→ward chain server-side against `administrative_units`.
- **National ID stays in account identity** (`profile_setup.php`), surfaced as a checklist chip in the wizard welcome — the wizard is about *farms*, the ID is about the *account* (policy from the earlier onboarding rules).
- **`farm_activities` ships as structure only**; the activities UI belongs to the future TRIX workspace modules.
- **Offline**: service worker still caches only public assets + offline fallback; private dashboards, wizard steps and API responses are never cached. Draft persistence is server-side (per-step), so resume works across devices.
