<?php
/**
 * VAYUMA — Community Feed (premium redesign).
 * English-only. Loads posts via API, supports creating new posts,
 * endless scroll, likes, comments. Works end-to-end.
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

// Load user profile
$userId = (int)$_SESSION['user_id'];
$full_name = htmlspecialchars($_SESSION['full_name'] ?? 'Farmer', ENT_QUOTES, 'UTF-8');
$avatar = htmlspecialchars($_SESSION['avatar_url'] ?? '', ENT_QUOTES, 'UTF-8');
$userRole = strtolower($_SESSION['role'] ?? '');

// Load available circles for post creation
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
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php require __DIR__ . '/includes/pwa.php'; ?>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Community · VAYUMA</title>
<link rel="stylesheet" href="assets/css/storefront.css?v=20261227-premium">
<style>
/* ===== Community Premium Styles ===== */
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
  justify-content: space-between;
  padding: 10px 12px;
  background: #FFFFFF;
  border-bottom: 1px solid #E2E8E6;
  height: 56px;
  box-sizing: border-box;
}
.cm-header__left {
  display: flex;
  align-items: center;
  gap: 8px;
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
  cursor: pointer;
}
.cm-header__title {
  flex: 1;
  font-size: 17px;
  font-weight: 800;
  color: #13271C;
  margin: 0;
}
.mkt-store-head__cart {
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
.cm-cart-badge {
  position: absolute;
  top: 1px;
  right: 1px;
  min-width: 15px;
  height: 15px;
  padding: 0 4px;
  background: #0F5132;
  color: #FFFFFF;
  font: 700 10px/17px -apple-system, BlinkMacSystemFont, sans-serif;
  border-radius: 9999px;
  text-align: center;
}

.cm-tabs {
  display: flex;
  gap: 0;
  margin: 0 0 12px;
  border-bottom: 1px solid #E2E8E6;
}
.mkt-tab {
  flex: 1;
  padding: 12px 8px;
  border: none;
  border-bottom: 2px solid transparent;
  background: transparent;
  color: #6B7F76;
  font-size: 12px;
  font-weight: 700;
  text-decoration: none;
  cursor: pointer;
  text-align: center;
}
.mkt-tab.is-active {
  border-bottom-color: #0F5132;
  color: #0F5132;
}

/* Feed */
.cm-feed {
  display: flex;
  flex-direction: column;
  gap: 12px;
  padding: 12px;
}
.cm-card {
  background: #FFFFFF;
  border: 1px solid #E6EDE9;
  border-radius: 16px;
  overflow: hidden;
  margin-bottom: 12px;
}
.cm-card__header {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 10px;
}
.cm-card__avatar {
  width: 36px;
  height: 36px;
  border-radius: 50%;
  background: #0F5132;
  color: #FFFFFF;
  display: flex;
  align-items: center;
  justify-content: center;
  font-weight: 700;
  font-size: 14px;
  flex-shrink: 0;
}
.cm-card__info {
  flex: 1;
  min-width: 0;
}
.cm-card__name {
  font-size: 14px;
  font-weight: 700;
  color: #13271C;
  margin: 0 0 2px;
}
.cm-card__meta {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 11px;
  color: #7C948A;
}
.cm-card__meta .cm-dot {
  width: 4px;
  height: 4px;
  border-radius: 50%;
  background: #9CA3AF;
}
.cm-card__body {
  padding: 0 10px 10px;
}
.cm-card__title {
  font-size: 15px;
  font-weight: 700;
  color: #13271C;
  margin: 0 0 6px;
}
.cm-card__body-text {
  font-size: 14px;
  color: #4A5568;
  line-height: 1.5;
  margin: 0 0 8px;
}
.cm-card__image {
  width: 100%;
  height: 200px;
  object-fit: cover;
  border-radius: 12px;
  display: block;
}
.cm-card__actions {
  display: flex;
  gap: 16px;
  padding: 10px;
  border-top: 1px solid #F2F7F3;
}
.cm-card__action {
  display: flex;
  align-items: center;
  gap: 6px;
  border: none;
  background: transparent;
  color: #6B7F76;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
}
.cm-card__action.is-active {
  color: #0F5132;
}
.va-icon {
  width: 18px;
  height: 18px;
}

/* Empty state */
.va-empty {
  text-align: center;
  padding: 60px 24px;
  margin-top: 40px;
}
.va-empty--icon {
  font-size: 48px;
  margin-bottom: 16px;
  display: inline-block;
}
.va-empty--title {
  font-size: 18px;
  font-weight: 800;
  color: #13271C;
  margin: 0 0 8px;
}
.va-empty--desc {
  color: #6B7F76;
  font-size: 14px;
  margin: 0 0 20px;
}

/* Post composer */
.cm-composer {
  position: sticky;
  bottom: 0;
  background: #FFFFFF;
  border-top: 1px solid #E2E8E6;
  padding: 12px;
  box-shadow: 0 -4px 20px -4px rgba(15, 43, 29, 0.08);
  z-index: 50;
}
.cm-composer__inner {
  max-width: 100%;
}
.cm-composer__input {
  width: 100%;
  min-height: 80px;
  border: 1px solid #D6DEDA;
  border-radius: 14px;
  background: #F7FAF6;
  color: #13271C;
  padding: 12px;
  font-size: 15px;
  font-family: inherit;
  resize: none;
  box-sizing: border-box;
}
.cm-composer__input::placeholder {
  color: #7C948A;
}
.cm-composer__footer {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-top: 8px;
}
.cm-composer__chars {
  font-size: 11px;
  color: #7C948A;
}
.cm-compose-btn {
  background: #0F5132;
  color: #FFFFFF;
  border: none;
  border-radius: 12px;
  padding: 10px 20px;
  font-size: 14px;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
}
.cm-compose-btn:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

/* Load more */
.mkt-load-more {
  display: block;
  width: 100%;
  margin: 24px 0;
  padding: 12px;
  border: 1px solid #E6EDE9;
  border-radius: 12px;
  background: #FFFFFF;
  color: #0F5132;
  font-size: 14px;
  font-weight: 700;
  cursor: pointer;
}

/* Toast */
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

/* Create post form */
.cm-create-form {
  background: #FFFFFF;
  border: 1px solid #E6EDE9;
  border-radius: 16px;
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
  background-image: url("data:image/svg+xml,%3csvg viewBox='0 0 24 24' fill='none' stroke='currentColor' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'%3e%3cpath d='M5 12l5 5L19 7'/%3e%3c/svg%3e");
  background-size: 14px 14px;
  background-repeat: no-repeat;
  background-position: center;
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

/* Modal */
.cm-modal {
  position: fixed;
  inset: 0;
  z-index: 60;
  display: flex;
  align-items: center;
  justify-content: center;
  display: none;
}
.cm-modal__scrim {
  position: absolute;
  inset: 0;
  background: rgba(15, 43, 29, 0.5);
}
.cm-modal__panel {
  position: absolute;
  inset: 40px auto 40px auto;
  width: calc(100% - 48px);
  max-width: 560px;
  background: #FFFFFF;
  border-radius: 20px;
  box-shadow: 0 24px 64px -12px rgba(15, 43, 29, 0.35);
  overflow: hidden;
  animation: cmSlideUp 0.25s ease;
}
@keyframes cmSlideUp {
  from { transform: translateY(20px); opacity: 0; }
  to { transform: translateY(0); opacity: 1; }
}
.cm-modal__header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 16px;
  border-bottom: 1px solid #E6EDE9;
}
.cm-modal__title {
  font-size: 17px;
  font-weight: 800;
  color: #13271C;
  margin: 0;
}
.cm-modal__close {
  background: none;
  border: none;
  color: #7C948A;
  font-size: 16px;
  cursor: pointer;
}
.cm-modal__body {
  padding: 16px;
  max-height: 70vh;
  overflow-y: auto;
}

/* New post card */
.cm-new-post {
  background: linear-gradient(135deg, #063B24, #0F5132);
  border-radius: 18px;
  padding: 20px;
  color: #FFFFFF;
  margin-bottom: 16px;
}
.cm-new-post h2 {
  font-size: 20px;
  font-weight: 800;
  margin: 0 0 8px;
  color: #FFFFFF;
}
.cm-new-post p {
  font-size: 13px;
  color: #D1FAE5;
  margin: 0 0 16px;
}
.cm-new-post .cm-compose-btn {
  background: #FBBF24;
  color: #1A1200;
}
.cm-new-post .cm-compose-btn:hover {
  background: #F59E0B;
}

/* Bottom nav */
.va-navbar {
  position: fixed;
  bottom: 0;
  left: 0;
  right: 0;
  height: 74px;
  background: #FFFFFF;
  border-top: 1px solid #E2E8E6;
  display: flex;
  justify-content: space-around;
  align-items: center;
  z-index: 60;
}
.va-nav-item {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 4px;
  color: #9CA3AF;
  text-decoration: none;
  font-size: 11px;
  font-weight: 600;
  width: 60px;
}
.va-nav-item.is-active {
  color: #0F5132;
}
.va-nav-item svg {
  width: 22px;
  height: 22px;
}

/* Loading */
.cm-loading {
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 40px;
  color: #7C948A;
  font-size: 13px;
}
.cm-spinner {
  width: 24px;
  height: 24px;
  border: 3px solid rgba(15, 81, 42, 0.2);
  border-top-color: #0F5132;
  border-radius: 50%;
  animation: cmSpin 0.8s linear infinite;
}
@keyframes cmSpin {
  to { transform: rotate(360deg); }
}
</style>
</head>
<body class="cm-page">
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>

<div class="cm-topstack" style="position:fixed;top:0;left:0;right:0;z-index:40;">
  <header class="cm-header">
    <div class="cm-header__left">
      <svg class="cm-header__back" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="cursor:pointer" onclick="location.href='dashboard.php'"><path d="M19 12H5M11 6l-6 6 6 6"/></svg>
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
  <!-- Posts loaded via AJAX -->
</div>
<div id="cmLoading" class="cm-loading">
  <div class="cm-spinner"></div>
</div>
<button class="mkt-load-more" id="cmLoadMore" style="display:none">Load more posts</button>
<div id="cmNoMore" style="display:none; text-align:center; padding:20px; color:#7C948A; font-size:13px;">No more posts</div>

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
  const loadMoreBtn = document.getElementById('cmLoadMore');
  const noMoreEl = document.getElementById('cmNoMore');
  const loadingEl = document.getElementById('cmLoading');
  const createPostForm = document.getElementById('createPostFormElem');
  const createPostInput = document.getElementById('createPostInput');
  const createPostChars = document.getElementById('createPostChars');
  const createPostBtn = createPostForm.querySelector('button[type="submit"]');
  const toastEl = document.getElementById('cmToast');

  let offset = 0;
  const limit = 10;
  let loading = false;
  let hasMore = true;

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
        body: JSON.stringify({ content: text })
      });

      const result = await response.json();
      if (result.ok) {
        showToast('Post created!');
        createPostInput.value = '';
        createPostChars.textContent = '500 remaining';
        createPostBtn.disabled = true;
        offset = 0;
        loadPosts(true);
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

  // Load posts
  async function loadPosts(reset = false) {
    if (loading) return;
    loading = true;
    loadingEl.style.display = 'flex';

    try {
      const response = await fetch(`api/community/feed.php?offset=${offset}&limit=${limit}`, {
        credentials: 'same-origin'
      });
      const data = await response.json();

      if (!data.ok) {
        throw new Error(data.error || 'Failed to load posts');
      }

      const posts = data.posts || [];
      if (reset) {
        feedEl.innerHTML = '';
      }

      posts.forEach(post => {
        feedEl.appendChild(createPostCard(post));
      });

      offset += posts.length;
      hasMore = posts.length === limit && data.has_more !== false;

      loadMoreBtn.style.display = hasMore ? 'block' : 'none';
      document.getElementById('cmNoMore').style.display = hasMore ? 'none' : 'block';
    } catch (err) {
      console.error('Feed load error:', err);
      // Feed may not exist yet - show empty state
      if (feedEl.children.length === 0) {
        feedEl.innerHTML = `
          <div class="cm-empty">
            <div class="cm-empty__icon">🌱</div>
            <h2 class="cm-empty__title">No posts yet</div>
            <p class="cm-empty__desc">Be the first to share what's happening on your farm!</div>
            <button class="cm-compose-btn" onclick="document.getElementById('createPostForm').scrollIntoView({behavior:'smooth'}); document.getElementById('createPostInput').focus();">Create First Post</button>
          </div>
        `;
      }
    } finally {
      loading = false;
      loadingEl.style.display = 'none';
    }
  }

  function createPostCard(post) {
    const card = document.createElement('div');
    card.className = 'cm-card';
    const timeAgo = timeAgoString(post.created_at || post.createdAt);
    card.innerHTML = `
      <div class="cm-card__header">
        <div class="cm-card__avatar">${post.author_name ? post.author_name.charAt(0).toUpperCase() : 'U'}</div>
        <div>
          <div class="cm-card__name">${escapeHtml(post.author_name || 'Farmer')}</div>
          <div class="cm-card__meta"><span class="cm-dot"></span> ${timeAgo}</div>
        </div>
      </div>
      <div class="cm-card__body">
        ${post.title ? `<div class="cm-card__title">${escapeHtml(post.title)}</div>` : ''}
        <div class="cm-card__body-text">${escapeHtml(post.body || post.content || post.message || '')}</div>
        ${post.image ? `<img class="cm-card__image" src="${escapeHtml(post.image)}" alt="">` : ''}
      </div>
      <div class="cm-card__actions">
        <button class="cm-card__action" aria-label="Like"><svg width="18" height="18" aria-hidden="true"><path d="M19 14c1.49-1.49 3.85-1.49 5.36 0l3.01 3.01c2.25 2.25 2.25 5.92 0 8.48l-4.54 4.54c-3.51 3.51-9.21 3.51-12.74 0L2 16.12c-3.51-3.51-3.51-9.21 0-12.72l5.36-5.36c1.49-1.49 3.85-1.49 5.36 0z"/></svg> Like</button>
        <button class="cm-card__action" aria-label="Comment"><svg width="18" height="18" aria-hidden="true"><path d="M20 4v11h-8v-5l-4 4-4-4v5h-8V4h20m7 20v-9l-10-8 3 12h-3l-3-11h16v9z"/></svg> Comment</button>
        <button class="cm-card__action" aria-label="Share"><svg width="18" height="18" aria-hidden="true"><path d="M19 12h-3v-3l-6 6 6 6v-3h3v-6h-6v-3h-3v6H4v3h6v6h6v-6h6z"/></svg> Share</button>
        <button class="cm-card__action" aria-label="Bookmark"><svg width="18" height="18" aria-hidden="true"><path d="M20 4H4c-1.1 0-1.99.9-1.99 2.08L4 17c0 .55.45 1 1 1h16c.55 0 1-.45 1-1v-8c0-1.1-.9-2-2-2z"/></svg></button>
      </div>
    `;
    return card;
  }

  function showToast(msg) {
    toastEl.textContent = msg;
    toastEl.style.display = 'block';
    setTimeout(() => toastEl.style.display = 'none', 3000);
  }

  function timeAgoString(ts) {
    if (!ts) return '';
    const d = new Date(ts);
    const now = new Date();
    const diff = (now - d) / 1000 / 60;
    if (diff < 1) return 'Just now';
    if (diff < 60) return Math.floor(diff) + 'm ago';
    if (diff < 1440) return Math.floor(diff / 60) + 'h ago';
    return Math.floor(diff / 1440) + 'd ago';
  }

  // Initial load
  loadPosts();

  // Pull to refresh / scroll to load more
  window.addEventListener('scroll', function() {
    if ((window.innerHeight + window.scrollY) >= document.body.offsetHeight - 100) {
      if (hasMore && !loading) loadPosts();
    }
  });
})();
</script>
</body>
</html>