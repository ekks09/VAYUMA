<?php
require_once __DIR__ . '/svg_glyphs.php';
/**
 * VAYUMA — shared journey stepper + install chip for the claim -> dashboard flow.
 *
 * Additive: rendered above each page's own content; never replaces anything.
 * Uses the Phase-1 .vy-stepper component (assets/css/components-steps.css,
 * loaded globally via includes/pwa.php) plus assets/css/flow.css polish.
 * The install chip carries data-pwa-install, so frontend/js/pwa.js wires it to
 * the native install prompt where available and to the browser-menu guidance
 * dialog everywhere else — the journey works the same on web and installed.
 */

function vayuma_flow_steps(string $current): string
{
    $sw = function_exists('vayuma_lang_is_sw') ? vayuma_lang_is_sw() : false;
    $h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $order = ['claim', 'register', 'verify', 'dashboard'];
    $steps = [
        // key => [href, label EN, label SW, helper EN, helper SW]
        'claim' => ['claim_account.php', '1 · Verify account', '1 · Thibitisha akaunti', 'Phone + National ID', 'Simu + kitambulisho cha taifa'],
        'register' => ['register.php', '2 · Create sign-in', '2 · Tengeneza kuingia', 'Email + password', 'Barua pepe + nenosiri'],
        'verify' => ['verify_otp.php', '3 · Confirm email', '3 · Thibitisha barua pepe', '6-digit code', 'Nambari ya tarakimu 6'],
        'dashboard' => [null, '4 · Your dashboard', '4 · Dashibodi yako', 'Ready to farm', 'Tayari kwa ukulima'],
    ];
    $idx = array_search($current, $order, true);
    if ($idx === false) $idx = 0;
    $html = '<nav class="vy-stepper vy-flow-steps" aria-label="' . $h($sw ? 'Maendeleo ya usajili' : 'Sign-up progress') . '">';
    foreach ($order as $i => $key) {
        $s = $steps[$key];
        $state = $i < $idx ? 'vy-step--done' : ($i === $idx ? 'vy-step--active' : 'vy-step--todo');
        $label = $h($sw ? $s[2] : $s[1]);
        $helper = $h($sw ? $s[4] : $s[3]);
        $inner = '<span class="vy-step__dot" aria-hidden="true">' . ($i < $idx ? vayuma_svg_glyph('checkmark') : (string)($i + 1)) . '</span>'
            . '<span class="vy-step__text"><span class="vy-step__label">' . $label . '</span>'
            . '<span class="vy-step__helper">' . $helper . '</span></span>';
        if ($i === $idx) {
            $html .= '<span class="vy-step ' . $state . '" aria-current="step">' . $inner . '</span>';
        } elseif ($i < $idx && $s[0] !== null) {
            $html .= '<a class="vy-step ' . $state . ' vy-flow-step-link" href="' . $h($s[0]) . '">' . $inner . '</a>';
        } else {
            $html .= '<span class="vy-step ' . $state . '">' . $inner . '</span>';
        }
    }
    return $html . '</nav>';
}

function vayuma_flow_install_chip(): string
{
    $sw = function_exists('vayuma_lang_is_sw') ? vayuma_lang_is_sw() : false;
    $label = $sw ? 'Sakinisha programu' : 'Install app';
    return '<button class="vy-flow-install" type="button" data-pwa-install aria-label="' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '">'
        . '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12m0 0 4-4m-4 4-4-4"/><path d="M5 18v3h14v-3"/></svg>'
        . '<span>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span></button>';
}
