<?php
/**
 * VAYUMA — Farmer Community.
 *
 * 2026-12-10 rebuild: a pure Reddit-style mobile feed of text posts and
 * single images. Sticky sub-topic pill bar (All, Hot, New, r/Maize, r/Dairy,
 * r/Pests, r/Weather), an inline quick composer that opens a sheet with only
 * a topic selector, body field, one image and the Post button, then an
 * endless vertical feed of flat cards — vote pill, comment pill and share in
 * one horizontal footer. No circles, no trade inputs, no machinery sharing,
 * no group orders, no hero cards.
 */
session_start();
require_once __DIR__ . '/includes/escape.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/farm_workspace.php';
require_once __DIR__ . '/lib/farmer_dashboard.php';
require_once __DIR__ . '/includes/svg_glyphs.php';
require_once __DIR__ . '/lib/media_storage.php';
require_once __DIR__ . '/lib/community_reddit.php';

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$fdLang = vayuma_fd_lang($current_language ?? null);

$commFlash = static function (string $message) use ($userId): void {
    $_SESSION['comm_flash'] = $message;
};
$backTo = 'farmer_community.php';

/* ---------- POST handlers: post / comment / vote (no-JS fallback) ---------- */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!vayuma_csrf_valid()) {
        $commFlash($fdLang === 'sw' ? 'Tokeni si salama.' : 'Invalid security token.');
        header('Location: ' . $backTo);
        exit;
    }
    $action = (string)($_POST['comm_action'] ?? '');

    if ($action === 'post') {
        $topic = vayuma_cr_topic_key((string)($_POST['sub_topic'] ?? ''));
        if ($topic === 'all') {
            $topic = 'r/General';
        }
        $title = mb_substr(trim((string)($_POST['title'] ?? '')), 0, 180);
        $body = mb_substr(trim((string)($_POST['body'] ?? '')), 0, 4000);
        $imageUrl = null;
        if (!empty($_FILES['photo']['name'] ?? '')) {
            try {
                $validated = vayuma_media_validate_file($_FILES['photo']);
                $resized = vayuma_media_resize_feed($validated['bytes']);
                $stored = vayuma_media_store($resized['bytes'], 'community', $userId);
                $imageUrl = (string)$stored['url'];
            } catch (Throwable $e) {
                $commFlash($e->getMessage());
                header('Location: ' . $backTo);
                exit;
            }
        }
        if ($body === '' && $imageUrl === null) {
            $commFlash($fdLang === 'sw' ? 'Andika ujumbe au ongeza picha.' : 'Write something or add a photo.');
        } elseif (vayuma_cr_insert_post($conn, $userId, $topic, $title !== '' ? $title : null, $body, $imageUrl) > 0) {
            $commFlash($fdLang === 'sw' ? 'Chapisho lako limesambazwa.' : 'Your post is live.');
        } else {
            $commFlash($fdLang === 'sw' ? 'Chapisho halikuhifadhiwa.' : 'The post could not be saved.');
        }
        header('Location: ' . $backTo);
        exit;
    }

    if ($action === 'comment') {
        $postId = (int)($_POST['post_id'] ?? 0);
        $body = mb_substr(trim((string)($_POST['body'] ?? '')), 0, 2000);
        $parent = isset($_POST['parent_comment_id']) && (int)$_POST['parent_comment_id'] > 0
            ? (int)$_POST['parent_comment_id']
            : null;
        if ($postId > 0 && $body !== '') {
            vayuma_cr_insert_comment($conn, $postId, $userId, $parent, $body);
        }
        header('Location: ' . $backTo . '#vc-post-' . $postId);
        exit;
    }

    if ($action === 'vote') {
        $postId = (int)($_POST['post_id'] ?? 0);
        $value = (int)($_POST['value'] ?? 0);
        if ($postId > 0 && in_array($value, [-1, 1], true)) {
            vayuma_cr_set_vote($conn, $userId, $postId, $value);
        }
        header('Location: ' . $backTo . '#vc-post-' . $postId);
        exit;
    }

    header('Location: ' . $backTo);
    exit;
}

/* ---------- feed state ---------- */
$feedSort = vayuma_cr_sort_key((string)($_GET['sort'] ?? ''));
$feedTopic = vayuma_cr_topic_key((string)($_GET['topic'] ?? ''));
$feedPosts = vayuma_cr_fetch_posts($conn, $feedSort, $feedTopic, 0, VAYUMA_CR_PAGE_LIMIT);
$flash = (string)($_SESSION['comm_flash'] ?? '');
unset($_SESSION['comm_flash']);

require_once __DIR__ . '/includes/ui_simple.php';
?>
<link rel="stylesheet" href="assets/css/farmer-dashboard.css?v=19">
<link rel="stylesheet" href="assets/css/community-feed.css?v=3">
<link rel="stylesheet" href="assets/css/community-social.css?v=5">

<main class="va-page-main" id="va-main-content">
  <div class="va-container va-simple-dashboard-grid" data-va-drawer-until="1023">
      <?php
      $fdNavSw = ($current_language ?? 'en') === 'sw';
      $vcForumSel = (string)($_GET['forum'] ?? 'home');
      if (!in_array($vcForumSel, ['home', 'beans', 'maize', 'soil', 'logistics'], true)) $vcForumSel = 'home';
      // Per-post sub-forum tag for the client-side tab filter.
      $vcForumFor = static function (array $post): string {
          $hay = strtolower((string)($post['category'] ?? '') . ' ' . (string)($post['title'] ?? '') . ' ' . mb_substr((string)($post['body'] ?? ''), 0, 200));
          if (str_contains($hay, 'bean')) return 'beans';
          if (str_contains($hay, 'maize') || str_contains($hay, 'corn') || str_contains($hay, 'mahindi')) return 'maize';
          if (str_contains($hay, 'soil') || str_contains($hay, 'pest') || str_contains($hay, 'fertil') || str_contains($hay, 'udongo')) return 'soil';
          if (str_contains($hay, 'transport') || str_contains($hay, 'logistic') || str_contains($hay, 'deliver') || str_contains($hay, 'usafir')) return 'logistics';
          return 'home';
      };
      $navGroups = [
          $fdNavSw ? 'Muhtasari' : 'Overview' => [
              $fdNavSw ? 'Muhtasari' : 'Overview' => 'farmer_dashboard.php',
              $fdNavSw ? 'Mashamba Yangu' : 'My Farms' => 'my_farms.php',
          ],
          $fdNavSw ? 'Shamba' : 'Farm' => [
              $fdNavSw ? 'Mazao na Mifugo' : 'Crops & Livestock' => 'crops_enterprises.php',
              $fdNavSw ? 'Kazi na Dawa' : 'Tasks' => 'calendar.php',
              $fdNavSw ? 'Afya ya Mazao' : 'Crop Health' => 'crop_health.php',
          ],
          $fdNavSw ? 'Soko na Fedha' : 'Market & Finance' => [
              $fdNavSw ? 'Soko' : 'Marketplace' => 'market_connect.php',
              $fdNavSw ? 'Leja ya Fedha' : 'Ledger' => 'expenses.php',
              $fdNavSw ? 'Tangaza Mazao Sokoni' : 'List Produce' => 'add_produce.php',
          ],
          $fdNavSw ? 'Jamii na Ushauri' : 'Community & Advisory' => [
              $fdNavSw ? 'Taarifa za Karibu' : 'Community' => 'farmer_community.php',
              $fdNavSw ? 'Miradi ya Serikali' : 'Gov Schemes' => 'schemes.php',
          ],
          $fdNavSw ? 'Akaunti na Zana' : 'Account & Tools' => [
              'VAYUMA TRIX AI' => 'feature_access.php?feature=ai',
              $fdNavSw ? 'Mwongozo wa Hali ya Hewa' : 'Climate Guidance' => 'climate.php',
              $fdNavSw ? 'Uchambuzi wa Udongo' : 'Soil Analysis' => 'soil_analysis.php',
              $fdNavSw ? 'Alama ya Kilimo' : 'Farming Score' => 'farming_score.php',
              $fdNavSw ? 'Fursa za Mazao' : 'Crop Opportunities' => 'crop_opportunities.php',
              $fdNavSw ? 'Usajili' : 'Subscription' => 'subscription.php',
              $fdNavSw ? 'Msaada' : 'Help & Support' => 'help_support.php',
          ],
      ];
      $navLinks = array_merge(...array_values($navGroups));
      $hideSidebarSubscriptionBtn = true;
      ?>
    <?php $dashboardIconPartial = 'dashboard_farmer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>
    <div class="va-main--content vc-feed-column" style="min-width:0;">
      <header class="vy-workspace-bar">
        <div class="vy-workspace-bar__left">
          <h1 class="vy-workspace-bar__title"><?= $h(vayuma_fd_tr('fd_comm_title', $fdLang)) ?></h1>
          <p class="vy-card-sub"><?= $h(vayuma_fd_tr('fd_comm_sub', $fdLang)) ?></p>
        </div>
      </header>

      <?php if ($flash !== ''): ?>
        <p class="vc-feed-empty" role="status"><?= $h($flash) ?></p>
      <?php endif; ?>

      <!-- sticky sub-topic pill bar -->
      <nav class="vc-forums" aria-label="<?= $h($fdLang === 'sw' ? 'Mada za jamii' : 'Community sub-topics') ?>">
        <a class="vc-forums__tab<?= $feedTopic === 'all' && $feedSort === 'hot' ? ' is-active' : '' ?>" href="farmer_community.php">All</a>
        <span class="vc-sort-tabs">
          <a class="vc-forums__tab<?= $feedSort === 'hot' ? ' is-active' : '' ?>" href="farmer_community.php?sort=hot">Hot</a>
          <a class="vc-forums__tab<?= $feedSort === 'new' ? ' is-active' : '' ?>" href="farmer_community.php?sort=new">New</a>
        </span>
        <a class="vc-forums__tab<?= $feedTopic === 'r/Maize' ? ' is-active' : '' ?>" href="farmer_community.php?topic=r%2FMaize">r/Maize</a>
        <a class="vc-forums__tab<?= $feedTopic === 'r/Dairy' ? ' is-active' : '' ?>" href="farmer_community.php?topic=r%2FDairy">r/Dairy</a>
        <a class="vc-forums__tab<?= $feedTopic === 'r/Pests' ? ' is-active' : '' ?>" href="farmer_community.php?topic=r%2FPests">r/Pests</a>
        <a class="vc-forums__tab<?= $feedTopic === 'r/Weather' ? ' is-active' : '' ?>" href="farmer_community.php?topic=r%2FWeather">r/Weather</a>
      </nav>

      <!-- inline quick composer trigger -->
      <button type="button" class="vc-composer-trigger" data-vc-composer-open>
        <span><?= $h($fdLang === 'sw' ? 'Uliza wakulima au shiriki picha ya shamba...' : 'Ask farmers or share a field photo...') ?></span>
      </button>

      <!-- endless feed -->
      <div class="vc-feed" id="vc-feed" data-vc-offset="<?= count($feedPosts) ?>">
        <?php if (!$feedPosts): ?>
          <p class="vc-feed-empty"><?= $h($fdLang === 'sw' ? 'Hakuna machapisho bado. Andika la kwanza!' : 'No posts yet. Start the feed!') ?></p>
        <?php else: ?>
          <?= vayuma_cr_render_feed($feedPosts, $fdLang) ?>
        <?php endif; ?>
      </div>
      <div id="vc-feed-sentinel" aria-hidden="true"></div>
      <button type="button" class="vc-load-more" id="vc-load-more"<?= count($feedPosts) < VAYUMA_CR_PAGE_LIMIT ? ' hidden' : '' ?>><?= $h($fdLang === 'sw' ? 'Pakia machapisho zaidi' : 'Load more posts') ?></button>
    </div>
  </div>
</main>

<!-- composer sheet: topic, body, one image, Post -->
<div class="vc-sheet" id="vc-composer" role="dialog" aria-modal="true" aria-label="<?= $h($fdLang === 'sw' ? 'Chapisho jipya' : 'New post') ?>" hidden>
  <div class="vc-sheet__head">
    <h2><?= $h($fdLang === 'sw' ? 'Chapisho jipya' : 'New post') ?></h2>
    <button type="button" class="vc-sheet__close" data-vc-composer-close aria-label="<?= $h($fdLang === 'sw' ? 'Funga' : 'Close') ?>">×</button>
  </div>
  <form method="post" action="farmer_community.php" enctype="multipart/form-data">
    <input type="hidden" name="comm_action" value="post">
    <?= vayuma_csrf_field() ?>
    <select name="sub_topic" aria-label="<?= $h($fdLang === 'sw' ? 'Mada' : 'Topic') ?>">
      <?php foreach (vayuma_cr_topics() as $topicOption): ?>
        <option value="<?= $h($topicOption) ?>"><?= $h($topicOption) ?></option>
      <?php endforeach; ?>
    </select>
    <textarea name="body" maxlength="4000" placeholder="<?= $h($fdLang === 'sw' ? 'Andika ujumbe wako...' : 'Write your post...') ?>"></textarea>
    <img class="vc-composer-preview" data-vc-preview alt="" hidden>
    <div class="vc-sheet__row">
      <label class="vc-btn vc-btn--ghost">
        <?= $h($fdLang === 'sw' ? 'Ongeza Picha' : 'Add Image') ?>
        <input type="file" name="photo" accept="image/jpeg,image/png,image/webp" hidden>
      </label>
      <button type="submit" class="vc-btn"><?= $h($fdLang === 'sw' ? 'Chapisha' : 'Post') ?></button>
    </div>
  </form>
</div>

<!-- comment thread drawer -->
<div class="vc-sheet" id="vc-comments-sheet" role="dialog" aria-modal="true" aria-label="<?= $h($fdLang === 'sw' ? 'Mazungumzo' : 'Comment thread') ?>" hidden>
  <div class="vc-sheet__head">
    <h2><?= $h($fdLang === 'sw' ? 'Mazungumzo' : 'Comments') ?></h2>
    <button type="button" class="vc-sheet__close" data-vc-drawer-close aria-label="<?= $h($fdLang === 'sw' ? 'Funga' : 'Close') ?>">×</button>
  </div>
  <div data-vc-thread></div>
  <form method="post" action="farmer_community.php" data-vc-comment-form data-field-action="community_comment">
    <input type="hidden" name="comm_action" value="comment">
    <input type="hidden" name="post_id" value="0">
    <input type="hidden" name="parent_comment_id" value="">
    <?= vayuma_csrf_field() ?>
    <textarea name="body" maxlength="2000" placeholder="<?= $h($fdLang === 'sw' ? 'Andika maoni...' : 'Write a comment...') ?>"></textarea>
    <div class="vc-sheet__row">
      <button type="submit" class="vc-btn" data-busy-label="Posting…"><?= $h($fdLang === 'sw' ? 'Tuma' : 'Comment') ?></button>
    </div>
  </form>
</div>

<div class="va-netstatus" id="vaNetStatus" role="status" aria-live="polite"></div>
<script src="assets/js/vayuma-offline-queue.js?v=1" defer></script>
<script src="assets/js/community-reddit.js" defer></script>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
