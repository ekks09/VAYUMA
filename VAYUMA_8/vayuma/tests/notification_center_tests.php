<?php
/**
 * VAYUMA — Notification centre: header bell, pop-up alerts, dismiss,
 * destinations and smart setup reminders (CLI only).
 *
 *   php tests/notification_center_tests.php            # pure tests (no DB)
 *   php tests/notification_center_tests.php --with-db  # adds read-only schema checks
 *
 * Pure phase covers: severity contract (red = AI, amber = marketplace),
 * bell tone priority, legacy filter mapping, destination links for every
 * type (safe relative paths only), re-localised setup/order notices, the
 * en/sw dictionary parity, the allow-list ⊆ migration ENUM guard (the
 * order_accepted/order_rejected regression), idempotent migration, API
 * guards, no-JS fallbacks and static guards on the pop-up script and CSS.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }

$withDb = in_array('--with-db', $argv, true);
$appRoot = dirname(__DIR__);
if (session_status() !== PHP_SESSION_ACTIVE) { $_SESSION = []; }
require_once $appRoot . '/lib/notification_center.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $name\n"; }
    else { $fail++; echo "  FAIL  $name\n"; }
}
$src = static fn(string $f): string => (string)file_get_contents(dirname(__DIR__) . '/' . $f);

echo "== Part A: severity contract ==\n";
foreach (['ai_alert', 'ai_insight', 'recommendation_new', 'weather_warning'] as $t) {
    check("$t is an AI alert (red)", vayuma_nc_category($t) === 'ai' && vayuma_nc_tone($t) === 'red');
}
foreach (['order_new', 'order_accepted', 'order_rejected', 'marketplace_bulletin', 'marketplace_opportunity'] as $t) {
    check("$t is marketplace (amber)", vayuma_nc_category($t) === 'marketplace' && vayuma_nc_tone($t) === 'amber');
}
check('setup reminders are neutral setup items', vayuma_nc_category('setup_reminder') === 'setup' && vayuma_nc_tone('setup_reminder') === 'neutral');
check('farm activities are neutral', vayuma_nc_tone('activity_overdue') === 'neutral' && vayuma_nc_category('daily_checklist') === 'farm');
check('urgent priority is always red', vayuma_nc_tone('activity_overdue', 'urgent') === 'red' && vayuma_nc_tone('order_new', 'urgent') === 'red');
check('unknown types fall back to general/neutral', vayuma_nc_category('nope') === 'general' && vayuma_nc_tone('nope') === 'neutral');

echo "\n== Part B: bell tone + label ==\n";
check('no unread → none', vayuma_nc_bell_tone(['total' => 0, 'ai' => 0, 'marketplace' => 0]) === 'none');
check('AI beats marketplace → red', vayuma_nc_bell_tone(['total' => 3, 'ai' => 1, 'marketplace' => 2]) === 'red');
check('marketplace only → amber', vayuma_nc_bell_tone(['total' => 2, 'ai' => 0, 'marketplace' => 2]) === 'amber');
check('urgent non-AI → red', vayuma_nc_bell_tone(['total' => 1, 'ai' => 0, 'marketplace' => 0, 'urgent' => 1]) === 'red');
check('other unread → neutral', vayuma_nc_bell_tone(['total' => 1, 'ai' => 0, 'marketplace' => 0, 'setup' => 1]) === 'neutral');
check('bell label names AI alerts', strpos(vayuma_nc_bell_label(['total' => 3, 'tone' => 'red']), 'AI alerts') !== false);
check('bell label names marketplace', strpos(vayuma_nc_bell_label(['total' => 1, 'tone' => 'amber']), 'marketplace') !== false
    && strpos(vayuma_nc_bell_label(['total' => 1, 'tone' => 'amber']), '1 unread notification') === 0);
check('bell label when nothing new', vayuma_nc_bell_label(['total' => 0]) === vayuma_nc_tr('nc_bell_none'));

echo "\n== Part C: filters ==\n";
check('legacy ?type=activity_overdue → farm', vayuma_nc_filter_category('activity_overdue') === 'farm');
check('legacy ?type=ai_alert → ai', vayuma_nc_filter_category('ai_alert') === 'ai');
check('legacy ?type=trial_ending → subscription', vayuma_nc_filter_category('trial_ending') === 'subscription');
check('legacy ?type=weather_warning → ai', vayuma_nc_filter_category('weather_warning') === 'ai');
check('category slugs pass through', vayuma_nc_filter_category('marketplace') === 'marketplace' && vayuma_nc_filter_category('setup') === 'setup');
check('junk filters → all', vayuma_nc_filter_category('<script>') === '' && vayuma_nc_filter_category('zzz') === '');

echo "\n== Part D: destinations ==\n";
check('safe relative action_url wins', vayuma_nc_destination(['type' => 'ai_alert', 'action_url' => 'ai_preferences.php?suggestion=4#ai-suggestion'])[0] === 'ai_preferences.php?suggestion=4#ai-suggestion');
foreach (['https://evil.test/x.php', 'javascript:alert(1)', '//evil.test/a.php', '../etc/passwd', 'a.php?x=<b>'] as $bad) {
    check('unsafe action_url ignored: ' . $bad, vayuma_nc_destination(['type' => 'order_accepted', 'action_url' => $bad])[0] === 'my_orders.php');
}
check('activity link uses the notification date', vayuma_nc_destination(['type' => 'activity_overdue', 'activity_id' => 9, 'created_at' => '2026-11-02 08:00:00'])[0] === 'calendar.php?view=day&date=2026-11-02&activity=9');
check('recommendation link', vayuma_nc_destination(['type' => 'recommendation_new', 'recommendation_id' => 3])[0] === 'intelligence.php#insights');
check('seller order request → Produce Requests', vayuma_nc_destination(['type' => 'order_new'])[0] === 'seller_orders.php');
check('declined order → marketplace', vayuma_nc_destination(['type' => 'order_rejected'])[0] === 'market_connect.php');
check('bulletin → marketplace', vayuma_nc_destination(['type' => 'marketplace_bulletin'])[0] === 'market_connect.php');
check('trial → subscription', vayuma_nc_destination(['type' => 'trial_ended'])[0] === 'subscription.php');
check('farm-linked fallback', vayuma_nc_destination(['type' => 'schedule_change', 'farm_id' => 4])[0] === 'farm.php?id=4');
$every = ['activity_due_soon', 'activity_due_today', 'activity_overdue', 'weather_warning', 'recommendation_new', 'schedule_change', 'trial_ending', 'trial_ended', 'ai_insight', 'marketplace_opportunity', 'operational_reminder', 'marketplace_bulletin', 'setup_complete', 'daily_checklist', 'agenda_reminder', 'ai_alert', 'order_new', 'order_accepted', 'order_rejected', 'setup_reminder'];
$allSafe = true;
foreach ($every as $t) {
    [$u, $label] = vayuma_nc_destination(['type' => $t]);
    if (!vayuma_nc_safe_url($u) || !isset(vayuma_nc_dict()['en'][$label])) { $allSafe = false; echo "    $t → $u ($label)\n"; }
}
check('every notification type has a safe destination and a labelled link', $allSafe);
check('destination pages exist', array_reduce(['seller_orders.php', 'my_orders.php', 'market_connect.php', 'my_produce.php', 'subscription.php', 'intelligence.php', 'calendar.php', 'farm.php', 'profile_setup.php', 'crops_enterprises.php', 'farm_edit.php', 'ai_preferences.php', 'buyer_profile.php', 'consumer_profile.php', 'farm_setup.php'], static fn($ok, $f) => $ok && is_file(dirname(__DIR__) . '/' . $f), true));

echo "\n== Part E: presentation + i18n ==\n";
$GLOBALS['current_language'] = 'en';
$p = vayuma_nc_present(['id' => 5, 'type' => 'setup_reminder', 'priority' => 'normal', 'title' => 'stored', 'body' => 'stored', 'dedupe_key' => 'nc_setup:2:profile:202649', 'action_url' => 'profile_setup.php', 'created_at' => date('Y-m-d H:i:s', time() - 120), 'read_at' => null]);
check('setup reminder re-localised (en)', $p['title'] === 'Finish setting up your details' && $p['url'] === 'profile_setup.php' && $p['action_label'] === 'Finish now');
check('presented item flags + ago', $p['unread'] === true && $p['dismissed'] === false && $p['ago'] === '2 min ago' && $p['tone'] === 'neutral');
$GLOBALS['current_language'] = 'sw';
$p = vayuma_nc_present(['id' => 6, 'type' => 'order_accepted', 'title' => 'Produce request #12 accepted', 'body' => 'x', 'dedupe_key' => 'order_status_12_accepted', 'created_at' => date('Y-m-d H:i:s')]);
check('order notice re-localised (sw) with id', $p['title'] === 'Ombi la mazao #12 limekubaliwa' && $p['category_label'] === 'Soko' && $p['tone'] === 'amber');
$GLOBALS['current_language'] = 'sheng';
check('a stored Sheng preference reads in Kiswahili', vayuma_nc_tr('nc_mark_read') === 'Weka kama imesomwa');
$GLOBALS['current_language'] = 'en';
$p = vayuma_nc_present(['id' => 7, 'type' => 'ai_alert', 'title' => 'Plan for rain', 'body' => 'b', 'dedupe_key' => 'aisug:1', 'priority' => 'high']);
check('other rows keep stored text', $p['title'] === 'Plan for rain' && $p['tone'] === 'red');
$p = vayuma_nc_present(['id' => 8, 'type' => 'setup_reminder', 'title' => 'Stored', 'body' => 'b', 'dedupe_key' => 'nc_setup:2:unknown_step:1']);
check('unknown setup step keeps stored text', $p['title'] === 'Stored');
check('ago buckets', vayuma_nc_ago(date('Y-m-d H:i:s', 1000), 1030) === 'Just now' && vayuma_nc_ago(date('Y-m-d H:i:s', 1000), 1000 + 7200) === '2 h ago' && vayuma_nc_ago(date('Y-m-d H:i:s', 1000), 1000 + 3 * 86400) === '3 d ago');
$client = vayuma_nc_client_item(vayuma_nc_present(['id' => 9, 'type' => 'order_new', 'dedupe_key' => 'order_new_4', 'title' => '', 'body' => '']));
// 'drawer' ships with the item because the client may open a quick drawer for the
// notification; notification-center.js whitelists it against DRAWERS before use.
check('client item exposes only display fields', array_keys($client) === ['id', 'category', 'categoryLabel', 'tone', 'title', 'body', 'url', 'drawer', 'action', 'ago']);
check('client key is a stable 12-char hash, distinct per member', vayuma_nc_client_key(2) === vayuma_nc_client_key(2) && vayuma_nc_client_key(2) !== vayuma_nc_client_key(3) && preg_match('/^[a-f0-9]{12}$/', vayuma_nc_client_key(2)) === 1);
$dict = vayuma_nc_dict();
$missingSw = array_diff(array_keys($dict['en']), array_keys($dict['sw']));
check('every English key has Kiswahili (' . count($dict['en']) . ' keys)', $missingSw === []);
check('English and Kiswahili only (Sheng retired)', array_keys($dict) === ['en', 'sw']);
$fmtOk = true;
foreach (['sw'] as $lang) {
    foreach ($dict[$lang] as $k => $v) {
        if (substr_count($v, '%d') !== substr_count($dict['en'][$k] ?? '', '%d')) { $fmtOk = false; echo "    $lang:$k placeholders differ\n"; }
    }
}
check('placeholders match across registers', $fmtOk);
check('language.php merges the notification dictionary', strpos($src('includes/language.php'), "require __DIR__ . '/lang_notifications.php';") !== false);

echo "\n== Part F: types, migration, writers ==\n";
$lib = $src('lib/farm_notifications.php');
preg_match('/\$allowed = \[(.*?)\];/s', $lib, $m);
preg_match_all("/'([a-z_]+)'/", $m[1] ?? '', $mm);
$allowed = $mm[1];
$mig = $src('database/migrations/2026_12_notification_center.sql');
$enum = [];
// The live ENUM is the union of every migration that has widened it — the schema is
// never rewritten after it has run on a host. 2026-12-22 added
// 2026_12_22_notification_type_parity.sql, which declared the types the PHP allow-list
// had been using all along (and had silently dropped as a result).
foreach (glob(__DIR__ . '/../database/migrations/*.sql') ?: [] as $file) {
    if (!preg_match_all("/MODIFY COLUMN type ENUM\((.*?)\) NOT NULL/s", file_get_contents($file), $all)) continue;
    foreach ($all[1] as $clause) if (preg_match_all("/''([a-z_]+)''/", $clause, $mm)) $enum = array_merge($enum, $mm[1]);
}
$enum = array_values(array_unique($enum));
check('allow-list has the four new types', count(array_intersect(['order_new', 'order_accepted', 'order_rejected', 'setup_reminder'], $allowed)) === 4);
check('every allow-listed type is in the migration ENUM (no silent drops)', $allowed !== [] && array_diff($allowed, $enum) === []);
check('ENUM keeps every earlier member', array_diff(['activity_due_soon', 'ai_alert', 'agenda_reminder', 'marketplace_bulletin', 'trial_ended'], $enum) === []);
$migSql = implode("\n", array_filter(explode("\n", $mig), static fn($l) => strpos(ltrim($l), '--') !== 0));
check('migration is guarded and idempotent (no executable DROP)', substr_count($migSql, 'information_schema.') === 4 && substr_count($migSql, 'PREPARE vayuma_stmt FROM @s') === 3
    && stripos($migSql, 'DROP ') === false && strpos($migSql, "COLUMN_NAME='dismissed_at'") !== false && strpos($migSql, "INDEX_NAME='idx_fn_user_inbox'") !== false);
check('migration adds dismissed_at + inbox index', strpos($mig, 'ADD COLUMN dismissed_at DATETIME NULL') !== false && strpos($mig, 'ADD INDEX idx_fn_user_inbox (user_id, read_at, dismissed_at)') !== false);
check('install guide lists the migration', strpos($src('VAYUMA_MASTER_INSTALL.md'), '2026_12_notification_center.sql') !== false);
$status = $src('update_order_status.php');
check('accepted/declined notices link to their destination', strpos($status, "['priority' => 'high', 'action_url' => 'my_orders.php']") !== false && strpos($status, "['action_url' => 'market_connect.php']") !== false);
$order = $src('lib/market_orders.php');
check('new Paystack marketplace orders notify sellers in the store inbox without blocking', strpos($order, "'new_order'") !== false && strpos($order, "'seller_orders.php'") !== false && strpos($order, 'vayuma_mo_notify($conn, $sellerId') !== false);
check('order dedupe keys match the re-localiser', strpos($status, "'order_status_' . \$orderId . '_accepted'") !== false);

echo "\n== Part G: library guards ==\n";
$nc = $src('lib/notification_center.php');
check('every query is scoped to the member', substr_count($nc, 'user_id = ?') >= 12 && strpos($nc, 'WHERE id = ? AND user_id = ?') !== false);
check('dismiss verifies ownership first', strpos($nc, "if (!vayuma_nc_owned(\$conn, \$userId, \$notificationId)) return false;") !== false);
check('dismiss degrades to mark-as-read before the migration', strpos($nc, 'vayuma_nc_has_dismiss($conn)') !== false && strpos($nc, 'vayuma_notifications_mark_read($conn, $userId, $notificationId);') !== false);
check('schema fallbacks (newest columns first)', substr_count($nc, 'expires_at IS NULL OR expires_at > NOW()') === 2);
check('setup reminders: one at a time, snoozed a week, resolved when done', strpos($nc, 'elseif ($next === null && empty($step[\'alias\']))') !== false && strpos($nc, 'VAYUMA_NC_SETUP_SNOOZE_DAYS = 7') !== false && strpos($nc, "SET read_at = NOW(), dismissed_at = NOW() WHERE user_id = ? AND type = 'setup_reminder'") !== false);
check('setup dedupe keys never collide with daily-plan keys', strpos($nc, "return 'nc_setup:' . \$userId") !== false);
check('unknown setup state never nags', strpos($nc, '$n === null || $n > 0') !== false);

echo "\n== Part H: API, bell, page, script, styles ==\n";
$api = $src('api/notification_center.php');
$p401 = strpos($api, 'vayuma_nc_json(401'); $p405 = strpos($api, 'vayuma_nc_json(405'); $p403 = strpos($api, 'vayuma_nc_json(403');
check('API guards in order: 401 → 405 → CSRF 403', $p401 !== false && $p401 < $p405 && $p405 < $p403 && strpos($api, 'vayuma_csrf_valid()') !== false);
check('API: foreign ids answer 404, responses never cached', strpos($api, 'vayuma_nc_json(404') !== false && strpos($api, 'Cache-Control: private, no-store') !== false);
check('API: whitelisted actions only', strpos($api, "['feed', 'read', 'dismiss', 'read_all']") !== false);
$bell = $src('includes/notification_bell.php');
check('bell is a plain link to the centre (no-JS)', strpos($bell, 'href="notifications.php" data-vy-bell') !== false && strpos($bell, 'aria-label="<?= $vyNcH(vayuma_nc_bell_label($vyNcCounts)) ?>"') !== false);
check('bell tone class + badge cap', strpos($bell, 'vy-bell--<?= $vyNcH($vyNcTone) ?>') !== false && strpos($bell, "\$vyNcTotal > 9 ? '9+'") !== false);
check('bell config JSON is script-safe', strpos($bell, 'JSON_HEX_TAG') !== false && strpos($bell, 'JSON_HEX_AMP') !== false);
check('bell assets load once per page', strpos($bell, "if (!defined('VAYUMA_NC_ASSETS'))") !== false);
check('every account header carries the bell', strpos($src('includes/header_user_menu.php'), "require __DIR__ . '/notification_bell.php';") !== false);
$page = $src('notifications.php');
check('centre is open to every signed-in member', strpos($page, "!== 'farmer') { header('Location: dashboard.php')") === false && strpos($page, '$isFarmer') !== false);
check('centre: dismiss + mark read forms carry CSRF (no-JS)', substr_count($page, 'vayuma_csrf_field()') >= 4 && strpos($page, 'value="dismiss"') !== false && strpos($page, "header('Location: ' . \$selfUrl(") !== false);
check('centre: marketplace + setup chips, legacy links kept', strpos($page, "'nc_chip_marketplace'") !== false && strpos($page, "'nc_chip_setup'") !== false && strpos($page, "'trial_ending'") !== false && strpos($page, "'activity_overdue'") !== false);
check('centre: every item links to its destination', strpos($page, 'class="nc-item__open" href="<?= h($notification[\'url\']) ?>"') !== false);
$js = $src('assets/js/notification-center.js');
check('script never builds HTML from server text', !preg_match('/innerHTML\s*=\s*+(?!svg\()/', $js) && !preg_match('/insertAdjacentHTML\([^,]+,\s*+(?!svg\()/', $js) && strpos($js, 'textContent') !== false);
check('script validates destination URLs', strpos($js, 'SAFE_URL.test(item.url') !== false);
check('script: Esc, × and Dismiss', strpos($js, "e.key !== 'Escape'") !== false && strpos($js, "post('dismiss'") !== false && strpos($js, 'vy-nc-toast__close') !== false);
check('script: shows each notification once, skips the centre and the destination page', strpos($js, 'markSeen(item.id)') !== false && strpos($js, 'cfg.onCentre') !== false && strpos($js, 'pageOf(it.url) !== here') !== false);
check('script: AI alerts stay; others pause on hover/focus', strpos($js, "if (tone !== 'red') armAutoHide(node)") !== false && strpos($js, "'focusin', pause") !== false);
check('script: polite live region, polling pauses when hidden', strpos($js, "'aria-live', 'polite'") !== false && strpos($js, "document.visibilityState === 'hidden'") !== false);
$css = $src('assets/css/notification-center.css');
check('styles honour reduced motion', strpos($css, '@media (prefers-reduced-motion: reduce)') !== false);
check('pop-ups clear the mobile dock', strpos($css, 'body:has(.vy-dock) .vy-nc-stack') !== false && strpos($css, '@media (max-width: 640px)') !== false);
check('red/amber bell tones', strpos($css, '.vy-bell--red') !== false && strpos($css, '.vy-bell--amber') !== false);
check('centre buttons escape the global submit-button skin', strpos($page, 'class="vy-nc-btn"') !== false && strpos($css, '.nc-list .nc-item__actions button.vy-nc-btn') !== false);

if ($withDb) {
    echo "\n== Part I: schema (read-only) ==\n";
    require_once $appRoot . '/config/db.php';
    if (!isset($conn) || !($conn instanceof mysqli)) {
        check('database connection available', false);
    } else {
        check('farm_notifications.dismissed_at readable', vayuma_nc_has_dismiss($conn));
        $zero = vayuma_nc_counts($conn, 0);
        check('counts for no member are empty', $zero['total'] === 0 && $zero['tone'] === 'none');
        check('nobody owns notification 0', vayuma_nc_owned($conn, 1, 0) === false);
        check('feed for no member is empty', vayuma_nc_feed($conn, 0) === []);
    }
}

echo "\nSummary: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
