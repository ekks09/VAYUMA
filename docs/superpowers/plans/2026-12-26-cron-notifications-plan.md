# Cron + Intelligence Notification Plan

**Date:** 2026-12-26  
**Status:** Approved — implement now  
**Constraint:** Free options only. No paid Render Cron add-on, no extra Render service.

## Goal
Run VAYUMA's CLI cron jobs on Render (which has no native cron daemon on Blueprints) via free external scheduling hitting protected HTTP endpoints, and wire Intelligence Engine nudges into the live notification bell so AI insights surface as real red-bell alerts.

## Architecture

| Component | Free Option | How |
|-----------|-------------|-----|
| Scheduler | GitHub Actions `schedule` | `*/15 * * * *` cron triggers `curl` to protected endpoints |
| Cron endpoints | `VAYUMA_8/vayuma/api/cron/*.php` | Each wraps a CLI cron file, validates `X-CRON-SECRET`, runs the logic, returns JSON |
| Auth | `VAYUMA_CRON_SECRET` env var | `hash_equals()` comparison on `X-CRON-SECRET` header; no secret in repo |
| Intelligence → Bell | `vayuma_intel_push_nudge_notifications()` | High-priority nudges (priority_rank ≤ 30) pushed via `vayuma_notification_push()` with type `ai_insight` → red bell |

## Files to Create

| File | Purpose |
|------|---------|
| `vayuma/api/cron/ai_triggers.php` | Wrap `cron/ai_triggers_tick.php` |
| `vayuma/api/cron/reminders_digests.php` | Wrap `cron/process_reminders_and_digests.php` |
| `vayuma/api/cron/farm_calendar.php` | Wrap `cron/farm_calendar_tick.php` |
| `vayuma/api/cron/daily_plan.php` | Wrap `cron/daily_plan_tick.php` |
| `vayuma/api/cron/subscription_tick.php` | Wrap `cron/subscription_tick.php` |
| `vayuma/api/cron/paystack_reconcile.php` | Wrap `cron/paystack_marketplace_reconcile.php` |
| `vayuma/api/cron/community_feed.php` | Wrap `cron/refresh_community_feed.php` |
| `vayuma/api/cron/.htaccess` | Deny directory listing |
| `.github/workflows/cron.yml` | GitHub Actions scheduled workflow |

## Files to Modify

| File | Change |
|------|--------|
| `vayuma/lib/farm_intelligence.php` | Add `vayuma_intel_push_nudge_notifications()` |
| `vayuma/api/farm_intelligence.php` | Add `notify` action to push pending nudges as notifications |
| `vayuma/config/env.example.php` | Document `VAYUMA_CRON_SECRET` and `VAYUMA_APP_URL` |

## Global Constraints
- Free options only — no paid Render services
- No secrets committed — `VAYUMA_CRON_SECRET` is env-only
- All endpoints fail closed: missing/invalid secret → 401/503, no secret values echoed
- Idempotent — underlying cron jobs already use dedupe keys; HTTP retry is safe
- `php -l` unavailable in this shell — verification by careful code review only

## Acceptance Criteria
- [ ] Each cron endpoint returns JSON `{"ok": true, ...}` with correct secret
- [ ] Each cron endpoint returns 401 with wrong/missing secret
- [ ] Intelligence nudges with priority ≤ 30 create `farm_notifications` rows (type `ai_insight`, red bell)
- [ ] GitHub Actions workflow triggers on schedule and on manual dispatch
- [ ] `VAYUMA_CRON_SECRET` and `VAYUMA_APP_URL` documented in env.example.php
- [ ] No secret values in any committed file