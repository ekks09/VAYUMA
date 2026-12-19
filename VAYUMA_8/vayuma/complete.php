<?php

session_start();
require_once __DIR__ . '/includes/language.php';

if (!isset($_SESSION["user_id"])) {
    header("Location: login.php");
    exit;
}

$full_name = $_SESSION["full_name"] ?? "User";

$role = $_SESSION["role"] ?? "";

?>

<!DOCTYPE html>
<html lang="en">

<head><?php require __DIR__ . '/includes/pwa.php'; ?>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0, interactive-widget=resizes-content"
    >

    <title>Profile Complete | VAYUMA TRIX</title>

    <link
        rel="stylesheet"
        href="assets/css/style.css"
    >
    <link rel="stylesheet" href="assets/css/flow.css?v=1">

</head>

<body class="complete-body">
<?php vayuma_language_selector(); ?>

    <main class="complete-page">

        <div class="complete-card">
            <?php require __DIR__ . '/includes/workspace_back.php'; ?>
            <?php require_once __DIR__ . '/includes/flow_steps.php'; ?><?= vayuma_flow_install_chip() ?><?= vayuma_flow_steps('dashboard') ?>

            <div class="success-circle" aria-hidden="true">
                <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="display:block;margin:0 auto;"><path d="M20 6 9 17l-5-5"/></svg>
            </div>

            <div class="complete-badge">
                VAYUMA PROFILE READY
            </div>

            <h1>
                You're All Set!
            </h1>

            <p>
                Welcome to VAYUMA,
                <strong>
                    <?php echo htmlspecialchars($full_name); ?>
                </strong>.
            </p>

            <p class="complete-description">

                Your profile has been successfully created.
                VAYUMA will now personalize your experience
                around your role and agricultural needs.

            </p>

            <div class="complete-role">

                Your Role:

                <strong>
                    <?php echo htmlspecialchars(
                        ucwords(str_replace("_", " ", $role))
                    ); ?>
                </strong>

            </div>

            <a
                href="dashboard.php"
                class="complete-button"
            >
                Enter VAYUMA Dashboard <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
            </a>

        </div>

    </main>

<script src="assets/js/vayuma-language.js?v=language-5" defer></script>
</body>

</html>