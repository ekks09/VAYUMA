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
require_once __DIR__ . '/lib/community/kenya_counties.php';
require_once __DIR__ . '/lib/community/Feed.php';
require_once __DIR__ . '/lib/setup_databases.php';
require_once __DIR__ . '/includes/svg_glyphs.php';

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

// img-src admits only the hosts that have a verified per-image grant (none today,
// which leaves the header exactly as it was). Nothing else is opened.
$communityImageOrigins = vayuma_research_approved_image_origins(vayuma_research_source_grants(vayuma_cm_publisher_manifest() ?? []));
$communityImgSrc = trim("'self' data: blob: " . implode(' ', $communityImageOrigins));
header("Content-Security-Policy: default-src 'self'; img-src $communityImgSrc; script-src 'self'; style-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'");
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
// 2026-12-13 self-heal: create missing community tables + bulk-load the
// Seeded content is distinct per fact; legacy county/season copies are filtered in Feed.php.
vayuma_setup_autoload($conn, 700);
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
// The server-rendered first page is the canonical For You page (the same provider the API uses),
// so eligible research can never be missing from HTML while it is present in API pages. It is
// built with the boot screen nonce as the generation, which is the seed the client keeps for
// page 2+. A farmer-only chronological page here would contradict the API.
try {
    require_once __DIR__ . '/lib/community/foryou_provider.php';
    $canonicalBoot = vayuma_cm_foryou_merged_page($conn, $feedProfile, '', $bootScreen);
    $firstPage = [
        'posts' => $canonicalBoot['posts'],
        'next_cursor' => $canonicalBoot['next_cursor'] !== '' ? $canonicalBoot['next_cursor'] : null,
        'generation' => $canonicalBoot['generation'],
    ];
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
    // Kenya county picker: the closed 47-county list from config (single source; drift-tested).
    'counties' => vayuma_cm_kenya_county_names(),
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
<link rel="stylesheet" href="assets/css/community.css?v=community-21">
<link rel="stylesheet" href="assets/css/community-premium.css?v=premium-2">
</head>
<body class="community-route vy-community">
<a class="cm-skip" href="#cm-feed">Skip to feed</a>

<div class="cm-shell" id="cmShell">
<aside class="cm-rail cm-rail--left" aria-label="Community navigation">
  <p class="cm-rail__brand">Community</p>
  <nav class="cm-rail__nav" aria-label="Feeds">
    <button type="button" class="cm-rail__link" data-cm-tab="foryou" aria-pressed="true"><span>For You</span></button>
    <button type="button" class="cm-rail__link" data-cm-tab="following" aria-pressed="false"><span>Following</span></button>
    <button type="button" class="cm-rail__link" data-cm-tab="me" aria-pressed="false" id="cmRailMe" hidden><span>My Posts</span></button>
  </nav>
  <p class="cm-rail__label">Topics</p>
  <nav class="cm-rail__nav" aria-label="Topics">
    <button type="button" class="cm-rail__link" data-cm-filter="all" aria-pressed="true"><span>All topics</span></button>
    <button type="button" class="cm-rail__link" data-cm-filter="crops" aria-pressed="false"><span>Crops</span></button>
    <button type="button" class="cm-rail__link" data-cm-filter="livestock" aria-pressed="false"><span>Livestock</span></button>
    <button type="button" class="cm-rail__link" data-cm-filter="kenya" aria-pressed="false"><span>Kenya</span></button>
  </nav>
  <p class="cm-rail__label">More</p>
  <nav class="cm-rail__nav" aria-label="More community">
    <button type="button" class="cm-rail__link" data-cm-action="circles"><span>Circles</span></button>
    <button type="button" class="cm-rail__link" data-cm-action="notifications"><span>Notifications</span></button>
  </nav>
  <button type="button" class="cm-rail__post" data-cm-action="post">Create post</button>
</aside>
<main class="cm-centre" id="cmMain">
<div class="cm-topstack" id="cmTopStack">
<div class="cm-header" id="cmHeader">
  <button class="cm-iconbtn cm-back" id="cmBack" aria-label="Back"></button>
  <h1 class="cm-title" id="cmTitle">Community</h1>
  <button class="cm-iconbtn cm-searchbtn" id="cmSearchBtn" aria-label="Search"></button>
  <button class="cm-iconbtn cm-bellbtn" id="cmBellBtn" aria-label="Notifications"><span class="cm-bell-dot" id="cmBellDot" hidden></span></button>
  <button type="button" class="cm-iconbtn cm-options-btn" id="cmOptionsBtn" aria-label="Community options" aria-haspopup="menu" aria-expanded="false" aria-controls="cmOptionsMenu" title="Community options"></button>
  <button class="cm-postbtn" id="cmPostBtn"><span class="cm-postbtn-plus"></span><span class="cm-postbtn-label">Post</span></button>
</div>

<!-- Community options popover (header trigger). Positioned by community.js. -->
<div class="cm-options-menu" id="cmOptionsMenu" role="menu" aria-label="Community options" hidden>
  <div id="cmOptionsRows"></div>
</div>

<nav class="cm-strip" id="cmStrip" aria-label="Feeds and circles"></nav>

<div class="cm-offline" id="cmOffline" hidden></div>

<section class="cm-toolbar" id="cmToolbar" aria-label="Feed controls">
  <div class="cm-sortseg" role="group" aria-label="Sort">
    <button class="cm-sortbtn cm-sortseg__btn" id="cmSortLatest" type="button" data-sort="new" aria-pressed="true">Latest</button>
    <button class="cm-sortbtn cm-sortseg__btn" id="cmSortTrending" type="button" data-sort="trending" aria-pressed="false">Trending</button>
  </div>
  <button class="cm-sortbtn" id="cmSortBtn" type="button" aria-haspopup="dialog"><span id="cmSortLabel">More</span> <svg width="14" height="14" aria-hidden="true"><use href="assets/icons.svg?v=2#i-chevron-down"></use></svg></button>
  <button class="cm-sortbtn cm-refreshbtn" id="cmRefreshBtn" type="button" aria-label="Refresh feed" title="Refresh feed"><svg width="16" height="16" aria-hidden="true"><use href="assets/icons.svg?v=2#i-refresh-cw"></use></svg></button>
  <button class="cm-sortbtn cm-filter-toggle" id="cmFilterToggle" type="button" aria-label="Search and filters" aria-expanded="false" aria-controls="cmFeedControls"><svg viewBox="0 0 20 20" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true"><path d="M3 5h14M6 10h8m-5 5h2"/></svg></button>
</section>
</div><!-- /.cm-topstack (header + tabs + toolbar) -->
<p class="cm-pullhint" id="cmPullHint" role="status" aria-live="polite"><span id="cmPullHintText">Pull down to refresh</span><span class="cm-pullhint__alt">· use Refresh feed above</span></p>
<div class="cm-countyrow" id="cmCountyRow" hidden>
  <label class="cm-countyrow__label" for="cmCountyFilter">County</label>
  <select class="cm-countyrow__select" id="cmCountyFilter"></select>
</div>
<p class="cm-conflict" id="cmConflictNote" role="status" hidden></p>
<div class="cm-feed-controls" id="cmFeedControls" role="search" aria-label="Search and filter posts">
  <label class="cm-feed-search"><span class="cm-sr-only">Search posts in this feed</span><input id="cmFeedSearch" type="search" maxlength="80" placeholder="Search posts…" autocomplete="off"></label>
  <label class="cm-feed-type"><span class="cm-sr-only">Post type</span><select id="cmFeedType"><option value="">All posts</option><option value="farmer_live">Farmers</option><option value="vc_guide">Guides</option><option value="vc_alert">Alerts</option><option value="vc_market">Market</option></select></label>
</div>
<div class="cm-feed-sync" id="cmFeedStatus" role="status" aria-live="polite" hidden></div>
<div class="cm-feedwrap" id="cm-feed" aria-live="polite">
  <div id="cmFeed"></div>
  <div id="cmSentinel" aria-hidden="true"></div>
  <button class="cm-loadmore" id="cmLoadMore" type="button" hidden>Load older posts</button>
  <div id="cmEndNote" class="cm-endnote" hidden></div>
</div>
</main><!-- /.cm-centre -->
<aside class="cm-rail cm-rail--right" aria-label="About this feed">
  <section class="cm-rail__card">
    <h2 class="cm-rail__title">How this feed works</h2>
    <p>For You combines farmer posts with VAYUMA Research: publisher items shown with their source, date and original link.</p>
    <p>Research items are attributed to their publisher and are never presented as VAYUMA-authored advice.</p>
  </section>
  <section class="cm-rail__card">
    <h2 class="cm-rail__title">Browse by place</h2>
    <p>Kenya posts can be narrowed to a county once Kenya is selected.</p>
    <button type="button" class="cm-rail__link" data-cm-filter="kenya" aria-pressed="false"><span>Browse Kenya</span></button>
  </section>
  <section class="cm-rail__card">
    <h2 class="cm-rail__title">Sorting</h2>
    <p>Latest shows newest first. Trending ranks recent posts by engagement. For You uses your personalised order.</p>
  </section>
</aside>
</div><!-- /.cm-shell -->

<button class="cm-postfab cm-fab-hidden" id="cmPostFab" type="button" aria-label="Post" aria-hidden="true" tabindex="-1">
  <span class="cm-postfab__icon" aria-hidden="true"></span><span class="cm-postfab__label">Post</span>
</button>
<div class="cm-toast" id="cmToast" role="status" hidden></div>

<!-- Handle sheet (§4.8) -->
<div class="cm-sheet" id="cmHandleSheet" role="dialog" aria-modal="true" hidden>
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

<!-- Post menu (§4.7) -->
<div class="cm-sheet" id="cmPostMenu" role="dialog" aria-modal="true" hidden>
  <div class="cm-scrim" data-close></div>
  <div class="cm-sheet__panel"><div class="cm-drag"></div><button type="button" class="cm-iconbtn cm-sheet-close" data-close aria-label="Close menu">×</button><div id="cmPostMenuRows"></div></div>
</div>

<!-- Sort sheet (§4.3) -->
<div class="cm-sheet" id="cmSortSheet" role="dialog" aria-modal="true" aria-label="More sort options" hidden>
  <div class="cm-scrim" data-close></div>
  <div class="cm-sheet__panel"><div class="cm-drag"></div><div id="cmSortRows"></div></div>
</div>

<!-- Composer (§4.9, full-screen) — photo + caption strip-down (2026-12-13):
     X-style direct posting. No circle picker, no category pills, no flair,
     no title field and no county input — the server auto-tags the feed.
     Two clear photo tap buttons first, then the caption (user order). -->
<div class="cm-sheet cm-modal" id="cmComposer" role="dialog" aria-modal="true" aria-labelledby="cmComposerHeading" hidden>
  <div class="cm-scrim" data-close></div>
  <div class="cm-modal__panel cm-composer-panel">
    <div class="cm-drag" aria-hidden="true"></div>
    <header class="cm-modal__head">
      <button type="button" class="cm-modal__close" id="cmComposerClose" aria-label="Close composer"></button>
      <h2 class="cm-modal__title" id="cmComposerHeading">New post</h2>
      <button type="button" class="cm-primary cm-modal__action" id="cmComposerPost" disabled>Publish</button>
    </header>
    <div class="cm-modal__body cm-composer" id="cmComposerScroll">
      <div class="cm-composer__author" id="cmComposerAuthor"></div>
      <fieldset class="cm-composer__cats">
        <legend class="cm-composer__label">Category</legend>
        <div class="cm-chiprow" role="radiogroup" aria-label="Category">
          <button type="button" class="cm-chip is-on" role="radio" aria-checked="true" data-circle="">Auto</button>
          <button type="button" class="cm-chip" role="radio" aria-checked="false" data-circle="maize">Crops</button>
          <button type="button" class="cm-chip" role="radio" aria-checked="false" data-circle="livestock">Livestock</button>
        </div>
      </fieldset>
      <div class="cm-composer-media" id="cmComposerDrop">
        <div class="cm-composer__photo-row" id="cmComposerPhotoRow">
          <button type="button" class="cm-photo-btn" id="cmComposerCamera"><span class="cm-photo-btn-ic" aria-hidden="true"></span>Take Photo</button>
          <button type="button" class="cm-photo-btn" id="cmComposerGallery"><span class="cm-photo-btn-ic" aria-hidden="true"></span>Gallery</button>
        </div>
        <div class="cm-preview" id="cmComposerPreview" hidden>
          <img id="cmComposerPreviewImg" alt="Photo to attach">
          <button type="button" class="cm-preview-x" id="cmComposerPreviewX" aria-label="Remove photo"></button>
          <span class="cm-preview-size" id="cmComposerPreviewSize"></span>
        </div>
      </div>
      <label class="cm-composer__label" for="cmComposerTitle">Title <span class="cm-composer__opt">(optional)</span></label>
      <input class="cm-input" id="cmComposerTitle" maxlength="120" placeholder="Add a clear title">
      <label class="cm-composer__label" for="cmComposerBody">What is happening on your farm?</label>
      <textarea class="cm-input cm-textarea cm-composer__tweet" id="cmComposerBody" maxlength="500" rows="4" placeholder="Describe what's happening on your farm..."></textarea>
      <div class="cm-counter" id="cmComposerBodyCount" aria-live="polite"></div>
      <div class="cm-preview__bar" id="cmComposerProgress" hidden><i></i></div>
      <p class="cm-safety" id="cmComposerSafety" hidden>Always read the label. Use only products registered by PCPB. Wear protective gear.</p>
      <p class="cm-safety cm-safety--market" id="cmComposerMarket" hidden>Never send money before you see the produce.</p>
      <p class="cm-composer__status" id="cmComposerStatus" role="status" aria-live="polite" hidden></p>
      <p class="cm-hint" id="cmComposerError" role="alert" hidden></p>
    </div>
    <input type="file" id="cmFileCamera" accept="image/*" capture="environment" hidden>
    <input type="file" id="cmFileGallery" accept="image/*" hidden>
  </div>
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
    <button type="button" class="cm-outline cm-commentbar__open" id="cmCommentOpen">Write a comment</button>
  </div>
</div>

<!-- Comments sheet: bottom sheet on phones, centred modal on desktop. -->
<div class="cm-sheet cm-modal" id="cmCommentsSheet" role="dialog" aria-modal="true" aria-labelledby="cmCommentsTitle" hidden>
  <div class="cm-scrim" data-close></div>
  <div class="cm-modal__panel cm-comments-panel">
    <div class="cm-drag" aria-hidden="true"></div>
    <header class="cm-modal__head">
      <h2 class="cm-modal__title" id="cmCommentsTitle">Comments</h2>
      <button type="button" class="cm-modal__close" id="cmCommentsClose" data-close aria-label="Close comments"></button>
    </header>
    <div class="cm-comments__list" id="cmCommentsList" aria-live="polite"></div>
    <div class="cm-comments__foot" id="cmCommentsFoot">
      <button type="button" class="cm-outline cm-comments__more" id="cmCommentsMore" hidden>Load more comments</button>
      <form class="cm-comments__composer" id="cmCommentsForm" novalidate>
        <div class="cm-comments__replyto" id="cmCommentsReplyTo" hidden>
          <span id="cmCommentsReplyLabel"></span>
          <button type="button" class="cm-comments__replyclear" id="cmCommentsReplyClear" aria-label="Cancel reply">×</button>
        </div>
        <div class="cm-comments__row">
          <label class="cm-sr-only" for="cmCommentsInput">Write a comment</label>
          <textarea class="cm-input cm-commentinput" id="cmCommentsInput" rows="1" maxlength="1000" placeholder="Add a comment…"></textarea>
          <button type="submit" class="cm-send" id="cmCommentsSend" aria-label="Send comment"></button>
        </div>
        <p class="cm-hint cm-comments__error" id="cmCommentsError" role="alert" hidden></p>
      </form>
    </div>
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
<div class="cm-lightbox" id="cmLightbox" role="dialog" aria-modal="true" aria-label="Photo viewer" hidden>
  <button type="button" class="cm-iconbtn cm-lightbox-x" id="cmLightboxX" aria-label="Close photo"></button>
  <div class="cm-lightbox__stage">
    <p class="cm-lightbox__status" id="cmLightboxStatus" role="status">Loading photo…</p>
    <img id="cmLightboxImg" alt="" hidden>
  </div>
  <div class="cm-lightbox-cap" id="cmLightboxCap"></div>
</div>

<div class="cm-view" id="cmView"></div>

<script type="application/json" id="boot"><?= json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
<script type="module" src="assets/js/community.js?v=community-25"></script>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
</body>
</html>
