<?php
/**
 * VAYUMA — Public website landing experience (Experience A).
 * Desktop-first, responsive, honest copy: only implemented capabilities are
 * linked; future capabilities are labelled as coming soon. No invented
 * statistics, testimonials, partners or certifications.
 */
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/role_routes.php';
$platformHomeUrl = vayuma_platform_home_route();
$year = date('Y');
?>
<!DOCTYPE html>
<html lang="<?= vayuma_html_lang() ?>">

<head>
    <?php require __DIR__ . '/includes/pwa.php'; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <meta name="description" content="VAYUMA connects farmers, agricultural businesses and industry partners through one platform for farm management, agricultural services, market access and intelligent farming support.">
    <meta property="og:title" content="VAYUMA — Agriculture works better when everything connects.">
    <meta property="og:description" content="One platform for farm management, agricultural services, market access and intelligent farming support in Kenya.">
    <meta property="og:type" content="website">
    <title>VAYUMA — Agriculture works better when everything connects</title>
    <link rel="stylesheet" href="assets/css/landing.css?v=1">
</head>

<body class="ld-body">
<div class="ld-page">

    <!-- NAVIGATION -->
    <header class="ld-nav">
        <div class="ld-wrap ld-nav-inner">
            <a class="ld-logo" href="<?= htmlspecialchars($platformHomeUrl, ENT_QUOTES, 'UTF-8') ?>">
                <img src="assets/images/brand/shield-source.png" alt="">
                <span>VAYUMA TRIX<small>AGRITECH INNOVATIONS KENYA</small></span>
            </a>
            <nav class="ld-links" aria-label="Primary">
                <a href="#home">Home</a>
                <a href="#about">About VAYUMA</a>
                <a href="#solutions">Agricultural solutions</a>
                <a href="#ecosystem">Stakeholder ecosystem</a>
                <a href="#how">How it works</a>
                <a href="#contact">Contact</a>
            </nav>
            <div class="ld-nav-cta">
                <a class="ld-btn ld-btn--outline ld-btn--sm" href="login.php">Login</a>
                <a class="ld-btn ld-btn--primary ld-btn--sm" href="register.php">Create account</a>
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
                <a href="register.php">Create account</a>
            </nav>
        </details>
    </header>

    <main>

        <!-- HERO -->
        <section class="ld-hero" id="home">
            <div class="ld-wrap ld-hero-inner">
                <div>
                    <span class="ld-kicker">ONE PLATFORM · KENYA'S AGRICULTURE</span>
                    <h1>Agriculture works better when everything connects.</h1>
                    <p>VAYUMA connects farmers, agricultural businesses and industry partners through one platform for farm management, agricultural services, market access and intelligent farming support.</p>
                    <div class="ld-hero-ctas">
                        <a class="ld-btn ld-btn--primary ld-btn--lg" href="join.php">Getting Started</a>
                        <a class="ld-btn ld-btn--outline ld-btn--lg" href="#solutions">Explore VAYUMA</a>
                    </div>
                </div>
                <div class="ld-hero-media">
                    <picture>
                        <source srcset="assets/images/landing/hero-tea-plantation-kenya.webp" type="image/webp">
                        <img src="assets/images/landing/hero-tea-plantation-kenya.jpg" alt="Rolling green Kenyan tea plantation in soft morning light" loading="eager" width="1376" height="768">
                    </picture>
                    <span class="ld-hero-caption">Built for Kenyan farms and agribusiness</span>
                </div>
            </div>
        </section>

        <!-- ABOUT -->
        <section class="ld-section ld-section--alt" id="about">
            <div class="ld-wrap ld-about">
                <div class="ld-about-copy">
                    <span class="ld-kicker">ABOUT VAYUMA</span>
                    <h2>A practical operating platform for agriculture</h2>
                    <p>VAYUMA TRIX AGRITECH INNOVATIONS KENYA brings the people and organisations that make agriculture work onto one platform. Farmers record their farms and what they grow. Buyers find produce. Service providers, institutions and partners support the chain from field to market.</p>
                    <p>Every stakeholder gets a workspace shaped to their role — the same trusted accounts, the same data, one ecosystem.</p>
                </div>
                <ul class="ld-about-points">
                    <li><strong>Multi-stakeholder by design</strong> — from farmers and cooperatives to finance, research and public institutions.</li>
                    <li><strong>Mobile-first PWA</strong> — install VAYUMA on a phone and it works like an app, built for field conditions.</li>
                    <li><strong>Practical tools</strong> — farm records, climate guidance, soil analysis, budgets, crop calendars and market access.</li>
                    <li><strong>Kidogo start, serious foundation</strong> — onboarding takes minutes; records grow with the farmer.</li>
                </ul>
            </div>
        </section>

        <!-- CAPABILITIES -->
        <section class="ld-section" id="solutions">
            <div class="ld-wrap">
                <div class="ld-head">
                    <span class="ld-kicker">AGRICULTURAL SOLUTIONS</span>
                    <h2>What you can do on VAYUMA today</h2>
                    <p>Only features that are live on the platform are linked below. Capabilities still in development are clearly marked.</p>
                </div>
                <div class="ld-cap-grid">
                    <div class="ld-cap">
                        <span class="ld-cap-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22c4-2 8-5.5 8-11V5l-8-3-8 3v6c0 5.5 4 9 8 11Z"/></svg></span>
                        <h3>Farm management</h3>
                        <p>Register one or many farms with size, tenure, location and the crops or livestock on each — the base record for everything else you do.</p>
                        <a href="register.php">Start with farm setup <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
                    </div>
                    <div class="ld-cap">
                        <span class="ld-cap-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="4"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9l2.1 2.1M17 17l2.1 2.1M4.9 19.1 7 17M17 7l2.1-2.1"/></svg></span>
                        <h3>Agricultural information</h3>
                        <p>Climate guidance, soil analysis records and a farming score that turns your farm details into practical recommendations.</p>
                        <a href="climate.php">Climate guidance <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
                    </div>
                    <div class="ld-cap">
                        <span class="ld-cap-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3h2l2.4 12.3a2 2 0 0 0 2 1.7h7.7a2 2 0 0 0 2-1.7L21 8H6"/><circle cx="10" cy="21" r="1"/><circle cx="18" cy="21" r="1"/></svg></span>
                        <h3>Market connections</h3>
                        <p>List produce, browse categories and manage orders between farmers, buyers and consumers on one marketplace.</p>
                        <a href="category.php">Browse the market <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
                    </div>
                    <div class="ld-cap">
                        <span class="ld-cap-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="1" y="6" width="14" height="12" rx="2"/><path d="M15 10h4l3 3v5h-7v-8Z"/><circle cx="6" cy="19" r="2"/><circle cx="18" cy="19" r="2"/></svg></span>
                        <h3>Agricultural services</h3>
                        <p>Transport, storage, machinery, irrigation and input suppliers register on VAYUMA and offer services to the farming community.</p>
                        <a href="register.php">Join as a service provider <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
                    </div>
                    <div class="ld-cap">
                        <span class="ld-cap-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="17" rx="2"/><path d="M3 9h18M8 2v4M16 2v4"/></svg></span>
                        <h3>Farm planning</h3>
                        <p>Plan the season with a crop calendar and keep farm finances under control with the budget planner.</p>
                        <a href="budget_planner.php">Open the budget planner <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
                    </div>
                    <div class="ld-cap ld-cap--soon">
                        <span class="ld-cap-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2Z"/></svg></span>
                        <h3>Digital agricultural support</h3>
                        <p>The VAYUMA TRIX AI assistant is available inside your workspace for farming questions, and deeper agronomic modules are on the way.</p>
                        <span class="ld-soon">Available in your workspace after sign-in</span>
                    </div>
                </div>
            </div>
        </section>

        <!-- STAKEHOLDER ECOSYSTEM -->
        <section class="ld-section ld-section--alt" id="ecosystem">
            <div class="ld-wrap">
                <div class="ld-head">
                    <span class="ld-kicker">STAKEHOLDER ECOSYSTEM</span>
                    <h2>One network for everyone in the chain</h2>
                    <p>VAYUMA groups the agricultural ecosystem into four connected communities. Each gets its own workspace, tools and access.</p>
                </div>
                <div class="ld-eco-grid">
                    <div class="ld-eco">
                        <h3>Production &amp; farming organisations</h3>
                        <p>Those who grow, manage and market agricultural production.</p>
                        <div class="ld-eco-tags"><span>Farmers</span><span>Cooperatives</span></div>
                    </div>
                    <div class="ld-eco">
                        <h3>Market &amp; trade</h3>
                        <p>Those who buy, sell, retail and trade produce across markets.</p>
                        <div class="ld-eco-tags"><span>Buyers</span><span>Consumers</span><span>Retailers</span><span>Agribusiness &amp; traders</span></div>
                    </div>
                    <div class="ld-eco">
                        <h3>Inputs, logistics &amp; processing</h3>
                        <p>Those who supply inputs and move, store and transform goods.</p>
                        <div class="ld-eco-tags"><span>Input suppliers</span><span>Transport providers</span><span>Warehouse providers</span><span>Manufacturers</span><span>Service providers</span></div>
                    </div>
                    <div class="ld-eco">
                        <h3>Expertise, finance &amp; institutions</h3>
                        <p>Specialists and institutions supporting the sector.</p>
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
                    <h2>From sign-up to workspace in minutes</h2>
                </div>
                <div class="ld-steps">
                    <div class="ld-step"><h3>Create an account</h3><p>Register with your name and phone number — no documents needed.</p></div>
                    <div class="ld-step"><h3>Select your category</h3><p>Farmers start with one tap; every other role is one screen away.</p></div>
                    <div class="ld-step"><h3>Complete your profile</h3><p>Farmers set up farms and crops step by step; progress saves automatically.</p></div>
                    <div class="ld-step"><h3>Access your workspace</h3><p>Your dashboard opens with the tools for your role.</p></div>
                    <div class="ld-step"><h3>Use your services</h3><p>Guidance, planning, records and market access for your account.</p></div>
                </div>
            </div>
        </section>

        <!-- CTA BAND -->
        <section class="ld-section" style="padding-top:0;">
            <div class="ld-wrap">
                <div class="ld-band">
                    <div>
                        <h2>Ready to connect your agriculture?</h2>
                        <p>Create a free account and set up your farm or business in a few minutes.</p>
                    </div>
                    <div class="ld-hero-ctas">
                        <a class="ld-btn ld-btn--primary ld-btn--lg" href="join.php">Getting Started</a>
                        <a class="ld-btn ld-btn--outline ld-btn--lg" href="login.php">Log In</a>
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
                    <img src="assets/images/brand/shield-source.png" alt="" loading="lazy" decoding="async">
                    <span>VAYUMA TRIX<small style="color:#9dc4ab;">AGRITECH INNOVATIONS KENYA</small></span>
                </a>
                <p>An agricultural operating platform connecting Kenya's farming, market and institutional ecosystem.</p>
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
                    <li><a href="register.php">Create account</a></li>
                    <li><a href="login.php">Login</a></li>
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
<script src="assets/js/vayuma-language.js" defer></script>
</body>
</html>
