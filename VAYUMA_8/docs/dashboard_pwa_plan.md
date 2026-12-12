# Farmer Dashboard PWA redesign — defect plan (2026-12-12)

Master spec: user prompt "VAYUMA TRIX — Farmer Dashboard Redesign: MASTER AGENT PROMPT".
Columns: Defect → file(s) → fix. Verified column is filled in `docs/dashboard_pwa_report.md`.

| ID  | Files | Fix |
|-----|-------|-----|
| D01 | includes/dashboard_command.php, frontend/js/ai-chat.js, farmer_dashboard.php, assets/css/dashboard-pwa.css | Delete both FABs on the dashboard (suppress `.vayuma-ai-fab` + remove `dck-fab`); AI lives in header sparkles + card Ask-AI buttons; centre nav `+` opens quick-add sheet |
| D02 | frontend/css/brand-system.css, mobile-app.css, assets/css/vayuma-ui.css | Show bottom-nav text labels (un-hide `.m-nav__label`), padding ≥112px+safe-area, fix the horizontal overflow source (forecast row) |
| D03 | repo-wide entity grep | `&amp;` audit — raw constants, single `e()`/`$h` escape at output |
| D04 | assets/css/vayuma-tokens.css + literal font-family sites | One family: `--font` (Inter stack); `--font-sans`/`--font-mono` alias it; mono counters → `font-variant-numeric: tabular-nums` |
| D05 | farmer_dashboard.php | Remove repeated `fd_overview_kicker` eyebrows |
| D06 | farmer_dashboard.php markup | Flatten nested surfaces in hero/money/tip (max 2 levels) |
| D07 | assets/css/farmer-dashboard.css, farmer-dashboard-redesign.css | Kill blur/backdrop-filter/radial vignette on the dashboard |
| D08 | includes/header_user_menu.php, farmer_dashboard.php | Staff Access topbar only for staff (avatar-menu link stays) |
| D09 | farmer_dashboard.php | One consolidated status row (setup/account chips merged) |
| D10 | farmer_dashboard.php + dashboard_command.php | One entry per destination: farm row replaces View my farms + View all farms; single ledger link; one export row |
| D11 | farmer_dashboard.php | Financials in ONE money card (already rows card; remove any remaining duplicates) |
| D12 | assets/css/four-zone-overview.css | Stat-tile arrows removed with the strip; rows card has no in-tile arrows |
| D13 | farmer_dashboard.php money card | No orphan half tiles — grid spans full width |
| D14 | farmer_dashboard.php money card | Zero-records → empty state (no KES 0 tiles) |
| D15 | lib/weather service + cache layer | Forecast keyed by Africa/Nairobi date; request `timezone=Africa/Nairobi`; drop past days |
| D16 | farmer_dashboard.php weather zone | Forecast = 3-col grid, no horizontal scroll |
| D17 | weather advisory renderer | Expired advisory times rewritten ("Rain expected today") |
| D18 | assets/css/four-zone-overview.css | Spray advisory contrast ≥4.5:1 |
| D19 | farmer_dashboard.php weather zone | Soil-moisture tile spans full width |
| D20 | farmer_dashboard.php + libs | One task source for focus/checklist/next-actions |
| D21 | farmer_dashboard.php | Remove duplicate accordion row |
| D22 | assets/css/daily-plan.css + markup | Badge nowrap (done) + badges on own line, titles clamp not truncate |
| D23 | assets/js/daily-plan.js | Delete behind chevron details + Undo snackbar |
| D24 | assets/css/daily-plan.css, assets/js/daily-plan.js | Visible progress track, single font counter, fading status line |
| D25 | lib/farm_daily_plan.php | Human dates ("Sat, 26 Dec") in AI suggestion |
| D26 | dashboard_command.php digest | Keep only real agronomy rows (≤3), drop marketing bullets + filter chips |
| D27 | farmer_dashboard.php | Delete small side-by-side crop cards (dck-tiles stay as selector? no — single crop set in Active Farm Progress) |
| D28 | lib/farmer_hub_intelligence.php icon map | Maize → wheat/corn glyph, beans → sprout/bean glyph |
| D29 | lib farmer stage progress fn | Segments AND label from one `cropProgress()` |
| D30 | lib/farmer_hub_intelligence.php | "Day N since planting" instead of DAP |
| D31 | farmer_dashboard.php crop cards | Same anatomy every crop (milestones line for all) |
| D32 | assets/css | Crop quick-actions ≥44px targets |
| D33 | farmer_dashboard.php + assets/js | Calendar month nav, task dots, no clipping |
| D34 | farmer_dashboard.php tip card | "Why it matters today" as details/summary control |
| D35 | assets/css | Tip footer buttons equal width (1fr 1fr) |
| D36 | farmer_dashboard.php activity list | De-dupe, header Log button 44px, no title-in-body repeat |
| D37 | assets/css/dashboard-pwa.css | Inputs 16px on dashboard forms |
| D38 | assets/css/dashboard-pwa.css | Tap targets ≥44px (chevrons, ✕ → moved into details) |
| D39 | money/weather renderers | Status by word+icon, not colour alone (+/− signs) |
| D40 | assets/css | No gradients/blur/heavy shadows on dashboard surfaces |

Phases (commits): 1 foundations+bugs → 2 shell → 3 IA+money → 4 weather/tasks/crops → 5 calendar/tip/activity/reports+a11y → 6 tests+report.
Pin conflicts resolved per established pattern: `2026-12-12 master-spec` override + rationale in each touched test.
