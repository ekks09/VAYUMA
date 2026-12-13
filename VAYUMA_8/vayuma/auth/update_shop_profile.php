<?php
/**
 * POST: create/update the seller shop profile (mp_seller_profiles, spec §7.6).
 * Form endpoint for my_produce.php's Shop Profile card — same upsert as
 * api/market/seller_save.php but page-POST with the shared CSRF token, so the
 * shop name, phone, WhatsApp, county, town and bio work without JavaScript.
 */
session_start();
require_once __DIR__ . '/../includes/escape.php';
require_once __DIR__ . '/../includes/language.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/market_orders.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: ../login.php');
    exit;
}
$userId = (int)$_SESSION['user_id'];
$notice = 'Your shop profile was saved.';
$success = true;

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !vayuma_csrf_valid()) {
    $notice = 'Your session expired. Please try again.';
    $success = false;
} else {
    $shop = mb_substr(trim((string)($_POST['shop_name'] ?? '')), 0, 120);
    $phone = vayuma_mo_phone((string)($_POST['phone'] ?? ''));
    $whatsapp = trim((string)($_POST['whatsapp'] ?? '')) !== '' ? vayuma_mo_phone((string)$_POST['whatsapp']) : $phone;
    $county = mb_substr(trim((string)($_POST['county'] ?? '')), 0, 60);
    $town = mb_substr(trim((string)($_POST['town'] ?? '')), 0, 80);
    $bio = mb_substr(trim((string)($_POST['bio'] ?? '')), 0, 500);
    if ($shop === '' || $phone === null || $county === '') {
        $notice = 'Shop name, a valid Kenyan phone and county are required.';
        $success = false;
    } else {
        try {
            $stmt = $conn->prepare('INSERT INTO mp_seller_profiles (user_id, shop_name, bio, phone, whatsapp, county, town)
                VALUES (?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE shop_name = VALUES(shop_name), bio = VALUES(bio), phone = VALUES(phone),
                    whatsapp = VALUES(whatsapp), county = VALUES(county), town = VALUES(town)');
            if (!$stmt) {
                throw new RuntimeException('shop profile table missing');
            }
            $stmt->bind_param('issssss', $userId, $shop, $bio, $phone, $whatsapp, $county, $town);
            $stmt->execute();
            $stmt->close();
        } catch (Throwable $e) {
            $notice = 'Shop profile storage is missing — run Admin > Database Setup (Apply Database Setup), then try again.';
            $success = false;
        }
    }
}

$_SESSION['produce_listing_notice'] = $notice;
$_SESSION['produce_listing_success'] = $success;
header('Location: ../my_produce.php#shop');
exit;
