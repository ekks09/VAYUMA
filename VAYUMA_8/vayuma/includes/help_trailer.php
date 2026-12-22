<?php
declare(strict_types=1);

/**
 * VAYUMA — floating help launcher carrying the new-user welcome trailer.
 *
 * Renders (a) a transparent, glass question-mark button and (b) a modal panel
 * holding the trailer plus quick-start links. Include it once from
 * includes/pwa.php so every screen offers help, and it degrades honestly:
 * with no video present the button still opens a useful quick-start panel, and
 * with JavaScript disabled the layer never obstructs the page.
 *
 * Video resolution order (see VAYUMA_8/docs/VIDEO_TRAILER_HOWTO.md):
 *   1. VAYUMA_TRAILER_URL  — an external URL (Cloudflare R2, Backblaze, an
 *      unlisted YouTube/Vimeo link, anything HTTPS). Nothing else changes.
 *   2. assets/video/vayuma-welcome-trailer.mp4 in this repository, plus an
 *      optional same-named `-poster.jpg`.
 *   3. Neither → the panel opens without a video block (never a broken player).
 *
 * The button is parked bottom-LEFT and mirrors the geometry the AI assistant
 * launcher already uses (same tile size, same `--dock-float-bottom` clearance,
 * same modal-stacking rules) because bottom-right belongs to that launcher and
 * the bottom centre belongs to the toast stack and the mobile dock.
 */

require_once __DIR__ . '/app_version.php';

/**
 * Where the trailer lives right now.
 *
 * @return array{kind:string, src:string, poster:string, title:string}
 *         kind: 'file' | 'embed' | 'none'
 */
function vayuma_help_trailer(): array
{
    $none = ['kind' => 'none', 'src' => '', 'poster' => '', 'title' => ''];
    $external = trim((string)(getenv('VAYUMA_TRAILER_URL') ?: ''));
    if ($external !== '' && preg_match('#^https://#i', $external)) {
        // A YouTube/Vimeo page URL becomes an embeddable player; a direct media
        // URL (R2, Buck, a CDN mp4) is played natively.
        if (preg_match('#^(?:https://)?(?:www\.)?(?:youtube(?:-nocookie)?\.com|youtu\.be)/#i', $external)) {
            parse_str((string)(parse_url($external, PHP_URL_QUERY) ?: ''), $query);
            $id = '';
            if (preg_match('#/(?:shorts|embed|v)/([A-Za-z0-9_-]{6,20})#', $external, $m)) {
                $id = $m[1];
            } elseif (is_string($query['v'] ?? null) && preg_match('/^[A-Za-z0-9_-]{6,20}$/', $query['v'])) {
                $id = $query['v'];
            }
            $title = 'VAYUMA welcome film on YouTube';
            return $id === '' ? $none
                : ['kind' => 'embed', 'src' => 'https://www.youtube-nocookie.com/embed/' . rawurlencode($id) . '?rel=0&modestbranding=1', 'poster' => '', 'title' => $title];
        }
        if (preg_match('#^(https://player\.vimeo\.com/video/\d+)#i', $external, $m)) {
            return ['kind' => 'embed', 'src' => $m[1] . '?dnt=1', 'poster' => '', 'title' => 'VAYUMA welcome film on Vimeo'];
        }
        // A vimeo.com/<id> watch page is not a media file: it has to become the
        // player URL or the <video> element would be pointed at an HTML page.
        if (preg_match('#^(?:https://)?(?:www\.)?vimeo\.com/(\d{6,12})/?$#i', $external, $m)) {
            return ['kind' => 'embed', 'src' => 'https://player.vimeo.com/video/' . $m[1] . '?dnt=1', 'poster' => '', 'title' => 'VAYUMA welcome film on Vimeo'];
        }
        return ['kind' => 'file', 'src' => $external, 'poster' => '', 'title' => ''];
    }

    $root = vayuma_app_root();
    $candidates = ['assets/video/vayuma-welcome-trailer.mp4', 'assets/video/vayuma-welcome-trailer.webm'];
    foreach ($candidates as $relative) {
        if (is_file($root . '/' . $relative) && filesize($root . '/' . $relative) > 0) {
            $posterRelative = preg_replace('/\.(?:mp4|webm)$/', '-poster.jpg', $relative);
            $poster = is_file($root . '/' . $posterRelative) ? vayuma_asset_url($posterRelative) : '';
            return [
                'kind' => 'file',
                'src' => vayuma_asset_url($relative),
                'poster' => $poster,
                'title' => '',
            ];
        }
    }
    return $none;
}

/** Escape helper so this include works whether or not a page defined one. */
function vayuma_help_esc(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

/**
 * The launcher + panel markup.
 *
 * @param string $base Page-relative prefix used by the host page ('' at app root)
 */
function vayuma_help_launcher(string $base = ''): string
{
    $sw = function_exists('vayuma_lang_is_sw') && vayuma_lang_is_sw();
    $trailer = vayuma_help_trailer();
    $e = static fn(string $v): string => vayuma_help_esc($v);
    $t = static fn(string $en, string $swText): string => $sw ? $swText : $en;

    $links = [
        ['community.php', $t('Explore Community circles', 'Fungua duaradi za Jamii'), $t('Ask growers and agronomists, follow your crops', 'Uliza wanzizi na wataalamu, fuata ime zako')],
        ['farmer_dashboard.php', $t('Open my dashboard', 'Fungua dashibodi yangu'), $t('Weather, tasks, prices and your Farming Score', 'Hali ya anga, kazi, bei na Alama yako ya kilimo')],
        ['market.php', $t('Sell in the Marketplace', 'Uza kwenye Soko'), $t('List produce and answer buy requests', 'Weka mazao na jibu maombi ya kununua')],
        ['weather.php', $t('Weather & farm calendar', 'Hali ya anga na kalenda'), $t('Rain outlook and day-by-day field tasks', 'Mvua inayotarajiwa na kazi za shamba')],
    ];

    $videoBlock = '';
    if ($trailer['kind'] === 'file') {
        $posterAttr = $trailer['poster'] !== '' ? ' poster="' . $e($trailer['poster']) . '"' : '';
        $videoBlock =
            '<div class="vy-help__media">' .
                '<video id="vy-help-video" controls playsinline preload="metadata"' . $posterAttr .
                    ' class="vy-help__video" aria-label="' . $e($t('VAYUMA welcome film', 'Filamu ya karibu ya VAYUMA')) . '">' .
                    '<source src="' . $e($trailer['src']) . '" type="' . (str_ends_with($trailer['src'], '.webm') ? 'video/webm' : 'video/mp4') . '">' .
                '</video>' .
            '</div>' .
            '<p class="vy-help__hint">' . $e($t('About a minute. It shows sign-up, farm setup, circles and the marketplace.', 'Takriban dakika moja. Inaonyesha usajili, kuweka shamba, duaradi na soko.')) . '</p>';
    } elseif ($trailer['kind'] === 'embed') {
        $videoBlock =
            '<div class="vy-help__media">' .
                '<iframe class="vy-help__video" src="' . $e($trailer['src']) . '" title="' . $e($trailer['title'] ?: $t('VAYUMA welcome film', 'Filamu ya karibu ya VAYUMA')) . '"' .
                    ' loading="lazy" allow="accelerometer; encrypted-media; picture-in-picture; fullscreen"' .
                    ' referrerpolicy="strict-origin-when-cross-origin"></iframe>' .
            '</div>';
    }

    $firstRun = '0';
    if (isset($_SESSION['vayuma_first_run']) && $_SESSION['vayuma_first_run'] === true) {
        $firstRun = '1';
    }

    $out = '<div class="vy-help" data-vy-help data-first-run="' . $firstRun . '" data-video="' . ($trailer['kind'] !== 'none' ? '1' : '0') . '">' .
        '<button type="button" class="vy-help-fab" data-vy-help-open aria-haspopup="dialog"' .
            ' aria-label="' . $e($t('Help — watch the VAYUMA welcome film', 'Msaada — tazama filamu ya karibu ya VAYUMA')) . '">' .
            '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">' .
                '<circle cx="12" cy="12" r="9.25"/>' .
                '<path d="M9.6 9.4a2.45 2.45 0 1 1 3.2 2.3c-.65.24-1.05.83-1.05 1.55v.5"/>' .
                '<path d="M11.75 17.2h.01"/>' .
            '</svg>' .
            '<span class="vy-help-fab__dot" aria-hidden="true"></span>' .
            '<span class="vy-fab-tip vy-help-fab__tip">' . $e($t('Help & welcome film', 'Msaada & filamu ya karibu')) . '</span>' .
        '</button>' .
        '<div class="vy-help-backdrop" data-vy-help-close hidden></div>' .
        '<div class="vy-help-panel" role="dialog" aria-modal="true" hidden id="vy-help-panel"' .
            ' aria-labelledby="vy-help-title">' .
            '<header class="vy-help__head">' .
                '<div><p class="vy-help__eyebrow">' . $e($t('NEW TO VAYUMA', 'MPYA KWA VAYUMA')) . '</p>' .
                '<h2 id="vy-help-title">' . $e($t('How VAYUMA works', 'Jinsi VAYUMA inavyofanya kazi')) . '</h2></div>' .
                '<button type="button" class="vy-help__close" data-vy-help-close' .
                    ' aria-label="' . $e($t('Close help', 'Funga msaada')) . '">&times;</button>' .
            '</header>' .
            $videoBlock .
            '<p class="vy-help__missing"' . ($trailer['kind'] !== 'none' ? ' hidden' : '') . '>' .
                $e($t('The welcome film is not on this host yet. Until it lands, start here:', 'Filamu ya karibu bado haijowekwa hapa. Kwa sasa, anza hapa:')) .
            '</p>' .
            '<ul class="vy-help__links">' .
                array_reduce($links, static function (string $carry, array $link) use ($e, $base): string {
                    return $carry . '<li><a href="' . $e($base . $link[0]) . '"><strong>' . $e($link[1]) . '</strong><small>' . $e($link[2]) . '</small><span aria-hidden="true">→</span></a></li>';
                }, '') .
            '</ul>' .
            '<footer class="vy-help__foot">' .
                '<span>' . $e($t('You can reopen this from the ? button on any screen.', 'Unaweza kufungua tena kwa kitufe cha ? kwenye kila ukurasa.')) . '</span>' .
                '<button type="button" class="vy-help__ghost" data-vy-help-video-off>' . $e($t('Hide help button', 'Ficha kitufe cha msaada')) . '</button>' .
            '</footer>' .
        '</div>' .
    '</div>';

    return $out;
}

/**
 * Emit the launcher on a page whose <body> is already open.
 */
function vayuma_help_launcher_render(string $base = ''): void
{
    echo vayuma_help_assets($base) . vayuma_help_launcher($base) . "\n";
}

/**
 * Emit the shared <head> include.
 *
 * includes/pwa.php is a HEAD partial, and a <div> there would force the parser to
 * close <head> early (which would move the remaining styles and scripts into the
 * body). A <template> is valid in head and inert: the markup stays unparsed until
 * assets/js/help-trailer.js clones it into <body>. No JavaScript means no launcher,
 * so a broken bundle can never leave a fixed layer covering the app.
 */
function vayuma_help_head(string $base = ''): void
{
    echo vayuma_help_assets($base) . '<template id="vy-help-tpl">' . vayuma_help_launcher($base) . '</template>' . "\n";
}

function vayuma_help_assets(string $base = ''): string
{
    $prefix = $base === '' ? '' : rtrim($base, '/');
    return '<link rel="stylesheet" href="' . vayuma_asset($prefix . 'assets/css/help-trailer.css') . '">' . "\n"
        . '<script src="' . vayuma_asset($prefix . 'assets/js/help-trailer.js') . '" defer></script>';
}
