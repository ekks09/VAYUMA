/**
 * VAYUMA Community — feed-first client (docs/COMMUNITY_SPEC.md §4/§5).
 * Vanilla ES module. Class contract (§13.1): .cm-header .cm-strip .cm-pill
 * .cm-toolbar .cm-card .cm-actions .cm-vote .cm-sheet .cm-skeleton .cm-fab-hidden.
 * Feed-managing algorithms live server-side (lib/community/Feed.php); this
 * module renders them, tracks views, and owns the interaction contracts.
 */
import { resolveFeedRequest, CONFLICT_COPY, GROUP_CIRCLES } from './community-routing.js?v=community-20';
const boot = JSON.parse(document.getElementById('boot').textContent || '{}');
const API = 'api/community/';
const $ = (s, r = document) => r.querySelector(s);
const $$ = (s, r = document) => [...r.querySelectorAll(s)];
const el = (tag, cls, txt) => { const n = document.createElement(tag); if (cls) n.className = cls; if (txt != null) n.textContent = txt; return n; };
const esc = (s) => String(s == null ? '' : s);
const ic = (name, size = 20) => `<svg width="${size}" height="${size}" aria-hidden="true"><use href="assets/icons.svg?v=2#i-${name}"></use></svg>`;

/* --------------------------------------------------------------- i18n §4.19 */
const I18N = {
  en: { community: 'Community', more: 'More', post: 'Post', for_you: 'For You', following: 'Following', follow: 'Follow', following_btn: 'Following', save: 'Save', share: 'Share', comment: 'Comment', reply: 'Reply', search: 'Search', circles: 'Circles', join: 'Join', joined: 'Joined', notifications: 'Notifications', best: 'Best', new: 'New', top: 'Top', latest: 'Latest', trending: 'Trending', crop: 'Crop', kenya: 'Kenya', question: 'Question', guide: 'Guide', alert: 'Alert', report: 'Report', offline: "Connection problem — check your network. New posts load when it recovers.", field_guide: 'Field Guide', seasonal_recap: 'Seasonal recap', choose_handle: 'Choose your community name', join_community: 'Join the community', ask_composer: 'Ask or share a farm photo…', just_for_you: 'For You', all: 'All', crops: 'Crops', livestock: 'Livestock', feed_error: "Couldn't load posts", feed_error_migrate: 'Community is temporarily unavailable. Please try again later.', feed_error_offline: "Connection problem — posts will load when the network recovers.", showing_cached_feed: 'Showing posts last updated {time}.', retry: 'Try again', retrying: 'Retrying…', empty_feed: 'No farm updates yet. Share a photo or question from your shamba!', pull_refresh: 'Pull down to refresh', pull_release: 'Release to refresh', refreshing: 'Refreshing…', photo_failed: 'Photo failed to load', show_new: 'New posts', feed_updated: 'Feed updated', all_caught: "You're all caught up", keep_exploring: 'Keep exploring — every circle has fresh guides, and Seasonal recaps bring older gems back.', top_week: 'Top this week', refresh: 'Refresh', refreshing: 'Refreshing…', load_more: 'Load older posts', loading_more: 'Loading older posts…', empty_filter: 'No posts match these filters.', clear_filters: 'Clear filters', search_posts: 'Search posts…', all_posts: 'All posts', filters: 'Search and filters', farmers: 'Farmers', guides: 'Guides', alerts: 'Alerts', market: 'Market', show_new_count: 'Show {count} new posts', load_new: 'Loading new posts…', no_new_posts: 'No new posts right now', me: 'My Posts', all_kenya: 'All Kenya', county: 'County', not_interested: 'Not interested', view_source: 'View original source', delete_post: 'Delete post', delete_confirm: 'This removes the post from Community. It leaves every feed and the record is kept for moderation.', delete_cancel: 'Cancel', deleting: 'Deleting…', post_deleted: 'Post deleted', delete_failed: 'The post could not be deleted. Try again.', research_hidden: 'You will see fewer posts like this.', external_source: 'External source', license_metadata: 'Headline & summary with attribution', license_review: 'Headline & summary, attribution required', license_cc: 'CC BY 4.0' },
  sw: { community: 'Jamii', post: 'Chapisha', for_you: 'Kwako', following: 'Unaowafuata', follow: 'Fuata', following_btn: 'Unamfuata', save: 'Hifadhi', share: 'Shiriki', comment: 'Toa maoni', reply: 'Jibu', search: 'Tafuta', circles: 'Vikundi', join: 'Jiunge', joined: 'Umejiunga', notifications: 'Arifa', best: 'Zinazofaa', new: 'Mpya', top: 'Maarufu', question: 'Swali', guide: 'Mwongozo', alert: 'Tahadhari', report: 'Ripoti', offline: 'Tatizo la muunganisho — angalia mtandao. Machapisho mapya yatapakia ukirejea.', field_guide: 'Mwongozo wa Shamba', seasonal_recap: 'Muhtasari wa msimu', choose_handle: 'Chagua jina lako la jamii', join_community: 'Jiunge na jamii', ask_composer: 'Uliza au shiriki picha ya shamba…', just_for_you: 'Kwako', all: 'Zote', crops: 'Mazao', livestock: 'Mifugo', feed_error: 'Imeshindwa kupakia machapisho', feed_error_migrate: 'Jamii haipatikani kwa sasa. Tafadhali jaribu tena baadaye.', feed_error_offline: 'Tatizo la muunganisho — machapisho yatapakia mtandao ukirejea.', showing_cached_feed: 'Unaona machapisho yaliyosasishwa mwisho {time}.', retry: 'Jaribu tena', retrying: 'Inajaribu tena…', empty_feed: 'Hakuna machapisho bado. Shiriki picha au swali kutoka shambani kwako!', pull_refresh: 'Vuta chini ili kuonyesha upya', pull_release: 'Achia ili kuonyesha upya', refreshing: 'Inasasisha…', photo_failed: 'Picha imeshindwa kupakia', show_new: 'Chapisho Mpya', feed_updated: 'Imesasishwa', all_caught: 'Umefika mwisho wa machapisho', keep_exploring: 'Endelea kuchunguza — kila kikundi kina miongozo mpya, na muhtasari wa msimu hurudisha hazina za zamani.', top_week: 'Maarufu wiki hii', refresh: 'Onyesha upya', refreshing: 'Inasasisha…', load_more: 'Machapisho ya zamani', loading_more: 'Inapakia machapisho ya zamani…', empty_filter: 'Hakuna machapisho yanayolingana na vichujio hivi.', clear_filters: 'Futa vichujio', search_posts: 'Tafuta machapisho…', all_posts: 'Machapisho yote', filters: 'Tafuta na uchuje', farmers: 'Wakulima', guides: 'Miongozo', alerts: 'Tahadhari', market: 'Soko', show_new_count: 'Onyesha machapisho {count} mapya', load_new: 'Inapakia machapisho mapya…', no_new_posts: 'Hakuna machapisho mapya kwa sasa', me: 'Yangu', not_interested: 'Sipendezwi', view_source: 'Tazama chanzo asili', delete_post: 'Futa chapisho', delete_confirm: 'Hii inaondoa chapisho kutoka Jamii. Linaondoka kwenye milisho yote na rekodi inahifadhiwa kwa usimamizi.', delete_cancel: 'Ghairi', deleting: 'Inafuta…', post_deleted: 'Chapisho limefutwa', delete_failed: 'Chapisho halikuweza kufutwa. Jaribu tena.', research_hidden: 'Utaona machapisho machache kama haya.', external_source: 'Chanzo cha nje', license_metadata: 'Kichwa na muhtasari kwa maelezo ya chanzo', license_review: 'Kichwa na muhtasari, maelezo ya chanzo yanahitajika', license_cc: 'CC BY 4.0' },
};
let L = I18N[boot.lang] || I18N.en;
const t = (k) => L[k] || I18N.en[k] || k;

const state = {
  tab: 'foryou', sort: 'new', range: 'all', circle: null, filter: 'all', county: '',
  cursor: null, loading: false, ended: false, autoRetries: 0,
  generation: 0, requestController: null, filterType: '', query: '',
  // feedSeed: the For You generation id. Rotated only by a deliberate refresh. walkSeed: the seed the
  // current pagination walk started with, so every cursor page continues the same ordering.
  feedSeed: '', walkSeed: '',
  headId: Number((boot.feed && boot.feed.posts && boot.feed.posts[0] && boot.feed.posts[0].id) || 0),
  feedLoadedAt: boot.feedLoadedAt || '',
  newerCount: 0, lastNewCheck: 0,
  scrollPos: {}, rendered: new Set(), seen: new Set(), seenTimer: null,
  currentPost: null, postById: new Map(), handleDismissals: (boot.profile && boot.profile.handle_dismissals) || 0,
  dataSaver: !!(boot.profile && boot.profile.data_saver),
  // Per-session / per-device diversification (§3)
  deviceId: null,
  sessionNonce: null,
  excludeKeys: [],
  poolVersion: null,
  sinceTs: '',
  sinceSeq: '',
  pendingSinceTs: '',
  pendingSinceSeq: '',
  // X-style FAB state
  fabNewCount: 0,
  fabVisible: false,
  fabScrollY: 0,
};

/* -------------------------------------------- device / session identity §3 */
(function initDeviceSession() {
  // device_id: persisted in localStorage, rotated on explicit refresh
  let deviceId = localStorage.getItem('vayuma_cm_device_v1');
  if (!deviceId || deviceId.length < 16) {
    deviceId = crypto.randomUUID ? crypto.randomUUID() : Math.random().toString(36).slice(2) + Date.now().toString(36);
    localStorage.setItem('vayuma_cm_device_v1', deviceId);
  }
  state.deviceId = deviceId;

  // session_nonce: per page load, rotated on explicit refresh
  const sessionNonce = (crypto.randomUUID ? crypto.randomUUID() : Math.random().toString(36).slice(2) + Date.now().toString(36));
  state.sessionNonce = sessionNonce;

  // Persisted polling cursor survives reloads; pending cursor never advances the unread baseline.
  try {
    const savedCursor = JSON.parse(localStorage.getItem(`vayuma_cm_cursor_v1:${deviceId}`) || '{}');
    if (savedCursor && /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}$/.test(savedCursor.since_ts || '')) state.sinceTs = savedCursor.since_ts;
    if (savedCursor && /^[a-f0-9]{16,64}$/.test(savedCursor.since_seq || '')) state.sinceSeq = savedCursor.since_seq;
    if (savedCursor && /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}$/.test(savedCursor.pending_ts || '')) state.pendingSinceTs = savedCursor.pending_ts;
    if (savedCursor && /^[a-f0-9]{16,64}$/.test(savedCursor.pending_seq || '')) state.pendingSinceSeq = savedCursor.pending_seq;
  } catch (_) { /* corrupt or unavailable storage: begin with server cursor */ }

  // exposure ring buffer: last 300 seen post_keys with timestamps
  try {
    const raw = localStorage.getItem('vayuma_cm_seen_v1');
    if (raw) {
      const arr = JSON.parse(raw);
      if (Array.isArray(arr)) {
        const now = Date.now();
        const weekAgo = now - 7 * 24 * 60 * 60 * 1000;
        state.excludeKeys = arr
          .filter((e) => e && e.post_key && e.ts > weekAgo)
          .map((e) => e.post_key)
          .slice(0, 300);
      }
    }
  } catch (e) { /* localStorage unavailable — continue without exposure buffer */ }
})();

/* -------------------------------------------------------- icons into shell */
$('#cmBack').innerHTML = ic('arrow-left');
syncSortControls();
$('#cmFeedSearch').placeholder = t('search_posts');
$('#cmFeedType').options[0].textContent = t('all_posts');
$('#cmFeedType').options[1].textContent = t('farmers');
$('#cmFeedType').options[2].textContent = t('guides');
$('#cmFeedType').options[3].textContent = t('alerts');
  $('#cmFeedType').options[4].textContent = t('market');
  $('#cmRefreshBtn').setAttribute('aria-label', t('refresh'));
$('#cmRefreshBtn').title = t('refresh');
$('#cmPullHintText').textContent = t('pull_refresh');
$('.cm-pullhint__alt').textContent = '· ' + t('refresh');
const cmFilterToggle = $('#cmFilterToggle');
if (cmFilterToggle) cmFilterToggle.setAttribute('aria-label', t('filters'));
$('#cmLoadMore').textContent = t('load_more');
$('#cmSearchBtn').innerHTML = ic('search');
$('#cmBellBtn').insertAdjacentHTML('afterbegin', ic('bell'));
$('#cmPostBtn .cm-postbtn-plus').innerHTML = ic('plus', 16);
$('#cmPostFab .cm-postfab__icon').innerHTML = ic('plus', 20);
$('#cmPostFab .cm-postfab__label').textContent = t('post');
$('#cmPostFab').setAttribute('aria-label', t('post'));
$('#cmComposerClose').innerHTML = ic('x');
$('#cmDetailBack').innerHTML = ic('arrow-left');
$('#cmDetailMenu').innerHTML = ic('more-horizontal');
$('#cmSearchBack').innerHTML = ic('arrow-left');
$('#cmLightboxX').innerHTML = ic('x');
$('#cmCommentsSend').innerHTML = ic('send');
$('#cmComposerCamera .cm-photo-btn-ic').innerHTML = ic('camera');
$('#cmComposerGallery .cm-photo-btn-ic').innerHTML = ic('image');
$('#cmComposerPreviewX').innerHTML = ic('x');
$('#cmOffline').innerHTML = ic('wifi-off', 16) + `<span>${t('offline')}</span>`;

/* --------------------------------------------------------- nav height (§4.12) */
const navEl = document.querySelector('.m-nav') || document.querySelector('.bottom-nav') || document.querySelector('nav');
if (navEl && window.ResizeObserver) {
  new ResizeObserver(() => document.documentElement.style.setProperty('--bottom-nav-h', navEl.offsetHeight + 'px')).observe(navEl);
}

/* ------------------------------------------------------------- avatar (§3.5) */
function avatarNode(handle, official, size) {
  const span = el('span', `cm-avatar cm-avatar--${size}`);
  if (official) { span.classList.add('is-vc'); span.innerHTML = ic('badge-check', size === 56 ? 28 : 16); return span; }
  const name = esc(handle || 'farmer');
  const hue = Math.abs([...name].reduce((a, c) => (a * 31 + c.charCodeAt(0)) | 0, 0)) % 360;
  span.style.background = `hsl(${hue} 45% 28%)`;
  span.textContent = name.replace(/[^a-z0-9]/gi, '').slice(0, 2).toUpperCase() || 'FA';
  return span;
}

/* --------------------------------------------------------------- history §5.1 */
function pushOverlay(id) { history.pushState({ overlay: id }, ''); }
window.addEventListener('popstate', () => { closeTopOverlay(true); });
window.addEventListener('pageshow', (event) => {
  if (!event.persisted) return;
  while (closeTopOverlay(true)) { /* close every transient layer in z-order */ }
  if (history.state && history.state.overlay) history.replaceState({}, document.title, location.href);
});

const overlayReturnFocus = new WeakMap();
// Composer draft lifecycle: one pending draft write at most (no intervals), a
// session counter so callbacks from a closed composer cannot touch a newer one,
// and a flush hook that runs when the composer closes by any route.
let composerSession = 0;
let composerDraftTimer = null;
let composerFlush = null;
function stopComposerDraftTimer() {
  if (composerDraftTimer) { clearTimeout(composerDraftTimer); composerDraftTimer = null; }
}
function composerClosed() {
  if (composerFlush) { try { composerFlush(); } catch (e) { /* storage unavailable */ } }
  composerFlush = null;
  stopComposerDraftTimer();
  composerSession += 1;          // in-flight publish callbacks from this session become stale
}
// Remove the saved draft only when it still holds the text that was published.
function clearPublishedDraft(publishedBody) {
  try {
    const stored = JSON.parse(localStorage.getItem(composerDraftKey) || '{}') || {};
    if (String(stored.body || '').trim() === publishedBody) localStorage.removeItem(composerDraftKey);
  } catch (e) { /* storage unavailable */ }
}
const SCROLL_LOCK_SHEETS = ['#cmLightbox', '#cmComposer', '#cmCommentsSheet', '#cmHandleSheet', '#cmPostMenu', '#cmSortSheet'];
function syncScrollLock() {
  const locked = SCROLL_LOCK_SHEETS.some((sel) => { const n = $(sel); return !!n && !n.hidden; });
  document.documentElement.classList.toggle('cm-modal-open', locked);
}
function dismissOverlay(node, historyAlreadyPopped = false) {
  if (!node) return false;
  if (node.id === 'cmComposer') composerClosed();
  node.hidden = true;
  syncScrollLock();
  if (!historyAlreadyPopped && history.state && history.state.overlay) history.replaceState({}, document.title, location.href);
  const returnTo = overlayReturnFocus.get(node);
  if (returnTo && returnTo.isConnected && typeof returnTo.focus === 'function') returnTo.focus({ preventScroll: true });
  overlayReturnFocus.delete(node);
  return true;
}
function closeTopOverlay(historyAlreadyPopped = false) {
  const open = ['#cmLightbox', '#cmDetail', '#cmComposer', '#cmCommentsSheet', '#cmSearch', '#cmHandleSheet', '#cmPostMenu', '#cmSortSheet']
    .map((s) => $(s)).find((n) => n && !n.hidden);
  return open ? dismissOverlay(open, historyAlreadyPopped) : false;
}
document.addEventListener('keydown', (event) => {
  if (event.key === 'Escape' && closeTopOverlay()) event.stopPropagation();
});
// Focus trap for modal dialogs: Tab and Shift+Tab wrap inside the open aria-modal dialog, so focus
// cannot reach the page behind it. The options menu has its own trap (it is not aria-modal).
document.addEventListener('keydown', (event) => {
  if (event.key !== 'Tab') return;
  const modal = Array.from(document.querySelectorAll('[aria-modal="true"]')).find((n) => !n.hidden && n.getClientRects().length > 0);
  if (!modal) return;
  const items = Array.from(modal.querySelectorAll('button, [href], input:not([type="hidden"]), select, textarea, [tabindex]:not([tabindex="-1"])'))
    .filter((n) => !n.disabled && n.getClientRects().length > 0 && !n.closest('[hidden]'));
  if (!items.length) return;
  const i = items.indexOf(document.activeElement);
  if (!event.shiftKey && (i === -1 || i === items.length - 1)) { event.preventDefault(); items[0].focus(); }
  else if (event.shiftKey && (i <= 0)) { event.preventDefault(); items[items.length - 1].focus(); }
});
document.addEventListener('click', (event) => {
  const closer = event.target.closest('[data-close]');
  if (!closer) return;
  const sheet = closer.closest('.cm-sheet, .cm-full');
  if (sheet) dismissOverlay(sheet);
});
function openOverlay(sel) {
  const node = $(sel);
  overlayReturnFocus.set(node, document.activeElement);
  node.hidden = false;
  syncScrollLock();
  pushOverlay(sel);
  return node;
}

/* ---------------------------------------------------------------- toasts §4.18 */
let toastTimer = null;
function toast(msg, actionLabel, action) {
  const node = $('#cmToast');
  node.hidden = false;
  node.textContent = msg;
  if (actionLabel) {
    const b = el('button', 'cm-more', actionLabel);
    b.onclick = () => { node.hidden = true; action && action(); };
    node.appendChild(b);
  }
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { node.hidden = true; }, 3000);
}

/* ------------------------------------------------------------------- API */
function csrf() { return boot.csrf || ''; }
async function api(path, body, method = 'GET', signal = null) {
  const opts = method === 'GET' ? { credentials: 'same-origin', cache: 'no-store' } : {
    method, credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf() },
    body: JSON.stringify(body || {}),
  };
  if (signal) opts.signal = signal;
  const url = path.includes('?') || method === 'GET'
    ? API + path + (method === 'GET' && body ? '?' + new URLSearchParams(body) : '')
    : API + path;
  let res;
  try {
    res = await fetch(url, opts);
  } catch (e) {
    if (e && e.name === 'AbortError') return { ok: false, error: { code: 'aborted', message: 'Request superseded' } };
    // Factual trigger only (2026-12-13 user: "it openly says offline" while
    // loading): the strip appears when a request ACTUALLY fails — never just
    // because navigator.onLine is false (proxied webviews often lie about it).
    const off = $('#cmOffline');
    if (off) off.hidden = false;
    const message = window.VayumaFeedback
      ? window.VayumaFeedback.failureText('offline', 0)
      : (boot.lang === 'sw' ? 'Muunganisho umekatika. Jaribu tena.' : 'Connection interrupted. Please try again.');
    return { ok: false, error: { code: 'offline', message } };
  }
  const off = $('#cmOffline');
  if (off) off.hidden = true;
  if (res.status === 204) return { ok: true, data: {} };
  const j = await res.json().catch(() => ({ ok: false, error: { code: 'server' } }));
  if (!res.ok || !j || j.ok !== true) {
    const code = j && j.error && j.error.code;
    const message = window.VayumaFeedback
      ? window.VayumaFeedback.responseText({ error: j && j.error, status: res.status }, code)
      : (boot.lang === 'sw' ? 'Hatukuweza kukamilisha ombi hili. Jaribu tena.' : 'We couldn’t complete that just now. Please try again.');
    return Object.assign({}, j || {}, { ok: false, error: Object.assign({}, (j && j.error) || {}, { code: code || 'server', message }) });
  }
  return j;
}

/* ------------------------------------------------------- offline outbox §5.4 */
const outboxKey = 'cm_outbox';
let outboxFlushing = false;
function readOutbox() {
  try {
    const value = JSON.parse(localStorage.getItem(outboxKey) || '[]');
    return Array.isArray(value) ? value.filter((item) => item && item.endpoint && item.body) : [];
  } catch (_) { return []; }
}
function outboxPush(item) {
  try {
    const q = readOutbox();
    // Bind queued writes to the signed-in community profile so a shared-device
    // account switch can never replay one farmer's read/mutation under another.
    item.profile_id = Number((boot.profile && boot.profile.id) || 0);
    // Coalesce repeated read receipts; retain mutation IDs for idempotent writes.
    const signature = item.endpoint === 'notifications_read.php' && item.body && item.body.all
      ? `notifications_read:all:${item.profile_id}` : '';
    if (!signature || !q.some((entry) => entry._signature === signature && entry.profile_id === item.profile_id)) {
      if (signature) item._signature = signature;
      if (q.length >= 100) { toast(boot.lang === 'sw' ? 'Mabadiliko hayajahifadhiwa. Unganisha mtandao ujaribu tena.' : 'This change could not be saved. Reconnect and try again.'); return false; }
      q.push(item);
      localStorage.setItem(outboxKey, JSON.stringify(q));
    }
    toast(boot.lang === 'sw' ? 'Imehifadhiwa kwenye kifaa · itasawazishwa mtandao ukirudi' : 'Saved on this device · will sync when connected');
    return true;
  } catch (_) {
    toast(boot.lang === 'sw' ? 'Mabadiliko hayajahifadhiwa kwenye kifaa hiki. Jaribu tena.' : 'This change could not be saved on this device. Please try again.');
    return false;
  }
}
async function outboxFlush() {
  if (outboxFlushing) return;
  const q = readOutbox();
  const profileId = Number((boot.profile && boot.profile.id) || 0);
  if (!q.length || profileId < 1) return;
  const eligible = q.filter((item) => Number(item.profile_id) === profileId);
  const deferred = q.filter((item) => Number(item.profile_id) > 0 && Number(item.profile_id) !== profileId);
  if (!eligible.length) return;
  outboxFlushing = true;
  const retry = [];
  try {
    for (let index = 0; index < eligible.length; index++) {
      const item = eligible[index];
      const result = await api(item.endpoint, item.body, 'POST');
      if (!result || !result.ok) {
        // Keep every action that the server has not explicitly confirmed. This
        // includes expired sessions and rejected requests; never report sync or
        // discard a farmer's local change on an auth/security response.
        retry.push(...eligible.slice(index));
        break; // avoid a burst of doomed requests during an outage
      }
      // The server confirmed a replayed save: reflect it on the card and in the post state, so the
      // card no longer shows a stale unsaved state until the next reload.
      if (item.endpoint === 'bookmark.php' && item.body && item.body.post_key) {
        const card = Array.from(document.querySelectorAll('.cm-card')).find((c) => c.dataset.key === String(item.body.post_key));
        if (card && card._post) card._post.saved = !!item.body.saved;
        const btn = card && card.querySelector('button[aria-label="Save"]');
        if (btn) { btn.innerHTML = ic(item.body.saved ? 'bookmark-check' : 'bookmark'); btn.classList.toggle('is-saved', !!item.body.saved); }
      }
    }
    try { localStorage.setItem(outboxKey, JSON.stringify(deferred.concat(retry))); } catch (_) { /* keep app usable */ }
  } finally { outboxFlushing = false; }
}
window.addEventListener('online', () => {
  $('#cmOffline').hidden = true;
  outboxFlush();
  // Keep already-rendered cards mounted to preserve reading position. Only
  // rebuild when the previous network failure left the feed empty.
  if (!state.loading) {
    if (state.rendered.size === 0) renderFeed(false);
    else checkForNewPosts(true);
  }
});
// 2026-12-14 user master prompt: the strip shows ONLY when
// navigator.onLine === false or fetch() throws a genuine network error
// (api() catch below) — never on HTTP 200 empty lists or backend SQL errors.
// The false-positive root cause was CSS: [hidden] lost to .cm-offline's
// display rule, so the strip showed no matter what JS did (fixed in CSS).
window.addEventListener('offline', () => { $('#cmOffline').hidden = false; });
// (2026-12-13) no boot-time 'offline' from navigator.onLine — see api() catch.

/* ----------------------------------------------------- seen tracking §5.5 */
function trackSeen(id, node) {
  if (state.seen.has(id)) return;
  state.seen.add(id);
  if (!state.seenTimer) {
    state.seenTimer = setInterval(flushSeen, 4000);
  }
  state.pendingSeen = state.pendingSeen || [];
  state.pendingSeen.push(id);
}
function flushSeen(recap) {
  const ids = state.pendingSeen || [];
  if (!ids.length) return;
  state.pendingSeen = [];
  const body = JSON.stringify({ ids, csrf: csrf(), recap: !!recap });
  try {
    if (navigator.sendBeacon) navigator.sendBeacon(API + 'mark_seen.php', new Blob([body], { type: 'application/json' }));
    else api('mark_seen.php', { ids }, 'POST');
  } catch (e) { /* beacon best effort */ }
}
document.addEventListener('visibilitychange', () => { if (document.hidden) flushSeen(); });
window.addEventListener('pagehide', () => flushSeen());

/* --------------------------------------------------------- card rendering §4.5 */
function fmtCount(n) {
  n = Number(n) || 0;
  if (n >= 1000) return (n / 1000).toFixed(1).replace('.0', '') + 'k';
  return String(n);
}
function buildCard(post) {
  const card = el('article', 'cm-card');
  card.dataset.id = post.id;
  // Post key and post reference let a replayed (queued) save update this card and its state.
  if (postRef(post)) { card.dataset.key = postRef(post); card._post = post; }
  // Farmer posts and VAYUMA Research cards are visually distinct (see community-premium.css).
  const researchCard = String(post.source_id || '').startsWith('research:');
  card.classList.add(researchCard ? 'cm-card--research' : 'cm-card--farmer');

  // meta row — 2026-12-13 X/Reddit avatar-first layout (user order):
  // avatar | display name + verified badge + time + follow | r/circle + @handle
  const meta = el('div', 'cm-meta');
  const hasProfile = !!post.author.handle && !post.author.is_external;
  const av = avatarNode(hasProfile ? post.author.handle : post.author.display_name, post.author.is_official, 32);
  av.classList.add('cm-meta__avatar');
  if (hasProfile) {
    av.setAttribute('role', 'link');
    av.setAttribute('aria-label', post.author.display_name || post.author.handle);
    av.onclick = (e) => { e.stopPropagation(); openProfile(post.author.handle); };
  }
  meta.appendChild(av);
  const who = el('div', 'cm-who');
  const top = el('div', 'cm-who__top');
  const nameSpan = el('span', 'cm-name', post.author.display_name || post.author.handle);
  if (hasProfile) nameSpan.onclick = (e) => { e.stopPropagation(); openProfile(post.author.handle); };
  top.appendChild(nameSpan);
  if (post.author.is_official) {
    const badge = el('span', 'cm-badge-vc');
    badge.innerHTML = ic('badge-check', 16);
    badge.setAttribute('aria-label', 'Verified Vayuma agronomy account');
    top.appendChild(badge);
  }
  top.appendChild(el('span', 'cm-dot', '·'));
  top.appendChild(el('span', 'cm-time', post.display_time || t('field_guide')));
  if (!post.author.is_official && !post.author.is_external && !post.author.is_following && post.type === 'farmer_live') {
    const followBtn = el('button', 'cm-follow', t('follow'));
    followBtn.onclick = (e) => { e.stopPropagation(); toggleFollow(post.author, followBtn); };
    top.appendChild(followBtn);
  }
  const isResearchItem = String(post.source_id || '').startsWith('research:');
  {
    const moreBtn = el('button', 'cm-iconbtn');
    moreBtn.style.cssText = 'margin-left:auto;width:44px;height:44px;min-width:44px';
    moreBtn.innerHTML = ic('more-horizontal');
    moreBtn.setAttribute('aria-label', 'Post menu');
    moreBtn.onclick = (e) => { e.stopPropagation(); openPostMenu(post); };
    top.appendChild(moreBtn);
  }
  who.appendChild(top);
  const sub = el('div', 'cm-who__sub');
  const circleLink = el('a', 'cm-circle-link', post.circle.name);
  circleLink.href = '#';
  circleLink.onclick = (e) => { e.preventDefault(); e.stopPropagation(); openCircle(post.circle.slug); };
  sub.appendChild(circleLink);
  sub.appendChild(el('span', 'cm-dot', '·'));
  if (post.author.is_external) {
    sub.appendChild(el('span', 'cm-handle-link', t('external_source')));
  } else {
    const handleLink = el('a', 'cm-handle-link', '@' + post.author.handle);
    handleLink.href = '#';
    handleLink.onclick = (e) => { e.preventDefault(); e.stopPropagation(); openProfile(post.author.handle); };
    sub.appendChild(handleLink);
  }
  who.appendChild(sub);
  meta.appendChild(who);
  card.appendChild(meta);

  // chips
  const chips = el('div', 'cm-chips');
  if (researchCard) chips.appendChild(el('span', 'cm-chip cm-chip--research', 'VAYUMA Research'));
  if (post.flair) {
    const chip = el('span', `cm-chip cm-chip--${post.flair}`, post.flair === 'tip' ? 'Farmer tip, not verified' : t(post.flair) || post.flair);
    chips.appendChild(chip);
  }
  if (post.county) {
    const c = el('span', 'cm-county');
    c.innerHTML = ic('map-pin', 12) + '<span>' + esc(post.county) + '</span>';
    chips.appendChild(c);
  }
  if ((post.badges || []).includes('recap')) {
    const r = el('span', 'cm-chip cm-chip--recap');
    r.innerHTML = ic('refresh-cw', 12) + '<span>' + t('seasonal_recap') + '</span>';
    chips.appendChild(r);
  }
  if ((post.badges || []).includes('pending_review')) {
    chips.appendChild(el('span', 'cm-chip cm-chip--alert', 'Under review'));
  }
  if (chips.children.length) card.appendChild(chips);

  // title + body
  const title = el('h2', 'cm-card-title', post.title);
  title.tabIndex = 0;
  card.appendChild(title);
  if (post.body) {
    const body = el('div', 'cm-card-body', post.body);
    card.appendChild(body);
    const more = el('button', 'cm-more', '…more');
    more.onclick = (e) => { e.stopPropagation(); body.classList.add('is-open'); more.remove(); };
    if (post.body.length > 160) card.appendChild(more);
  }
  const sourceAttribution = communitySourceAttribution(post);

  // image frame §4.5
  if (post.image && post.image.url) {
    if (state.dataSaver) {
      const ds = el('div', 'cm-datasaver');
      ds.innerHTML = ic('image', 24) + '<span>Tap to load photo (about 50 KB)</span>';
      ds.onclick = (e) => { e.stopPropagation(); state.dataSaver = false; renderFeed(); };
      card.appendChild(ds);
    } else {
      const frame = el('div', 'cm-imgframe');
      frame.style.background = post.image.color || 'var(--surface-2)';
      const img = el('img');
      img.src = post.image.url;
      img.alt = post.title;
      img.width = post.image.w || 640;
      img.height = post.image.h || 400;
      img.loading = $$('.cm-card img').length === 0 ? 'eager' : 'lazy';
      if (img.loading === 'eager') img.fetchPriority = 'high';
      img.decoding = 'async';
      setCommunityImageFallback(img, post.image.url, () => frame.replaceWith(imgLoadError(card)));
      img.onclick = (e) => { e.stopPropagation(); openLightbox(post); };
      frame.appendChild(img);
      if (post.image.credit) {
        const credit = el('button', 'cm-credit', post.image.credit);
        credit.onclick = (e) => { e.stopPropagation(); openCreditSheet(post); };
        frame.appendChild(credit);
      }
      card.appendChild(frame);
    }
  }

  // Source credit sits at the bottom of the card, below text and image.
  if (sourceAttribution) card.appendChild(el('div', 'cm-source-row', sourceAttribution));

  // Publisher cards are attribution-only, not VAYUMA-authored posts: they have
  // no VAYUMA vote/comment record and therefore expose no misleading actions.
  if (isResearchItem) {
    const sourceUrl = post.source && post.source.url;
    if (sourceUrl) {
      const sourceLink = el('a', 'cm-source-row', 'View original publisher item');
      sourceLink.href = sourceUrl;
      sourceLink.target = '_blank';
      sourceLink.rel = 'noopener noreferrer';
      sourceLink.addEventListener('click', (event) => event.stopPropagation());
      card.appendChild(sourceLink);
    }
    card.addEventListener('click', () => { if (sourceUrl) window.open(sourceUrl, '_blank', 'noopener'); });
  } else {
    const actions = el('div', 'cm-actions');
    const vote = buildVote(post, () => renderFeed());
    actions.appendChild(vote);
    const cmt = el('button', 'cm-cmt-pill');
    cmt.innerHTML = ic('message-square', 18) + `<span>${post.comment_count > 0 ? fmtCount(post.comment_count) : t('comment')}</span>`;
    cmt.onclick = (e) => { e.stopPropagation(); toggleInlineComments(post, card, cmt); };
    actions.appendChild(cmt);
    const right = el('div', 'cm-right');
    const saveBtn = el('button');
    saveBtn.innerHTML = ic(post.saved ? 'bookmark-check' : 'bookmark');
    if (post.saved) saveBtn.classList.add('is-saved');
    saveBtn.setAttribute('aria-label', t('save'));
    saveBtn.onclick = (e) => { e.stopPropagation(); toggleSave(post, saveBtn); };
    const shareBtn = el('button');
    shareBtn.innerHTML = ic('share-2');
    shareBtn.setAttribute('aria-label', t('share'));
    shareBtn.onclick = (e) => { e.stopPropagation(); sharePost(post); };
    right.appendChild(saveBtn);
    right.appendChild(shareBtn);
    actions.appendChild(right);
    card.appendChild(actions);
    card.addEventListener('click', () => openDetail(postRef(post)));
  }
  return card;
}

function communitySourceAttribution(post) {
  if (!post || !post.source_id) return ''; // farmer/official cards carry their byline, not an "Adapted from" row
  const source = post.source || {};
  const label = source.name || post.source_name || '';
  if (!label) return '';
  const parts = [label];
  const publishedRaw = post.source_published_at || post.published_at || '';
  if (publishedRaw) {
    const published = new Date(String(publishedRaw).replace(' ', 'T'));
    if (!Number.isNaN(published.getTime())) {
      parts.push(new Intl.DateTimeFormat(boot.lang === 'sw' ? 'sw-KE' : 'en-KE', { dateStyle: 'medium' }).format(published));
    }
  }
  const tier = String(post.source_license_tier || source.license || '');
  const license = tier === 'metadata_only_attribution_required' ? t('license_metadata')
    : tier === 'metadata_review_required' ? t('license_review')
    : tier === 'cc_by_4_0_attribution_required' ? t('license_cc')
    : '';
  if (license) parts.push(license);
  return parts.join(' · ');
}

function setCommunityImageFallback(img, rawUrl, onFail) {
  img.onerror = () => {
    if (!img.dataset.proxyTried) {
      let path = String(rawUrl || '');
      try { path = new URL(path, location.href).pathname.replace(/^\//, ''); } catch (e) {}
      if (/^uploads\/u\/\d{4}\/\d{2}\/[a-f0-9]{40}\.(?:webp|jpe?g|png)$/i.test(path)) {
        img.dataset.proxyTried = '1';
        img.src = 'community_image.php?f=' + encodeURIComponent(path);
        return;
      }
    }
    if (onFail) onFail();
  };
}
function imgLoadError(card) {
  const d = el('div', 'cm-datasaver');
  d.innerHTML = ic('image', 24) + '<span>' + t('photo_failed') + '</span>';
  return d;
}

function buildVote(post, rerender) {
  const wrap = el('div', 'cm-vote');
  if (post.my_vote === 1) wrap.classList.add('is-upvoted');
  if (post.my_vote === -1) wrap.classList.add('is-downvoted');
  const up = el('button');
  up.innerHTML = ic('arrow-big-up');
  up.setAttribute('aria-label', 'Upvote');
  if (post.my_vote === 1) up.classList.add('is-up');
  const score = el('span', 'cm-score', post.score === 0 ? 'Vote' : fmtCount(post.score));
  const down = el('button');
  down.innerHTML = ic('arrow-big-down');
  down.setAttribute('aria-label', 'Downvote');
  if (post.my_vote === -1) down.classList.add('is-down');
  const doVote = (v) => {
    if (!boot.profile || !boot.profile.handle) { openHandleSheet(); return; }
    const previousVote = post.my_vote;
    const previousScore = post.score;
    const next = previousVote === v ? 0 : v;
    const direction = next === 1 ? 'up' : next === -1 ? 'down' : 'clear';
    // Mutation ids must stay unique per tap AND fit the 64-char server
    // limit. Prefixing with post_key (up to 64 hex chars) made the server
    // truncate the timestamp/random suffix away, so every tap on a
    // 64-hex-key postkey carried the SAME mutation id and vote.php
    // deduplicated real subsequent votes as retries.
    const mutationId = 'cm-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10);
    const body = { post_key: post.post_key, direction, client_mutation_id: mutationId };
    const paintVote = () => {
      up.classList.toggle('is-up', post.my_vote === 1);
      down.classList.toggle('is-down', post.my_vote === -1);
      wrap.classList.toggle('is-upvoted', post.my_vote === 1);
      wrap.classList.toggle('is-downvoted', post.my_vote === -1);
      score.textContent = post.score === 0 ? 'Vote' : fmtCount(post.score);
    };
    up.disabled = down.disabled = true;
    up.setAttribute('aria-busy', 'true');
    down.setAttribute('aria-busy', 'true');
    // Offline: the vote is not applied to the UI (it was never confirmed by the server).
    const keepPendingLocally = () => {
      toast('You are offline. Your vote was not saved.');
      paintVote();
      return false;
    };
    api('vote.php', body, 'POST')
      .then((j) => {
        if (!j || !j.ok) {
          if (j && j.error && j.error.code === 'offline') { keepPendingLocally(); return; }
          toast(j && j.error && j.error.message ? j.error.message : (boot.lang === 'sw' ? 'Kura haikuhifadhiwa. Jaribu tena.' : 'Your vote wasn’t saved. Please try again.'));
          return;
        }
        post.score = Number(j.data.score) || 0;
        post.my_vote = Number(j.data.user_vote) || 0;
        paintVote();
      })
      .catch(() => { keepPendingLocally(); })
      .finally(() => {
        up.disabled = down.disabled = false;
        up.removeAttribute('aria-busy');
        down.removeAttribute('aria-busy');
      });
  };
  up.onclick = (e) => { e.stopPropagation(); doVote(1); };
  down.onclick = (e) => { e.stopPropagation(); doVote(-1); };
  wrap.appendChild(up); wrap.appendChild(score); wrap.appendChild(down);
  return wrap;
}

/* ------------------------------------------------------------ feed loading §5.3 */
/* Screen Deck nonce (2026-12-12 shuffle algorithms): separates two open
 * screens of the same surface so their feeds never show the same slice at the
 * same time; the server keeps it in the cursor for the whole scroll session. */
// 2026-12-15: the nonce follows the boot screen (boot.screenNonce) so page 2+
// keeps walking the same deck the server painted on page 1; a fresh random is
// only the fallback (e.g. feed rendered without the boot payload).
let screenNonce = (boot && boot.screenNonce) || Math.random().toString(36).slice(2, 8);
// Generation id for the For You deck: one per page load, rotated only by a deliberate refresh.
function newFeedSeed() {
  const raw = crypto.randomUUID ? crypto.randomUUID() : Math.random().toString(36).slice(2) + Date.now().toString(36);
  return raw.replace(/[^A-Za-z0-9_-]/g, '').slice(0, 40) || 'seed';
}
function currentFeedSeed() {
  if (!state.feedSeed) state.feedSeed = newFeedSeed();
  return state.feedSeed;
}
function persistFeedCursor(data, pending = false) {
  if (!data || typeof data !== 'object') return;
  const timestamp = typeof data.since_ts === 'string' ? data.since_ts : '';
  const sequence = typeof data.since_seq === 'string' ? data.since_seq : '';
  const validTs = /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}$/.test(timestamp);
  const validSeq = /^[a-f0-9]{16,64}$/.test(sequence);
  if (pending) {
    if (validTs) state.pendingSinceTs = timestamp;
    if (validSeq) state.pendingSinceSeq = sequence;
  } else {
    if (validTs) state.sinceTs = timestamp;
    if (validSeq) state.sinceSeq = sequence;
    state.pendingSinceTs = '';
    state.pendingSinceSeq = '';
  }
  try {
    localStorage.setItem(`vayuma_cm_cursor_v1:${state.deviceId}`, JSON.stringify({
      since_ts: state.sinceTs, since_seq: state.sinceSeq,
      pending_ts: state.pendingSinceTs, pending_seq: state.pendingSinceSeq,
    }));
  } catch (_) { /* cursor persistence is best-effort; live polling remains available */ }
}
/* Feed freshness: polling is metadata-only while scrolling. It never changes
 * visible posts or advances the unread baseline until the reader taps the pill. */
let newPostPollBusy = false;
function newPostButtonLabel(count) {
  const shown = count > 20 ? '20+' : String(count);
  return t('show_new_count').replace('{count}', shown);
}
/** The three control levels as one view object, resolved by community-routing.js. */
function feedView() {
  return {
    tab: state.tab, sort: state.sort, range: state.range, filter: state.filter,
    county: state.county, circle: state.circle, query: state.query, filterType: state.filterType,
  };
}
/** Identity for a card, detail view, comment thread or hide/report: the post_key when present. */
function postRef(post) {
  if (!post) return '';
  return post.post_key ? String(post.post_key) : (post.id == null ? '' : String(post.id));
}
/** The numeric database id, or '' for research and other key-only posts. */
function numericId(post) {
  return post && /^\d+$/.test(String(post.id == null ? '' : post.id)) ? String(post.id) : '';
}
/** Only the default (legacy) Latest view can be polled for new posts; see checkForNewPosts. */
function pollableView() {
  const plan = resolveFeedRequest(feedView());
  return plan.lane === 'legacy' && plan.params.sort === 'new';
}
function showConflict(reason) {
  const note = $('#cmConflictNote');
  if (!note) return;
  note.textContent = reason ? (CONFLICT_COPY[reason] || '') : '';
  note.hidden = !reason;
}
function openCircle(slug) { switchTab('circle', slug); }

function feedRequestParams() {
  const plan = resolveFeedRequest(feedView());
  const base = plan.lane === 'legacy' ? plan.params : { tab: state.tab, sort: 'new', circle: '', type: '', q: '' };
  return Object.assign({}, base, {
    limit: 20, nonce: screenNonce,
    session_nonce: state.sessionNonce,
    device_id: state.deviceId,
    since_ts: state.sinceTs || '',
    since_seq: state.sinceSeq || '',
    exclude_keys: state.excludeKeys.slice(0, 60).join(','),
  });
}
async function checkForNewPosts(force = false) {
  // Polling counts the default Latest request only, so the pill matches what the reader sees.
  if (!pollableView()) return null;
  if (newPostPollBusy || state.loading || document.hidden) return null;
  if (!force && Date.now() - state.lastNewCheck < 60000) return null;
  newPostPollBusy = true;
  const params = Object.assign(feedRequestParams(), {
    mode: 'latest', poll: '1', since_ts: state.sinceTs || '', since_seq: state.sinceSeq || '',
  });
  try {
    const j = await api('feed.php', params, 'GET');
    // 503 / migrate: artifact not yet built — poller stays silent, no stale re-render
    if (!j || !j.ok) {
      if (j && j.error && j.error.code === 'migrate') {
        // Artifact not built yet — hide new-posts pill, stay silent
        newPostsPill.hidden = true;
        state.fabNewCount = 0;
        state.newerCount = 0;
        state.pendingSinceTs = '';
        state.pendingSinceSeq = '';
        const countEl = fab.querySelector('.cm-fab__count');
        if (countEl) countEl.textContent = '';
      }
      return false;
    }
    if (!j.data) return false;
    persistFeedCursor(j.data, true);
    state.lastNewCheck = Date.now();
    // `new_count` is authoritative server metadata for the current baseline.
    // Never retain a locally-maximized count after posts are removed or become
    // ineligible; polling only updates this indicator and never paints cards.
    const newCount = Math.max(0, Math.floor(Number(j.data.new_count) || 0));
    if (j.data.pool_version) state.poolVersion = j.data.pool_version;
    if (j.data.session_nonce) state.sessionNonce = j.data.session_nonce;
    // Keep the original unread baseline until the user loads the new rows;
    // advancing it during polling would make the pill disappear on the next poll.
    state.fabNewCount = newCount;
    state.newerCount = newCount;
    newPostsPill.hidden = newCount < 1;
    if (newCount > 0) {
      newPostsPill.textContent = newPostButtonLabel(newCount);
      newPostsPill.setAttribute('aria-label', newPostButtonLabel(newCount));
    }
    const countEl = fab.querySelector('.cm-fab__count');
    if (countEl) countEl.textContent = newCount > 20 ? '20+' : (newCount ? String(newCount) : '');
    return newCount;
  } finally {
    newPostPollBusy = false;
  }
}
window.addEventListener('focus', () => checkForNewPosts(true));
document.addEventListener('visibilitychange', () => { if (!document.hidden) checkForNewPosts(true); });
setInterval(checkForNewPosts, 30000);
function skeleton() {
  const s = el('div', 'cm-skeleton');
  s.innerHTML = '<div class="sk" style="width:55%;height:14px;margin-bottom:10px"></div><div class="sk" style="height:18px;margin-bottom:8px"></div><div class="sk" style="height:18px;width:80%;margin-bottom:12px"></div><div class="sk" style="aspect-ratio:16/10;border-radius:12px;margin-bottom:12px"></div><div class="sk" style="width:60%;height:16px"></div>';
  return s;
}

// Be tolerant of older rows with incomplete optional metadata: malformed
// cards used to be skipped after marking their ids rendered, which could make
// the visible count smaller than the API page and permanently lose those rows.
function safeCard(post) {
  if (!post || (post.id == null && post.post_key == null)) return null;
  // Map new decoupled-feed post_key → legacy id shape so the rest of the
  // module (buildCard, openDetail, vote, comments) works unchanged.
  if (post.id == null && post.post_key) post.id = post.post_key;
  if (post.circle_slug && (!post.circle || !post.circle.name)) {
    post.circle = { name: post.circle_slug, slug: post.circle_slug, accent: '#10B981' };
  }
  // Only real connector sources become an attribution row; a bare editorial
  // desk label must never render as "Adapted from …" on VAYUMA's own cards.
  if (!post.source && post.source_name) {
    post.source = {
      name: post.source_name,
      title: post.source_title || '',
      url: '',
      license: post.source_license_tier || '',
      year: post.source_year == null ? null : Number(post.source_year),
    };
  }
  if (post.image_path && (!post.image || !post.image.url)) {
    post.image = { url: post.image_path, w: post.image_w || 800, h: post.image_h || 600, color: post.image_color, kind: post.image_kind, credit: post.image_credit };
  }
  if (!post.body && typeof post.summary === 'string') post.body = post.summary;
  if (post.body_paragraphs && Array.isArray(post.body_paragraphs) && post.body_paragraphs.length && !post.body) {
    post.body = post.body_paragraphs.join(' ');
  }
  if (post.my_vote == null && post.user_vote != null) post.my_vote = Number(post.user_vote) || 0;
  if (post.saved == null && post.bookmarked != null) post.saved = post.bookmarked === true || Number(post.bookmarked) === 1;
  post.author = post.author || {};
  if (!post.author.handle) {
    if (post.source_id && (post.source_name || post.desk_label)) {
      // External feed content has no VAYUMA profile: present the source as
      // the byline and never mark it as an official VAYUMA account.
      post.author.handle = '';
      post.author.display_name = post.source_name || post.desk_label;
      post.author.is_official = false;
      post.author.is_external = true;
    } else {
      post.author.handle = 'vayuma_desk';
      post.author.display_name = post.desk_label || 'VAYUMA Desk';
      post.author.is_official = true;
      post.author.is_external = false;
    }
  } else {
    // Server-provided authors (farmer and official profiles) are
    // authoritative: never force the official badge on.
    post.author.is_official = !!post.author.is_official;
    post.author.is_external = false;
  }
  post.circle = post.circle || {};
  post.circle.slug = post.circle.slug || '';
  post.circle.name = post.circle.name || t('community');
  post.type = post.type || post.post_type || 'vc_guide';
  post.title = post.title || t('community');
  post.body = post.body || '';
  post.score = Number(post.score) || 0;
  post.comment_count = Number(post.comment_count) || 0;
  state.postById.set(String(post.id), post);
  if (post.post_key) state.postById.set(String(post.post_key), post);
  try {
    return buildCard(post);
  } catch (e) {
    return null;
  }
}

function syncLoadMore() {
  const button = $('#cmLoadMore');
  if (!button) return;
  button.hidden = !state.cursor && !state.loadingAppend;
  button.disabled = !!state.loadingAppend;
  button.setAttribute('aria-busy', state.loadingAppend ? 'true' : 'false');
  button.textContent = state.loadingAppend ? t('loading_more') : t('load_more');
}
function resetEndNote() {
  const note = $('#cmEndNote');
  if (!note) return;
  note.hidden = true;
  note.dataset.built = '';
  note.textContent = '';
}
function resetFeedState() {
  state.generation++;
  if (state.requestController) state.requestController.abort();
  state.requestController = null;
  state.loading = false;
  state.loadingAppend = false;
  state.cursor = null;
  state.ended = false;
  state.emptyStreak = 0;
  state.autoRetries = 0;
  state.rendered.clear();
  state.headId = 0;
  state.newerCount = 0;
  newPostsPill.hidden = true;
  newPostsPill.disabled = false;
  resetEndNote();
  syncLoadMore();
}
async function renderFeed(append = false) {
  if (state.loading) return;
  state.loading = true;
  state.loadingAppend = !!append;
  const generation = state.generation;
  const controller = new AbortController();
  state.requestController = controller;
  syncLoadMore();
  const finish = () => {
    if (generation !== state.generation) return;
    state.loading = false;
    state.loadingAppend = false;
    if (state.requestController === controller) state.requestController = null;
    syncLoadMore();
  };
  const mount = $('#cmFeed');
  mount.querySelectorAll(append ? '.cm-load-error' : '.cm-errcard').forEach((notice) => notice.remove());
  if (!append) {
    if (!mount.childElementCount) {
      mount.textContent = '';
      const stack = el('div', 'cm-skeleton-stack');
      for (let i = 0; i < 6; i++) stack.appendChild(skeleton());
      mount.appendChild(stack);
    }
    state.ended = false;
    resetEndNote();
  }
  const plan = resolveFeedRequest(feedView());
  showConflict(plan.reason);
  if (!plan.lane) {
    // A stated conflict: no request is sent. The reason is shown instead of posts.
    state.loading = false;
    state.loadingAppend = false;
    if (state.requestController === controller) state.requestController = null;
    mount.textContent = '';
    state.ended = true;
    syncLoadMore();
    return;
  }
  const pageSize = append ? { limit: 25 } : { limit: 30 };
  const cursorParams = { cursor: append ? state.cursor || '' : '', ...pageSize };
  // A fresh load starts a walk with the current feed seed; paging keeps the walk's seed.
  if (!append || !state.walkSeed) state.walkSeed = currentFeedSeed();
  const generationParams = (plan.lane === 'legacy' && state.tab === 'foryou') ? { generation: state.walkSeed } : {};
  const params = plan.lane === 'mixed'
    ? Object.assign({ ...cursorParams, nonce: screenNonce, session_nonce: state.sessionNonce }, plan.params)
    : Object.assign({
      ...cursorParams, ...generationParams, range: state.range, nonce: screenNonce, session_nonce: state.sessionNonce,
      type: state.filterType || '', q: state.query || '',
      device_id: state.deviceId, since_ts: state.sinceTs || '', since_seq: state.sinceSeq || '',
      exclude_keys: state.excludeKeys.slice(0, 60).join(','),
    }, plan.params);
  let j;
  const bootFeedHasArtifactCursor = boot.feed
    && /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}$/.test(boot.feed.since_ts || '')
    && /^[a-f0-9]{16,64}$/.test(boot.feed.since_seq || '')
    && Array.isArray(boot.feed.posts)
    && boot.feed.posts.every((post) => post && /^[a-f0-9]{32,64}$/.test(post.post_key || ''));
  const useBootPage = !append && state.tab === 'foryou' && state.sort === 'new'
    && state.filter === 'all' && !state.circle
    && !state.filterType && !state.query && bootFeedHasArtifactCursor && boot.feed.posts.length > 0;
  if (useBootPage) {
    j = { ok: true, data: boot.feed };
    boot.feed = null;
  } else {
    // One request generation owns one result. A superseded tab/filter request
    // is aborted and can never paint stale rows into the newly-selected view.
    j = await api('feed.php', params, 'GET', controller.signal);
  }
  if (generation !== state.generation) return;
  if (!append && state.rendered.size === 0 && !mount.querySelector('.cm-card')) mount.textContent = '';
  if (!j.ok) {
    if (j.error && j.error.code === 'aborted') { finish(); return; }
    // Keep the page's server-rendered DB snapshot visible as a visual-only
    // stale cache if the live request fails. Do not adopt its cursor or advance
    // polling state: only a successful feed response owns pagination metadata.
    if (!append && state.rendered.size === 0 && state.tab === 'foryou' && state.sort === 'new'
      && !state.circle && !state.filterType && !state.query
      && boot.feed && Array.isArray(boot.feed.posts)) {
      const cached = document.createDocumentFragment();
      for (const post of boot.feed.posts) {
        if (!post || (post.id == null && post.post_key == null)) continue;
        const key = String(post.id == null ? post.post_key : post.id);
        if (state.rendered.has(key)) continue;
        const node = safeCard(post);
        if (!node) continue;
        state.rendered.add(key);
        cached.appendChild(node);
        observeCard(key, node);
      }
      if (cached.childNodes.length) mount.appendChild(cached);
    }
    const offline = j && j.error && j.error.code === 'offline';
    const migrate = j && j.error && j.error.code === 'migrate';
    if (migrate) {
      newPostsPill.hidden = true;
      state.fabNewCount = 0;
      state.newerCount = 0;
      const countEl = fab.querySelector('.cm-fab__count');
      if (countEl) countEl.textContent = '';
      if (!append && state.rendered.size === 0) mount.textContent = '';
      state.cursor = null;
      finish();
      return;
    }
    const err = el('div', 'cm-errcard' + (append ? ' cm-load-error' : ''));
    const errorCopy = el('div', null, migrate ? t('feed_error_migrate') : (offline ? t('feed_error_offline') : t('feed_error')));
    err.appendChild(errorCopy);
    if (!append && state.rendered.size > 0 && state.feedLoadedAt) {
      const updatedAt = new Date(state.feedLoadedAt);
      if (!Number.isNaN(updatedAt.getTime())) {
        const time = new Intl.DateTimeFormat(boot.lang === 'sw' ? 'sw-KE' : 'en-KE', { dateStyle: 'medium', timeStyle: 'short' }).format(updatedAt);
        err.appendChild(el('div', 'cm-stale-feed-time', t('showing_cached_feed').replace('{time}', time)));
      }
    }
    const retry = el('button', null, append ? t('load_more') : t('retry'));
    retry.onclick = () => {
      err.remove();
      renderFeed(append);
    };
    err.appendChild(retry);
    mount.appendChild(err);
    finish();
    if (!append && !offline && state.autoRetries < 3) {
      state.autoRetries++;
      const wait = 4000 * state.autoRetries;
      setTimeout(() => { if (!state.loading && generation === state.generation) renderFeed(false); }, wait);
    }
    return;
  }
  state.autoRetries = 0;
  state.feedLoadedAt = new Date().toISOString();
  // Capture server-issued diversification metadata
  if (j.data) {
    state.poolVersion = j.data.pool_version || null;
    if (j.data.session_nonce) state.sessionNonce = j.data.session_nonce;
    if (j.data.has_more !== undefined) state.ended = !j.data.has_more;
  }
    const posts = (j.data && Array.isArray(j.data.posts)) ? j.data.posts : [];
  if (!posts.length && !append && state.rendered.size === 0) {
    persistFeedCursor(j.data, false);
    const invite = el('div', 'cm-empty-invite');
    invite.appendChild(el('div', null, (state.filterType || state.query) ? t('empty_filter') : t('empty_feed')));
    if (state.filterType || state.query) {
      const clear = el('button', 'cm-primary', t('clear_filters'));
      clear.onclick = clearFeedFilters;
      invite.appendChild(clear);
    } else {
      const post = el('button', 'cm-primary', '+ Post Update');
      post.onclick = () => openComposer();
      invite.appendChild(post);
    }
    mount.appendChild(invite);
    state.cursor = null;
    state.ended = true;
    finish();
    return;
  }
  let painted = 0;
  const fragment = document.createDocumentFragment();
  const now = Date.now();
  for (const post of posts) {
    if (!post || (post.id == null && post.post_key == null)) continue;
    const cardId = post.id == null ? post.post_key : post.id;
    const key = String(cardId);
    if (state.rendered.has(key)) continue;
    const node = safeCard(post);
    if (!node) continue;
    state.rendered.add(key);
    // Track in exposure ring buffer (anti-repeat across sessions)
    state.excludeKeys.push(key);
    if (state.excludeKeys.length > 300) state.excludeKeys = state.excludeKeys.slice(-300);
    try {
      const raw = localStorage.getItem('vayuma_cm_seen_v1') || '[]';
      const arr = JSON.parse(raw);
      if (!Array.isArray(arr)) throw new Error('not array');
      arr.push({ post_key: key, ts: now });
      localStorage.setItem('vayuma_cm_seen_v1', JSON.stringify(arr.slice(-300)));
    } catch (e) { /* localStorage unavailable */ }
    fragment.appendChild(node);
    painted++;
    observeCard(cardId, node);
  }
  mount.appendChild(fragment);
  if (!append && (painted > 0 || posts.length === 0)) persistFeedCursor(j.data, false);
  const topId = posts.reduce((max, post) => Math.max(max, Number(post && post.id) || 0), 0);
  if (!append && topId) state.headId = topId;
  state.cursor = (j.data && j.data.next_cursor) || null;
  if (painted > 0) state.emptyStreak = 0;
  if ((!posts.length || painted === 0) && state.cursor) {
    // Deduped or shuffled pages can contain no new cards while the cursor still
    // advances. Continue walking, but cap the streak so a broken cursor cannot
    // loop forever; twelve pages accommodates the large feed buckets.
    state.emptyStreak = (state.emptyStreak || 0) + 1;
    if (state.emptyStreak <= 12) {
      state.loading = false;
      renderFeed(true);
      return;
    }
  }
  if (!state.cursor) {
    state.ended = true;
    if (state.rendered.size > 0) renderEndModule();
  } else {
    state.ended = false;
    resetEndNote();
  }
  finish();
}

function renderEndModule() {
  const note = $('#cmEndNote');
  if (!note) return;
  note.hidden = false;
  if (note.dataset.built === '1') return;
  note.dataset.built = '1';
  note.textContent = '';
  note.appendChild(el('div', 'cm-endfeed__title', t('all_caught')));
  note.appendChild(el('div', 'cm-endfeed__sub', t('keep_exploring')));
  const wrap = el('div', 'cm-endfeed__chips');
  for (const c of (boot.circles || []).slice(0, 8)) {
    const b = el('button', 'cm-pill', c.name);
    b.onclick = () => { note.hidden = true; note.dataset.built = ''; switchTab('circle', c.slug); };
    wrap.appendChild(b);
  }
  note.appendChild(wrap);
  const row = el('div', 'cm-endfeed__row');
  const top = el('button', 'cm-ghost', t('top_week'));
  top.onclick = () => { note.hidden = true; note.dataset.built = ''; state.sort = 'top'; state.range = 'week'; switchTab('foryou'); };
  row.appendChild(top);
  note.appendChild(row);
}

function observeCard(id, node) {
  if (!window.IntersectionObserver) return;
  let dwellTimer = null;
  const readableHeight = () => Math.min(120, Math.max(64, window.innerHeight * 0.2));
  const visibleEnough = (entry) => {
    if (!entry.isIntersecting) return false;
    const rect = entry.intersectionRect || {};
    return (Number(rect.height) || 0) >= readableHeight() && (Number(rect.width) || 0) > 0;
  };
  const io = new IntersectionObserver((entries) => {
    for (const entry of entries) {
      if (!visibleEnough(entry)) {
        if (dwellTimer) clearTimeout(dwellTimer);
        dwellTimer = null;
        continue;
      }
      if (dwellTimer) continue;
      dwellTimer = setTimeout(() => {
        const rect = node.getBoundingClientRect();
        const visible = Math.max(0, Math.min(rect.bottom, window.innerHeight) - Math.max(rect.top, 0));
        if (visible >= readableHeight() && rect.right > 0 && rect.left < window.innerWidth) trackSeen(id, node);
        io.disconnect();
      }, 1000);
    }
  }, { threshold: [0, 0.05, 0.15] });
  io.observe(node);
}

const sentinel = $('#cmSentinel');
if (window.IntersectionObserver) {
  new IntersectionObserver((entries) => {
    if (entries.some((e) => e.isIntersecting) && !state.ended && !state.loading && state.cursor) {
      renderFeed(true);
    }
  }, { rootMargin: '2000px' }).observe(sentinel);
}

/* --------------------------------------------- floating New posts §5.3b */
// 2026-12-15 user: a floating refresh control for new posts — it appears when
// the background poll finds fresh content while the reader is scrolled down;
// tapping it jumps to the top and repaints the fresh first page.
const newPostsPill = el('button', 'cm-newposts');
newPostsPill.hidden = true;
newPostsPill.setAttribute('aria-live', 'polite');
document.body.appendChild(newPostsPill);
(function newPostsStyles() {
  const st = document.createElement('style');
  st.textContent = '.cm-newposts{position:fixed;left:50%;top:calc(var(--hdr-h,56px) + var(--strip-h,48px) + 48px + env(safe-area-inset-top,0px) + 8px);transform:translateX(-50%);'
    + 'max-width:calc(100vw - 24px);z-index:calc(var(--z-hdr,50) + 2);padding:10px 18px;'
    + 'border-radius:999px;background:#10B981;color:#04120C;font:700 13px/1 var(--font-sans,sans-serif);'
    + 'border:0;box-shadow:0 8px 24px rgba(16,185,129,.35);cursor:pointer}'
    + '.cm-newposts[hidden]{display:none}';
  document.head.appendChild(st);
})();

/* ------------------------------------------------------- X-style scroll FAB §5 */
const fab = el('button', 'cm-fab');
fab.hidden = true;
fab.setAttribute('aria-label', t('refresh'));
fab.innerHTML = '<span class="cm-fab__arrow">↑</span><span class="cm-fab__count" aria-hidden="true"></span>';
document.body.appendChild(fab);
(function fabStyles() {
  const st = document.createElement('style');
  st.textContent = '.cm-fab{position:fixed;right:max(16px,env(safe-area-inset-right));'
    + 'bottom:var(--dock-float-bottom,108px);'
    + 'z-index:70;width:56px;height:56px;border-radius:50%;background:#10B981;color:#fff;'
    + 'border:0;box-shadow:0 8px 24px rgba(16,185,129,.35);cursor:pointer;'
    + 'display:flex;align-items:center;justify-content:center;flex-direction:column;'
    + 'font:700 11px/1.2 var(--font-sans,sans-serif);transition:transform 220ms var(--ease),opacity 220ms var(--ease);}'
    + '.cm-fab[hidden]{display:none}'
    + '.cm-fab:hidden{transform:translateY(20px);opacity:0}'
    + '.cm-fab__arrow{font-size:20px;line-height:1;}'
    + '.cm-fab__count{font-size:10px;margin-top:2px;background:rgba(0,0,0,.25);border-radius:10px;padding:1px 6px;}'
    + '.cm-fab:active{transform:scale(.92)}';
  document.head.appendChild(st);
})();
function updateFabVisibility() {
  const y = window.scrollY || 0;
  const vp = window.innerHeight;
  const show = y > 420 || y > vp * 1.2;
  if (show && !state.fabVisible) {
    state.fabVisible = true;
    fab.hidden = false;
    requestAnimationFrame(() => { fab.style.transform = 'translateY(0)'; fab.style.opacity = '1'; });
  } else if (!show && state.fabVisible) {
    state.fabVisible = false;
    fab.style.transform = 'translateY(20px)';
    fab.style.opacity = '0';
    setTimeout(() => { if (!state.fabVisible) fab.hidden = true; }, 220);
  }
  state.fabScrollY = y;
  // Update FAB badge when new posts waiting
  if (state.fabNewCount > 0) {
    const countEl = fab.querySelector('.cm-fab__count');
    if (countEl) countEl.textContent = state.fabNewCount > 20 ? '20+' : String(state.fabNewCount);
  }
}
window.addEventListener('scroll', updateFabVisibility, { passive: true });
window.addEventListener('resize', updateFabVisibility);
fab.onclick = async () => {
  if (state.fabNewCount > 0) {
    // Explicit retrieval inserts at the head while preserving the reader's
    // current card/viewport anchor; never jump them away from their position.
    await showNewPosts();
  } else {
    await smoothFeedToTop();
    await checkForNewPosts(true);
  }
};
function smoothFeedToTop() {
  const reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  window.scrollTo({ top: 0, behavior: reduceMotion ? 'auto' : 'smooth' });
  return new Promise((resolve) => {
    const started = Date.now();
    const check = () => {
      if (window.scrollY <= 4 || Date.now() - started > 900) { resolve(); return; }
      requestAnimationFrame(check);
    };
    check();
  });
}
let manualRefreshBusy = false;
async function refreshFeedManually() {
  if (manualRefreshBusy) return;
  manualRefreshBusy = true;
  // Serialize with an active pagination/filter request rather than reporting a
  // false failure or letting two feed operations race on the same cursor.
  const idleDeadline = Date.now() + 5000;
  while (state.loading && Date.now() < idleDeadline) await new Promise((resolve) => setTimeout(resolve, 50));
  if (state.loading) {
    manualRefreshBusy = false;
    toast(t('feed_error'));
    return;
  }
  // Rotate session nonce on manual refresh for fresh diversification
  state.sessionNonce = crypto.randomUUID ? crypto.randomUUID() : Math.random().toString(36).slice(2) + Date.now().toString(36);
  // A deliberate refresh starts a new For You generation. Existing walks keep their own seed
  // (walkSeed), so no loaded card or cursor is disturbed; the new seed takes effect at the next fresh load.
  state.feedSeed = newFeedSeed();
  const button = $('#cmRefreshBtn');
  const status = $('#cmFeedStatus');
  if (button) { button.disabled = true; button.setAttribute('aria-busy', 'true'); button.classList.add('is-syncing'); }
  if (status) { status.textContent = t('refreshing'); status.hidden = false; }
  try {
    const count = await checkForNewPosts(true);
    if (count === false || count === null) toast(t('feed_error'));
    else if (count > 0 && (window.scrollY || 0) <= 2) await showNewPosts();
    else if (count === 0) toast(t('no_new_posts'));
    // When scrolled, leave the new-post pill in place: the reader decides when
    // to insert updates, and showNewPosts restores their visible card anchor.
  } catch (e) {
    toast(t('feed_error'));
  } finally {
    manualRefreshBusy = false;
    if (button) { button.disabled = false; button.setAttribute('aria-busy', 'false'); button.classList.remove('is-syncing'); }
    if (status) status.hidden = true;
  }
}
(function enablePullDownRefresh() {
  const hint = $('#cmPullHint');
  const hintText = $('#cmPullHintText');
  let startY = 0;
  let startX = 0;
  let distance = 0;
  let tracking = false;
  // "At the very top" with a 1px tolerance: sub-pixel scroll offsets and a
  // scroll that is still settling must not silently disarm the gesture, while
  // anything meaningfully scrolled stays out of reach of pull-to-refresh.
  const atTop = () => (window.scrollY || 0) <= 1;
  const reset = () => {
    tracking = false;
    distance = 0;
    hint.classList.remove('is-pulling');
    hintText.textContent = t('pull_refresh');
  };
  document.addEventListener('touchstart', (event) => {
    const target = event.target;
    tracking = event.touches.length === 1 && !state.loading && !manualRefreshBusy
      && atTop()
      && target instanceof Element
      && !!target.closest('#cmPullHint, #cm-feed');
    startY = tracking ? event.touches[0].clientY : 0;
    startX = tracking ? event.touches[0].clientX : 0;
    distance = 0;
  }, { passive: true });
  document.addEventListener('touchmove', (event) => {
    if (!tracking || event.touches.length !== 1) return;
    const dx = event.touches[0].clientX - startX;
    const dy = event.touches[0].clientY - startY;
    // A horizontal gesture and upward/normal feed scrolling remain native.
    // A downward gesture begun at the document top is the deliberate refresh
    // gesture; cancel only that movement so the page stays anchored at scrollY=0.
    if (Math.abs(dx) > Math.abs(dy) || dy <= 0) { reset(); return; }
    if (!atTop()) { reset(); return; }
    distance = dy;
    if (distance > 0 && event.cancelable) event.preventDefault();
    if (distance > 12) {
      hint.classList.add('is-pulling');
      hintText.textContent = distance >= 75 ? t('pull_release') : t('pull_refresh');
    } else if (hint.classList.contains('is-pulling')) {
      hint.classList.remove('is-pulling');
      hintText.textContent = t('pull_refresh');
    }
  }, { passive: false });
  document.addEventListener('touchend', () => {
    const shouldRefresh = tracking && distance >= 75 && atTop()
      && !state.loading && !manualRefreshBusy;
    reset();
    // Deliberate pull-to-refresh keeps the reader in place and checks for new
    // posts; the explicit toolbar control uses the same feed-only behavior.
    if (shouldRefresh) refreshFeedManually();
  }, { passive: true });
  document.addEventListener('touchcancel', reset, { passive: true });
  document.addEventListener('visibilitychange', () => {
    if (document.hidden) reset();
  });
  window.addEventListener('pageshow', reset);
})();

function captureFeedAnchor() {
  const cards = $$('#cmFeed .cm-card');
  const card = cards.find((node) => {
    const rect = node.getBoundingClientRect();
    return rect.bottom > 0 && rect.top < window.innerHeight;
  });
  if (!card) return { scrollY: window.scrollY || 0, card: null, top: 0 };
  return { scrollY: window.scrollY || 0, card, top: card.getBoundingClientRect().top };
}
function restoreFeedAnchor(anchor) {
  requestAnimationFrame(() => {
    if (anchor.card && anchor.card.isConnected) {
      const shift = anchor.card.getBoundingClientRect().top - anchor.top;
      if (Math.abs(shift) > 1) window.scrollBy(0, shift);
    } else {
      const shift = (window.scrollY || 0) - anchor.scrollY;
      if (Math.abs(shift) > 1) window.scrollBy(0, -shift);
    }
  });
}
// One-shot intent for the next showNewPosts() call: the pill returns the reader to the top.
let newPostsToTopNext = false;
async function showNewPosts() {
  const toTop = newPostsToTopNext;
  newPostsToTopNext = false;
  if (!pollableView()) return null;
  if (state.loading || !state.sinceTs) return;
  const generation = state.generation;
  const anchor = captureFeedAnchor();
  newPostsPill.disabled = true;
  newPostsPill.setAttribute('aria-busy', 'true');
  newPostsPill.textContent = t('load_new');
  state.loading = true;
  const posts = [];
    let newCursor = '';
    let expectedCount = 0;
  let cursorResponse = null;
  let failed = null;
  try {
    // Newer results are keyset-paged as well; even a large burst is prepended
    // without replacing the reader's current cards or moving their viewport.
    for (let page = 0; page < 1000; page++) {
      const controller = new AbortController();
      state.requestController = controller;
      const params = Object.assign(feedRequestParams(), { since_ts: state.sinceTs || '', since_seq: state.sinceSeq || '', include_posts: 1, limit: 200 });
      if (newCursor) params.new_cursor = newCursor;
      const j = await api('feed.php', params, 'GET', controller.signal);
      if (generation !== state.generation) return;
      if (!j || !j.ok || !j.data) {
        if (j && j.error && j.error.code === 'migrate') failed = '__migrate__';
        else failed = (j && j.error && j.error.message) || t('feed_error');
        break;
      }
      if (page === 0) cursorResponse = j.data;
      const batch = Array.isArray(j.data.posts) ? j.data.posts : [];
      if (page === 0) expectedCount = Number(j.data.new_count) || 0;
      if (!batch.length) break;
      posts.push(...batch);
      newCursor = typeof j.data.new_cursor === 'string' ? j.data.new_cursor : '';
      if (!j.data.new_has_more || !newCursor || posts.length >= expectedCount) break;
    }
    if (generation !== state.generation) return;
    if (!failed && expectedCount > posts.length) failed = t('feed_error');
    if (failed === '__migrate__') {
      newPostsPill.hidden = true;
      state.fabNewCount = 0;
      state.newerCount = 0;
      const countEl = fab.querySelector('.cm-fab__count');
      if (countEl) countEl.textContent = '';
      return;
    }
    if (failed) {
      toast(failed);
      return;
    }
    const mount = $('#cmFeed');
    let inserted = 0;
    for (let i = posts.length - 1; i >= 0; i--) {
      const post = posts[i];
      if (!post || (post.id == null && post.post_key == null)) continue;
      const cardId = post.id == null ? post.post_key : post.id;
      const key = String(cardId);
      if (state.rendered.has(key)) continue;
      const node = safeCard(post);
      if (!node) continue;
      state.rendered.add(key);
      mount.prepend(node);
      observeCard(cardId, node);
      inserted++;
    }
    if (posts.length) state.headId = Math.max(state.headId, ...posts.map((post) => Number(post.id) || 0));
    if (cursorResponse) persistFeedCursor(cursorResponse, false);
    state.newerCount = 0;
    state.lastNewCheck = Date.now();
    newPostsPill.hidden = true;
    state.fabNewCount = 0;
    const fabCountEl = fab.querySelector('.cm-fab__count');
    if (fabCountEl) fabCountEl.textContent = '';
    if (toTop) smoothFeedToTop();
    else if (anchor.scrollY > 2) restoreFeedAnchor(anchor);
    if (inserted) toast(t('feed_updated'));
    else toast(t('no_new_posts'));
  } finally {
    if (generation === state.generation) {
      state.loading = false;
      state.requestController = null;
      syncLoadMore();
      newPostsPill.disabled = false;
      newPostsPill.setAttribute('aria-busy', 'false');
      if (!newPostsPill.hidden) newPostsPill.textContent = newPostButtonLabel(state.newerCount);
    }
  }
}
newPostsPill.onclick = () => { newPostsToTopNext = true; showNewPosts(); };
$('#cmRefreshBtn').addEventListener('click', refreshFeedManually);
if (cmFilterToggle) {
  cmFilterToggle.addEventListener('click', () => {
    const controls = $('#cmFeedControls');
    const open = !controls.classList.contains('is-open');
    controls.classList.toggle('is-open', open);
    cmFilterToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
  });
}
$('#cmLoadMore').addEventListener('click', () => { if (state.cursor && !state.loading) renderFeed(true); });
function applyFeedFilters() {
  state.query = ($('#cmFeedSearch').value || '').trim();
  state.filterType = $('#cmFeedType').value || '';
  buildStrip();
  resetFeedState();
  renderFeed(false);
}
function clearFeedFilters() {
  $('#cmFeedSearch').value = '';
  $('#cmFeedType').value = '';
  applyFeedFilters();
}
let feedSearchTimer = null;
$('#cmFeedSearch').addEventListener('input', () => {
  clearTimeout(feedSearchTimer);
  feedSearchTimer = setTimeout(applyFeedFilters, 320);
});
$('#cmFeedType').addEventListener('change', applyFeedFilters);

/* ------------------------------------------------- stationary header §4.1 */
// Keep one Post action visible: the sticky header action at the top, then the
// existing fixed FAB once the reader scrolls into the archive. This avoids
// duplicate controls and keeps the floating target above the shared dock.
(function postFabVisibility() {
  const fab = $('#cmPostFab');
  const hdrBtn = $('#cmPostBtn');
  function syncFab() {
    // Brief: a persistent Create Post action above the shared dock on mobile. The header
    // duplicate is hidden on mobile in community-premium.css.
    const scrolled = true;
    fab.classList.toggle('cm-fab-hidden', !scrolled);
    fab.setAttribute('aria-hidden', scrolled ? 'false' : 'true');
    fab.tabIndex = scrolled ? 0 : -1;
    if (hdrBtn) hdrBtn.classList.toggle('cm-postbtn-away', scrolled);
  }
  window.addEventListener('scroll', syncFab, { passive: true });
  window.addEventListener('resize', syncFab);
  syncFab();
  document.addEventListener('click', (ev) => {
    const target = ev.target;
    if (!(target instanceof Element)) return;
    if (target.closest('.cm-screen-title, .cm-title') && !target.closest('button, a, input, select, textarea, label')) {
      window.scrollTo({ top: 0, behavior: 'smooth' });
    }
  });
})();

(function steadyHeader() {
  const header = $('#cmHeader');
  const strip = $('#cmStrip');
  if (header) header.classList.remove('is-hidden');
  if (strip) strip.classList.remove('is-hidden');
})();

/* ---------------------------------------------------------------- strip §4.2 */
// 2026-12-14 (user: "remove subreddit/category friction ... category pills
// purely as optional filters (All, Following, Crops, Livestock)"): the strip is
// four filter pills + a secondary circles browser — never a wall of categories.
const CIRCLE_GROUPS = GROUP_CIRCLES;

function setFilter(filter) {
  closeView();
  state.filter = filter;
  if (filter !== 'kenya') state.county = '';
  if (state.tab === 'circle') state.tab = 'foryou';
  state.circle = null;
  resetFeedState();
  buildStrip();
  renderFeed(false);
}
function syncCountyRow() {
  const row = $('#cmCountyRow');
  if (!row) return;
  const select = $('#cmCountyFilter');
  if (select && !select.options.length) {
    select.appendChild(el('option', null, t('all_kenya')));
    select.options[0].value = '';
    for (const name of (boot.counties || [])) select.appendChild(el('option', null, name));
  }
  row.hidden = state.filter !== 'kenya';
  if (select) select.value = state.county || '';
}
$('#cmCountyFilter') && $('#cmCountyFilter').addEventListener('change', (ev) => {
  state.county = ev.target.value || '';
  resetFeedState();
  renderFeed(false);
});

// Strip, two groups separated by a rule:
//   tabs    (where posts come from): For You, Me (My Posts, only with a handle), Following
//   filters (what kind of post):    All, Crops, Livestock, Kenya
// Sort lives in the sort sheet, so neither group changes the sort.
function buildStrip() {
  const strip = $('#cmStrip');
  strip.textContent = '';
  const addPill = (label, active, onClick, aria, group) => {
    const p = el('button', 'cm-pill' + (active ? ' is-active' : ''), label);
    p.type = 'button';
    p.setAttribute('aria-label', aria || label);
    p.setAttribute('aria-pressed', active ? 'true' : 'false');
    if (group) p.dataset.group = group;
    p.onclick = onClick;
    strip.appendChild(p);
  };
  addPill(t('for_you'), state.tab === 'foryou', () => switchTab('foryou'), t('for_you'), 'tab');
  if (boot.profile && boot.profile.handle) {
    addPill(t('me'), state.tab === 'me', () => switchTab('me'), t('me'), 'tab');
  }
  addPill(t('following'), state.tab === 'following', () => switchTab('following'), t('following'), 'tab');
  const rule = el('span', 'cm-strip__rule');
  rule.setAttribute('aria-hidden', 'true');
  strip.appendChild(rule);
  addPill(t('all'), state.filter === 'all', () => setFilter('all'), t('all'), 'filter');
  addPill(t('crops'), state.filter === 'crops', () => setFilter(state.filter === 'crops' ? 'all' : 'crops'), t('crops'), 'filter');
  addPill(t('livestock'), state.filter === 'livestock', () => setFilter(state.filter === 'livestock' ? 'all' : 'livestock'), t('livestock'), 'filter');
  addPill(t('kenya'), state.filter === 'kenya', () => setFilter(state.filter === 'kenya' ? 'all' : 'kenya'), t('kenya'), 'filter');
  addPill(t('circles') + ' ›', false, () => openCircles(), t('circles'));
  syncCountyRow();
  syncRail();
}

// Left rail (desktop) mirrors the strip: same state, same handlers. Buttons never invent a
// separate state; they call the existing tab, filter and sheet functions.
function syncRail() {
  const rail = $('.cm-rail--left');
  if (!rail) return;
  rail.querySelectorAll('[data-cm-tab]').forEach((btn) => {
    const active = btn.dataset.cmTab === state.tab;
    btn.classList.toggle('is-active', active);
    btn.setAttribute('aria-pressed', active ? 'true' : 'false');
  });
  rail.querySelectorAll('[data-cm-filter]').forEach((btn) => {
    const active = btn.dataset.cmFilter === state.filter;
    btn.classList.toggle('is-active', active);
    btn.setAttribute('aria-pressed', active ? 'true' : 'false');
  });
  const me = $('#cmRailMe');
  if (me) me.hidden = !(boot.profile && boot.profile.handle);
}

function bindRail() {
  const rail = $('.cm-rail--left');
  if (!rail) return;
  rail.querySelectorAll('[data-cm-tab]').forEach((btn) => {
    btn.addEventListener('click', () => switchTab(btn.dataset.cmTab));
  });
  rail.querySelectorAll('[data-cm-filter]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const f = btn.dataset.cmFilter;
      setFilter(f === 'all' || state.filter === f ? 'all' : f);
    });
  });
  rail.querySelectorAll('[data-cm-action]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const action = btn.dataset.cmAction;
      if (action === 'post') openComposer();
      else if (action === 'circles') openCircles();
      else if (action === 'notifications') { const bell = $('#cmBellBtn'); if (bell) bell.click(); }
    });
  });
  // The right rail Kenya shortcut is a filter button too.
  $$('.cm-rail--right [data-cm-filter]').forEach((btn) => {
    btn.addEventListener('click', () => setFilter(state.filter === 'kenya' ? 'all' : 'kenya'));
  });
  syncRail();
}

function switchTab(tab, circle) {
  closeView();
  state.scrollPos[state.tab + (state.circle || '')] = window.scrollY;
  state.tab = tab;
  state.circle = circle || null;
  resetFeedState();
  buildStrip();
  const key = tab + (circle || '');
  renderFeed(false).then(() => window.scrollTo(0, state.scrollPos[key] || 0));
}

/* ------------------------------------------------------------ sort sheet §4.3 */
/* Primary sort segments: Latest (new) and Trending. Best/Top live under More. */
function syncSortControls() {
  const primary = state.sort === 'trending' ? 'trending' : (state.sort === 'new' ? 'new' : '');
  for (const [id, key] of [['#cmSortLatest', 'new'], ['#cmSortTrending', 'trending']]) {
    const b = $(id);
    if (!b) continue;
    b.setAttribute('aria-pressed', primary === key ? 'true' : 'false');
    b.classList.toggle('is-active', primary === key);
  }
  const more = $('#cmSortLabel');
  if (more) {
    more.textContent = (state.sort === 'best' || state.sort === 'top')
      ? (state.sort === 'top' && state.range && state.range !== 'all' ? `${t('top')} · ${state.range}` : t(state.sort))
      : t('more');
  }
  const moreBtn = $('#cmSortBtn');
  if (moreBtn) moreBtn.classList.toggle('is-active', state.sort === 'best' || state.sort === 'top');
}
for (const [id, key] of [['#cmSortLatest', 'new'], ['#cmSortTrending', 'trending']]) {
  const b = $(id);
  if (!b) continue;
  b.onclick = () => {
    if (state.sort === key) return;
    state.sort = key;
    state.range = 'all';
    syncSortControls();
    resetFeedState();
    renderFeed(false);
  };
}
syncSortControls();
$('#cmSortBtn').onclick = () => {
  const rows = $('#cmSortRows');
  rows.textContent = '';
  const opts = [['best', t('best')], ['top', t('top')]];
  for (const [key, label] of opts) {
    const r = el('button', 'cm-row', (state.sort === key ? '● ' : '○ ') + label);
    r.onclick = () => {
      state.sort = key;
      state.range = key === 'top' ? state.range : 'all';
      syncSortControls();
      dismissOverlay($('#cmSortSheet'));
      resetFeedState();
      renderFeed(false);
    };
    rows.appendChild(r);
    if (key === 'top') {
      for (const rng of ['day', 'week', 'month', 'all']) {
        const rr = el('button', 'cm-row', `   ${rng}`);
        rr.onclick = () => {
          state.sort = 'top'; state.range = rng;
          syncSortControls();
          dismissOverlay($('#cmSortSheet'));
          resetFeedState();
          renderFeed(false);
        };
        rows.appendChild(rr);
      }
    }
  }
  openOverlay('#cmSortSheet');
};

/* --------------------------------------------------------------- me sheet §4.4 */
/* --------------------------------------------- community options (header)
 * My profile, Saved posts, My circles, Language, Data saver, Community rules
 * and Help. A compact popover anchored to the header trigger: not a sheet, and
 * not a second navigation dock. The Me toolbar button stays removed. */
const optionsBtn = $('#cmOptionsBtn');
const optionsMenu = $('#cmOptionsMenu');
if (optionsBtn) optionsBtn.innerHTML = ic('more-horizontal');
function optionItems() { return optionsMenu ? Array.from(optionsMenu.querySelectorAll('[role="menuitem"]')) : []; }
function closeOptionsMenu(restoreFocus = true) {
  if (!optionsMenu || optionsMenu.hidden) return;
  optionsMenu.hidden = true;
  optionsBtn.setAttribute('aria-expanded', 'false');
  if (restoreFocus && optionsBtn.isConnected) optionsBtn.focus({ preventScroll: true });
}
function placeOptionsMenu() {
  const r = optionsBtn.getBoundingClientRect();
  const top = Math.round(r.bottom + 6);
  const viewportH = window.visualViewport ? window.visualViewport.height : window.innerHeight;
  optionsMenu.style.top = top + 'px';
  optionsMenu.style.right = Math.max(8, Math.round(window.innerWidth - r.right)) + 'px';
  optionsMenu.style.maxHeight = Math.max(120, viewportH - top - 8) + 'px';
}
function buildOptionsRows() {
  const p = boot.profile;
  const rows = $('#cmOptionsRows');
  rows.textContent = '';
  const item = (label, fn) => {
    const b = el('button', 'cm-row cm-options-item', label);
    b.type = 'button';
    b.setAttribute('role', 'menuitem');
    b.onclick = () => fn(b);
    rows.appendChild(b);
    return b;
  };
  const act = (fn) => () => { closeOptionsMenu(false); fn(); };
  item('My profile', act(() => openProfile(p && p.handle)));
  item('Saved posts (Playbook)', act(() => openProfile(p && p.handle, 'saved')));
  item('My circles', act(() => openCircles()));
  item('Language: ' + (boot.lang === 'sw' ? 'Kiswahili' : 'English'), act(() => {
    boot.lang = boot.lang === 'sw' ? 'en' : 'sw';
    L = I18N[boot.lang];
    api('profile_update.php', { lang: boot.lang }, 'POST');
    buildStrip();
    toast(boot.lang === 'sw' ? 'Limebadilishwa' : 'Language changed');
  }));
  item('Data saver: ' + (state.dataSaver ? 'On' : 'Off'), (b) => {
    state.dataSaver = !state.dataSaver;
    b.textContent = 'Data saver: ' + (state.dataSaver ? 'On' : 'Off');
    api('profile_update.php', { data_saver: state.dataSaver }, 'POST');
    state.rendered.clear();
    renderFeed(false);
  });
  item('Community rules', act(() => toast('1 Be respectful · 2 Share what you tried · 3 Read the label · 4 No selling · 5 Ask permission for photos')));
  item('Help', act(() => toast('Ask Vayuma AI from any post menu')));
}
function openOptionsMenu() {
  buildOptionsRows();
  optionsMenu.hidden = false;
  optionsBtn.setAttribute('aria-expanded', 'true');
  placeOptionsMenu();
  const first = optionItems()[0];
  if (first) first.focus({ preventScroll: true });
}
if (optionsBtn && optionsMenu) {
  optionsBtn.setAttribute('aria-expanded', 'false');
  optionsBtn.onclick = (e) => { e.stopPropagation(); if (optionsMenu.hidden) openOptionsMenu(); else closeOptionsMenu(); };
  document.addEventListener('click', (e) => {
    if (optionsMenu.hidden || optionsMenu.contains(e.target) || optionsBtn.contains(e.target)) return;
    closeOptionsMenu(false);                       // outside click: close, do not steal focus
  });
  window.addEventListener('resize', () => closeOptionsMenu(false));
  document.addEventListener('keydown', (event) => {
    if (optionsMenu.hidden) return;
    if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); closeOptionsMenu(); return; }
    if (event.key !== 'Tab') return;
    const items = optionItems();
    if (!items.length) return;
    const i = items.indexOf(document.activeElement);
    event.preventDefault();                        // focus stays inside the menu while it is open
    const next = event.shiftKey ? (i <= 0 ? items.length - 1 : i - 1) : (i === -1 || i === items.length - 1 ? 0 : i + 1);
    items[next].focus({ preventScroll: true });
  });
}

/* ------------------------------------------------------------ post menu §4.7 */

/* Post-level preference key: only server-persistable keys (16 or 64 hex) qualify. */
function postSignalKey(post) {
  const k = post && typeof post.post_key === 'string' ? post.post_key.toLowerCase() : '';
  return /^[a-f0-9]{16,64}$/.test(k) ? k : '';
}
const signalInflight = new Set();
const SIGNAL_UNAVAILABLE_COPY = 'Saving preferences is waiting for the database update. Nothing was saved.';
/** Persists Interested / Show more like this through post_signal.php. The UI reflects only
 *  server-confirmed state; a failed or unavailable request leaves the menu unchanged. */
async function setPostSignal(post, signal, active) {
  const key = postSignalKey(post);
  if (!key) { toast('This post cannot take a preference yet.'); return; }
  const guard = key + ':' + signal;
  if (signalInflight.has(guard)) return;
  signalInflight.add(guard);
  const result = await api('post_signal.php', { post_key: key, signal, active: active ? 1 : 0 }, 'POST');
  signalInflight.delete(guard);
  if (result && result.ok) {
    post.signals = Object.assign({ interested: false, more_like_this: false }, post.signals || {});
    post.signals[signal] = !!active;
    state.signalsUnavailable = false;
    if (signal === 'more_like_this') toast(active ? 'We will show you more posts like this.' : 'Preference removed.');
    else toast(active ? 'Marked as interested.' : 'Interest removed.');
  } else if (result && result.error && result.error.code === 'feature_unavailable') {
    state.signalsUnavailable = true;
    toast(SIGNAL_UNAVAILABLE_COPY);
  } else {
    toast((result && result.error && result.error.message) || 'That preference was not saved. Please try again.');
  }
}
function addSignalRows(post, row) {
  const key = postSignalKey(post);
  if (!key) return;
  const on = (name) => !!(post.signals && post.signals[name]);
  row(on('interested') ? 'Interested (on) · tap to undo' : 'Interested', () => setPostSignal(post, 'interested', !on('interested')));
  row(on('more_like_this') ? 'Showing more like this · tap to undo' : 'Show more like this', () => setPostSignal(post, 'more_like_this', !on('more_like_this')));
  if (state.signalsUnavailable) {
    const note = el('p', 'cm-menu-note', SIGNAL_UNAVAILABLE_COPY);
    note.setAttribute('role', 'status');
    $('#cmPostMenuRows').appendChild(note);
  }
}
const SHARE_REF_RE = /^[A-Za-z0-9_-]{1,64}$/;
/** Canonical post URL (URL object) on this origin, or null when the post has no safe reference. */
function postShareUrl(post) {
  const ref = post ? String(postRef(post) || '') : '';
  if (!SHARE_REF_RE.test(ref)) return null;
  const url = new URL('community.php', location.href);
  url.search = '';
  url.hash = '';
  url.searchParams.set('view', 'post');
  url.searchParams.set('id', ref);
  if (url.origin !== location.origin || !/\/community\.php$/.test(url.pathname)) return null;
  return url;
}
/** Clipboard API first; a hidden textarea + execCommand only when the API is refused. */
async function copyText(url) {
  if (navigator.clipboard && window.isSecureContext) {
    try { await navigator.clipboard.writeText(url.href); return true; } catch (error) { /* refused: try the fallback */ }
  }
  const field = el('textarea', 'cm-copy-fallback');
  field.value = url.href;
  field.setAttribute('readonly', '');
  field.style.position = 'fixed';
  field.style.opacity = '0';
  document.body.appendChild(field);
  field.select();
  let copied = false;
  try { copied = document.execCommand('copy'); } catch (error) { copied = false; }
  field.remove();
  return copied === true;
}
/** Copy the post link. Reports success only when the clipboard really holds the URL. */
async function copyPostLink(post) {
  const url = postShareUrl(post);
  if (!url) { toast('This post has no shareable link.'); return false; }
  if (await copyText(url)) { toast('Link copied'); return true; }
  // Last resort: the reader can copy the link by hand from a prompt.
  toast('Could not copy automatically. Select and copy the post link.', 'Show link', () => window.prompt('Copy this link:', url.href));
  return false;
}
function openPostMenu(post) {
  if (String(post.source_id || '').startsWith('research:')) { openResearchMenu(post); return; }
  const rows = $('#cmPostMenuRows');
  rows.textContent = '';
  const row = (label, fn, danger) => {
    const b = el('button', 'cm-row' + (danger ? ' cm-row--danger' : ''), label);
    b.type = 'button';
    b.onclick = () => { dismissOverlay($('#cmPostMenu')); fn(); };
    rows.appendChild(b);
  };
  row(post.saved ? 'Unsave' : 'Save', () => toggleSave(post, null));
  row('Share', () => sharePost(post));
  row('Copy link', () => copyPostLink(post));
  addSignalRows(post, row);
  if (!post.author.is_official && !post.author.is_external) {
    row((post.author.is_following ? 'Unfollow @' : 'Follow @') + post.author.handle, () => toggleFollow(post.author, null));
    row('Mute ' + post.circle.name, () => muteCircle(post.circle.slug));
  }
  row('Hide this post', async () => {
    const body = { post_key: post.post_key || '', post_id: post.id, hide: true };
    const result = await api('hide_post.php', body, 'POST');
    if (result && result.ok) {
      const node = $(`.cm-card[data-id="${post.id}"]`);
      if (node) node.remove();
      toast('Post hidden', 'Undo', async () => {
        const undo = await api('hide_post.php', { post_key: post.post_key || '', post_id: post.id, hide: false }, 'POST');
        if (undo && undo.ok) { state.rendered.clear(); renderFeed(false); }
        else toast(undo && undo.error ? undo.error.message : (boot.lang === 'sw' ? 'Haikuweza kurudisha chapisho.' : 'Could not restore this post.'));
      });
    } else if (result && result.error && ['offline', 'server'].includes(result.error.code)) {
      toast('This post was not hidden. Check your connection and try again.');
    } else toast(result && result.error ? result.error.message : (boot.lang === 'sw' ? 'Chapisho halikufichwa.' : 'This post wasn’t hidden.'));
  });
  // Owner-only: the button is a convenience. delete_post.php enforces authorship on the server.
  if (isOwnPost(post)) row(t('delete_post'), () => confirmDeletePost(post), true);
  row(t('report'), () => reportFlow(post), true);
  if (!post.author.is_official && !post.author.is_external && post.author.handle) row('Block @' + post.author.handle, async () => {
    const body = { handle: post.author.handle, block: true };
    const result = await api('block.php', body, 'POST');
    if (result && result.ok) toast('Blocked');
    else toast(result && result.error ? result.error.message : (boot.lang === 'sw' ? 'Haikuweza kumzuia mtumiaji.' : 'Could not block this account.'));
  }, true);
  row('Ask Vayuma AI about this', () => {
    location.href = 'ai_advisor.php?ctx=' + encodeURIComponent(post.title + ' ' + (post.body || '').slice(0, 300));
  });
  openOverlay('#cmPostMenu');
}
function openResearchMenu(post) {
  const rows = $('#cmPostMenuRows');
  rows.textContent = '';
  const row = (label, fn, danger) => {
    const b = el('button', 'cm-row' + (danger ? ' cm-row--danger' : ''), label);
    b.type = 'button';
    b.onclick = () => { dismissOverlay($('#cmPostMenu')); fn(); };
    rows.appendChild(b);
  };
  // Not interested is the persisted hide (hide_post.php by post_key), with Undo.
  row(t('not_interested'), () => hideResearchPost(post));
  addSignalRows(post, row);
  // Same source the card's attribution link uses (post.source.url); post.source_url kept as a fallback.
  const sourceUrl = (post.source && typeof post.source.url === 'string') ? post.source.url : (post.source_url || '');
  if (typeof sourceUrl === 'string' && /^https:\/\//.test(sourceUrl)) {
    row(t('view_source'), () => window.open(sourceUrl, '_blank', 'noopener'));
  }
  row(t('report'), () => reportFlow(post), true);
  openOverlay('#cmPostMenu');
}
async function toggleSave(post, btn) {
  const previous = !!post.saved;
  const next = !previous;
  const paint = () => {
    if (btn) {
      btn.innerHTML = ic(post.saved ? 'bookmark-check' : 'bookmark');
      btn.classList.toggle('is-saved', !!post.saved);
    }
  };
  const bookmarkRef = post.post_key ? { post_key: post.post_key } : { post_id: post.id };
  const bookmarkBody = Object.assign({}, bookmarkRef, { saved: next });
  if (btn) { btn.disabled = true; btn.setAttribute('aria-busy', 'true'); }
  const result = await api('bookmark.php', bookmarkBody, 'POST');
  if (result && result.ok) {
    post.saved = next;
    paint();
    toast(next ? (boot.lang === 'sw' ? 'Imehifadhiwa kwenye maktaba yako.' : 'Saved to your Playbook') : (boot.lang === 'sw' ? 'Imeondolewa kwenye maktaba.' : 'Removed from your Playbook'));
  } else if (result && result.error && ['offline', 'server'].includes(result.error.code)
      && outboxPush({ endpoint: 'bookmark.php', body: bookmarkBody, ts: Date.now() })) {
    // Queued for replay. The saved state does not change until the server confirms, so a pending save never shows as saved.
    toast(boot.lang === 'sw' ? 'Imehifadhiwa nje ya mtandao. Itatumwa mtandao ukirudi.' : 'Save queued. It will sync when you are back online.');
  } else {
    post.saved = previous;
    paint();
    toast(result && result.error ? result.error.message : (boot.lang === 'sw' ? 'Chapisho halikuhifadhiwa. Jaribu tena.' : 'This post wasn’t saved. Please try again.'));
  }
  if (btn) { btn.disabled = false; btn.removeAttribute('aria-busy'); }
}
/** Native share when available; otherwise (or when native share fails) copy the link. */
async function sharePost(post) {
  const url = postShareUrl(post);
  if (!url) { toast('This post has no shareable link.'); return false; }
  if (typeof navigator.share === 'function') {
    try {
      toast('Share sheet opened');      // shown when the sheet opens; success is only claimed after navigator.share resolves
      await navigator.share({ title: post.title || 'Vayuma', text: (post.title || 'Vayuma') + ' on Vayuma', url: url.href });
      return true;                       // the reader completed the share
    } catch (error) {
      if (error && error.name === 'AbortError') return false;   // dismissed the share sheet: no toast
      // any other share failure falls through to copying the link
    }
  }
  return copyPostLink(post);
}

function isOwnPost(post) {
  return !!(boot.profile && boot.profile.handle && post && post.author
    && post.author.handle === boot.profile.handle && numericId(post));
}

/** Contextual menu for a VAYUMA Research card: preference actions, source link, report. */

/** Not Interested for research: persisted through hide_post.php by post_key, with Undo. */
async function hideResearchPost(post) {
  const body = { post_key: post.post_key || '', post_id: 0, hide: true };
  const result = await api('hide_post.php', body, 'POST');
  if (result && result.ok) {
    const node = $(`.cm-card[data-id="${CSS.escape(String(post.id))}"]`);
    if (node) node.remove();
    toast(t('research_hidden'), 'Undo', async () => {
      const undo = await api('hide_post.php', { post_key: post.post_key || '', post_id: 0, hide: false }, 'POST');
      if (undo && undo.ok) { state.rendered.clear(); renderFeed(false); }
      else toast(undo && undo.error ? undo.error.message : t('feed_error'));
    });
  } else {
    toast(result && result.error ? result.error.message : t('feed_error'));
  }
}

/** Owner delete with an explicit confirmation step. Feed updates only after server confirmation. */
function confirmDeletePost(post) {
  const rows = $('#cmPostMenuRows');
  rows.textContent = '';
  rows.appendChild(el('p', 'cm-confirm__text', t('delete_confirm')));
  const go = el('button', 'cm-row cm-row--danger', t('delete_post'));
  const cancel = el('button', 'cm-row', t('delete_cancel'));
  cancel.onclick = () => dismissOverlay($('#cmPostMenu'));
  go.onclick = async () => {
    if (go.disabled) return;
    go.disabled = true;
    go.textContent = t('deleting');
    const result = await api('delete_post.php', { id: Number(post.id) }, 'POST');
    if (result && result.ok) {
      dismissOverlay($('#cmPostMenu'));
      for (const node of $$(`.cm-card[data-id="${CSS.escape(String(post.id))}"]`)) node.remove();
      state.postById.delete(String(post.id));
      if (post.post_key) state.postById.delete(String(post.post_key));
      toast(t('post_deleted'));
    } else {
      go.disabled = false;
      go.textContent = t('delete_post');
      toast(result && result.error ? result.error.message : t('delete_failed'));
    }
  };
  rows.append(go, cancel);
  openOverlay('#cmPostMenu');
}

function reportFlow(post) {
  const reasons = ['spam', 'scam', 'harmful_advice', 'abuse', 'wrong_info', 'other'];
  const rows = $('#cmPostMenuRows');
  rows.textContent = '';
  for (const r of reasons) {
    const b = el('button', 'cm-row cm-row--danger', r);
    b.onclick = () => {
      dismissOverlay($('#cmPostMenu'));
      api('report.php', { target_type: 'post', target_id: numericId(post) ? Number(post.id) : 0, post_key: post.post_key || '', reason: r }, 'POST').then((result) => {
        if (result && result.ok) toast(boot.lang === 'sw' ? 'Asante. Ripoti yako imepokelewa.' : 'Thank you. Your report was received.');
        else toast(result && result.error ? result.error.message : (boot.lang === 'sw' ? 'Ripoti haikutumwa. Jaribu tena.' : 'Your report wasn’t sent. Please try again.'));
      });
    };
    rows.appendChild(b);
  }
  openOverlay('#cmPostMenu');
}

function openCreditSheet(post) {
  const rows = $('#cmPostMenuRows');
  rows.textContent = '';
  rows.appendChild(el('div', 'cm-sheet__title', post.image.credit || ''));
  rows.appendChild(el('p', 'cm-sheet__sub', 'Licence: ' + (post.image.license || (post.source && post.source.license) || 'see source')));
  if (post.source && post.source.url) {
    const a = el('a', 'cm-row', 'Read the original');
    a.href = post.source.url;
    a.target = '_blank';
    a.rel = 'noopener noreferrer';
    rows.appendChild(a);
  }
  openOverlay('#cmPostMenu');
}

/* ---------------------------------------------------- optimistic actions */
async function toggleFollow(author, btn) {
  const previous = !!author.is_following;
  const next = !previous;
  const body = { handle: author.handle, follow: next };
  const result = await api('follow.php', body, 'POST');
  if (result && result.ok) {
    author.is_following = next;
    if (btn) btn.textContent = next ? t('following_btn') : t('follow');
    return;
  }
  if (result && result.error && ['offline', 'server'].includes(result.error.code)
      && outboxPush({ endpoint: 'follow.php', body, ts: Date.now() })) return;
  author.is_following = previous;
  if (btn) btn.textContent = previous ? t('following_btn') : t('follow');
  toast(result && result.error ? result.error.message : (boot.lang === 'sw' ? 'Mabadiliko hayajahifadhiwa. Jaribu tena.' : 'Your change wasn’t saved. Please try again.'));
}

async function muteCircle(slug) {
  const body = { slug, action: 'mute' };
  const result = await api('circle_join.php', body, 'POST');
  if (result && result.ok) {
    toast('Muted r/' + slug);
    state.rendered.clear();
    renderFeed(false);
  } else if (result && result.error && ['offline', 'server'].includes(result.error.code)) {
    outboxPush({ endpoint: 'circle_join.php', body, ts: Date.now() });
  } else toast(result && result.error ? result.error.message : (boot.lang === 'sw' ? 'Mabadiliko hayajahifadhiwa.' : 'Your change wasn’t saved.'));
}

/* ---------------------------------------------------------- handle sheet §4.8 */
function openHandleSheet(force) {
  if (!boot.profile && !force && state.handleDismissals >= 3) return;
  const sheet = openOverlay('#cmHandleSheet');
  const input = $('#cmHandleInput');
  const hint = $('#cmHandleHint');
  const p = boot.profile;
  const suggest = (p && (p.display_name || p.county))
    ? String(p.display_name || 'farmer').toLowerCase().replace(/[^a-z0-9]/g, '_').slice(0, 12) + (p.county ? '_' + String(p.county).toLowerCase().replace(/[^a-z0-9]/g, '') : '')
    : 'farmer_' + String(1000 + Math.floor(Math.random() * 9000));
  input.value = suggest;
  // county select (§Appendix A)
  const counties = ['Baringo','Bomet','Bungoma','Busia','Elgeyo-Marakwet','Embu','Garissa','Homa Bay','Isiolo','Kajiado','Kakamega','Kericho','Kiambu','Kilifi','Kirinyaga','Kisii','Kisumu','Kitui','Kwale','Laikipia','Lamu','Machakos','Makueni','Mandera','Marsabit','Meru','Migori','Mombasa',"Murang'a",'Nairobi','Nakuru','Nandi','Narok','Nyamira','Nyandarua','Nyeri','Samburu','Siaya','Taita-Taveta','Tana River','Tharaka-Nithi','Trans Nzoia','Turkana','Uasin Gishu','Vihiga','Wajir','West Pokot'];
  const countySel = $('#cmCounty');
  countySel.textContent = '';
  for (const c of counties) countySel.appendChild(el('option', null, c));
  if (p && p.county) countySel.value = p.county;
  // farm pills
  const pills = $('#cmFarmPills');
  pills.textContent = '';
  const chosen = new Set();
  for (const c of (boot.circles || [])) {
    const b = el('button', 'cm-pill', c.name);
    b.onclick = () => {
      if (chosen.has(c.slug)) { chosen.delete(c.slug); b.classList.remove('is-active'); }
      else { chosen.add(c.slug); b.classList.add('is-active'); }
    };
    pills.appendChild(b);
  }
  let checkTimer = null;
  input.oninput = () => {
    clearTimeout(checkTimer);
    checkTimer = setTimeout(() => {
      api('check_handle.php', { h: input.value }, 'GET').then((j) => {
        const ok = j.ok && j.data.available;
        hint.textContent = ok ? '✓ Available' : (j.data && j.data.reason) || 'Taken';
        hint.className = 'cm-hint ' + (ok ? 'is-ok' : 'is-bad');
        $('#cmHandleSave').disabled = !ok;
      });
    }, 350);
  };
  $('#cmHandleNotNow').onclick = () => {
    dismissOverlay(sheet);
    state.handleDismissals++;
  };
  $('#cmHandleSave').onclick = () => {
    api('set_handle.php', { handle: input.value, county: countySel.value, circles: [...chosen] }, 'POST').then((j) => {
      if (!j.ok) { hint.textContent = (j.error && j.error.message) || 'Could not save'; hint.className = 'cm-hint is-bad'; return; }
      boot.profile = Object.assign(boot.profile || {}, j.data.profile, { handle: j.data.profile.handle });
      dismissOverlay(sheet);
      toast(j.data.welcome || 'Welcome');
      renderFeed(false);
    });
  };
  $('#cmHandleInput').dispatchEvent(new Event('input'));
}

// auto-open 1.5s after first entry when no handle (§4.8)
if (!boot.profile || !boot.profile.handle) {
  setTimeout(() => {
    if ((!boot.profile || !boot.profile.handle) && state.handleDismissals < 3) openHandleSheet();
  }, 1500);
}

/* ------------------------------------------------------------- composer §4.9
 * 2026-12-13 strip-down: photo + caption only (X-style). No circle picker,
 * no category pills, no flair, no title field — the server derives the title
 * from the caption and auto-tags the feed. Post enables on photo OR text. */
const composerDraftKey = 'cm_draft';
/* ------------------------------------------------------------ composer (sheet / modal) */
const COMPOSER_MAX = 500;
const COMPOSER_CIRCLES = ['', 'maize', 'livestock'];
function openComposer() {
  if (!boot.profile || !boot.profile.handle) { openHandleSheet(true); return; }
  const sheet = $('#cmComposer');
  if (!sheet.hidden) return;
  stopComposerDraftTimer();
  const session = ++composerSession;
  const isCurrent = () => session === composerSession;
  const body = $('#cmComposerBody');
  const title = $('#cmComposerTitle');
  const publishBtn = $('#cmComposerPost');
  const errBox = $('#cmComposerError');
  const statusBox = $('#cmComposerStatus');
  const photoRow = $('#cmComposerPhotoRow');
  const bar = $('#cmComposerProgress');
  const preview = $('#cmComposerPreview');
  const previewImg = $('#cmComposerPreviewImg');
  const chips = Array.from(sheet.querySelectorAll('.cm-chip'));
  let draft = {};
  try { draft = JSON.parse(localStorage.getItem(composerDraftKey) || '{}') || {}; } catch (e) { draft = {}; }
  body.value = typeof draft.body === 'string' ? draft.body : '';
  title.value = typeof draft.title === 'string' ? draft.title : '';
  let circle = COMPOSER_CIRCLES.includes(draft.circle) ? draft.circle : '';
  let compressedBlob = null;
  let previewUrl = null;
  let inflight = false;
  let requestId = null;      // reused for retries of the same content so a lost response cannot double-post
  body.style.height = 'auto';
  body.style.height = Math.min(body.scrollHeight, 200) + 'px';

  // Author identity
  const author = $('#cmComposerAuthor');
  author.textContent = '';
  author.appendChild(avatarNode(boot.profile.handle, boot.profile.is_official, 40));
  const who = el('div', 'cm-composer__who');
  who.appendChild(el('span', 'cm-composer__name', boot.profile.display_name || ('@' + boot.profile.handle)));
  who.appendChild(el('span', 'cm-composer__handle', '@' + boot.profile.handle));
  author.appendChild(who);

  const writeDraft = () => {
    if (!isCurrent()) return;
    try { localStorage.setItem(composerDraftKey, JSON.stringify({ title: title.value, body: body.value, circle, savedAt: Date.now() })); } catch (e) { /* storage full or disabled */ }
  };
  // Single pending write: each edit replaces the previous timer.
  const saveDraft = () => {
    stopComposerDraftTimer();
    composerDraftTimer = setTimeout(() => { composerDraftTimer = null; writeDraft(); }, 400);
  };
  composerFlush = () => { stopComposerDraftTimer(); writeDraft(); };
  const showError = (msg) => { errBox.textContent = msg || ''; errBox.hidden = !msg; };
  const showStatus = (msg) => { statusBox.textContent = msg || ''; statusBox.hidden = !msg; };
  const contentChanged = () => { requestId = null; };

  function derivedTitle() {
    const supplied = title.value.trim();
    if (supplied) return supplied.slice(0, 120);
    return compressedBlob ? 'Photo update' : 'Farm update';
  }
  function validate() {
    $('#cmComposerBodyCount').textContent = body.value.length + '/' + COMPOSER_MAX;
    const hasContent = title.value.trim().length > 0 || body.value.trim().length > 0 || compressedBlob;
    publishBtn.disabled = inflight || !hasContent;
    $('#cmComposerSafety').hidden = !/\b\d+(\.\d+)?\s*(ml|l|kg|g|mg|%)|dose|dilut|pesticid|vaccin/i.test(body.value);
    $('#cmComposerMarket').hidden = !/\bmarket\b/i.test(body.value);
    saveDraft();
  }
  function setBusy(on) {
    inflight = on;
    body.readOnly = on;
    title.readOnly = on;
    publishBtn.textContent = on ? 'Publishing…' : 'Publish';
    publishBtn.setAttribute('aria-busy', on ? 'true' : 'false');
    validate();
  }
  function paintChips() {
    for (const c of chips) {
      const on = (c.dataset.circle || '') === circle;
      c.classList.toggle('is-on', on);
      c.setAttribute('aria-checked', on ? 'true' : 'false');
    }
  }
  for (const c of chips) {
    c.onclick = () => {
      if (inflight) return;
      circle = c.dataset.circle || '';
      contentChanged(); paintChips(); validate();
    };
  }
  paintChips();

  body.oninput = () => {
    body.style.height = 'auto';
    body.style.height = Math.min(body.scrollHeight, 200) + 'px';
    contentChanged(); showError(''); validate();
  };
  title.oninput = () => { contentChanged(); showError(''); validate(); };

  // Photo: client compression, preview and removal (single image, existing upload path).
  function clearPreview() {
    compressedBlob = null;
    if (previewUrl) { URL.revokeObjectURL(previewUrl); previewUrl = null; }
    previewImg.removeAttribute('src');
    preview.hidden = true;
    if (photoRow) photoRow.hidden = false;
  }
  async function acceptImageFile(file) {
    if (inflight) return;
    if (!file || !/^image\//.test(file.type || '')) { showError('Choose an image file (JPG, PNG or WebP).'); return; }
    showStatus('Preparing photo…');
    const blob = await compressImage(file);
    if (!isCurrent()) return;            // the composer was closed while the photo was prepared
    showStatus('');
    compressedBlob = blob;
    if (previewUrl) URL.revokeObjectURL(previewUrl);
    previewUrl = URL.createObjectURL(blob);
    previewImg.src = previewUrl;
    $('#cmComposerPreviewSize').textContent = (blob.size / 1024).toFixed(0) + ' KB';
    preview.hidden = false;
    if (photoRow) photoRow.hidden = true;
    contentChanged(); showError(''); validate();
  }
  $('#cmComposerCamera').onclick = () => { if (!inflight) $('#cmFileCamera').click(); };
  $('#cmComposerGallery').onclick = () => { if (!inflight) $('#cmFileGallery').click(); };
  $('#cmComposerPreviewX').onclick = () => { if (inflight) return; clearPreview(); contentChanged(); validate(); };
  for (const inputId of ['#cmFileCamera', '#cmFileGallery']) {
    $(inputId).onchange = () => { acceptImageFile($(inputId).files && $(inputId).files[0]); $(inputId).value = ''; };
  }
  body.addEventListener('paste', (e) => {
    const items = (e.clipboardData || {}).items || [];
    for (const it of items) {
      if (it.type && it.type.indexOf('image/') === 0) { e.preventDefault(); acceptImageFile(it.getAsFile()); return; }
    }
  });
  const dropZone = $('#cmComposerDrop');
  dropZone.addEventListener('dragover', (e) => { e.preventDefault(); dropZone.classList.add('is-dropping'); });
  dropZone.addEventListener('dragleave', () => dropZone.classList.remove('is-dropping'));
  dropZone.addEventListener('drop', (e) => {
    e.preventDefault();
    dropZone.classList.remove('is-dropping');
    acceptImageFile(e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0]);
  });
  async function compressImage(file) {
    try {
      const bitmap = await createImageBitmap(file);
      const long = Math.max(bitmap.width, bitmap.height);
      const scale = long > 1000 ? 1000 / long : 1;
      const canvas = document.createElement('canvas');
      canvas.width = Math.max(1, Math.round(bitmap.width * scale));
      canvas.height = Math.max(1, Math.round(bitmap.height * scale));
      canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
      const out = await new Promise((res) => canvas.toBlob((b) => res(b), 'image/webp', 0.78));
      return out || file;
    } catch (e) {
      return file; // fallback: the server re-encodes and strips EXIF
    }
  }

  // Publish: one request in flight at a time; success only after the server confirms the post.
  publishBtn.onclick = () => {
    if (inflight) return;
    showError('');
    if (!(title.value.trim() || body.value.trim() || compressedBlob)) {
      showError('Add a photo, a title or a description before publishing.');
      body.focus();
      return;
    }
    if (!requestId) requestId = Math.random().toString(36).slice(2, 12) + Date.now().toString(36).slice(-6);
    const fd = new FormData();
    fd.append('csrf', csrf());
    fd.append('title', derivedTitle());
    fd.append('body', body.value.trim());
    fd.append('county', (boot.profile && boot.profile.county) || '');
    if (circle) fd.append('circle', circle);
    fd.append('request_id', requestId);
    if (compressedBlob) fd.append('image', compressedBlob, 'photo.webp');
    setBusy(true);
    showStatus('Publishing…');
    bar.hidden = false;
    bar.querySelector('i').style.width = '8%';
    const xhr = new XMLHttpRequest();
    xhr.open('POST', API + 'create_post.php');
    xhr.setRequestHeader('X-CSRF-Token', csrf());
    xhr.upload.onprogress = (e) => {
      if (e.lengthComputable) bar.querySelector('i').style.width = Math.max(8, Math.round(e.loaded / e.total * 100)) + '%';
    };
    const finish = () => {
      bar.hidden = true;
      bar.querySelector('i').style.width = '0%';
      setBusy(false);
      showStatus('');
    };
    xhr.onload = () => {
      let j = null;
      try { j = JSON.parse(xhr.responseText); } catch (e) { j = null; }
      const current = isCurrent();
      if (xhr.status >= 200 && xhr.status < 300 && j && j.ok && j.data && j.data.post) {
        const publishedBody = body.value.trim();
        finish();
        requestId = null;
        if (current) {
          stopComposerDraftTimer();
          composerFlush = null;                       // closing must not write the draft back
          try { localStorage.removeItem(composerDraftKey); } catch (e) { /* storage unavailable */ }
          dismissOverlay(sheet);
        } else {
          clearPublishedDraft(publishedBody);         // a newer draft survives
        }
        const fresh = j && j.ok && j.data ? safeCard(j.data.post) : null;
        if (fresh) {
          state.rendered.add(String(j.data.post.id));
          state.headId = Math.max(state.headId, Number(j.data.post.id) || 0);
          $('#cmFeed').prepend(fresh);
        }
        toast(j.data.notice || 'Posted');
        return;
      }
      finish();
      const message = (j && j.error && j.error.message) || 'Your post was not published. Your words are still here, so you can try again.';
      if (current) showError(message); else toast(message);
    };
    xhr.onerror = () => {
      finish();
      const message = 'No connection. Your post was not sent and your words are still here. Try again when you are back online.';
      if (isCurrent()) showError(message); else toast(message);
    };
    xhr.send(fd);
  };

  // Restore any photo state from a fresh open
  clearPreview();
  validate();
  openOverlay('#cmComposer');
  // Focus the close control, not a field: the keyboard stays down until the reader taps a field.
  requestAnimationFrame(() => { if (!sheet.hidden) $('#cmComposerClose').focus({ preventScroll: true }); });
}
$('#cmPostBtn').onclick = openComposer;
$('#cmPostFab').onclick = openComposer;
$('#cmComposerClose').onclick = () => { if (!inflight_composer()) dismissOverlay($('#cmComposer')); };
function inflight_composer() { return $('#cmComposerPost').getAttribute('aria-busy') === 'true'; }

/* ------------------------------------------------------------ post detail §4.11 */
function openDetail(id, toComments) {
  const key = String(id == null ? '' : id);
  const known = state.postById.get(key);
  if (known && known.post_key && known.body) {
    renderDetail(known, toComments);
    return;
  }
  const params = /^[a-f0-9]{16,64}$/i.test(key) ? { post_key: key } : { id: key };
  api('post.php', params, 'GET').then((j) => {
    if (!j || !j.ok || !j.data || !j.data.post) { toast('Post not found'); return; }
    const post = j.data.post;
    // Normalize server results through the same allowlisted card shape used by
    // feed rendering before displaying a deep-linked notification.
    safeCard(post);
    state.currentPost = post;
    renderDetail(post, toComments);
  });
}

function renderDetail(post, toComments) {
  state.currentPost = post;
  $('#cmDetailTitle').textContent = post.circle.name;
  const body = $('#cmDetailBody');
  body.textContent = '';
  const meta = el('div', 'cm-meta');
  meta.appendChild(el('span', 'cm-handle-link', '@' + post.author.handle));
  if (post.author.is_official) { const b = el('span', 'cm-badge-vc'); b.innerHTML = ic('badge-check', 16); meta.appendChild(b); }
  meta.appendChild(el('span', 'cm-time', post.display_time));
  body.appendChild(meta);
  body.appendChild(el('h1', 'cm-detail-title', post.title));
  body.appendChild(el('div', 'cm-detail-body', post.body));
  if (post.image && post.image.url) {
    const frame = el('div', 'cm-imgframe');
    const img = el('img');
    img.src = post.image.url; img.alt = post.title;
    img.width = post.image.w || 640; img.height = post.image.h || 400;
    setCommunityImageFallback(img, post.image.url, () => frame.replaceWith(imgLoadError()));
    img.onclick = () => openLightbox(post);
    img.setAttribute('role', 'button');
    img.tabIndex = 0;
    img.setAttribute('aria-label', 'Open photo full screen');
    img.onkeydown = (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openLightbox(post); } };
    frame.appendChild(img);
    body.appendChild(frame);
  }
  const sourceAttribution = communitySourceAttribution(post);
  if (sourceAttribution) body.appendChild(el('div', 'cm-source-row', sourceAttribution));
  if (post.risk_tier === 'B') {
    body.appendChild(el('div', 'cm-risk-box', 'Check the product label and use only PCPB-registered products. When unsure, ask your county extension officer.'));
  }
  const actions = el('div', 'cm-actions');
  actions.appendChild(buildVote(post, () => openDetail(postRef(post))));
  const cmt = el('button', 'cm-cmt-pill');
  cmt.type = 'button';
  cmt.dataset.commentPill = '1';
  cmt.setAttribute('aria-label', 'Open comments');
  cmt.innerHTML = ic('message-square', 18) + `<span>${post.comment_count > 0 ? fmtCount(post.comment_count) : t('comment')}</span>`;
  cmt.onclick = () => openCommentsSheet(post);
  actions.appendChild(cmt);
  body.appendChild(actions);
  const commentsRow = el('button', 'cm-outline cm-detail-comments');
  commentsRow.type = 'button';
  commentsRow.textContent = `Comments (${post.comment_count || 0}) · Read and reply`;
  commentsRow.onclick = () => openCommentsSheet(post);
  body.appendChild(commentsRow);
  const askAi = el('button', 'cm-outline', 'Ask Vayuma AI about this post');
  askAi.style.margin = '14px 0';
  askAi.onclick = () => { location.href = 'ai_advisor.php?ctx=' + encodeURIComponent(post.title); };
  body.appendChild(askAi);
  openOverlay('#cmDetail');
  if (toComments) openCommentsSheet(post);
  if (toComments === undefined) history.replaceState({ overlay: '#cmDetail' }, '');
}

/* ------------------------------------------------------------ comments sheet */
// One list, one reply level. Newest first (server order). Replies to replies attach to the
// top-level comment, so the indent never goes deeper than one step.
const COMMENT_PAGE = 20;
const COMMENT_MAX = 1000;
let commentsCtx = null;

function stateBox(message, actionLabel, action, kind = 'info') {
  const box = el('div', 'cm-state cm-state--' + kind);
  box.setAttribute('role', kind === 'error' ? 'alert' : 'status');
  box.appendChild(el('p', 'cm-state__text', message));
  if (actionLabel && action) {
    const b = el('button', 'cm-outline cm-state__action', actionLabel);
    b.type = 'button';
    b.onclick = action;
    box.appendChild(b);
  }
  return box;
}
function commentPostKey(post) {
  return String(post.post_key || postRef(post) || '');
}
function openCommentsSheet(post, prefill = '') {
  if (!post) return;
  commentsCtx = { post, key: commentPostKey(post), cursor: '', items: new Map(), busy: false, sending: false, pending: null, replyTo: null, seq: 0 };
  $('#cmCommentsTitle').textContent = 'Comments' + (post.comment_count ? ` (${fmtCount(post.comment_count)})` : '');
  $('#cmCommentsList').textContent = '';
  $('#cmCommentsInput').value = prefill || '';
  $('#cmCommentsInput').readOnly = false;
  $('#cmCommentsSend').disabled = false;
  setReply(null);
  showCommentsError('');
  $('#cmCommentsMore').hidden = true;
  openOverlay('#cmCommentsSheet');
  loadCommentsPage(true);
}
function showCommentsError(msg) {
  const box = $('#cmCommentsError');
  if (!box) return;
  box.textContent = msg || '';
  box.hidden = !msg;
}
function setCommentCount(post, n) {
  const count = Math.max(0, Number(n) || 0);
  post.comment_count = count;
  const id = String(post.id == null ? post.post_key : post.id);
  for (const card of document.querySelectorAll('.cm-card')) {
    if (card.dataset.id !== id) continue;
    const pill = card.querySelector('.cm-cmt-pill span');
    if (pill) pill.textContent = count > 0 ? fmtCount(count) : t('comment');
  }
  const detailPill = document.querySelector('#cmDetailBody .cm-cmt-pill span');
  if (detailPill && state.currentPost && state.currentPost.post_key === post.post_key) detailPill.textContent = count > 0 ? fmtCount(count) : t('comment');
  if (commentsCtx && commentsCtx.post === post) $('#cmCommentsTitle').textContent = 'Comments' + (count ? ` (${fmtCount(count)})` : '');
}
async function loadCommentsPage(first) {
  const ctx = commentsCtx;
  if (!ctx || (ctx.busy && !first)) return;   // a first-page reload supersedes an in-flight load
  const seq = ++ctx.seq;
  ctx.busy = true;
  const list = $('#cmCommentsList');
  const more = $('#cmCommentsMore');
  if (first) {
    list.textContent = '';
    list.appendChild(stateBox('Loading comments…', null, null, 'loading'));
  } else {
    more.disabled = true;
    more.textContent = 'Loading…';
  }
  const params = { post_key: ctx.key, limit: COMMENT_PAGE };
  if (!first && ctx.cursor) params.cursor = ctx.cursor;
  const j = await api('comments.php', params, 'GET');
  if (commentsCtx !== ctx || seq !== ctx.seq) return;
  ctx.busy = false;
  if (!j || !j.ok) {
    if (first) {
      list.textContent = '';
      list.appendChild(stateBox((j && j.error && j.error.message) || 'Comments could not load.', 'Try again', () => loadCommentsPage(true), 'error'));
      $('#cmCommentsMore').hidden = true;
    } else {
      more.disabled = false;
      more.textContent = 'Load more comments';
      showCommentsError('Could not load more comments. Try again.');
    }
    return;
  }
  const data = j.data || {};
  if (first) ctx.items.clear();
  for (const c of data.comments || []) ctx.items.set(String(c.id), c);
  ctx.cursor = data.next_cursor ? String(data.next_cursor) : '';
  if (typeof data.total === 'number') setCommentCount(ctx.post, data.total);
  renderCommentList();
}
function renderCommentList() {
  const ctx = commentsCtx;
  if (!ctx) return;
  const list = $('#cmCommentsList');
  list.textContent = '';
  if (ctx.items.size === 0) {
    list.appendChild(stateBox('No comments yet. Start the conversation.', null, null, 'empty'));
  } else {
    for (const c of ctx.items.values()) list.appendChild(commentNode(c));
  }
  const more = $('#cmCommentsMore');
  more.hidden = !ctx.cursor;
  more.disabled = false;
  more.textContent = 'Load more comments';
  more.onclick = () => loadCommentsPage(false);
}
function commentNode(c) {
  const ctx = commentsCtx;
  const author = c.author || {};
  const node = el('article', 'cm-comment');
  node.dataset.id = String(c.id);
  node.dataset.level = c.parent_id ? '1' : '0';
  const head = el('div', 'cm-comment__head');
  head.appendChild(avatarNode(author.handle, author.is_official, 28));
  const who = el('div', 'cm-comment__who');
  const name = el('span', 'cm-comment__name', '@' + (author.handle || 'farmer'));
  who.appendChild(name);
  if (author.is_official || (ctx && ctx.post.author && ctx.post.author.handle === author.handle)) {
    who.appendChild(el('span', 'cm-tag-author', author.is_official ? 'VC' : 'Author'));
  }
  who.appendChild(el('time', 'cm-comment__time', c.display_time || ''));
  head.appendChild(who);
  node.appendChild(head);
  if (c.parent_id) {
    const parent = ctx && ctx.items.get(String(c.parent_id));
    node.appendChild(el('div', 'cm-comment__replyto-note', parent && parent.author ? 'Replying to @' + parent.author.handle : 'Reply'));
  }
  const removed = c.status === 'deleted';
  node.appendChild(el('div', 'cm-comment__body' + (removed ? ' is-removed' : ''), removed ? '[deleted]' : (c.body || '')));
  if (!removed) {
    const acts = el('div', 'cm-comment__actions');
    const reply = el('button', 'cm-comment__act', 'Reply');
    reply.type = 'button';
    reply.onclick = () => setReply(c);
    const report = el('button', 'cm-comment__act', 'Report');
    report.type = 'button';
    report.onclick = () => reportComment(c, node);
    acts.append(reply, report);
    node.appendChild(acts);
  }
  return node;
}
function setReply(c) {
  const ctx = commentsCtx;
  if (!ctx) return;
  // Reply to a reply: attach to its top-level comment so depth stays at one level.
  const target = c ? ((c.parent_id && ctx.items.get(String(c.parent_id))) || c) : null;
  ctx.replyTo = target ? { id: target.id, handle: (target.author || {}).handle || 'farmer' } : null;
  $('#cmCommentsReplyTo').hidden = !target;
  $('#cmCommentsReplyLabel').textContent = target ? 'Replying to @' + ctx.replyTo.handle : '';
  if (target) $('#cmCommentsInput').focus({ preventScroll: true });
}
function reportComment(c, node) {
  const actions = node.querySelector('.cm-comment__actions');
  if (!actions || node.querySelector('.cm-comment__reasons')) return;
  const box = el('div', 'cm-comment__reasons');
  box.setAttribute('role', 'group');
  box.setAttribute('aria-label', 'Why are you reporting this comment?');
  const status = el('p', 'cm-comment__reportstatus');
  status.setAttribute('role', 'status');
  for (const r of ['spam', 'scam', 'harmful_advice', 'abuse', 'wrong_info', 'other']) {
    const b = el('button', 'cm-chip', r.replace('_', ' '));
    b.type = 'button';
    b.onclick = async () => {
      box.querySelectorAll('button').forEach((x) => { x.disabled = true; });
      status.textContent = 'Sending report…';
      const j = await api('report.php', { target_type: 'comment', target_id: Number(c.id), reason: r }, 'POST');
      if (j && j.ok) {
        box.remove();
        status.textContent = 'Thank you. Your report was received.';
        actions.after(status);
      } else {
        box.querySelectorAll('button').forEach((x) => { x.disabled = false; });
        status.textContent = (j && j.error && j.error.message) || 'Your report was not sent. Try again.';
      }
    };
    box.appendChild(b);
  }
  actions.after(box);
  box.after(status);
}
async function submitComment() {
  const ctx = commentsCtx;
  if (!ctx || ctx.sending) return;
  const input = $('#cmCommentsInput');
  const send = $('#cmCommentsSend');
  const text = input.value.trim();
  showCommentsError('');
  if (!text) { showCommentsError('Write a comment before sending.'); input.focus(); return; }
  if (text.length > COMMENT_MAX) { showCommentsError('Comments can be up to 1000 characters.'); return; }
  if (!boot.profile || !boot.profile.handle) { openHandleSheet(true); return; }
  // Same text retried after a failure reuses its mutation id, so the server dedupes a lost response.
  if (!ctx.pending || ctx.pending.text !== text) {
    ctx.pending = { text, id: 'cmc-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10) };
  }
  const body = { post_key: ctx.key, body: text, client_mutation_id: ctx.pending.id };
  if (ctx.replyTo) body.parent_id = Number(ctx.replyTo.id);
  ctx.sending = true;
  input.readOnly = true;
  send.disabled = true;
  send.setAttribute('aria-busy', 'true');
  const j = await api('comments.php', body, 'POST');
  ctx.sending = false;
  input.readOnly = false;
  send.disabled = false;
  send.removeAttribute('aria-busy');
  if (commentsCtx !== ctx) return;
  if (j && j.ok) {
    ctx.pending = null;
    input.value = '';
    setReply(null);
    setCommentCount(ctx.post, (Number(ctx.post.comment_count) || 0) + 1);
    ctx.cursor = '';
    loadCommentsPage(true);
    toast('Comment posted');
  } else {
    const offline = j && j.error && j.error.code === 'offline';
    showCommentsError(offline
      ? 'No connection. Your comment is still here. Send it again when you are back online.'
      : ((j && j.error && j.error.message) || 'Your comment was not posted. Your text is still here.'));
    input.focus();
  }
}
$('#cmCommentsForm').addEventListener('submit', (e) => { e.preventDefault(); submitComment(); });
$('#cmCommentsInput').addEventListener('keydown', (e) => {
  if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); submitComment(); }
});
$('#cmCommentsReplyClear').onclick = () => setReply(null);
$('#cmCommentOpen').onclick = () => { if (state.currentPost) openCommentsSheet(state.currentPost); };
$('#cmDetailBack').onclick = () => history.back();
$('#cmDetailMenu').onclick = () => state.currentPost && openPostMenu(state.currentPost);
// Card comment pill: one comments surface everywhere (sheet), so there is no second inline box.
function toggleInlineComments(post) { openCommentsSheet(post); }

/* --------------------------------------------------------------- lightbox §4.10 */
function openLightbox(post) {
  if (!post || !post.image || !post.image.url) return;
  const lb = $('#cmLightbox');
  const img = $('#cmLightboxImg');
  const status = $('#cmLightboxStatus');
  const closeBtn = $('#cmLightboxX');
  img.hidden = true;
  img.classList.remove('is-zoomed');
  img.removeAttribute('src');
  status.hidden = false;
  status.classList.remove('is-error');
  status.textContent = 'Loading photo…';
  img.alt = post.title ? 'Full photo: ' + post.title : 'Full photo';
  $('#cmLightboxCap').textContent = post.title + (post.image.credit ? ' · ' + post.image.credit : '');
  openOverlay('#cmLightbox');
  closeBtn.focus({ preventScroll: true });
  img.onload = () => { status.hidden = true; img.hidden = false; };
  setCommunityImageFallback(img, post.image.url, () => {
    img.hidden = true;
    status.hidden = false;
    status.classList.add('is-error');
    status.textContent = 'This photo could not load. Close and try again later.';
  });
  img.src = post.image.url;
  // Double tap toggles zoom; the image keeps its natural proportions (contain) in both states.
  let lastTap = 0;
  img.onclick = () => {
    const now = Date.now();
    if (now - lastTap < 300) img.classList.toggle('is-zoomed');
    lastTap = now;
  };
  // Swipe down closes when not zoomed.
  let startY = null;
  lb.ontouchstart = (e) => { startY = e.touches[0].clientY; };
  lb.ontouchmove = (e) => {
    if (startY !== null && !img.classList.contains('is-zoomed') && e.touches[0].clientY - startY > 80) {
      startY = null;
      history.back();
    }
  };
  // Focus stays inside the viewer while it is open (the close button is the only control).
  lb.onkeydown = (e) => {
    if (e.key === 'Tab') { e.preventDefault(); closeBtn.focus({ preventScroll: true }); }
  };
}
$('#cmLightboxX').onclick = () => history.back();

/* ------------------------------------------------------------ profile §4.15 */
function openProfile(handle, tab = 'posts') {
  api('profile.php', { handle, tab }, 'GET').then((j) => {
    if (!j.ok) { toast('Farmer not found'); return; }
    const p = j.data.profile;
    const view = $('#cmView');
    view.textContent = '';
    const head = el('div', 'cm-profile-head');
    head.appendChild(avatarNode(p.handle, p.is_official, 56));
    const info = el('div');
    info.appendChild(el('div', 'cm-me-name', p.display_name));
    info.appendChild(el('div', 'cm-me-handle', '@' + p.handle + (p.county ? ' · ' + p.county : '')));
    head.appendChild(info);
    view.appendChild(head);
    if (p.bio) view.appendChild(el('p', 'cm-sheet__sub', p.bio));
    const stats = el('div', 'cm-stats');
    const stat = (label, value) => { const s = el('span'); s.appendChild(el('b', null, String(value))); s.appendChild(document.createTextNode(label)); return s; };
    stats.appendChild(stat('Karma', p.post_karma + p.comment_karma));
    stats.appendChild(stat('Followers', p.followers_count));
    stats.appendChild(stat('Following', p.following_count));
    view.appendChild(stats);
    const btn = el('button', 'cm-outline', p.is_me ? 'Edit profile' : (p.is_following ? t('following_btn') : t('follow')));
    btn.onclick = () => {
      if (p.is_me) { toast('Edit profile in the Me sheet'); return; }
      toggleFollow({ handle: p.handle, is_following: p.is_following }, btn);
    };
    view.appendChild(btn);
    for (const item of (j.data.items || [])) {
      view.appendChild(item.title ? buildCard(item) : el('div', 'cm-comment', item.body || ''));
    }
    openView();
    $('#cmTitle').textContent = '@' + p.handle;
    window.scrollTo(0, 0);
  });
}

/* ------------------------------------------------ views (feed <-> sub pages) */
/* 2026-12-14 (user: "massive dead space ... rows bleeding behind the bottom
   nav"): a view used to render BELOW the still-visible feed area. Opening a
   view now swaps it in for the feed; back closes it and returns to the feed. */
function openView() {
  $('#cm-feed').hidden = true;
  $('#cmToolbar').hidden = true;
  const v = $('#cmView');
  v.hidden = false;
  state.viewOpen = true;
}
function closeView() {
  const v = $('#cmView');
  if (!v || v.hidden) return;
  v.hidden = true;
  v.textContent = '';
  $('#cm-feed').hidden = false;
  $('#cmToolbar').hidden = false;
  $('#cmTitle').textContent = t('community');
  state.viewOpen = false;
}

/* --------------------------------------------------------------- circles §4.14 */
function openCircles() {
  api('circles.php', {}, 'GET').then((j) => {
    const view = $('#cmView');
    view.textContent = '';
    $('#cmTitle').textContent = t('circles');
    const hint = el('p', 'cm-hint', boot.lang === 'sw' ? 'Gusa kichuja ili kuchuja machapisho — hakuna kujiunga.' : 'Tap a circle to filter the feed — no joining needed.');
    hint.style.margin = '4px 0 8px';
    view.appendChild(hint);
    for (const c of (j.data.circles || [])) {
      const row = el('div', 'cm-circlerow');
      const icon = el('span', 'cm-circle-icon', c.name.slice(0, 2).toUpperCase());
      const accent = c.accent || '#34D399';
      icon.style.background = accent + '2E';
      icon.style.color = accent;
      row.appendChild(icon);
      const mid = el('div');
      mid.appendChild(el('div', 'cm-me-name', c.name));
      mid.appendChild(el('div', 'cm-hint', c.description || ''));
      row.appendChild(mid);
      // 2026-12-14: no Join wall and no "0 members" labels — the row is a
      // pure filter. Membership/mute stays available from any post menu.
      row.addEventListener('click', () => switchTab('circle', c.slug));
      view.appendChild(row);
    }
    openView();
    window.scrollTo(0, 0);
  });
}

/* --------------------------------------------------------------- inbox §4.16 */
function setUnreadBadge(value) {
  const unread = Math.max(0, Math.floor(Number(value) || 0));
  const dot = $('#cmBellDot');
  dot.hidden = unread === 0;
  dot.dataset.unread = String(unread);
  dot.dataset.count = unread > 9 ? '9+' : (unread ? String(unread) : '');
}
function markNotificationRead(ids, all = false) {
  const body = all ? { all: true } : { ids };
  return api('notifications_read.php', body, 'POST').then((result) => {
    if (result && result.ok && result.data) setUnreadBadge(result.data.unread);
    else if (result && result.error && ['offline', 'server'].includes(result.error.code)) {
      outboxPush({ endpoint: 'notifications_read.php', body, ts: Date.now() });
      if (all) {
        $$('.cm-inbox-row.is-unread').forEach((row) => {
          row.classList.remove('is-unread');
          row.setAttribute('aria-label', (row.getAttribute('aria-label') || '').replace(/ \(unread\)$/, ''));
        });
        setUnreadBadge(0);
      } else {
        let unread = Number($('#cmBellDot').dataset.unread) || 0;
        for (const id of ids || []) {
          const row = document.querySelector(`.cm-inbox-row[data-notification-id="${Number(id)}"]`);
          if (row && row.classList.contains('is-unread')) {
            row.classList.remove('is-unread');
            row.setAttribute('aria-label', (row.getAttribute('aria-label') || '').replace(/ \(unread\)$/, ''));
            unread = Math.max(0, unread - 1);
          }
        }
        setUnreadBadge(unread);
      }
    }
    return result;
  });
}
$('#cmBellBtn').onclick = () => {
  api('notifications.php', {}, 'GET').then((j) => {
    const view = $('#cmView');
    view.textContent = '';
    $('#cmTitle').textContent = t('notifications');
    const markAll = el('button', 'cm-outline', 'Mark all read');
    markAll.style.margin = '8px 0';
    markAll.onclick = () => markNotificationRead([], true).then((result) => { if (result && result.ok) $('#cmBellBtn').click(); });
    view.appendChild(markAll);
    for (const n of (j.data.items || [])) {
      const row = el('div', 'cm-inbox-row' + (n.is_read ? '' : ' is-unread'));
      row.dataset.notificationId = String(n.id);
      row.setAttribute('role', 'button');
      row.setAttribute('tabindex', '0');
      row.appendChild(avatarNode(n.actor || 'v', false, 32));
      const label = n.type === 'follow' ? `@${n.actor} followed you`
        : n.type === 'reply_post' ? `@${n.actor} replied to your post`
        : n.type === 'reply_comment' ? `@${n.actor} replied to your comment`
        : n.type === 'milestone' ? `Your post reached ${n.meta || 'a milestone'}`
        : n.meta || 'Moderator action';
      row.appendChild(el('div', null, label));
      row.setAttribute('aria-label', label + (n.is_read ? '' : ' (unread)'));
      const activateNotification = () => {
        markNotificationRead([n.id]).then((result) => {
          if (result && result.ok) {
            row.classList.remove('is-unread');
            row.setAttribute('aria-label', (row.getAttribute('aria-label') || '').replace(/ \(unread\)$/, ''));
          }
        });
        if (n.post_key) openDetail(n.post_key, n.comment_id ? true : undefined);
        else if (n.post_id) openDetail(n.post_id, n.comment_id ? true : undefined);
        else if (n.actor) openProfile(n.actor);
      };
      row.onclick = activateNotification;
      row.onkeydown = (event) => {
        if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); activateNotification(); }
      };
      view.appendChild(row);
    }
    openView();
    window.scrollTo(0, 0);
    setUnreadBadge(j.data.unread);
  });
};

/* --------------------------------------------------------------- search §4.17 */
$('#cmSearchBtn').onclick = () => {
  const full = openOverlay('#cmSearch');
  $('#cmSearchInput').focus();
  const body = $('#cmSearchBody');
  let timer = null;
  $('#cmSearchInput').oninput = () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
      const q = $('#cmSearchInput').value.trim();
      if (q.length < 2) { body.textContent = ''; return; }
      api('search.php', { q, type: 'posts' }, 'GET').then((j) => {
        body.textContent = '';
        const items = (j.data && j.data.items) || [];
        if (!items.length) {
          const e = el('div', 'cm-errcard');
          e.innerHTML = `<div>No matches for "${q.replace(/[<>&]/g, '')}. Try a simpler word, or ask the community.</div>`;
          const b = el('button', 'cm-primary', 'Ask in Community');
          b.onclick = () => { dismissOverlay($('#cmSearch')); openComposer(); };
          e.appendChild(b);
          body.appendChild(e);
          return;
        }
        for (const item of items) {
          const node = safeCard(item);
          if (node) body.appendChild(node);
        }
      });
    }, 250);
  };
};
$('#cmSearchBack').onclick = () => history.back();

/* ---------------------------------------------------------------- back (§5.1) */
$('#cmBack').onclick = () => {
  // 2026-12-14 (user: back "not configured to proper routing"): unwinding
  // order is overlay -> view (back to the feed) -> previous app page when we
  // came from one, else the dashboard.
  if (history.state && history.state.overlay) { history.back(); return; }
  if (state.viewOpen) { closeView(); return; }
  try {
    if (document.referrer && new URL(document.referrer).origin === location.origin && history.length > 1) {
      history.back();
      return;
    }
  } catch (e) { /* fall through */ }
  location.href = 'farmer_dashboard.php';
};

/* ------------------------------------------------------------- boot render */
buildStrip();
bindRail();
// Deep links (2026-12-14): the marketplace "Field guides" cards open
// community.php?circle=<slug> — land on that filter, not the default feed.
(function () {
  try {
    var qp = new URLSearchParams(location.search);
    var c = qp.get('circle');
    if (c && /^[a-z0-9-]{1,32}$/.test(c)) { switchTab('circle', c); return; }
    if (qp.get('tab') === 'following') { switchTab('following'); return; }
    // Shared post links (copy / native share): community.php?view=post&id=<post ref>.
    // The ref is validated before use; anything else falls back to the feed.
    const pv = qp.get('view'), pid = qp.get('id') || '';
    if (pv === 'post' && /^[A-Za-z0-9_-]{1,64}$/.test(pid)) { renderFeed(false); openDetail(pid); return; }
  } catch (e) { /* fall through to the default feed */ }
  renderFeed(false);
})();
setInterval(() => { if (!document.hidden) api('bootstrap.php', { unread: 1 }, 'GET').then((j) => {
  if (j && j.ok && j.data) setUnreadBadge(j.data.unread);
}); }, 60000);
api('bootstrap.php', { unread: 1 }, 'GET').then((j) => {
  if (j && j.ok && j.data) setUnreadBadge(j.data.unread);
});

// boot ?view= routing (legacy links from farmer_community.php / community_inbox.php)
const bootView = (boot.view || 'feed');
if (bootView === 'inbox') $('#cmBellBtn').click();

/* Keyboard-aware sheets: the sheet container follows the visual viewport so Publish and Send stay above the keyboard. */
if (window.visualViewport) {
  const syncVisualViewport = () => document.documentElement.style.setProperty('--cm-vvh', window.visualViewport.height + 'px');
  window.visualViewport.addEventListener('resize', syncVisualViewport);
  window.visualViewport.addEventListener('scroll', syncVisualViewport);
  syncVisualViewport();
}
