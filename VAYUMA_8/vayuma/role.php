<?php

session_start();
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/role_routes.php';
require_once __DIR__ . '/includes/roles.php';
$platformHomeUrl = vayuma_platform_home_route();
$roleAccountName = (string)($_SESSION['full_name'] ?? 'VAYUMA member');
$roleAccountEmail = (string)($_SESSION['email'] ?? $_SESSION['phone'] ?? '');

/* Make sure the user has completed registration. */
if (!isset($_SESSION["user_id"]) || ($_SESSION['logged_in'] ?? false) !== true) {
    header("Location: login.php");
    exit;
}

require_once __DIR__ . '/config/db.php';
$role_error = $_SESSION["role_error"] ?? "";
unset($_SESSION["role_error"]);
$role_notice = (string)($_SESSION["role_notice"] ?? "");
unset($_SESSION["role_notice"]);
$currentRole = (string)($_SESSION["role"] ?? "");
$hasCurrentRole = $currentRole !== '' && vayuma_role_route($currentRole, 'dashboard') !== null;

/* Farmer is the primary, one-click path. Every other role stays selectable. */
$other_roles = [
    "Agriculture & Market" => [
        ["cooperative", "va-icon-cooperative", "Cooperative", "Manage members, collective produce and market opportunities."],
        ["buyer", "va-icon-marketplace", "Buyer", "Discover produce and connect with farmers."],
        ["consumer", "va-icon-fruits", "Consumer", "Find trusted agricultural products."],
        ["retailer", "va-icon-tag", "Retailer", "Purchase agricultural products for resale."],
        ["agribusiness", "va-icon-maize", "Agribusiness / Trader", "Aggregate, trade and distribute products."],
        ["input_supplier", "va-icon-agricultural-services", "Input Supplier", "Supply seeds, fertilizer and equipment."],
        ["transport_provider", "va-icon-transport", "Transport Provider", "Move produce from farms to markets."],
        ["warehouse_provider", "va-icon-warehouse", "Warehouse Provider", "Safe storage and warehouse services."],
        ["manufacturer", "va-icon-orders", "Manufacturer", "Turn agricultural raw materials into products."],
        ["agricultural_service_provider", "va-icon-agricultural-services", "Agricultural Service Provider", "Machinery, irrigation and farm services."],
    ],
    "Professional & Institutional" => [
        ["researcher", "va-icon-school", "Researcher", "Share agricultural research and innovation."],
        ["extension_officer", "va-icon-education", "Agricultural Extension Officer", "Professional guidance for farmers."],
        ["veterinary_officer", "va-icon-veterinary", "Veterinary Officer", "Livestock health advice and services."],
        ["financial_institution", "va-icon-bank", "Financial Institution", "Agricultural financing and loans."],
        ["insurance_provider", "va-icon-money", "Insurance Provider", "Crop, livestock and farm insurance."],
        ["government_officer", "va-icon-globe", "Government Officer", "Programmes, regulation and public services."],
        ["ngo_partner", "va-icon-ngo", "NGO / Development Partner", "Development programmes and training."],
        ["strategic_partner", "va-icon-cooperative", "Strategic Partner", "Tailored strategic partnership with VAYUMA."],
    ],
];
?>
<!DOCTYPE html>
<html lang="<?= vayuma_html_lang() ?>">
<head><?php require __DIR__ . '/includes/pwa.php'; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <meta name="description" content="Get started on VAYUMA as a farmer or choose another role.">
    <title>Get Started | VAYUMA TRIX</title>
    <link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
    <link rel="stylesheet" href="frontend/css/components.css">
    <link rel="stylesheet" href="frontend/css/components_addition.css?v=20261130-balance">
    <link rel="stylesheet" href="frontend/css/layout.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .role-topbar {
            position: relative;
            z-index: 20;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            width: min(1250px, calc(100% - 40px));
            min-height: 76px;
            margin: 0 auto;
            padding: 12px 0;
            border-bottom: 1px solid rgba(31, 83, 52, .12);
        }
        .role-brand {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            flex: 0 0 auto;
            color: #087d42;
            text-decoration: none;
            font-weight: 850;
            letter-spacing: .04em;
        }
        .role-brand img { width: 42px; height: 42px; border-radius: 12px; object-fit: cover; }
        .role-brand span { display: grid; gap: 2px; }
        .role-brand small { color: #718078; font-size: 10px; font-weight: 650; letter-spacing: .1em; }
        .role-topbar .va-language-selector { margin: 0 auto; padding: 0; justify-content: center; flex-wrap: nowrap; }
        .role-account { display: flex; align-items: center; gap: 10px; min-width: 0; }
        .role-page { width: min(880px, calc(100% - 40px)); margin: 0 auto; padding: 28px 0 64px; }
        .role-card { display: grid; gap: 20px; }
        .step-badge { display: inline-block; padding: 6px 10px; border-radius: 999px; background: #e5f5e9; color: #087d42; font-size: 12px; font-weight: 800; letter-spacing: .08em; }
        .role-header h1 { margin: 10px 0 8px; color: #173d2a; font-size: clamp(24px, 3.4vw, 32px); }
        .role-header p { margin: 0; color: #69786e; line-height: 1.55; }
        .farmer-hero { border: 0; }
        .farmer-hero-card {
            display: flex;
            align-items: center;
            gap: 18px;
            width: 100%;
            padding: 26px 24px;
            border: 2px solid #087d42;
            border-radius: 18px;
            background: linear-gradient(180deg, #f2fbf5 0%, #ffffff 100%);
            cursor: pointer;
            text-align: left;
            font: inherit;
        }
        .farmer-hero-card:hover { box-shadow: 0 10px 30px rgba(8, 125, 66, .14); }
        .farmer-hero-icon { flex: 0 0 auto; display: grid; place-items: center; width: 62px; height: 62px; border-radius: 16px; background: #e5f5e9; font-size: 30px; }
        .farmer-hero-copy { display: grid; gap: 6px; min-width: 0; }
        .farmer-hero-copy h2 { margin: 0; color: #173d2a; font-size: clamp(20px, 2.6vw, 26px); }
        .farmer-hero-copy p { margin: 0; color: #55685c; line-height: 1.55; font-size: 14px; }
        .farmer-hero-cta {
            flex: 0 0 auto;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            margin-left: auto;
            padding: 13px 20px;
            border: none;
            border-radius: 12px;
            background: #087d42;
            color: #fff;
            font-weight: 800;
            font-size: 15px;
            cursor: pointer;
        }
        .farmer-hero-cta:hover { background: #066a37; }
        .farmer-hero-note { margin: 10px 2px 0; color: #69786e; font-size: 13px; }
        .farmer-hero-note a { color: #087d42; font-weight: 700; }
        .other-roles { border: 1px solid #e1ebe3; border-radius: 16px; background: #fbfefc; padding: 0; overflow: hidden; }
        .other-roles summary {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 16px 20px;
            cursor: pointer;
            font-weight: 800;
            color: #173d2a;
            list-style: none;
        }
        .other-roles summary::-webkit-details-marker { display: none; }
        .other-roles summary .chev { transition: transform .15s ease; color: #087d42; }
        .other-roles[open] summary .chev { transform: rotate(90deg); }
        .other-roles summary small { color: #69786e; font-weight: 600; }
        .other-roles-body { padding: 4px 20px 20px; }
        .other-group-title { margin: 14px 0 8px; color: #173d2a; font-size: 14px; font-weight: 800; }
        .other-roles-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 10px; }
        .other-role { display: flex; align-items: flex-start; gap: 10px; padding: 12px; border: 1px solid #e1ebe3; border-radius: 12px; background: #fff; cursor: pointer; }
        .other-role:hover { border-color: #087d42; }
        .other-role input { margin: 3px 0 0; accent-color: #087d42; }
        .other-role .or-copy { display: grid; gap: 2px; min-width: 0; }
        .other-role .or-copy strong { color: #203d2d; font-size: 14px; }
        .other-role .or-copy span { color: #69786e; font-size: 12px; line-height: 1.45; }
        .role-error { display: none; margin: 4px 0 0; padding: 12px 14px; border-radius: 10px; background: #fde7e7; color: #a32121; font-weight: 700; }
        .role-save-row { margin-top: 14px; display: flex; align-items: center; gap: 14px; flex-wrap: wrap; }
        .role-save-btn { padding: 12px 18px; border: none; border-radius: 12px; background: #087d42; color: #fff; font-weight: 800; cursor: pointer; }
        .role-save-btn:hover { background: #066a37; }
        .role-staff-link { margin-top: 18px; color: #69786e; font-size: 13px; }
        .role-staff-link a { color: #087d42; font-weight: 700; }
        .current-role-banner { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; padding: 12px 16px; border-radius: 12px; background: #f1faf3; border: 1px solid #d5e9db; color: #17663a; font-size: 14px; }
        .current-role-banner strong { color: #173d2a; }
        .current-role-banner a { color: #087d42; font-weight: 700; }
        @media (max-width: 640px) {
            .role-topbar { width: calc(100% - 24px); min-height: auto; flex-wrap: wrap; gap: 8px 12px; padding: 10px 0; }
            .role-topbar .va-language-selector { order: 3; width: 100%; margin: 0; justify-content: flex-start; flex-wrap: wrap; }
            .role-account { margin-left: auto; }
            .role-page { width: calc(100% - 24px); padding-top: 18px; }
            .farmer-hero-card { flex-wrap: wrap; }
            .farmer-hero-cta { margin-left: 0; width: 100%; justify-content: center; }
        }
    </style>
</head>
<body class="role-body">
    <header class="role-topbar">
        <a class="role-brand" href="<?= htmlspecialchars($platformHomeUrl, ENT_QUOTES, 'UTF-8') ?>" aria-label="VAYUMA TRIX home">
            <img src="assets/images/brand/shield-source.png" alt="">
            <span>VAYUMA TRIX<small>AGRITECH INNOVATIONS KENYA</small></span>
        </a>
        <div class="role-topbar-locale"><?php vayuma_language_selector(); ?></div>
        <div class="role-account" aria-label="Your account">
            <?php require __DIR__ . '/includes/header_user_menu.php'; ?>
        </div>
    </header>
    <main class="role-page">
        <section class="role-card">
            <?php $workspaceBackMenu = false; require __DIR__ . '/includes/workspace_back.php'; ?>
            <div class="role-header">
                <span class="step-badge">GET STARTED</span>
                <h1>Welcome, <?= htmlspecialchars($roleAccountName, ENT_QUOTES, 'UTF-8') ?> — how will you use VAYUMA?</h1>
                <p>Most people join as farmers. Start there in one tap — or open “Choose another role” below.</p>
            </div>

            <?php if ($role_notice !== ""): ?><p role="status" style="margin:0;color:#087d42;font-weight:700;"><?= htmlspecialchars($role_notice, ENT_QUOTES, "UTF-8") ?></p><?php endif; ?>
            <?php if ($hasCurrentRole): ?>
                <div class="current-role-banner">
                    Current category: <strong><?= htmlspecialchars(ucwords(str_replace("_", " ", $currentRole)), ENT_QUOTES, "UTF-8") ?></strong>
                    <span>·</span>
                    <a href="<?= htmlspecialchars(vayuma_role_route($currentRole, 'dashboard'), ENT_QUOTES, "UTF-8") ?>">Go to dashboard</a>
                    <span>·</span>
                    <a href="subscription.php">Subscription</a>
                </div>
            <?php endif; ?>
            <?php if ($role_error !== ""): ?><div class="role-error" role="alert" aria-live="assertive" style="display:block;"><?= htmlspecialchars($role_error, ENT_QUOTES, "UTF-8") ?></div><?php endif; ?>

            <!-- PRIMARY: FARMER -->
            <section class="farmer-hero" aria-label="Get started as a farmer">
                <form action="auth/save_role.php" method="POST" id="farmerForm">
                    <?= vayuma_csrf_field() ?>
                    <input type="hidden" name="role" value="farmer">
                    <button type="submit" class="farmer-hero-card">
                        <span class="farmer-hero-icon" aria-hidden="true"><svg class="va-icon" width="26" height="26"><use href="frontend/images/icons.svg?v=20261218#va-icon-crops"/></svg></span>
                        <span class="farmer-hero-copy">
                            <h2><?= $hasCurrentRole && $currentRole !== 'farmer' ? 'Switch to a farmer account' : htmlspecialchars(t('role_farmer_question'), ENT_QUOTES, 'UTF-8') ?></h2>
                            <p>Plan, grow, monitor and sell your produce. Set-up takes about a minute: your name, National ID number, phone number, county, farm size and what you grow. No documents or uploads needed.</p>
                        </span>
                        <span class="farmer-hero-cta"><?= $hasCurrentRole && $currentRole !== 'farmer' ? 'Switch to farmer' : 'Continue as a farmer' ?> <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span>
                    </button>
                </form>
                <p class="farmer-hero-note">M-Pesa payouts and SMS alerts use the phone number on your account. Authorized staff can onboard farmers on behalf of others via <a href="onboarding.php">staff onboarding</a>.</p>
            </section>

            <!-- SECONDARY: OTHER ROLES -->
            <details class="other-roles" open>
                <summary>
                    <span>Choose another role <small style="font-weight:600;">— buyers, cooperatives, institutions & more</small></span>
                    <span class="chev" aria-hidden="true">›</span>
                </summary>
                <div class="other-roles-body">
                    <form action="auth/save_role.php" method="POST" id="roleForm" novalidate>
                        <?= vayuma_csrf_field() ?>
                        <?php foreach ($other_roles as $group_name => $roles): ?>
                            <h3 class="other-group-title"><?= htmlspecialchars($group_name, ENT_QUOTES, "UTF-8") ?></h3>
                            <div class="other-roles-grid">
                                <?php foreach ($roles as [$value, $icon, $name, $description]): $name = vayuma_role_label($value, vayuma_html_lang()); ?>
                                    <label class="other-role">
                                        <input type="radio" name="role" value="<?= htmlspecialchars($value, ENT_QUOTES, "UTF-8") ?>" <?= $value === $currentRole ? 'checked' : '' ?>>
                                        <span class="or-copy">
                                            <strong><svg class="va-icon" width="15" height="15" aria-hidden="true" style="margin-right:5px;"><use href="frontend/images/icons.svg#<?= htmlspecialchars($icon, ENT_QUOTES, "UTF-8") ?>"/></svg><?= htmlspecialchars($name, ENT_QUOTES, "UTF-8") ?></strong>
                                            <span><?= htmlspecialchars($description, ENT_QUOTES, "UTF-8") ?></span>
                                        </span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        <?php endforeach; ?>
                        <div class="role-save-row">
                            <button type="submit" class="role-save-btn">Save category and continue <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
                            <span style="color:#69786e;font-size:13px;">A different category cannot be selected while a paid subscription is active.</span>
                        </div>
                    </form>
                </div>
            </details>

            <p class="role-staff-link">VAYUMA staff? <a href="onboarding.php">Open the farmer onboarding workspace</a> (passphrase required).</p>
        </section>
    </main>

    <script>
    const roleForm = document.getElementById("roleForm");
    if (roleForm) {
        roleForm.addEventListener("submit", function (event) {
            const selectedRole = document.querySelector('input[name="role"]:checked');
            if (!selectedRole) {
                event.preventDefault();
                alert("Please select a role before continuing.");
            }
        });
    }
    </script>
<script src="assets/js/vayuma-language.js?v=language-5" defer></script>
</body>
</html>
