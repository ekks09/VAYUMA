<?php
/**
 * POST: remove one extra listing photo (mp_listing_images row + file).
 * Owner-only; the cover image (produce_listings.image) is never touched here.
 */
session_start();
require_once __DIR__ . '/../includes/escape.php';
require_once __DIR__ . '/../includes/language.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../config/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: ../login.php');
    exit;
}
$userId = (int)$_SESSION['user_id'];
$photoId = (int)($_POST['photo_id'] ?? 0);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !vayuma_csrf_valid() || $photoId < 1) {
    $_SESSION['produce_listing_notice'] = 'Your session expired. Please try again.';
    $_SESSION['produce_listing_success'] = false;
    header('Location: ../my_produce.php');
    exit;
}

$removed = false;
try {
    $stmt = $conn->prepare(
        "SELECT li.id, li.image_url, li.listing_id
         FROM mp_listing_images li
         JOIN produce_listings pl ON pl.id = li.listing_id
         WHERE li.id = ? AND pl.farmer_id = ?
         LIMIT 1"
    );
    if ($stmt) {
        $stmt->bind_param('ii', $photoId, $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row) {
            $del = $conn->prepare('DELETE FROM mp_listing_images WHERE id = ?');
            if ($del) {
                $del->bind_param('i', $photoId);
                $del->execute();
                $del->close();
                $removed = true;
            }
            $rel = (string)($row['image_url'] ?? '');
            if ($rel !== '' && strpos($rel, 'uploads/produce/') === 0 && strpos($rel, '..') === false) {
                $abs = dirname(__DIR__) . '/' . $rel;
                if (is_file($abs)) { @unlink($abs); }
            }
        }
    }
} catch (Throwable $e) {
    error_log('VAYUMA remove listing photo failed: ' . $e->getMessage());
}

$_SESSION['produce_listing_notice'] = $removed ? 'Photo removed.' : 'That photo could not be removed.';
$_SESSION['produce_listing_success'] = $removed;
header('Location: ../my_produce.php');
exit;
