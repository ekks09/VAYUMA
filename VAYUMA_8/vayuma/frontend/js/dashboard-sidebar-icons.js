/*
 * Sidebar symbol tiles (redesigned 2026-12-22).
 *
 * This script used to carry its own private set of 19 icon paths and pick between
 * them by regex-matching the link text. That produced a second source of truth that
 * disagreed with the server-rendered icon, and the matching was text-based, so a
 * Kiswahili sidebar picked almost arbitrary glyphs.
 *
 * Now the server decides once (includes/dashboard_farmer_icon.php writes
 * data-nav-icon) and this file only decorates: it reads that decision and renders the
 * SAME symbol from frontend/images/nav-icons.svg. The keyword matcher survives purely
 * as a fallback for sidebars rendered without data-nav-icon (other roles, injected
 * markup), and it too points at the shared sprite instead of private paths.
 *
 * Decorative only: destinations, disabled states and labels stay server-rendered, so
 * the sidebar is complete and usable with JavaScript switched off.
 */
(() => {
  'use strict';
  const DEFAULT_SPRITE = 'frontend/images/nav-icons.svg?v=1#';
  let SPRITE = DEFAULT_SPRITE;

  // Names the server uses. Every one of these exists as a symbol in the sprite.
  const KNOWN = new Set(['overview', 'farms', 'barn', 'livestock', 'tasks', 'crop-health', 'market',
    'cashbook', 'produce', 'community', 'schemes', 'services', 'ai', 'climate', 'weather', 'soil',
    'score', 'opportunity', 'subscription', 'help', 'profile', 'category', 'download', 'exit',
    'bell', 'verify', 'default']);

  // Fallback vocabulary: legacy keyword kinds mapped onto the redesigned symbols, so no
  // page can render an icon that is not in the sprite.
  const ALIAS = {
    home: 'overview', settings: 'default', orders: 'produce', truck: 'services',
    book: 'help', people: 'community', card: 'subscription', health: 'crop-health',
    calendar: 'tasks', money: 'cashbook', crop: 'livestock', market: 'market',
    weather: 'climate', soil: 'soil', ai: 'ai', bell: 'bell', exit: 'exit',
    download: 'download', profile: 'profile', category: 'category',
  };

  function fromServer(el) {
    const carrier = el.querySelector(':scope > [data-nav-icon]') || (el.dataset && el.dataset.navIcon ? el : null);
    const name = carrier ? String(carrier.dataset.navIcon || '') : '';
    return KNOWN.has(name) ? name : '';
  }

  function kind(el) {
    const href = (el.getAttribute('href') || '').toLowerCase();
    // Ignore return URLs so a profile link returning to a dashboard is not mistaken for
    // the dashboard action itself. Explicit feature keys are preserved.
    const feature = (href.match(/[?&]feature=([a-z_]+)/) || [])[1] || '';
    const value = (href.split('?')[0] + ' ' + feature + ' ' + el.textContent + ' ' + (el.getAttribute('title') || '')).toLowerCase();
    if (el.classList.contains('va-category-link')) return 'category';
    if (el.classList.contains('va-personal-details-link')) return 'profile';
    if (el.classList.contains('va-install-entry')) return 'download';
    if (/logout|sign out/.test(value)) return 'exit';
    if (/dashboard|dashibodi|overview|muhtasari/.test(value)) return 'overview';
    if (/subscription|billing|usajili/.test(value)) return 'subscription';
    if (/notif|arifa|alert|bell/.test(value)) return 'bell';
    if (/verification|verified|thibitish/.test(value)) return 'verify';
    if (/profile|account|settings|wasifu/.test(value)) return 'profile';
    if (/climate|hewa/.test(value)) return 'climate';
    if (/weather|forecast|hangewa/.test(value)) return 'weather';
    if (/soil|udongo/.test(value)) return 'soil';
    if (/disease|pest|health|veterinar|afya/.test(value)) return 'crop-health';
    if (/calendar|visit|schedule|kazi/.test(value)) return 'tasks';
    if (/\bai\b|advisory/.test(value)) return 'ai';
    if (/community|pulse|jamii|taarifa za karibu/.test(value)) return 'community';
    if (/scheme|government|serikali/.test(value)) return 'schemes';
    if (/service|extension|huduma/.test(value)) return 'services';
    if (/score|rating|alama/.test(value)) return 'score';
    if (/opportunit|fursa/.test(value)) return 'opportunity';
    if (/farm|shamba/.test(value)) return 'farms';
    if (/produce|crop|mazao|list/.test(value)) return 'produce';
    if (/market|soko|sell|buy/.test(value)) return 'market';
    if (/transport|delivery|vehicle/.test(value)) return 'services';
    if (/order|request|report|history/.test(value)) return 'produce';
    if (/finance|loan|budget|earning|money|insurance|bank|cashbook|fedha/.test(value)) return 'cashbook';
    if (/research|resource|education|knowledge/.test(value)) return 'help';
    return 'default';
  }

  function makeSymbol(name) {
    const symbol = document.createElement('span');
    symbol.className = 'va-action-symbol va-action-symbol--' + name;
    symbol.setAttribute('aria-hidden', 'true');
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('focusable', 'false');
    // <use> against the shared sprite: one drawing per concept, cached once, and the
    // tile is guaranteed to look exactly like the no-JS icon it replaces.
    const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
    use.setAttribute('href', SPRITE + 'va-nav-' + name);
    svg.appendChild(use);
    symbol.appendChild(svg);
    return symbol;
  }

  function initialize() {
    document.querySelectorAll('aside.va-sidebar, aside.va-dash-sidebar').forEach((sidebar) => {
      if (!sidebar.querySelector('.va-category-link')) return;
      // The shell owns the (content-hashed) sprite URL; fall back to the minted token.
      SPRITE = (sidebar.getAttribute('data-nav-sprite') || DEFAULT_SPRITE);
      sidebar.classList.add('va-sidebar--visual');
      sidebar.querySelectorAll('.va-nav-item, .va-dash-sidebar--nav-item, .va-logout-item, .va-install-entry, .va-sidebar--bottom > a[href="subscription.php"]').forEach((el) => {
        if (el.querySelector(':scope > .va-action-symbol')) return;
        // Server decides; keyword matching only fills the gaps.
        const guessed = kind(el);
        // kind() may already return a sprite name; aliasing it blindly would map every
        // known glyph through a table that only holds the legacy vocabulary.
        const name = fromServer(el) || (KNOWN.has(guessed) ? guessed : (ALIAS[guessed] || 'default'));
        const symbol = makeSymbol(name);
        const old = el.querySelector(':scope > svg, :scope > .va-nav-icon, :scope > .va-dash-sidebar--icon, :scope > .va-install-entry__icon, :scope > span[aria-hidden="true"]');
        if (old) old.classList.add('va-action-original-icon');
        el.insertBefore(symbol, el.firstChild);
      });
    });
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initialize, { once: true });
  else initialize();
})();
