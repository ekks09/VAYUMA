<?php
/**
 * VAYUMA — Community Feed (clean design).
 * Produce marketplace community feed with simple post creation.
 */
session_start();
require_once __DIR__ . '/includes/escape.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$conn->set_charset('utf8mb4');

$userId = (int)$_SESSION['user_id'];
$full_name = htmlspecialchars($_SESSION['full_name'] ?? 'Farmer', ENT_QUOTES, 'UTF-8');
$avatar = htmlspecialchars($_SESSION['avatar_url'] ?? '', ENT_QUOTES, 'UTF-8');

// Load circles for post creation
$circles = [];
try {
    $stmt = $conn->query('SELECT id, name, slug FROM community_circles ORDER BY name ASC');
    if ($stmt) {
        while ($row = $stmt->fetch_assoc()) {
            $circles[] = $row;
        }
        $stmt->close();
    }
} catch (Throwable $e) {
    error_log('Community circles load failed: ' . $e->getMessage());
}

// Load listings for post creation
$listings = [];
try {
    $stmt = $conn->prepare('SELECT id, produce_name, price_per_unit, unit, image FROM produce_listings WHERE status = ? ORDER BY created_at DESC LIMIT 8');
    if ($stmt) {
        $stmt->bind_param('s', 'available');
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $listings[] = $row;
        }
        $stmt->close();
    }
} catch (Throwable $e) {
    error_log('Marketplace listings load failed: ' . $e->getMessage());
}

// Load posts from farmer_circle_posts
$posts = [];
try {
    $stmt = $conn->prepare("
        SELECT fcp.id, fcp.user_id, fcp.produce_name as title, fcp.body as body,
               fcp.image as image_url, fcp.location, fcp.quantity, fcp.unit,
               fcp.price_per_unit, fcp.created_at,
               u.full_name as author_name, u.role as farmer_role
        FROM farmer_circle_posts fcp
        LEFT JOIN users u ON u.id = fcp.user_id
        ORDER BY fcp.created_at DESC
        LIMIT 50
    ");
    if ($stmt) {
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $posts[] = $row;
        }
        $stmt->close();
    }
} catch (Throwable $e) {
    error_log('Community feed load failed: ' . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php require __DIR__ . '/includes/pwa.php'; ?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Community · VAYUMA</title>
<link rel="stylesheet" href="assets/css/storefront.css?v=20261227-premium">
<style>
.cm-page {
  background: #F7FAF6;
  color: #13271C;
  min-height: 100vh;
  font-family: -apple-system, BlinkMacSystemFont, 'Inter', 'Segoe UI', Roboto, sans-serif;
  padding-bottom: 100px;
}
.cm-header {
  position: sticky;
  top: 0;
  z-index: 40;
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 10px 12px;
  background: #FFFFFF;
  border-bottom: 1px solid #E2E8E6;
  height: 56px;
  box-sizing: border-box;
}
.cm-header__back {
  width: 40px;
  height: 40px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  background: rgba(15, 81, 42, 0.08);
  color: #0F5132;
  border: 1px solid rgba(15, 81, 42, 0.18);
  border-radius: 12px;
  text-decoration: none;
}
.cm-header__title {
  flex: 1;
  font-size: 17px;
  font-weight: 800;
  color: #13271C;
  margin: 0;
}
.cm-header__cart {
  flex-shrink: 0;
  width: 40px;
  height: 40px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  background: rgba(15, 81, 42, 0.08);
  color: #0F5132;
  border: 1px solid rgba(15, 81, 42, 0.18);
  border-radius: 12px;
  text-decoration: none;
}
.cm-header__sell {
  flex-shrink: 0;
  background: #0F5132;
  color: #FFFFFF;
  font-weight: 700;
  font-size: 13px;
  padding: 9px 16px;
  border-radius: 12px;
  text-decoration: none;
}
.cm-feed {
  display: flex;
  flex-direction: column;
  gap: 12px;
  padding: 12px;
}
.cm-card {
  background: #FFFFFF;
  border: 1px solid #E6EDE9;
  border-radius: 14px;
  overflow: hidden;
  margin-bottom: 12px;
}
.cm-card__media {
  position: relative;
  display: block;
  aspect-ratio: 1 / 1;
  background: #F2F7F3;
}
.cm-card__image {
  width: 100%;
  height: 100%;
  object-fit: cover;
}
.cm-card__placeholder {
  display: block;
  width: 100%;
  height: 100%;
  background: repeating-linear-gradient(135deg, #E4EFE7 0 10px, #EDF4EE 10px 20px);
}
.cm-card__body {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding: 10px;
}
.cm-card__header {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
}
.cm-card__verified {
  font-size: 10px;
  font-weight: 700;
  color: #0F5132;
  margin-bottom: 2px;
}
.cm-card__price {
  font-size: 16px;
  font-weight: 700;
  color: #065F46;
  margin-top: 4px;
  font-variant-numeric: tabular-nums;
}
.cm-card__title {
  font-size: 13px;
  font-weight: 600;
  color: #13271C;
  text-decoration: none;
  display: block;
  margin-top: 6px;
  line-height: 1.35;
}
.cm-card__meta {
  display: flex;
  gap: 6px;
  font-size: 10px;
  color: #6B7F76;
}
.cm-card__actions {
  display: flex;
  gap: 4px;
  margin-top: 8px;
}
.mkt-card-order {
  flex: 1;
  display: flex;
  align-items: center;
  justify-content: center;
  width: 100%;
  height: 34px;
  background: #0F5132;
  color: #FFFFFF;
  font-weight: 700;
  font-size: 13px;
  border-radius: 8px;
  text-decoration: none;
}
.cm-empty {
  text-align: center;
  padding: 60px 24px;
  margin-top: 40px;
}
.cm-empty--icon {
  font-size: 48px;
  margin-bottom: 16px;
  display: inline-block;
}
.cm-empty--title {
  font-size: 18px;
  font-weight: 800;
  color: #13271C;
  margin: 0 0 8px;
}
.cm-empty--desc {
  color: #6B7F76;
  font-size: 13px;
  margin: 0 0 20px;
}
.cm-create-form {
  background: #FFFFFF;
  border: 1px solid #E6EDE9;
  border-radius: 14px;
  padding: 16px;
  margin-bottom: 12px;
}
.cm-create-form h3 {
  font-size: 16px;
  font-weight: 800;
  color: #13271C;
  margin: 0 0 12px;
}
.cm-create-form .va-input {
  width: 100%;
  padding: 10px;
  border: 1px solid #D6DEDA;
  border-radius: 12px;
  background: #FFFFFF;
  color: #13271C;
  font-size: 14px;
  font-family: inherit;
  box-sizing: border-box;
}
.cm-create-form .cm-input:focus {
  outline: none;
  border-color: #0F5132;
  box-shadow: 0 0 0 3px rgba(15, 81, 42, 0.1);
}
.cm-create-form textarea {
  min-height: 100px;
  resize: vertical;
}
.cm-create-form .cm-checkbox-group {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-top: 12px;
}
.cm-create-form .cm-checkbox {
  width: 18px;
  height: 18px;
  border: 1px solid #D6DEDA;
  border-radius: 4px;
  background: #FFFFFF;
  cursor: pointer;
  appearance: none;
}
.cm-create-form .cm-checkbox:checked {
  background: #0F5132;
  border-color: #0F5132;
}
.cm-create-btn {
  width: 100%;
  padding: 12px;
  border: none;
  border-radius: 12px;
  background: #0F5132;
  color: #FFFFFF;
  font-size: 15px;
  font-weight: 700;
  cursor: pointer;
  margin-top: 16px;
}
.cm-create-btn:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}
.cm-create-close {
  display: flex;
  justify-content: flex-end;
  margin-bottom: 12px;
}
.cm-create-close button {
  background: none;
  border: none;
  color: #7C948A;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
}
.cm-toast {
  position: fixed;
  bottom: 100px;
  left: 50%;
  transform: translateX(-50%);
  background: rgba(15, 43, 29, 0.9);
  color: #FFFFFF;
  padding: 10px 16px;
  border-radius: 12px;
  font-size: 13px;
  z-index: 1000;
  display: none;
}
</style>
</head>
<body>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>

<div class="cm-topstack" style="position:fixed;top:0;left:0;right:0;z-index:40;">
  <header class="cm-header">
    <div class="cm-header__left">
      <svg class="cm-header__back" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" onclick="location.href='dashboard.php'" style="cursor:pointer"><path d="M19 12H5M11 6l-6 6 6 6"/></svg>
      <h1 class="cm-header__title">Community</h1>
    </div>
    <a class="mkt-store-head__cart" href="cart.php" aria-label="My cart"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="9" cy="21" r="1.6"/><circle cx="18" cy="21" r="1.6"/><path d="M2 3h3l2.6 12.4a1.5 1.5 0 0 0 1.5 1.2h8.4a1.5 1.5 0 0 0 1.5-1.2L21 7H6"/></svg><span class="cm-cart-badge" hidden>0</span></a>
    <a class="mkt-store-head__sell" href="#" onclick="document.getElementById('createPostForm').scrollIntoView({behavior:'smooth'}); document.getElementById('createPostInput').focus(); return false;">Create Post</a>
  </header>
</div>

<nav class="mkt-tabs">
  <a class="mkt-tab is-active" href="#">For You</a>
  <a class="mkt-tab" href="#">Following</a>
  <a class="mkt-tab" href="#">Crops</a>
  <a class="mkt-tab" href="#">Market</a>
</nav>

<main class="cm-feed" id="cmFeed">
  <?php if ($msFeedRows): ?>
    <?php foreach ($msFeedRows as $msRow): ?>
    <article class="cm-card" id="mkt-product-card-<?= (int)$msRow['id'] ?>">
      <div class="cm-card__media">
        <?php if ((string)($msRow['image'] ?? '') !== ''): ?>
          <img class="cm-card__image" src="<?= vayuma_market_h($msRow['image']) ?>" alt="<?= vayuma_market_h($msRow['produce_name']) ?>" loading="lazy">
        <?php else: ?>
          <span class="cm-card__placeholder" aria-hidden="true"></span>
        <?php endif; ?>
        <?php if ((string)($msRow['location'] ?? '') !== ''): ?>
          <span class="cm-card__county"><?= vayuma_market_h($msRow['location']) ?></span>
        <?php endif; ?>
      </div>
      <div class="cm-card__body">
        <div class="cm-card__header">
          <span class="cm-card__verified"><?= ((string)$msRow['farmer_verification'] ?? '') === 'verified' ? 'Verified farmer' : '' ?></span>
          <span class="cm-card__price">KES <?= number_format((float)$msRow['price_per_unit'], 0) ?></span>
        </div>
        <a class="cm-card__title" href="produce_details.php?id=<?= (int)$msRow['id'] ?>"><?= vayuma_market_h($msRow['produce_name']) ?></a>
        <p class="cm-card__unit"><?= vayuma_market_h((string)$msRow['unit']) ?></p>
        <p class="cm-card__meta"><?= vayuma_market_h((string)$msRow['farmer_name']) ?> &middot; <?= vayuma_market_h((string)$msRow['location'] ?? '') ?></p>
      </div>
      <div class="cm-card__actions">
        <a class="mkt-card-order" href="#request-produce-<?= (int)$msRow['id']">Order / WhatsApp</a>
      </div>
    </article>
    <?php endforeach; ?>
  <?php else: ?>
    <div class="cm-empty">
      <div class="cm-empty--icon">🌱</div>
      <div class="cm-empty--title">No posts yet</div>
      <div class="cm-empty--desc">No community posts are currently available. Be the first to share what's happening on your farm.</div>
      <a href="#" class="cm-btn cm-btn--primary va-btn--sm" onclick="document.getElementById('createPostForm').scrollIntoView({behavior:'smooth'}); document.getElementById('createPostInput').focus(); return false;">Create your first post</a>
    </div>
  <?php endif; ?>
</main>

<div class="cm-create-form" id="createPostForm">
  <div class="cm-create-close">
    <button type="button" onclick="document.getElementById('createPostForm').style.display='none'" aria-label="Close">×</button>
  </div>
  <h3>Create Post</h3>
  <form id="createPostFormElem">
    <textarea id="createPostInput" class="cm-composer__input" placeholder="What's happening on your farm today?" rows="4" required></textarea>
    <div class="cm-create-form__chars" id="createPostChars">500 remaining</div>
    <div class="cm-create-form__checkbox-group">
      <input type="checkbox" id="createPostAgree" class="cm-checkbox" required>
      <label for="createPostAgree" style="font-size:12px;color:#6B7F76;">I confirm this post complies with VAYUMA community guidelines</label>
    </div>
    <button type="submit" class="cm-create-btn">Create Post</button>
  </form>
</div>

<div class="cm-toast" id="cmToast"></div>

<script>
(function() {
  'use strict';

  const feedEl = document.getElementById('cmFeed');
  const createPostForm = document.getElementById('createPostFormElem');
  const createPostInput = document.getElementById('createPostInput');
  const createPostChars = document.getElementById('createPostChars');
  const createPostBtn = createPostForm.querySelector('button[type="submit"]');
  const toastEl = document.getElementById('cmToast');

  // Character counter
  createPostInput.addEventListener('input', function() {
    const remaining = 500 - createPostInput.value.length;
    createPostChars.textContent = remaining + ' remaining';
    createPostBtn.disabled = createPostInput.value.length === 0 || createPostInput.value.length > 500;
  });

  // Create post
  createPostForm.addEventListener('submit', async function(e) {
    e.preventDefault();
    const text = createPostInput.value.trim();
    if (!text) return;

    createPostBtn.disabled = true;
    createPostBtn.textContent = 'Posting...';

    try {
      const response = await fetch('api/community/create_post.php', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': getCsrfToken()
        },
        credentials: 'same-origin',
        body: JSON.stringify({ title: '', body: text })
      });

      const result = await response.json();
      if (result.ok) {
        showToast('Post created!');
        createPostInput.value = '';
        createPostChars.textContent = '500 remaining';
        createPostBtn.disabled = true;
        location.reload();
      } else {
        showToast(result.error || 'Failed to create post');
      }
    } catch (err) {
      showToast('Connection error. Please try again.');
    } finally {
      createPostBtn.disabled = false;
      createPostBtn.textContent = 'Create Post';
    }
  });

  function getCsrfToken() {
    var m = document.querySelector('meta[name="csrf-token"]');
    return m ? m.getAttribute('content') || '' : '';
  }

  function showToast(msg) {
    toastEl.textContent = msg;
    toastEl.style.display = 'block';
    setTimeout(() => toastEl.style.display = 'none', 3000);
  }
})();
</script>
</body>
</html>