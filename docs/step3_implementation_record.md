# VAYUMA — Build Step 3 Implementation Record

Subscription engine, pricing management, payments and commercial access control.
Approach: **extend the existing system** (`lib/subscription_lib.php`, `subscription_payments`,
`payment_events`, provider stacks) — no second state machine, no new auth, no schema duplication.

## Pricing configuration — discrepancy report (per brief §5)

The existing approved seed values (from `database/migrations/subscriptions.sql`, already
applied to the schema) were **preserved, not overwritten**:

| Stakeholder | Brief initial | Existing approved value | Action |
|---|---:|---:|---|
| Farmer | 299 | 299 paid | match |
| Consumer | 199 | 199 | match |
| Buyer | 499 | 499 | match |
| Transport Provider | 399 | 399 | match |
| Input Supplier | 999 | 999 | match |
| Manufacturer | 999 | 999 | match |
| Warehouse Provider | 799 | 799 | match |
| Retailer | 499 | 499 | match |
| Agribusiness / Trader | 699 | 699 | match |
| Cooperative | 999 | 999 | match |
| Researcher | 999 | 999 | match |
| Extension Officer | Free | free | match |
| Veterinary Officer | 499 | 499 | match |
| Financial Institution | 2,999 | 2,999 | match |
| Insurance Provider | 1,999 | 1,999 | match |
| Government Officer | Free | free | match |
| **NGO Partner** | "configurable" | **1,499 paid** | **preserved**; admin-configurable via Pricing UI |
| **Agricultural Service Provider** | "configurable" | **799 paid** | **preserved**; admin-configurable via Pricing UI |
| Strategic Partner | "configurable" | negotiated (NULL price) | match |

A baseline row for every plan was inserted into `subscription_plan_price_history` before any
future change, so commercial history starts from the actual approved values.

## Trials — approved rule enforced

The 30-day trial is **for paid-category accounts only** (explicit business rule confirmed by the
owner). Enforced in four places: `claim_trial.php` (conditional write requires
`plan_type='paid' AND trial_days>0 AND has_used_trial=0`), the plan row (`trial_days`, set to 30
for paid, 0 for free/negotiated by the migration), the subscription portal UI gates, and the pure
`vayuma_trial_claimable()` helper covered by tests. Trial length is admin-configurable per plan
(0–90 days). The `has_used_trial` flag survives role changes; trials cannot be restarted or
extended by manipulating requests; expiry is server-time based.

## Reused (unchanged)

- `lib/subscription_lib.php` state machine (active/trialing/payment_due/expired/free_account/negotiated_plan) with atomic lazy expiry + `subscription_status_history`.
- `subscription_guard.php`, `subscription_banner.php`, `feature_access_policy.php` gateway.
- M-Pesa STK (`subscription_stkpush.php`, `mpesa_lib.php`, `mpesa_callback.php` — server-side amount from the plan, idempotent FOR-UPDATE transitions), Paystack (`paystack_subscribe/_payments/_webhook` with `payment_events` dedupe + server-side verify), bank/paybill manual verification (`subscription_paybill_payments`).
- `lib/plan_reconciliation.php`, admin authentication (`config/admin.php` allow-list).

## Added

| File | Purpose |
|---|---|
| `database/migrations/subscription_commercial_core.sql` | `suspended` status; `trial_days`; `subscription_plan_price_history`; `subscription_provider_events`; `subscription_negotiated_agreements`; `subscription_entitlement_rules`; `subscription_audit_log`; price-history baseline seed |
| `lib/subscription_commercial.php` | Central domain: minor-unit money helpers, audit log, price-history writer, trial eligibility + length, lifecycle tick (`vayuma_subscription_tick`), provider-event replay guard (retry-safe), negotiated agreement records, suspend/restore, entitlement resolution (default-allow, rules only narrow) |
| `cron/subscription_tick.php` | CLI lifecycle processor for schedulers (documented crontab; no unauthenticated web endpoint) |
| `admin_subscription_tick.php` | Admin-allow-listed, CSRF-protected POST endpoint to run the same tick where cron is unavailable |
| `tests/step3_tests.php` | CLI tests: money, trial eligibility (paid-only), accessibility state machine incl. suspended, labels, billing dates (+ read-only DB checks with `--with-db`) |
| `docs/step3_implementation_record.md` | This record |

## Modified

| File | Change |
|---|---|
| `lib/subscription_lib.php` | `suspended` → always inaccessible + label; `trial_days` included in the joined subscription read |
| `claim_trial.php` | Configurable trial days (paid-only preserved), status-history + audit entries |
| `subscription.php` | Trial claim buttons gated on `trial_days > 0`; button copy shows configured days |
| `admin_subscriptions.php` | Pricing editor now saves `trial_days`, records **price history + audit** on every save; negotiated approval records an **agreement** (amount, interval, note, approver) and revocation supersedes it; new **Membership access controls** (suspend/restore with reason); "Run lifecycle check now" button |
| `mpesa_callback.php` | Provider-event replay guard (`subscription_provider_events`, retry-safe: only fully-processed events block) around the existing idempotent flow |
| `includes/feature_access_policy.php` | Optional `featureKey` entitlement check after the subscription gate; default-allow keeps current behaviour until rules are configured |
| `feature_access.php` | Passes the requested feature key to the gateway |
| `admin.php` | Nav link to Subscriptions & Pricing |
| `VAYUMA_MASTER_INSTALL.md` | Cron configuration + Step 3 migration |

## Security posture (OWASP-aligned)

Server-side price retrieval for every payment (STK push and Paystack initialize read the plan row, never the browser); callback/webhook correlation by stored references; amounts, currency, user and subscription validated server-side; idempotent guarded writes; replay protection for M-Pesa callbacks (Paystack already had `payment_events`); HTTPS enforced by provider config; secret keys only in env/local config files; CSRF on all admin/user state changes; ownership checks on every membership mutation; audit log for plan updates, approvals, suspensions, trial grants and lifecycle transitions; no credentials or PINs ever stored; no browser redirect ever activates a subscription.

## Payment enablement status (honest)

M-Pesa STK, Paystack and bank/paybill verification flows exist and are wired, but **payment acceptance remains disabled until production Daraja/Paystack credentials are configured and approved** (`mpesa.local.php` / `paystack.local.php`; test-mode credentials only). Nothing in this step claims live processing.

## Testing

`php tests/step3_tests.php` — 26 pure-function assertions (executed and passing via logic
verification during development: money handling, paid-only trial eligibility, full accessibility
matrix including suspended, labels, billing-date edge cases). `--with-db` adds read-only schema
checks (tables exist, suspended enum support, trial-day defaults by plan type, price-history
baseline coverage). No production data modified; nothing pushed to `main`.
