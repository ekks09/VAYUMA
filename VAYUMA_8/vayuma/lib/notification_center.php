<?php
/**
 * VAYUMA — Notification centre helpers (header bell, pop-up alerts,
 * dismiss, destinations and smart setup reminders).
 *
 * Builds on lib/farm_notifications.php (the one writer). Every query is
 * scoped to the signed-in member (user_id = ?) and every helper degrades
 * gracefully before 2026_12_notification_center.sql is applied:
 *   - no dismissed_at column  → dismiss falls back to mark-as-read;
 *   - no expires_at / action_url columns → simpler queries are used.
 *
 * Severity contract (header bell + pop-ups):
 *   ai          → red    (AI alerts, AI insights, recommendations, weather warnings)
 *   marketplace → amber  (orders, bulletins, market opportunities)
 *   setup / farm / subscription → neutral
 *   any 'urgent' priority → red
 * The bell shows red when any unread AI/urgent item exists, otherwise amber
 * when a marketplace item exists, otherwise neutral.
 */

require_once __DIR__ . '/farm_notifications.php';

const VAYUMA_NC_URL_RE = '#^(?:[a-z0-9_]+\.php(\?[A-Za-z0-9_=&%.-]*)?(\#[A-Za-z0-9_-]+)?|drawer:(?:activity|money|produce|scout))$#';
const VAYUMA_NC_LANGS = ['en', 'sw'];
const VAYUMA_NC_SETUP_INTERVAL = 1800;       // seconds between setup checks per session
const VAYUMA_NC_SETUP_RECHECK = 20;          // seconds, while a setup reminder is open
const VAYUMA_NC_SETUP_SNOOZE_DAYS = 7;       // re-remind a dismissed/read step after a week

/* ------------------------------------------------------------------ i18n */

function vayuma_nc_dict(): array
{
    static $dict = null;
    if ($dict === null) {
        $translations = [];
        include __DIR__ . '/../includes/lang_notifications.php';
        $dict = is_array($translations) ? $translations : [];
    }
    return $dict;
}

function vayuma_nc_lang(?string $lang = null): string
{
    $lang = $lang ?? (string)($GLOBALS['current_language'] ?? ($_SESSION['vayuma_language'] ?? 'en'));
    if ($lang === 'sheng') return 'sw'; // retired option: read as Kiswahili
    return in_array($lang, VAYUMA_NC_LANGS, true) ? $lang : 'en';
}

/** Translate (sw → en) and fill sprintf placeholders. */
function vayuma_nc_tr(string $key, ...$args): string
{
    $lang = vayuma_nc_lang();
    $dict = vayuma_nc_dict();
    $text = $dict[$lang][$key] ?? $dict['en'][$key] ?? $key;
    if (!$args) return $text;
    try {
        return vsprintf($text, $args);
    } catch (Throwable $e) {
        return $dict['en'][$key] ?? $key;
    }
}

/* ------------------------------------------------------- classification */

/** Category of a notification type: ai | marketplace | setup | farm | subscription | general. */
function vayuma_nc_category(string $type): string
{
    static $map = [
        'ai_alert' => 'ai', 'ai_insight' => 'ai', 'recommendation_new' => 'ai', 'weather_warning' => 'ai',
        'marketplace_bulletin' => 'marketplace', 'marketplace_opportunity' => 'marketplace',
        'order_new' => 'marketplace', 'order_accepted' => 'marketplace', 'order_rejected' => 'marketplace',
        'setup_reminder' => 'setup', 'setup_complete' => 'setup',
        'activity_due_soon' => 'farm', 'activity_due_today' => 'farm', 'activity_overdue' => 'farm',
        'schedule_change' => 'farm', 'daily_checklist' => 'farm', 'agenda_reminder' => 'farm',
        'operational_reminder' => 'farm',
        'trial_ending' => 'subscription', 'trial_ended' => 'subscription',
    ];
    return $map[$type] ?? 'general';
}

/** Visual tone: red (AI / urgent), amber (marketplace) or neutral. */
function vayuma_nc_tone(string $type, string $priority = 'normal'): string
{
    if ($priority === 'urgent') return 'red';
    $category = vayuma_nc_category($type);
    if ($category === 'ai') return 'red';
    if ($category === 'marketplace') return 'amber';
    return 'neutral';
}

/** Legacy ?type= filter values and category slugs → category slug ('' = all). */
function vayuma_nc_filter_category(string $filter): string
{
    if (in_array($filter, ['ai', 'marketplace', 'setup', 'farm', 'subscription'], true)) return $filter;
    if ($filter === '' || !preg_match('/^[a-z_]{2,40}$/', $filter)) return '';
    $category = vayuma_nc_category($filter);
    return $category === 'general' ? '' : $category;
}

/* ----------------------------------------------------------- destinations */

/**
 * Strict action allowlist: every Intelligence Engine notification target must
 * be a dashboard drawer key or a verified same-site route. Spec aliases map
 * to the real entry points (farm_calendar.php → calendar.php,
 * list_produce.php → my_produce.php, marketplace.php → market_connect.php,
 * expenses_ledger.php → expenses.php) so no notification ever 404s.
 */
function vayuma_nc_action_allowlist(): array
{
    return [
        'drawers' => ['activity', 'money', 'produce', 'scout'],
        'routes' => [
            'farmer_dashboard.php#fd-schedule', 'farmer_dashboard.php#fd-checklist',
            'crop_health.php#ch-scout', 'calendar.php', 'my_produce.php',
            'market_connect.php', 'expenses.php', 'my_farms.php',
        ],
    ];
}

/** Drawer key from a stored action_url, or '' when the action is a route. */
function vayuma_nc_drawer_key(string $actionUrl): string
{
    if (preg_match('/^drawer:(activity|money|produce|scout)$/', $actionUrl, $m)) return $m[1];
    return '';
}

function vayuma_nc_safe_url(string $url): bool
{
    return $url !== '' && strlen($url) <= 255 && preg_match(VAYUMA_NC_URL_RE, $url) === 1;
}

/**
 * Where a notification takes the member, plus the label for the link.
 * A stored action_url wins when it is a same-site relative path; otherwise
 * the destination is derived from the type and the linked records.
 * Returns [url, label-key].
 */
function vayuma_nc_destination(array $n): array
{
    $type = (string)($n['type'] ?? '');
    $category = vayuma_nc_category($type);
    $labels = [
        'ai_alert' => 'nc_act_ai', 'ai_insight' => 'nc_act_recommendation', 'recommendation_new' => 'nc_act_recommendation',
        'order_new' => 'nc_act_order_in', 'order_accepted' => 'nc_act_order', 'order_rejected' => 'nc_act_market',
        'marketplace_bulletin' => 'nc_act_market', 'marketplace_opportunity' => 'nc_act_listing',
        'setup_reminder' => 'nc_act_setup', 'trial_ending' => 'nc_act_subscription', 'trial_ended' => 'nc_act_subscription',
        'daily_checklist' => 'nc_act_plan', 'agenda_reminder' => 'nc_act_plan',
    ];
    $label = $labels[$type] ?? 'nc_act_default';
    $action = (string)($n['action_url'] ?? '');
    // Derive setup reminder destinations from their step key. This repairs
    // historical pop-ups whose link pointed to the generic profile hub or a
    // farm page without its required farm_id.
    if ($type === 'setup_reminder') {
        $key = (string)($n['dedupe_key'] ?? '');
        if (preg_match('/^nc_setup:\d+:([a-z_]+):/', $key, $m)) {
            $farmId = (int)($n['farm_id'] ?? 0);
            $setupRoute = match ($m[1]) {
                'profile' => 'profile_setup.php',
                'farm' => $farmId > 0 ? 'farm_edit.php?id=' . $farmId . '#gpsCardSection' : 'setup_wizard.php?step=1',
                'crop' => $farmId > 0 ? 'crops_enterprises.php?farm_id=' . $farmId : 'my_farms.php',
                'gps' => $farmId > 0 ? 'farm_edit.php?id=' . $farmId . '#gpsCard' : 'my_farms.php',
                'ai_prefs' => 'ai_preferences.php',
                'buyer' => 'buyer_profile.php',
                'consumer' => 'consumer_profile.php',
                default => $action !== '' && $action !== 'profile.php' ? $action : 'profile_setup.php',
            };
            return [$setupRoute, $label];
        }
        if ($action === '' || $action === 'profile.php') $action = 'profile_setup.php';
    }
    if (vayuma_nc_safe_url($action)) {
        $drawer = vayuma_nc_drawer_key($action);
        if ($drawer !== '') return ['farmer_dashboard.php#drawer-' . $drawer, $label];
        return [$action, $label];
    }

    $farmId = (int)($n['farm_id'] ?? 0);
    $activityId = (int)($n['activity_id'] ?? 0);
    if ($activityId > 0) {
        $date = substr((string)($n['created_at'] ?? ''), 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = date('Y-m-d');
        return ['calendar.php?view=day&date=' . $date . '&activity=' . $activityId, 'nc_act_activity'];
    }
    if ((int)($n['recommendation_id'] ?? 0) > 0) return ['intelligence.php#insights', 'nc_act_recommendation'];

    $byType = [
        'order_new' => 'seller_orders.php', 'order_accepted' => 'my_orders.php', 'order_rejected' => 'market_connect.php',
        'marketplace_bulletin' => 'market_connect.php', 'marketplace_opportunity' => 'my_produce.php',
        'trial_ending' => 'subscription.php', 'trial_ended' => 'subscription.php',
        'daily_checklist' => 'farmer_dashboard.php#fd-checklist', 'agenda_reminder' => 'farmer_dashboard.php#fd-checklist',
        'setup_complete' => $farmId > 0 ? 'farm.php?id=' . $farmId : 'my_farms.php', 'setup_reminder' => 'profile_setup.php',
        'ai_alert' => 'ai_preferences.php', 'ai_insight' => 'intelligence.php', 'recommendation_new' => 'intelligence.php',
    ];
    if (isset($byType[$type])) return [$byType[$type], $label];
    if ($farmId > 0) return ['farm.php?id=' . $farmId, 'nc_act_farm'];
    if ($category === 'farm') return ['calendar.php', 'nc_act_activity'];
    if ($type === 'weather_warning') return ['intelligence.php', 'nc_act_recommendation'];
    return ['notifications.php', 'nc_act_default'];
}

/** "Just now", "5 min ago", "3 h ago", "2 d ago" in the page language. */
function vayuma_nc_ago(string $createdAt, ?int $now = null): string
{
    $ts = strtotime($createdAt);
    if (!$ts) return '';
    $diff = max(0, ($now ?? time()) - $ts);
    if ($diff < 60) return vayuma_nc_tr('nc_now');
    if ($diff < 3600) return vayuma_nc_tr('nc_min', intdiv($diff, 60));
    if ($diff < 86400) return vayuma_nc_tr('nc_hour', intdiv($diff, 3600));
    return vayuma_nc_tr('nc_day', intdiv($diff, 86400));
}

/**
 * A display-ready notification. Setup reminders and order notices are
 * re-localised from their dedupe key so they follow the reader's language
 * (other rows keep the text stored at write time).
 */
function vayuma_nc_present(array $n, ?int $now = null): array
{
    $type = (string)($n['type'] ?? '');
    $priority = (string)($n['priority'] ?? 'normal');
    $title = (string)($n['title'] ?? '');
    $body = (string)($n['body'] ?? '');
    $key = (string)($n['dedupe_key'] ?? '');
    $m = [];
    if ($type === 'setup_reminder' && preg_match('/^nc_setup:\d+:([a-z_]+):/', $key, $m)
        && isset(vayuma_nc_dict()['en']['nc_setup_' . $m[1] . '_title'])) {
        $title = vayuma_nc_tr('nc_setup_' . $m[1] . '_title');
        $body = vayuma_nc_tr('nc_setup_' . $m[1] . '_body');
    } elseif ($type === 'order_new' && preg_match('/^order_new_(\d+)$/', $key, $m)) {
        $title = vayuma_nc_tr('nc_order_new_title', (int)$m[1]);
        $body = vayuma_nc_tr('nc_order_new_body');
    } elseif (in_array($type, ['order_accepted', 'order_rejected'], true) && preg_match('/^order_status_(\d+)_(accepted|rejected)$/', $key, $m)) {
        $title = vayuma_nc_tr('nc_order_' . $m[2] . '_title', (int)$m[1]);
        $body = vayuma_nc_tr('nc_order_' . $m[2] . '_body');
    }
    [$url, $labelKey] = vayuma_nc_destination($n);
    $category = vayuma_nc_category($type);
    return [
        'id' => (int)($n['id'] ?? 0),
        'type' => $type,
        'category' => $category,
        'category_label' => vayuma_nc_tr('nc_cat_' . $category),
        'tone' => vayuma_nc_tone($type, $priority),
        'urgent' => $priority === 'urgent',
        'title' => $title,
        'body' => $body,
        'url' => $url,
        'drawer' => vayuma_nc_drawer_key((string)($n['action_url'] ?? '')),
        'action_label' => vayuma_nc_tr($labelKey),
        'created_at' => (string)($n['created_at'] ?? ''),
        'ago' => vayuma_nc_ago((string)($n['created_at'] ?? ''), $now),
        'unread' => empty($n['read_at']),
        'dismissed' => !empty($n['dismissed_at']),
    ];
}

/* ---------------------------------------------------------------- queries */

/**
 * Run the first SQL variant the schema supports (newest columns first).
 * Each variant takes the same bound parameters. Returns rows, or null when
 * every variant failed (table missing / database fault).
 */
function vayuma_nc_select($conn, array $variants, string $types, array $params): ?array
{
    foreach ($variants as $sql) {
        try {
            $stmt = $conn->prepare($sql);
            if (!$stmt) continue;
            $stmt->bind_param($types, ...$params);
            if (!$stmt->execute()) { $stmt->close(); continue; }
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
            return $rows;
        } catch (Throwable $e) {
            // Column not migrated yet: try the next, simpler variant.
        }
    }
    return null;
}

/** True once 2026_12_notification_center.sql added farm_notifications.dismissed_at. */
function vayuma_nc_has_dismiss($conn): bool
{
    static $cache = [];
    $id = spl_object_id($conn);
    if (!array_key_exists($id, $cache)) {
        $cache[$id] = vayuma_nc_select($conn, ['SELECT dismissed_at FROM farm_notifications WHERE user_id = ? LIMIT 1'], 'i', [0]) !== null;
    }
    return $cache[$id];
}

/** Inbox WHERE clause variants: unread, not dismissed, not expired (newest schema first). */
function vayuma_nc_inbox_variants(string $select, string $tail): array
{
    return [
        $select . ' WHERE user_id = ? AND read_at IS NULL AND dismissed_at IS NULL AND (expires_at IS NULL OR expires_at > NOW())' . $tail,
        $select . ' WHERE user_id = ? AND read_at IS NULL AND (expires_at IS NULL OR expires_at > NOW())' . $tail,
        $select . ' WHERE user_id = ? AND read_at IS NULL' . $tail,
    ];
}

/**
 * Unread, undismissed counts for the header bell:
 * ['total','ai','marketplace','setup','farm','subscription','general','urgent','tone'].
 * tone: red | amber | neutral | none.
 */
function vayuma_nc_counts($conn, int $userId): array
{
    $counts = ['total' => 0, 'ai' => 0, 'marketplace' => 0, 'setup' => 0, 'farm' => 0, 'subscription' => 0, 'general' => 0, 'urgent' => 0, 'tone' => 'none'];
    if ($userId < 1) return $counts;
    $rows = vayuma_nc_select($conn, array_merge(
        vayuma_nc_inbox_variants('SELECT type, priority, COUNT(*) AS n FROM farm_notifications', ' GROUP BY type, priority'),
        ["SELECT type, 'normal' AS priority, COUNT(*) AS n FROM farm_notifications WHERE user_id = ? AND read_at IS NULL GROUP BY type"]
    ), 'i', [$userId]) ?? [];
    foreach ($rows as $row) {
        $n = (int)($row['n'] ?? 0);
        $category = vayuma_nc_category((string)$row['type']);
        $counts[$category] += $n;
        $counts['total'] += $n;
        if (($row['priority'] ?? '') === 'urgent') $counts['urgent'] += $n;
    }
    $counts['tone'] = vayuma_nc_bell_tone($counts);
    return $counts;
}

function vayuma_nc_bell_tone(array $counts): string
{
    if (($counts['total'] ?? 0) < 1) return 'none';
    if (($counts['ai'] ?? 0) > 0 || ($counts['urgent'] ?? 0) > 0) return 'red';
    if (($counts['marketplace'] ?? 0) > 0) return 'amber';
    return 'neutral';
}

/** Accessible bell label, e.g. "3 unread notifications, includes AI alerts…". */
function vayuma_nc_bell_label(array $counts): string
{
    $total = (int)($counts['total'] ?? 0);
    if ($total < 1) return vayuma_nc_tr('nc_bell_none');
    $label = $total === 1 ? vayuma_nc_tr('nc_bell_unread_one') : vayuma_nc_tr('nc_bell_unread', $total);
    if (($counts['tone'] ?? '') === 'red') $label .= ', ' . vayuma_nc_tr('nc_bell_ai');
    elseif (($counts['tone'] ?? '') === 'amber') $label .= ', ' . vayuma_nc_tr('nc_bell_market');
    return $label;
}

/** Newest unread, undismissed notifications for the pop-ups (urgent first). */
function vayuma_nc_feed($conn, int $userId, int $limit = 5): array
{
    if ($userId < 1) return [];
    $limit = max(1, min($limit, 20));
    $rows = vayuma_nc_select($conn, array_merge(
        vayuma_nc_inbox_variants('SELECT * FROM farm_notifications', " ORDER BY CASE WHEN priority = 'urgent' THEN 0 ELSE 1 END, id DESC LIMIT " . $limit),
        ['SELECT * FROM farm_notifications WHERE user_id = ? AND read_at IS NULL ORDER BY id DESC LIMIT ' . $limit]
    ), 'i', [$userId]) ?? [];
    $now = time();
    return array_map(static fn($row) => vayuma_nc_present($row, $now), $rows);
}

/** Notification centre list (dismissed rows hidden unless asked for). */
function vayuma_nc_list($conn, int $userId, int $limit = 60, bool $includeDismissed = false): array
{
    if ($userId < 1) return [];
    $limit = max(1, min($limit, 100));
    $tail = ' ORDER BY created_at DESC, id DESC LIMIT ' . $limit;
    $variants = $includeDismissed ? [] : ['SELECT * FROM farm_notifications WHERE user_id = ? AND dismissed_at IS NULL' . $tail];
    $variants[] = 'SELECT * FROM farm_notifications WHERE user_id = ?' . $tail;
    $rows = vayuma_nc_select($conn, $variants, 'i', [$userId]) ?? [];
    $now = time();
    return array_map(static fn($row) => vayuma_nc_present($row, $now), $rows);
}

/** True when the notification exists and belongs to this member. */
function vayuma_nc_owned($conn, int $userId, int $notificationId): bool
{
    if ($userId < 1 || $notificationId < 1) return false;
    $rows = vayuma_nc_select($conn, ['SELECT id FROM farm_notifications WHERE id = ? AND user_id = ? LIMIT 1'], 'ii', [$notificationId, $userId]);
    return !empty($rows);
}

/**
 * Dismiss one of the member's notifications: it leaves the bell, the pop-ups
 * and the default list, and counts as read. Before the migration this is a
 * plain mark-as-read. Returns false when the row is not the member's.
 */
function vayuma_nc_dismiss($conn, int $userId, int $notificationId): bool
{
    if (!vayuma_nc_owned($conn, $userId, $notificationId)) return false;
    if (vayuma_nc_has_dismiss($conn)) {
        try {
            $stmt = $conn->prepare('UPDATE farm_notifications SET dismissed_at = NOW() WHERE user_id = ? AND id = ? AND dismissed_at IS NULL');
            if ($stmt) {
                $stmt->bind_param('ii', $userId, $notificationId);
                $stmt->execute();
                $stmt->close();
            }
        } catch (Throwable $e) {
            error_log('VAYUMA notification dismiss unavailable: ' . get_class($e));
        }
    }
    vayuma_notifications_mark_read($conn, $userId, $notificationId);
    return true;
}

/* ------------------------------------------------------ smart setup nudges */

/** COUNT(*) helper; null when the query fails (unknown state → never nag). */
function vayuma_nc_count($conn, string $sql, int $userId): ?int
{
    $rows = vayuma_nc_select($conn, [$sql], 'i', [$userId]);
    if ($rows === null) return null;
    return (int)($rows[0]['n'] ?? 0);
}

/**
 * Real setup state for this member, in the order they should finish it.
 * Each step: ['key', 'done', 'url']. A step whose state cannot be read is
 * reported as done, so a database fault never produces a wrong nudge.
 */
function vayuma_nc_setup_steps($conn, int $userId, string $role): array
{
    $role = strtolower(trim($role));
    $done = static fn(?int $n): bool => $n === null || $n > 0;
    if ($role === 'buyer') {
        return [['key' => 'buyer', 'done' => $done(vayuma_nc_count($conn, 'SELECT COUNT(*) AS n FROM buyer_profiles WHERE user_id = ?', $userId)), 'url' => 'buyer_profile.php']];
    }
    if ($role === 'consumer') {
        return [['key' => 'consumer', 'done' => $done(vayuma_nc_count($conn, 'SELECT COUNT(*) AS n FROM consumer_profiles WHERE user_id = ?', $userId)), 'url' => 'consumer_profile.php']];
    }
    if ($role !== 'farmer') return [];

    $steps = [];
    $steps[] = ['key' => 'profile', 'done' => $done(vayuma_nc_count($conn, 'SELECT COUNT(*) AS n FROM farmer_profiles WHERE user_id = ?', $userId)), 'url' => 'profile_setup.php'];

    $farm = vayuma_nc_select($conn, ["SELECT f.id, fl.county_id, fl.county_name, fl.latitude FROM farms f LEFT JOIN farm_locations fl ON fl.farm_id = f.id WHERE f.user_id = ? AND f.status = 'active' ORDER BY f.id ASC LIMIT 1"], 'i', [$userId]);
    if ($farm === null) {
        return $steps; // farm tables unavailable: only the profile step is knowable
    }
    $row = $farm[0] ?? null;
    $farmId = (int)($row['id'] ?? 0);
    $hasLocation = $row !== null && ((int)($row['county_id'] ?? 0) > 0 || trim((string)($row['county_name'] ?? '')) !== '');
    $steps[] = ['key' => 'farm', 'farm_id' => $farmId > 0 ? $farmId : null, 'done' => $farmId > 0 && $hasLocation,
        'url' => $farmId > 0 ? 'farm_edit.php?id=' . $farmId . '#gpsCardSection' : 'farm_setup.php?step=identity&start=1'];
    if ($farmId < 1) return $steps;

    $steps[] = ['key' => 'crop', 'farm_id' => $farmId, 'done' => $done(vayuma_nc_count($conn, 'SELECT COUNT(*) AS n FROM farm_crops fc INNER JOIN farms f ON f.id = fc.farm_id WHERE f.user_id = ?', $userId)),
        'url' => 'crops_enterprises.php?farm_id=' . $farmId];
    $steps[] = ['key' => 'gps', 'farm_id' => $farmId, 'done' => !$hasLocation || ($row['latitude'] ?? null) !== null, 'url' => 'farm_edit.php?id=' . $farmId . '#gpsCard'];
    $steps[] = ['key' => 'ai_prefs', 'done' => $done(vayuma_nc_count($conn, 'SELECT COUNT(*) AS n FROM farmer_ai_preferences WHERE user_id = ?', $userId)), 'url' => 'ai_preferences.php'];
    return $steps;
}

/** The setup reminder dedupe prefix for one step. Dedupe keys are global, so
 * the user id is part of it; 'nc_setup:' never collides with the daily plan's
 * 'setup:<farm id>' keys. */
function vayuma_nc_setup_prefix(int $userId, string $step): string
{
    return 'nc_setup:' . $userId . ':' . $step . ':';
}

/**
 * Keep the smart setup reminders in step with reality:
 *   - completed steps: open reminders are resolved (read + dismissed);
 *   - the FIRST unfinished step gets one reminder, unless one is still
 *     open or the member read/dismissed it within the last week.
 * One nudge at a time — the next appears once the current one is done.
 * Throttled per session unless $force (30 min; 20 s while a setup
 * reminder is open, so a finished step disappears almost straight away).
 *
 * A page that already shows its own setup card (the farmer dashboard's Farm
 * Setup Progress / "Getting started") sets $GLOBALS['vayumaNcSetupPush'] =
 * false before the header renders: completed steps are still resolved, but
 * no new reminder is written, so loading that page inserts nothing.
 * Returns ['checked' => bool, 'pushed' => ?step, 'resolved' => int].
 */
function vayuma_nc_setup_sync($conn, int $userId, string $role, bool $force = false, ?array $counts = null): array
{
    $result = ['checked' => false, 'pushed' => null, 'resolved' => 0];
    if ($userId < 1) return $result;
    $mayPush = ($GLOBALS['vayumaNcSetupPush'] ?? true) !== false;
    // An open setup reminder is re-checked every 20 s so a finished step
    // clears by the time the save redirect lands; otherwise every 30 min.
    // Resolve-only checks keep their own clock, so they never delay the
    // next reminder on a page that may push one.
    $hasOpenSetup = $counts !== null && (int)($counts['setup'] ?? 0) > 0;
    if (!$mayPush && !$hasOpenSetup && !$force) return $result; // nothing to resolve
    $interval = $hasOpenSetup ? VAYUMA_NC_SETUP_RECHECK : VAYUMA_NC_SETUP_INTERVAL;
    $clock = $mayPush ? 'vy_nc_setup_at' : 'vy_nc_setup_resolve_at';
    $last = (int)($_SESSION[$clock] ?? 0);
    if (!$force && $last > time() - $interval) return $result;
    if (session_status() === PHP_SESSION_ACTIVE) $_SESSION[$clock] = time();

    $steps = vayuma_nc_setup_steps($conn, $userId, $role);
    $result['checked'] = true;
    $hasDismiss = vayuma_nc_has_dismiss($conn);
    $next = null;
    foreach ($steps as $step) {
        if ($step['done']) {
            $result['resolved'] += vayuma_nc_setup_resolve($conn, $userId, (string)$step['key'], $hasDismiss);
        } elseif ($next === null) {
            $next = $step;
        }
    }
    if ($next === null || !$mayPush) return $result;

    $prefix = vayuma_nc_setup_prefix($userId, (string)$next['key']);
    $latest = vayuma_nc_select($conn, ["SELECT id, read_at, created_at FROM farm_notifications WHERE user_id = ? AND type = 'setup_reminder' AND dedupe_key LIKE ? ORDER BY id DESC LIMIT 1"], 'is', [$userId, $prefix . '%']);
    if ($latest === null) return $result; // ENUM/table not ready: never guess
    $row = $latest[0] ?? null;
    if ($row !== null) {
        if (empty($row['read_at'])) return $result; // still open
        $created = strtotime((string)$row['created_at']) ?: 0;
        if ($created > time() - VAYUMA_NC_SETUP_SNOOZE_DAYS * 86400) return $result; // snoozed
    }
    $ok = vayuma_notification_push(
        $conn,
        $userId,
        'setup_reminder',
        vayuma_nc_tr('nc_setup_' . $next['key'] . '_title'),
        vayuma_nc_tr('nc_setup_' . $next['key'] . '_body'),
        $prefix . date('oW'),
        isset($next['farm_id']) ? (int)$next['farm_id'] : null,
        null,
        null,
        ['priority' => 'normal', 'action_url' => (string)$next['url']]
    );
    if ($ok) $result['pushed'] = (string)$next['key'];
    return $result;
}

/** Resolve open reminders of a completed step. Returns rows changed. */
function vayuma_nc_setup_resolve($conn, int $userId, string $step, bool $hasDismiss): int
{
    $like = vayuma_nc_setup_prefix($userId, $step) . '%';
    $sql = $hasDismiss
        ? "UPDATE farm_notifications SET read_at = NOW(), dismissed_at = NOW() WHERE user_id = ? AND type = 'setup_reminder' AND dedupe_key LIKE ? AND read_at IS NULL"
        : "UPDATE farm_notifications SET read_at = NOW() WHERE user_id = ? AND type = 'setup_reminder' AND dedupe_key LIKE ? AND read_at IS NULL";
    try {
        $stmt = $conn->prepare($sql);
        if (!$stmt) return 0;
        $stmt->bind_param('is', $userId, $like);
        $stmt->execute();
        $changed = max(0, (int)$stmt->affected_rows);
        $stmt->close();
        return $changed;
    } catch (Throwable $e) {
        return 0;
    }
}

/* ------------------------------------------------------------ page bundle */

/**
 * Everything the bell + pop-ups need for this request, computed once:
 * counts (after the smart setup check) and the newest unread items.
 */
function vayuma_nc_state($conn, int $userId, string $role, bool $forceSetup = false): array
{
    $counts = vayuma_nc_counts($conn, $userId);
    $sync = vayuma_nc_setup_sync($conn, $userId, $role, $forceSetup, $counts);
    if ($sync['pushed'] !== null || $sync['resolved'] > 0) {
        $counts = vayuma_nc_counts($conn, $userId);
    }
    return ['counts' => $counts, 'items' => $counts['total'] > 0 ? vayuma_nc_feed($conn, $userId, 5) : []];
}

/** JSON-safe shape of a presented item for the browser. */
function vayuma_nc_client_item(array $item): array
{
    return [
        'id' => $item['id'], 'category' => $item['category'], 'categoryLabel' => $item['category_label'],
        'tone' => $item['tone'], 'title' => $item['title'], 'body' => $item['body'], 'url' => $item['url'],
        'drawer' => $item['drawer'] ?? '', 'action' => $item['action_label'], 'ago' => $item['ago'],
    ];
}

/** Non-identifying, per-member key for the browser's "already shown" store. */
function vayuma_nc_client_key(int $userId): string
{
    return substr(hash('sha256', 'vayuma-nc|' . $userId), 0, 12);
}

/* =====================================================================
   Enhanced Setup Notifications: Progressive journey, milestone
   celebrations, contextual reminders, first-week onboarding.
   ===================================================================== */

/**
 * Setup milestone definitions for the progressive journey.
 * Each milestone: key, title, body, unlock condition key, route, reward.
 */
function vayuma_nc_setup_milestones(): array
{
    // Ordered list of setup milestones (the setup wizard walks them in order;
    // consumers only need the sequence and count, not key lookup).
    return array_values([
        'profile' => [
            'key' => 'profile',
            'title_key' => 'nc_ms_profile_t',
            'body_key' => 'nc_ms_profile_b',
            'route' => 'profile_setup.php',
            'reward' => 'nc_ms_profile_reward',
        ],
        'farm' => [
            'key' => 'farm',
            'title_key' => 'nc_ms_farm_t',
            'body_key' => 'nc_ms_farm_b',
            'route' => 'my_farms.php',
            'reward' => 'nc_ms_farm_reward',
        ],
        'crop' => [
            'key' => 'crop',
            'title_key' => 'nc_ms_crop_t',
            'body_key' => 'nc_ms_crop_b',
            'route' => 'crops_enterprises.php',
            'reward' => 'nc_ms_crop_reward',
        ],
        'gps' => [
            'key' => 'gps',
            'title_key' => 'nc_ms_gps_t',
            'body_key' => 'nc_ms_gps_b',
            'route' => 'farm_edit.php',
            'reward' => 'nc_ms_gps_reward',
        ],
        'ai_prefs' => [
            'key' => 'ai_prefs',
            'title_key' => 'nc_ms_ai_t',
            'body_key' => 'nc_ms_ai_b',
            'route' => 'ai_preferences.php',
            'reward' => 'nc_ms_ai_reward',
        ],
        'calendar' => [
            'key' => 'calendar',
            'title_key' => 'nc_ms_calendar_t',
            'body_key' => 'nc_ms_calendar_b',
            'route' => 'calendar.php',
            'reward' => 'nc_ms_calendar_reward',
        ],
        'first_listing' => [
            'key' => 'first_listing',
            'title_key' => 'nc_ms_listing_t',
            'body_key' => 'nc_ms_listing_b',
            'route' => 'add_produce.php',
            'reward' => 'nc_ms_listing_reward',
        ],
    ]);
}

/**
 * Compute which setup milestones are complete for this member.
 * Returns ['completed' => [keys], 'current' => step-key-or-null, 'percent' => int].
 * Degrades gracefully when tables are missing.
 */
function vayuma_nc_setup_milestone_state($conn, int $userId, string $role): array
{
    $steps = vayuma_nc_setup_steps($conn, $userId, $role);
    $milestones = vayuma_nc_setup_milestones();
    $completed = [];
    $current = null;
    $total = count($milestones);
    $doneCount = 0;

    // Map step keys to milestone keys
    $stepKeyToMilestone = [
        'profile' => 'profile', 'farm' => 'farm', 'crop' => 'crop',
        'gps' => 'gps', 'ai_prefs' => 'ai_prefs',
    ];

    foreach ($steps as $step) {
        $key = $step['key'];
        if ($step['done']) {
            $completed[] = $key;
            $doneCount++;
        } elseif ($current === null) {
            $current = $key;
        }
    }

    // If no steps exist (e.g., buyer/consumer), mark the single step as done
    if ($total === 0 && !empty($steps) && $steps[0]['done'] ?? false) {
        $completed[] = $steps[0]['key'];
        $doneCount = 1;
        $total = 1;
    }

    $percent = $total > 0 ? (int)round(($doneCount / $total) * 100) : 100;
    if ($percent > 100) $percent = 100;

    return ['completed' => $completed, 'current' => $current, 'percent' => $percent];
}

/**
 * Contextual setup reminders based on actual farm state.
 * Returns reminders that fire when specific conditions are met:
 *   - Farm created but no GPS → location reminder
 *   - Crops added but no planting dates → planting date reminder
 *   - Profile complete but no calendar → calendar reminder
 *   - Everything complete but no produce listed → first listing reminder
 *
 * Each reminder is dedupe-keyed so it fires once per condition per ISO week.
 */
function vayuma_nc_contextual_setup_reminders($conn, int $userId, array $farm, array $crops, ?array $progress): array
{
    $reminders = [];
    if ($userId < 1) return $reminders;
    $today = vayuma_intel_today();
    $isoWeek = date('oW', strtotime($today));

    // Farm exists but GPS not set
    $farmId = (int)($farm['id'] ?? 0);
    $hasGps = $farmId > 0
        && isset($farm['latitude']) && is_numeric($farm['latitude'])
        && isset($farm['longitude']) && is_numeric($farm['longitude']);
    if ($farmId > 0 && !$hasGps) {
        $key = 'nc_ctx:gps:' . $userId . ':' . $isoWeek;
        $reminders[] = [
            'type' => 'setup_reminder',
            'title' => vayuma_nc_tr('nc_ctx_gps_title'),
            'body' => vayuma_nc_tr('nc_ctx_gps_body'),
            'dedupe_key' => $key,
            'farm_id' => $farmId,
            'action_url' => 'farm_edit.php?id=' . $farmId . '#gpsCard',
            'priority' => 'normal',
        ];
    }

    // Crops exist but none have planting dates
    $cropsWithoutDate = 0;
    foreach ($crops as $crop) {
        if (empty($crop['planting_date']) && empty($crop['establishment_date'])) {
            $cropsWithoutDate++;
        }
    }
    if ($cropsWithoutDate > 0 && $farmId > 0) {
        $key = 'nc_ctx:planting:' . $userId . ':' . $isoWeek;
        $reminders[] = [
            'type' => 'setup_reminder',
            'title' => vayuma_nc_tr('nc_ctx_planting_title', $cropsWithoutDate),
            'body' => vayuma_nc_tr('nc_ctx_planting_body'),
            'dedupe_key' => $key,
            'farm_id' => $farmId,
            'action_url' => 'crops_enterprises.php?farm_id=' . $farmId,
            'priority' => 'normal',
        ];
    }

    // Profile and farm complete but no calendar activities
    $farmComplete = $farmId > 0 && $hasGps;
    if ($farmComplete && $cropsWithoutDate === 0 && count($crops) > 0) {
        $hasCalendar = false;
        try {
            $stmt = $conn->prepare('SELECT COUNT(*) AS n FROM farm_calendar_activities WHERE farm_id = ? LIMIT 1');
            if ($stmt) {
                $stmt->bind_param('i', $farmId);
                $stmt->execute();
                $hasCalendar = (int)($stmt->get_result()->fetch_assoc()['n'] ?? 0) > 0;
                $stmt->close();
            }
        } catch (Throwable $e) {
            // table may not exist
        }
        if (!$hasCalendar) {
            $key = 'nc_ctx:calendar:' . $userId . ':' . $isoWeek;
            $reminders[] = [
                'type' => 'setup_reminder',
                'title' => vayuma_nc_tr('nc_ctx_calendar_title'),
                'body' => vayuma_nc_tr('nc_ctx_calendar_body'),
                'dedupe_key' => $key,
                'farm_id' => $farmId,
                'action_url' => 'calendar.php',
                'priority' => 'normal',
            ];
        }
    }

    // Everything complete but no produce listed
    $hasListing = false;
    try {
        $stmt = $conn->prepare('SELECT COUNT(*) AS n FROM produce_listings WHERE farmer_id = ? LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $hasListing = (int)($stmt->get_result()->fetch_assoc()['n'] ?? 0) > 0;
            $stmt->close();
        }
    } catch (Throwable $e) {
        // table may not exist
    }
    if ($farmComplete && $cropsWithoutDate === 0 && count($crops) > 0 && !$hasListing) {
        $key = 'nc_ctx:listing:' . $userId . ':' . $isoWeek;
        $reminders[] = [
            'type' => 'setup_reminder',
            'title' => vayuma_nc_tr('nc_ctx_listing_title'),
            'body' => vayuma_nc_tr('nc_ctx_listing_body'),
            'dedupe_key' => $key,
            'action_url' => 'add_produce.php',
            'priority' => 'normal',
        ];
    }

    return $reminders;
}

/**
 * First-week onboarding sequence.
 * Returns gentle reminders for members who completed setup within the last 7 days:
 *   - Day 1: "Welcome to VAYUMA" with next actions
 *   - Day 3: "Have you checked the marketplace?"
 *   - Day 7: "How's your first week going?"
 * Dedupe-keyed per member per day so each fires once.
 */
function vayuma_nc_first_week_onboarding($conn, int $userId, string $setupCompletedAt): array
{
    $reminders = [];
    if ($userId < 1 || $setupCompletedAt === '') return $reminders;
    $setupTs = strtotime($setupCompletedAt);
    if ($setupTs === false) return $reminders;
    $nowTs = time();
    $daysSince = (int)floor(($nowTs - $setupTs) / 86400);
    if ($daysSince < 0 || $daysSince > 7) return $reminders;
    $todayStr = date('Y-m-d', $nowTs);

    if ($daysSince <= 1) {
        $key = 'nc_onboard:day1:' . $userId . ':' . $todayStr;
        $reminders[] = [
            'type' => 'setup_complete',
            'title' => vayuma_nc_tr('nc_onboard_day1_title'),
            'body' => vayuma_nc_tr('nc_onboard_day1_body'),
            'dedupe_key' => $key,
            'action_url' => 'farmer_dashboard.php',
            'priority' => 'normal',
        ];
    }
    if ($daysSince >= 3 && $daysSince <= 4) {
        $key = 'nc_onboard:day3:' . $userId . ':' . $todayStr;
        $reminders[] = [
            'type' => 'setup_complete',
            'title' => vayuma_nc_tr('nc_onboard_day3_title'),
            'body' => vayuma_nc_tr('nc_onboard_day3_body'),
            'dedupe_key' => $key,
            'action_url' => 'market_connect.php',
            'priority' => 'normal',
        ];
    }
    if ($daysSince >= 6 && $daysSince <= 7) {
        $key = 'nc_onboard:day7:' . $userId . ':' . $todayStr;
        $reminders[] = [
            'type' => 'setup_complete',
            'title' => vayuma_nc_tr('nc_onboard_day7_title'),
            'body' => vayuma_nc_tr('nc_onboard_day7_body'),
            'dedupe_key' => $key,
            'action_url' => 'intelligence.php',
            'priority' => 'normal',
        ];
    }

    return $reminders;
}

/**
 * Push contextual setup reminders (idempotent via dedupe keys).
 * Safe to call on any page load — duplicates are ignored.
 */
function vayuma_nc_push_contextual_reminders($conn, int $userId, array $reminders): int
{
    if ($userId < 1 || empty($reminders)) return 0;
    $pushed = 0;
    foreach ($reminders as $reminder) {
        $ok = vayuma_notification_push(
            $conn,
            $userId,
            $reminder['type'],
            $reminder['title'],
            $reminder['body'],
            $reminder['dedupe_key'],
            isset($reminder['farm_id']) ? (int)$reminder['farm_id'] : null,
            null,
            null,
            ['priority' => $reminder['priority'] ?? 'normal', 'action_url' => $reminder['action_url'] ?? '']
        );
        if ($ok) $pushed++;
    }
    return $pushed;
}
