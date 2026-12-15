<?php
/** VAYUMA — local deployment config (copy to config/env.php and fill in).
 *
 * Values here (or in a .env file in the vayuma/ folder) are used when the
 * same variable is NOT set in the server environment. Password recovery and
 * OTP email need the BREVO_* values; VAYUMA_PUBLIC_URL is the https origin
 * used to build links inside recovery emails.
 */
return [
    'BREVO_API_KEY' => '',
    'BREVO_SENDER_EMAIL' => '',       // verified sender for inline OTP and notices
    'BREVO_SENDER_NAME' => 'VAYUMA TRIX',
    'BREVO_RESET_TEMPLATE_ID' => '',  // optional Brevo template id
    'BREVO_OTP_TEMPLATE_ID' => '',    // optional Brevo OTP template id
    'VAYUMA_PUBLIC_URL' => '',        // e.g. https://your-domain.example (https, no path)
];
