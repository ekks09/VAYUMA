<?php
/**
 * VAYUMA Community — the new Community (Social) Feed-first service.
 *
 * Replaces the old screen (farmer_community.php redirects here). One page,
 * History-API views (feed / circle / post / profile / search / inbox /
 * circles), feed-managing algorithms in api/community/feed.php (For You,
 * Following, Circle best/new/top, Top ranges, recap recycle). Spec:
 * docs/COMMUNITY_SPEC.md. Geometry/classes are the §13.1 .cm-* contract.
 */
session_start();
require_once __DIR__ . '/includes/escape.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/lib/community/core.php';
require_once __DIR__ . '/lib/community/Feed.php';
require_once __DIR__ . '/lib/setup_databases.php';
require_once __DIR__ . '/includes/svg_glyphs.php';

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

header("Content-Security-Policy: default-src 'self'; img-src 'self' data: blob:; script-src 'self'; style-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');

$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$conn->set_charset('utf8mb4');

/* -------------------------------------------------- boot payload (§11.1) */
$profile = vayuma_cm_profile($conn);
$bootProfile = null;
$joined = [];
$muted = [];
if ($profile) {
    $bootProfile = [
        'id' => (int)$profile['id'],
        'handle' => $profile['handle'],
        'display_name' => $profile['display_name'],
        'county' => $profile['county'],
        'lang' => $profile['lang'],
        'data_saver' => (int)$profile['data_saver'] === 1,
        'is_official' => (int)$profile['is_official'] === 1,
        'handle_dismissals' => (int)$profile['handle_dismissals'],
    ];
    $pid = (int)$profile['id'];
    $res = $conn->query('SELECT circle_slug, muted FROM community_circle_members WHERE profile_id = ' . $pid);
    while ($res && ($r = $res->fetch_assoc())) {
        if ((int)$r['muted'] === 1) {
            $muted[] = (string)$r['circle_slug'];
        } else {
            $joined[] = (string)$r['circle_slug'];
        }
    }
}
// Community schema is provisioned once via Admin → Database Setup (the
// curated migration runner), not on every page load. The page reads only.
$res = null;
try {
    $res = $conn->query('SELECT slug, name, description, accent, member_count FROM community_circles ORDER BY sort_order');
} catch (Throwable $circlesError) {
    $res = null;
}
$circles = [];
while ($res && ($r = $res->fetch_assoc())) {
    $circles[] = $r;
}
$feedProfile = $profile ?: ['id' => 0, 'county' => null];
// 2026-12-15 user fix ("the same photos every time I log in"): the boot page
// ran the shuffle with the default screen key, so every login replayed the
// identical deck and order. Each page render now draws its own screen nonce,
// feeds it into the shuffle AND hands it to the client as the scroll session
// nonce (boot.screenNonce) so page 2+ stays on the same deck.
$bootScreen = bin2hex(random_bytes(4));
try {
    $firstPage = vayuma_cf_recent($conn, $feedProfile, null, VAYUMA_CM_PAGE_DEFAULT, null, '', '', 'new', 'all', false, true);
} catch (Throwable $bootFeedError) {
    // 2026-12-13 (user: community "shows no posts"): the page must always
    // render — the client fetches the feed live and offers retry states.
    error_log('VAYUMA community boot feed unavailable.');
    $firstPage = ['posts' => [], 'next_cursor' => null];
}

$boot = [
    'profile' => $bootProfile,
    'circles' => $circles,
    'joined' => $joined,
    'muted' => $muted,
    'csrf' => vayuma_cm_csrf_token(),
    'lang' => (($current_language ?? 'en') === 'sw') ? 'sw' : 'en',
    'screenNonce' => $bootScreen,
    'feed' => $firstPage,
    'feedLoadedAt' => date(DATE_ATOM),
    'view' => (string)($_GET['view'] ?? 'feed'),
];
$boot = vayuma_cm_sanitize_response_data($boot);
if (vayuma_cm_contains_prohibited_reference($boot)) {
    error_log('VAYUMA community boot response zero-link violation detected');
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Community response failed safety check.');
}
?>
<!DOCTYPE html>
<html lang="<?= $h($boot['lang']) ?>">
<head>
<?php // 2026-12-14: community now boots through the shared PWA head (manifest,
      // favicon, install prompt, splash + fatal guard) like every other page —
      // it used to hand-roll a bare head with no manifest, so the installed app
      // and brand shell never matched the rest of VAYUMA. ?>
<?php require __DIR__ . '/includes/pwa.php'; ?>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= $h($boot['lang'] === 'sw' ? 'Jamii' : 'Community') ?> · VAYUMA</title>
<link rel="stylesheet" href="assets/css/vayuma-tokens.css?v=6">
<link rel="stylesheet" href="frontend/css/brand-system.css?v=17">
<link rel="stylesheet" href="assets/css/community.css?v=community-20">
</head>
<body class="community-route vy-community">
<a class="cm-skip" href="#cm-feed">Skip to feed</a>

<div class="cm-topstack" id="cmTopStack">
<header class="cm-header" id="cmHeader">
  <button class="cm-iconbtn cm-back" id="cmBack" aria-label="Back"></button>
  <h1 class="cm-title" id="cmTitle">Community</h1>
  <button class="cm-iconbtn cm-searchbtn" id="cmSearchBtn" aria-label="Search"></button>
  <button class="cm-iconbtn cm-bellbtn" id="cmBellBtn" aria-label="Notifications"><span class="cm-bell-dot" id="cmBellDot" hidden></span></button>
  <button class="cm-postbtn" id="cmPostBtn"><span class="cm-postbtn-plus"></span><span class="cm-postbtn-label">Post</span></button>
</header>

<nav class="cm-strip" id="cmStrip" aria-label="Feeds and circles"></nav>

<div class="cm-offline" id="cmOffline" hidden></div>

<section class="cm-toolbar" id="cmToolbar" aria-label="Feed controls">
  <button class="cm-sortbtn" id="cmMeBtn" aria-label="Me"><?= $h($boot['lang'] === 'sw' ? 'Mimi' : 'Me') ?></button>
  <button class="cm-sortbtn" id="cmSortBtn"><span id="cmSortLabel">New</span> <svg width="14" height="14" aria-hidden="true"><use href="assets/icons.svg?v=2#i-chevron-down"></use></svg></button>
  <button class="cm-sortbtn cm-refreshbtn" id="cmRefreshBtn" type="button" aria-label="Refresh feed" title="Refresh feed"><svg width="16" height="16" aria-hidden="true"><use href="assets/icons.svg?v=2#i-refresh-cw"></use></svg></button>
  <button class="cm-sortbtn cm-filter-toggle" id="cmFilterToggle" type="button" aria-label="Search and filters" aria-expanded="false" aria-controls="cmFeedControls"><svg viewBox="0 0 20 20" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true"><path d="M3 5h14M6 10h8m-5 5h2"/></svg></button>
</section>
</div><!-- /.cm-topstack (header + tabs + toolbar) -->
<p class="cm-pullhint" id="cmPullHint" role="status" aria-live="polite"><span id="cmPullHintText">Pull down to refresh</span><span class="cm-pullhint__alt">· use Refresh feed above</span></p>
<div class="cm-feed-controls" id="cmFeedControls" aria-label="Search and filter posts">
  <label class="cm-feed-search"><span class="cm-sr-only">Search posts in this feed</span><input id="cmFeedSearch" type="search" maxlength="80" placeholder="Search posts…" autocomplete="off"></label>
  <label class="cm-feed-type"><span class="cm-sr-only">Post type</span><select id="cmFeedType"><option value="">All posts</option><option value="farmer_live">Farmers</option><option value="vc_guide">Guides</option><option value="vc_alert">Alerts</option><option value="vc_market">Market</option></select></label>
</div>
<div class="cm-feed-sync" id="cmFeedStatus" role="status" aria-live="polite" hidden></div>
<main class="cm-feedwrap" id="cm-feed" aria-live="polite">
  <div id="cmFeed"></div>
  <div id="cmSentinel" aria-hidden="true"></div>
  <button class="cm-loadmore" id="cmLoadMore" type="button" hidden>Load older posts</button>
  <div id="cmEndNote" class="cm-endnote" hidden></div>
</main>

<button class="cm-postfab cm-fab-hidden" id="cmPostFab" type="button" aria-label="Post" aria-hidden="true" tabindex="-1">
  <span class="cm-postfab__icon" aria-hidden="true"></span><span class="cm-postfab__label">Post</span>
</button>
<div class="cm-toast" id="cmToast" role="status" hidden></div>

<!-- Handle sheet (§4.8) -->
<div class="cm-sheet" id="cmHandleSheet" role="dialog" aria-modal="true"<?= (!$profile && isset($_SESSION['user_id'])) ? '' : ' hidden'?>>
  <div class="cm-scrim" data-close></div>
  <div class="cm-sheet__panel">
    <div class="cm-drag"></div>
    <h2 class="cm-sheet__title">Choose your community name</h2>
    <p class="cm-sheet__sub">Other farmers will see this. You can change it once.</p>
    <div class="cm-handerow"><span class="cm-at">@</span>
      <input id="cmHandleInput" class="cm-input" maxlength="20" autocomplete="off" aria-label="Handle">
    </div>
    <p class="cm-hint" id="cmHandleHint" aria-live="polite"></p>
    <select id="cmCounty" class="cm-input cm-select" aria-label="County"></select>
    <p class="cm-sheet__label">What do you farm?</p>
    <div class="cm-pillwrap" id="cmFarmPills"></div>
    <button class="cm-primary" id="cmHandleSave">Join the community</button>
    <button class="cm-linkbtn" id="cmHandleNotNow">Not now</button>
  </div>
</div>

<!-- Me sheet (§4.4) -->
<div class="cm-sheet" id="cmMeSheet" role="dialog" aria-modal="true" hidden>
  <div class="cm-scrim" data-close></div>
  <div class="cm-sheet__panel">
    <div class="cm-drag"></div>
    <div class="cm-me-head"><span class="cm-avatar cm-avatar--56" id="cmMeAvatar"></span>
      <div><div class="cm-me-name" id="cmMeName"></div><div class="cm-me-handle" id="cmMeHandle"></div></div>
    </div>
    <div id="cmMeRows"></div>
  </div>
</div>

<!-- Post menu (§4.7) -->
<div class="cm-sheet" id="cmPostMenu" role="dialog" aria-modal="true" hidden>
  <div class="cm-scrim" data-close></div>
  <div class="cm-sheet__panel"><div class="cm-drag"></div><button type="button" class="cm-iconbtn cm-sheet-close" data-close aria-label="Close menu">×</button><div id="cmPostMenuRows"></div></div>
</div>

<!-- Sort sheet (§4.3) -->
<div class="cm-sheet" id="cmSortSheet" role="dialog" aria-modal="true" hidden>
  <div class="cm-scrim" data-close></div>
  <div class="cm-sheet__panel"><div class="cm-drag"></div><div id="cmSortRows"></div></div>
</div>

<!-- Composer (§4.9, full-screen) — photo + caption strip-down (2026-12-13):
     X-style direct posting. No circle picker, no category pills, no flair,
     no title field and no county input — the server auto-tags the feed.
     Two clear photo tap buttons first, then the caption (user order). -->
<div class="cm-full" id="cmComposer" role="dialog" aria-modal="true" hidden>
  <header class="cm-header cm-header--full">
    <button class="cm-iconbtn" id="cmComposerClose" aria-label="Close"></button>
    <h2 class="cm-title">New post</h2>
    <button class="cm-primary cm-primary--inline" id="cmComposerPost" disabled>Post</button>
  </header>
  <div class="cm-full__body cm-composer">
    <!-- Photo: two side-by-side tap targets; preview replaces them once set -->
    <div class="cm-composer-media" id="cmComposerDrop">
      <div class="cm-composer__photo-row" id="cmComposerPhotoRow">
        <button type="button" class="cm-photo-btn" id="cmComposerCamera"><span class="cm-photo-btn-ic"></span>Take Photo</button>
        <button type="button" class="cm-photo-btn" id="cmComposerGallery"><span class="cm-photo-btn-ic"></span>Gallery</button>
      </div>
      <div class="cm-preview" id="cmComposerPreview" hidden>
        <img id="cmComposerPreviewImg" alt="Preview">
        <button class="cm-preview-x" id="cmComposerPreviewX" aria-label="Remove photo"></button>
        <span class="cm-preview-size" id="cmComposerPreviewSize"></span>
      </div>
    </div>
    <div class="cm-preview__bar" id="cmComposerProgress" hidden><i></i></div>
    <!-- Keep title and description as distinct fields all the way to storage. -->
    <div class="cm-composer__hero">
      <label class="cm-sr-only" for="cmComposerTitle">Post title</label>
      <input class="cm-input" id="cmComposerTitle" maxlength="120" placeholder="Add a clear title (optional)">
      <label class="cm-sr-only" for="cmComposerBody">Post description</label>
      <textarea class="cm-input cm-textarea cm-composer__tweet" id="cmComposerBody" maxlength="500" rows="3" placeholder="Describe what's happening on your farm..."></textarea>
      <div class="cm-counter" id="cmComposerBodyCount"></div>
      <!-- Optional circle picker: server auto-tags from keywords when omitted. -->
      <label class="cm-sr-only" for="cmComposerCircle">Community circle</label>
      <select class="cm-input cm-select" id="cmComposerCircle" aria-label="Community circle">
        <option value=""><?= $h($boot['lang'] === 'sw' ? 'Chagua kikundi (chaguo-msingi)' : 'Choose a circle (optional)') ?></option>
        <?php foreach ($circles as $circle): ?>
          <option value="<?= $h((string)$circle['slug']) ?>"><?= $h((string)$circle['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <p class="cm-safety" id="cmComposerSafety" hidden>Always read the label. Use only products registered by PCPB. Wear protective gear.</p>
    <p class="cm-safety cm-safety--market" id="cmComposerMarket" hidden>Never send money before you see the produce.</p>
    <p class="cm-hint" id="cmComposerError" hidden></p>
  </div>
  <input type="file" id="cmFileCamera" accept="image/*" capture="environment" hidden>
  <input type="file" id="cmFileGallery" accept="image/*" hidden>
</div>

<!-- Post detail (§4.11, full-screen) -->
<div class="cm-full" id="cmDetail" role="dialog" aria-modal="true" hidden>
  <header class="cm-header cm-header--full">
    <button class="cm-iconbtn" id="cmDetailBack" aria-label="Back"></button>
    <h2 class="cm-title" id="cmDetailTitle">Post</h2>
    <button class="cm-iconbtn" id="cmDetailMenu" aria-label="Post menu"></button>
  </header>
  <div class="cm-full__body" id="cmDetailBody"></div>
  <div class="cm-commentbar">
    <textarea class="cm-input cm-commentinput" id="cmCommentInput" rows="1" maxlength="1000" placeholder="Add a comment…"></textarea>
    <button class="cm-send" id="cmCommentSend" aria-label="Send"></button>
  </div>
</div>

<!-- Search (§4.17, full-screen) -->
<div class="cm-full" id="cmSearch" role="dialog" aria-modal="true" hidden>
  <header class="cm-header cm-header--full">
    <button class="cm-iconbtn" id="cmSearchBack" aria-label="Back"></button>
    <input class="cm-input cm-searchinput" id="cmSearchInput" placeholder="Search" aria-label="Search">
  </header>
  <div class="cm-full__body" id="cmSearchBody"></div>
</div>

<!-- Lightbox (§4.10) -->
<div class="cm-lightbox" id="cmLightbox" role="dialog" aria-modal="true" hidden>
  <button class="cm-iconbtn cm-lightbox-x" id="cmLightboxX" aria-label="Close"></button>
  <img id="cmLightboxImg" alt="">
  <div class="cm-lightbox-cap" id="cmLightboxCap"></div>
</div>

<div class="cm-view" id="cmView"></div>

<script type="application/json" id="boot"><?= json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
<script type="module" src="assets/js/community.js?v=community-19"></script>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
</body>
</html>
