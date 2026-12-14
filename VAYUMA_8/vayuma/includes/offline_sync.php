<?php
/** VAYUMA Phase 5 — Offline-first data entry helper.
 *
 * Renders:
 *   1. Sync status banner (last synced + pending count)
 *   2. Inline JS module (vyOffline) that saves form submissions to localStorage
 *      when offline and syncs them when back online.
 *   3. Sync drawer toggle button.
 *
 * Include on any capture page: add_produce.php, rfq.php, onboarding/save_step.php,
 * place_order.php. Call vayuma_offline_banner() where the banner should appear,
 * and vayuma_offline_script() near the end of <body>.
 *
 * No database tables needed — localStorage is the client-side store; sync posts
 * to the page's own action URL (or a supplied sync endpoint).
 *
 * Usage:
 *   <?php vayuma_offline_banner('add_produce', 'auth/save_produce_listing.php'); ?>
 *   ... form ...
 *   <?php vayuma_offline_script('add_produce'); ?>
 */

if (!function_exists('vayuma_offline_strings')) {
    function vayuma_offline_strings(): array {
        $t = function (string $key): string {
            return t($key);
        };
        return [
            'checking'       => $t('offline_status_checking'),
            'offline'        => $t('offline_status_offline'),
            'allSynced'      => $t('offline_status_all_synced'),
            'lastSynced'     => $t('offline_status_last_synced'),
            'syncQueue'      => $t('offline_sync_queue'),
            'clearAll'       => $t('offline_clear_all'),
            'syncNow'        => $t('offline_sync_now'),
            'nothingWaiting' => $t('offline_nothing_waiting'),
            'allSyncedMsg'   => $t('offline_all_synced'),
            'savedLocally'   => $t('offline_saved_locally'),
            'syncedSuccess'  => $t('offline_synced_success'),
            'syncFailed'     => $t('offline_sync_failed'),
            'savedItem'      => 'Saved item',
            'remove'         => 'Remove',
        ];
    }
}

if (!function_exists('vayuma_offline_banner')) {
    function vayuma_offline_banner(string $formKey, string $syncEndpoint): void {
        $pendingKey = 'vayuma_offline_pending_' . $formKey;
        $lastSyncKey = 'vayuma_offline_last_sync_' . $formKey;
        $strings = vayuma_offline_strings();
        ?>
        <div class="vy-offline-banner" id="vyOfflineBanner-<?= htmlspecialchars($formKey, ENT_QUOTES, 'UTF-8') ?>" role="status" aria-live="polite" hidden>
            <span class="vy-offline-banner__dot" aria-hidden="true"></span>
            <span class="vy-offline-banner__text">
                <span id="vyOfflineStatus-<?= htmlspecialchars($formKey, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($strings['checking'], ENT_QUOTES, 'UTF-8') ?></span>
                <span id="vyOfflineCount-<?= htmlspecialchars($formKey, ENT_QUOTES, 'UTF-8') ?>"></span>
            </span>
            <button type="button" class="vy-offline-badge" id="vyOfflineDrawerToggle-<?= htmlspecialchars($formKey, ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= htmlspecialchars($strings['syncQueue'], ENT_QUOTES, 'UTF-8') ?>">
                <?= htmlspecialchars($strings['syncQueue'], ENT_QUOTES, 'UTF-8') ?>
            </button>
        </div>
        <input type="hidden" id="vyOfflineFormKey-<?= htmlspecialchars($formKey, ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars($formKey, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" id="vyOfflineSyncEndpoint-<?= htmlspecialchars($formKey, ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars($syncEndpoint, ENT_QUOTES, 'UTF-8') ?>">
        <?php
    }
}

if (!function_exists('vayuma_offline_script')) {
    function vayuma_offline_script(string $formKey): void {
        $pendingKey = 'vayuma_offline_pending_' . $formKey;
        $lastSyncKey = 'vayuma_offline_last_sync_' . $formKey;
        $strings = vayuma_offline_strings();
        ?>
        <script>
        (function () {
            'use strict';

            var VY_OFFLINE = <?= json_encode($strings) ?>;

            var formKey = <?= json_encode($formKey) ?>;
            var pendingKey = 'vayuma_offline_pending_' + formKey;
            var lastSyncKey = 'vayuma_offline_last_sync_' + formKey;
            var banner = document.getElementById('vyOfflineBanner-' + formKey);
            var statusEl = document.getElementById('vyOfflineStatus-' + formKey);
            var countEl = document.getElementById('vyOfflineCount-' + formKey);
            var toggleEl = document.getElementById('vyOfflineDrawerToggle-' + formKey);

            if (!banner || !statusEl || !countEl || !toggleEl) return;

            /* ---------- pending queue ---------- */
            function getPending() {
                try {
                    return JSON.parse(localStorage.getItem(pendingKey) || '[]');
                } catch (e) { return []; }
            }
            function savePending(items) {
                try {
                    localStorage.setItem(pendingKey, JSON.stringify(items));
                } catch (e) { /* storage full or blocked: degrade gracefully */ }
            }
            function addPending(item) {
                var items = getPending();
                items.push(item);
                savePending(items);
                updateBanner();
            }
            function removePending(id) {
                var items = getPending().filter(function (i) { return i.id !== id; });
                savePending(items);
                updateBanner();
            }

            /* ---------- banner ---------- */
            function updateBanner() {
                var items = getPending();
                var count = items.length;
                countEl.textContent = count > 0 ? ' · ' + count + ' item' + (count !== 1 ? 's' : '') + ' waiting' : '';
                countEl.style.display = count > 0 ? 'inline' : 'none';
                // 2026-12-15 user ("Sync active strip is bloat"): the strip
                // shows only when offline or when the sync queue has items.
                if (count > 0 || !navigator.onLine) {
                    banner.hidden = false;
                    banner.classList.remove('vy-offline-banner--online');
                    statusEl.textContent = VY_OFFLINE.offline;
                } else {
                    var lastSync = localStorage.getItem(lastSyncKey);
                    statusEl.textContent = lastSync ? VY_OFFLINE.lastSynced + ' ' + lastSync : VY_OFFLINE.allSynced;
                    banner.classList.add('vy-offline-banner--online');
                    banner.hidden = true;
                }
            }

            /* ---------- sync drawer ---------- */
            var drawer = document.createElement('div');
            drawer.className = 'vy-sync-drawer';
            drawer.id = 'vyOfflineDrawer-' + formKey;
            drawer.innerHTML =
                '<div class="vy-sync-drawer__head">' +
                '<h3>' + VY_OFFLINE.syncQueue + '</h3>' +
                '<button type="button" class="vy-sync-drawer__close" aria-label="Close sync queue">×</button>' +
                '</div>' +
                '<div class="vy-sync-drawer__body" id="vyOfflineDrawerBody-' + formKey + '"></div>' +
                '<div class="vy-sync-drawer__actions">' +
                '<button type="button" class="va-btn va-btn--outline va-btn--sm" id="vyOfflineDrawerClear-' + formKey + '">' + VY_OFFLINE.clearAll + '</button>' +
                '<button type="button" class="va-btn va-btn--primary va-btn--sm" id="vyOfflineDrawerSync-' + formKey + '">' + VY_OFFLINE.syncNow + '</button>' +
                '</div>';
            document.body.appendChild(drawer);

            var drawerBody = document.getElementById('vyOfflineDrawerBody-' + formKey);
            var drawerClose = drawer.querySelector('.vy-sync-drawer__close');
            var drawerSync = document.getElementById('vyOfflineDrawerSync-' + formKey);
            var drawerClear = document.getElementById('vyOfflineDrawerClear-' + formKey);

            toggleEl.addEventListener('click', function () { drawer.classList.toggle('vy-sync-drawer--open'); renderDrawer(); });
            drawerClose.addEventListener('click', function () { drawer.classList.remove('vy-sync-drawer--open'); });
            drawerClear.addEventListener('click', function () {
                savePending([]);
                updateBanner();
                renderDrawer();
            });

            function renderDrawer() {
                var items = getPending();
                if (items.length === 0) {
                    drawerBody.innerHTML =
                        '<div class="vy-sync-drawer__empty">' +
                        '<span class="vy-empty__icon" aria-hidden="true">✓</span>' +
                        '<h2 class="vy-empty__title">' + VY_OFFLINE.nothingWaiting + '</h2>' +
                        '<p class="vy-empty__body">' + VY_OFFLINE.allSyncedMsg + '</p>' +
                        '</div>';
                    return;
                }
                drawerBody.innerHTML = items.map(function (it) {
                    return '<div class="vy-pending-item">' +
                        '<div class="vy-pending-item__icon" aria-hidden="true">⟳</div>' +
                        '<div class="vy-pending-item__text">' +
                        '<p class="vy-pending-item__title">' + escapeHtml(it.title || VY_OFFLINE.savedItem) + '</p>' +
                        '<p class="vy-pending-item__meta">' + escapeHtml(it.form + ' · ' + escapeHtml(it.savedAt)) + '</p>' +
                        '</div>' +
                        '<button type="button" class="vy-offline-badge vy-offline-badge--synced" style="padding:2px 8px;font-size:0.7rem;" onclick="vyOfflineRemove_' + formKey + '(' + it.id + ')">' + VY_OFFLINE.remove + '</button>' +
                        '</div>';
                }).join('');
            }
            window['vyOfflineRemove_' + formKey] = function (id) {
                removePending(id);
                renderDrawer();
                updateBanner();
            };

            /* ---------- online detection + auto sync ---------- */
            function isOnline() { return navigator.onLine !== false; }

            function syncPending() {
                var items = getPending();
                if (items.length === 0 || !isOnline()) return Promise.resolve();
                var syncEndpoint = document.getElementById('vyOfflineSyncEndpoint-' + formKey)?.value || '';
                if (!syncEndpoint) return Promise.resolve();

                var results = items.map(function (it) {
                    return fetch(syncEndpoint, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
                        body: it.payload
                    }).then(function (resp) {
                        if (resp.ok) return { id: it.id, ok: true };
                        return { id: it.id, ok: false, status: resp.status };
                    }, function () { return { id: it.id, ok: false }; });
                });

                return Promise.all(results).then(function (outcomes) {
                    var failed = outcomes.filter(function (o) { return !o.ok; });
                    var succeeded = outcomes.filter(function (o) { return o.ok; });
                    if (succeeded.length > 0) {
                        removePending.apply(null, succeeded.map(function (o) { return o.id; }));
                    }
                    if (failed.length > 0) {
                        // keep failed items, update their savedAt
                        var items = getPending();
                        items = items.map(function (it) {
                            var f = failed.find(function (o) { return o.id === it.id; });
                            if (f) it.savedAt = 'Retrying…';
                            return it;
                        });
                        savePending(items);
                        showToast(VY_OFFLINE.syncFailed, 'warn');
                    } else if (succeeded.length > 0) {
                        var now = new Date();
                        localStorage.setItem(lastSyncKey, now.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }));
                        showToast(succeeded.length + ' ' + VY_OFFLINE.syncedSuccess.replace('%d', succeeded.length), 'ok');
                    }
                    updateBanner();
                    renderDrawer();
                });
            }

            drawerSync.addEventListener('click', syncPending);

            window.addEventListener('online', function () { syncPending(); });

            /* ---------- toast ---------- */
            var toastStack = document.getElementById('vyOfflineToastStack');
            if (!toastStack) {
                toastStack = document.createElement('div');
                toastStack.id = 'vyOfflineToastStack';
                toastStack.className = 'vy-toast-stack';
                document.body.appendChild(toastStack);
            }
            function showToast(msg, type) {
                var el = document.createElement('div');
                el.className = 'vy-toast vy-toast--' + (type === 'warn' ? 'warn' : type === 'error' ? 'error' : '');
                el.setAttribute('role', 'status');
                el.setAttribute('aria-live', 'polite');
                el.innerHTML = '<span class="vy-toast__dot"></span><span>' + escapeHtml(msg) + '</span>';
                toastStack.appendChild(el);
                requestAnimationFrame(function () { el.classList.add('is-shown'); });
                setTimeout(function () {
                    el.classList.remove('is-shown');
                    setTimeout(function () { if (el.parentNode) el.parentNode.removeChild(el); }, 220);
                }, 3000);
            }

            /* ---------- form intercept ---------- */
            var forms = document.querySelectorAll('form[data-vy-offline="1"]');
            forms.forEach(function (form) {
                form.addEventListener('submit', function (e) {
                    if (isOnline() && document.getElementById('vyOfflineSyncEndpoint-' + formKey)?.value) {
                        // Online: let the form submit normally to the server.
                        return;
                    }
                    e.preventDefault();
                    var fd = new FormData(form);
                    var payload = [];
                    for (var pair of fd.entries()) {
                        payload.push(encodeURIComponent(pair[0]) + '=' + encodeURIComponent(pair[1]));
                    }
                    var item = {
                        id: Date.now() + '-' + Math.random().toString(36).slice(2, 7),
                        form: formKey,
                        title: form.getAttribute('data-vy-offline-title') || 'Saved item',
                        payload: payload.join('&'),
                        savedAt: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }),
                        createdAt: Date.now()
                    };
                    addPending(item);
                    showToast(VY_OFFLINE.savedLocally, 'ok');
                    // Reset form so user can add another item.
                    form.reset();
                    // Navigate away hint handled by beforeunload.
                });
            });

            /* ---------- init ---------- */
            updateBanner();
            renderDrawer();

            if (!isOnline()) {
                banner.classList.remove('vy-offline-banner--online');
                statusEl.textContent = VY_OFFLINE.offline;
            }
        })();
        </script>
        <?php
    }
}

if (!function_exists('escapeHtml')) {
    function escapeHtml(string $s): string {
        return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    }
}
