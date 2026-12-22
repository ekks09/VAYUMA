# VAYUMA — Consistent Versioning

Added 2026-12-22. Every deploy must be unambiguous: a browser either has *this*
build or it knows it does and recovers. Before this, three unrelated version
strings were in play and nothing detected drift.

| Layer | File | Emits |
| --- | --- | --- |
| Identity (source of truth) | `vayuma/includes/app_version.php` | `vayuma_version_token()`, `vayuma_asset_url()`, `vayuma_version_headers()`, `vayuma_version_meta()` |
| Server policy | `vayuma/.htaccess` | documents `no-store`, content-hashed assets `immutable`, `sw.js`/manifest always revalidated |
| HTML | `vayuma/includes/pwa.php` | `<meta name="app-version">`, `app-build`, `app-cache`, fingerprinted CSS/JS/font URLs |
| JSON | `vayuma/api/version.php` | `{version, app_version, identity_source, sw_cache_name, …}` + `X-Vayuma-Version`, `no-store` |
| Worker | `vayuma/sw.js` | cache bucket `vayuma-static-<identity>`, rule-based purge of stale `vayuma-*` buckets, deferred takeover |
| Client | `vayuma/assets/js/vayuma-version-watch.js` | mismatch detection on navigation/visibility/every API response + guarded recovery |
| Gate | `.github/workflows/production-smoke.yml` → `version-consistency` job | the same checks against the live origin after deploy |
| Tooling | `scripts/versioning/build_stamp.php` | `--json` identity, `--check` drift report, `--write` opt-in normalisation |

## 1. The identity

`vayuma_version_token()` resolves once per process, first match wins:

1. `BUILD_SHA` → `RENDER_GIT_COMMIT` → `GIT_SHA` → `APP_VERSION` → `GITHUB_SHA`
   (a 40-character commit is shortened to 12; `APP_VERSION` may instead be a release
   label, which is reported as `app_version` and never used to bypass verification).
2. `.git/HEAD` in a checkout (development machines).
3. A content hash of the shipped shell — `sw.js`, `manifest.json`,
   `includes/app_version.php`, `includes/pwa.php`. Deterministic per tree, and it
   changes exactly when something the browser must not reuse changes.
4. A per-process `dev-…` fallback (never in practice).

Render injects `RENDER_GIT_COMMIT` automatically for Git-based services, so a
staging deploy reports its own commit with no extra configuration. For any other
host, set `BUILD_SHA` (or run the pre-deploy command below).

## 2. Rules the codebase must keep

* **HTML is never cached.** `.htaccess` uses `Header setifempty` so the 47 scripts
  that already declare `Cache-Control: private, no-store` keep their wording, and the
  other 140 page scripts are covered anyway.
* **Only content-hashed URLs are immutable.** A fingerprinted URL ends in
  `-<10 hex>` (e.g. `admin-control.css?v=2-9f3a1c2b7d`) which is what the
  `SetEnvIf` rule recognises. Hand-minted tokens such as `?v=20261218` do **not**
  change when the file does, so they get `max-age=0, must-revalidate` instead —
  immutable there would pin a stale stylesheet for a year.
* **`sw.js` and the manifest are declared last** so they override the asset rules:
  a cached worker is the reason an update never lands.
* **One identity everywhere.** The response header, the meta tag,
  `api/version.php` and the worker's cache bucket must be byte-identical. The
  `version-consistency` CI job fails if they disagree.
* **The worker purges by rule.** `activate` deletes every `vayuma-*` bucket except
  the ones the current build uses. It never touches a cache whose name does not
  start with `vayuma-` (an extension or sibling app on the origin).

## 3. Client recovery contract

`vayuma-version-watch.js` compares `<meta name="app-version">` against the server on
`pageshow`, on `visibilitychange → visible`, on route events
(`popstate`/`hashchange`/`vayuma:route`) and for free on the
`X-Vayuma-Version` header of every same-origin `fetch` response.

On mismatch it:

1. shows a one-tap **Update available** banner if the page has work in flight, and
2. otherwise asks a waiting worker to take over, or clears the app's own caches,
   unregisters the stale worker and reloads **once**.

Loop protection: a per-version `sessionStorage` key (`vayuma-version-reload:<sha>`)
plus a session cap of 2 reloads; a failed probe (offline, blocked, 5xx) never
triggers recovery. Pages can hold the watchdog off during a transaction with
`window.vayumaSetBusy(true/false)`; any form submit marks busy automatically.

The service worker asks each window `VAYUMA_BUSY?` before taking over and defers
(retrying for ~60 s) while a page reports work in flight — a silent takeover in the
middle of a Paystack checkout is worse than a banner.

## 4. Release discipline

1. Merge to `main`. `render.yaml` declares `autoDeploy: true` and `branch: main`, so
   the merged commit is the deployed commit — no orphaned builds.
2. Run the **Production Paystack smoke** workflow (it now includes the
   `version-consistency` job). It asserts on the live origin:
   * document `Cache-Control` contains `no-cache`/`no-store`,
   * `X-Vayuma-Version` exists and equals `<meta name="app-version">`,
   * `api/version.php` is `no-store` and reports the same version,
   * a fingerprinted asset responds `immutable` with 200,
   * `sw.js` is revalidated and contains the `vayuma-static-` bucket.
3. Manual spot check (fresh incognito + hard bypass):

   ```shell
   curl -sSI https://<vayuma-domain>/ | grep -Ei 'cache-control|x-vayuma-version'
   curl -s  https://<vayuma-domain>/api/version.php
   curl -s  https://<vayuma-domain>/sw.js | head -n 20
   ```

   DevTools → Application → Service Workers: the active worker's cache is
   `vayuma-static-<the SHA you deployed>`; Cache Storage holds no older
   `vayuma-*` bucket after one navigation.
4. Only then announce the release.

## 5. Normalising the legacy tokens (optional, reviewed separately)

`scripts/versioning/build_stamp.php --check` reports the 139 page scripts whose
asset URLs still carry hand-minted tokens (≈1000 URLs). Those pages are *correct*
today — they revalidate instead of being served blind — they simply do not get the
`immutable` win. `--write` appends the content hash to every one of those tokens;
it is idempotent, but measured on 2026-12-22 it breaks 18 audit suites that pin
exact `?v=…` strings, so land it as its own commit with the suite in front of you:

```shell
php scripts/versioning/build_stamp.php --check
php scripts/versioning/build_stamp.php --write
node --test VAYUMA_8/tests/*.test.cjs
```
