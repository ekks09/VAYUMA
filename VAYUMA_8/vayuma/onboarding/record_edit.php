<?php
/** Staff Access: full preview + edit for one onboarding record.
 *  Everything staff captured is visible here and editable, with a complete
 *  audit trail of who changed what. */
session_start();
header('Cache-Control: private, no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/language.php';
require_once __DIR__ . '/../includes/onboarding_config.php';
require_once __DIR__ . '/../includes/onboarding_policy.php';
require_once __DIR__ . '/../includes/onboarding_location.php';
require_once __DIR__ . '/../includes/staff_colors.php';
require_once __DIR__ . '/../includes/onboarding_session_gate.php';
require_once __DIR__ . '/../includes/farm_setup_catalogue.php';
$staffId = vayuma_onboarding_session_gate($conn);
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$sw = vayuma_lang_is_sw();
$tr = static fn($en, $kiswahili) => $sw ? $kiswahili : $en;
$notice = (string)($_SESSION['onboarding_notice'] ?? ''); unset($_SESSION['onboarding_notice']);
$error = (string)($_SESSION['onboarding_error'] ?? ''); unset($_SESSION['onboarding_error']);
$idText = (string)($_GET['id'] ?? '');
if (!ctype_digit($idText) || (int)$idText < 1) { header('Location: ../onboarding.php#records'); exit; }
$recordId = (int)$idText;
$record = null; $events = []; $eventsAvailable = true;
try {
    $stmt = $conn->prepare('SELECT r.*, u.full_name AS staff_name FROM onboarding_records r LEFT JOIN users u ON u.id=r.onboarded_by_user_id WHERE r.id=? LIMIT 1');
    if (!$stmt) throw new RuntimeException('Record unavailable');
    $stmt->bind_param('i', $recordId);
    $stmt->execute();
    $record = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
} catch (Throwable $e) { error_log('VAYUMA record preview unavailable.'); }
if (!$record) { header('Location: ../onboarding.php#records'); exit; }
try {
    $stmt = $conn->prepare('SELECT e.action, e.detail, e.created_at, u.full_name AS actor_name FROM onboarding_record_events e LEFT JOIN users u ON u.id=e.actor_user_id WHERE e.record_id=? ORDER BY e.id DESC LIMIT 30');
    if ($stmt) {
        $stmt->bind_param('i', $recordId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($res && ($row = $res->fetch_assoc())) $events[] = $row;
        $stmt->close();
    }
} catch (Throwable $e) { $eventsAvailable = false; }
$counties = [];
try {
    if (vayuma_schema_has_table($conn, 'administrative_units')) {
        $countyResult = $conn->query("SELECT name FROM administrative_units WHERE unit_type='county' ORDER BY name");
        if ($countyResult) while ($row = $countyResult->fetch_assoc()) $counties[] = (string)$row['name'];
    }
} catch (Throwable $e) { $counties = []; }
if (!$counties) $counties = vayuma_kenya_counties_static();
$idValue = trim((string)($record['farmer_id'] ?? ''));
$pt = vayuma_onboarding_best_point($record);
$actionLabels = [
    'edit' => $tr('Edited details', 'Alihariri taarifa'),
    'reset_claim' => $tr('Reset claim attempts', 'Alifungua majaribio ya kuunganisha'),
    'update_farmer_id' => $tr('Corrected farmer ID', 'Alirekebisha kitambulisho'),
    'create' => $tr('Record created', 'Rekodi imeundwa'),
    'claim' => $tr('Account claimed', 'Akaunti imeunganishwa'),
];
?><!doctype html><html lang="<?= $h($current_language) ?>"><head><?php require __DIR__ . '/../includes/pwa.php'; ?><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover"><title><?= $h($tr('Record preview', 'Hakiki rekodi')) ?> | VAYUMA TRIX</title><link rel="stylesheet" href="../frontend/css/tokens.css?v=20261130-premium"><link rel="stylesheet" href="../frontend/css/onboarding.css?v=19"><link rel="stylesheet" href="../frontend/css/staff-workspace.css?v=1"></head><body>
<?php vayuma_language_selector(); ?>
<main class="onboard vy-acc">
<header class="onboard-header onboard-header--workspace"><div><span class="onboard-eyebrow">VAYUMA TRIX · STAFF ACCESS</span><h1><?= $h($tr('Record preview', 'Hakiki rekodi')) ?></h1><p><?= $h($tr('Everything captured for this person, with a full edit and audit trail.', 'Kilichonaswa kwa mhusika huyu, pamoja na uhariri kamili na historia ya mabadiliko.')) ?></p></div></header>
<nav class="vy-acc-crumbs" aria-label="<?= $h($tr('Staff Access', 'Ufikiaji wa wafanyakazi')) ?>"><a href="../onboarding.php"><?= $h($tr('Onboarding workspace', 'Eneo la usajili')) ?></a><span aria-hidden="true">›</span><a href="../onboarding.php#records"><?= $h($tr('Records', 'Rekodi')) ?></a><span aria-hidden="true">›</span><span aria-current="page"><?= $h($record['full_name']) ?></span></nav>
<?php if ($notice): ?><p class="onboard-notice" role="status"><?= $h($notice) ?></p><?php endif; ?>
<?php if ($error): ?><p class="onboard-error" role="alert"><?= $h($error) ?></p><?php endif; ?>

<section class="vy-rec-hero"><span class="vy-staff-dot" style="background:<?= $h(vayuma_staff_color_hex((int)($record['onboarded_by_user_id'] ?? 0))) ?>" aria-hidden="true"></span><h1><?= $h($record['full_name']) ?></h1><span class="vy-claim-chip<?= ($record['claimed_by_user_id'] ?? null) !== null ? ' is-claimed' : '' ?>"><?= $h(($record['claimed_by_user_id'] ?? null) !== null ? $tr('Claimed', 'Imeunganishwa') : $tr('Not claimed', 'Haijaunganishwa')) ?></span><div class="vy-rec-meta"><?= $h($tr('Recorded by', 'Ameandika')) ?> <?= $h($record['staff_name'] ?: $tr('Staff member', 'Mfanyakazi')) ?> · <?= $h($record['created_at'] ?? '') ?><?php if (!empty($record['updated_at'])): ?> · <?= $h($tr('Updated', 'Imehaririwa')) ?> <?= $h($record['updated_at']) ?><?php endif; ?></div></section>

<section class="onboard-card"><h2><?= $h($tr('Captured details', 'Taarifa zilizonaswa')) ?></h2>
<div class="vy-rec-grid">
<div><strong><?= $h($tr('Phone', 'Simu')) ?></strong><span><?= $h($record['phone_identity'] ?? '—') ?></span></div>
<div><strong><?= $h($tr('Stakeholder category', 'Aina ya mdau')) ?></strong><span><?= $h(ucwords(str_replace('_', ' ', (string)($record['stakeholder_role'] ?? '')))) ?></span></div>
<div><strong><?= $h($tr('County', 'Kaunti')) ?></strong><span><?= $h($record['county'] ?? '—') ?></span></div>
<div><strong><?= $h($tr('Sub-county', 'Wilaya ndogo')) ?></strong><span><?= $h(!empty($record['sub_county']) ? $record['sub_county'] : '—') ?></span></div>
<div><strong><?= $h($tr('Ward', 'Wadi')) ?></strong><span><?= $h(!empty($record['ward']) ? $record['ward'] : '—') ?></span></div>
<div><strong><?= $h($tr('Weather point', 'Eneo la hali ya hewa')) ?></strong><span><?= $pt !== null ? $h(round($pt['lat'], 4) . ', ' . round($pt['lon'], 4) . ' (' . $pt['level'] . ')') : '—' ?></span></div>
<div><strong><?= $h($tr('Village or farm location', 'Kijiji au eneo la shamba')) ?></strong><span><?= $h($record['farmer_location'] ?? '—') ?></span></div>
<div><strong><?= $h($tr('Primary crops or livestock', 'Mazao au mifugo mikuu')) ?></strong><span><?= $h($record['activity'] ?? '—') ?></span></div>
<div><strong><?= $h($tr('Farm size & unit', 'Ukubwa na kipimo')) ?></strong><span><?= $h((($record['farm_size'] ?? '') !== '' && $record['farm_size'] !== null) ? $record['farm_size'] . ' ' . ($record['farm_size_unit'] ?? '') : '—') ?></span></div>
<div><strong><?= $h($tr('Preferred language', 'Lugha inayopendelewa')) ?></strong><span><?= $h($record['preferred_language'] ?? '—') ?></span></div>
<div><strong><?= $h($tr('National ID number', 'Nambari ya kitambulisho')) ?></strong><span><?= $idValue !== '' ? $h('••••' . substr($idValue, -4)) : '—' ?></span></div>
<div><strong><?= $h($tr('Claimed by account', 'Imunganishwa na akaunti')) ?></strong><span><?= ($record['claimed_by_user_id'] ?? null) !== null ? '#' . (int)$record['claimed_by_user_id'] : '—' ?></span></div>
</div>
<?php if (($record['claimed_by_user_id'] ?? null) === null && vayuma_onboarding_claim_enabled() && ($record['stakeholder_role'] ?? '') === 'farmer'): ?><div class="onboard-record-actions"><form method="post" action="record_update.php"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="reset_claim"><input type="hidden" name="record_id" value="<?= $recordId ?>"><button type="submit"><?= $h($tr('Reset claim attempts', 'Fungua majaribio ya kuunganisha')) ?></button></form><details><summary><?= $h($tr('Add or correct farmer ID', 'Ongeza au rekebisha kitambulisho')) ?></summary><form method="post" action="record_update.php"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="update_farmer_id"><input type="hidden" name="record_id" value="<?= $recordId ?>"><label><?= $h($tr('Farmer ID number', 'Nambari ya kitambulisho')) ?><input name="farmer_id" type="text" inputmode="numeric" minlength="5" maxlength="30" autocomplete="off" required></label><button type="submit"><?= $h($tr('Save ID and reset attempts', 'Hifadhi kitambulisho na ufungue majaribio')) ?></button></form></details></div><?php endif; ?>
</section>

<section class="onboard-card"><h2><?= $h($tr('Edit details', 'Hariri taarifa')) ?></h2>
<form method="post" action="record_update.php" id="onboarding-form"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="edit_record"><input type="hidden" name="record_id" value="<?= $recordId ?>">
<div class="onboard-grid">
<label><?= $h($tr('Full name', 'Jina kamili')) ?><input name="full_name" maxlength="100" required value="<?= $h($record['full_name'] ?? '') ?>"></label>
<label><?= $h($tr('Phone number', 'Nambari ya simu')) ?><input name="phone" type="tel" required value="<?= $h($record['phone_identity'] ?? '') ?>"></label>
<div class="onboard-county"><label for="onboarding-county"><?= $h($tr('County', 'Kaunti')) ?></label><select id="county-fallback" name="county" required aria-label="<?= $h($tr('County', 'Kaunti')) ?>"><option value=""><?= $h($tr('Select county', 'Chagua kaunti')) ?></option><?php foreach ($counties as $county): ?><option value="<?= $h($county) ?>" <?= ($record['county'] ?? '') === $county ? 'selected' : '' ?>><?= $h($county) ?></option><?php endforeach; ?></select></div>
<div class="onboard-category"><label for="onboarding-role"><?= $h($tr('Stakeholder category', 'Aina ya mdau')) ?></label><select name="role" id="onboarding-role" required><?php $roles = ['farmer','consumer','buyer','transport_provider','input_supplier','manufacturer','warehouse_provider','retailer','agribusiness','cooperative','researcher','extension_officer','veterinary_officer','financial_institution','insurance_provider','government_officer','ngo_partner','agricultural_service_provider','strategic_partner']; foreach ($roles as $role): ?><option value="<?= $h($role) ?>" <?= ($record['stakeholder_role'] ?? '') === $role ? 'selected' : '' ?>><?= $h(ucwords(str_replace('_', ' ', $role))) ?></option><?php endforeach; ?></select></div>
<label><?= $h($tr('National ID number', 'Nambari ya kitambulisho')) ?><input name="farmer_id" type="text" inputmode="numeric" minlength="5" maxlength="30" autocomplete="off" value="<?= $h($idValue) ?>"><small><?= $h($tr('Spaces and dashes are okay.', 'Nafasi na vistari vinakubalika.')) ?></small></label>
</div>
<div class="onboard-loc-chain" data-loc-chain>
<div class="onboard-loc-mode" role="group" aria-label="<?= $h($tr('How to set the farm location', 'Jinsi ya kuweka eneo la shamba')) ?>"><button type="button" class="onboard-loc-mode-btn is-active" data-loc-mode-choice="manual" aria-pressed="true"><?= $h($tr('Enter manually', 'Ingiza kwa mkono')) ?></button><button type="button" class="onboard-loc-mode-btn" data-loc-mode-choice="map" aria-pressed="false"><?= $h($tr('Use location', 'Tumia eneo')) ?></button></div>
<label for="onboarding-sub-county"><?= $h($tr('Sub-county', 'Wilaya ndogo')) ?></label>
<input id="onboarding-sub-county" name="sub_county" list="sub-county-options" maxlength="120" autocomplete="off" value="<?= $h($record['sub_county'] ?? '') ?>"><datalist id="sub-county-options"></datalist>
<input type="hidden" name="county_unit_id" value="<?= (int)($record['county_unit_id'] ?? 0) ?>"><input type="hidden" name="sub_county_unit_id" value="<?= (int)($record['sub_county_unit_id'] ?? 0) ?>">
<label for="onboarding-ward"><?= $h($tr('Ward', 'Wadi')) ?></label>
<input id="onboarding-ward" name="ward" list="ward-options" maxlength="120" autocomplete="off" value="<?= $h($record['ward'] ?? '') ?>"><datalist id="ward-options"></datalist>
<input type="hidden" name="ward_unit_id" value="<?= (int)($record['ward_unit_id'] ?? 0) ?>">
<div class="onboard-loc-map" data-loc-mode-panel="map" hidden>
<div class="onboard-gps-row"><button type="button" class="onboard-gps" data-gps-capture><?= $h($tr('Capture GPS on the farm', 'Pata GPS shambani')) ?></button><input type="hidden" name="latitude" value="<?= $h($record['latitude'] ?? '') ?>"><input type="hidden" name="longitude" value="<?= $h($record['longitude'] ?? '') ?>"><small data-gps-note><?= $h($tr('Optional. GPS beats ward coordinates for weather.', 'Hiari. GPS ni sahihi zaidi ya wadi kwa hali ya hewa.')) ?></small></div><div id="farmMapPin" style="width:100%;height:220px;border-radius:14px;overflow:hidden;border:1px solid #DCE8DD;background:#EAF1EA;margin-top:10px;"></div>
</div>
<p class="onboard-loc-preview" data-loc-preview hidden></p>
</div>
<div class="onboard-grid">
<input type="hidden" name="farmer_location" value="<?= $h($record['farmer_location'] ?? '') ?>">
<label><?= $h($tr('Primary crops or livestock', 'Mazao au mifugo mikuu')) ?><input name="activity" maxlength="255" value="<?= $h($record['activity'] ?? '') ?>"></label>
<label><?= $h($tr('Farm size', 'Ukubwa wa shamba')) ?><input name="farm_size" inputmode="decimal" type="number" min="0.01" max="1000000" step="0.01" value="<?= $h($record['farm_size'] ?? '') ?>"></label>
<label><?= $h($tr('Size unit', 'Kipimo cha ukubwa')) ?><select name="farm_size_unit"><option value=""><?= $h($tr('Select unit', 'Chagua kipimo')) ?></option><option value="acres" <?= ($record['farm_size_unit'] ?? '') === 'acres' ? 'selected' : '' ?>>Acres</option><option value="hectares" <?= ($record['farm_size_unit'] ?? '') === 'hectares' ? 'selected' : '' ?>>Hectares</option></select></label>
<label><?= $h($tr('Preferred language', 'Lugha inayopendelewa')) ?><select name="preferred_language" required><option value="en" <?= ($record['preferred_language'] ?? '') === 'en' ? 'selected' : '' ?>>English</option><option value="sw" <?= ($record['preferred_language'] ?? '') === 'sw' ? 'selected' : '' ?>>Kiswahili</option></select></label>
</div>
<label class="onboard-consent"><input type="checkbox" name="consent" value="yes" required> <?= $h($tr('The person has agreed to these updated details, including their ID, being stored for onboarding and authorized staff reports.', 'Mhusika amekubali taarifa hizi zilizohaririwa, pamoja na kitambulisho, zihifadhiwe kwa usajili na ripoti za wafanyakazi walioidhinishwa.')) ?></label>
<div class="onboard-form-actions"><button type="submit" class="onboard-submit" data-busy-label="Saving…"><?= $h($tr('Save changes', 'Hifadhi mabadiliko')) ?></button><a class="vy-edit-link" href="../onboarding.php#records"><?= $h($tr('Back to records', 'Rudi kwenye rekodi')) ?></a></div>
</form></section>

<section class="onboard-card"><h2><?= $h($tr('Accountability trail', 'Historia ya mabadiliko')) ?></h2>
<p><?= $h($tr('Every change to this record is recorded with the staff account that made it.', 'Kila mabadiliko ya rekodi hii hurekodiwa pamoja na akaunti ya mfanyakazi aliyefanya.')) ?></p>
<?php if (!$eventsAvailable): ?><p class="onboard-error" role="status"><?= $h($tr('History is temporarily unavailable.', 'Historia haipatikani kwa sasa.')) ?></p><?php elseif (!$events): ?><p><?= $h($tr('No edits recorded yet.', 'Bado hakuna mabadiliko yaliyorekodiwa.')) ?></p><?php endif; ?>
<ul class="vy-events"><?php foreach ($events as $event): ?><li><time><?= $h($event['created_at']) ?></time><strong><?= $h($actionLabels[$event['action']] ?? $event['action']) ?></strong> — <?= $h($event['actor_name'] ?: $tr('Staff member', 'Mfanyakazi')) ?><?php if (!empty($event['detail'])): ?>: <?= $h($event['detail']) ?><?php endif; ?></li><?php endforeach; ?></ul>
</section>
</main>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"><script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" defer></script><script src="../frontend/js/farm-map-pin.js?v=5" defer></script><script src="../assets/js/onboarding-location.js?v=3" defer></script>
</body></html>
