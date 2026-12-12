# VAYUMA Smart Farm Log — Farmer-Aware Model (2026-12-11)

## Why

The old logging method was a set of long forms (activity, task, expense,
harvest) with dozens of input fields, no money logging in the log flow, no
season awareness, and no link to the intelligence engine. Farmers could not
keep up with their farm details through it. This document specifies the
replacement: one smart, farmer-aware logging model tied to Kenyan planting
and harvesting times, sourced from KALRO crop science, and powered by an
explicit data-analysis layer.

## 1. Logging surface

- The floating/elevated dock + button is removed as a floating element. The
  **third dock button (centre)** carries a clean + icon sized to the panel
  and opens the log sheet. Sheet actions open the smart flows on
  `farm_log.php` (`?type=activity|money|harvest|livestock|note`).
- `farm_log.php` is the single logging hub:
  - **Season path card** — where the farm is in the long season, current
    milestone, and one-tap "log this" prompts.
  - **Compact quick-log flows** — 2-3 fields each, smart defaults (today's
    date, active crop, suggested category from the season stage). Never a
    wall of inputs.
  - **Money flow** — Expense or Income, amount, category chips; writes the
    journal AND the real expense ledger (`vayuma_expense_save`), then shows
    instant spend feedback.
  - **KALRO crop picker** — every crop option comes from the KALRO catalog;
    planting-window advice is shown inline (in-window / early / late /
    off-season guidance).
  - **Spend analysis + personal strip** — computed by the analysis layer.

## 2. Data model (`2026_12_farm_log_model.sql`)

- `crop_catalog_kalro` — KALRO-sourced crop/variety reference: crop, variety,
  agro-ecological zones, planting months, days to maturity, harvest months.
- `farm_log_entries` — the unified journal: farm, user, optional farm_crops
  link, entry_type (`activity|expense|income|harvest|livestock|input|note`),
  title, amount_kes, quantity, unit, category, notes, happened_on.
- Legacy logging tables (`farm_activities`, `farmer_daily_tasks`, …) stay as
  **read-compatibility stores** for the dashboard/calendar/AI stack; every
  write now flows through the journal (dual-write) and a backfill migrates
  history. A later cleanup migration can drop them once those surfaces are
  ported.

## 3. Data analysis model and methods (`lib/farm_data_analysis.php`)

Pure, testable primitives — this is the analysis backbone:

| method | model | use |
| --- | --- | --- |
| `vayuma_da_mean/median/stddev` | descriptive statistics | spend + yield baselines |
| `vayuma_da_trend_slope` | ordinary least squares on (x,y) | monthly spend/activity trend |
| `vayuma_da_breakdown` | category totals + share % | where money goes |
| `vayuma_da_monthly_series` | bucketed time series | season-over-season comparison |
| `vayuma_da_anomaly_flags` | z-score threshold (|z| > 1.5) | unusual expense alerts |
| `vayuma_da_window_fit` | calendar-window distance scoring 0-100 | planting/harvest alignment |
| `vayuma_da_per_acre` | ratio estimator | cost per acre, yield per acre |
| `vayuma_da_progress` | elapsed / total interval | season progress % |

## 4. Season intelligence (`lib/farm_season_engine.php`)

- `vayuma_se_aez_for_county()` — county to agro-ecological zone (highland /
  midland / semi-arid / coastal) heuristic for Kenya.
- `vayuma_se_window_fit()` — KALRO planting window vs today, per zone:
  in-window, early (advice: wait / stagger), late (advice: fast-maturing
  variety), off-season (advice: irrigated / next window date).
- `vayuma_se_season_path()` — milestone timeline (land prep, planting,
  emergence, top-dress, flowering, grain fill, harvest) from planting date +
  KALRO days-to-maturity; current milestone + progress via `vayuma_da_progress`.
- `vayuma_se_next_actions()` — scored prompts from stage window + journal
  gaps (money not logged, no scouting note, harvest window near).
- `vayuma_se_personal_profile()` — objective inference from the journal +
  expenses (dominant crops by share, cost behaviour by z-scores, season
  alignment score) producing plain-language guidance.
- `vayuma_se_spending_insights()` — cost/acre, breakdown, trend slope,
  anomaly flags for the hub card.

## 5. Kenyan season calendar (model defaults)

- **Long rains**: plant Mar–May, harvest Jul–Sep (highland maize/beans).
- **Short rains**: plant Oct–Dec, harvest Jan–Mar.
- **Coastal/irrigated**: two to three windows; rice/sweet potato year-round
  under irrigation. Per-crop windows live in `crop_catalog_kalro` and are the
  single source of truth; the engine never hard-codes a crop window.

## 6. Phasing

1. Shipped now: catalog + journal + analysis + engine + hub + dock entry.
2. Next: port dashboard/calendar task surfaces onto the journal, then drop
   the legacy tables via a cleanup migration.
3. Next: wire `vayuma_agro_next_actions` to consume the journal feeds for
   the AI advisor context.
