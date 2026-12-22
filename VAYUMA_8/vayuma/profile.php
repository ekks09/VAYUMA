<?php
session_start();
header('Cache-Control: private, no-store, max-age=0');
require_once __DIR__ . '/includes/role_routes.php';
if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) { header('Location: login.php'); exit; }
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/user_menu_data.php';
require_once __DIR__ . '/includes/avatar_storage.php';
require_once __DIR__ . '/lib/media_storage.php';
require_once __DIR__ . '/includes/identity_errors.php';
require_once __DIR__ . '/includes/onboarding_policy.php';
require_once __DIR__ . '/includes/onboarding_config.php';
require_once __DIR__ . '/includes/login_identity.php';
require_once __DIR__ . '/includes/farm_setup_catalogue.php';
require_once __DIR__ . '/includes/dashboard_sync.php';
$dashboard = vayuma_dashboard_return_route();
// Accept only subscription or the logged-in user's mapped dashboard.
$returnTo = vayuma_profile_hub_return_route($_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['return_to'] ?? null) : ($_GET['return_to'] ?? null));
$isFarmer = ($_SESSION['role'] ?? '') === 'farmer';
$syncReady = $isFarmer && vayuma_sync_tables_ready($conn);
$actionSection = (string)($_POST['action_section'] ?? 'personal');
$suErrors = $_SESSION['profile_section_errors'] ?? []; unset($_SESSION['profile_section_errors']);
$suOld = $_SESSION['profile_section_old'] ?? []; unset($_SESSION['profile_section_old']);
if (!is_array($suErrors)) $suErrors = [];
if (!is_array($suOld)) $suOld = [];
$suFail = static function (string $section, string $anchor, string $message, array $oldInput) use ($returnTo): void {
    $_SESSION['profile_section_errors'] = [$section => $message];
    $_SESSION['profile_section_old'] = [$section => $oldInput];
    header('Location: profile.php?return_to=' . rawurlencode($returnTo) . '#' . $anchor); exit;
};
$transactionStarted = false; $avatarLock = null; $avatarBackup = null; $avatarTarget = null; $avatarChanged = false;
$error = ''; $notice = (string)($_SESSION['profile_hub_notice'] ?? ''); unset($_SESSION['profile_hub_notice']);
$id = (int)$_SESSION['user_id'];
/* Public profile (spec §2): profile.php?id=<other member> renders their
   rich public card — avatar, verified role badge, tiers, bio, tags,
   scope, capacity, counts — with follow + inquiry actions. */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && isset($_GET['id']) && (int)$_GET['id'] > 0 && (int)$_GET['id'] !== $id) {
    require_once __DIR__ . '/includes/roles.php';
    require_once __DIR__ . '/lib/farmer_dashboard.php';
    require_once __DIR__ . '/lib/value_chain_community.php';
    $vcPubId = (int)$_GET['id'];
    $vcPub = vayuma_vc_public_profile($conn, $vcPubId);
    if (is_array($vcPub)) {
        $vcLang = ($current_language ?? 'en') === 'sw' ? 'sw' : 'en';
        $vcH = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $vcProf = is_array($vcPub['profile'] ?? null) ? $vcPub['profile'] : [];
        $vcTiers = is_array($vcPub['tiers'] ?? null) ? $vcPub['tiers'] : [];
        $vcCounts = is_array($vcPub['counts'] ?? null) ? $vcPub['counts'] : [];
        $vcScope = array_values(array_filter([
            trim((string)($vcProf['county'] ?? '')),
            trim((string)($vcProf['sub_county'] ?? '')),
            trim((string)($vcProf['ward'] ?? ($vcProf['location'] ?? ''))),
            trim((string)($vcProf['service_area'] ?? '')),
        ], static fn($v) => $v !== ''));
        $vcTags = array_values(array_filter(array_map('trim', explode(',', (string)($vcProf['tags'] ?? '')))));
        $vcFollowing = in_array($vcPubId, vayuma_vc_following_ids($conn, $id), true);
        ?>
<!DOCTYPE html>
<html lang="<?= $vcH(vayuma_html_lang()) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= $vcH($vcPub['display_name']) ?> | VAYUMA TRIX</title>
<link rel="stylesheet" href="assets/css/farmer-dashboard.css?v=19">
<link rel="stylesheet" href="assets/css/community-media.css?v=3">
<link rel="stylesheet" href="assets/css/premium-craft.css?v=2">
</head>
<body>
<main class="vc-public-profile">
  <p><a href="community.php">← <?= $vcH(vayuma_fd_tr('fd_vc_feed_title', $vcLang)) ?></a></p>
  <div class="vc-public-profile__head">
    <?= vayuma_media_avatar_html($vcPubId, $vcPub['avatar_url'] ?? null, (string)$vcPub['display_name'], $id, 'vc-avatar vc-avatar--lg') ?>
    <div>
      <h1><?= $vcH($vcPub['display_name']) ?></h1>
      <p><?= vayuma_vc_render_role_pill($vcPub['role'], $vcLang) ?>
      <?php if (!empty($vcTiers['account'])): ?><span class="vc-verif-pill is-verified"><?= $vcH(vayuma_vc_tr('fd_vc_verified', $vcLang)) ?></span><?php endif; ?>
      <?php if (!empty($vcTiers['gps'])): ?><span class="vc-verif-pill is-verified"><?= $vcH(vayuma_vc_tr('fd_vc_gps_verified', $vcLang)) ?></span><?php endif; ?>
      <?php if (!empty($vcTiers['licensed'])): ?><span class="vc-verif-pill is-verified"><?= $vcH(vayuma_vc_tr('fd_vc_licensed', $vcLang)) ?></span><?php endif; ?></p>
    </div>
  </div>
  <?php if (trim((string)($vcProf['description'] ?? '')) !== ''): ?><p><?= $vcH(mb_substr((string)$vcProf['description'], 0, 500)) ?></p><?php endif; ?>
  <?php if ($vcTags): ?><p class="vc-tags"><?php foreach ($vcTags as $vcTag): ?><span class="vc-tag-chip"><?= $vcH($vcTag) ?></span><?php endforeach; ?></p><?php endif; ?>
  <?php if ($vcScope): ?><p><?= $vcH(implode(' · ', $vcScope)) ?></p><?php endif; ?>
  <?php if (trim((string)($vcProf['capacity'] ?? '')) !== ''): ?><p><strong><?= $vcH(vayuma_vc_tr('fd_vc_capacity', $vcLang)) ?>:</strong> <?= $vcH((string)$vcProf['capacity']) ?></p><?php endif; ?>
  <?php if (trim((string)($vcProf['service_focus'] ?? '')) !== ''): ?><p><strong><?= $vcH(vayuma_vc_tr('fd_vc_focus', $vcLang)) ?>:</strong> <?= $vcH((string)$vcProf['service_focus']) ?></p><?php endif; ?>
  <div class="vc-public-profile__counts tnum">
    <span><b><?= (int)($vcCounts['followers'] ?? 0) ?></b><?= $vcH(vayuma_vc_tr('fd_vc_followers_n', $vcLang, (int)($vcCounts['followers'] ?? 0))) ?></span>
    <span><b><?= (int)($vcCounts['following'] ?? 0) ?></b><?= $vcH($vcLang === 'sw' ? 'Anayewafuata' : 'Following') ?></span>
    <span><b><?= (int)($vcCounts['posts'] ?? 0) ?></b><?= $vcH(vayuma_vc_tr('fd_vc_posts_n', $vcLang, (int)($vcCounts['posts'] ?? 0))) ?></span>
  </div>
  <div class="vc-member__actions">
    <form method="post" action="community.php" data-field-action="community_follow">
      <?= vayuma_csrf_field() ?>
      <input type="hidden" name="comm_action" value="follow_toggle">
      <input type="hidden" name="target_user_id" value="<?= $vcPubId ?>">
      <button type="submit" class="va-btn <?= $vcFollowing ? 'va-btn--outline' : 'va-btn--primary' ?> va-btn--sm" data-vc-follow-toggle aria-pressed="<?= $vcFollowing ? 'true' : 'false' ?>" data-follow-alt="<?= $vcH($vcFollowing ? vayuma_vc_tr('fd_vc_follow', $vcLang) : vayuma_vc_tr('fd_vc_unfollow', $vcLang)) ?>"><?= $vcH($vcFollowing ? vayuma_vc_tr('fd_vc_unfollow', $vcLang) : vayuma_vc_tr('fd_vc_follow', $vcLang)) ?></button>
    </form>
    <details class="vc-inquiry"><summary class="va-btn va-btn--outline va-btn--sm"><?= $vcH(vayuma_role_inquiry_cta($vcPub['role'], $vcLang)) ?></summary>
      <form method="post" action="community.php" class="comm-form" data-field-action="community_inquiry">
        <?= vayuma_csrf_field() ?>
        <input type="hidden" name="comm_action" value="inquiry">
        <input type="hidden" name="target_user_id" value="<?= $vcPubId ?>">
        <label><?= $vcH(vayuma_vc_tr('fd_vc_inquiry_subject', $vcLang)) ?><input type="text" name="subject" maxlength="160" required class="vy-input"></label>
        <label><?= $vcH(vayuma_vc_tr('fd_vc_inquiry_message', $vcLang)) ?><textarea name="message" rows="3" maxlength="2000" required class="vy-input" placeholder="<?= $vcH(vayuma_vc_tr('fd_vc_inquiry_ph', $vcLang)) ?>"></textarea></label>
        <button type="submit" class="va-btn va-btn--primary va-btn--sm"><?= $vcH(vayuma_vc_tr('fd_vc_inquiry', $vcLang)) ?></button>
      </form>
    </details>
  </div>
</main>
<script src="assets/js/vayuma-offline-queue.js?v=2" defer></script>
<script src="assets/js/field-actions.js?v=2" defer></script>
</body>
</html>
        <?php
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($actionSection === 'farm_enterprise' && $syncReady) {
        /* ---- Section B: Saved Farm & Enterprise Setup (+ immediate sync) ---- */
        $bOld = [];
        try {
            if (!vayuma_csrf_valid()) $suFail('farm_enterprise', 'su-farm', t('su_err_session'), (array)$_POST);
            $bFarmId = (int)($_POST['farm_id'] ?? 0);
            $bName = trim((string)($_POST['farm_name'] ?? ''));
            $bCounty = trim((string)($_POST['county'] ?? ''));
            $bWard = trim((string)($_POST['ward'] ?? ''));
            $bSize = vayuma_farm_size_valid($_POST['farm_size'] ?? '');
            $bUnit = strtolower(trim((string)($_POST['farm_size_unit'] ?? '')));
            $bTenure = trim((string)($_POST['land_tenure'] ?? ''));
            $bEnterprise = trim((string)($_POST['enterprise'] ?? ''));
            $bStage = trim((string)($_POST['stage_code'] ?? ''));
            $bAnchorRaw = trim((string)($_POST['anchor_date'] ?? ''));
            $bOld = ['farm_id' => (string)$bFarmId, 'farm_name' => $bName, 'county' => $bCounty, 'ward' => $bWard,
                'farm_size' => (string)($_POST['farm_size'] ?? ''), 'farm_size_unit' => $bUnit, 'land_tenure' => $bTenure,
                'enterprise' => $bEnterprise, 'stage_code' => $bStage, 'anchor_date' => $bAnchorRaw];
            $own = $conn->prepare('SELECT id FROM farms WHERE id=? AND user_id=? AND status="active" LIMIT 1');
            if (!$own) throw new RuntimeException('Farm unavailable');
            $own->bind_param('ii', $bFarmId, $id); $own->execute();
            $bOwned = $bFarmId > 0 && (bool)$own->get_result()->fetch_assoc(); $own->close();
            if (!$bOwned) $suFail('farm_enterprise', 'su-farm', t('su_err_farm'), $bOld);
            if ($bName === '' || mb_strlen($bName, 'UTF-8') > 150) $suFail('farm_enterprise', 'su-farm', t('su_err_name'), $bOld);
            $bCanonicalCounty = null;
            foreach (vayuma_kenya_counties_static() as $c) {
                if (vayuma_county_key($c) === vayuma_county_key($bCounty)) { $bCanonicalCounty = $c; break; }
            }
            if ($bCanonicalCounty === null) $suFail('farm_enterprise', 'su-farm', t('su_err_county'), $bOld);
            if ($bWard === '' || mb_strlen($bWard, 'UTF-8') > 120) $suFail('farm_enterprise', 'su-farm', t('su_err_area'), $bOld);
            if ($bSize === null) $suFail('farm_enterprise', 'su-farm', t('su_err_size'), $bOld);
            if (!in_array($bUnit, ['acres', 'hectares'], true)) $suFail('farm_enterprise', 'su-farm', t('su_err_unit'), $bOld);
            if ($bTenure !== '' && !in_array($bTenure, vayuma_land_tenure_options(), true)) $suFail('farm_enterprise', 'su-farm', t('su_err_tenure'), $bOld);
            $bEntry = vayuma_crop_catalogue_entry($bEnterprise);
            if ($bEntry === null) $suFail('farm_enterprise', 'su-farm', t('su_err_enterprise'), $bOld);
            $bKind = $bEntry['crop_category'] === 'livestock' ? 'livestock' : 'crop';
            if (!isset(vayuma_sync_stage_options($bKind)[$bStage])) $suFail('farm_enterprise', 'su-farm', t('su_err_stage'), $bOld);
            $bAnchor = null;
            if ($bAnchorRaw !== '') {
                $bAnchor = vayuma_sync_anchor_date_valid($bAnchorRaw);
                if ($bAnchor === null) $suFail('farm_enterprise', 'su-farm', t('su_err_date'), $bOld);
            }
            if (!$conn->begin_transaction()) throw new RuntimeException('Save unavailable');
            $upd = $conn->prepare('UPDATE farms SET farm_name=?, farm_size=?, farm_size_unit=?, land_tenure=? WHERE id=? AND user_id=? AND status="active"');
            if (!$upd) throw new RuntimeException('Save unavailable');
            $upd->bind_param('sdssii', $bName, $bSize, $bUnit, $bTenure, $bFarmId, $id);
            if (!$upd->execute()) { $upd->close(); throw new RuntimeException('Save failed'); }
            $upd->close();
            // Names update; a precise GPS/catalogue fix is never downgraded to
            // manual here — the full farm & map editor owns precise fixes.
            $locGet = $conn->prepare('SELECT location_source FROM farm_locations WHERE farm_id=? LIMIT 1');
            $locSource = null;
            if ($locGet) {
                $locGet->bind_param('i', $bFarmId); $locGet->execute();
                $locSource = ($locGet->get_result()->fetch_assoc() ?? [])['location_source'] ?? null;
                $locGet->close();
            }
            if ($locSource === null || $locSource === 'manual') {
                $locStmt = $conn->prepare(
                    'INSERT INTO farm_locations (farm_id, county_name, sub_county_name, location_source) VALUES (?,?,?,"manual") ' .
                    'ON DUPLICATE KEY UPDATE county_name=VALUES(county_name), sub_county_name=VALUES(sub_county_name), location_source="manual"'
                );
                if (!$locStmt) throw new RuntimeException('Save unavailable');
                $locStmt->bind_param('iss', $bFarmId, $bCanonicalCounty, $bWard);
                if (!$locStmt->execute()) { $locStmt->close(); throw new RuntimeException('Save failed'); }
                $locStmt->close();
            } else {
                $locUpd = $conn->prepare('UPDATE farm_locations SET county_name=?, sub_county_name=? WHERE farm_id=?');
                if (!$locUpd) throw new RuntimeException('Save unavailable');
                $locUpd->bind_param('ssi', $bCanonicalCounty, $bWard, $bFarmId);
                if (!$locUpd->execute()) { $locUpd->close(); throw new RuntimeException('Save failed'); }
                $locUpd->close();
            }
            $cropRow = vayuma_sync_set_primary_enterprise($conn, $bFarmId, $bEntry['name'], $bKind, $bEntry['production_type']);
            if (!$cropRow) throw new RuntimeException('Save failed');
            $nowStr = vayuma_sync_datetime_eat();
            if (!vayuma_sync_adopt_enterprise($conn, $id, $bFarmId, $cropRow, $bStage, $bAnchor, $nowStr, $bAnchorRaw === '')) {
                throw new RuntimeException('Save failed');
            }
            $profStmt = $conn->prepare(
                'INSERT INTO farmer_intelligence_profiles (user_id, primary_farm_id) VALUES (?,?) ' .
                'ON DUPLICATE KEY UPDATE primary_farm_id=VALUES(primary_farm_id)'
            );
            if (!$profStmt) throw new RuntimeException('Save unavailable');
            $profStmt->bind_param('ii', $id, $bFarmId);
            if (!$profStmt->execute()) { $profStmt->close(); throw new RuntimeException('Save failed'); }
            $profStmt->close();
            $syncResult = syncFarmerDashboardState($conn, $id, $bFarmId, true);
            if (($syncResult['status'] ?? '') !== 'synced') throw new RuntimeException('Dashboard sync failed');
            if (!$conn->commit()) throw new RuntimeException('Save failed');
            $_SESSION['active_farm_id'] = $bFarmId;
            $_SESSION['fw_farm_id'] = $bFarmId;
            $_SESSION['profile_hub_notice'] = t('su_saved');
            header('Location: profile.php?return_to=' . rawurlencode($returnTo) . '#su-farm'); exit;
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            error_log('VAYUMA profile farm setup save failed.');
            $suFail('farm_enterprise', 'su-farm', t('su_err_save'), $bOld);
        }
    } elseif ($actionSection === 'farm_enterprise') {
        // Never route a farm-settings POST through the personal-profile saver
        // when its sync schema is missing; that used to discard the farm form.
        $suFail('farm_enterprise', 'su-farm', 'Farm settings are not ready yet. Complete or edit your farm in Farm setup, then try again.', (array)$_POST);
    } elseif ($actionSection === 'intelligence' && $syncReady) {
        /* ---- Section C: Intelligence & Daily To-Do Preferences (+ sync) ---- */
        $cOld = [];
        try {
            if (!vayuma_csrf_valid()) $suFail('intelligence', 'su-intel', t('su_err_session'), (array)$_POST);
            $cExp = (string)($_POST['experience_level'] ?? '');
            $cStrip = isset($_POST['show_update_strip']) ? 1 : 0;
            $cExplore = isset($_POST['show_explore_nudges']) ? 1 : 0;
            $cAi = isset($_POST['ai_context_sharing']) ? 1 : 0;
            $cTime = trim((string)($_POST['daily_reminder_time'] ?? ''));
            $cOld = ['experience_level' => $cExp, 'daily_reminder_time' => $cTime];
            if (isset($_POST['show_update_strip'])) $cOld['show_update_strip'] = '1';
            if (isset($_POST['show_explore_nudges'])) $cOld['show_explore_nudges'] = '1';
            if (isset($_POST['ai_context_sharing'])) $cOld['ai_context_sharing'] = '1';
            if (!in_array($cExp, ['beginner', 'intermediate', 'experienced'], true)) $suFail('intelligence', 'su-intel', t('su_err_experience'), $cOld);
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $cTime)) $suFail('intelligence', 'su-intel', t('su_err_time'), $cOld);
            if (!$conn->begin_transaction()) throw new RuntimeException('Save unavailable');
            $profStmt = $conn->prepare(
                'INSERT INTO farmer_intelligence_profiles (user_id, experience_level, show_update_strip, show_explore_nudges, ai_context_sharing, daily_reminder_time) ' .
                'VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE experience_level=VALUES(experience_level), show_update_strip=VALUES(show_update_strip), ' .
                'show_explore_nudges=VALUES(show_explore_nudges), ai_context_sharing=VALUES(ai_context_sharing), daily_reminder_time=VALUES(daily_reminder_time)'
            );
            if (!$profStmt) throw new RuntimeException('Save unavailable');
            $profStmt->bind_param('isiiis', $id, $cExp, $cStrip, $cExplore, $cAi, $cTime);
            if (!$profStmt->execute()) { $profStmt->close(); throw new RuntimeException('Save failed'); }
            $profStmt->close();
            $syncResult = syncFarmerDashboardState($conn, $id, null, true);
            if (!in_array($syncResult['status'] ?? '', ['synced', 'no_farm'], true)) throw new RuntimeException('Dashboard sync failed');
            if (!$conn->commit()) throw new RuntimeException('Save failed');
            $_SESSION['profile_hub_notice'] = t('su_saved');
            header('Location: profile.php?return_to=' . rawurlencode($returnTo) . '#su-intel'); exit;
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            error_log('VAYUMA profile intelligence save failed.');
            $suFail('intelligence', 'su-intel', t('su_err_save'), $cOld);
        }
    } elseif ($actionSection === 'locale_prefs' && $syncReady) {
        /* ---- Section D: Language preference (tasks rebuild in it) ---- */
        try {
            if (!vayuma_csrf_valid()) $suFail('locale_prefs', 'su-locale', t('su_err_session'), (array)$_POST);
            $dLang = (string)($_POST['preferred_lang'] ?? '');
            if (!in_array($dLang, ['en', 'sw'], true)) $suFail('locale_prefs', 'su-locale', t('su_err_required'), ['preferred_lang' => $dLang]);
            if (!$conn->begin_transaction()) throw new RuntimeException('Save unavailable');
            $profStmt = $conn->prepare(
                'INSERT INTO farmer_intelligence_profiles (user_id, preferred_language) VALUES (?,?) ' .
                'ON DUPLICATE KEY UPDATE preferred_language=VALUES(preferred_language)'
            );
            if (!$profStmt) throw new RuntimeException('Save unavailable');
            $profStmt->bind_param('is', $id, $dLang);
            if (!$profStmt->execute()) { $profStmt->close(); throw new RuntimeException('Save failed'); }
            $profStmt->close();
            $syncResult = syncFarmerDashboardState($conn, $id, null, true);
            if (!in_array($syncResult['status'] ?? '', ['synced', 'no_farm'], true)) throw new RuntimeException('Dashboard sync failed');
            if (!$conn->commit()) throw new RuntimeException('Save failed');
            $_SESSION['vayuma_language'] = $dLang;
            $_SESSION['profile_hub_notice'] = t('su_saved');
            header('Location: profile.php?return_to=' . rawurlencode($returnTo) . '#su-locale'); exit;
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            error_log('VAYUMA profile language save failed.');
            $suFail('locale_prefs', 'su-locale', t('su_err_save'), []);
        }
    } else {
    try {
        if (!vayuma_csrf_valid()) throw new VayumaProfileError('Your session expired. Refresh and try again.');
        $name = trim((string)($_POST['full_name'] ?? ''));
        $phone = vayuma_onboarding_phone((string)($_POST['phone'] ?? ''));
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        if ($name === '' || mb_strlen($name, 'UTF-8') > 100) throw new VayumaProfileError('Enter a name of up to 100 characters.');
        if ($phone === null) throw new VayumaProfileError('Enter a valid phone number.');
        if (strlen($email) > 100 || ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL))) throw new VayumaProfileError('Enter a valid email address.');
        $existsStmt = $conn->prepare('SELECT id, phone FROM users WHERE id=? LIMIT 1');
        $existsStmt->bind_param('i', $id); $existsStmt->execute(); $userExists = $existsStmt->get_result()->fetch_assoc(); $existsStmt->close();
        if (!$userExists) throw new VayumaProfileError('Your account could not be found. Please sign in again.');
        // A user-editable phone must not be used to acquire or transfer staff access.
        $oldPhone = vayuma_onboarding_phone((string)($userExists['phone'] ?? ''));
        $staffPhones = vayuma_onboarding_staff_phones();
        if ($phone !== $oldPhone && (vayuma_onboarding_phone_allowed($phone, $staffPhones) || vayuma_onboarding_phone_allowed((string)($userExists['phone'] ?? ''), $staffPhones))) {
            throw new VayumaProfileError('Staff phone changes require support.');
        }
        [$phone1, $phone2, $phone3] = vayuma_login_phone_variants($phone);
        $stmt = $conn->prepare("SELECT id FROM users WHERE id<>? AND (phone_identity=? OR REPLACE(phone_identity, '.', '') IN (?, ?, ?) OR (email_identity IS NOT NULL AND email_identity=?)) LIMIT 1");
        $stmt->bind_param('isssss',$id,$phone,$phone1,$phone2,$phone3,$email); $stmt->execute(); $duplicate = $stmt->get_result()->fetch_assoc(); $stmt->close();
        if ($duplicate) throw new VayumaProfileError('That phone number or email is already in use.');
        $avatarBytes = null; $dir = null;
        if (($_FILES['avatar']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            if (vayuma_avatar_uses_tidb()) {
                if (!vayuma_avatar_tidb_ready($conn)) throw new VayumaProfileError('Photo storage is unavailable.');
            } else {
                $dir = vayuma_avatar_directory();
                if (!$dir) throw new VayumaProfileError('Photo uploads are disabled until durable storage is configured.');
                $avatarTarget = $dir . '/avatar_' . $id . '.jpg';
                $avatarLock = fopen($dir . '/.avatar_' . $id . '.lock', 'c');
                if (!$avatarLock || !flock($avatarLock, LOCK_EX)) throw new VayumaProfileError('Photo storage is unavailable.');
                if (is_link($avatarTarget)) throw new VayumaProfileError('Photo storage is unavailable.');
                if (is_file($avatarTarget)) {
                    $avatarBackup = file_get_contents($avatarTarget);
                    if ($avatarBackup === false) throw new VayumaProfileError('Photo storage is unavailable.');
                }
            }
            $avatarBytes = vayuma_avatar_compress($_FILES['avatar']);
        }
        $conn->begin_transaction(); $transactionStarted = true;
        // Onboarding is active at all times; claiming (or a configured staff
        // key) reserves phones so profile edits cannot steal an intake number.
        if (vayuma_onboarding_claim_enabled() || (is_string(getenv('VAYUMA_STAFF_ONBOARD_KEY')) && getenv('VAYUMA_STAFF_ONBOARD_KEY') !== '')) {
            require_once __DIR__ . '/includes/onboarding_lock.php';
            vayuma_onboarding_lock_phone($conn, $phone);
            // Do not let a profile edit take a phone reserved by someone else's intake.
            $reserved = $conn->prepare('SELECT id FROM onboarding_records WHERE phone_identity=? AND (claimed_by_user_id IS NULL OR claimed_by_user_id<>?) LIMIT 1 FOR UPDATE');
            if (!$reserved) throw new RuntimeException('Onboarding check unavailable');
            $reserved->bind_param('si', $phone, $id);
            if (!$reserved->execute()) throw new RuntimeException('Onboarding check unavailable');
            $record = $reserved->get_result()->fetch_assoc(); $reserved->close();
            if ($record) throw new VayumaProfileError('Unable to update the profile with those details. Contact support.');
        }
        $emailDb = $email !== '' ? $email : null;
        if ($avatarBytes !== null) {
            $key = 'avatar_' . $id . '.jpg';
            $stmt = $conn->prepare('UPDATE users SET full_name=?, phone=?, email=?, avatar_url=? WHERE id=?');
            $stmt->bind_param('ssssi',$name,$phone,$emailDb,$key,$id);
        } else {
            $stmt = $conn->prepare('UPDATE users SET full_name=?, phone=?, email=? WHERE id=?');
            $stmt->bind_param('sssi',$name,$phone,$emailDb,$id);
        }
        if (!$stmt->execute()) {
            if ($stmt->errno === 1062) throw new VayumaProfileError('That phone number or email is already in use.');
            throw new RuntimeException('Database update failed');
        }
        $stmt->close();
        if ($avatarBytes !== null && vayuma_avatar_uses_tidb()) {
            vayuma_avatar_tidb_put($conn, $id, $avatarBytes);
        } elseif ($avatarBytes !== null) {
            $temporary = tempnam($dir, '.avatar-');
            if (!$temporary || file_put_contents($temporary, $avatarBytes, LOCK_EX) !== strlen($avatarBytes) || !@rename($temporary, $dir . '/' . $key)) {
                if ($temporary && is_file($temporary)) unlink($temporary);
                throw new VayumaProfileError('Photo could not be saved.');
            }
            $avatarChanged = true;
            @chmod($dir . '/' . $key, 0600);
        }
        $conn->commit(); $transactionStarted = false;
        if ($avatarLock) { flock($avatarLock, LOCK_UN); fclose($avatarLock); $avatarLock = null; }
        $_SESSION['full_name'] = $name; $_SESSION['phone'] = $phone; $_SESSION['email'] = $email;
        $_SESSION['profile_hub_notice'] = 'Your profile has been updated.';
        header('Location: profile.php?return_to=' . rawurlencode($returnTo)); exit;
    } catch (Throwable $e) {
        if ($transactionStarted) { try { $conn->rollback(); } catch (Throwable $ignored) {} }
        if ($avatarChanged && $avatarTarget) {
            if ($avatarBackup === null) @unlink($avatarTarget);
            else { $restore = tempnam($dir, '.avatar-'); if ($restore && file_put_contents($restore, $avatarBackup, LOCK_EX) === strlen($avatarBackup)) @rename($restore, $avatarTarget); elseif ($restore) @unlink($restore); }
        }
        if ($avatarLock) { flock($avatarLock, LOCK_UN); fclose($avatarLock); }
        $error = vayuma_is_duplicate_key($e) ? 'That phone number or email is already in use.' : ($e instanceof VayumaProfileError ? $e->getMessage() : 'Unable to update your profile. Please try again.');
        error_log('VAYUMA profile update failed.');
    }
    }
}
[$user, $plan] = vayuma_menu_data($conn);
[$status, $statusClass, $date] = vayuma_menu_plan($plan);
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$storageReady = (vayuma_avatar_uses_tidb() ? vayuma_avatar_tidb_ready($conn) : vayuma_avatar_directory() !== null) && function_exists('imagecreatefromstring') && function_exists('imagejpeg');

/* ------------------------- farmer prefill (sections B/C/D) ------------------------- */
$suProfile = null; $suFarms = []; $suFarm = null; $suLocation = null; $suCrop = null; $suStageRow = null;
$suFarmId = 0;
if ($syncReady) {
    try {
        $stmt = $conn->prepare('SELECT * FROM farmer_intelligence_profiles WHERE user_id=? LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('i', $id); $stmt->execute();
            $suProfile = $stmt->get_result()->fetch_assoc() ?: null;
            $stmt->close();
        }
        $stmt = $conn->prepare('SELECT * FROM farms WHERE user_id=? AND status="active" ORDER BY id ASC');
        if ($stmt) {
            $stmt->bind_param('i', $id); $stmt->execute();
            $suFarms = $stmt->get_result()->fetch_all(MYSQLI_ASSOC) ?: [];
            $stmt->close();
        }
    } catch (Throwable $e) { $suProfile = null; $suFarms = []; }
    $suOwnedIds = array_map(static fn($f) => (int)$f['id'], $suFarms);
    $suFarmId = (int)(($_GET['farm_id'] ?? $suOld['farm_enterprise']['farm_id'] ?? 0));
    if (!in_array($suFarmId, $suOwnedIds, true)) $suFarmId = (int)($_SESSION['active_farm_id'] ?? $_SESSION['fw_farm_id'] ?? 0);
    if (!in_array($suFarmId, $suOwnedIds, true)) $suFarmId = (int)($suProfile['primary_farm_id'] ?? 0);
    if (!in_array($suFarmId, $suOwnedIds, true)) $suFarmId = $suOwnedIds[0] ?? 0;
    if ($suFarmId > 0) { $_SESSION['active_farm_id'] = $suFarmId; $_SESSION['fw_farm_id'] = $suFarmId; }
    foreach ($suFarms as $f) if ((int)$f['id'] === $suFarmId) $suFarm = $f;
    if ($suFarmId > 0) {
        try {
            $stmt = $conn->prepare('SELECT * FROM farm_locations WHERE farm_id=? LIMIT 1');
            if ($stmt) {
                $stmt->bind_param('i', $suFarmId); $stmt->execute();
                $suLocation = $stmt->get_result()->fetch_assoc() ?: null;
                $stmt->close();
            }
            $stmt = $conn->prepare('SELECT * FROM farm_crops WHERE farm_id=? ORDER BY is_primary DESC, id ASC LIMIT 1');
            if ($stmt) {
                $stmt->bind_param('i', $suFarmId); $stmt->execute();
                $suCrop = $stmt->get_result()->fetch_assoc() ?: null;
                $stmt->close();
            }
            if ($suCrop) {
                $stmt = $conn->prepare('SELECT * FROM enterprise_stage_states WHERE enterprise_id=? LIMIT 1');
                if ($stmt) {
                    $suCropId = (int)$suCrop['id'];
                    $stmt->bind_param('i', $suCropId); $stmt->execute();
                    $suStageRow = $stmt->get_result()->fetch_assoc() ?: null;
                    $stmt->close();
                }
            }
        } catch (Throwable $e) { $suLocation = null; $suCrop = null; $suStageRow = null; }
    }
}
$suVal = static function (string $section, string $key, $fallback = '') use ($suOld) {
    $sec = $suOld[$section] ?? [];
    return array_key_exists($key, $sec) && $sec[$key] !== '' ? (string)$sec[$key] : (string)$fallback;
};
$suHasOld = static fn(string $section): bool => array_key_exists($section, $suOld);
$suVerification = null;
if ($isFarmer) {
    try {
        $stmt = $conn->prepare('SELECT verification_status FROM stakeholder_profiles WHERE user_id=? LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('i', $id); $stmt->execute();
            $suVerification = ($stmt->get_result()->fetch_assoc() ?? [])['verification_status'] ?? null;
            $stmt->close();
        }
    } catch (Throwable $e) { $suVerification = null; }
}
$suIsVerified = $suVerification === 'verified';
$suEntGroups = [];
$suGroupOrder = ['cereals_staples' => 'su_group_cereals', 'horticulture' => 'su_group_horticulture', 'tree_perennial' => 'su_group_tree', 'livestock_poultry' => 'su_group_livestock'];
if ($syncReady) {
    foreach (vayuma_crop_catalogue() as $suName => [$suCat, $suPt]) {
        $suEntGroups[vayuma_sync_enterprise_category($suName, $suCat, $suPt)][] = ['name' => $suName, 'kind' => $suCat];
    }
}
$suCropKind = (($suCrop['crop_category'] ?? 'crop') === 'livestock') ? 'livestock' : 'crop';
$suStageOptions = $syncReady ? vayuma_sync_stage_options($suCropKind) : [];
$suStageMap = ['crop' => [], 'livestock' => []];
foreach (['crop', 'livestock'] as $suKind) {
    foreach (vayuma_sync_stage_options($suKind) as $suCode => $suLabelKey) $suStageMap[$suKind][] = [$suCode, t($suLabelKey)];
}
$suStageJson = json_encode($suStageMap, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
$suWeatherPill = '';
if ($suLocation && trim((string)($suLocation['county_name'] ?? '')) !== '') {
    $suAreaPart = trim((string)($suLocation['sub_county_name'] ?? ($suLocation['ward_name'] ?? ($suLocation['village'] ?? ''))));
    $suWeatherPill = $suAreaPart !== '' ? ($suAreaPart . ', ' . $suLocation['county_name']) : (string)$suLocation['county_name'];
}
$suTenureLabels = ['Owned' => 'Owned', 'Leased' => 'Leased / Rented', 'Family land' => 'Family / Communal', 'Communal land' => 'Communal land', 'Other' => 'Other'];
?>
<!doctype html><html lang="<?= $h(vayuma_html_lang()) ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content"><title><?= $h($isFarmer ? t('su_profile_title') : 'My profile') ?> | VAYUMA TRIX</title>
<link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium"><link rel="stylesheet" href="frontend/css/components.css"><link rel="stylesheet" href="frontend/css/profile-hub.css"><link rel="stylesheet" href="assets/css/community-media.css?v=3"><?php if ($isFarmer): ?><link rel="stylesheet" href="frontend/css/mobile-app.css?v=5"><link rel="stylesheet" href="assets/css/vayuma-tokens.css?v=6"><link rel="stylesheet" href="assets/css/vayuma-emerald.css?v=2"><?php endif; ?><?php require __DIR__ . '/includes/pwa.php'; ?></head><body class="<?= $isFarmer ? 'm-has-nav' : '' ?>">
<header class="vy-profile__header"><a href="<?= $h($returnTo) ?>"><svg class="vy-arrow vy-arrow--back" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M19 12H5M11 6l-6 6 6 6"/></svg><?= $returnTo === 'role.php' ? 'Back to category selection' : ($returnTo === 'subscription.php' ? 'Back to subscription' : 'Back to dashboard') ?></a><?php require __DIR__ . '/includes/header_user_menu.php'; ?></header>
<main class="vy-profile">
<h1><?= $h($isFarmer ? t('su_profile_title') : 'My profile') ?></h1>
<p><?= $h($isFarmer ? t('su_profile_lead') : 'Manage your personal details and profile photo.') ?></p>
<?php if ($isFarmer): ?><p class="su-verify"><span class="su-badge<?= $suIsVerified ? ' is-verified' : '' ?>"><?= $h($suIsVerified ? t('su_verified') : t('su_pending')) ?></span></p><?php endif; ?>
<?php if ($isFarmer && !$syncReady): ?><section class="vy-profile__card su-card" id="su-farm"><h2><?= $h(t('su_farm_title')) ?></h2><p class="vy-profile__message" role="status">Farm settings are available in the guided setup while dashboard sync is being prepared.</p><a class="va-btn va-btn--primary" href="farm_setup.php?step=identity&amp;start=1">Open Farm setup</a></section><?php endif; ?>
<?php if ($isFarmer && $syncReady): ?>
<nav class="su-anchors" aria-label="<?= $h(t('su_profile_title')) ?>">
<a href="#su-personal"><?= $h(t('su_anchor_personal')) ?></a>
<a href="#su-farm"><?= $h(t('su_anchor_farm')) ?></a>
<a href="#su-intel"><?= $h(t('su_anchor_intel')) ?></a>
<a href="#su-locale"><?= $h(t('su_anchor_locale')) ?></a>
</nav>
<?php endif; ?>
<?php if ($error): ?><p class="vy-profile__message" role="alert"><?= $h($error) ?></p><?php endif; ?><?php if ($notice): ?><p class="vy-profile__message" role="status"><?= $h($notice) ?></p><?php endif; ?>
<section class="vy-profile__card" id="su-personal"><h2><?= $h($isFarmer ? t('su_personal_title') : 'Personal details') ?></h2><form method="post" enctype="multipart/form-data" id="vy-profile-form"><?= vayuma_csrf_field() ?><input type="hidden" name="action_section" value="personal"><input type="hidden" name="return_to" value="<?= $h($returnTo) ?>">
<label for="full_name">Full name</label><input id="full_name" name="full_name" required maxlength="100" value="<?= $h($user['full_name'] ?? '') ?>">
<label for="phone">Phone number</label><input id="phone" name="phone" type="tel" required maxlength="20" value="<?= $h($user['phone'] ?? '') ?>">
<label for="email">Email address (optional)</label><input id="email" name="email" type="email" maxlength="100" value="<?= $h($user['email'] ?? '') ?>">
<div class="va-avatar-uploader" data-avatar-uploader><span class="va-avatar-uploader__preview"><?= vayuma_media_avatar_html((int)$id, $user['avatar_url'] ?? null, (string)($user['full_name'] ?? ($_SESSION['full_name'] ?? 'Member')), (int)$id, 'vc-avatar') ?></span><div><label for="avatar">Profile photo</label><input id="avatar" name="avatar" type="file" accept="image/jpeg,image/png,image/webp"><small>JPEG, PNG or WebP up to 5 MB. Photos are cropped square and compressed before saving.</small><div class="va-avatar-uploader__progress" hidden><span></span></div><p id="vy-photo-status" role="status"></p></div></div>
<button type="submit" data-busy-label="Saving changes…"><?= $h($isFarmer ? t('su_save_personal') : 'Save changes') ?></button></form>
<p class="su-linkrow"><a href="role.php">Change account category →</a></p></section>
<?php if ($isFarmer && $syncReady): ?>
<section class="vy-profile__card su-card" id="su-farm">
<h2><?= $h(t('su_farm_title')) ?></h2>
<?php if ($secErr = $suErrors['farm_enterprise'] ?? null): ?><p class="vy-profile__message" role="alert"><?= $h($secErr) ?></p><?php endif; ?>
<?php if (!$suFarms): ?>
<p><?= $h(t('su_err_farm')) ?> <a href="setup_wizard.php?step=1"><?= $h(t('su_add_farm')) ?></a></p>
<?php else: ?>
<form method="get" action="profile.php#su-farm" class="su-farmswitch">
<input type="hidden" name="return_to" value="<?= $h($returnTo) ?>">
<label for="su_farm_pick"><?= $h(t('su_active_farm')) ?></label>
<select id="su_farm_pick" name="farm_id" onchange="this.form.submit()">
<?php foreach ($suFarms as $f): ?>
<option value="<?= (int)$f['id'] ?>" <?= (int)$f['id'] === $suFarmId ? 'selected' : '' ?>><?= $h((string)$f['farm_name']) ?></option>
<?php endforeach; ?>
</select>
<noscript><button type="submit">Switch</button></noscript>
<a class="su-addfarm" href="farm_setup.php?step=identity&intent=new"><?= $h(t('su_add_farm')) ?></a>
</form>
<form method="post" id="su-farm-form"><?= vayuma_csrf_field() ?><input type="hidden" name="action_section" value="farm_enterprise"><input type="hidden" name="return_to" value="<?= $h($returnTo) ?>"><input type="hidden" name="farm_id" value="<?= (int)$suFarmId ?>">
<label for="su_farm_name"><?= $h(t('su_farm_name')) ?> *</label><input id="su_farm_name" name="farm_name" required maxlength="150" value="<?= $h($suVal('farm_enterprise', 'farm_name', $suFarm['farm_name'] ?? '')) ?>">
<label for="su_county"><?= $h(t('su_county')) ?> *</label>
<select id="su_county" name="county" required>
<option value=""><?= $h(t('su_select_county')) ?></option>
<?php $suSelCounty = $suVal('farm_enterprise', 'county', $suLocation['county_name'] ?? ''); ?>
<?php foreach (vayuma_kenya_counties_static() as $c): ?>
<option value="<?= $h($c) ?>" <?= strcasecmp($suSelCounty, $c) === 0 ? 'selected' : '' ?>><?= $h($c) ?></option>
<?php endforeach; ?>
</select>
<label for="su_ward"><?= $h(t('su_ward')) ?> *</label><input id="su_ward" name="ward" required maxlength="120" value="<?= $h($suVal('farm_enterprise', 'ward', $suLocation['sub_county_name'] ?? ($suLocation['ward_name'] ?? ($suLocation['village'] ?? '')))) ?>">
<?php if ($suWeatherPill !== ''): ?><p class="su-pill"><?= $h(sprintf(t('su_weather_pill'), $suWeatherPill)) ?></p><?php else: ?><p class="su-pill is-empty"><?= $h(t('su_weather_unresolved')) ?></p><?php endif; ?>
<p class="su-linkrow"><a href="farm_edit.php?id=<?= (int)$suFarmId ?>"><?= $h(t('su_open_editor')) ?></a></p>
<div class="su-row">
<div class="su-grow"><label for="su_farm_size"><?= $h(t('su_farm_size')) ?> *</label><input id="su_farm_size" name="farm_size" type="number" step="0.1" min="0.1" max="1000000" required value="<?= $h($suVal('farm_enterprise', 'farm_size', ($suFarm['farm_size'] ?? null) !== null ? rtrim(rtrim((string)$suFarm['farm_size'], '0'), '.') : '')) ?>"></div>
<div><label for="su_farm_size_unit"><?= $h(t('su_unit')) ?> *</label>
<?php $suSelUnit = strtolower($suVal('farm_enterprise', 'farm_size_unit', $suFarm['farm_size_unit'] ?? 'acres')); ?>
<select id="su_farm_size_unit" name="farm_size_unit" required>
<option value="acres" <?= $suSelUnit === 'acres' ? 'selected' : '' ?>><?= $h(t('su_unit_acres')) ?></option>
<option value="hectares" <?= $suSelUnit === 'hectares' ? 'selected' : '' ?>><?= $h(t('su_unit_hectares')) ?></option>
</select></div>
</div>
<label for="su_land_tenure"><?= $h(t('su_tenure')) ?></label>
<?php $suSelTenure = $suVal('farm_enterprise', 'land_tenure', $suFarm['land_tenure'] ?? ''); ?>
<select id="su_land_tenure" name="land_tenure">
<option value=""><?= $h(t('su_select')) ?></option>
<?php foreach (vayuma_land_tenure_options() as $ten): ?>
<option value="<?= $h($ten) ?>" <?= $suSelTenure === $ten ? 'selected' : '' ?>><?= $h($suTenureLabels[$ten] ?? $ten) ?></option>
<?php endforeach; ?>
</select>
<label for="su_enterprise"><?= $h(t('su_primary_enterprise')) ?> *</label>
<?php $suSelEnt = $suVal('farm_enterprise', 'enterprise', $suCrop['crop_name'] ?? ''); ?>
<select id="su_enterprise" name="enterprise" required>
<option value=""><?= $h(t('su_select')) ?></option>
<?php if ($suSelEnt !== '' && vayuma_crop_catalogue_entry($suSelEnt) === null): ?>
<option value="<?= $h($suSelEnt) ?>" selected data-kind="<?= $h($suCropKind) ?>"><?= $h($suSelEnt) ?></option>
<?php endif; ?>
<?php foreach ($suGroupOrder as $suGroupCode => $suGroupKey): if (empty($suEntGroups[$suGroupCode])) continue; ?>
<optgroup label="<?= $h(t($suGroupKey)) ?>">
<?php foreach ($suEntGroups[$suGroupCode] as $suOpt): ?>
<option value="<?= $h($suOpt['name']) ?>" data-kind="<?= $h($suOpt['kind']) ?>" <?= strcasecmp($suSelEnt, $suOpt['name']) === 0 ? 'selected' : '' ?>><?= $h($suOpt['name']) ?></option>
<?php endforeach; ?>
</optgroup>
<?php endforeach; ?>
</select>
<label for="su_stage"><?= $h(t('su_current_stage')) ?> *</label>
<?php $suSelStage = $suVal('farm_enterprise', 'stage_code', $suStageRow['stage_code'] ?? 'planned'); ?>
<select id="su_stage" name="stage_code" required data-placeholder="<?= $h(t('su_select')) ?>">
<option value=""><?= $h(t('su_select')) ?></option>
<?php foreach ($suStageOptions as $suCode => $suLabelKey): ?>
<option value="<?= $h($suCode) ?>" <?= $suSelStage === $suCode ? 'selected' : '' ?>><?= $h(t($suLabelKey)) ?></option>
<?php endforeach; ?>
</select>
<label for="su_anchor_date"><?= $h(t('su_cycle_date')) ?></label><input id="su_anchor_date" name="anchor_date" type="date" value="<?= $h($suVal('farm_enterprise', 'anchor_date', $suStageRow['reference_date'] ?? '')) ?>">
<button type="submit" data-busy-label="Saving…"><?= $h(t('su_save_farm')) ?></button></form>
<?php endif; ?>
</section>
<section class="vy-profile__card su-card" id="su-intel">
<h2><?= $h(t('su_intel_title')) ?></h2>
<?php if ($secErr = $suErrors['intelligence'] ?? null): ?><p class="vy-profile__message" role="alert"><?= $h($secErr) ?></p><?php endif; ?>
<form method="post" id="su-intel-form"><?= vayuma_csrf_field() ?><input type="hidden" name="action_section" value="intelligence"><input type="hidden" name="return_to" value="<?= $h($returnTo) ?>">
<fieldset class="su-radios"><legend><?= $h(t('su_experience')) ?> *</legend>
<?php $suSelExp = $suVal('intelligence', 'experience_level', $suProfile['experience_level'] ?? 'intermediate'); ?>
<?php foreach (['beginner' => 'su_exp_beginner', 'intermediate' => 'su_exp_intermediate', 'experienced' => 'su_exp_experienced'] as $suLevel => $suLabelKey): ?>
<label class="su-radio-card<?= $suSelExp === $suLevel ? ' is-checked' : '' ?>"><input type="radio" name="experience_level" value="<?= $suLevel ?>" <?= $suSelExp === $suLevel ? 'checked' : '' ?> required><span class="su-radio-card__title"><?= $h(t($suLabelKey)) ?></span><span class="su-radio-card__desc"><?= $h(t($suLabelKey . '_d')) ?></span></label>
<?php endforeach; ?>
</fieldset>
<?php $suToggles = ['show_update_strip' => t('su_toggle_strip'), 'show_explore_nudges' => t('su_toggle_explore'), 'ai_context_sharing' => t('su_toggle_ai')]; ?>
<?php foreach ($suToggles as $suToggleKey => $suToggleLabel): ?>
<?php $suChecked = $suHasOld('intelligence') ? array_key_exists($suToggleKey, $suOld['intelligence']) : ((int)($suProfile[$suToggleKey] ?? 1) === 1); ?>
<label class="su-check"><input type="checkbox" name="<?= $suToggleKey ?>" value="1" <?= $suChecked ? 'checked' : '' ?>><span><?= $h($suToggleLabel) ?></span></label>
<?php endforeach; ?>
<label for="su_reminder_time"><?= $h(t('su_reminder')) ?> (<?= $h(t('su_reminder_eat')) ?>)</label><input id="su_reminder_time" name="daily_reminder_time" type="time" required value="<?= $h($suVal('intelligence', 'daily_reminder_time', substr((string)($suProfile['daily_reminder_time'] ?? '06:30:00'), 0, 5))) ?>">
<button type="submit" data-busy-label="Saving…"><?= $h(t('su_save_intel')) ?></button></form>
</section>
<section class="vy-profile__card su-card" id="su-locale">
<h2><?= $h(t('su_locale_title')) ?></h2>
<?php if ($secErr = $suErrors['locale_prefs'] ?? null): ?><p class="vy-profile__message" role="alert"><?= $h($secErr) ?></p><?php endif; ?>
<form method="post" id="su-locale-form"><?= vayuma_csrf_field() ?><input type="hidden" name="action_section" value="locale_prefs"><input type="hidden" name="return_to" value="<?= $h($returnTo) ?>">
<fieldset class="su-radios"><legend><?= $h(t('su_language')) ?></legend>
<?php $suSelLang = $suVal('locale_prefs', 'preferred_lang', $_SESSION['vayuma_language'] ?? 'en'); ?>
<label class="su-radio-card<?= $suSelLang === 'en' ? ' is-checked' : '' ?>"><input type="radio" name="preferred_lang" value="en" <?= $suSelLang === 'en' ? 'checked' : '' ?>><span class="su-radio-card__title"><?= $h(t('su_lang_en')) ?></span></label>
<label class="su-radio-card<?= $suSelLang === 'sw' ? ' is-checked' : '' ?>"><input type="radio" name="preferred_lang" value="sw" <?= $suSelLang === 'sw' ? 'checked' : '' ?>><span class="su-radio-card__title"><?= $h(t('su_lang_sw')) ?></span></label>
</fieldset>
<p class="su-linkrow"><a href="notifications.php"><?= $h(t('su_notif_link')) ?> →</a><br><a href="subscription.php"><?= $h(t('su_sub_link')) ?> →</a></p>
<button type="submit" data-busy-label="Saving…"><?= $h(t('su_save_lang')) ?></button></form>
</section>
<?php endif; ?>
<?php
/* Staff Access — 2026-12-22 user order: "make sure Staff Access is Visible On all
   User accounts, some complain they can't see the Staff Access portal from the User
   Profile". The account menu carries it too, but on phones the menu trigger is a
   bare avatar, so the profile page names it outright. Visibility is not access:
   onboarding.php still requires the staff passphrase (5 attempts / 15 minutes per
   account) and the VAYUMA_ONBOARDING_PHONES allowlist, and every mutation there is
   audited. This stays OFF the shared role sidebars (2026-12-14 order) — the profile
   page is account settings, not navigation. */
$vayStaffId = (int)($_SESSION['user_id'] ?? 0);
$vayStaffUnlocked = $vayStaffId > 0 && function_exists('vayuma_staff_unlocked') && vayuma_staff_unlocked($vayStaffId);
?>
<section class="vy-profile__card" id="su-staff"><h2><?= $h(t('su_staff_title')) ?></h2>
<p><?= $h(t('su_staff_note')) ?></p>
<p class="su-linkrow"><a href="onboarding.php"><?= $h(t('su_staff_link')) ?></a><?php if ($vayStaffUnlocked): ?><br><a href="staff_accounts.php"><?= $h(t('su_staff_accounts_link')) ?></a><?php endif; ?></p>
</section>
<section class="vy-profile__card"><h2>Subscription</h2><p><?= $h($plan['stakeholder_name'] ?? 'Plan unavailable') ?> · <?= $h($status) ?></p><?php $planState = vayuma_subscription_state($plan); if ($date && $planState['date_label']): ?><p><?= $h($planState['date_label']) ?>: <?= $h($date) ?></p><?php endif; ?><a href="subscription.php">Manage subscription <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a></section>
<section class="vy-profile__card"><a href="<?= $h((vayuma_role_route((string)($_SESSION['role'] ?? ''), 'profile') ?? 'role.php') . '?from=' . rawurlencode($returnTo)) ?>">Edit stakeholder profile <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a><br><a href="role.php">Change account category <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a><br><a href="farm_setup.php">Farms &amp; farm setup <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a><br><a href="pwa_welcome.php?replay=1">Replay app introduction <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a><br><a href="auth/logout.php">Sign out</a></section></main><?php if ($isFarmer): $activePage = 'profile.php'; require __DIR__ . '/includes/mobile_bottom_nav.php'; endif; ?><script src="frontend/js/profile-photo.js" defer></script><script src="assets/js/avatar-uploader.js?v=1" defer></script><?php if ($isFarmer): ?><script src="frontend/js/mobile-ui.js?v=2" defer></script><?php endif; ?>
<?php if ($isFarmer && $syncReady): ?>
<script id="suStageMap" type="application/json"><?= $suStageJson ?></script>
<script>
(function () {
  var ent = document.getElementById('su_enterprise');
  var stage = document.getElementById('su_stage');
  var mapEl = document.getElementById('suStageMap');
  if (!ent || !stage || !mapEl) return;
  var map;
  try { map = JSON.parse(mapEl.textContent); } catch (e) { return; }
  var placeholder = stage.getAttribute('data-placeholder') || '';
  ent.addEventListener('change', function () {
    var kind = 'crop';
    var opt = ent.options[ent.selectedIndex];
    if (opt && opt.getAttribute('data-kind') === 'livestock') kind = 'livestock';
    var keep = stage.value;
    var list = map[kind] || [];
    stage.innerHTML = '';
    var ph = document.createElement('option');
    ph.value = ''; ph.textContent = placeholder;
    stage.appendChild(ph);
    var kept = false;
    list.forEach(function (pair) {
      var o = document.createElement('option');
      o.value = pair[0]; o.textContent = pair[1];
      if (pair[0] === keep) { o.selected = true; kept = true; }
      stage.appendChild(o);
    });
    if (!kept) stage.selectedIndex = 0;
  });
})();
</script>
<?php endif; ?>
</body></html>
