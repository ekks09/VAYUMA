/* PWA registration and install guidance. No notification permission is requested. */
(() => {
  'use strict';
  const script = document.currentScript;
  if (!script) return;
  const worker = new URL('../../sw.js', script.src);
  let installEvent = null;
  let notice = null;
  const entries = [];
  const launchers = [];
  let dialog = null;
  let returnFocus = null;
  const dismissalKey = 'vayuma-install-dismissed-until';
  const isIOS = /iPad|iPhone|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  const isAndroid = /Android/i.test(navigator.userAgent);
  const standalone = () => window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
  const sw = () => (document.querySelector('.va-language-selector a[lang="sw"].active') || document.documentElement.lang.toLowerCase().startsWith('sw'));
  const text = (en, kiswahili) => sw() ? kiswahili : en;
  const dismissed = () => { try { return Number(localStorage.getItem(dismissalKey) || 0) > Date.now(); } catch (_) { return false; } };
  const rememberDismissal = () => { try { localStorage.setItem(dismissalKey, String(Date.now() + 7 * 24 * 60 * 60 * 1000)); } catch (_) {} };

  window.addEventListener('beforeinstallprompt', event => {
    event.preventDefault();
    installEvent = event;
    if (document.readyState !== 'loading') showNotice();
  });
  window.addEventListener('appinstalled', () => {
    installEvent = null;
    if (notice) { notice.remove(); notice = null; }
    entries.forEach(markInstalled);
    launchers.forEach(entry => { entry.hidden = true; });
    qsa(document, '[data-pwa-install], .va-install-entry').forEach(markInstalled);
    closeDialog();
    installedToast();
  });
  function installedToast() {
    if (!document.body) return;
    const toast = document.createElement('section');
    toast.className = 'va-install-done';
    toast.setAttribute('role', 'status');
    toast.textContent = text(
      'VAYUMA TRIX is installed. Open it from your home screen.',
      'VAYUMA TRIX imesakinishwa. Fungua kutoka kwenye skrini yako kuu.'
    );
    document.body.append(toast);
    setTimeout(() => { toast.remove(); }, 6000);
  }

  function qsa(root, sel) {
    if (root && typeof root.querySelectorAll === 'function') return Array.from(root.querySelectorAll(sel));
    if (root && typeof root.querySelector === 'function') {
      const one = root.querySelector(sel);
      return one ? [one] : [];
    }
    return [];
  }
  function markInstalled(entry) {
    if (!entry) return;
    /* 2026-12-12: page-level install buttons (welcome download band, nav)
       never silently vanish — they flip to a visible "Installed" state.
       Injected chrome (install entries, floating launcher) still hides. */
    const persistentCta = entry.matches && entry.matches('[data-pwa-install]');
    if (!persistentCta) entry.hidden = true;
    entry.setAttribute('aria-label', text('VAYUMA TRIX is installed', 'VAYUMA TRIX imesakinishwa'));
    entry.title = text('VAYUMA TRIX is installed', 'VAYUMA TRIX imesakinishwa');
    const label = qsa(entry, 'span').find(node => !(node.classList && node.classList.contains('va-install-entry__icon')));
    if (label) label.textContent = text('App installed', 'Programu imesakinishwa');
    if (persistentCta) {
      entry.disabled = true;
      entry.classList.add('is-installed');
    }
  }

  function closeDialog() {
    if (!dialog) return;
    dialog.remove(); dialog = null;
    if (returnFocus && returnFocus.isConnected) returnFocus.focus();
    returnFocus = null;
  }
  function instructions() {
    if (isIOS) return text('On your iPhone or iPad, open this site in Safari. Tap Share, then choose Add to Home Screen and tap Add. On newer iOS versions you may need to scroll down in the Share menu.', 'Kwenye iPhone au iPad, fungua tovuti hii katika Safari. Gusa Shiriki, kisha chagua Ongeza kwenye Skrini ya Mwanzo na uguse Ongeza. Huenda ukahitaji kusogeza chini kwenye menyu ya Shiriki.');
    if (isAndroid) return text('Open your browser menu (usually the three dots), then choose Install app or Add to Home screen. The wording depends on your browser.', 'Fungua menyu ya kivinjari (kwa kawaida nukta tatu), kisha chagua Sakinisha programu au Ongeza kwenye skrini ya mwanzo. Maneno hutegemea kivinjari chako.');
    return text('Use your browser menu and choose Install app or Add to Home screen, if available. You can continue using VAYUMA TRIX in your browser.', 'Tumia menyu ya kivinjari chako na uchague Sakinisha programu au Ongeza kwenye skrini ya mwanzo, ikiwa inapatikana. Unaweza kuendelea kutumia VAYUMA TRIX kwenye kivinjari.');
  }
  function showDialog(titleText, messageText) {
    if (dialog) return;
    returnFocus = document.activeElement;
    dialog = document.createElement('div');
    dialog.className = 'va-install-backdrop';
    const box = document.createElement('section');
    box.className = 'va-install-dialog'; box.setAttribute('role', 'dialog'); box.setAttribute('aria-modal', 'true'); box.setAttribute('aria-labelledby', 'va-install-title');
    const title = document.createElement('h2'); title.id = 'va-install-title'; title.textContent = titleText;
    const paragraph = document.createElement('p'); paragraph.textContent = messageText;
    const close = document.createElement('button'); close.type = 'button'; close.className = 'va-install-close'; close.textContent = text('Got it', 'Nimeelewa'); close.addEventListener('click', closeDialog);
    box.append(title, paragraph, close); dialog.append(box); document.body.append(dialog);
    dialog.addEventListener('click', e => { if (e.target === dialog) closeDialog(); });
    dialog.addEventListener('keydown', e => { if (e.key === 'Escape') { e.preventDefault(); closeDialog(); } else if (e.key === 'Tab') { e.preventDefault(); close.focus(); } });
    close.focus();
  }
  function showInstructions() { showDialog(text('Install VAYUMA TRIX', 'Sakinisha VAYUMA TRIX'), instructions()); }
  async function requestInstall() {
    if (standalone()) return;
    if (!installEvent) { showInstructions(); return; }
    const event = installEvent; installEvent = null;
    try {
      await event.prompt();
      await event.userChoice;
    } catch (_) { showInstructions(); }
    // Browsers may dispatch a fresh beforeinstallprompt after a dismissal.
  }
  function addEntry() {
    const sidebar = document.querySelector('aside.va-sidebar, aside.va-dash-sidebar');
    const sidebarTarget = sidebar && (sidebar.querySelector('.va-sidebar--bottom') || sidebar);
    // 2026-12-12 T23: the v2 farmer shell has NO .vy-user-menu__popover — its
    // account menu is details.vy-user-menu (and mobile keeps nav in the dock's
    // More sheet). Match both so "Install" is reachable on phones, where the
    // sidebar is off-canvas.
    const accountTarget = document.querySelector('.vy-user-menu__popover')
      || document.querySelector('details.vy-user-menu');
    const moreSheetTarget = document.querySelector('details.m-sheet .m-sheet__panel, details.m-sheet');
    const topbarTarget = document.querySelector('.va-topbar--user')
      || document.querySelector('.va-topbar--actions')
      || document.querySelector('header.va-topbar')
      || document.querySelector('header.top nav')
      // The vy-* farmer workspace has no va-topbar hook; its workspace bar is
      // the top chrome (2026-12-10: the install CTA went missing there when
      // the v2 shell replaced va-topbar with vy-workspace-bar).
      || document.querySelector('header.vy-workspace-bar');
    // Keep a visible topbar action in addition to the convenient sidebar and
    // account-menu entries. Dismissing the reminder must never hide install.
    const targets = [sidebarTarget, accountTarget, moreSheetTarget, topbarTarget].filter(Boolean);
    targets.forEach(target => {
      if (target.querySelector('.va-install-entry')) return;
      const entry = document.createElement('button'); entry.type = 'button';
      entry.className = 'va-install-entry' + ((target === accountTarget || target === moreSheetTarget) ? ' va-install-entry--account' : (target === sidebarTarget ? '' : ' va-install-entry--top'));
      entry.setAttribute('aria-label', text('Install VAYUMA TRIX', 'Sakinisha VAYUMA TRIX'));
      entry.title = text('Install VAYUMA TRIX', 'Sakinisha VAYUMA TRIX');
      const icon = document.createElement('span'); icon.className = 'va-install-entry__icon'; icon.setAttribute('aria-hidden', 'true');
      icon.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12m0 0 4-4m-4 4-4-4"/><path d="M5 18v3h14v-3"/></svg>';
      const label = document.createElement('span'); label.textContent = text('Install', 'Sakinisha');
      entry.append(icon, label); entry.addEventListener('click', requestInstall);
      if (standalone()) markInstalled(entry);
      if (target === sidebar) target.append(entry); else target.prepend(entry);
      entries.push(entry);
    });
  }
  function wireInstallTriggers() {
    const wired = typeof document.querySelectorAll === 'function'
      ? document.querySelectorAll('[data-pwa-install]')
      : qsa(document, '[data-pwa-install]');
    Array.from(wired).forEach(entry => {
      if (entry.dataset.pwaInstallBound === '1') return;
      entry.dataset.pwaInstallBound = '1';
      entry.addEventListener('click', requestInstall);
      if (standalone()) markInstalled(entry);
    });
  }
  function addPersistentLauncher() {
    if (standalone() || !document.querySelector('meta[name="vayuma-authenticated"][content="1"]')) return;
    const entry = document.createElement('button');
    entry.type = 'button';
    entry.className = 'va-install-launcher';
    entry.setAttribute('aria-label', text('Install VAYUMA TRIX', 'Sakinisha VAYUMA TRIX'));
    entry.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12m0 0 4-4m-4 4-4-4"/><path d="M5 18v3h14v-3"/></svg><span>' + text('Install app', 'Sakinisha programu') + '</span>';
    entry.addEventListener('click', requestInstall);
    document.body.append(entry);
    launchers.push(entry);
  }
  function showNotice() {
    if (!document.body || notice || standalone() || dismissed() || !(isIOS || isAndroid || installEvent)) return;
    notice = document.createElement('section'); notice.className = 'va-install-notice'; notice.setAttribute('aria-label', text('Install VAYUMA TRIX', 'Sakinisha VAYUMA TRIX'));
    const title = document.createElement('strong'); title.textContent = text('Take VAYUMA TRIX with you', 'Tumia VAYUMA TRIX popote');
    const message = document.createElement('p'); message.textContent = isIOS ? text('In Safari, tap Share, then Add to Home Screen. If you opened this in another app, open it in Safari first.', 'Katika Safari, gusa Shiriki, kisha Ongeza kwenye Skrini ya Mwanzo. Ikiwa umefungua kupitia programu nyingine, fungua kwanza katika Safari.') : text('Add VAYUMA TRIX to your home screen for quick access.', 'Ongeza VAYUMA TRIX kwenye skrini ya mwanzo ili kufungua kwa urahisi.');
    const actions = document.createElement('div'); actions.className = 'va-install-actions';
    const install = document.createElement('button'); install.type = 'button'; install.textContent = text('Install app', 'Sakinisha programu'); install.addEventListener('click', requestInstall);
    const later = document.createElement('button'); later.type = 'button'; later.className = 'va-install-later'; later.textContent = text('Not now', 'Sio sasa'); later.addEventListener('click', () => { rememberDismissal(); notice.remove(); notice = null; });
    actions.append(install, later); notice.append(title, message, actions); document.body.append(notice);
  }
  function initialize() { addEntry(); wireInstallTriggers(); addPersistentLauncher(); showNotice(); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initialize, {once:true}); else initialize();
  /* Connectivity indicator (agri-PWA research pattern): rural users need a
     visible, honest offline state. No claims about background syncing. */
  const offlineBanner = document.createElement('div');
  offlineBanner.className = 'va-offline-banner';
  offlineBanner.setAttribute('role', 'status');
  offlineBanner.hidden = true;
  const offlineMessage = () => text(
    'You are offline — pages will not load until the connection returns. Your installed app stays ready.',
    'Hauna mtandao — kurasa hazitafunguka hadi muunganisho urejee. Programu uliyosakinisha iko tayari.'
  );
  const ensureBanner = () => { if (!offlineBanner.isConnected) document.body.appendChild(offlineBanner); };
  const syncBanner = () => { ensureBanner(); offlineBanner.hidden = navigator.onLine; offlineBanner.textContent = offlineMessage(); };
  window.addEventListener('online', syncBanner);
  window.addEventListener('offline', syncBanner);
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', syncBanner, {once:true}); else syncBanner();

  if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
      navigator.serviceWorker.register(worker.href, {scope: new URL('./', worker).pathname}).catch(() => {});
    });
    /* Update toast: when a new service worker takes control mid-session,
       offer a one-tap refresh instead of silently serving the old shell. */
    let updateToast = null;
    let hadController = !!navigator.serviceWorker.controller;
    navigator.serviceWorker.addEventListener('controllerchange', () => {
      if (!hadController) { hadController = true; return; }
      if (updateToast || !document.body) return;
      updateToast = document.createElement('section');
      updateToast.className = 'va-update-toast';
      updateToast.setAttribute('role', 'status');
      const label = document.createElement('button');
      label.type = 'button';
      label.className = 'va-update-toast__btn';
      label.textContent = text('New update ready — tap to refresh', 'Sasisho jipya liko tayari — gusa kusasisha');
      label.addEventListener('click', () => window.location.reload());
      const close = document.createElement('button');
      close.type = 'button';
      close.className = 'va-update-toast__close';
      close.setAttribute('aria-label', text('Dismiss update notice', 'Ficha arifa ya sasisho'));
      close.textContent = '×';
      close.addEventListener('click', () => { updateToast.remove(); updateToast = null; });
      updateToast.append(label, close);
      document.body.append(updateToast);
    });
  }
})();
