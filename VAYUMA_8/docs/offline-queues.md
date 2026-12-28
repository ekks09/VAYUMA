# Offline queues: responsibilities and consolidation

Status: written during PR #141 final pass. Describes the code as it stands on
branch `arena/6168b2dd-vayuma`. Verified by reading the code; the browser
behaviour of the second queue has not been reproduced in a browser.

## 1. The two queues

### A. Canonical queue — `vayuma/frontend/js/offline-queue.js`

- Storage: `localStorage` key `vayuma_offline_queue_v1`.
- Loaded on every page through `vayuma/includes/pwa.php` (`?v=2`).
- Account-scoped: every item carries `account_id`, and replay only sends items
  for the signed-in account (`meta[name="vayuma-account-id"]`). Items for other
  accounts are left untouched.
- Hooks: any `<form data-offline-queue="…">`, plus setup forms (`setup_wizard_step_*`,
  `save_farm_step`) that send over `fetch` and fall back to the queue.
- Replay outcomes (`replay()`):
  - success: JSON `{ok:true}` removes the item. A redirect or HTML is never success.
  - 401 and 5xx, or JSON `retryable:true`: item kept pending, replay stops.
  - 403, 409, 422, 423, or an unconfirmed reply: item kept with `needs_attention`
    plus the server's category and current stage. It is never resent automatically.
- Stage changes (`update_farm_crops`, `set_stage`): one pending item per crop, the
  earliest `expected_stage` is kept, and the idempotency key is reused.
- Recovery API: `attention()`, `classify()`, `discard()`, `requeue()`, `update()`.
  The Crops page recovery panel (`farm-workspace.js`) is its only user.

### B. Dashboard queue — `vayuma/assets/js/vayuma-offline-queue.js`

- Storage: IndexedDB `vayuma_offline` / store `vayuma_sync_queue`, keyed by `idempotency_key`.
- Loaded by `farmer_dashboard.php` and `profile.php`.
- Consumers (all call `window.VayumaQueue.enqueue`): `daily-plan.js`,
  `farm-intelligence.js`, `farmer-focus.js` (calendar tasks), `field-actions.js`
  (checklist), `ledger-live.js` (ledger entries).
- Flush: sequential. Sends `idempotency_key` in the body. Removes an entry only on
  `{ok:true}`. A 401 or 403 pauses the whole flush. Every other failure keeps the
  entry and retries it on the next flush, with no retry limit and no status
  classification.
- **Not account-scoped.** Entries have no account id, and `flush()` sends every
  entry with whichever user is signed in on that device. This is a pre-existing
  defect (not introduced by PR #141). It is confirmed by reading `flush()` and
  `enqueue()`; it has not been reproduced in a browser.

## 2. Can they share one mutation/sync service?

Partly, and not safely in this PR:

- Shared concepts already exist: a client UUID per mutation, a server
  `synced_mutations` record, and replay on `online`/`pageshow`.
- Differences that matter: storage (localStorage vs IndexedDB), account
  scoping (present vs absent), failure model (`needs_attention` with review vs
  retry-forever), and endpoint contracts (JSON vs redirect-based setup forms).
- Merging them blindly would change dashboard and profile behaviour that
  live users depend on, and would move the account-scoping defect into the
  canonical queue's scope.

## 3. Recommendation

**Do not consolidate in PR #141.** Do it as a separate, versioned change:

1. Fix the dashboard queue's account scoping first (add `account_id` to each
   entry, filter `flush()` by the signed-in account, and migrate or discard
   legacy entries explicitly). This is a standalone defect fix.
2. Add `needs_attention` classification to the dashboard queue, with the same
   status rules as the canonical queue. Keep its endpoints unchanged.
3. Only then extract a shared module (storage adapter + replay policy) and move
   the five consumers onto it, one at a time, each with its own test.

Until then, the stage-change path uses only the canonical queue, so the
recovery panel and the stage rules apply to it alone.
