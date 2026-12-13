<?php
/** POST: create/update the seller shop profile (spec §7.6/§7.8 pre-step). */
session_start();
require_once __DIR__ . '/../../lib/market_api.php';
vayuma_mp_method('POST');
vayuma_mp_require_csrf();
$uid = vayuma_mp_require_user();
$input = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($input)) $input = $_POST;
$shop = mb_substr(trim((string)($input['shop_name'] ?? '')), 0, 120);
$phone = vayuma_mo_phone((string)($input['phone'] ?? ''));
$whatsapp = trim((string)($input['whatsapp'] ?? '')) !== '' ? vayuma_mo_phone((string)$input['whatsapp']) : $phone;
$county = mb_substr(trim((string)($input['county'] ?? '')), 0, 60);
$town = mb_substr(trim((string)($input['town'] ?? '')), 0, 80);
$bio = mb_substr(trim((string)($input['bio'] ?? '')), 0, 500);
if ($shop === '' || $phone === null || $county === '') vayuma_mp_fail('validation', 'Shop name, a valid Kenyan phone and county are required.', 422);
$stmt = $conn->prepare('INSERT INTO mp_seller_profiles (user_id, shop_name, bio, phone, whatsapp, county, town)
    VALUES (?,?,?,?,?,?,?)
    ON DUPLICATE KEY UPDATE shop_name = VALUES(shop_name), bio = VALUES(bio), phone = VALUES(phone), whatsapp = VALUES(whatsapp), county = VALUES(county), town = VALUES(town)');
$stmt->bind_param('issssss', $uid, $shop, $bio, $phone, $whatsapp, $county, $town);
$stmt->execute();
$stmt->close();
vayuma_mp_json(true, ['saved' => true, 'shop_name' => $shop]);
