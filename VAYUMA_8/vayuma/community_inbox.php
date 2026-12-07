<?php
/**
 * VAYUMA — Community inquiry inbox (spec §3.4).
 *
 * Direct inquiries sent to a member land here with status tracking
 * (New / Replied / Closed). Replying posts a new inquiry back to the
 * sender and marks the original Replied; closing archives it. All writes
 * are CSRF-checked and ownership-scoped (recipient only).
 */
session_start();
require_once __DIR__ . '/includes/escape.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/roles.php';
require_once __DIR__ . '/lib/media_storage.php';
require_once __DIR__ . '/lib/farmer_dashboard.php';
require_once __DIR__ . '/lib/value_chain_community.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: login.php');
    exit;
}
$userId = (int)$_SESSION['user_id'];
$fdLang = ($current_language ?? 'en') === 'sw' ? 'sw' : 'en';
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $inboxAction = trim((string)($_POST['inbox_action'] ?? ''));
    $inquiryId = (int)($_POST['inquiry_id'] ?? 0);
    if (!vayuma_csrf_valid() || $inquiryId < 1) {
        $_SESSION['inbox_flash'] = 'error';
        header('Location: community_inbox.php');
        exit;
    }
    if ($inboxAction === 'close') {
        vayuma_vc_set_inquiry_status($conn, $inquiryId, $userId, 'closed');
        $_SESSION['inbox_flash'] = 'closed';
    } elseif ($inboxAction === 'reply') {
        $subject = mb_substr(trim((string)($_POST['subject'] ?? '')), 0, 160);
        $message = mb_substr(trim((string)($_POST['message'] ?? '')), 0, 2000);
        $target = 0; $postId = 0;
        try {
            $stmt = $conn->prepare('SELECT from_user_id, post_id, subject FROM community_inquiries WHERE id = ? AND to_user_id = ? LIMIT 1');
            if ($stmt) {
                $stmt->bind_param('ii', $inquiryId, $userId);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc() ?: null;
                $stmt->close();
                if (is_array($row)) {
                    $target = (int)$row['from_user_id'];
                    $postId = max(0, (int)($row['post_id'] ?? 0));
                    if ($subject === '') $subject = 'Re: ' . (string)($row['subject'] ?? '');
                }
            }
        } catch (Throwable $e) {
            $target = 0;
        }
        if ($target > 0 && $message !== '' && vayuma_vc_send_inquiry($conn, $userId, $target, $postId, $subject, $message)) {
            vayuma_vc_set_inquiry_status($conn, $inquiryId, $userId, 'replied');
            $_SESSION['inbox_flash'] = 'replied';
        } else {
            $_SESSION['inbox_flash'] = 'error';
        }
    }
    header('Location: community_inbox.php');
    exit;
}

$flash = (string)($_SESSION['inbox_flash'] ?? '');
unset($_SESSION['inbox_flash']);
$statusFilter = (string)($_GET['status'] ?? 'all');
if (!in_array($statusFilter, ['all', 'new', 'replied', 'closed'], true)) $statusFilter = 'all';
$inquiries = vayuma_vc_inquiries_for($conn, $userId, 50);
if ($statusFilter !== 'all') {
    $want = $statusFilter === 'new' ? 'sent' : $statusFilter;
    $inquiries = array_values(array_filter($inquiries, static fn($row) => (string)($row['status'] ?? 'sent') === $want));
}
$statusLabel = static function ($row) use ($fdLang): string {
    return match ((string)($row['status'] ?? 'sent')) {
        'replied' => vayuma_fd_tr('fd_vc_inbox_replied', $fdLang),
        'closed' => vayuma_fd_tr('fd_vc_inbox_closed', $fdLang),
        default => vayuma_fd_tr('fd_vc_inbox_new', $fdLang),
    };
};
?>
<!DOCTYPE html>
<html lang="<?= $h(vayuma_html_lang()) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= $h(vayuma_fd_tr('fd_vc_inbox', $fdLang)) ?> | VAYUMA TRIX</title>
<link rel="stylesheet" href="assets/css/farmer-dashboard.css?v=17">
<link rel="stylesheet" href="assets/css/community-media.css?v=3">
<link rel="stylesheet" href="assets/css/premium-craft.css?v=2">
</head>
<body>
<main class="vc-public-profile">
  <p><a href="farmer_community.php">← <?= $h(vayuma_fd_tr('fd_vc_feed_title', $fdLang)) ?></a></p>
  <h1><?= $h(vayuma_fd_tr('fd_vc_inbox', $fdLang)) ?></h1>
  <?php if ($flash === 'replied'): ?><p class="vc-inbox-status is-new"><?= $h(vayuma_fd_tr('fd_vc_inbox_replied', $fdLang)) ?></p><?php endif; ?>
  <?php if ($flash === 'closed'): ?><p class="vc-inbox-status"><?= $h(vayuma_fd_tr('fd_vc_inbox_closed', $fdLang)) ?></p><?php endif; ?>
  <?php if ($flash === 'error'): ?><p role="alert"><?= $h($fdLang === 'sw' ? 'Hitilafu imetokea. Jaribu tena.' : 'Something went wrong. Please try again.') ?></p><?php endif; ?>
  <form method="get" action="community_inbox.php" class="vc-filters">
    <label><?= $h(vayuma_fd_tr('fd_vc_inbox', $fdLang)) ?>
      <select name="status" class="vy-input vy-input--select" onchange="this.form.submit()">
        <option value="all"<?= $statusFilter === 'all' ? ' selected' : '' ?>><?= $h(vayuma_fd_tr('fd_vc_scope_all', $fdLang)) ?></option>
        <option value="new"<?= $statusFilter === 'new' ? ' selected' : '' ?>><?= $h(vayuma_fd_tr('fd_vc_inbox_new', $fdLang)) ?></option>
        <option value="replied"<?= $statusFilter === 'replied' ? ' selected' : '' ?>><?= $h(vayuma_fd_tr('fd_vc_inbox_replied', $fdLang)) ?></option>
        <option value="closed"<?= $statusFilter === 'closed' ? ' selected' : '' ?>><?= $h(vayuma_fd_tr('fd_vc_inbox_closed', $fdLang)) ?></option>
      </select>
    </label>
  </form>
  <?php if (!$inquiries): ?>
  <p><?= $h(vayuma_fd_tr('fd_vc_inbox_empty', $fdLang)) ?></p>
  <?php endif; ?>
  <?php foreach ($inquiries as $inquiry): ?>
  <article class="vc-inbox-row">
    <div class="vc-inbox-row__head">
      <?= vayuma_media_avatar_html((int)$inquiry['from_user_id'], $inquiry['sender_avatar'] ?? null, (string)($inquiry['sender_name'] ?? 'Member'), $userId, 'vc-avatar vc-avatar--sm') ?>
      <strong><a href="profile.php?id=<?= (int)$inquiry['from_user_id'] ?>"><?= $h((string)($inquiry['sender_name'] ?? 'Member')) ?></a></strong>
      <?= vayuma_vc_render_role_pill((string)($inquiry['sender_role'] ?? ''), $fdLang) ?>
      <span class="vc-inbox-status<?= ($inquiry['status'] ?? '') === 'sent' ? ' is-new' : '' ?>"><?= $h($statusLabel($inquiry)) ?></span>
      <time><?= $h((string)($inquiry['created_at'] ?? '')) ?></time>
    </div>
    <strong><?= $h((string)$inquiry['subject']) ?></strong>
    <p><?= $h((string)$inquiry['message']) ?></p>
    <?php if (($inquiry['status'] ?? 'sent') !== 'closed'): ?>
    <details><summary class="vy-text-cta"><?= $h(vayuma_fd_tr('fd_vc_inbox_reply', $fdLang)) ?></summary>
      <form method="post" action="community_inbox.php" class="comm-form">
        <?= vayuma_csrf_field() ?>
        <input type="hidden" name="inbox_action" value="reply">
        <input type="hidden" name="inquiry_id" value="<?= (int)$inquiry['id'] ?>">
        <label><?= $h(vayuma_fd_tr('fd_vc_inquiry_subject', $fdLang)) ?><input type="text" name="subject" maxlength="160" class="vy-input" value="<?= $h('Re: ' . (string)$inquiry['subject']) ?>"></label>
        <label><?= $h(vayuma_fd_tr('fd_vc_inquiry_message', $fdLang)) ?><textarea name="message" rows="3" maxlength="2000" required class="vy-input"></textarea></label>
        <button type="submit" class="va-btn va-btn--primary va-btn--sm"><?= $h(vayuma_fd_tr('fd_vc_inbox_reply', $fdLang)) ?></button>
      </form>
    </details>
    <form method="post" action="community_inbox.php">
      <?= vayuma_csrf_field() ?>
      <input type="hidden" name="inbox_action" value="close">
      <input type="hidden" name="inquiry_id" value="<?= (int)$inquiry['id'] ?>">
      <button type="submit" class="va-btn va-btn--outline va-btn--sm"><?= $h(vayuma_fd_tr('fd_vc_inbox_close', $fdLang)) ?></button>
    </form>
    <?php endif; ?>
  </article>
  <?php endforeach; ?>
</main>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
</body>
</html>
