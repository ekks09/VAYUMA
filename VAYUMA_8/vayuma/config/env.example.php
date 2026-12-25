<?php
/** VAYUMA — local deployment config (copy to config/env.php and fill in).
 *
 * Values here (or in a .env file in the vayuma/ folder) are used when the
 * same variable is NOT set in the server environment. On Render, prefer the
 * dashboard environment (see render.yaml, which declares these keys as
 * sync:false slots). Never commit a filled-in copy.
 *
 * Required groups:
 *  - Brevo: OTP codes + password-reset links (sender must be verified).
 *  - Paystack: mode-matched keys; production requires live keys + the
 *    PAYMENTS_ENABLED=1 opt-in (see PAYSTACK_PRODUCTION_READINESS.md).
 *  - Staff/claim: long passphrases + a stable base64 32-byte farmer-ID key.
 *    Without VAYUMA_FARMER_ID_KEY, National IDs are not stored and account
 *    claiming stays unavailable (health.php?check=onboarding reports it).
 *  - Community ingest token: must match the GitHub Actions secret.
 */
return [
    // --- Email (Brevo) ---
    'BREVO_API_KEY' => '',
    'BREVO_SENDER_EMAIL' => '',       // verified sender for inline OTP and notices
    'BREVO_SENDER_NAME' => 'VAYUMA TRIX',
    'BREVO_RESET_TEMPLATE_ID' => '',  // optional Brevo template id (default 2)
    'BREVO_OTP_TEMPLATE_ID' => '',    // optional Brevo template id
    'VAYUMA_PUBLIC_URL' => '',        // e.g. https://your-domain.example (https, no path)
    'VAYUMA_PASSWORD_RESET_ENABLED' => '', // '1' to enable reset links
    'VAYUMA_OTP_ENABLED' => '',       // '1' to enable email OTP codes

    // --- Paystack ---
    'PAYSTACK_SECRET_KEY' => '',      // sk_test_… or sk_live_… (mode must match PAYSTACK_ENV)
    'PAYSTACK_PUBLIC_KEY' => '',      // optional; mode-checked when set

    // --- Staff access & account claiming ---
    'VAYUMA_STAFF_ONBOARD_KEY' => '', // long passphrase (staff workspace unlock)
    'VAYUMA_STAFF_ADMIN_KEY' => '',   // long passphrase, different from the above
    'VAYUMA_ONBOARDING_PHONES' => '', // optional comma-separated 07… staff allowlist
    'VAYUMA_ADMIN_USER_IDS' => '',    // optional comma-separated site-admin user IDs
    'VAYUMA_FARMER_ID_KEY' => '',     // REQUIRED for claiming: base64_encode(random_bytes(32))

    // --- Community ingestion ---
    'VAYUMA_COMMUNITY_INGEST_TOKEN' => '', // must match the GitHub Actions secret

    // --- AI (optional; features degrade without it) ---
    'NVIDIA_API_KEY' => '',
];
