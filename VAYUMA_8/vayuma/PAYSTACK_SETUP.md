# Paystack integration — implementation and safe rollout

This guide describes the payment code, selected billing rules, database migrations, and deployment controls. Payments automatically become available once complete mode-matched Paystack configuration, valid public HTTPS subscription/marketplace callbacks and webhook, KES/mobile-money configuration, and the correct deployment environment are present. `PAYMENTS_ENABLED=0` remains an emergency kill switch; it always disables processing. Incomplete or invalid configuration fails closed. This workspace cannot independently verify a deployed database, merchant settings, seller settlement readiness, or reconciliation evidence.

## Confirmed product rules

- **Subscriptions:** one-time payment for a configured billing term (monthly, quarterly, biannually, or annually). No Paystack subscription plan, recurring authorization, or automatic renewal is created. Members must start a fresh payment to renew.
- **Marketplace:** buyer is charged when placing the order. A separate Paystack split transaction is created per order/seller, including for multi-seller carts; hosted checkouts run sequentially.
- **Marketplace commission:** VAYUMA platform fee is 2% of the order total, rounded to the nearest KES cent. Paystack processing fees are separate and must be confirmed from sandbox settlement reports before launch.
- **Refund behavior:** seller decline or buyer/seller cancellation of a paid order requests a full Paystack refund. The order remains `refund_pending` until a signed provider event confirms the refund. Ambiguous requests are not retried automatically; they require reconciliation.
- **Seller settlement:** each seller must have a Paystack subaccount that has been independently verified by an authorized administrator before payment checkout is allowed.
- **Current payment methods:** subscription and marketplace checkout always request Paystack `mobile_money` (M-Pesa where enabled for VAYUMA's merchant account). `PAYSTACK_CHECKOUT_CHANNELS` may add other methods only when they are enabled for the merchant. VAYUMA does not send STK pushes through a separate M-Pesa integration.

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

`includes/payment_gate.php` automatically allows processing when all runtime checks pass, unless `PAYMENTS_ENABLED=0` is set as an emergency stop. Test keys are allowed only outside production; live keys require `APP_ENV=production`; the secret key must match the mode (and an optional public key must also match); KES and mobile money must be configured; webhook signing secret and all three active public HTTPS URLs must be present; and the marketplace fee must remain 200 basis points. Any missing, invalid, or throwing configuration fails closed. Set live credentials only in the production secret manager after the deployment owner has verified the safeguards. SQL does not control this PHP gate.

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

This exact sequence is now registered in **Admin → Database Setup → Apply Database Setup**. It runs only when an administrator submits that CSRF-protected action; ordinary page loads and deployment do not execute the billing migrations. Back up staging first and inspect the resulting columns/indexes. The migrations prepare the schema but do not enable payment processing. Do not apply the old `paystack_payments.sql` as a substitute for the new `mp_paystack_payments` ledger.

## Paystack configuration

Set secrets only in the deployment secret manager or a local ignored config file. Never commit keys.

| Setting | Purpose |
|---|---|
| `PAYSTACK_SECRET_KEY` | Server-side API key; use a test key in staging |
| `PAYSTACK_PUBLIC_KEY` | Optional for server-hosted checkout; if set, its `pk_test_` / `pk_live_` prefix must match the selected mode |
| `PAYMENTS_ENABLED` | Optional emergency kill switch: set to `0` to disable. When unset or `1`, complete valid configuration auto-enables processing |
| `APP_ENV` | Live Paystack requires exactly `production`; test mode is rejected in production |
| `PAYSTACK_ENV` | `test` or `live`; must match both key prefixes and deployment environment |
| `PAYSTACK_CALLBACK_URL` | Legacy non-split callback; retired routes no longer use it and the active gate does not require it |
| `PAYSTACK_CURRENCY` | Currency supported by the merchant Paystack account; current default `KES` |
| `PAYSTACK_CHECKOUT_CHANNELS` | Optional comma-separated hosted-checkout methods (default `mobile_money`); mobile money is mandatory, add other methods only when enabled for the merchant |
| `PAYSTACK_SUBSCRIPTION_CALLBACK_URL` | Public HTTPS callback, `/paystack_subscription_return.php` |
| `PAYSTACK_MARKETPLACE_CALLBACK_URL` | Public HTTPS callback, `/api/market/paystack_return.php` |
| `PAYSTACK_WEBHOOK_SECRET` | Signature verification secret; use the Paystack dashboard's webhook signing configuration |
| `PAYSTACK_WEBHOOK_URL` | Public HTTPS URL registered in Paystack: `/paystack_webhook.php` |
| `PAYSTACK_MARKETPLACE_FEE_BPS` | Must remain `200` (2%); runtime rejects a different value until the commercial change is reviewed |

Use the actual deployed origin and application subdirectory in callback URLs. Do not derive public callback origins from untrusted request headers. Localhost cannot receive Paystack webhooks; use a controlled HTTPS staging deployment or a tunnel whose signing and access controls are understood.

## Seller subaccount setup

1. Complete Paystack's seller onboarding/KYC and create or confirm the seller subaccount in the merchant dashboard.
2. Independently compare the Paystack subaccount and seller identity. Do not accept an unverified code from a seller-facing form.
3. In **Admin → Marketplace console → Seller Paystack settlement accounts**, save the `ACCT_...` subaccount code as `Verified`. The change is CSRF-protected and written to `mp_seller_paystack_audit` with the acting admin ID.
4. A missing, disabled, or unverified seller account blocks online checkout for any cart containing that seller.

Seller subaccount settlement, processing-fee allocation, reversal behavior, and Paystack's availability of split settlement for the VAYUMA merchant account must be confirmed with Paystack and in sandbox before activation.

## Implemented paths

### Subscription term checkout

- `paystack_subscribe.php` accepts an authenticated, CSRF-protected POST and a receipt email. It creates a pending `subscription_payments` record from the server's plan amount/interval and starts a one-time hosted transaction.
- `paystack_subscription_return.php` verifies the transaction with Paystack before calling `paystack_apply_verified_subscription_payment()`.
- `lib/paystack_subscription_payments.php` checks the stored amount and currency, applies provider separation, records a safe subset of transaction details, extends the term, and sets `auto_renew=0`.
- `subscription.php` presents Paystack as unavailable while the payment gate is closed and exposes its checkout form only when runtime readiness checks pass.
- Recurring invoice and provider-subscription webhook events are ignored. The manual-renewal migration sets `auto_renew=0`; before production, separately confirm in the Paystack dashboard that no previously created remote recurring subscriptions remain active, since a database change cannot cancel provider-side billing.
- Legacy direct-Daraja M-Pesa endpoints and the non-split `orders`/`payments` Paystack checkout endpoints are retired with HTTP 410; M-Pesa is offered only through Paystack mobile money where enabled for the merchant.

### Marketplace split checkout

- `cart.php` exposes the Paystack checkout UI only when the global payment gate is open; when closed, checkout is unavailable and no alternative cash flow is offered.
- `api/market/checkout.php` accepts Paystack checkout with mandatory mobile money and optional configured merchant-enabled methods, validates seller readiness, and creates cart orders already tagged `paystack` so sellers cannot accept them as cash during initialization.
- `api/market/order_create.php` also routes the product-page Request-to-Buy flow through Paystack checkout with the same mandatory mobile-money channel; there is no separate cash checkout path for new marketplace orders.
- The old `place_order.php` cash-style POST is retired and non-mutating; legacy forms link back to the gated Paystack product flow instead of creating unpaid orders.
- `api/market/paystack_start.php` creates a separate hosted transaction per cart order, associates the seller subaccount, sets a 2% platform transaction charge, and stores a random reference before redirecting.
- `assets/js/store-cart.js` starts seller transactions sequentially. Callback return uses `api/market/paystack_continue.php` to advance through the same session's checkout batch.
- `api/market/paystack_return.php` verifies with Paystack; a browser redirect alone never settles an order.
- `paystack_webhook.php` verifies the signature, deduplicates marketplace events, verifies successful transactions with Paystack, and reconciles refund events.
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
