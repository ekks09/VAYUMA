# Paystack integration — implementation and safe rollout

This guide describes the current code, the selected billing rules, and the remaining controls before payments can be enabled. **The payment gate is intentionally hard-disabled.** Adding keys, setting `PAYMENTS_ENABLED`, or selecting live mode does not enable payment processing.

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

`includes/payment_gate.php` returns `false` unconditionally. Payment initiation and webhook routes call this gate and cannot be enabled using environment variables. Existing M-Pesa and legacy Paystack paths remain locked too. **Do not remove this lock or configure live keys** until sandbox payment/refund testing, transaction reconciliation, and independent security review are complete.

The current marketplace uses `mp_orders` from `database/migrations/2026_12_marketplace_store.sql`. Its older payment pages use the separate legacy `orders`/`payments` tables; those pages are not the Agri Store checkout flow. The new split-payment code uses `mp_paystack_payments` and does not reuse the old marketplace ledger.

## Database migrations

Apply to an isolated staging database in this order, after reviewing compatibility with the actual MySQL/TiDB schema:

1. `database/migrations/2026_12_marketplace_store.sql` (creates `mp_orders` and seller profiles).
2. `database/migrations/paystack_subscriptions.sql`.
3. `database/migrations/subscription_billing_hardening.sql`.
4. `database/migrations/paystack_provider_separation.sql`.
5. `database/migrations/paystack_marketplace_split.sql` (seller subaccount references, split-payment attempts, refund state, webhook dedupe and seller-account audit log).

The new marketplace migration is additive and guarded/idempotent for the expected schema. Back up the staging database first and inspect the resulting columns/indexes. Do not apply the old `paystack_payments.sql` as a substitute for the new `mp_paystack_payments` ledger.

## Paystack configuration

Set secrets only in the deployment secret manager or a local ignored config file. Never commit keys.

| Setting | Purpose |
|---|---|
| `PAYSTACK_SECRET_KEY` | Server-side API key; use a test key in staging |
| `PAYSTACK_PUBLIC_KEY` | Public key, if a future client-side Paystack flow needs it |
| `PAYSTACK_ENV` | Informational test/live selection; does not unlock the payment gate |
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
- `subscription.php` presents Paystack as unavailable while the hard payment gate is closed and only exposes its checkout form if the gate is deliberately cleared after review.
- Recurring subscription webhook events from the historical recurring implementation are not part of the new manual-term flow.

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
8. Obtain independent security and financial review. Only a separate approved change may alter the hard payment gate; this implementation does not unlock it.

Until these steps are signed off, all payment routes remain unavailable and no real customer or seller should be charged.
