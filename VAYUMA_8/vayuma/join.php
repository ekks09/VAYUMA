<?php
/**
 * VAYUMA — Getting started choice (onboarding funnel step).
 * The intro carousel's "Getting Started" button lands here: the visitor
 * creates a free account (Start for free) or, if they already have one,
 * proceeds to log in. Server-rendered,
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
            --jn-muted: #5F6F65;
            --jn-line: #DCE8DD;
            --jn-gold: #E2B93B;
            --jn-gold-soft: #FBF3DA;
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
            padding: calc(env(safe-area-inset-top) + 10px) env(safe-area-inset-right) env(safe-area-inset-bottom) env(safe-area-inset-left);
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
            /* Drip-irrigation photo (1408px native, ~480px display) under a
               dark brand scrim so the white headline keeps full contrast. */
            background:
                linear-gradient(135deg, rgba(6, 59, 36, .94) 0%, rgba(6, 106, 54, .84) 52%, rgba(8, 125, 66, .74) 100%),
                linear-gradient(rgba(10, 25, 15, 0.75), rgba(10, 25, 15, 0.85)),
                url('assets/images/pwa/slide-4-irrigation-crops.jpg') center 62% / cover no-repeat,
                #063B24;
            border-radius: 22px;
            padding: clamp(20px, 5vw, 28px);
            color: #fff;
            box-shadow: 0 18px 48px rgba(6, 59, 36, 0.22), inset 0 0 0 1px rgba(255, 255, 255, .14);
        }
        .jn-hero--tag {
            display: inline-block; background: var(--jn-gold); color: var(--jn-text);
            padding: 6px 12px; border-radius: 999px; font-weight: 800; font-size: 12px;
            letter-spacing: .05em;
        }
        .jn-hero h1 { margin: 12px 0 8px; font-size: clamp(24px, 6vw, 30px); line-height: 1.2; color: #fff; }
        .jn-hero p { margin: 0; max-width: 46ch; line-height: 1.55; color: #E5F5E9; font-size: 15px; }
        .jn-choices {
            flex: 1 1 auto;
            display: grid; gap: 12px; align-content: start;
            padding: 18px 16px calc(18px + env(safe-area-inset-bottom));
            max-width: 520px; width: 100%; margin: 0 auto;
        }
        .jn-card {
            display: block; width: 100%; color: inherit; text-decoration: none;
            background: #fff; border: 1px solid var(--jn-line); border-radius: 22px;
            transition: border-color .2s ease, box-shadow .2s ease, transform .2s ease;
            -webkit-tap-highlight-color: transparent;
        }
        .jn-card:hover { border-color: var(--jn-green); box-shadow: 0 12px 32px rgba(6, 59, 36, 0.12); }
        .jn-card:active { transform: scale(.99); }
        .jn-card:focus-visible { outline: 3px solid var(--jn-gold); outline-offset: 3px; }
        .jn-ico {
            flex: 0 0 auto; display: grid; place-items: center;
            width: 46px; height: 46px; border-radius: 14px;
            background: var(--jn-light); color: var(--jn-green);
        }
        /* New account: the main choice */
        .jn-card--new { padding: 18px; box-shadow: 0 10px 28px rgba(6, 59, 36, 0.08); }
        .jn-new__head { display: flex; align-items: center; gap: 12px; }
        .jn-new__title { display: block; margin: 0; font-size: 18px; font-weight: 850; line-height: 1.25; }
        .jn-new__sub { display: block; margin: 3px 0 0; color: var(--jn-muted); font-size: 14px; line-height: 1.45; }
        .jn-perks { list-style: none; margin: 14px 0 0; padding: 0; display: flex; flex-wrap: wrap; gap: 8px; }
        .jn-perks li {
            display: inline-flex; align-items: center; gap: 6px; padding: 7px 11px;
            border-radius: 999px;
            /* Gold-on-charcoal selling-point badges: the pale pill let dark
               green text sink below WCAG contrast outdoors. */
            background: linear-gradient(rgba(245, 183, 0, 0.1), rgba(245, 183, 0, 0.1)), #121A14;
            border: 1px solid rgba(245, 183, 0, 0.3);
            font-size: 12.5px; font-weight: 700; color: #F5B700;
        }
        .jn-perks svg { color: #F5B700; }
        .jn-cta {
            margin-top: 16px; display: flex; align-items: center; justify-content: center; gap: 8px;
            min-height: 52px; border-radius: 14px; background: var(--jn-green); color: #fff;
            font-weight: 850; font-size: 16px; letter-spacing: .01em;
        }
        .jn-card--new:hover .jn-cta { background: var(--jn-green-dark); }
        /* Returning member: one clear line */
        .jn-card--login { display: flex; align-items: center; gap: 12px; padding: 14px 16px; }
        .jn-card--login .jn-ico { background: var(--jn-gold-soft); color: #9A7414; width: 42px; height: 42px; border-radius: 12px; }
        .jn-login__text { flex: 1 1 auto; min-width: 0; display: grid; gap: 2px; }
        .jn-login__ask { font-size: 13.5px; color: var(--jn-muted); font-weight: 600; }
        .jn-login__go { font-size: 16px; font-weight: 850; color: var(--jn-green-dark); }
        .jn-login__sub { font-size: 12.5px; color: var(--jn-muted); line-height: 1.4; }
        .jn-chev {
            flex: 0 0 auto; display: grid; place-items: center; width: 36px; height: 36px;
            border-radius: 999px; background: var(--jn-light); color: var(--jn-green-dark);
        }
        .jn-fineprint { margin: 4px 0 0; color: var(--jn-muted); font-size: 12.5px; line-height: 1.55; padding: 0 4px 24px; }
        .jn-fineprint a { color: var(--jn-green-dark); font-weight: 800; display: inline-flex; align-items: center; gap: 4px; white-space: nowrap; }
        @media (prefers-reduced-motion: reduce) { .jn-card { transition: none; } .jn-card:active { transform: none; } }
        @media (min-width: 760px) {
            body { display: grid; place-items: center; background: linear-gradient(180deg, #E7F2EA, var(--jn-bg)); }
            .jn-shell { width: min(480px, 92vw); height: auto; border-radius: 26px; overflow: hidden; background: var(--jn-bg); box-shadow: 0 24px 60px rgba(23, 61, 42, 0.18); padding: 8px 0 6px; }
        }
    </style>
</head>
<body>
<?php
$jnH = static fn(string $key): string => htmlspecialchars(t($key), ENT_QUOTES, 'UTF-8');
$jnCheck = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>';
$jnArrow = '<svg class="vy-arrow" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg>';
?>
<div class="jn-shell">
    <header class="jn-topbar">
        <a class="jn-brand" href="welcome.php" data-build-web-href="welcome.php" data-build-pwa-href="pwa_welcome.php?replay=1">
            <img src="assets/images/brand/shield-source.png" alt="" width="466" height="492" loading="eager" decoding="async">VAYUMA TRIX
        </a>
        <a class="jn-link" href="welcome.php" data-build-web-href="welcome.php" data-build-pwa-href="pwa_welcome.php?replay=1"><?= $jnH('intro_back') ?></a>
    </header>

    <section class="jn-hero" aria-labelledby="jn-title">
        <span class="jn-hero--tag"><?= $jnH('join_tag') ?></span>
        <h1 id="jn-title"><?= htmlspecialchars(t('join_title'), ENT_QUOTES, 'UTF-8') ?></h1>
        <p><?= htmlspecialchars(t('join_hero'), ENT_QUOTES, 'UTF-8') ?></p>
    </section>

    <main class="jn-choices">
        <a class="jn-card jn-card--new" href="register.php">
            <span class="jn-new__head">
                <span class="jn-ico"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M19 8v6"/><path d="M22 11h-6"/></svg></span>
                <span>
                    <span class="jn-new__title"><?= $jnH('join_new_title') ?></span>
                    <span class="jn-new__sub"><?= $jnH('join_new_sub') ?></span>
                </span>
            </span>
            <ul class="jn-perks">
                <li><?= $jnCheck ?><?= $jnH('join_perk_fast') ?></li>
                <li><?= $jnCheck ?><?= $jnH('join_perk_docs') ?></li>
                <li><?= $jnCheck ?><?= $jnH('join_perk_trial') ?></li>
            </ul>
            <span class="jn-cta"><?= htmlspecialchars(t('join_new_cta'), ENT_QUOTES, 'UTF-8') ?> <?= $jnArrow ?></span>
        </a>

        <a class="jn-card jn-card--login" href="login.php">
            <span class="jn-ico"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><path d="M10 17l5-5-5-5"/><path d="M15 12H3"/></svg></span>
            <span class="jn-login__text">
                <span class="jn-login__ask"><?= $jnH('join_have_account') ?></span>
                <span class="jn-login__go"><?= $jnH('join_proceed_login') ?></span>
                <span class="jn-login__sub"><?= htmlspecialchars(t('join_existing_sub'), ENT_QUOTES, 'UTF-8') ?></span>
            </span>
            <span class="jn-chev"><?= $jnArrow ?></span>
        </a>

        <p class="jn-fineprint">
            <?= htmlspecialchars(t('join_fineprint'), ENT_QUOTES, 'UTF-8') ?> <a href="subscription.php"><?= $jnH('join_plans_link') ?> <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
        </p>
        <p class="jn-fineprint"><a href="claim_account.php"><?= htmlspecialchars(vayuma_lang_is_sw() ? 'Umesajiliwa na mfanyakazi? Dai Akaunti' : 'Already onboarded by staff? Claim Account', ENT_QUOTES, 'UTF-8') ?> <?= $jnArrow ?></a></p>
    </main>
</div>
</body>
</html>
