# VAYUMA Master Project — Sandbox Ready

This is the consolidated VAYUMA build through the M-Pesa Daraja Sandbox stage.

## Included
- 19 VAYUMA account roles with protected routing, including Strategic Partner.
- Monthly subscriptions with database-managed stakeholder pricing, M-Pesa checkout, receipts and access gating.
- Dedicated onboarding/profile pages for the 10 stakeholder roles that previously shared a generic page.
- Dedicated stakeholder dashboards for those 10 roles.
- Stakeholder directory, offers and request/connection workflow.
- Farmer produce marketplace integration remains in place.
- Marketplace buyer eligibility expanded for relevant business roles.
- Delivery request workflow foundation for customers and transport providers.
- Verification/admin foundation.
- M-Pesa payment schema aligned with the callback code, including receipt and callback timestamps.
- Existing Daraja STK Push flow retained.

## Database setup order
Run the numbered migrations in order in the TiDB Cloud SQL Editor (or phpMyAdmin) against the application database, as needed:
1. `database/migrations/stakeholder_profiles.sql`
2. `database/migrations/orders_marketplace.sql` (only if marketplace columns are not already present)
3. `database/migrations/stakeholder_offers.sql`
4. `database/migrations/delivery_workflow.sql`
5. `database/migrations/mpesa_payments.sql`
6. `database/migrations/subscriptions.sql`
7. `database/migrations/identity_and_onboarding.sql` (signup identity columns, onboarding tables)
8. `database/migrations/farms_core.sql` (farms, farm locations, farm crops, farm activities, onboarding progress)
9. `database/migrations/subscription_commercial_core.sql` (suspended status, trial days, price history, provider events, negotiated agreements, entitlement rules, audit log)
10. `database/migrations/password_recovery.sql` (optional — password reset; superseded by step 28)
11. `database/migrations/agronomy_intelligence_core.sql` (knowledge base, scheduling rules, farm calendar, weather cache, recommendations, notifications — idempotent, includes sourced seed data)
12. `database/migrations/farmer_identity_and_monthly_access.sql` (encrypted farmer ID column, monthly dashboard-day access)
13. `database/migrations/profile_onboarding_tables.sql` (onboarding profile tables)
14. `database/migrations/categories.sql` (marketplace produce categories)
15. `database/migrations/saved_items.sql` (saved produce items)
16. `database/migrations/bank_payments.sql` (bank transfer payment verification)
17. `database/migrations/subscription_manual_trial.sql` (trial state fields for the current one-time billing model; use instead of `subscription_trial_paybill.sql`, which also creates retired direct-Paybill tables)
18. `database/migrations/funnel_measurement.sql` (optional — privacy-respecting daily funnel counters; aggregate only, no user data)
19. `database/migrations/ai_intelligence_core.sql` (Phase 7 AI foundation — event queue, metadata request log, notification preferences, recommendation lifecycle widening; REQUIRED for AI operational intelligence)
20. `database/migrations/ai_answer_feedback.sql` (Phase 7 — persists in-chat helpful/not-helpful ratings; optional)
21. `database/migrations/ai_chat_uploads.sql` (Phase 7 — tracks farmer-attached crop photos for vision-assisted advice; required for image attach)
22. `database/migrations/farm_daily_plan.sql` (farm setup column hardening, notification types for setup/checklist/agenda reminders, and the personalised daily checklist tables; idempotent — required for Today's checklist)
22. `database/migrations/farm_objectives.sql` (Phase 7 UX — farmer-owned season objectives tracker)
23. `database/migrations/marketplace_bulletins.sql` (Phase 7 UX — admin/staff marketplace bulletins + farmer alerts)
24. `database/migrations/2026_11_ai_preferences_weather_triggers.sql` (farmer AI preferences, free farm weather cache, backend AI triggers, acknowledged AI suggestion log, `farm_locations.region_code`, `farm_notifications.action_url` and the `ai_alert` notification type; idempotent — required for AI Preferences and the dashboard AI Suggestions & Alerts card)
25. `database/migrations/2026_12_notification_center.sql` (notification centre: `farm_notifications.dismissed_at`, the header-badge inbox index and the `order_new`, `order_accepted`, `order_rejected` and `setup_reminder` notification types; idempotent — required for dismissing notifications, marketplace order notices and smart setup reminders. Before it runs, dismiss falls back to mark-as-read and those types are not stored)
26. `database/migrations/2026_12_kenya_admin_units.sql` (official Kenyan location catalogue: all 47 counties, 290 constituencies stored as sub-counties and 1,450 IEBC wards; idempotent, and existing ids are never changed. Recommended: the app also tops up the catalogue on its own the first time a location list loads (`lib/admin_units_seed.php`), so farm setup stops falling back to manual entry even before this runs)
27. `database/migrations/2026_12_staff_account_admin.sql` (Staff Access → Accounts: test-account flags, admin notes, the account admin audit log and the admin-passphrase attempt limit; idempotent. Required for the admin actions. Without it the Accounts list stays read-only)
28. `database/migrations/2026_12_password_reset_tokens.sql` (email password reset: single-use hashed tokens with `used_at`, `email_snapshot` and `request_ip`, plus the request-limit table; idempotent. It replaces the old one-row-per-user `password_reset_tokens` table if found. Required before turning on password reset. See "Email password reset (Brevo)")
29. `database/migrations/2026_12_weather_locations_and_events.sql` (dashboard Today hub: `user_weather_locations` for extra saved weather places and `user_calendar_events` for events added from the date strip and calendar drawer; idempotent. Required for adding weather locations and calendar events. Before it runs, the hub still shows farm weather, the forecast and the date strip)
30. `database/migrations/2026_12_setup_wizard_sync.sql` (persisted setup lifecycle and immediate dashboard checklist sync; idempotent. Required for the setup-complete gate, setup wizard and sync-dependent profile sections. The consolidated `tidb_farmer_dashboard_weather_community.sql` bundle includes both this migration and `identity_and_onboarding.sql`)
31. **Onboarding repair shortcut:** `database/migrations/2026_12_onboarding_repair.sql` is a standalone, copy-paste-ready TiDB script combining the required identity/claim, farm-setup, intelligence-base and setup-sync schema. Use it instead of steps 7, 8, 30 and the intelligence-base portion of the dashboard bundle when repairing an existing VAYUMA database. It finishes with verification queries and does not delete data.
32. `database/migrations/2026_12_farmer_stage_community_marketplace.sql` (farmer lifecycle stages, buyer requests, commodity prices and the base farmer community circles/posts)
33. `database/migrations/2026_12_community_posts_repair.sql` (converges legacy community post tables to the shape used by Community; run before the community media migration)
34. `database/migrations/2026_12_value_chain_community.sql` (community categories/visibility, follows, comments and direct inquiries)
35. `database/migrations/2026_12_community_media_profiles.sql` (community post media and richer member profiles)
36. `database/migrations/2026_12_community_social.sql` (opt-in member presence and post reactions)
37. `database/migrations/2026_12_otp_codes.sql` (email one-time codes for account registration and password recovery: hashed, single-use, time-limited codes plus the per-hour request limit; idempotent. Required for the email OTP screens — see \"Email OTP (Brevo)\")
38. `database/migrations/2026_12_trial_61_days.sql` (the free plan becomes 61 free days for every new paid-category account, and raises already-claimed free plans to 61 days from their claim date for accounts that can still sign in; idempotent and forward-only. Strongly recommended — the billing engine also reconciles lazily if it has not run)
39. `database/migrations/2026_12_staff_locations_weather.sql` (staff onboarding captures the full Kenyan location — county → sub-county → ward — plus optional GPS, and every record edit is logged in `onboarding_record_events`; adds centroid coordinates to `administrative_units` for ward-level Open-Meteo weather. Idempotent. Strongly recommended — without it the Staff Access intake still works but keeps county-only locations and county-level weather)
40. `database/migrations/2026_12_kalro_soil_practices.sql` (KALRO-aligned soil intelligence and day-to-day practice knowledge for ALL Kenyan cultivations — soil testing/pH, organic matter, conservation agriculture, water conservation, scouting/weed/spray/irrigation/postharvest/records practice, dairy and poultry routine, kitchen-garden and climate-smart sets — with full provenance metadata in `agro_knowledge_records`. Idempotent. Feeds the weather page soil-intelligence panel, the Intelligence screen and VAYUMA TRIX AI retrieval; rollback: `2026_12_kalro_soil_practices_rollback.sql`)
41. `database/migrations/zz_notification_type_parity.sql` (Notification type parity — `farm_notifications.type` widened to all 28 types the app can write, so no `INSERT IGNORE` silently drops a notification. Applied LAST on purpose: the guide above runs in `sort()` order and several older files `MODIFY COLUMN type ENUM(...)` with fixed lists, which replaces rather than extends the column. Guarded by `information_schema`, idempotent, no DROP.)

All migrations are idempotent (`CREATE TABLE IF NOT EXISTS` / `ADD COLUMN IF NOT EXISTS`), so re-running them is safe. **Step 9 and step 12 are REQUIRED for the subscription and trial flow** — without `subscription_commercial_core.sql`, the subscription page cannot load plans and trials cannot be claimed.

The M-Pesa migration is designed to add the missing callback fields to an existing `payments` table rather than replacing your existing payment records.

## M-Pesa Sandbox
- `config/mpesa.php` supports environment variables and local sandbox configuration.
- Never publish consumer secret or passkey values.
- Daraja must be able to reach `mpesa_callback.php` through a public HTTPS callback URL.
- Localhost alone cannot receive the Safaricom callback.
- The browser does not mark an order as paid; the callback does.

## Admin verification
Set `VAYUMA_ADMIN_USER_IDS` in the PHP/Apache environment to the numeric user IDs that should access `admin.php`, for example `1,7`.

## Onboarding and Staff Access
Staff onboarding and account claiming are separate features. Apply migrations 7, 8, 26 and 30 (or the documented onboarding-repair shortcut where appropriate), then configure the Render environment. The checked-in `render.yaml` enables both workflows; staff access still requires the passphrase and onboarding tables below:

```
VAYUMA_STAFF_ONBOARD_KEY=<a long staff passphrase>
VAYUMA_ONBOARDING_PHONES=0712345678,0723456789   # optional additional staff allowlist
VAYUMA_FARMER_ID_KEY=<stable base64-encoded 32-byte key>
VAYUMA_ONBOARDING_ENABLED=1                       # enable only with claiming enabled
VAYUMA_CLAIM_ENABLED=1
```

- Staff Access requires a signed-in account **and** the staff passphrase. When `VAYUMA_ONBOARDING_PHONES` is set, the signed-in account's current phone must also be allowed; explicit site admins in `VAYUMA_ADMIN_USER_IDS` are trusted. The older `VAYUMA_ONBOARDING_ALLOWED_PHONES` and `VAYUMA_STAFF_ONBOARD_PHONES` names remain aliases, but new deployments should use `VAYUMA_ONBOARDING_PHONES` everywhere.
- **Who sees the "Staff Access" entry, and what actually protects it** (2026-12-22 user
  order: *"i just need Staff Access visible on all User accounts since its already passphrase
  protected — not Staff can not login if it does not match"*). `includes/header_user_menu.php`
  renders the entry for **every signed-in account**, unconditionally; it is a doorway, not a
  permission. Access is decided entirely inside `onboarding.php`: the `VAYUMA_STAFF_ONBOARD_KEY`
  passphrase first (5 wrong attempts per account per 15 minutes, counted in the
  `onboarding_unlock_limits` table so it cannot be reset by switching devices), then — only when
  `VAYUMA_ONBOARDING_PHONES` is set — the phone currently stored on that account, and site admins
  in `VAYUMA_ADMIN_USER_IDS` are always trusted. An account that passes the passphrase but fails
  the phone list gets a dedicated 403 screen naming those two settings, instead of a dead-end.
  Deliberately **not** changed by this: the separate `Staff Accounts` menu entry still requires a
  live staff unlock in that session, portal links are still absent from the top bar and all shared
  sidebars, and `users.is_staff = 1` still means only the subscription exemption
  (`lib/subscription_lib.php`) — it never grants staff access. The unlock state lives in the PHP
  session, so it is dropped by every redeploy, restart or free-tier spin-down and never carries to
  another device: staff must re-enter the passphrase there. That is why the menu entry is no longer
  tied to session state — before this change it disappeared from colleagues' phones and read as a
  broken deployment.

- Claiming requires **both** flags. The farmer enters the enrolled phone and National ID and sets an email and password for sign-in; the claim flow does not send SMS and needs no SMS-provider credentials. Five incorrect National ID attempts lock the claim. With either feature flag off, claim CTAs and claim actions stay disabled; staff intake itself is not disabled by these claiming flags.
- Without a valid `VAYUMA_FARMER_ID_KEY` (or before the ID-storage column migration is applied), IDs are never stored in plaintext. Staff and farmers can still save the rest of onboarding; claiming and ID correction stay unavailable until the key/schema is configured. The profile page explains this instead of failing the whole setup.
- If the location seed has not run, staff county entry uses the validated 47-county catalogue. Detailed sub-county/ward choices still require the official location migration/seed.
- The conversational onboarding flow completes its saved progress with a CSRF-protected POST. When migration 30 is present, that same transaction also stamps the persisted setup lifecycle and synchronizes the dashboard. Without it, the conversational flow still finishes and the legacy dashboard remains available.
- `health.php` stays database-independent for liveness. `health.php?check=db` checks connectivity only. `health.php?check=onboarding` returns generic staff/claim readiness without exposing credentials or schema details; use it after changing environment variables or applying migrations.

## Staff Access account admin
Staff Access → **Accounts** (`staff_accounts.php`) lists every registered account and marks each one as self-registered, staff-enrolled (claimed a staff record), staff, test, deactivated or setup-unfinished. Unlocked staff can view it read-only.

To turn on the admin actions (edit details, change category, deactivate/reactivate, test flag, notes, permanent deletion of test accounts), set a separate passphrase in **Render → Environment**:

```
VAYUMA_STAFF_ADMIN_KEY=<a long passphrase, different from VAYUMA_STAFF_ONBOARD_KEY>
```

Then run migration 27. Admin tools ask for this passphrase after the normal staff unlock (5 attempts per 15 minutes) and lock again after 30 minutes without activity. Every change is written to `account_admin_audit`. A deactivated person is signed out everywhere and cannot sign in or reset their password until reactivated. Accounts in `VAYUMA_ADMIN_USER_IDS` and your own account cannot be deactivated or deleted from here. Deletion is limited to accounts marked as test accounts with no payments, orders or staff records.

## Email password reset (Brevo)
"Forgot password?" on the sign-in page emails a one-time link using the Brevo transactional template **2** (it must contain `{{ params.reset_url }}`). Set these in **Render → Environment**, then run migration 28:

```
VAYUMA_PASSWORD_RESET_ENABLED=1
BREVO_API_KEY=<Brevo API v3 key>
BREVO_RESET_TEMPLATE_ID=2            # optional, defaults to 2
VAYUMA_PUBLIC_URL=https://<your-domain>   # optional on Render (RENDER_EXTERNAL_URL is used)
BREVO_SENDER_EMAIL=<verified sender>      # used by inline OTP; also used by notices
```

Links expire after 45 minutes and work once. Requesting a new link voids older ones. The page always shows the same neutral message, so it never reveals whether an email is registered. Deactivated accounts receive no link, cannot use one, and are never reactivated by a reset. In Brevo, turn **click tracking off** for this template so the link is not rewritten. The token is kept in the URL fragment (`#token=`), which browsers do not send to servers.

Email-verification codes for registration and password recovery also use Brevo. For inline OTP mail, `BREVO_SENDER_EMAIL` (or legacy `BREVO_FROM_EMAIL`) must be an address verified in Brevo; a generated `no-reply@your-domain` address is not automatically verified. Alternatively, configure `BREVO_OTP_TEMPLATE_ID` with a verified sender on that Brevo template and set `VAYUMA_PUBLIC_URL`. Use **Admin → Database Setup → Email delivery** to send reset and OTP diagnostics; inspect the displayed Brevo response if either fails.

## Paystack payments configuration (required for checkout)

Payments are gated by `includes/payment_gate.php`. **Setting the two keys is not enough**: twelve
`PAYSTACK_*`/`PAYMENTS_ENABLED` variables plus `APP_ENV` decide whether a member can pay, and one
missing value silently removes every pay button from the storefront while the member-facing screens
say only "temporarily unavailable". Twenty-two call sites go through the gate, so all of checkout
disappears at once rather than half working. `PAYSTACK_SETUP.md` and
`PAYSTACK_PRODUCTION_READINESS.md` cover the account-side steps; this section is the environment
contract.

```
APP_ENV=production                       # production | staging | development | local | test
PAYSTACK_ENV=live                        # must be live iff APP_ENV=production, otherwise test
PAYSTACK_SECRET_KEY=sk_live_...          # server-side; hosted checkout needs no public key
PAYSTACK_PUBLIC_KEY=pk_live_...          # optional; if set it must match PAYSTACK_ENV
PAYSTACK_WEBHOOK_SECRET=...              # optional; enables signed webhook verification
PAYSTACK_CURRENCY=KES                    # anything else fails the gate closed
PAYSTACK_CAPABILITIES_CONFIRMED=1        # set once, after Paystack confirms the account
PAYSTACK_CHECKOUT_CHANNELS=card,mobile_money,bank
PAYSTACK_SUBSCRIPTION_CALLBACK_URL=https://<domain>/paystack_subscription_return.php
PAYSTACK_MARKETPLACE_CALLBACK_URL=https://<domain>/api/market/paystack_return.php
PAYSTACK_WEBHOOK_URL=https://<domain>/paystack_webhook.php
PAYSTACK_MARKETPLACE_FEE_BPS=299         # integer 0-3000; 299 = 2.99% in production, 200 on staging
PAYMENTS_ENABLED=1                       # kill switch for NEW checkouts, separate from the checks above
```

Constraints that actually bite, in the order the report checks them:

1. `APP_ENV` must be one of the five recognised values. Unset it and `config/paystack.php` throws at
   load, which takes the Paystack client with it.
2. `PAYSTACK_ENV` must equal `live` in production and `test` everywhere else. A `sk_test_` key on a
   production host fails `secret_key_mode_prefix`; so does a `sk_live_` key on staging.
3. `PAYSTACK_CHECKOUT_CHANNELS` must be non-empty and every name must be one of
   `card, bank, ussd, mobile_money, qr, bank_account, paylater`.
4. All three callback/webhook URLs must parse as `https:` URLs with a host. An `http://` value fails
   all three of `subscription_callback_https`, `marketplace_callback_https` and `webhook_url_https`.
5. `PAYSTACK_MARKETPLACE_FEE_BPS` must be a plain integer within 0-3000. Blank, `2.5%`, negative or
   out-of-range all return null and fail `marketplace_fee_bps_valid`.
6. `PAYMENTS_ENABLED=1` is a separate gate. With the other twelve correct, `ready` is true and
   `processing` is false: existing webhooks and returns keep reconciling payments already made, but no
   new checkout can be started. That is intentional — pause sales without losing reconciliation.
7. `PAYSTACK_WEBHOOK_SECRET` and `PAYSTACK_PUBLIC_KEY` are the only optional entries.
   `lib/paystack_webhook_security.php` refuses a modern signed header when no webhook secret is
   configured, and falls back to verifying with the API secret.

### Verifying payments configuration

- **Staff Access → Control Room → Subscriptions tab** shows the readiness block: the state
  (enabled / switched off / blocked), the `PAYMENTS_ENABLED` gate, and the **names** of the failing
  checks with a one-line description each. It never renders a key, a key prefix, a callback URL or a
  fee amount — the page is browser-cached and ends up in support screenshots.
- `GET /health.php?check=payments` returns the same verdict as JSON for monitoring, value-free.
- Changes take effect on the next request; no redeploy is needed once the variables exist in Render.

If every check passes and a member still cannot pay, the fault is not configuration: check the
Paystack account state (live-mode activation, currency enablement, processor holds) instead.

## Subscription lifecycle scheduling (required)
Expiry must not depend on users visiting the dashboard. Schedule the lifecycle processor with cron (or an equivalent scheduler):

```
# every 5 minutes — expires subscriptions and trials whose deadline passed
*/5 * * * * /usr/bin/php /path/to/vayuma/cron/subscription_tick.php >> /path/to/logs/subscription_tick.log 2>&1

# every 15 minutes — farm calendar lifecycle: due statuses, notifications, weather checks
*/15 * * * * /usr/bin/php /path/to/vayuma/cron/farm_calendar_tick.php >> /path/to/logs/farm_calendar_tick.log 2>&1

# daily at 05:30 EAT — builds each farm's checklist and sends the morning checklist / agenda reminder
30 5 * * * /usr/bin/php /path/to/vayuma/cron/daily_plan_tick.php --network >> /path/to/logs/daily_plan_tick.log 2>&1

# hourly — backend AI triggers from each farmer's saved preferences and REGISTERED farm location
# (never live GPS); free Open-Meteo forecast (≤ 4 s, 45-minute shared cache, seasonal fallback);
# deduplicated by context hash with a 6–12 h cooldown; add --no-ai for rule-based advice only
15 * * * * /usr/bin/php /path/to/vayuma/cron/ai_triggers_tick.php --network >> /path/to/logs/ai_triggers_tick.log 2>&1
```

There is no unauthenticated web endpoint; where cron is unavailable, an administrator can run the same audited check from Admin → Subscriptions & Pricing ("Run lifecycle check now").

## Farmer National ID encryption (required for farmer registration)
Farmer profiles store the National ID encrypted, never in plaintext. Before farmer registration can save an ID, set a stable base64-encoded 32-byte secret in the PHP/Apache environment:

```
php -r "echo base64_encode(random_bytes(32));"   # generate once
# then set VAYUMA_FARMER_ID_KEY to that value in your environment
```

Keep the key backed up separately from the database. Losing or changing it makes previously saved IDs unreadable. If it is missing, farmer onboarding still completes — the National ID simply is not stored (never in plaintext) and identity features stay unavailable until the key is configured and the member adds their ID.

## First run
1. Extract this project into your XAMPP `htdocs` folder.
2. Confirm Apache and MySQL are running.
3. Confirm `config/db.php` points to `vayuma_db`.
4. Apply the required migrations above.
5. Set `VAYUMA_ADMIN_USER_IDS` and `VAYUMA_FARMER_ID_KEY` in the environment.
6. Open `index.php`.
7. Test the full farmer flow: registration → category selection (farmer-first) → guided farm setup → personal details → subscription page (claim the 30-day free access) → farmer dashboard.
8. Test marketplace → order → accept → payment.
8. When ready for M-Pesa, configure a public HTTPS callback URL and test Daraja Sandbox.
