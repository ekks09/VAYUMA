# Paystack integration — implementation and safe rollout

This guide describes the payment code, selected billing rules, database migrations, and deployment controls. Payment processing is opt-in in every environment: `PAYMENTS_ENABLED` must be exactly `1`, in addition to complete mode-matched configuration and valid public HTTPS callbacks/webhook. Production requires explicit `APP_ENV=production` plus `PAYSTACK_ENV=live`; all non-production environments require explicit Test Mode. Missing or mismatched mode and incomplete configuration fail closed. `PAYMENTS_ENABLED=0` disables new transaction initialization while valid configuration remains available for existing verification/webhook/refund reconciliation. See `PAYSTACK_PRODUCTION_READINESS.md` for the Render Live Mode runbook. This workspace cannot independently verify a deployed database, merchant settings, seller settlement readiness, or reconciliation evidence.

## Confirmed product rules

- **Subscriptions:** one-time payment for a configured billing term (monthly, quarterly, biannually, or annually). No Paystack subscription plan, recurring authorization, or automatic renewal is created. Members must start a fresh payment to renew.
- **Marketplace:** buyer is charged when placing the order. A separate Paystack split transaction is created per order/seller, including for multi-seller carts; hosted checkouts run sequentially.
- **Marketplace commission:** VAYUMA platform fee is the explicitly configured `PAYSTACK_MARKETPLACE_FEE_BPS` (staging 2%, production 2.99%) of the order total, rounded to the nearest KES cent. Paystack processing fees are separate and must be confirmed from sandbox settlement reports before launch.
- **Refund behavior:** seller decline or buyer/seller cancellation of a paid order requests a full Paystack refund. The order remains `refund_pending` until a signed provider event confirms the refund. Ambiguous requests are not retried automatically; they require reconciliation.
- **Seller settlement:** each seller must have a Paystack subaccount that has been independently verified by an authorized administrator before payment checkout is allowed.
- **Payment methods:** hosted checkout receives only the explicitly configured `PAYSTACK_CHECKOUT_CHANNELS`. The code does not establish that a method is available for a particular live merchant, country, or currency; an authorized operator must verify capabilities in Paystack before setting `PAYSTACK_CAPABILITIES_CONFIRMED=1`. VAYUMA does not send STK pushes through a separate M-Pesa integration.

## Subscription catalogue

The initial role defaults are seeded in `database/migrations/subscriptions.sql`. Runtime prices and plan types are read from `subscription_plans`; administrators manage them in **Admin → Subscriptions & Pricing**. Updating or rerunning the seed does not overwrite an existing plan's configured amount. Keep the billing interval at monthly for this catalogue unless an administrator intentionally approves a different term.

| Stakeholder | Default monthly price |
|---|---:|
| Farmer | KSh 299 |
| Consumer | KSh 199 |
| Buyer | KSh 499 |
| Transport Provider | KSh 399 |
| Input Supplier | KSh 999 |
| Manufacturer | KSh 999 |
| Warehouse Provider | KSh 799 |
| Retailer | KSh 499 |
| Agribusiness / Trader | KSh 699 |
| Cooperative | KSh 999 |
| Researcher / Research Institution | KSh 999 |
| Agricultural Extension Officer | Free |
| Veterinary Officer | KSh 499 |
| Financial Institution | KSh 2,999 |
| Insurance Provider | KSh 1,999 |
| Government Officer | Free |
| NGO / Development Partner | KSh 1,499 |
| Agricultural Service Provider | KSh 799 |
| Strategic Partner | Negotiated |

## Current safety state

`includes/payment_gate.php` stays closed unless `PAYMENTS_ENABLED=1`. `PAYSTACK_ENV` must be explicit: production requires `APP_ENV=production` and `PAYSTACK_ENV=live`; every non-production environment requires `PAYSTACK_ENV=test`. The secret prefix must match (and a configured public key must match); KES, non-empty explicitly confirmed checkout channels, all three active public HTTPS URLs, and `PAYSTACK_MARKETPLACE_FEE_BPS` (explicit integer basis points 0–3000; staging blueprint `200`) are required. Standard Paystack webhook HMAC verification uses the API secret; optional timestamped-signature secrets are not required for the standard header. Missing or invalid configuration fails closed. Production values come from Render environment variables only; the local config file is ignored in production. SQL does not control this PHP gate.

The current marketplace uses `mp_orders` from `database/migrations/2026_12_marketplace_store.sql`. Its older payment pages use the separate legacy `orders`/`payments` tables; those pages are not the Agri Store checkout flow. The new split-payment code uses `mp_paystack_payments` and does not reuse the old marketplace ledger.

## Database migrations

Apply to an isolated staging database in this dependency order, after reviewing compatibility with the actual MySQL/TiDB schema:

1. `database/migrations/2026_12_marketplace_store.sql` (creates `mp_orders` and seller profiles).
2. `database/migrations/subscriptions.sql` (creates the subscription plans, subscriptions, and payment tables if not already present).
3. `database/migrations/paystack_subscriptions.sql` (adds the currency, interval and Paystack payment fields needed by later billing migrations).
4. `database/migrations/subscription_billing_hardening.sql`.
5. `database/migrations/paystack_provider_separation.sql`.
6. `database/migrations/subscription_commercial_core.sql` (trial pricing and subscription audit/state tables).
7. `database/migrations/subscription_manual_trial.sql` (trial state fields only; avoids enabling the retired direct-Paybill collection path).
8. `database/migrations/2026_12_trial_61_days.sql` (sets paid plans to the approved 61-day trial).
9. `database/migrations/paystack_manual_renewal.sql` (sets `auto_renew=0` for every current subscription and changes the column default to `0`).
10. `database/migrations/paystack_marketplace_split.sql` (seller subaccount references, split-payment attempts, refund state, webhook dedupe and seller-account audit log).
11. `database/migrations/paystack_checkout_integrity.sql` (checkout quote/idempotency and stock reservation fields, customer email snapshots, and guarded unique reference/transaction indexes).

This exact sequence is now registered in **Admin → Database Setup → Apply Database Setup**. It runs only when an administrator submits that CSRF-protected action; ordinary page loads and deployment do not execute the billing migrations. Back up staging first and inspect the resulting columns/indexes. The migrations prepare the schema but do not enable payment processing. Do not apply the old `paystack_payments.sql` as a substitute for the new `mp_paystack_payments` ledger.

## Paystack configuration

Set secrets only in the deployment secret manager or a local ignored config file. Never commit keys.

| Setting | Purpose |
|---|---|
| `APP_ENV` | Must be explicit. Use `production` only on the production service; staging/development must not use live keys |
| `PAYSTACK_ENV` | Required explicit mode: `live` only with `APP_ENV=production`; `test` everywhere else |
| `PAYMENTS_ENABLED` | Required explicit opt-in: exactly `1` opens the configured mode. Leave unset/`0` until approval; any other value fails closed |
| `PAYSTACK_SECRET_KEY` | Required server-side API key: `sk_live_...` in production, `sk_test_...` in non-production. Production reads it only from environment variables |
| `PAYSTACK_PUBLIC_KEY` | Optional; current hosted checkout does not use it in the browser. If set, prefix must match mode |
| `PAYSTACK_CURRENCY` | Required, currently exactly `KES`; no currency default. Confirm live account/currency support before setting |
| `PAYSTACK_CHECKOUT_CHANNELS` | Required comma-separated merchant-enabled channel IDs; no default and no assumed channel. Each screen lists only configured channels |
| `PAYSTACK_CAPABILITIES_CONFIRMED` | Required operator confirmation: set to `1` only after live currency/channel/subaccount review |
| `PAYSTACK_SUBSCRIPTION_CALLBACK_URL` | Required public HTTPS return URL, `/paystack_subscription_return.php` |
| `PAYSTACK_MARKETPLACE_CALLBACK_URL` | Required public HTTPS return URL, `/api/market/paystack_return.php` |
| `PAYSTACK_WEBHOOK_URL` | Required public HTTPS URL registered in Paystack: `/paystack_webhook.php` |
| `PAYSTACK_WEBHOOK_SECRET` / `PAYSTACK_WEBHOOK_SECRETS` | Optional timestamped-signature verification/rotation secrets. Standard `X-Paystack-Signature` uses `PAYSTACK_SECRET_KEY` |
| `PAYSTACK_MARKETPLACE_FEE_BPS` | Required explicit integer basis points 0–3000 (staging `200` = 2%, production `299` = 2.99%); runtime rejects a missing or invalid value |
| `PAYSTACK_CALLBACK_URL` | Legacy non-split callback; retired routes no longer use it and the active gate does not require it |

Use the actual deployed origin and application subdirectory in callback URLs. Do not derive public callback origins from untrusted request headers. Localhost cannot receive Paystack webhooks; use a controlled HTTPS staging deployment or a tunnel whose signing and access controls are understood.

## Seller subaccount setup

1. Complete Paystack's seller onboarding/KYC and create or confirm the seller subaccount in the merchant dashboard.
2. Independently compare the Paystack subaccount and seller identity. Do not accept an unverified code from a seller-facing form.
3. After that independent Paystack check, in **Admin → Marketplace console → Seller Paystack settlement accounts**, save the `ACCT_...` subaccount code as `Verified`. The change is CSRF-protected and written to `mp_seller_paystack_audit` with the acting admin ID; the application itself does not call Paystack to verify the code.
4. A missing, disabled, or unverified seller account blocks online checkout for any cart containing that seller.

Seller subaccount settlement, processing-fee allocation, reversal behavior, and Paystack's availability of split settlement for the VAYUMA merchant account must be confirmed with Paystack and in sandbox before activation.

## Implemented paths

### Subscription term checkout

- `paystack_subscribe.php` accepts an authenticated, CSRF-protected POST and a receipt email. It creates a pending `subscription_payments` record from the server's plan amount/interval and starts a one-time hosted transaction.
- `paystack_subscription_return.php` verifies the transaction with Paystack before calling `paystack_apply_verified_subscription_payment()`.
- `subscription.php` surfaces an existing pending checkout and `paystack_subscription_resume.php` re-verifies the same reference before redirecting back to its hosted URL; it never initializes a replacement transaction.
- `lib/paystack_subscription_payments.php` checks the stored amount and currency, applies provider separation, records a safe subset of transaction details, extends the term, and sets `auto_renew=0`.
- `subscription.php` presents Paystack as unavailable while the payment gate is closed and exposes its checkout form only when runtime readiness checks pass.
- Recurring invoice and provider-subscription webhook events are ignored. The manual-renewal migration sets `auto_renew=0`; before production, separately confirm in the Paystack dashboard that no previously created remote recurring subscriptions remain active, since a database change cannot cancel provider-side billing.
- Legacy direct-Daraja M-Pesa endpoints and the non-split `orders`/`payments` Paystack checkout endpoints are retired with HTTP 410; M-Pesa is offered only through Paystack mobile money where enabled for the merchant.

### Marketplace split checkout

- `cart.php` exposes the Paystack checkout UI only when the global payment gate is open; when closed, checkout is unavailable and no alternative cash flow is offered.
- `api/market/checkout.php` accepts Paystack checkout using only the merchant-enabled channels explicitly configured in server settings, validates seller readiness, and creates cart orders tagged `paystack` so sellers cannot accept them as cash during initialization.
- `api/market/order_create.php` also routes the product-page Request-to-Buy flow through the same server-configured hosted checkout; there is no separate cash checkout path for new marketplace orders.
- The old `place_order.php` cash-style POST is retired and non-mutating; legacy forms link back to the gated Paystack product flow instead of creating unpaid orders.
- `api/market/paystack_start.php` stores a durable pending payment/reference and atomically reserves listing quantity before calling Paystack; it associates the manually verified seller subaccount and sends the configured transaction-charge setting. Commercial approval and fee payer remain external prerequisites.
- `assets/js/store-cart.js` starts seller transactions sequentially. Callback return uses `api/market/paystack_continue.php` to advance through the same session's checkout batch.
- `api/market/paystack_return.php` verifies with Paystack; a browser redirect alone never settles an order.
- `paystack_webhook.php` verifies the signature, deduplicates marketplace events, verifies successful transactions with Paystack, releases reservations only after provider-confirmed terminal failure, and reconciles refund events. `cron/paystack_marketplace_reconcile.php` rechecks pending attempts older than 45 minutes; pending/unknown/provider-timeout results retain stock for safety.
- `lib/market_orders.php` blocks seller acceptance until Paystack payment is confirmed. Declines/cancellations after payment enter refund processing.

## Required test and review before activation

1. Apply and inspect the staging migrations against the exact deployed schema.
2. Use test credentials only. Configure test subaccounts for at least two sellers and set the public HTTPS callbacks.
3. Test subscription payments at each supported interval, plus duplicate/late callback delivery, incorrect currency, amount mismatch, and provider separation against an active M-Pesa subscription.
4. Test one-seller and multi-seller carts, interrupted sequential redirects, duplicate checkout clicks, failed/abandoned payments, and mismatched order metadata.
5. Test seller decline, buyer/seller cancellation, refund success, refund failure, ambiguous refund timeout, duplicate refund webhook, and provider settlement/reversal behavior for split transactions. Verify that no retry can create a duplicate charge or refund.
6. Reconcile local payment rows to Paystack transactions, fees, subaccount balances, and refunds. Add operational admin reporting/reconciliation before production use.
7. Run `node --test tests/paystack_installation.test.cjs` and the full repository test suite. Run PHP lint on every changed PHP file using `bin/php -l <path>` from `VAYUMA_8` (or the deployment's supported PHP runtime).
8. Obtain independent security and financial review. Add live secrets to the production secret manager only after sign-off. Once complete live configuration is present and `APP_ENV=production`, processing auto-enables; use `PAYMENTS_ENABLED=0` as the emergency stop. Never paste secrets into SQL Editor, chat, source control, or this repository.

The gate is readiness-based and automatically opens when configuration is complete; `PAYMENTS_ENABLED=0` is the emergency stop. The staging Render Blueprint defaults to test mode and sets up the required secret slots, but real sandbox/live credentials, database migrations, merchant settings, and seller settlement verification must still be supplied by the deployment owner.
