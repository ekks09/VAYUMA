# Paystack Live Mode readiness and Render activation runbook

**Status: code is prepared for an explicit Live Mode configuration, but production is not verified or enabled.** No live credentials were supplied or written, no provider call was made, no production migration was applied, and no deployment was performed. A separate production Render service and operator approval are still required.

## Safety behavior in code

- `APP_ENV=production` requires `PAYSTACK_ENV=live`. `staging`, `development`, `local`, and `test` require `PAYSTACK_ENV=test`.
- `PAYSTACK_ENV` must be explicitly set in the process environment; there is no implicit Test/Live default.
- Production configuration reads values from Render environment variables only; it will not load `config/paystack.local.php` or fall back to it.
- `PAYMENTS_ENABLED` must be exactly `1` to initialize new checkouts. Leave it at `0` or unset in production until all checks and approvals are complete. `0`, unset, and unknown values fail closed for new charges; with valid credentials/configuration still present, existing payment returns, verification, webhooks, and refunds remain available for reconciliation.
- Live/test secret key prefixes must match the app environment. Live credentials are rejected outside `APP_ENV=production`; test credentials are rejected in production. The optional public key is also mode-checked.
- Hosted checkout is initialized by the server and redirects to Paystack. The current UI does not need `PAYSTACK_PUBLIC_KEY`; do not publish a secret key as a public key.
- Currency is constrained to `KES`; amount conversion is exact decimal-to-minor-units (KES × 100). Checkout channels must be explicitly configured and the operator confirmation flag must be `1`.
- The public callback URLs and fee setting are mandatory for the readiness gate. `PAYSTACK_MARKETPLACE_FEE_BPS` must be explicitly set to integer basis points within 0–3000 (staging blueprint: `200` = 2%; production: `299` = 2.99%).
- Paystack's standard `X-Paystack-Signature` HMAC-SHA512 is checked with the server-side API secret. The optional `PAYSTACK_WEBHOOK_SECRET` / `PAYSTACK_WEBHOOK_SECRETS` values are only for the code's timestamped `Paystack-Signature` format/rotation; do not invent a separate dashboard secret. Webhook references are independently verified with Paystack before settlement.

## Existing Render configuration

The repository's `render.yaml` defines **`vayuma-staging` only**, with `APP_ENV=staging` and `PAYSTACK_ENV=test`. It is not a production service definition. Do not change the staging service to Live Mode or reuse its test database. Create/configure a distinct production web service in Render and keep its database, domain, and credentials isolated from staging.

In the production service's **Render Dashboard → Environment**, add the following values. Enter secret values directly in Render's protected settings; never paste them into chat, source files, build args, Dockerfile, or logs.

| Variable | Production value / rule | Secret? |
|---|---|---|
| `APP_ENV` | `production` | No |
| `PAYMENTS_ENABLED` | `0` during setup; change to `1` only after explicit launch approval and checklist completion | No |
| `PAYSTACK_ENV` | `live` | No |
| `PAYSTACK_SECRET_KEY` | Live API secret from Paystack, prefix `sk_live_`; required server-side | **Yes** |
| `PAYSTACK_CURRENCY` | `KES`, only after the live merchant account is confirmed for KES | No |
| `PAYSTACK_CHECKOUT_CHANNELS` | Comma-separated channel identifiers confirmed enabled on this exact live merchant account; do not copy staging defaults without verification | No |
| `PAYSTACK_CAPABILITIES_CONFIRMED` | `1` only after the account/currency/channels/subaccount capability review below; otherwise unset or `0` | No |
| `PAYSTACK_MARKETPLACE_FEE_BPS` | Required integer basis points 0–3000 (staging `200` = 2%, production `299` = 2.99%); missing or invalid values fail closed | No |
| `PAYSTACK_SUBSCRIPTION_CALLBACK_URL` | `https://<production-host>/paystack_subscription_return.php` | No |
| `PAYSTACK_MARKETPLACE_CALLBACK_URL` | `https://<production-host>/api/market/paystack_return.php` | No |
| `PAYSTACK_WEBHOOK_URL` | `https://<production-host>/paystack_webhook.php` | No |
| `PAYSTACK_PUBLIC_KEY` | Optional `pk_live_...`; not used by current hosted-checkout browser flow | Public key, but mode-sensitive |
| `PAYSTACK_WEBHOOK_SECRET` / `PAYSTACK_WEBHOOK_SECRETS` | Optional only if the merchant sends the timestamped signature format handled by the code; otherwise standard Paystack signature uses `PAYSTACK_SECRET_KEY` | **Yes, if used** |

`PAYSTACK_CALLBACK_URL` is a retired legacy callback and is not used by current marketplace or subscription checkout. Do not substitute it for either scoped callback URL. Production Render must also have the existing database/TLS and app settings configured for its dedicated database; this runbook does not authorize any database or deployment change.

### Render entry steps

1. Select the **production** web service (not `vayuma-staging`) in Render Dashboard → **Environment**.
2. Add non-secret mode, currency, callback, webhook, channel, fee, and capability variables from the table. Initially set `PAYMENTS_ENABLED=0`; leave `PAYSTACK_CAPABILITIES_CONFIRMED` unset until the merchant review is complete.
3. Add `PAYSTACK_SECRET_KEY` using Render's protected secret-value field. Do not put it in `render.yaml`, a Docker build argument, a deploy hook, or a chat message. Add the optional public key only if a future frontend integration actually needs it.
4. Save and restart/redeploy only under the deployment owner's approved change window. This coding task did not deploy or restart anything.
5. Complete schema and live merchant checks. Then, only with explicit launch approval, set the operator confirmation to `1` and `PAYMENTS_ENABLED=1` in Render. To stop new checkout initialization, set `PAYMENTS_ENABLED=0`; leave the valid credentials/configuration in place so existing returns, verification, webhooks, and refunds can reconcile.
6. Keep staging on `PAYSTACK_ENV=test` with test keys and a separate database. Never copy live secrets into staging. The `PAYMENTS_ENABLED` switch blocks new transaction initialization; do not remove required live configuration just to pause new sales, because signed webhooks and verification need it to reconcile existing payments.

## Paystack dashboard and merchant checks

The code cannot query or prove merchant onboarding capabilities from this repository. An authorized Paystack account owner must verify these in the **Live** merchant dashboard/support channel before setting the confirmation flag:

1. Account is fully activated for live collections and the merchant's legal entity/country is correct.
2. KES is enabled for transaction collection and the intended settlement account/currency. Confirm whether Paystack permits the exact KES marketplace split/subaccount model for this merchant/country.
3. Confirm each intended channel is enabled for the merchant, KES, and the buyer countries. Only then set those exact channel IDs in `PAYSTACK_CHECKOUT_CHANNELS`. The application hides channels not configured there; it does not infer account eligibility from a label.
4. Obtain explicit commercial approval for Paystack fees, settlement timing, split-fee allocation, refund/reversal policy, and seller subaccount KYC requirements. Code requires an explicit `PAYSTACK_MARKETPLACE_FEE_BPS` integer in 0–3000 (staging `200` = 2% seller-side/platform split, production `299` = 2.99%), but the approval and payer were not independently evidenced in this pass. No buyer delivery tariff is configured.
5. Register `PAYSTACK_WEBHOOK_URL` as the live webhook endpoint. Confirm Paystack's actual signature header and delivery/retry behavior against the live documentation/dashboard; the implementation supports the standard `X-Paystack-Signature` HMAC-SHA512 scheme and rejects invalid signatures.
6. Confirm the separate callback URLs resolve publicly over HTTPS to this production app. Browser return is not proof of payment; handlers verify the transaction server-side.

**Capabilities currently verified by this workspace:** none. KES merchant activation, mobile money/card eligibility, live seller subaccount/split settlement, fee allocation, and actual callback/webhook delivery remain outstanding external checks. Do not set the confirmation flag on the basis of a code comment or staging configuration.

## Payment behavior and settlement boundary

### Marketplace

The current checkout creates buyer-bound server quotes from live listing price, quantity, seller, and availability; a changed quote must be reviewed again. It uses unique references, provider verification, amount/currency/metadata/customer matching, guarded order/payment transitions, idempotent event records, and an atomic stock reservation in the same local transaction that creates each pending Paystack record. Verified success consumes that reservation without decrementing twice; provider-confirmed terminal failure releases it. `cron/paystack_marketplace_reconcile.php` checks attempts older than 45 minutes: it settles verified success, releases only verified failed/abandoned/cancelled attempts, and keeps inventory reserved for pending, unknown, or unreachable provider outcomes. Install this CLI job on a trusted scheduler after migrations; never expire/release stock on local age alone. A duplicate or unresolved callback does not itself confirm an order. Current configured checkout adds **zero buyer delivery charge and zero buyer-side fee** because no delivery tariff or buyer fee is configured; delivery is arranged with the seller. The existing code calculates the configured seller-side split amount (staging 2%, production 2.99%); merchant approval of that fee and its payer remains an external launch prerequisite.

Each marketplace payment passes the seller subaccount code as a split destination only when an administrator has marked that seller profile `verified`. That flag is an audited manual setting; this application does not call Paystack to validate the subaccount, KYC, account owner, currency, or activation status. This is a **coded subaccount split**, not proof that funds reached a seller's bank. No separate Paystack `/transfer` or transfer-recipient payout implementation was found. Seller onboarding/KYC, split activation, Paystack settlement timing, fee payer/approval, and a live split transaction have not been verified. Seller order views show the order payment/split amount but explicitly state that bank payout completion is not tracked. Do not describe an order as “seller paid”; order paid means the customer transaction was verified and the order is available for seller fulfillment under the existing flow.

### Subscription

Plan amount, interval, currency snapshot, and metadata are recorded server-side. Activation and entitlement extension are applied only after verified success; terms are one-time/manual renewal and `auto_renew=0`. No recurring authorization or automatic future charge should be advertised. The plan's runtime entitlements/access rules remain application-defined; deployment migration state and account-specific plan rows must be checked before activation.

## Database readiness — outstanding, do not apply in production from this runbook

No deployed TiDB/MySQL endpoint, schema dump, or disposable database was available to this session. **Production schema compatibility is therefore not verified.** Do not enable payments until a DBA reviews the exact production schema, snapshots/backs it up, and trials these migrations on a disposable clone of the deployed engine/version.

The schema expected by current code includes:

- Marketplace: `mp_orders` (including `checkout_token`, `stock_reserved`, payment fields), `mp_seller_profiles` (subaccount code/status), `mp_paystack_payments` (unique reference, buyer/seller/order associations, currency and amount split, transaction/refund state, customer email), `mp_paystack_events` (unique event hash), and `mp_seller_paystack_audit`.
- Subscription: `subscription_plans` (price/currency/interval), `user_subscriptions` (status/expiry/provider/renewal fields), `subscription_payments` (Paystack reference, amount, **currency snapshot**, customer email, interval, status, transaction ID, safe payload), `payment_events` (unique event ID), and `subscription_status_history`.
- Integrity: unique buyer + checkout token + listing key, unique subscription Paystack reference and transaction IDs, and unique marketplace transaction IDs. Existing duplicate rows must be reconciled before unique-index creation; never delete history to make DDL pass.

Use the migration sequence documented in `PAYSTACK_SETUP.md` for the base marketplace/subscription schemas and Paystack fields, then apply `database/migrations/paystack_checkout_integrity.sql` last. The new subscription-currency DDL is guarded in `database/migrations/paystack_subscriptions.sql`:

```sql
ALTER TABLE subscription_payments
  ADD COLUMN currency VARCHAR(3) NOT NULL DEFAULT 'KES' AFTER amount;
```

The migration checks `INFORMATION_SCHEMA.COLUMNS` first so reruns do not add the column twice. `paystack_checkout_integrity.sql` is the exact checkout/reference/transaction index migration. These scripts use guarded MySQL/TiDB metadata checks, dynamic `ALTER TABLE`, `CREATE UNIQUE INDEX`, and `USE vayuma_db`; DDL can implicitly commit and is not one atomic rollback. Compatibility with the actual hosted TiDB version is **unverified**.

### Required staging verification queries

Run only against an isolated disposable clone after migrations; adjust schema selection only after confirming the target database. These are read-only checks:

```sql
SELECT DATABASE();
SHOW COLUMNS FROM mp_orders;
SHOW COLUMNS FROM mp_paystack_payments;
SHOW COLUMNS FROM mp_paystack_events;
SHOW COLUMNS FROM subscription_payments;
SHOW COLUMNS FROM payment_events;
SHOW COLUMNS FROM user_subscriptions;
SHOW COLUMNS FROM subscription_plans;
SHOW INDEX FROM mp_orders;
SHOW INDEX FROM mp_paystack_payments;
SHOW INDEX FROM mp_paystack_events;
SHOW INDEX FROM subscription_payments;
SHOW INDEX FROM payment_events;
```

Check for duplicate references/transactions before activation (each result must be empty):

```sql
SELECT reference, COUNT(*) AS n FROM mp_paystack_payments GROUP BY reference HAVING n > 1;
SELECT transaction_id, COUNT(*) AS n FROM mp_paystack_payments WHERE transaction_id IS NOT NULL GROUP BY transaction_id HAVING n > 1;
SELECT event_hash, COUNT(*) AS n FROM mp_paystack_events GROUP BY event_hash HAVING n > 1;
SELECT paystack_reference, COUNT(*) AS n FROM subscription_payments WHERE payment_method='paystack' AND paystack_reference IS NOT NULL GROUP BY paystack_reference HAVING n > 1;
SELECT paystack_transaction_id, COUNT(*) AS n FROM subscription_payments WHERE payment_method='paystack' AND paystack_transaction_id IS NOT NULL GROUP BY paystack_transaction_id HAVING n > 1;
SELECT event_id, COUNT(*) AS n FROM payment_events WHERE event_id IS NOT NULL GROUP BY event_id HAVING n > 1;
SELECT buyer_id, checkout_token, listing_id, COUNT(*) AS n FROM mp_orders WHERE checkout_token IS NOT NULL GROUP BY buyer_id, checkout_token, listing_id HAVING n > 1;
```

Also verify the expected unique index names exist using `SHOW INDEX`, test a rolled-back transaction that reserves stock once in a disposable DB, and test webhook event replay/duplicate reference constraints. Take a verified backup and restoration point before any production DDL. Rollback is not simply “undo the migration”: stop checkout, preserve all payment/order rows, reconcile any new columns/indexes in use, and only then consider dropping an index/column after a separate reviewed rollback plan.

## Current activation checklist

- [x] Live/Test mode is explicitly selected; environment/key-prefix mismatch fails closed.
- [x] Live credentials cannot be loaded from a local config file in production.
- [x] Production processing requires explicit `PAYMENTS_ENABLED=1`; hosted checkout does not expose a secret to the browser.
- [x] KES exact amount conversion and currency checks are implemented.
- [x] Marketplace and subscription browser returns are not authoritative; server verification remains authoritative.
- [x] Subscription currency snapshot is stored and used for later verification/receipts after the migration.
- [ ] Live credentials entered in Render protected environment settings by the deployment owner.
- [ ] Live merchant account, KES, intended channels, and subaccount split capability confirmed with Paystack.
- [ ] Production Render service/domain, database, TLS, schema and migration state independently verified.
- [ ] Migration trialed/restored on a disposable copy of the production engine and exact schema.
- [ ] Live webhook registered and signature/retry behavior confirmed; callback delivery tested without real charges if Paystack offers an approved safe mechanism.
- [ ] Seller split settlement/fees/settlement timeline verified; no transfer endpoint exists.
- [ ] Mobile browser and customer/support workflows reviewed.
- [ ] Separate deployment owner explicitly approves setting `PAYMENTS_ENABLED=1` and deploying.

**Code-complete is not production-verified. No charge, refund, transfer, migration, credential edit, or deployment was performed for this work.**
