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

    $glyph = static function (string $path): string {
        return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">' . $path . '</svg>';
    };
    // Single-line stroke glyphs, same visual family as the app icon set.
    $icons = [
        'circles' => '<circle cx="9" cy="8" r="3.2"/><path d="M3.5 19a5.5 5.5 0 0 1 11 0"/><path d="M16.2 6.2a3 3 0 0 1 .3 5.7"/><path d="M18 14.4a5.4 5.4 0 0 1 3 4.6"/>',
        'gauge' => '<rect x="3.5" y="3.5" width="7" height="7" rx="1.6"/><rect x="13.5" y="3.5" width="7" height="4.5" rx="1.6"/><rect x="13.5" y="11" width="7" height="9.5" rx="1.6"/><rect x="3.5" y="13" width="7" height="7.5" rx="1.6"/>',
        'bag' => '<path d="M5.5 8h13l-1.1 11.2a1.6 1.6 0 0 1-1.6 1.4H8.2a1.6 1.6 0 0 1-1.6-1.4Z"/><path d="M9 8V6.4a3 3 0 0 1 6 0V8"/>',
        'weather' => '<circle cx="8.6" cy="8.6" r="3.1"/><path d="M8.6 2.6v1.4M8.6 13.2v1.4M2.6 8.6h1.4M13.2 8.6h1.4M4.4 4.4l1 1M11.8 11.8l1 1M12.8 4.4l-1 1M5.4 11.8l-1 1"/><path d="M12 19.5a3.4 3.4 0 0 1 3.4-3.4 4.4 4.4 0 0 1 8.1 1.6"/>',
        'film' => '<rect x="3" y="4.5" width="18" height="15" rx="2.4"/><path d="M8 4.5v15M16 4.5v15M3 12h18M3 8.2h5M16 8.2h5M3 15.8h5M16 15.8h5"/>',
    ];

    $links = [
        [$icons['circles'], 'community.php', $t('Explore Community circles', 'Fungua duaradi za Jamii'), $t('Ask growers and agronomists about your crop', 'Uliza wanzizi na wataalamu kila mahali')],
        [$icons['gauge'], 'farmer_dashboard.php', $t('Open your dashboard', 'Fungua dashibodi yangu'), $t('Weather, tasks, prices and Farming Score', 'Hali ya anga, kazi, bei na alama yako')],
        [$icons['bag'], 'market.php', $t('Sell in the Marketplace', 'Uza kwenye Soko'), $t('List produce, answer buy requests', 'Weka mazao, jibu maombi ya kununua')],
        [$icons['weather'], 'weather.php', $t('Weather & farm calendar', 'Hali ya anga na kalenda'), $t('Rain outlook and day-by-day field tasks', 'Mvua inayotarajiwa na kazi za shamba')],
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
            '<p class="vy-help__caption">' .
                '<span class="vy-help__chip">' . $e($glyph($icons['film'])) . ' ' . $e($t('About 1 minute', 'Takriban dakika 1')) . '</span>' .
                '<span>' . $e($t('Sign-up, farm setup, circles and selling — in order.', 'Usajili, kuweka shamba, duaradi na mauzo — kwa mpigo.')) . '</span>' .
            '</p>';
    } elseif ($trailer['kind'] === 'embed') {
        $videoBlock =
            '<div class="vy-help__media">' .
                '<iframe class="vy-help__video" src="' . $e($trailer['src']) . '" title="' . $e($trailer['title'] ?: $t('VAYUMA welcome film', 'Filamu ya karibu ya VAYUMA')) . '"' .
                    ' loading="lazy" allow="accelerometer; encrypted-media; picture-in-picture; fullscreen"' .
                    ' referrerpolicy="strict-origin-when-cross-origin"></iframe>' .
            '</div>' .
            '<p class="vy-help__caption"><span class="vy-help__chip">' . $e($t('Welcome film', 'Filamu ya karibu')) . '</span>' .
                '<span>' . $e($t('Played from your video host.', 'Inachezwa kutoka seva yako ya video.')) . '</span></p>';
    } else {
        $videoBlock = '<div class="vy-help__empty">' . $glyph($icons['film']) .
            '<p><strong>' . $e($t('The welcome film is on its way', 'Filamu ya karibu inakuja')) . '</strong>' .
            $e($t('It is not installed on this host yet. Meanwhile these four screens cover almost everything a new member needs.',
                  'Bado haijawekwa kwenye seva hii. Kwa sasa, kurasa hizi nne zinakufunzia karibu kila kitu unachohitaji.')) .
            '</p></div>';
    }

    // Set by the auth/onboarding layer for accounts that have not been through
    // setup yet; the JS side still requires a per-device flag before auto-opening.
    $firstRun = (isset($_SESSION['vayuma_first_run']) && $_SESSION['vayuma_first_run'] === true) ? '1' : '0';

    $out = '<div class="vy-help" data-vy-help data-first-run="' . $firstRun . '" data-video="' . ($trailer['kind'] !== 'none' ? '1' : '0') . '">' .
        '<button type="button" class="vy-help-fab" data-vy-help-open aria-haspopup="dialog"' .
            ' aria-label="' . $e($t('Help — watch the VAYUMA welcome film', 'Msaada — tazama filamu ya karibu ya VAYUMA')) . '">' .
            '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">' .
                '<circle cx="12" cy="12" r="9.25"/>' .
                '<path d="M9.55 9.35a2.5 2.5 0 1 1 3.25 2.35c-.7.26-1.05.85-1.05 1.6v.45"/>' .
                '<path d="M11.75 17.1h.01"/>' .
            '</svg>' .
            '<span class="vy-help-fab__dot" aria-hidden="true"></span>' .
            '<span class="vy-help-fab__tip">' . $e($t('Help & welcome film', 'Msaada & filamu ya karibu')) . '</span>' .
        '</button>' .
        '<div class="vy-help-backdrop" data-vy-help-close hidden></div>' .
        '<div class="vy-help-panel" role="dialog" aria-modal="true" hidden id="vy-help-panel"' .
            ' aria-labelledby="vy-help-title">' .
            '<header class="vy-help__head">' .
                '<div><p class="vy-help__eyebrow">' . $e($t('NEW TO VAYUMA', 'MPYA KWA VAYUMA')) . '</p>' .
                '<h2 id="vy-help-title">' . $e($t('How VAYUMA works', 'Jinsi VAYUMA inavyofanya kazi')) . '</h2>' .
                '<p class="vy-help__sub">' . $e($t('Watch the short film, or jump straight to the part you need.',
                    'Tazama filamu fupi, au nenda moja kwa moja sehemu unayohitaji.')) . '</p></div>' .
                '<button type="button" class="vy-help__close" data-vy-help-close' .
                    ' aria-label="' . $e($t('Close help', 'Funga msaada')) . '">&times;</button>' .
            '</header>' .
            $videoBlock .
            '<p class="vy-help__section-label">' . $e($t('Start here', 'Anza hapa')) . '</p>' .
            '<ul class="vy-help__links">' .
                array_reduce($links, static function (string $carry, array $link) use ($e, $base, $glyph): string {
                    return $carry . '<li><a href="' . $e($base . $link[1]) . '">' .
                        '<span class="vy-help__ico">' . $glyph($link[0]) . '</span>' .
                        '<span class="vy-help__copy"><strong>' . $e($link[2]) . '</strong><small>' . $e($link[3]) . '</small></span>' .
                        '<span class="vy-help__go" aria-hidden="true">→</span></a></li>';
                }, '') .
            '</ul>' .
            '<footer class="vy-help__foot">' .
                '<span>' . $e($t('The ? button is on every screen, any time you need it.', 'Kitufe cha ? kiko kila ukurasa, wakati wowote.')) . '</span>' .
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
