<?php
/**
 * VAYUMA — PWA build welcome screen: the sliding-tiles welcome workflow.
 *
 * This screen belongs to the PWA build only (the installed app, standalone
 * display mode) — see includes/build_context.php for the build classification.
 * Shown from start.php the first time the app opens; each tile is one step of
 * the real workflow: welcome → claim your account → register your sign-in →
 * activate the 61-day free plan. Completion/skip is remembered in
 * localStorage; the workflow is never marked complete before the user
 * finishes or skips it.
 */
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/build_context.php';
vayuma_build_force('pwa');
?>
<!DOCTYPE html>
<html lang="<?= vayuma_html_lang() ?>" <?= vayuma_build_html_attr() ?>>
<head>
    <?php require __DIR__ . '/includes/pwa.php'; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <meta name="description" content="Welcome to VAYUMA — agriculture, connected.">
    <title>Welcome to VAYUMA | VAYUMA TRIX</title>
    <link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
    <style>
        :root {
            --pw-green: #087D42;
            --pw-dark: #0F5132;
            --pw-light: #E5F5E9;
            --pw-bg: #F4F8F5;
            --pw-text: #173D2A;
            --pw-muted: #69786E;
            --pw-accent: #E2B93B;
        }
        * { box-sizing: border-box; }
        html, body { height: 100%; }
        body {
            margin: 0;
            font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
            background: var(--pw-bg);
            color: var(--pw-text);
            overscroll-behavior: none;
        }
        .pw-shell {
            height: 100dvh;
            display: flex;
            flex-direction: column;
            padding: env(safe-area-inset-top) env(safe-area-inset-right) env(safe-area-inset-bottom) env(safe-area-inset-left);
        }
        .pw-topbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 12px 16px 8px;
            flex: 0 0 auto;
        }
        .pw-brand { display: inline-flex; align-items: center; gap: 9px; color: var(--pw-green); font-weight: 850; letter-spacing: .04em; font-size: 14px; text-decoration: none; }
        .pw-brand img { width: 34px; height: 34px; border-radius: 9px; object-fit: cover; }
        .pw-skip {
            border: none; background: transparent; color: var(--pw-muted);
            font: inherit; font-size: 14px; font-weight: 700; cursor: pointer;
            padding: 10px 12px; min-height: 44px; border-radius: 10px;
        }
        .pw-skip:hover { color: var(--pw-green); }

        .pw-track {
            flex: 1 1 auto;
            display: flex;
            overflow-x: auto;
            scroll-snap-type: x mandatory;
            scroll-behavior: smooth;
            scrollbar-width: none;
            -webkit-overflow-scrolling: touch;
        }
        .pw-track::-webkit-scrollbar { display: none; }
        .pw-slide {
            scroll-snap-align: start;
            scroll-snap-stop: always;
            flex: 0 0 100%;
            display: flex;
            flex-direction: column;
            min-width: 100%;
            min-height: 0;
        }
        .pw-media {
            flex: 1 1 auto;
            min-height: 0;
            position: relative;
            background: var(--pw-light);
            overflow: hidden;
        }
        .pw-media::after {
            content: ""; position: absolute; inset: 0 0 auto 0; height: 84px;
            background: linear-gradient(180deg, rgba(6, 59, 36, .38), rgba(6, 59, 36, 0));
            pointer-events: none;
        }
        .pw-media img {
            position: absolute; inset: 0;
            width: 100%; height: 100%; object-fit: cover;
            display: block;
        }
        .pw-copy {
            flex: 0 0 auto;
            padding: 18px 20px calc(16px + env(safe-area-inset-bottom));
            background: #fff;
            border-radius: 22px 22px 0 0;
            margin-top: -22px;
            position: relative;
            z-index: 2;
            box-shadow: 0 -8px 24px rgba(23, 61, 42, .08);
        }
        .pw-copy h2 { margin: 0 0 8px; font-size: clamp(21px, 5.4vw, 28px); line-height: 1.22; color: var(--pw-text); }
        .pw-step { display: inline-block; background: var(--pw-light); color: var(--pw-dark); padding: 5px 11px; border-radius: 999px; font-weight: 800; font-size: 11px; letter-spacing: .06em; margin: 0 0 10px; }
        .pw-pill { display: inline-block; background: var(--pw-accent); color: var(--pw-text); padding: 6px 12px; border-radius: 999px; font-weight: 800; font-size: 12px; letter-spacing: .05em; margin: 0 0 10px; }
        .pw-copy p { margin: 0 0 16px; color: var(--pw-muted); font-size: 15px; line-height: 1.6; }

        .pw-dots { display: flex; gap: 7px; justify-content: center; padding: 4px 0 10px; }
        .pw-dot { width: 8px; height: 8px; border-radius: 999px; background: #cfe0d4; border: none; padding: 0; cursor: pointer; transition: width .2s ease, background .2s ease; }
        .pw-dot.is-active { width: 22px; background: var(--pw-green); }

        .pw-controls { display: grid; gap: 10px; padding: 0 20px 14px; background: #fff; }
        .pw-btn {
            display: inline-flex; align-items: center; justify-content: center; gap: 8px;
            min-height: 50px; padding: 12px 20px;
            border-radius: 14px; font: inherit; font-size: 16px; font-weight: 800;
            cursor: pointer; text-decoration: none; border: 1px solid transparent;
            width: 100%;
        }
        .pw-btn--primary { background: var(--pw-green); color: #fff; }
        .pw-btn--primary:hover { background: var(--pw-dark); }
        .pw-btn--ghost { background: transparent; color: var(--pw-green); border-color: #bcd9c6; }
        .pw-btn--ghost:hover { background: var(--pw-light); }
        .pw-btn--login { font-weight: 600; gap: 6px; flex-wrap: wrap; }
        .pw-btn--login strong { font-weight: 850; }
        .pw-arrowrow { display: flex; gap: 10px; }
        .pw-arrowrow .pw-btn { width: auto; flex: 1; }
        .pw-hidden { display: none !important; }
        .pw-sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }

        @media (min-width: 760px) {
            .pw-shell { max-width: 460px; margin: 0 auto; padding-top: 24px; }
            .pw-shell::before { content: ""; display: block; flex: 1; }
            .pw-shell::after { content: ""; display: block; flex: 1; }
            body { display: flex; align-items: center; justify-content: center; background: linear-gradient(180deg, #e7f2ea, var(--pw-bg)); }
            .pw-shell { height: min(860px, 94dvh); border-radius: 26px; overflow: hidden; box-shadow: 0 24px 60px rgba(6, 59, 36, .24); background: var(--pw-bg); }
        }
    </style>
</head>
<body>
<div class="pw-shell">
    <header class="pw-topbar">
        <a class="pw-brand" href="welcome.php">
            <img src="assets/images/brand/shield-source.png" alt="">VAYUMA TRIX
        </a>
        <button type="button" class="pw-skip" id="pwSkip"><?= htmlspecialchars(t('intro_skip'), ENT_QUOTES, 'UTF-8') ?></button>
    </header>

    <div class="pw-track" id="pwTrack" tabindex="0" aria-label="Welcome workflow tiles — use the Next button or swipe">
        <section class="pw-slide" role="group" aria-label="Tile 1 of 4 — Welcome">
            <div class="pw-media">
                <picture>
                    <source srcset="assets/images/pwa/slide-1-welcome-landscape.webp" type="image/webp">
                    <img src="assets/images/pwa/slide-1-welcome-landscape.jpg" alt="Green Kenyan highland farm landscape at sunrise" width="768" height="1376" loading="eager" decoding="async">
                </picture>
            </div>
            <div class="pw-copy">
                <span class="pw-step"><?= htmlspecialchars(sprintf(t('intro_step'), 1, 4), ENT_QUOTES, 'UTF-8') ?></span>
                <h2><?= htmlspecialchars(t('intro_s1_title'), ENT_QUOTES, 'UTF-8') ?></h2>
                <p><?= htmlspecialchars(t('intro_s1_copy'), ENT_QUOTES, 'UTF-8') ?></p>
            </div>
        </section>
        <section class="pw-slide" role="group" aria-label="Tile 2 of 4 — Claim your account">
            <div class="pw-media">
                <picture>
                    <source srcset="assets/images/pwa/slide-2-aerial-crop-rows.webp" type="image/webp">
                    <img src="assets/images/pwa/slide-2-aerial-crop-rows.jpg" alt="Aerial view of neat maize crop rows on productive land" width="1408" height="768" loading="lazy" decoding="async">
                </picture>
            </div>
            <div class="pw-copy">
                <span class="pw-step"><?= htmlspecialchars(sprintf(t('intro_step'), 2, 4), ENT_QUOTES, 'UTF-8') ?></span>
                <h2><?= htmlspecialchars(t('intro_s2_title'), ENT_QUOTES, 'UTF-8') ?></h2>
                <p><?= htmlspecialchars(t('intro_s2_copy'), ENT_QUOTES, 'UTF-8') ?></p>
            </div>
        </section>
        <section class="pw-slide" role="group" aria-label="Tile 3 of 4 — Register your sign-in">
            <div class="pw-media">
                <picture>
                    <source srcset="assets/images/pwa/slide-3-produce-storage.webp" type="image/webp">
                    <img src="assets/images/pwa/slide-3-produce-storage.jpg" alt="Freshly harvested produce neatly arranged in crates at a collection store" width="1408" height="768" loading="lazy" decoding="async">
                </picture>
            </div>
            <div class="pw-copy">
                <span class="pw-step"><?= htmlspecialchars(sprintf(t('intro_step'), 3, 4), ENT_QUOTES, 'UTF-8') ?></span>
                <h2><?= htmlspecialchars(t('intro_s3_title'), ENT_QUOTES, 'UTF-8') ?></h2>
                <p><?= htmlspecialchars(t('intro_s3_copy'), ENT_QUOTES, 'UTF-8') ?></p>
            </div>
        </section>
        <section class="pw-slide" role="group" aria-label="Tile 4 of 4 — Activate your free plan">
            <div class="pw-media">
                <picture>
                    <source srcset="assets/images/pwa/slide-4-irrigation-crops.webp" type="image/webp">
                    <img src="assets/images/pwa/slide-4-irrigation-crops.jpg" alt="Drip irrigation lines watering healthy green vegetable crops" width="1408" height="768" loading="lazy" decoding="async">
                </picture>
            </div>
            <div class="pw-copy">
                <span class="pw-step"><?= htmlspecialchars(sprintf(t('intro_step'), 4, 4), ENT_QUOTES, 'UTF-8') ?></span>
                <span class="pw-pill"><?= htmlspecialchars(t('intro_pill'), ENT_QUOTES, 'UTF-8') ?></span>
                <h2><?= htmlspecialchars(t('intro_s4_title'), ENT_QUOTES, 'UTF-8') ?></h2>
                <p><?= htmlspecialchars(t('intro_s4_copy'), ENT_QUOTES, 'UTF-8') ?></p>
            </div>
        </section>
    </div>

    <div class="pw-dots" id="pwDots" role="tablist" aria-label="Slide position"></div>

    <nav class="pw-controls" aria-label="Introduction controls">
        <a class="pw-btn pw-btn--primary pw-hidden" id="pwStart" href="join.php"><?= htmlspecialchars(t('intro_start'), ENT_QUOTES, 'UTF-8') ?></a>
        <div class="pw-arrowrow" id="pwNavRow">
            <button type="button" class="pw-btn pw-btn--ghost pw-hidden" id="pwBack"><?= htmlspecialchars(t('intro_back'), ENT_QUOTES, 'UTF-8') ?></button>
            <button type="button" class="pw-btn pw-btn--primary" id="pwNext"><?= htmlspecialchars(t('intro_next'), ENT_QUOTES, 'UTF-8') ?> <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
        </div>
        <a class="pw-btn pw-btn--ghost pw-btn--login" id="pwLogin" href="login.php"><span><?= htmlspecialchars(t('join_have_account'), ENT_QUOTES, 'UTF-8') ?></span> <strong><?= htmlspecialchars(t('join_proceed_login'), ENT_QUOTES, 'UTF-8') ?></strong></a>
    </nav>

    <p class="pw-sr" id="pwLive" aria-live="polite"></p>
</div>

<script>
(function () {
  'use strict';
  var DONE_FLAG = 'vayuma_pwa_onboarded';
  var SLIDE_FLAG = 'vayuma_pwa_onboarded_slide';
  var replay = new URLSearchParams(location.search).has('replay');
  if (replay) { localStorage.removeItem(DONE_FLAG); localStorage.removeItem(SLIDE_FLAG); }
  else if (localStorage.getItem(DONE_FLAG) === '1') { location.replace('join.php'); return; }

  var track = document.getElementById('pwTrack');
  var slides = track.querySelectorAll('.pw-slide');
  var dotsWrap = document.getElementById('pwDots');
  var nextBtn = document.getElementById('pwNext');
  var backBtn = document.getElementById('pwBack');
  var startBtn = document.getElementById('pwStart');
  var navRow = document.getElementById('pwNavRow');
  var loginBtn = document.getElementById('pwLogin');
  var live = document.getElementById('pwLive');
  var current = 0;
  var total = slides.length;
  var slideOfFmt = <?= json_encode(t('intro_slide_of')) ?>;

  slides.forEach(function (_, i) {
    var d = document.createElement('button');
    d.type = 'button';
    d.className = 'pw-dot';
    d.setAttribute('aria-label', 'Go to slide ' + (i + 1));
    d.addEventListener('click', function () { go(i); });
    dotsWrap.appendChild(d);
  });
  var dots = dotsWrap.querySelectorAll('.pw-dot');

  function render() {
    dots.forEach(function (d, i) {
      d.classList.toggle('is-active', i === current);
      d.setAttribute('aria-current', i === current ? 'true' : 'false');
    });
    backBtn.classList.toggle('pw-hidden', current === 0);
    var last = current === total - 1;
    nextBtn.classList.toggle('pw-hidden', last);
    navRow.classList.toggle('pw-hidden', last);
    startBtn.classList.toggle('pw-hidden', !last);
    live.textContent = slideOfFmt.replace('%1$d', current + 1).replace('%2$d', total) + ': ' + slides[current].querySelector('h2').textContent;
    localStorage.setItem(SLIDE_FLAG, String(current));
  }

  function go(i, user) {
    current = Math.max(0, Math.min(total - 1, i));
    track.scrollTo({ left: current * track.clientWidth, behavior: 'smooth' });
    render();
  }

  nextBtn.addEventListener('click', function () { go(current + 1, true); });
  backBtn.addEventListener('click', function () { go(current - 1, true); });

  document.getElementById('pwSkip').addEventListener('click', function () {
    localStorage.setItem(DONE_FLAG, '1');
    localStorage.removeItem(SLIDE_FLAG);
    location.href = 'join.php';
  });

  startBtn.addEventListener('click', function () {
    localStorage.setItem(DONE_FLAG, '1');
    localStorage.removeItem(SLIDE_FLAG);
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'ArrowRight') go(current + 1, true);
    if (e.key === 'ArrowLeft') go(current - 1, true);
  });

  /* Keep state in sync with native swipes on the snap container. */
  var scrollTimer = null;
  track.addEventListener('scroll', function () {
    if (scrollTimer) return;
    scrollTimer = setTimeout(function () {
      scrollTimer = null;
      var idx = Math.round(track.scrollLeft / track.clientWidth);
      if (idx !== current && idx >= 0 && idx < total) { current = idx; render(); }
    }, 60);
  }, { passive: true });

  window.addEventListener('pageshow', function () {
    var saved = parseInt(localStorage.getItem(SLIDE_FLAG) || '0', 10);
    go(isNaN(saved) ? 0 : saved);
  });
})();
</script>
</body>
</html>
