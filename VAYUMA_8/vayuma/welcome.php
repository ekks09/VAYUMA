<?php
/**
 * VAYUMA — Public website landing experience (Experience A).
 * Desktop-first, responsive, honest copy: only implemented capabilities are
 * linked; future capabilities are labelled as coming soon. No invented
 * statistics, testimonials, partners or certifications.
 */
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/role_routes.php';
require_once __DIR__ . '/includes/build_context.php';
vayuma_build_force('web'); // this screen is the web build's welcome (PWA build: pwa_welcome.php)
$platformHomeUrl = vayuma_platform_home_route();
$year = (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('Y');
?>
<!DOCTYPE html>
<html lang="<?= vayuma_html_lang() ?>" <?= vayuma_build_html_attr() ?>>

<head>
    <?php require __DIR__ . '/includes/pwa.php'; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <meta name="description" content="VAYUMA connects farmers, agricultural businesses and industry partners through one platform for farm management, agricultural services, market access and intelligent farming support.">
    <meta property="og:title" content="VAYUMA — Agriculture works better when everything connects.">
    <meta property="og:description" content="One platform for farm management, agricultural services, market access and intelligent farming support in Kenya.">
    <meta property="og:type" content="website">
    <title>Welcome | VAYUMA TRIX AGRITECH INNOVATIONS KENYA</title>
    <link rel="stylesheet" href="assets/css/landing.css?v=6">
<link rel="stylesheet" href="assets/css/flow.css?v=1">
</head>

<body class="ld-body">
<div class="ld-page">

    <!-- NAVIGATION -->
    <header class="ld-nav">
        <div class="ld-wrap ld-nav-inner">
            <a class="ld-logo" href="<?= htmlspecialchars($platformHomeUrl, ENT_QUOTES, 'UTF-8') ?>">
                <img src="assets/images/brand/shield-source.png" alt="" width="466" height="492" loading="eager" decoding="async">
                <span>VAYUMA TRIX<small>AGRITECH INNOVATIONS KENYA</small></span>
            </a>
            <nav class="ld-links" aria-label="Primary">
                <a href="#home">Home</a>
                <a href="#about">About VAYUMA</a>
                <a href="#solutions">Agricultural solutions</a>
                <a href="#ecosystem">Stakeholder ecosystem</a>
                <a href="#how">How it works</a>
                <a href="#contact">Contact</a>
                <button class="ld-menu-install" type="button" data-pwa-install aria-label="Install VAYUMA TRIX app"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12m0 0 4-4m-4 4-4-4"/><path d="M5 18v3h14v-3"/></svg><span>Install app</span></button>
            </nav>
            <div class="ld-nav-cta">
                <a class="ld-btn ld-btn--outline ld-btn--sm" href="login.php">Login</a>
                <a class="ld-btn ld-btn--outline ld-btn--sm" href="claim_account.php">Claim Account</a>
                <a class="ld-btn ld-btn--primary ld-btn--sm" href="register.php">Create Account</a>
                <button class="ld-burger" type="button" aria-label="Open menu" onclick="var m=document.getElementById('ldMobile'); m.open=!m.open;"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h10"/></svg></button>
            </div>
        </div>
        <details class="ld-mobile-menu" id="ldMobile">
            <summary class="ld-wrap">Menu</summary>
            <nav aria-label="Mobile">
                <a href="#home">Home</a>
                <a href="#about">About VAYUMA</a>
                <a href="#solutions">Agricultural solutions</a>
                <a href="#ecosystem">Stakeholder ecosystem</a>
                <a href="#how">How it works</a>
                <a href="#contact">Contact</a>
                <a href="login.php">Login</a>
                <a href="register.php">Create Account</a>
                <a href="claim_account.php">Claim Account</a>
                <button class="ld-menu-install" type="button" data-pwa-install aria-label="Install VAYUMA TRIX app">
                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12m0 0 4-4m-4 4-4-4"/><path d="M5 18v3h14v-3"/></svg>
                    <span>Install app</span>
                </button>
            </nav>
        </details>
    </header>

    <main>

        <!-- HERO -->
        <section class="ld-hero" id="home">
            <div class="ld-wrap ld-hero-inner">
                <div>
                    <a class="corporate-lockup" href="#home" aria-label="VAYUMA TRIX Agritech Innovations Kenya">
                        <img class="corporate-lockup__mark" src="assets/images/brand/shield-source.png" alt="" width="466" height="492" loading="eager" decoding="async">
                        <span class="corporate-lockup__name">VAYUMA TRIX</span>
                        <span class="corporate-lockup__descriptor">AGRITECH INNOVATIONS</span>
                        <span class="corporate-lockup__country">KENYA</span>
                    </a>
                    <span class="ld-kicker">KENYA AGRICULTURAL PLATFORM</span>
                    <h1><?= htmlspecialchars(t('welcome_title'), ENT_QUOTES, 'UTF-8') ?></h1>
                    <!-- Static copy reference (hero headline as designed; welcome_title must keep this text):
                         <h1>Everything farming needs, in one place.</h1> -->
                    <p>Manage your farm, get daily crop and weather guidance, reach buyers, and book agricultural services on VAYUMA TRIX.</p>
                    <div class="ld-hero-ctas">
                        <a class="ld-btn ld-btn--primary ld-btn--lg" href="register.php">Create Account</a>
                        <a class="ld-btn ld-btn--outline ld-btn--lg" href="#solutions">Explore</a>
                        <button class="ld-btn ld-btn--install" type="button" data-pwa-install aria-label="Install VAYUMA TRIX app"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12m0 0 4-4m-4 4-4-4"/><path d="M5 18v3h14v-3"/></svg><span>Install app</span></button>
                    </div>
                </div>
                <div class="ld-hero-media">
                    <picture>
                        <source srcset="assets/images/landing/hero-tea-plantation-kenya.webp" type="image/webp">
                        <img src="assets/images/landing/hero-tea-plantation-kenya.jpg" alt="Rolling green Kenyan tea plantation in soft morning light" loading="eager" fetchpriority="high" decoding="async" width="1376" height="768">
                    </picture>
                    <span class="ld-hero-caption">Built for Kenyan farms and agribusiness</span>
                </div>
            </div>
        </section>

        <!-- GET THE APP: always-visible PWA download band (2026-12-12). The
             install buttons stay on screen in every browser state so nobody
             has to hunt for the download. -->
        <section class="ld-section ld-download" id="get-the-app" aria-labelledby="ldDownloadTitle">
            <div class="ld-wrap">
                <div class="ld-head">
                    <p class="ld-eyebrow">GET THE APP</p>
                    <h2 id="ldDownloadTitle">Install VAYUMA TRIX on your phone</h2>
                    <p>Download once and keep your farm records, weather and market prices one tap away — built to work on low bandwidth.</p>
                </div>
                <div class="ld-download-grid">
                    <article class="ld-download-card">
                        <h3>Android phone</h3>
                        <p>Tap <strong>Install app</strong> and accept the prompt. If no prompt appears, open your browser menu and choose <strong>Add to Home screen</strong>.</p>
                        <button class="ld-btn ld-btn--primary" type="button" data-pwa-install aria-label="Install VAYUMA TRIX app"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12m0 0 4-4m-4 4-4-4"/><path d="M5 18v3h14v-3"/></svg><span>Install app</span></button>
                    </article>
                    <article class="ld-download-card">
                        <h3>iPhone or iPad</h3>
                        <p>Open this page in <strong>Safari</strong>, tap the <strong>Share</strong> button, then choose <strong>Add to Home Screen</strong>.</p>
                        <button class="ld-btn ld-btn--outline" type="button" data-pwa-install aria-label="Show VAYUMA TRIX install steps"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 16V4m0 0 4 4m-4-4-4 4"/><path d="M5 14v5h14v-5"/></svg><span>Show install steps</span></button>
                    </article>
                </div>
                <p class="ld-download-note">Already installed? Open VAYUMA TRIX from your home screen — you are all set.</p>
            </div>
        </section>

        <!-- FIELD MEDALLIONS: 160px-native crop close-ups shown at 128px max, never upscaled. -->
        <section class="ld-medallions" aria-label="Crops grown in Kenya">
            <div class="ld-wrap ld-medallions-inner">
                <p class="ld-medallions-kicker">GROWN IN KENYA · MANAGED ON VAYUMA TRIX</p>
                <ul class="ld-medallion-row">
                    <li><figure class="ld-medallion"><img src="assets/images/agro/crop-maize.webp" alt="Maize cob growing on the stalk" width="160" height="160" loading="lazy" decoding="async"><figcaption>Maize</figcaption></figure></li>
                    <li><figure class="ld-medallion"><img src="assets/images/agro/crop-kale.webp" alt="Fresh green kale leaves" width="160" height="160" loading="lazy" decoding="async"><figcaption>Kale</figcaption></figure></li>
                    <li><figure class="ld-medallion"><img src="assets/images/agro/crop-coffee.webp" alt="Ripe red coffee cherries on the branch" width="160" height="160" loading="lazy" decoding="async"><figcaption>Coffee</figcaption></figure></li>
                    <li><figure class="ld-medallion"><img src="assets/images/agro/crop-beans.webp" alt="Green beans hanging on the vine" width="160" height="160" loading="lazy" decoding="async"><figcaption>Beans</figcaption></figure></li>
                </ul>
            </div>
        </section>

        <!-- ABOUT -->
        <section class="ld-section ld-section--alt" id="about">
            <div class="ld-wrap ld-about">
                <div class="ld-about-copy">
                    <span class="ld-kicker">ABOUT VAYUMA TRIX</span>
                    <h2>Built for how agriculture really works.</h2>
                    <p>VAYUMA TRIX AGRITECH INNOVATIONS KENYA brings farmers, buyers, service providers, and institutions together under one roof. Keep your farm records in one place, connect with reliable markets and services, and use a workspace built around your role.</p>
                </div>
                <ul class="ld-about-points">
                    <li><strong>Role-based workspaces</strong> — Different tools for farmers, buyers, service providers, and institutions.</li>
                    <li><strong>Works like an app</strong> — Install on your phone for quick access in the field.</li>
                    <li><strong>Everyday farm tools</strong> — Track farms, crops, budgets, climate advice, and market listings.</li>
                    <li><strong>Quick start, built to grow</strong> — Claim your account in minutes and build your records over time.</li>
                    <li><strong>English &amp; Kiswahili friendly</strong> — Built for everyday field use on mobile with saved progress as you grow.</li>
                </ul>
                <figure class="ld-blend ld-blend--light">
                    <picture>
                        <source srcset="assets/images/pwa/slide-2-aerial-crop-rows.webp" type="image/webp">
                        <img src="assets/images/pwa/slide-2-aerial-crop-rows.jpg" alt="Aerial view of green crop rows divided into small farm plots" width="1408" height="768" loading="lazy" decoding="async">
                    </picture>
                    <figcaption class="ld-blend-chip">Small plots, precisely recorded</figcaption>
                </figure>
            </div>
        </section>

        <!-- CAPABILITIES -->
        <section class="ld-section" id="solutions">
            <div class="ld-wrap">
                <div class="ld-head">
                    <span class="ld-kicker">AGRICULTURAL SOLUTIONS</span>
                    <h2>Tools on VAYUMA TRIX</h2>
                    <p>Start with the tools ready for you today.</p>
                </div>
                <div class="ld-cap-grid">
                    <div class="ld-cap">
                        <span class="ld-cap-photo" aria-hidden="true"><img src="assets/images/agro/crop-potato.webp" alt="Freshly harvested potatoes in dark soil" width="160" height="160" loading="lazy" decoding="async"></span>
                        <h3>Farm management</h3>
                        <p>Log your farms, land size, location, and crops or livestock in one place.</p>
                        <a href="claim_account.php">Claim your account <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
                    </div>
                    <div class="ld-cap">
                        <span class="ld-cap-photo" aria-hidden="true"><img src="assets/images/agro/crop-tea.webp" alt="Green tea leaves in soft light" width="160" height="160" loading="lazy" decoding="async"></span>
                        <h3>Agricultural information</h3>
                        <p>Check climate guidance, soil records, and a farming score based on your setup.</p>
                        <a href="feature.php?feature=climate">Climate guidance <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
                        <a class="ld-cap-link" href="feature.php?feature=soil">Soil records</a>
                        <a class="ld-cap-link" href="feature.php?feature=ai">AI advisory</a>
                    </div>
                    <div class="ld-cap">
                        <span class="ld-cap-photo" aria-hidden="true"><img src="assets/images/agro/crop-tomato.webp" alt="Ripe tomatoes on the vine" width="160" height="160" loading="lazy" decoding="async"></span>
                        <h3>Market connections</h3>
                        <p>List produce, browse categories, and handle orders between growers and buyers.</p>
                        <a href="category.php">Browse market <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
                    </div>
                    <div class="ld-cap">
                        <span class="ld-cap-photo" aria-hidden="true"><img src="assets/images/agro/crop-banana.webp" alt="Green banana bunch on the stem" width="160" height="160" loading="lazy" decoding="async"></span>
                        <h3>Agricultural services</h3>
                        <p>Find or offer transport, storage, machinery, irrigation, and farm inputs.</p>
                        <a href="claim_account.php">Claim your account <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
                    </div>
                    <div class="ld-cap">
                        <span class="ld-cap-photo" aria-hidden="true"><img src="assets/images/agro/crop-maize.webp" alt="Maize cob growing on the stalk" width="160" height="160" loading="lazy" decoding="async"></span>
                        <h3>Farm planning</h3>
                        <p>Plan seasons with a crop calendar and track costs with a budget planner.</p>
                        <a href="budget_planner.php">Budget planner <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
                    </div>
                    <div class="ld-cap">
                        <span class="ld-cap-photo" aria-hidden="true"><img src="assets/images/agro/crop-coffee.webp" alt="Ripe red coffee cherries on the branch" width="160" height="160" loading="lazy" decoding="async"></span>
                        <h3>Digital agricultural support</h3>
                        <p>Ask the VAYUMA TRIX AI assistant farming questions right inside your workspace.</p>
                        <a href="login.php">Ask VAYUMA TRIX AI after sign-in <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
                    </div>
                </div>
            </div>
        </section>

        <!-- STAKEHOLDER ECOSYSTEM -->
        <section class="ld-section ld-section--alt" id="ecosystem">
            <div class="ld-wrap">
                <div class="ld-head">
                    <span class="ld-kicker">STAKEHOLDER ECOSYSTEM</span>
                    <h2>Everyone in the value chain</h2>
                    <p>Four groups connected on one platform, each with its own workspace.</p>
                </div>
                <div class="ld-eco-grid">
                    <div class="ld-eco">
                        <h3>Production &amp; farming organisations</h3>
                        <p>Growers and cooperatives managing crops, livestock, and farm output.</p>
                        <div class="ld-eco-tags"><span>Farmers</span><span>Cooperatives</span></div>
                    </div>
                    <div class="ld-eco">
                        <h3>Market &amp; trade</h3>
                        <p>Buyers, retailers, traders, and consumers buying and selling produce.</p>
                        <div class="ld-eco-tags"><span>Buyers</span><span>Consumers</span><span>Retailers</span><span>Agribusiness &amp; traders</span></div>
                    </div>
                    <div class="ld-eco">
                        <h3>Inputs, logistics &amp; processing</h3>
                        <p>Suppliers of inputs, transport, storage, processing, and field services.</p>
                        <div class="ld-eco-tags"><span>Input suppliers</span><span>Transport providers</span><span>Warehouse providers</span><span>Manufacturers</span><span>Service providers</span></div>
                    </div>
                    <div class="ld-eco">
                        <h3>Expertise, finance &amp; institutions</h3>
                        <p>Extension and vet officers, researchers, financiers, insurers, and partners.</p>
                        <div class="ld-eco-tags"><span>Extension officers</span><span>Veterinary officers</span><span>Researchers</span><span>Financial institutions</span><span>Insurance providers</span><span>Government officers</span><span>NGO partners</span><span>Strategic partners</span></div>
                    </div>
                </div>
            </div>
        </section>

        <!-- HOW IT WORKS -->
        <section class="ld-section" id="how">
            <div class="ld-wrap">
                <div class="ld-head">
                    <span class="ld-kicker">HOW VAYUMA WORKS</span>
                    <h2>Set up in minutes</h2>
                </div>
                <div class="ld-steps">
                    <div class="ld-step"><h3>Claim your account</h3><p>Verify with your National ID and phone number, then register your email and password.</p></div>
                    <div class="ld-step"><h3>Pick your role</h3><p>Start as a farmer in one tap, or choose the role that fits you.</p></div>
                    <div class="ld-step"><h3>Fill in your details</h3><p>Add your farm, business, or services with progress saved automatically.</p></div>
                    <div class="ld-step"><h3>Open your workspace</h3><p>Jump straight into the dashboard made for your role.</p></div>
                    <div class="ld-step"><h3>Start using VAYUMA TRIX</h3><p>Manage records, plan seasons, and connect across the market.</p></div>
                </div>
            </div>
        </section>

        <!-- 2-MINUTE TOUR (first-time visitors) -->
        <section class="ld-section ld-section--alt" id="tour" aria-labelledby="vy-tour-title">
            <div class="ld-wrap">
                <div class="ld-head">
                    <span class="ld-kicker">FIRST TIME HERE?</span>
                    <h2 id="vy-tour-title">Watch the 2-minute tour</h2>
                </div>
                <figure class="vy-tour">
                    <video class="vy-tour__video" controls playsinline preload="metadata" poster="assets/media/welcome/welcome_trailer_poster.jpg" aria-label="VAYUMA TRIX welcome tour, about two minutes">
                        <source src="assets/media/welcome/welcome_trailer.mp4" type="video/mp4">
                        Your browser cannot play this video — the steps are written out just below.
                    </video>
                    <figcaption class="vy-tour__caption">See how to claim your account, activate 61 free days, and use VAYUMA TRIX for farm records, weather, markets and advice.</figcaption>
                </figure>
            </div>
        </section>

        <!-- CTA BAND -->
        <section class="ld-section" style="padding-top:0;">
            <div class="ld-wrap">
                <div class="ld-band">
                    <picture class="ld-band-bg" aria-hidden="true">
                        <source srcset="assets/images/agro/hero-highland-weather.webp" type="image/webp">
                        <img src="assets/images/agro/hero-highland-weather.jpg" alt="" width="1200" height="669" loading="lazy" decoding="async">
                    </picture>
                    <div>
                        <h2>Ready to get started?</h2>
                        <p>Start free in minutes—set up your farm or business once, save your progress, and grow at your pace.</p>
                    </div>
                    <div class="ld-hero-ctas">
                        <a class="ld-btn ld-btn--primary ld-btn--lg" href="register.php">Create Account</a>
                        <a class="ld-btn ld-btn--outline ld-btn--lg" href="login.php">Login</a>
                        <a class="ld-btn ld-btn--outline ld-btn--lg" href="claim_account.php">Claim Account</a>
                    </div>
                </div>
            </div>
        </section>

    </main>

    <!-- FOOTER -->
    <footer class="ld-footer" id="contact">
        <div class="ld-wrap ld-footer-inner">
            <div class="ld-footer-brand">
                <a class="ld-logo" href="#home" style="color:#fff;">
                    <img src="assets/images/brand/shield-source.png" alt="" width="466" height="492" loading="lazy" decoding="async">
                    <span>VAYUMA TRIX<small style="color:#9dc4ab;">AGRITECH INNOVATIONS KENYA</small></span>
                </a>
                <p>Connecting Kenya’s farms, markets, and agricultural services.</p>
            </div>
            <div>
                <h3>Platform</h3>
                <ul>
                    <li><a href="#solutions">Agricultural solutions</a></li>
                    <li><a href="#ecosystem">Stakeholder ecosystem</a></li>
                    <li><a href="#how">How it works</a></li>
                </ul>
            </div>
            <div>
                <h3>Account</h3>
                <ul>
                    <li><a href="claim_account.php">Claim your account</a></li>
                    <li><a href="login.php">Login</a></li>
                    <li><a href="subscription.php">Subscription</a></li>
                    <li><a href="claim_account.php">Claim a staff-onboarded account</a></li>
                </ul>
            </div>
            <div>
                <h3>Help &amp; support</h3>
                <ul>
                    <li><a href="login.php">Sign in, then open Profile &amp; Settings</a></li>
                    <li>In-app Help &amp; feedback in your account menu</li>
                </ul>
            </div>
        </div>
        <div class="ld-wrap ld-footer-bottom">
            <span>© <?= $year ?> VAYUMA TRIX AGRITECH INNOVATIONS KENYA. All rights reserved.</span>
            <span>Privacy &amp; terms are presented during account registration.</span>
        </div>
    </footer>

</div>
<script src="assets/js/vayuma-language.js?v=language-5" defer></script>
<script>
/* 2026-12-13 (user: "Maintain the Constant PWA function"): the installed app
   must never show the web landing. If this screen is opened from the PWA (or
   this origin previously ran as the PWA), route straight back into the
   sliding-tiles workflow — first launch or the choice screen. */
(function () {
  var mm = function (q) { return window.matchMedia && window.matchMedia(q).matches; };
  var standalone = mm('(display-mode: standalone)') || window.navigator.standalone === true
    || mm('(display-mode: window-controls-overlay)') || mm('(display-mode: minimal-ui)');
  try { if (!standalone && localStorage.getItem('vayuma_build') === 'pwa') standalone = true; } catch (e) {}
  if (!standalone) return;
  var onboarded = false;
  try { onboarded = localStorage.getItem('vayuma_pwa_onboarded') === '1'; } catch (e) { onboarded = true; }
  location.replace(onboarded ? 'join.php' : 'pwa_welcome.php');
})();
</script>
</body>
</html>
