# Offline queues: responsibilities, account ownership and open gaps

Status: updated in the finalization pass on branch `arena/6168b2dd-vayuma`.
Verified by: Node VM behavioural tests (`tests/offline_account_queue.test.cjs`),
an opt-in real-browser check (`tests/browser/offline_account_queue.browser.cjs`,
Chromium + real IndexedDB, stub endpoints), and real-PHP tests for the account
endpoint (`vayuma/tests/session_account_tests.php`). Not verified against the
live Crops page or the hosted database.

## 1. The two queues

### A. Crops / stage queue: `vayuma/frontend/js/offline-queue.js`

- Storage: `localStorage` key `vayuma_offline_queue_v1`. Loaded on every page via `includes/pwa.php`.
- Used for: crop stage changes (`update_farm_crops`, `set_stage`) and setup forms
  marked `data-offline-queue`.
- Account-scoped: items carry `account_id`; replay sends only the signed-in account's items.
- Replay: JSON `{ok:true}` removes an item. Redirects and non-JSON are never success.
  401/403, 408/425/429/5xx and JSON `retryable:true` stay pending. 403, 409, 422, 423
  and unconfirmed replies become `needs_attention` and are never resent automatically.
- Recovery UI: the recovery panel on the Crops page (`farm-workspace.js`).
- Not changed in the finalization pass. It checks the page's account meta, not the
  server session (see gap G2).

### B. Dashboard / field-action queue: `vayuma/assets/js/vayuma-offline-queue.js`

- Storage: IndexedDB `vayuma_offline` / store `vayuma_sync_queue`, keyed by `idempotency_key`.
- Loaded by `farmer_dashboard.php` and `profile.php` (`?v=3`).
- Callers: `daily-plan.js` (`api/daily_plan.php`), `farm-intelligence.js`
  (`api/farm_intelligence.php`, loaded on `intelligence.php`, where this queue is absent
  and the guard makes it a no-op), `farmer-focus.js` (`api/calendar_task.php`),
  `field-actions.js` (`api/field_action.php`), `ledger-live.js` (`api/ledger/entry.php`).

Account ownership (added in this pass):

- Each entry stores `account_id` from `<meta name="vayuma-account-id">`.
- `enqueue` stores nothing when no account is signed in, and only accepts the five
  endpoints above.
- The CSRF token is not stored. Replay sends the current page's `<meta name="vayuma-csrf">`.
- Replay sends an entry only when `api/session_account.php` (server session) reports the
  same account as the entry. A different account stops replay with no POST; a signed-out
  session pauses it. Entries of other accounts and unowned entries are never sent.
- Logout and account switch do not move or delete entries. They stay on the device,
  unsent, until their owner signs in again.
- Nothing is deleted automatically. Only the owning account can `discard` or `requeue`.
- Outcomes match queue A: success removes; 401/403, redirect, missing CSRF, transient
  5xx/429/network, and JSON `retryable` keep the entry pending and pause replay;
  other rejections and unconfirmed replies become `needs_attention`.
- Consumers: `daily-plan`, `farm-intelligence` and `field-actions` show "saved" only after
  `canQueue()` is true; a refused enqueue shows the failure state instead.

API (`window.VayumaQueue`): `enqueue`, `flush`, `pending`, `review` (own pending, own
attention items, counts of other-account and unowned entries), `discard(key)` (own
entries only), `requeue(key)` (own attention items only), `canQueue()`, `queuedText`, `uuid`.

## 2. Open gaps (not fixed)

- G1. **No recovery UI for queue B.** Attention items are counted in the status line
  ("Needs your attention (n)") and available through `review`/`discard`/`requeue`, but
  there is no panel for them. A farmer cannot discard or requeue them without a UI.
- G2. **Queue A does not verify the server session.** It relies on the page's account
  meta. If another account signs in on the device in another tab, its replay could run
  under that session. The server still checks CSRF and ownership, but this is weaker than
  queue B. Apply the same `session_account` check to queue A.
- G3. **Unowned legacy entries.** Entries written before this change have no `account_id`.
  They are never sent and cannot be claimed or discarded by any signed-in account. They
  remain in the browser's IndexedDB until removed manually. A support or cleanup process
  is needed, and the number of affected devices is unknown.
- G4. **Two queues still exist.** This pass made queue B account-safe and did not merge it
  into queue A. Merging needs a storage adapter and a migration of the five consumers, each
  tested separately.
- G5. **Account identity is checked at replay time only.** An entry is still stored
  under the account that was signed in at enqueue time. If the device is used by two
  accounts, that is correct, but it has not been tested with a real second session in
  a browser.
- G6. **Browser coverage is partial.** The browser check uses stub endpoints and a
  static page, not the live application or the hosted database.
