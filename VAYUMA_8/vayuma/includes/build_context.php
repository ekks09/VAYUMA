<?php
/**
 * VAYUMA — build classification: web build vs PWA build.
 *
 * The same PHP application ships as two builds, each with its own welcome
 * screen workflow:
 *
 *   'web' — a browser visit.
 *       welcome screen : welcome.php (public landing, install-app entry)
 *       then           : join.php  (claim your account or sign in)
 *
 *   'pwa' — the installed app (standalone display mode).
 *       welcome screen : pwa_welcome.php (sliding-tiles welcome workflow:
 *                        welcome → claim your account → register your sign-in
 *                        → activate 61 free days)
 *       then           : join.php (claim your account or sign in)
 *
 * Display mode is only knowable in the browser, so classification is layered:
 *   1. Server hint — pages that belong to exactly one build (start.php,
 *      pwa_welcome.php) call vayuma_build_force() before any output.
 *   2. Client — assets/js/vayuma-build.js sets
 *      <html data-vayuma-build="web|pwa"> from the real display mode and
 *      remembers it in localStorage, so CSS, install prompts and future
 *      server hints can key off the build.
 *   3. Default — 'web'.
 *
 * The attribute is exposed through vayuma_build_html_attr() so every page can
 * classify its own <html> tag; pages rendered inside one build only should
 * force that build server-side instead of trusting the default.
 */

const VAYUMA_BUILDS = ['web', 'pwa'];

/** Pin the current request to one build (before any output). */
function vayuma_build_force(string $build): void
{
    if (in_array($build, VAYUMA_BUILDS, true)) {
        $GLOBALS['vayuma_build_context'] = $build;
    }
}

/** The current build: 'web' or 'pwa'. */
function vayuma_build_context(): string
{
    $forced = $GLOBALS['vayuma_build_context'] ?? null;
    if (in_array($forced, VAYUMA_BUILDS, true)) return $forced;
    return 'web';
}

function vayuma_build_is_pwa(): bool
{
    return vayuma_build_context() === 'pwa';
}

/** Attribute for the page's <html> tag: data-vayuma-build="web|pwa". */
function vayuma_build_html_attr(): string
{
    return 'data-vayuma-build="' . vayuma_build_context() . '"';
}

/** The welcome screen of a build (first screen of its welcome workflow). */
function vayuma_build_welcome_route(string $build): string
{
    return $build === 'pwa' ? 'pwa_welcome.php' : 'welcome.php';
}

/** Where a signed-out visitor continues after the welcome screen. */
function vayuma_build_start_route(string $build): string
{
    return 'join.php';
}
