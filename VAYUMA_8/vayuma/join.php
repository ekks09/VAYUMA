<?php
/**
 * VAYUMA — Getting started choice (onboarding funnel step).
 * The intro carousel's "Getting Started" button lands here: the visitor
 * chooses to create a free account (Start for free) or log in. Server-rendered,
 * no data collection on this page, brand palette only.
 */
require_once __DIR__ . '/includes/language.php';
?>
<!DOCTYPE html>
<html lang="<?= vayuma_html_lang() ?>">
<head>
    <?php require __DIR__ . '/includes/pwa.php'; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <meta name="description" content="Create your free VAYUMA account or log in to continue.">
    <title><?= htmlspecialchars(t('join_title'), ENT_QUOTES, 'UTF-8') ?> | VAYUMA TRIX</title>
    <link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
    <style>
        :root {
            --jn-green: #087D42;
            --jn-green-dark: #066A36;
            --jn-deep: #063B24;
            --jn-light: #E5F5E9;
            --jn-bg: #F4F8F5;
            --jn-text: #173D2A;
            --jn-muted: #69786E;
            --jn-gold: #E2B93B;
            --jn-gold-dark: #C9A22E;
        }
        * { box-sizing: border-box; }
        html, body { height: 100%; }
        body {
            margin: 0;
            font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
            background: var(--jn-bg);
            color: var(--jn-text);
            overscroll-behavior: none;
        }
        .jn-shell {
            min-height: 100dvh;
            display: flex;
            flex-direction: column;
            padding: env(safe-area-inset-top) env(safe-area-inset-right) env(safe-area-inset-bottom) env(safe-area-inset-left);
        }
        .jn-topbar {
            display: flex; align-items: center; justify-content: space-between;
            gap: 12px; padding: 12px 16px 8px; flex: 0 0 auto;
        }
        .jn-brand {
            display: inline-flex; align-items: center; gap: 9px;
            color: var(--jn-green); font-weight: 850; letter-spacing: .04em;
            font-size: 14px; text-decoration: none;
        }
        .jn-brand img { width: 34px; height: 34px; border-radius: 9px; object-fit: cover; }
        .jn-link { color: var(--jn-green-dark); font-weight: 700; font-size: 14px; text-decoration: underline; text-underline-offset: 3px; padding: 10px 4px; min-height: 44px; display: inline-flex; align-items: center; }
        .jn-hero {
            flex: 0 0 auto;
            margin: 6px 16px 0;
            background: linear-gradient(135deg, #063B24 0%, #066A36 52%, #087D42 100%);
            border-radius: 22px;
            padding: clamp(20px, 5vw, 30px);
            color: #fff;
            box-shadow: 0 18px 48px rgba(6, 59, 36, 0.22);
        }
        .jn-hero--tag {
            display: inline-block; background: var(--jn-gold); color: var(--jn-text);
            padding: 6px 12px; border-radius: 999px; font-weight: 800; font-size: 12px;
            letter-spacing: .05em;
        }
        .jn-hero h1 { margin: 10px 0 8px; font-size: clamp(24px, 6vw, 32px); line-height: 1.2; color: #fff; }
        .jn-hero p { margin: 0; max-width: 46ch; line-height: 1.55; color: #E5F5E9; font-size: 15px; }
        .jn-choices {
            flex: 1 1 auto;
            display: grid; gap: 14px; align-content: start;
            padding: 20px 16px calc(18px + env(safe-area-inset-bottom));
            max-width: 520px; width: 100%; margin: 0 auto;
        }
        .jn-card {
            display: flex; flex-direction: column; gap: 6px;
            width: 100%;
            background: #fff; border: 1px solid #DCE8DD; border-radius: 18px;
            padding: 18px; cursor: pointer;
            font: inherit; text-align: left;
            transition: border-color .2s ease, box-shadow .2s ease, transform .2s ease;
        }
        .jn-card:hover { border-color: var(--jn-green); box-shadow: 0 10px 30px rgba(6, 59, 36, 0.12); }
        .jn-card:focus-visible { outline: 3px solid var(--jn-accent, #E2B93B); outline-offset: 2px; }
        .jn-card--primary { background: var(--jn-green); border-color: var(--jn-green); color: #fff; }
        .jn-card--primary:hover { background: var(--jn-green-dark); }
        .jn-card--primary .jn-card--title, .jn-card--primary .jn-card--sub { color: #fff; }
        .jn-card--title { display: flex; align-items: center; gap: 8px; font-size: 17px; font-weight: 800; color: var(--jn-text); min-height: 44px; }
        .jn-card--sub { color: var(--jn-muted); font-size: 14px; line-height: 1.5; }
        .jn-card--cta { margin-top: 6px; font-weight: 800; font-size: 14px; color: var(--jn-green-dark); display: inline-flex; align-items: center; gap: 6px; }
        .jn-card--primary .jn-card--cta { color: var(--jn-gold); }
        .jn-fineprint { color: var(--jn-muted); font-size: 12.5px; line-height: 1.55; padding: 0 4px; }
        .jn-fineprint a { color: var(--jn-green-dark); font-weight: 700; }
        @media (min-width: 760px) {
            body { display: grid; place-items: center; background: linear-gradient(180deg, #E7F2EA, var(--jn-bg)); }
            .jn-shell { width: min(480px, 92vw); height: auto; border-radius: 26px; overflow: hidden; background: var(--jn-bg); box-shadow: 0 24px 60px rgba(23, 61, 42, 0.18); padding: 8px 0 6px; }
        }
    </style>
</head>
<body>
<div class="jn-shell">
    <header class="jn-topbar">
        <a class="jn-brand" href="welcome.php">
            <img src="assets/images/brand/shield-source.png" alt="">VAYUMA TRIX
        </a>
        <a class="jn-link" href="welcome.php"><?= htmlspecialchars(t('intro_back'), ENT_QUOTES, 'UTF-8') ?></a>
    </header>

    <section class="jn-hero" aria-labelledby="jn-title">
        <span class="jn-hero--tag"><?= htmlspecialchars(t('join_tag'), ENT_QUOTES, 'UTF-8') ?></span>
        <h1 id="jn-title"><?= htmlspecialchars(t('join_title'), ENT_QUOTES, 'UTF-8') ?></h1>
        <p><?= htmlspecialchars(t('join_hero'), ENT_QUOTES, 'UTF-8') ?></p>
    </section>

    <div class="jn-choices">
        <a class="jn-card jn-card--primary" href="register.php">
            <span class="jn-card--title">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M19 8v6"/><path d="M22 11h-6"/></svg>
                <?= htmlspecialchars(t('join_new_title'), ENT_QUOTES, 'UTF-8') ?>
            </span>
            <span class="jn-card--sub"><?= htmlspecialchars(t('join_new_sub'), ENT_QUOTES, 'UTF-8') ?></span>
            <span class="jn-card--cta"><?= htmlspecialchars(t('join_new_cta'), ENT_QUOTES, 'UTF-8') ?> <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span>
        </a>

        <a class="jn-card" href="login.php">
            <span class="jn-card--title">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><path d="M10 17l5-5-5-5"/><path d="M15 12H3"/></svg>
                <?= htmlspecialchars(t('join_existing_title'), ENT_QUOTES, 'UTF-8') ?>
            </span>
            <span class="jn-card--sub"><?= htmlspecialchars(t('join_existing_sub'), ENT_QUOTES, 'UTF-8') ?></span>
            <span class="jn-card--cta"><?= htmlspecialchars(t('join_existing_cta'), ENT_QUOTES, 'UTF-8') ?> <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span>
        </a>

        <p class="jn-fineprint">
            <?= htmlspecialchars(t('join_fineprint'), ENT_QUOTES, 'UTF-8') ?> <a href="subscription.php"><svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
        </p>
    </div>
</div>
</body>
</html>
