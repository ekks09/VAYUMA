<?php
/**
 * VAYUMA — Farmer Dashboard ("Emerald Obsidian" AgriTech Bento Workspace).
 */
session_start();
header('Cache-Control: private, no-store, max-age=0');
require_once __DIR__ . '/includes/escape.php';
require_once __DIR__ . '/includes/language.php';
$simpleShellOnly = true;
$showSidebarMenu = true;
$dashboardShell = true;
$showNav = false;
$mobileNav = true;
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/subscription_guard.php';
require_once __DIR__ . '/includes/subscription_banner.php';
require_once __DIR__ . '/includes/activation_checklist.php';
require_once __DIR__ . '/lib/next_steps.php';
require_once __DIR__ . '/lib/trial_reminders.php';
require_once __DIR__ . '/lib/ai/evaluators.php';
require_once __DIR__ . '/lib/ai/marketplace_signals.php';
require_once __DIR__ . '/includes/farm_workspace.php';
require_once __DIR__ . '/includes/workspace_components.php';
require_once __DIR__ . '/includes/weather_anim.php';
require_once __DIR__ . '/includes/weather_classifier.php';
require_once __DIR__ . '/lib/farmer_dashboard.php';
require_once __DIR__ . '/lib/ledger.php';
require_once __DIR__ . '/includes/components/ledger_sheets.php';
require_once __DIR__ . '/lib/farmer_hub_intelligence.php';
require_once __DIR__ . '/lib/notification_center.php';
require_once __DIR__ . '/includes/dashboard_sync.php';
require_once __DIR__ . '/includes/svg_glyphs.php';

if (!isset($_SESSION["user_id"]) || $_SESSION["logged_in"] !== true) {
    header("Location: login.php");
    exit;
}
if (!isset($_SESSION["role"]) || $_SESSION["role"] !== "farmer") {
    header("Location: dashboard.php");
    exit;
}

/* Phase 1 gate: farmers who never completed setup resume the persisted
   wizard at their saved step; completed accounts bypass straight through.
   ?skip_onboarding=1 records an explicit session bypass. The gate is
   inactive until the setup/sync schema is migrated (pre-migration
   behaviour is unchanged). */
if (($_GET['skip_onboarding'] ?? '') === '1') {
    $_SESSION['setup_bypass'] = 1;
    header('Location: farmer_dashboard.php');
    exit;
}
if (empty($_SESSION['setup_bypass'])) {
    $setupGate = vayuma_setup_gate_state($conn, (int)$_SESSION['user_id']);
    if ($setupGate !== null && empty($setupGate['setup_completed_at'])) {
        header('Location: setup_wizard.php?step=' . $setupGate['setup_current_step']);
        exit;
    }
}

$userId = (int)$_SESSION["user_id"];
$full_name = $_SESSION["full_name"] ?? "Farmer";
$userRole = (string)$_SESSION["role"];
$activePage = basename($_SERVER['PHP_SELF']);

/* Farmer sidebar IA (EN/SW): Overview | Farm care | Sell & manage |
   Insights & services. Labels never truncate (CSS).
   Profile & Settings stays absent here: the sidebar renders it once via the
   shared category link, and skips any profile.php entry declared here. */
$fdNavSw = ($current_language ?? 'en') === 'sw';
$navGroups = [
    $fdNavSw ? 'Muhtasari' : 'Overview' => [
        $fdNavSw ? 'Muhtasari' : 'Overview' => 'farmer_dashboard.php',
        $fdNavSw ? 'Mashamba Yangu' : 'My Farms' => 'my_farms.php',
    ],
    $fdNavSw ? 'Utunzaji wa Shamba' : 'Farm care' => [
        $fdNavSw ? 'Mazao na Mifugo' : 'Crops & Livestock' => 'crops_enterprises.php',
        $fdNavSw ? 'Kazi na Dawa' : 'Tasks & Spray' => 'calendar.php',
        $fdNavSw ? 'Afya ya Mazao' : 'Crop Health' => 'crop_health.php',
        $fdNavSw ? 'Mwongozo wa Hali ya Hewa' : 'Climate Guidance' => 'climate.php',
        $fdNavSw ? 'Uchambuzi wa Udongo' : 'Soil Analysis' => 'soil_analysis.php',
    ],
    $fdNavSw ? 'Uuzaji na Fedha' : 'Sell & manage' => [
        $fdNavSw ? 'Soko' : 'Marketplace' => 'market_connect.php',
        $fdNavSw ? 'Tangaza Mazao Sokoni' : 'List Produce' => 'add_produce.php',
        $fdNavSw ? 'Leja ya Fedha' : 'Cashbook' => 'expenses.php',
    ],
    $fdNavSw ? 'Maarifa na Huduma' : 'Insights & services' => [
        'VAYUMA TRIX AI' => 'feature_access.php?feature=ai',
        $fdNavSw ? 'Alama ya Kilimo' : 'Farming Score' => 'farming_score.php',
        $fdNavSw ? 'Fursa za Mazao' : 'Crop Opportunities' => 'crop_opportunities.php',
        $fdNavSw ? 'Taarifa za Karibu' : 'Local Pulse' => 'community.php',
        $fdNavSw ? 'Miradi ya Serikali' : 'Gov Schemes' => 'schemes.php',
    ],
    $fdNavSw ? 'Akaunti na Usaidizi' : 'Account & support' => [
        $fdNavSw ? 'Msaada' : 'Help & Support' => 'help_support.php',
    ],
];
$navLinks = array_merge(...array_values($navGroups));
$hideSidebarSubscriptionBtn = true;

/* ---------- Workspace data loaded prior to topbar shell ---------- */
$farms = vayuma_farmer_farms($conn, $userId);
$dbFailed = $farms === null;
$farms = $farms ?? [];
$ownedIds = array_map(static fn($f) => (int)($f['id'] ?? 0), $farms);

if (!function_exists('vayuma_fd_format_day')) {
    /** Human day label, never ISO: "Sat, 26 Dec" (spec §12, D25). */
    function vayuma_fd_format_day(string $iso, string $lang = 'en'): string
    {
        try {
            $dt = new DateTimeImmutable($iso, new DateTimeZone('Africa/Nairobi'));
        } catch (Throwable $e) {
            return $iso;
        }
        $enDays = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
        $enMonths = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        return ($enDays[(int)$dt->format('N') - 1] ?? $dt->format('D')) . ', ' . $dt->format('j') . ' ' . ($enMonths[(int)$dt->format('n') - 1] ?? $dt->format('M'));
    }
}
$farmId = (int)($_GET['farm_id'] ?? 0);
if ($farmId < 1 || !in_array($farmId, $ownedIds, true)) $farmId = (int)($_SESSION['active_farm_id'] ?? $_SESSION['fw_farm_id'] ?? 0);
if ($farmId < 1 || !in_array($farmId, $ownedIds, true)) {
    try {
        $activeStmt = $conn->prepare('SELECT active_farm_id FROM farmer_onboarding_progress WHERE user_id=? LIMIT 1');
        if ($activeStmt) {
            $activeStmt->bind_param('i', $userId); $activeStmt->execute();
            $farmId = (int)(($activeStmt->get_result()->fetch_assoc() ?: [])['active_farm_id'] ?? 0);
            $activeStmt->close();
        }
    } catch (Throwable $activeFarmError) { $farmId = 0; }
}
if ($farmId < 1 || !in_array($farmId, $ownedIds, true)) {
    try {
        $primaryStmt = $conn->prepare('SELECT primary_farm_id FROM farmer_intelligence_profiles WHERE user_id=? LIMIT 1');
        if ($primaryStmt) {
            $primaryStmt->bind_param('i', $userId); $primaryStmt->execute();
            $farmId = (int)(($primaryStmt->get_result()->fetch_assoc() ?: [])['primary_farm_id'] ?? 0);
            $primaryStmt->close();
        }
    } catch (Throwable $primaryFarmError) { $farmId = 0; }
}
if ($farmId < 1 || !in_array($farmId, $ownedIds, true)) $farmId = $ownedIds[0] ?? 0;
if ($farmId > 0) { $_SESSION['active_farm_id'] = $farmId; $_SESSION['fw_farm_id'] = $farmId; }
$selectedFarm = null;
foreach ($farms as $f) if ((int)$f['id'] === $farmId) $selectedFarm = $f;

/* Crop lifecycle advance (farmer-tapped stage): ownership + CSRF verified
   server-side; the next stage is computed here, never trusted from the
   client. Persists to farm_crops.current_stage when the stage migration
   has run; pre-migration it flashes an honest error instead of failing. */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (string)($_POST['fd_action'] ?? '') === 'advance_stage') {
    $fdStageToken = (string)($_SESSION['vayuma_csrf_token'] ?? '');
    $fdStageCropId = (int)($_POST['crop_id'] ?? 0);
    $fdStageFarmId = (int)($_POST['farm_id'] ?? 0);
    $fdStageOk = $fdStageToken !== '' && hash_equals($fdStageToken, (string)($_POST['fd_csrf'] ?? ''));
    if ($fdStageOk && $fdStageCropId > 0 && $userId > 0) {
        try {
            $fdStageStmt = $conn->prepare('SELECT fc.* FROM farm_crops fc INNER JOIN farms f ON f.id = fc.farm_id WHERE fc.id = ? AND f.user_id = ? AND f.status = "active" LIMIT 1');
            $fdStageCrop = null;
            if ($fdStageStmt) {
                $fdStageStmt->bind_param('ii', $fdStageCropId, $userId);
                $fdStageStmt->execute();
                $fdStageCrop = $fdStageStmt->get_result()->fetch_assoc() ?: null;
                $fdStageStmt->close();
            }
            if (is_array($fdStageCrop)) {
                $fdStageFarmId = (int)$fdStageCrop['farm_id'];
                $fdStageToday = (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('Y-m-d');
                $fdStageNext = (string)(vayuma_fh_lifecycle($fdStageCrop, $fdStageToday)['next_key'] ?? '');
                if ($fdStageNext !== '' && vayuma_fh_stage_index($fdStageNext) !== null) {
                    $fdUpd = $conn->prepare('UPDATE farm_crops SET current_stage = ?, stage_updated_at = NOW() WHERE id = ?');
                    if (!$fdUpd) throw new RuntimeException('stage column unavailable');
                    $fdUpd->bind_param('si', $fdStageNext, $fdStageCropId);
                    if (!$fdUpd->execute()) throw new RuntimeException('stage update failed');
                    $fdUpd->close();
                    vayuma_farm_activity_log($conn, $fdStageFarmId, $userId, 'crop_stage_advanced', 'Crop stage advanced to ' . $fdStageNext . ' for ' . (string)$fdStageCrop['crop_name']);
                    $_SESSION['stage_flash'] = 'saved';
                } else {
                    $_SESSION['stage_flash'] = 'error';
                }
            } else {
                $_SESSION['stage_flash'] = 'error';
            }
        } catch (Throwable $fdStageError) {
            error_log('VAYUMA stage advance failed: ' . get_class($fdStageError));
            $_SESSION['stage_flash'] = 'error';
        }
    } else {
        $_SESSION['stage_flash'] = 'error';
    }
    header('Location: farmer_dashboard.php?farm_id=' . $fdStageFarmId . '#dash-enterprises');
    exit;
}



/* Livestock daily output log (milk / eggs / feed): ownership + CSRF,
   validated ranges, upsert per farm/enterprise/day. Requires the
   livestock_daily_logs migration; pre-migration it flashes an error. */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (string)($_POST['fd_action'] ?? '') === 'log_livestock') {
    $fdLiveToken = (string)($_SESSION['vayuma_csrf_token'] ?? '');
    $fdLiveSent = (string)($_POST['csrf_token'] ?? ($_POST['fd_csrf'] ?? ''));
    $fdLiveOk = $fdLiveToken !== '' && $fdLiveSent !== '' && hash_equals($fdLiveToken, $fdLiveSent);
    $fdLiveFarmId = (int)($_POST['farm_id'] ?? 0);
    $fdLiveCropId = max(0, (int)($_POST['crop_id'] ?? 0));
    $fdLiveToday = (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('Y-m-d');
    $fdLiveDate = trim((string)($_POST['log_date'] ?? ''));
    $fdLiveMilk = trim((string)($_POST['milk_litres'] ?? ''));
    $fdLiveEggs = trim((string)($_POST['eggs_count'] ?? ''));
    $fdLiveFeed = trim((string)($_POST['feed_stock_days'] ?? ''));
    $fdLiveValidDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $fdLiveDate) === 1
        && $fdLiveDate >= '2000-01-01' && $fdLiveDate <= $fdLiveToday;
    $fdLiveValidNums = ($fdLiveMilk === '' || (is_numeric($fdLiveMilk) && (float)$fdLiveMilk >= 0 && (float)$fdLiveMilk <= 9999))
        && ($fdLiveEggs === '' || (ctype_digit($fdLiveEggs) && (int)$fdLiveEggs <= 100000))
        && ($fdLiveFeed === '' || (ctype_digit($fdLiveFeed) && (int)$fdLiveFeed <= 365));
    $fdLiveHasAny = $fdLiveMilk !== '' || $fdLiveEggs !== '' || $fdLiveFeed !== '';
    if ($fdLiveOk && $fdLiveFarmId > 0 && $userId > 0 && $fdLiveValidDate && $fdLiveValidNums && $fdLiveHasAny) {
        try {
            $fdLiveFarmStmt = $conn->prepare('SELECT id FROM farms WHERE id = ? AND user_id = ? AND status = "active" LIMIT 1');
            $fdLiveFarmOk = false;
            if ($fdLiveFarmStmt) {
                $fdLiveFarmStmt->bind_param('ii', $fdLiveFarmId, $userId);
                $fdLiveFarmStmt->execute();
                $fdLiveFarmOk = $fdLiveFarmStmt->get_result()->fetch_assoc() !== null;
                $fdLiveFarmStmt->close();
            }
            if (!$fdLiveFarmOk) throw new RuntimeException('farm ownership failed');
            if ($fdLiveCropId > 0) {
                $fdLiveCropStmt = $conn->prepare('SELECT id FROM farm_crops WHERE id = ? AND farm_id = ? LIMIT 1');
                $fdLiveCropOk = false;
                if ($fdLiveCropStmt) {
                    $fdLiveCropStmt->bind_param('ii', $fdLiveCropId, $fdLiveFarmId);
                    $fdLiveCropStmt->execute();
                    $fdLiveCropOk = $fdLiveCropStmt->get_result()->fetch_assoc() !== null;
                    $fdLiveCropStmt->close();
                }
                if (!$fdLiveCropOk) throw new RuntimeException('enterprise ownership failed');
            }
            $fdLiveExistingId = 0;
            $fdLiveSel = $fdLiveCropId > 0
                ? $conn->prepare('SELECT id FROM livestock_daily_logs WHERE user_id = ? AND farm_id = ? AND crop_id = ? AND log_date = ? LIMIT 1')
                : $conn->prepare('SELECT id FROM livestock_daily_logs WHERE user_id = ? AND farm_id = ? AND crop_id IS NULL AND log_date = ? LIMIT 1');
            if (!$fdLiveSel) throw new RuntimeException('livestock logs table unavailable');
            if ($fdLiveCropId > 0) $fdLiveSel->bind_param('iiis', $userId, $fdLiveFarmId, $fdLiveCropId, $fdLiveDate);
            else $fdLiveSel->bind_param('iis', $userId, $fdLiveFarmId, $fdLiveDate);
            $fdLiveSel->execute();
            $fdLiveRow = $fdLiveSel->get_result()->fetch_assoc();
            $fdLiveSel->close();
            if (is_array($fdLiveRow)) $fdLiveExistingId = (int)$fdLiveRow['id'];
            // Dynamic column list: only provided metrics are written, so
            // omitted fields stay NULL on insert / unchanged on update
            // (mysqli type binding would otherwise coerce nulls to 0).
            $fdLiveCols = [];
            $fdLiveTypes = '';
            $fdLiveVals = [];
            if ($fdLiveMilk !== '') { $fdLiveCols[] = 'milk_litres = ?'; $fdLiveTypes .= 'd'; $fdLiveVals[] = (float)$fdLiveMilk; }
            if ($fdLiveEggs !== '') { $fdLiveCols[] = 'eggs_count = ?'; $fdLiveTypes .= 'i'; $fdLiveVals[] = (int)$fdLiveEggs; }
            if ($fdLiveFeed !== '') { $fdLiveCols[] = 'feed_stock_days = ?'; $fdLiveTypes .= 'i'; $fdLiveVals[] = (int)$fdLiveFeed; }
            if ($fdLiveExistingId > 0) {
                $fdLiveUpd = $conn->prepare('UPDATE livestock_daily_logs SET ' . implode(', ', $fdLiveCols) . ' WHERE id = ?');
                if (!$fdLiveUpd) throw new RuntimeException('livestock update unavailable');
                $fdLiveTypes .= 'i';
                $fdLiveVals[] = $fdLiveExistingId;
                $fdLiveUpd->bind_param($fdLiveTypes, ...$fdLiveVals);
                if (!$fdLiveUpd->execute()) throw new RuntimeException('livestock update failed');
                $fdLiveUpd->close();
            } elseif ($fdLiveCropId > 0) {
                $fdLiveIns = $conn->prepare('INSERT INTO livestock_daily_logs (user_id, farm_id, crop_id, log_date, ' . implode(', ', array_map(static fn($c) => str_replace(' = ?', '', $c), $fdLiveCols)) . ') VALUES (?, ?, ?, ?' . str_repeat(', ?', count($fdLiveCols)) . ')');
                if (!$fdLiveIns) throw new RuntimeException('livestock insert unavailable');
                $fdLiveIns->bind_param('iiis' . $fdLiveTypes, $userId, $fdLiveFarmId, $fdLiveCropId, $fdLiveDate, ...$fdLiveVals);
                if (!$fdLiveIns->execute()) throw new RuntimeException('livestock insert failed');
                $fdLiveIns->close();
            } else {
                $fdLiveIns = $conn->prepare('INSERT INTO livestock_daily_logs (user_id, farm_id, log_date, ' . implode(', ', array_map(static fn($c) => str_replace(' = ?', '', $c), $fdLiveCols)) . ') VALUES (?, ?, ?' . str_repeat(', ?', count($fdLiveCols)) . ')');
                if (!$fdLiveIns) throw new RuntimeException('livestock insert unavailable');
                $fdLiveIns->bind_param('iis' . $fdLiveTypes, $userId, $fdLiveFarmId, $fdLiveDate, ...$fdLiveVals);
                if (!$fdLiveIns->execute()) throw new RuntimeException('livestock insert failed');
                $fdLiveIns->close();
            }
            vayuma_farm_activity_log($conn, $fdLiveFarmId, $userId, 'livestock_output_logged', 'Livestock output logged for ' . $fdLiveDate);
            $_SESSION['livestock_flash'] = 'saved';
        } catch (Throwable $fdLiveError) {
            error_log('VAYUMA livestock log failed: ' . get_class($fdLiveError));
            $_SESSION['livestock_flash'] = 'error';
        }
    } else {
        $_SESSION['livestock_flash'] = 'error';
    }
    header('Location: farmer_dashboard.php?farm_id=' . $fdLiveFarmId . '#dash-enterprises');
    exit;
}

/* The workspace bar below owns the greeting and farm switcher; the shared
   header carries language, notifications and the profile menu (Phase 3:
   Staff Access entries were removed from the top bar and dropdown). */
$bootSkeleton = 'farmer';
$topbarLanguage = 'compact';
$hideTopbarTrialPill = true;
$showTopbarProfilePill = true;
$fdShell = true;
$GLOBALS['vayumaNcSetupPush'] = false;
require_once __DIR__ . '/includes/ui_simple.php';
// 2026-12-12 user order: the AI launcher returns as the floating button
// (bottom-right, clear of the bottom panel); the header entry is gone.

/* Verification status for the farmer's stakeholder profile. */
$verificationStatus = null;
try {
    $stmt = $conn->prepare('SELECT verification_status FROM stakeholder_profiles WHERE user_id=? LIMIT 1');
    if ($stmt) {
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $vrow = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $verificationStatus = $vrow['verification_status'] ?? null;
    }
} catch (Throwable $e) {
    $verificationStatus = null;
}

$crops = $farmId > 0 ? vayuma_farm_crops($conn, $farmId) : [];
$livestockMetrics = ['milk_today' => null, 'milk_avg7' => null, 'eggs_today' => null, 'feed_stock_days' => null, 'last_date' => null];
if (!$dbFailed && $farmId > 0 && function_exists('vayuma_fh_livestock_metrics')) {
    $livestockMetrics = vayuma_fh_livestock_metrics($conn, $userId, $farmId);
}
$progress = null;
try {
    $stmt = $conn->prepare('SELECT current_step, identity_done, location_done, baseline_done, review_done, active_farm_id, agronomic_consent_at FROM farmer_onboarding_progress WHERE user_id=? LIMIT 1');
    if ($stmt) {
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $progress = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
    }
} catch (Throwable $e) {
    $progress = null;
}
$completeness = $selectedFarm ? vayuma_farm_completeness($selectedFarm, null, [], $progress) : null;
if ($selectedFarm) {
    try {
        $locStmt = $conn->prepare('SELECT farm_id, county_id, county_name, sub_county_name, ward_name, village, latitude, longitude, location_source FROM farm_locations WHERE farm_id=? LIMIT 1');
        if ($locStmt) {
            $locStmt->bind_param('i', $farmId);
            $locStmt->execute();
            $selLoc = $locStmt->get_result()->fetch_assoc() ?: null;
            $locStmt->close();
            // Schema-optional enrichment beside the pinned read; degrades to
            // name/GPS-based location state on legacy schemas.
            if ($selLoc !== null) {
                try {
                    $verificationColumn = vayuma_schema_select($conn, 'farm_locations', '', 'verification_status', "''", 'verification_status');
                    if ($verificationColumn !== null && strpos($verificationColumn, "''") === false) {
                        $locExtraStmt = $conn->prepare('SELECT ' . $verificationColumn . ' FROM farm_locations WHERE farm_id=? LIMIT 1');
                        if ($locExtraStmt) {
                            $locExtraStmt->bind_param('i', $farmId);
                            $locExtraStmt->execute();
                            $locExtraRow = $locExtraStmt->get_result()->fetch_assoc() ?: null;
                            $locExtraStmt->close();
                            if ($locExtraRow) $selLoc = array_merge($selLoc, $locExtraRow);
                        }
                    }
                } catch (Throwable $locExtraError) {
                    /* verification badge degrades silently */
                }
            }
            $completeness = vayuma_farm_completeness($selectedFarm, $selLoc, $crops, $progress);
        }
    } catch (Throwable $e) {
        /* completeness stays partial rather than lying */
    }
}

$activities = vayuma_recent_farm_activities($conn, $userId, 5);

/* All-time farm ledger summary for the cashflow cards. Best-effort: every
   total renders an explicit unavailable state when the ledger cannot load. */
$cashSummary = null;
$fdLedgerSum = null;
$fdCashbookSum = null;
if (!$dbFailed && $farmId > 0) {
    try {
        require_once __DIR__ . '/lib/farm_expenses.php';
        $cashSummary = vayuma_expense_season_summary($conn, $userId, $farmId);
        require_once __DIR__ . '/lib/ledger.php';
        $fdLedgerSum = vayuma_ledger_summary($conn, $userId, $farmId, 'all');
        try {
            $fdCashbookSum = vayuma_ledger_summary($conn, $userId, $farmId, 'season');
        } catch (Throwable $fdCashbookError) {
            error_log('VAYUMA seasonal cashbook skipped: ' . get_class($fdCashbookError));
            $fdCashbookSum = $fdLedgerSum;
        }
    } catch (Throwable $e) {
        error_log('VAYUMA dashboard cashflow skipped: ' . get_class($e));
        $cashSummary = null;
    }
}

/* 2026-12-11: ONE consolidated money intelligence report across ALL
   expenditure (expense ledger + smart-log journal + recorded sales),
   powered by the data-analysis model. Feeds the single money card. */
$fdMoneyReport = null;
if (!$dbFailed && $farmId > 0) {
    try {
        require_once __DIR__ . '/lib/farm_data_analysis.php';
        require_once __DIR__ . '/lib/farm_season_engine.php';
        $fdMoneyReport = vayuma_se_money_report($conn, $userId, $farmId, null, $fdLang ?? null);
    } catch (Throwable $e) {
        error_log('VAYUMA dashboard money report skipped: ' . get_class($e));
        $fdMoneyReport = null;
    }
}

/* Calendar priorities, unread count & pending recommendations. Every dashboard
   date anchors to Africa/Nairobi (EAT) — never the server zone. */
require_once __DIR__ . '/lib/agronomy_scheduler.php';
$fdEatToday = new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi'));
$fdTodayIso = $fdEatToday->format('Y-m-d');
$fdWindowStart = $fdEatToday->modify('-30 days')->format('Y-m-d');
$fdWindowEnd = $fdEatToday->modify('+7 days')->format('Y-m-d');
$fdCalendarMonthStart = $fdEatToday->modify('first day of this month');
$fdCalendarMonthEnd = $fdEatToday->modify('last day of this month');
$fdCalendarQueryEnd = max($fdWindowEnd, $fdCalendarMonthEnd->format('Y-m-d'));
$cal = [];
$priorities = ['due_today' => [], 'overdue' => [], 'upcoming' => []];
$unread = 0;
if (!$dbFailed && $farmId > 0) {
    try {
        $cal = vayuma_calendar_activities($conn, $userId, $farmId, null, null, null, null, $fdWindowStart, $fdCalendarQueryEnd, 300) ?? [];
        foreach ($cal as $a) {
            $st = $a['effective_status'];
            if ($st === 'overdue') $priorities['overdue'][] = $a;
            elseif ($st === 'due_today') $priorities['due_today'][] = $a;
            elseif ($st === 'due_soon' || ($st === 'scheduled' && $a['scheduled_date'] <= $fdWindowEnd)) $priorities['upcoming'][] = $a;
        }
    } catch (Throwable $e) {
        error_log('VAYUMA dashboard calendar card skipped: ' . substr($e->getMessage(), 0, 160));
    }
    try {
        $unread = vayuma_notifications_unread_count($conn, $userId);
    } catch (Throwable $e) {
        error_log('VAYUMA dashboard unread count skipped: ' . substr($e->getMessage(), 0, 160));
    }
}

$fdCalendarActivities = [];
foreach ($cal as $fdCalendarActivity) {
    $fdCalendarDate = substr(trim((string)($fdCalendarActivity['scheduled_date'] ?? '')), 0, 10);
    if ($fdCalendarDate < $fdCalendarMonthStart->format('Y-m-d') || $fdCalendarDate > $fdCalendarMonthEnd->format('Y-m-d')) continue;
    $fdCalendarTitle = trim((string)($fdCalendarActivity['title'] ?? $fdCalendarActivity['activity_title'] ?? $fdCalendarActivity['activity_name'] ?? ''));
    if ($fdCalendarTitle === '') continue;
    $fdCalendarActivities[$fdCalendarDate][] = [
        'title' => $fdCalendarTitle,
        'status' => (string)($fdCalendarActivity['effective_status'] ?? $fdCalendarActivity['status'] ?? 'scheduled'),
        'category' => strtolower((string)($fdCalendarActivity['category'] ?? $fdCalendarActivity['activity_type'] ?? 'task')),
    ];
}
$fdCalendarOffset = (int)$fdCalendarMonthStart->format('N') - 1;
$fdCalendarDaysInMonth = (int)$fdCalendarMonthEnd->format('j');
$fdCalendarCellCount = (int)(ceil(($fdCalendarOffset + $fdCalendarDaysInMonth) / 7) * 7);
$fdCalendarGridStart = $fdCalendarMonthStart->modify('-' . $fdCalendarOffset . ' days');
$fdCalendarCells = [];
for ($fdCalendarIndex = 0; $fdCalendarIndex < $fdCalendarCellCount; $fdCalendarIndex++) {
    $fdCalendarDate = $fdCalendarGridStart->modify('+' . $fdCalendarIndex . ' days');
    $fdCalendarIso = $fdCalendarDate->format('Y-m-d');
    $fdCalendarCells[] = [
        'date' => $fdCalendarIso,
        'day' => (int)$fdCalendarDate->format('j'),
        'in_month' => $fdCalendarDate->format('Y-m') === $fdEatToday->format('Y-m'),
        'is_today' => $fdCalendarIso === $fdTodayIso,
        'tasks' => $fdCalendarActivities[$fdCalendarIso] ?? [],
    ];
}

if (empty($_SESSION['vayuma_csrf_token'])) $_SESSION['vayuma_csrf_token'] = bin2hex(random_bytes(32));
$fdLang = vayuma_fd_lang($current_language ?? null);
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$fdWeekdayNames = explode(',', vayuma_fd_tr('fd_tl_days', $fdLang));
$fdMonthNames = explode(',', vayuma_fd_tr('fd_tl_months', $fdLang));
$fdEatDateLabel = trim(($fdWeekdayNames[(int)$fdEatToday->format('N') - 1] ?? $fdEatToday->format('D'))
    . ', ' . $fdEatToday->format('d') . ' '
    . ($fdMonthNames[(int)$fdEatToday->format('n') - 1] ?? $fdEatToday->format('M'))
    . ' ' . $fdEatToday->format('Y'));
$greetName = trim($full_name) !== '' ? $full_name : 'Farmer';
$firstName = trim((string)(explode(' ', $greetName)[0] ?? $greetName));

/* Setup progress state */
$vayumaActivation = vayuma_activation_steps($conn, $userId, (string)($_SESSION['role'] ?? 'farmer'));
$fdSetup = ['open' => false, 'steps' => [], 'missing_planting' => [], 'active' => null, 'primary' => null, 'secondary' => null];
$fdLocationDone = false;
try {
    foreach ($completeness['items'] ?? [] as $fdItem) if ($fdItem['key'] === 'location') $fdLocationDone = (bool)$fdItem['done'];
    $fdSetup = vayuma_fd_setup_state([
        'location' => $fdLocationDone,
        'crops' => $crops,
        'farm_id' => $farmId,
        'payout' => trim((string)($_SESSION['phone'] ?? '')) !== '',
    ], $fdLang);
} catch (Throwable $e) {
    error_log('VAYUMA farm setup card skipped: ' . get_class($e));
}
$fdFarmHasArea = is_numeric($selectedFarm['farm_size'] ?? null) && (float)$selectedFarm['farm_size'] > 0;
$fdFarmHasDetails = $selectedFarm !== null && $fdLocationDone && $fdFarmHasArea;
$fdFarmHasActiveCrops = !empty($crops);
$fdFarmConfigured = $fdFarmHasDetails && $fdFarmHasActiveCrops;
$fdShowSetupBlueprint = !$dbFailed && !$fdFarmConfigured;
$fdSetupShown = !$dbFailed && $fdFarmConfigured && !empty($fdSetup['open']);
$vayumaChecklistOpen = ($vayumaActivation && !$vayumaActivation['all_done']) || $fdSetupShown || $fdShowSetupBlueprint;

/* Sync trial reminders, deterministic evaluators & marketplace demand signals */
vayuma_trial_reminders_sync($conn, $userId);
vayuma_ai_evaluator_sync($conn, $userId, (string)($_SESSION['role'] ?? 'farmer'));
vayuma_ai_marketplace_signals($conn, $userId);

/* Daily checklist state + AI Support availability */
$fdAiOn = false;
$dailyPlanExcludeIds = [];
$dpState = null;
try {
    require_once __DIR__ . '/lib/farm_daily_plan.php';
    $fdAiOn = vayuma_dp_ai_available();
    if (!$dbFailed && $selectedFarm && $farmId > 0) {
        $dpState = vayuma_daily_plan_ensure($conn, $userId, $farmId, [
            'farm' => $selectedFarm,
            'crops' => $crops,
            'network' => false,
        ]);
    }
} catch (Throwable $e) {
    error_log('VAYUMA daily plan card skipped: ' . get_class($e));
    $fdAiOn = false;
}

/* Contextual intelligence supplies a real next task for Today's Focus. */
$intelTodos = [];
$intelPlanKeys = [];
try {
    require_once __DIR__ . '/lib/farm_intelligence.php';
    if (!$dbFailed && $selectedFarm && $farmId > 0) {
        foreach ((array)($dpState['items'] ?? []) as $dpItem) {
            if (!empty($dpItem['item_key'])) $intelPlanKeys[] = (string)$dpItem['item_key'];
        }
        $intelProfile = vayuma_intel_profile($conn, $userId);
        $intelDate = vayuma_intel_today();
        $intelWx = vayuma_intel_weather_day($conn, $selectedFarm, $intelDate);
        $intelTodoState = vayuma_intel_ensure_todos($conn, $userId, $farmId, [
            'farm' => $selectedFarm, 'crops' => $crops, 'weather' => $intelWx,
            'date' => $intelDate, 'profile' => $intelProfile,
            'plan_keys' => $intelPlanKeys, 'lang' => $current_language ?? null,
        ]);
        if (!empty($intelTodoState['ok'])) {
            $intelTodos = (array)($intelTodoState['todos'] ?? []);
            vayuma_intel_push_daily($conn, $userId, $farmId, [], $intelTodos, $intelDate);
        }
    }
} catch (Throwable $e) {
    error_log('VAYUMA focus intelligence skipped: ' . get_class($e));
    $intelTodos = [];
}
foreach ((array)($dpState['items'] ?? []) as $dpItem) {
    if ((string)($dpItem['msg_key'] ?? '') === 'dp_crop_nodate') continue;
    if (!empty($dpItem['activity_id'])) $dailyPlanExcludeIds[] = (int)$dpItem['activity_id'];
}
$fdAiHtml = vayuma_fd_render_ai($fdAiOn, $fdLang);

/* Trust badge HTML for Farm Hero Card */
$trustBadgeHtml = '';
if ($verificationStatus !== null) {
    $trust_status = $verificationStatus ?? 'unverified';
    $trust_label = $verificationStatus === 'verified' ? vayuma_fd_tr('fd_account_verified', $fdLang) : ($verificationStatus === 'pending' ? vayuma_fd_tr('fd_account_verification_pending', $fdLang) : vayuma_fd_tr('fd_account_unverified', $fdLang));
    ob_start();
    require __DIR__ . '/includes/trust_badge.php';
    $trustBadgeHtml = (string)ob_get_clean();
}

          /* Use the shared weather service so the dashboard can reuse a fresh
             farm forecast or show its last saved reading during provider
             outages. If no farm coordinates resolve, keep the existing
             saved-place geocoder and county-centroid fallback. */
          $syncOpenCount = 0;
          $liveWxPayload = null;
          try {
              require_once __DIR__ . '/lib/farm_weather_live.php';
              require_once __DIR__ . '/app/Services/WeatherService.php';
              $weatherBundle = $farmId > 0
                  ? (new \Vayuma\Services\WeatherService($conn))->getWeatherForFarm($farmId, $userId)
                  : ['ok' => false, 'code' => 'missing_coordinates'];
              $weatherFarm = is_array($weatherBundle['farm'] ?? null) ? $weatherBundle['farm'] : [];
              $liveCoords = [
                  'lat' => $weatherFarm['latitude'] ?? null,
                  'lon' => $weatherFarm['longitude'] ?? null,
                  'label' => (string)($weatherFarm['label'] ?? $weatherFarm['county'] ?? ''),
                  'mode' => (string)($weatherFarm['mode'] ?? 'none'),
                  'approximate' => !empty($weatherFarm['approximate']),
              ];
              $liveWx = vayuma_livewx_from_service_bundle($weatherBundle);

              if (($weatherBundle['code'] ?? '') === 'missing_coordinates') {
                  $fdSelLoc = null;
                  try {
                      $verificationColumn = vayuma_schema_select($conn, 'farm_locations', '', 'verification_status', "''", 'verification_status');
                      $fdLocStmt = $conn->prepare('SELECT farm_id, county_id, sub_county_id, ward_id, county_name, sub_county_name, ward_name, village, latitude, longitude, location_source, ' . $verificationColumn . ' FROM farm_locations WHERE farm_id=? LIMIT 1');
                      if ($fdLocStmt) {
                          $fdLocStmt->bind_param('i', $farmId);
                          $fdLocStmt->execute();
                          $fdSelLoc = $fdLocStmt->get_result()->fetch_assoc() ?: null;
                          $fdLocStmt->close();
                      }
                  } catch (Throwable $fdLocError) {
                      $fdSelLoc = null;
                  }
                  $liveCoords = vayuma_livewx_ensure_farm_coords($conn, $farmId, is_array($selectedFarm) ? $selectedFarm : [], $fdSelLoc);
                  if ($liveCoords['lat'] !== null && $liveCoords['lon'] !== null) {
                      $liveWx = vayuma_livewx_fetch((float)$liveCoords['lat'], (float)$liveCoords['lon']);
                  }
              }
              // Do not repeat the same upstream request when the shared service
              // is unavailable or a valid cached bundle cannot be adapted.
              // The legacy compact call above is reserved for locations that
              // exist only in older profile/onboarding records.
              $liveWxPayload = [
                  'wx' => $liveWx, 'coords' => $liveCoords, 'farm_id' => $farmId,
                  'is_stale' => !empty($weatherBundle['is_stale']),
              ];
          } catch (Throwable $liveWxError) {
              error_log('VAYUMA live weather unavailable: ' . get_class($liveWxError));
              $liveWxPayload = null;
          }

/* Greeting string */
$hourEastAfrica = (int)(new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('G');
$greetKey = $hourEastAfrica < 12 ? 'fd_greet_morning' : ($hourEastAfrica < 17 ? 'fd_greet_afternoon' : 'fd_greet_evening');
$heroGreeting = vayuma_fd_tr($greetKey, $fdLang, $firstName);
$greetL1Key = $greetKey . '_l1';
$heroGreetingL1 = vayuma_fd_tr($greetL1Key, $fdLang);
?>

<?php
/* -------------------------------------------------------------------------
   Rebuilt overview view. All values below come from the existing server-side
   loaders above; unavailable readings stay explicitly unavailable.
   ------------------------------------------------------------------------- */
$fdZoneWx = is_array($liveWxPayload['wx'] ?? null) ? $liveWxPayload['wx'] : null;
$fdZoneStale = !empty($liveWxPayload['is_stale']);
$fdZonePlace = function_exists('vayuma_livewx_place_label')
    ? vayuma_livewx_place_label(is_array($selectedFarm) ? $selectedFarm : [], is_array($selLoc ?? null) ? $selLoc : [])
    : trim((string)($selectedFarm['farm_name'] ?? ''));
$fdZoneApprox = ($liveWxPayload['coords']['mode'] ?? '') === 'county' && !empty($liveWxPayload['coords']['approximate']);
$fdZoneCond = '';
$fdZoneTemp = null;
$fdZoneFeelsLike = null;
$fdZoneDewPoint = null;
$fdZoneRain = null;
$fdZoneHumidity = null;
$fdZoneWind = null;
$fdZoneWindCompass = '';
$fdZoneSoilMoisture = null;
$fdZoneSoilPercent = null;
$fdZoneVerdict = '';
$fdZoneTone = 'info';
$fdZoneUpdated = '';
if ($fdZoneWx !== null) {
    try {
        $fdZoneCurrentWeather = vayuma_classify_weather(
            isset($fdZoneWx['code']) && is_numeric($fdZoneWx['code']) ? (int)$fdZoneWx['code'] : -1,
            isset($fdZoneWx['precip']) && is_numeric($fdZoneWx['precip']) ? (float)$fdZoneWx['precip'] : null,
            isset($fdZoneWx['rain_prob']) && is_numeric($fdZoneWx['rain_prob']) ? (int)round((float)$fdZoneWx['rain_prob']) : 0,
            isset($fdZoneWx['wind']) && is_numeric($fdZoneWx['wind']) ? (float)$fdZoneWx['wind'] : null
        );
        $fdZoneCond = (string)$fdZoneCurrentWeather['label'];
        if ($fdLang === 'sw') $fdZoneCond = vayuma_classify_weather_sw($fdZoneCond);
    } catch (Throwable $e) { $fdZoneCond = ''; }
    $fdZoneTemp = isset($fdZoneWx['temp']) && is_numeric($fdZoneWx['temp']) ? (float)$fdZoneWx['temp'] : null;
    $fdZoneFeelsLike = isset($fdZoneWx['feels_like']) && is_numeric($fdZoneWx['feels_like']) ? (float)$fdZoneWx['feels_like'] : null;
    $fdZoneDewPoint = isset($fdZoneWx['dew_point']) && is_numeric($fdZoneWx['dew_point']) ? (float)$fdZoneWx['dew_point'] : null;
    $fdZoneHumidity = isset($fdZoneWx['humidity']) && is_numeric($fdZoneWx['humidity']) ? (float)$fdZoneWx['humidity'] : null;
    $fdZoneWind = isset($fdZoneWx['wind']) && is_numeric($fdZoneWx['wind']) ? (float)$fdZoneWx['wind'] : null;
    $fdZoneWindCompass = trim((string)($fdZoneWx['wind_compass'] ?? ''));
    $fdZoneSoilMoisture = isset($fdZoneWx['soil_moisture']) && is_numeric($fdZoneWx['soil_moisture'])
        && (float)$fdZoneWx['soil_moisture'] >= 0 && (float)$fdZoneWx['soil_moisture'] <= 1
        ? (float)$fdZoneWx['soil_moisture'] : null;
    $fdZoneSoilPercent = $fdZoneSoilMoisture === null ? null : (int)round($fdZoneSoilMoisture * 100);
    foreach ((array)($fdZoneWx['daily'] ?? []) as $fdZoneDay) {
        if (isset($fdZoneDay['rain_prob']) && is_numeric($fdZoneDay['rain_prob'])) { $fdZoneRain = (float)$fdZoneDay['rain_prob']; break; }
    }
    try {
        $fdZoneNote = function_exists('vayuma_livewx_spray_hourly') ? vayuma_livewx_spray_hourly($fdZoneWx, $fdLang) : null;
        if (!is_array($fdZoneNote)) $fdZoneNote = function_exists('vayuma_livewx_spray_note') ? vayuma_livewx_spray_note($fdZoneWx, $fdLang) : null;
        if (is_array($fdZoneNote)) {
            $fdZoneTone = (string)($fdZoneNote['tone'] ?? 'info');
            $fdZoneVerdict = trim((string)($fdZoneNote['line'] ?? ''));
            if ($fdZoneVerdict === '') {
                $fdZoneVerdict = $fdZoneTone === 'bad' ? vayuma_fd_tr('fd_zone_wx_hold', $fdLang)
                    : ($fdZoneTone === 'caution' ? vayuma_fd_tr('fd_zone_wx_caution', $fdLang) : vayuma_fd_tr('fd_zone_wx_go', $fdLang));
            }
        }
    } catch (Throwable $e) { $fdZoneVerdict = ''; }
    if ($fdZoneStale && trim((string)($fdZoneWx['fetched_at'] ?? '')) !== '') {
        try {
            $fdZoneFetchedAt = new DateTimeImmutable((string)$fdZoneWx['fetched_at'], new DateTimeZone('UTC'));
            $fdZoneAgeMinutes = max(0, (int)floor((time() - $fdZoneFetchedAt->getTimestamp()) / 60));
            $fdZoneUpdated = $fdZoneAgeMinutes < 180
                ? vayuma_fd_tr('fd_zone_wx_cached_ago', $fdLang, $fdZoneAgeMinutes)
                : vayuma_fd_tr('fd_zone_wx_cached_at', $fdLang, $fdZoneFetchedAt->setTimezone(new DateTimeZone('Africa/Nairobi'))->format('H:i'));
        } catch (Throwable $e) { $fdZoneUpdated = ''; }
    } else {
        $fdZoneObserved = trim((string)($fdZoneWx['observed_at'] ?? ''));
        if ($fdZoneObserved !== '') {
            try {
                $fdZoneTz = new DateTimeZone((string)($fdZoneWx['timezone'] ?? 'Africa/Nairobi') ?: 'Africa/Nairobi');
                $fdZoneObservedAt = new DateTimeImmutable(str_replace('T', ' ', $fdZoneObserved), $fdZoneTz);
                $fdZoneAgeMinutes = max(0, (int)floor(($fdEatToday->getTimestamp() - $fdZoneObservedAt->getTimestamp()) / 60));
                $fdZoneUpdated = $fdZoneAgeMinutes < 1
                    ? vayuma_fd_tr('fd_zone_wx_updated_now', $fdLang)
                    : ($fdZoneAgeMinutes < 180
                        ? vayuma_fd_tr('fd_zone_wx_updated_ago', $fdLang, $fdZoneAgeMinutes)
                        : vayuma_fd_tr('fd_zone_wx_updated_at', $fdLang, $fdZoneObservedAt->setTimezone(new DateTimeZone('Africa/Nairobi'))->format('H:i')));
            } catch (Throwable $e) { $fdZoneUpdated = ''; }
        }
    }
}
$fdZoneTempText = $fdZoneTemp === null ? '—' : number_format($fdZoneTemp, 0) . '°';
$fdZoneFeelsLikeText = $fdZoneFeelsLike === null ? '—' : number_format($fdZoneFeelsLike, 0) . '°';
$fdZoneDewPointText = $fdZoneDewPoint === null ? '—' : number_format($fdZoneDewPoint, 0) . '°';
$fdZoneRainText = $fdZoneRain === null ? '—' : number_format($fdZoneRain, 0) . '%';
$fdZoneHumidityText = $fdZoneHumidity === null ? '—' : number_format($fdZoneHumidity, 0) . '%';
$fdZoneWindText = $fdZoneWind === null ? '—' : number_format($fdZoneWind, 0) . ' km/h' . ($fdZoneWindCompass !== '' ? ' ' . $fdZoneWindCompass : '');
$fdZoneSoilMoistureText = $fdZoneSoilPercent === null ? '—' : $fdZoneSoilPercent . '%';
$fdZoneWeatherHref = 'weather.php' . ($farmId > 0 ? '?farm_id=' . (int)$farmId : '');
$fdZoneCurrCode = isset($fdZoneWx['code']) && is_numeric($fdZoneWx['code']) ? (int)$fdZoneWx['code'] : -1;
$fdZoneCurrentTone = (string)($fdZoneCurrentWeather['badge_tone'] ?? 'dry');
$fdZoneIsRaining = in_array($fdZoneCurrentTone, ['caution', 'wet'], true);
$fdZoneDisplayCode = $fdZoneCurrCode;
if (!$fdZoneIsRaining && in_array($fdZoneCurrCode, [51, 53, 55, 56, 57, 61, 63, 65, 66, 67, 80, 81, 82, 95, 96, 99], true)) {
    $fdZoneDisplayCode = 3;
}
$fdZoneWeatherMood = $fdZoneWx === null ? 'is-unavailable'
    : (in_array($fdZoneDisplayCode, [0, 1], true) ? 'is-clear'
        : ($fdZoneIsRaining ? 'is-wet' : 'is-calm'));

/* The compact outlook reuses the same normalized WeatherService payload as
   the full forecast. Missing values stay missing; no seasonal estimates. */
$fdZoneOutlook = [];
$fdZoneHourly = [];
$fdZoneNow = new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi'));
foreach ((array)($fdZoneWx['hourly'] ?? []) as $fdZoneHourRow) {
    if (!is_array($fdZoneHourRow) || !is_string($fdZoneHourRow['time'] ?? null)) continue;
    try {
        $fdZoneHourAt = new DateTimeImmutable(str_replace('T', ' ', $fdZoneHourRow['time']), new DateTimeZone((string)($fdZoneWx['timezone'] ?? 'Africa/Nairobi')));
    } catch (Throwable $fdZoneHourError) { continue; }
    if ($fdZoneHourAt < $fdZoneNow) continue;
    $fdZoneHourCode = isset($fdZoneHourRow['code']) && is_numeric($fdZoneHourRow['code']) ? (int)$fdZoneHourRow['code'] : 3;
    $fdZoneHourCondition = vayuma_classify_weather(
        $fdZoneHourCode,
        isset($fdZoneHourRow['precip']) && is_numeric($fdZoneHourRow['precip']) ? (float)$fdZoneHourRow['precip'] : null,
        isset($fdZoneHourRow['rain_prob']) && is_numeric($fdZoneHourRow['rain_prob']) ? (int)round((float)$fdZoneHourRow['rain_prob']) : 0
    );
    $fdZoneHourDisplayCode = $fdZoneHourCondition['badge_tone'] === 'dry'
        && in_array($fdZoneHourCode, [51, 53, 55, 56, 57, 61, 63, 65, 66, 67, 80, 81, 82, 95, 96, 99], true)
        ? 3 : $fdZoneHourCode;
    $fdZoneHourly[] = [
        'time' => $fdZoneHourAt->setTimezone(new DateTimeZone('Africa/Nairobi'))->format('H:i'),
        'temp' => isset($fdZoneHourRow['temp']) && is_numeric($fdZoneHourRow['temp']) ? (float)$fdZoneHourRow['temp'] : null,
        'rain' => isset($fdZoneHourRow['rain_prob']) && is_numeric($fdZoneHourRow['rain_prob']) ? (float)$fdZoneHourRow['rain_prob'] : null,
        'display_code' => $fdZoneHourDisplayCode,
    ];
    if (count($fdZoneHourly) >= 6) break;
}
$fdZoneTodayIso = (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('Y-m-d');
foreach ((array)($fdZoneWx['daily'] ?? []) as $fdZoneDayRow) {
    if (!is_array($fdZoneDayRow)) continue;
    $fdZoneDayDate = (string)($fdZoneDayRow['date'] ?? '');
    try {
        $fdZoneDayDt = new DateTimeImmutable($fdZoneDayDate, new DateTimeZone('Africa/Nairobi'));
    } catch (Throwable $fdZoneDayError) {
        continue;
    }
    // D15: days are keyed by their Nairobi date — past days drop out and
    // "Today" is today's date, never "index 0 of a possibly stale cache".
    if ($fdZoneDayDate < $fdZoneTodayIso) continue;
    if (count($fdZoneOutlook) >= 5) break;
    $fdZoneIsTodayRow = $fdZoneDayDate === $fdZoneTodayIso;
    $fdZoneDayLabel = $fdZoneIsTodayRow
        ? vayuma_fd_tr('fd_weather_today', $fdLang)
        : (string)($fdWeekdayNames[(int)$fdZoneDayDt->format('N') - 1] ?? $fdZoneDayDt->format('D'));
    $fdZoneOutlook[] = [
        'label' => $fdZoneDayLabel,
        'date' => $fdZoneDayDt->format('j M'),
        'high' => isset($fdZoneDayRow['tmax']) && is_numeric($fdZoneDayRow['tmax']) ? (float)$fdZoneDayRow['tmax'] : null,
        'low' => isset($fdZoneDayRow['tmin']) && is_numeric($fdZoneDayRow['tmin']) ? (float)$fdZoneDayRow['tmin'] : null,
        'rain' => isset($fdZoneDayRow['rain_prob']) && is_numeric($fdZoneDayRow['rain_prob']) ? (float)$fdZoneDayRow['rain_prob'] : null,
        'code' => isset($fdZoneDayRow['code']) && is_numeric($fdZoneDayRow['code']) ? (int)$fdZoneDayRow['code'] : null,
        'is_today' => $fdZoneIsTodayRow,
    ];
}

$fdZoneCash = is_array($cashSummary ?? null) ? $cashSummary : null;
$fdZoneCashAvailable = $fdZoneCash !== null
    && (!array_key_exists('available', $fdZoneCash) || !empty($fdZoneCash['available']));
$fdZoneExp = $fdZoneCashAvailable && isset($fdZoneCash['total_expenses']) && is_numeric($fdZoneCash['total_expenses']) ? (float)$fdZoneCash['total_expenses'] : null;
$fdZoneRev = $fdZoneCashAvailable && isset($fdZoneCash['total_revenue']) && is_numeric($fdZoneCash['total_revenue']) ? (float)$fdZoneCash['total_revenue'] : null;
$fdZoneFmt = static function ($v): string { return $v === null ? '—' : 'KES ' . number_format((float)$v, 0); };
$fdZoneNet = ($fdZoneExp !== null && $fdZoneRev !== null) ? ($fdZoneRev - $fdZoneExp) : null;
$fdZoneExpenseCount = $fdZoneCashAvailable ? (int)($fdZoneCash['expense_count'] ?? 0) : null;
$fdZoneSaleCount = $fdZoneCashAvailable ? (int)($fdZoneCash['sale_count'] ?? 0) : null;
$fdZoneLedgerHref = 'expenses.php?farm=' . (int)$farmId;
$fdZoneMoneyIcon = static function (string $name): string {
    return '<svg class="va-icon" width="18" height="18" aria-hidden="true" focusable="false"><use href="frontend/images/icons.svg?v=20261218#va-icon-' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '"/></svg>';
};
$fdZoneCashCategories = [
    'seed' => 'fd_cash_category_seed',
    'fertilizer' => 'fd_cash_category_fertilizer',
    'pesticide' => 'fd_cash_category_pesticide',
    'labor' => 'fd_cash_category_labor',
    'fuel' => 'fd_cash_category_fuel',
    'equipment' => 'fd_cash_category_equipment',
    'irrigation' => 'fd_cash_category_irrigation',
    'other' => 'fd_cash_category_other',
];
$fdZoneMetricIcon = static function (string $name): string {
    $paths = [
        'rain' => '<path d="M12 3.5S6.5 10 6.5 14a5.5 5.5 0 0 0 11 0C17.5 10 12 3.5 12 3.5Z"/>',
        'humidity' => '<path d="M12 3.5S6.5 10 6.5 14a5.5 5.5 0 0 0 11 0C17.5 10 12 3.5 12 3.5Z"/><path d="M9.5 14.5a2.5 2.5 0 0 0 2.5 2.5"/>',
        'wind' => '<path d="M3 8h11a3 3 0 1 0-3-3"/><path d="M3 12h15a3 3 0 1 1-3 3"/><path d="M3 16h6"/>',
        'thermometer' => '<path d="M14 14.8V5a2 2 0 0 0-4 0v9.8a4 4 0 1 0 4 0Z"/><path d="M12 12v5"/>',
        'dew' => '<path d="M12 3.5S6.5 10 6.5 14a5.5 5.5 0 0 0 11 0C17.5 10 12 3.5 12 3.5Z"/><path d="M9.5 14.5a2.5 2.5 0 0 0 2.5 2.5"/>',
        'soil' => '<path d="M3 12h18M5 16h2m4 0h2m4 0h2M7 20h2m6 0h2"/><path d="M12 12V7m0 0c-2.5 0-4-1.5-4-4 2.5 0 4 1.5 4 4Zm0 0c0-2.5 1.5-4 4-4 0 2.5-1.5 4-4 4Z"/>',
    ];
    return '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . ($paths[$name] ?? '') . '</svg>';
};
$fdZoneCheckIcon = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12.5l4.2 4.2L19 7"/></svg>';
$fdZoneArrowIcon = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg>';

/* Recent activity is a genuine server-backed farm log, not a generated feed. */
$fdActivityTypeKeys = [
    'farm_registered' => 'fd_activity_farm_registered',
    'farm_details_updated' => 'fd_activity_farm_updated',
    'farm_location_updated' => 'fd_activity_location_updated',
    'enterprise_added' => 'fd_activity_enterprise_added',
    'enterprise_removed' => 'fd_activity_enterprise_removed',
    'primary_enterprise_set' => 'fd_activity_primary_set',
    'crop_stage_advanced' => 'fd_activity_stage_advanced',
    'livestock_output_logged' => 'fd_activity_livestock_logged',
    'scouting' => 'fd_activity_scouting',
];
$fdActivityRows = [];
foreach ((array)$activities as $fdActivityRow) {
    $fdActivityType = (string)($fdActivityRow['activity_type'] ?? '');
    $fdActivityLabelKey = $fdActivityTypeKeys[$fdActivityType] ?? '';
    $fdActivityLabel = $fdActivityLabelKey !== ''
        ? vayuma_fd_tr($fdActivityLabelKey, $fdLang)
        : vayuma_activity_label($fdActivityType);
    $fdActivityDetail = vayuma_activity_detail($fdActivityType, (string)($fdActivityRow['description'] ?? ''));
    $fdActivityDateRaw = trim((string)($fdActivityRow['activity_date'] ?? $fdActivityRow['created_at'] ?? ''));
    $fdActivityDateLabel = '';
    if ($fdActivityDateRaw !== '') {
        try {
            $fdActivityDateLabel = (new DateTimeImmutable($fdActivityDateRaw, new DateTimeZone('Africa/Nairobi')))->format('j M Y');
        } catch (Throwable $fdActivityDateError) {
            $fdActivityDateLabel = '';
        }
    }
    $fdActivityRows[] = [
        'type' => $fdActivityType,
        'label' => $fdActivityLabel,
        'detail' => $fdActivityDetail,
        'farm' => trim((string)($fdActivityRow['farm_name'] ?? '')),
        'farm_id' => (int)($fdActivityRow['farm_id'] ?? 0),
        'date' => $fdActivityDateLabel,
        'datetime' => substr($fdActivityDateRaw, 0, 10),
    ];
}

/* Focus and enterprise models are prepared before any zone markup renders. */
$fdPlantingCovered = $fdSetupShown && in_array('planting', vayuma_fd_setup_skip_keys($fdSetup), true);
$mergedCalRows = array_merge($priorities['overdue'], $priorities['due_today'], $priorities['upcoming']);
$fdCategoryLabel = function_exists('vayuma_activity_category_label') ? 'vayuma_activity_category_label' : null;
$fdTl = vayuma_fd_timeline([
    'activities' => $mergedCalRows ?: $cal,
    'today' => $fdTodayIso,
    'exclude_ids' => $dailyPlanExcludeIds,
    'missing_planting' => $fdSetup['missing_planting'] ?? vayuma_fd_crops_missing_planting($crops),
    'planting_prompt' => !$fdPlantingCovered,
    'farm_id' => $farmId,
], $fdLang);

/* Today's Focus is a real activity first, then a daily-plan item, then an
   intelligence recommendation. Only completed activities disappear. */
$fdZoneTask = null;
$fdZoneTaskLink = null;
foreach ((array)($fdTl['overdue'] ?? []) as $fdZoneRow) { $fdZoneTask = $fdZoneRow; break; }
if ($fdZoneTask === null) {
    foreach ((array)($fdTl['days'] ?? []) as $fdZoneDate => $fdZoneDayRows) {
        if ($fdZoneDate <= $fdTodayIso && !empty($fdZoneDayRows)) { $fdZoneTask = $fdZoneDayRows[0]; break; }
    }
}
if ($fdZoneTask === null && !empty($dpState['items'])) {
    foreach ((array)$dpState['items'] as $fdZoneItem) {
        if ((string)($fdZoneItem['msg_key'] ?? '') === 'dp_crop_nodate' || !empty($fdZoneItem['done'])) continue;
        $fdZoneTask = ['title' => (string)($fdZoneItem['title'] ?? $fdZoneItem['msg_key'] ?? '')];
        $fdZoneTaskLink = 'calendar.php';
        break;
    }
}
if ($fdZoneTask === null && !empty($intelTodos)) {
    foreach ((array)$intelTodos as $fdZoneTodo) {
        if (($fdZoneTodo['status'] ?? 'pending') === 'completed') continue;
        $fdZoneTask = ['title' => (string)($fdZoneTodo['title'] ?? '')];
        $fdZoneTaskLink = 'calendar.php';
        break;
    }
}
if ($fdZoneTask !== null) {
    $fdZoneTaskTitle = trim((string)($fdZoneTask['title'] ?? ''));
    if ($fdZoneTaskTitle === '') {
        $fdZoneTask = null;
    } elseif ($fdZoneTaskLink === null) {
        $fdZoneTaskDate = substr((string)($fdZoneTask['scheduled_date'] ?? $fdTodayIso), 0, 10);
        $fdZoneTaskLink = 'calendar.php?view=day&date=' . $fdZoneTaskDate;
    }
}
$fdZoneTaskActivityId = $fdZoneTask !== null && isset($fdZoneTask['scheduled_date'])
    ? max(0, (int)($fdZoneTask['id'] ?? 0)) : 0;
$fdZoneInsight = null;
foreach ($intelTodos as $fdInsightTodo) {
    if (in_array((string)($fdInsightTodo['status'] ?? 'pending'), ['completed', 'snoozed'], true)) continue;
    if (trim((string)($fdInsightTodo['description'] ?? '')) === '' && trim((string)($fdInsightTodo['why_today'] ?? '')) === '') continue;
    $fdZoneInsight = $fdInsightTodo;
    break;
}
$fdInsightSummary = $fdZoneInsight !== null
    ? trim((string)($fdZoneInsight['description'] ?? ''))
    : '';
$fdCalendarMonthLabel = trim(($fdMonthNames[(int)$fdEatToday->format('n') - 1] ?? $fdEatToday->format('F')) . ' ' . $fdEatToday->format('Y'));
$fdCalendarDataJson = json_encode(
    $fdCalendarActivities,
    JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
);
if (!is_string($fdCalendarDataJson)) $fdCalendarDataJson = '{}';
$fdSetupLocationHref = $selectedFarm
    ? 'farm_edit.php?id=' . (int)$farmId . '#gpsCard'
    : 'farm_setup.php?step=identity&start=1';
$fdSetupCropHref = $selectedFarm
    ? 'crops_enterprises.php?farm_id=' . (int)$farmId . '&add=1'
    : 'farm_setup.php?step=identity&start=1';
$fdSetupCompletedSteps = (int)$fdFarmHasDetails + (int)$fdFarmHasActiveCrops;

/* Manual lifecycle stages remain authoritative when the migration is present. */
if ($farmId > 0) {
    try {
        $fdStageOvStmt = $conn->prepare('SELECT id, current_stage FROM farm_crops WHERE farm_id = ?');
        if ($fdStageOvStmt) {
            $fdStageOvStmt->bind_param('i', $farmId);
            $fdStageOvStmt->execute();
            $fdStageOv = [];
            $fdStageOvRes = $fdStageOvStmt->get_result();
            while ($fdStageOvRow = $fdStageOvRes->fetch_assoc()) $fdStageOv[(int)$fdStageOvRow['id']] = $fdStageOvRow['current_stage'];
            $fdStageOvStmt->close();
            foreach ($crops as $fdOvIdx => $fdOvCrop) {
                $fdOvId = (int)($fdOvCrop['id'] ?? 0);
                if ($fdOvId > 0 && array_key_exists($fdOvId, $fdStageOv)) $crops[$fdOvIdx]['current_stage'] = $fdStageOv[$fdOvId];
            }
        }
    } catch (Throwable $fdStageOvError) {
        error_log('VAYUMA stage overrides skipped: ' . get_class($fdStageOvError));
    }
}

$setupBanner = ($_GET['setup'] ?? '') === 'complete' ? 'complete' : (($_GET['setup'] ?? '') === 'done' ? 'done' : null);
$drawerFlash = (string)($_SESSION['drawer_flash'] ?? '');
$drawerError = (string)($_SESSION['drawer_error'] ?? '');
unset($_SESSION['drawer_flash'], $_SESSION['drawer_error']);
$stageFlash = (string)($_SESSION['stage_flash'] ?? '');
unset($_SESSION['stage_flash']);
$livestockFlash = (string)($_SESSION['livestock_flash'] ?? '');
unset($_SESSION['livestock_flash']);
?>
<style>
  html { scroll-behavior: auto; }
  body { overflow-anchor: none; }
</style>

<main class="va-page-main fd-bento-page fd-overview-page" id="va-main-content">
  <div class="va-container va-simple-dashboard-grid" data-va-drawer-until="1023">
    <?php if ($userId > 0): ?>
      <?php $dashboardIconPartial = 'dashboard_farmer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>
    <?php endif; ?>

    <div class="va-main--content fd-dash fd-overview">
      <link rel="stylesheet" href="frontend/css/farm-workspace.css?v=5">
      <link rel="stylesheet" href="assets/css/farmer-dashboard.css?v=23">
      <link rel="stylesheet" href="assets/css/four-zone-overview.css?v=7">
      <link rel="stylesheet" href="assets/css/farmer-dashboard-redesign.css?v=11">
      <link rel="stylesheet" href="assets/css/components-weather.css?v=weather-6">
      <link rel="stylesheet" href="assets/css/dashboard.css?v=4">
      <link rel="stylesheet" href="assets/css/tokens.css?v=1">
      <link rel="stylesheet" href="assets/css/dashboard-pwa.css?v=1">
      <link rel="stylesheet" href="assets/css/ledger.css?v=4">
      <link rel="stylesheet" href="assets/css/dashboard-greeting-cashbook.css?v=1">
      <link rel="stylesheet" href="assets/css/daily-plan.css?v=4">

      <?php $fdSaveFlash = $_SESSION['fd_save_flash'] ?? null; unset($_SESSION['fd_save_flash']); if (is_array($fdSaveFlash) && (string)($fdSaveFlash[0] ?? '') !== ''): ?>
        <div class="vy-toast-banner fd-overview-notice va-mb-4" role="status" aria-label="Saved">
          <div>
            <strong><?= ($fdSaveFlash[0] ?? '') === 'error' ? 'We could not save that' : 'Saved' ?></strong>
            <p><?= $h((string)($fdSaveFlash[1] ?? '')) ?></p>
            <?php $fdLocationSaved = $_SESSION['farm_location_saved'] ?? null; unset($_SESSION['farm_location_saved']); if (is_array($fdLocationSaved) && (int)($fdLocationSaved['farm_id'] ?? 0) === $farmId): ?>
              <p class="fd-location-saved" data-farm-id="<?= (int)$fdLocationSaved['farm_id'] ?>" data-latitude="<?= $h((string)($fdLocationSaved['latitude'] ?? '')) ?>" data-longitude="<?= $h((string)($fdLocationSaved['longitude'] ?? '')) ?>" data-updated-at="<?= $h((string)($fdLocationSaved['updated_at'] ?? '')) ?>">
                <?= $h((string)($fdLocationSaved['farm_name'] ?? 'Farm')) ?> · <?= $h((string)($fdLocationSaved['latitude'] ?? 'Area location')) ?><?= isset($fdLocationSaved['longitude']) && $fdLocationSaved['longitude'] !== null ? ', ' . $h((string)$fdLocationSaved['longitude']) : '' ?> · <?= $h((string)($fdLocationSaved['updated_at'] ?? '')) ?>
                <a href="weather.php?farm_id=<?= (int)$fdLocationSaved['farm_id'] ?>">Open this farm’s weather</a>
              </p>
            <?php endif; ?>
          </div>
          <?php if (!empty($fdSetup['open']) && !empty($fdSetup['primary']['href'])): ?>
            <a class="va-btn va-btn--primary va-btn--sm" href="<?= $h($fdSetup['primary']['href']) ?>">Continue setup</a>
          <?php endif; ?>
        </div>
      <?php endif; ?>
      <?php if (!empty($_SESSION['registration_success'] ?? false)): ?>
        <div class="vy-toast-banner fd-overview-notice va-mb-4" role="status" aria-label="Welcome">
          <div>
            <strong><?= $h(vayuma_fd_tr('fd_empty_title', $fdLang)) ?></strong>
            <p><?= $h(vayuma_fd_tr('fd_empty_body', $fdLang)) ?></p>
          </div>
          <a href="onboarding/step.php" class="va-btn va-btn--primary va-btn--sm"><?= $h(vayuma_fd_tr('fd_empty_cta', $fdLang)) ?></a>
          <button type="button" class="va-btn va-btn--ghost va-btn--sm" id="fdWelcomeDismiss"><?= $h($fdLang === 'sw' ? 'Ondoa' : 'Dismiss') ?></button>
        </div>
      <?php unset($_SESSION['registration_success']); ?>
      <script>(function(){var b=document.getElementById('fdWelcomeDismiss');if(!b)return;b.addEventListener('click',function(){var t=b.closest('.vy-toast-banner');if(t)t.remove();});}());</script>
      <?php endif; ?>

      <header class="vy-workspace-bar fd-overview-hero">
        <div class="fd-overview-hero__glow" aria-hidden="true"></div>
        <div class="vy-workspace-bar__left fd-overview-hero__main">
          <h1 class="vy-workspace-bar__title fd-greet-2line"><span class="fd-greet-2line__l1"><?= $h($heroGreetingL1) ?></span> <span class="fd-greet-2line__name"><?= $h($firstName) ?></span></h1>
          <div class="fd-overview-hero__context fd-overview-hero__meta">
            <p class="fd-farm-badge">
              <span class="fd-farm-badge__mark" aria-hidden="true"><?= $fdZoneMoneyIcon('farm') ?></span>
              <span class="fd-farm-badge__name"><?= $h($selectedFarm ? (string)($selectedFarm['farm_name'] ?? '') : vayuma_fd_tr('fd_header_no_farm', $fdLang)) ?><?php if ($selectedFarm && !empty($selectedFarm['farm_size']) && is_numeric($selectedFarm['farm_size'])): ?> · <?= $h(rtrim(rtrim(number_format((float)$selectedFarm['farm_size'], 2, '.', ''), '0'), '.')) ?> <?= $h((string)($selectedFarm['farm_size_unit'] ?? 'ac')) ?><?php endif; ?></span>
              <?php if (is_array($selLoc ?? null)): $fdFarmLocationState = vayuma_fh_location_state($selLoc); ?>
                <?php if (($fdFarmLocationState['status'] ?? '') === 'verified'): ?><span class="fd-farm-badge__verified"><?= vayuma_svg_glyph('checkmark') ?> <?= $h(vayuma_fd_tr('fd_zone_verified', $fdLang)) ?></span>
                <?php elseif (($fdFarmLocationState['status'] ?? '') === 'pending' && !empty($fdFarmLocationState['has_gps']) && empty($fdFarmLocationState['has_ward'])): ?><span class="fd-farm-badge__verified is-gps"><?= vayuma_svg_glyph('globe') ?> <?= $h(vayuma_fd_tr('fd_farm_location_gps_pinned', $fdLang)) ?></span>
                <?php elseif (($fdFarmLocationState['status'] ?? '') === 'pending'): ?><span class="fd-farm-badge__verified is-pending"><?= vayuma_svg_glyph('clock') ?> <?= $h(vayuma_fd_tr('fd_farm_location_pending', $fdLang)) ?></span><?php endif; ?>
              <?php endif; ?>
            </p>
            <p class="fd-eat-date tnum"><?= $fdZoneMoneyIcon('calendar-days') ?><span><?= $h($fdEatDateLabel) ?> · EAT</span></p>
            <?php
            $fdLocationBadge = trim(implode(' · ', array_filter([
                trim((string)($selLoc['sub_county_name'] ?? '')),
                trim((string)($selLoc['county_name'] ?? '')),
            ])));
            ?>
            <?php if ($fdLocationBadge !== ''): ?><p class="fd-overview-hero__locale"><?= $fdZoneMoneyIcon('globe') ?><span><?= $h($fdLocationBadge) ?></span></p><?php endif; ?>
          </div>
        </div>
        <div class="vy-workspace-bar__right fd-overview-hero__side">
          <?php
          $fdLocStateArr = is_array($selLoc ?? null) && function_exists('vayuma_fh_location_state') ? vayuma_fh_location_state($selLoc) : null;
          $fdLocMissing = !is_array($selLoc ?? null) || (($fdLocStateArr['status'] ?? 'missing') !== 'verified' && ($fdLocStateArr['status'] ?? '') !== 'pending');
          ?>
          <?php
          /* Combined status chip (2026-12-10 user quick fix): one top-right chip
             carrying account-review and farm setup/GPS status together, replacing
             the separate trust chip and setup status chips. */
          $fdCombinedStatusPrefix = (string)($trust_label ?? '');
          ?>
          <?php if ($selectedFarm && function_exists('vayuma_fh_render_location_drawer')): ?>
            <div class="fd-overview-hero__status-chip">
              <?= vayuma_fh_render_location_drawer((int)$farmId, is_array($selLoc ?? null) ? $selLoc : null, $fdLang, $fdCombinedStatusPrefix) ?>
            </div>
          <?php elseif ($fdCombinedStatusPrefix !== ''): ?>
            <span class="fd-overview-hero__trust"><span class="dck-gold-chip"><?= $h($fdCombinedStatusPrefix) ?></span></span>
          <?php endif; ?>
          <?php if (count($farms) > 1): ?>
            <form method="GET" action="farmer_dashboard.php" class="fw-farmselect fd-farm-switcher">
              <label for="fwFarmSelect"><?= $h(vayuma_fd_tr('fd_header_select_farm', $fdLang)) ?></label>
              <div class="fd-farm-switcher__control">
                <?= $fdZoneMoneyIcon('farm') ?>
                <select id="fwFarmSelect" name="farm_id" data-base="farmer_dashboard.php" class="vy-input vy-input--select">
                  <?php foreach ($farms as $f): ?>
                    <option value="<?= (int)$f['id'] ?>" <?= (int)$f['id'] === $farmId ? 'selected' : '' ?>><?= $h(vayuma_display_label((string)$f['farm_name'], 'Farm')) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <noscript><button type="submit" class="va-btn va-btn--outline va-btn--sm"><?= $h(vayuma_fd_tr('fd_header_switch', $fdLang)) ?></button></noscript>
            </form>
          <?php endif; ?>
        </div>
        <?php if ($fdLocMissing && !$fdShowSetupBlueprint): ?>
          <a class="dck-alert" href="<?= $h($fdSetupLocationHref) ?>">
            <span><strong><?= $h(vayuma_fd_tr('fd_loc_missing', $fdLang)) ?></strong></span>
            <span class="dck-alert__cta"><?= $h($fdLang === 'sw' ? 'Kamilisha usanidi' : 'Complete setup') ?> <?= vayuma_svg_glyph('arrow-right') ?></span>
          </a>
        <?php endif; ?>
        <div class="fd-overview-hero__quick-actions dck-quick3" aria-label="<?= $h(vayuma_fd_tr('fd_header_quick_actions', $fdLang)) ?>">
          <?php if ($selectedFarm): ?>
            <a href="calendar.php#fc-add-h" data-drawer="activity"><?= $fdZoneMoneyIcon('calendar-days') ?><span><?= $h(vayuma_fd_tr('fd_header_record_activity', $fdLang)) ?></span></a>
            <a href="<?= $h($fdZoneLedgerHref) ?>" data-drawer="money" data-money-mode="expense"><?= $fdZoneMoneyIcon('money') ?><span><?= $h(vayuma_fd_tr('fd_zone_progress_record_expense', $fdLang)) ?></span></a>
            <button type="button" class="dck-quick3__ai" data-ai-open data-ai-prompt="<?= $h(vayuma_fd_tr('fd_header_ai_prompt', $fdLang, (string)($selectedFarm['farm_name'] ?? 'farm'), trim((string)($selLoc['county_name'] ?? 'Kenya')))) ?>"><?= $fdZoneMoneyIcon('ai') ?><span><?= $h(vayuma_fd_tr('fd_zone_progress_ask_ai', $fdLang)) ?></span></button>
          <?php else: ?>
            <a href="<?= $h($fdSetupLocationHref) ?>"><?= $fdZoneMoneyIcon('plus-circle') ?><span><?= $h(vayuma_fd_tr('fd_empty_cta', $fdLang)) ?></span></a>
          <?php endif; ?>
        </div>
        <div class="dck-hero-foot">
          <a href="crop_calendar.php"><?= $fdLang === 'sw' ? 'Angalia mashamba yote' : 'View all farms & fields' ?> <?= vayuma_svg_glyph('arrow-right') ?></a>
        </div>
      </header>



      <?php if ($fdShowSetupBlueprint): ?>
        <section class="fd-setup-blueprint" aria-labelledby="fd-setup-blueprint-title">
          <div class="fd-setup-blueprint__intro">
            <span class="fd-setup-blueprint__mark" aria-hidden="true"><?= $fdZoneMoneyIcon('farm') ?></span>
            <div>
              <p class="fd-setup-blueprint__eyebrow"><?= $h(vayuma_fd_tr('fd_setup_blueprint_kicker', $fdLang)) ?></p>
              <h2 id="fd-setup-blueprint-title"><?= $h(vayuma_fd_tr('fd_setup_blueprint_title', $fdLang)) ?></h2>
              <p><?= $h(vayuma_fd_tr('fd_setup_blueprint_body', $fdLang)) ?></p>
            </div>
            <span class="fd-setup-blueprint__count tnum"><?= $fdSetupCompletedSteps ?>/2</span>
          </div>
          <div class="fd-setup-blueprint__steps">
            <article class="fd-setup-blueprint__step<?= $fdFarmHasDetails ? ' is-done' : ' is-current' ?>">
              <span class="fd-setup-blueprint__number" aria-hidden="true"><?= $fdFarmHasDetails ? $fdZoneCheckIcon : '01' ?></span>
              <div><h3><?= $h(vayuma_fd_tr('fd_setup_blueprint_location_title', $fdLang)) ?></h3><p><?= $h(vayuma_fd_tr('fd_setup_blueprint_location_body', $fdLang)) ?></p></div>
              <a href="<?= $h($fdSetupLocationHref) ?>"><?= $h(vayuma_fd_tr($fdFarmHasDetails ? 'fd_setup_blueprint_review' : 'fd_setup_blueprint_start', $fdLang)) ?><?= $fdZoneArrowIcon ?></a>
            </article>
            <article class="fd-setup-blueprint__step<?= $fdFarmHasActiveCrops ? ' is-done' : ($fdFarmHasDetails ? ' is-current' : '') ?>">
              <span class="fd-setup-blueprint__number" aria-hidden="true"><?= $fdFarmHasActiveCrops ? $fdZoneCheckIcon : '02' ?></span>
              <div><h3><?= $h(vayuma_fd_tr('fd_setup_blueprint_crop_title', $fdLang)) ?></h3><p><?= $h(vayuma_fd_tr('fd_setup_blueprint_crop_body', $fdLang)) ?></p></div>
              <a href="<?= $h($fdSetupCropHref) ?>"><?= $h(vayuma_fd_tr($fdFarmHasActiveCrops ? 'fd_setup_blueprint_review' : 'fd_setup_blueprint_start', $fdLang)) ?><?= $fdZoneArrowIcon ?></a>
            </article>
          </div>
        </section>
      <?php else: ?>
        <?php if ($fdSetupShown): ?>
        <div class="fd-setup-pin"><?= vayuma_fd_render_setup($fdSetup, $fdLang) ?></div>
        <?php endif; ?>
      <?php endif; ?>

      <?php if ($setupBanner !== null && !$dbFailed && $farms): ?>
        <div class="vy-setup-done fd-overview-notice" role="status">
          <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9"/><path d="M8 12.5l2.8 2.8L16.5 9.5"/></svg>
          <div><strong><?= h(t($setupBanner === 'complete' ? 'su_done_title' : 'dash_setup_done_title')) ?></strong><p><?= h(t($setupBanner === 'complete' ? 'su_done_body' : 'dash_setup_done_body')) ?></p></div>
        </div>
      <?php endif; ?>

      <?php echo render_subscription_banner($conn, $userId, true, ['hide_active_trial' => true]); ?>

      <?php if (!$fdShowSetupBlueprint && !$fdSetupShown && $vayumaActivation && !$vayumaActivation['all_done'] && !$farms): ?>
        <?= vayuma_activation_checklist_render($vayumaActivation['steps']) ?>
      <?php endif; ?>
      <?php if (!$dbFailed && !$farms): ?>
        <?= vayuma_ns_render(vayuma_ns_steps($conn, $userId, 'farmer', [
            'lang' => $current_language ?? null,
            'skip' => array_values(array_unique(array_merge(
                array_merge(['farm'], $vayumaChecklistOpen ? VAYUMA_NS_CHECKLIST_KEYS : []),
                ($fdSetupShown || $fdShowSetupBlueprint) ? array_merge(['crop', 'planting', 'payout'], vayuma_fd_setup_skip_keys($fdSetup)) : []
            ))),
        ])) ?>
      <?php endif; ?>

      <?php if ($drawerFlash !== ''): ?><div class="va-toast va-toast--success" role="status"><div class="va-toast--msg"><?= h($drawerFlash) ?></div></div><?php endif; ?>
      <?php if ($drawerError !== ''): ?><div class="va-toast va-toast--error" role="alert"><div class="va-toast--msg"><?= h($drawerError) ?></div></div><?php endif; ?>
      <?php if ($stageFlash === 'saved'): ?><div class="va-toast va-toast--success" role="status"><div class="va-toast--msg"><?= $h(vayuma_fd_tr('fd_stage_saved', $fdLang)) ?></div></div><?php elseif ($stageFlash === 'error'): ?><div class="va-toast va-toast--error" role="alert"><div class="va-toast--msg"><?= $h(vayuma_fd_tr('fd_stage_error', $fdLang)) ?></div></div><?php endif; ?>
      <?php if ($livestockFlash === 'saved'): ?><div class="va-toast va-toast--success" role="status"><div class="va-toast--msg"><?= $h(vayuma_fd_tr('fd_herd_saved', $fdLang)) ?></div></div><?php elseif ($livestockFlash === 'error'): ?><div class="va-toast va-toast--error" role="alert"><div class="va-toast--msg"><?= $h(vayuma_fd_tr('fd_herd_error', $fdLang)) ?></div></div><?php endif; ?>

      <?php if ($dbFailed): ?>
        <section class="vy-bento-card fd-overview-state fd-overview-state--error" role="alert">
          <span class="fd-overview-state__icon" aria-hidden="true"><?= $fdZoneMoneyIcon('weather') ?></span>
          <div><h2><?= $h(vayuma_fd_tr('fd_error_title', $fdLang)) ?></h2><p><?= $h(vayuma_fd_tr('fd_error_body', $fdLang)) ?></p></div>
          <a class="va-btn va-btn--outline" href="farmer_dashboard.php"><?= $h(vayuma_fd_tr('fd_zone_wx_retry', $fdLang)) ?></a>
        </section>
        <?= $fdAiHtml ?>
      <?php elseif (!$farms): ?>
        <?= $fdAiHtml ?>
      <?php else: ?>
        <div class="fd-overview-stream" id="dash-farms">
          <section class="fd-zone-cash" aria-labelledby="fd-zone-cash-title" data-money-card data-ledger-period="<?= $h((string)($fdCashbookSum['period'] ?? 'all')) ?>">
            <?php $fdLedgerAvailable = is_array($fdLedgerSum) && !empty($fdLedgerSum['available']); ?>
            <?php /* T63: the ENTIRE money card opens the ledger. One stretched
               link covers the card; rows/buttons sit above it (z-index) so
               their own actions still win. */ ?>
            <a class="fd-money__card-link" href="expenses.php<?= $farmId > 0 ? '?farm=' . (int)$farmId : '' ?>" data-ledger-go aria-label="<?= $h(vayuma_fd_tr('fd_money_open_ledger', $fdLang)) ?>"></a>
            <?php $fdCashbookAvailable = is_array($fdCashbookSum) && !empty($fdCashbookSum['available']); ?>
            <?php $fdCashbookHas = $fdCashbookAvailable && ((int)($fdCashbookSum['sales']['count'] ?? 0) + (int)($fdCashbookSum['expenses']['count'] ?? 0)) > 0; ?>
            <?php $fdCashbookPeriod = (string)($fdCashbookSum['period'] ?? 'all'); ?>
            <?php $fdCashbookCount = (int)($fdCashbookSum['sales']['count'] ?? 0) + (int)($fdCashbookSum['expenses']['count'] ?? 0); ?>
            <?php
              $fdCashbookStateWord = !$fdCashbookAvailable ? (($fdLang ?? 'en') === 'sw' ? 'Haipatikani kwa sasa' : 'Temporarily unavailable') : ['profit' => vayuma_fd_tr('fd_money_state_profit', $fdLang),
                'loss' => vayuma_fd_tr('fd_money_state_loss', $fdLang),
                'even' => vayuma_fd_tr('fd_money_state_even', $fdLang),
                'none' => vayuma_fd_tr('fd_money_state_none', $fdLang)][vayuma_ledger_net_state((int)($fdCashbookSum['sales']['cents'] ?? 0), (int)($fdCashbookSum['expenses']['cents'] ?? 0))];
              $fdMoneyIcon = static fn(string $n): string => vayuma_svg_glyph($n);
            ?>
            <header class="fd-zone-cash__section-head fd-money__head">
              <h2 id="fd-zone-cash-title" class="card__title"><?= $h($fdLang === 'sw' ? 'Daftari la msimu' : 'Season cashbook') ?></h2>
              <span class="fd-money__badge"><?php if ($fdCashbookPeriod === 'season' && !empty($fdCashbookSum['season_from'])): ?><?= $h($fdLang === 'sw' ? 'Tangu ' : 'Since ') ?><?= $h(date('j M Y', strtotime((string)$fdCashbookSum['season_from']))) ?><?php else: ?><?= $h($fdLang === 'sw' ? 'Muda wote' : 'All time') ?><?php endif; ?></span>
              <a class="fd-money__ledger-link" href="expenses.php<?= $farmId > 0 ? '?farm=' . (int)$farmId : '' ?>" data-ledger-go><?= $h(vayuma_fd_tr('fd_ledger_go', $fdLang)) ?> &rarr;</a>
            </header>
            <p class="ledger-refresh-status" data-ledger-refresh-status hidden></p>
            <?php if (!$fdCashbookAvailable): ?>
              <div class="fd-money__balance-block">
                <p class="fd-money__balance-label"><?= $h(vayuma_fd_tr('fd_money_balance', $fdLang)) ?></p>
                <p class="fd-money__balance tnum" data-money-balance>—</p>
                <span class="fd-money__chip"><?= $h($fdCashbookStateWord) ?></span>
              </div>
              <p class="fd-money__empty-copy" role="status"><?= $h(($fdLang ?? 'en') === 'sw' ? 'Muhtasari wa fedha haupatikani kwa muda. Jaribu tena baadaye.' : 'Ledger summary is temporarily unavailable. Please try again later.') ?></p>
              <div class="fd-money__actions"><a class="btn btn--tonal" href="expenses.php<?= $farmId > 0 ? '?farm=' . (int)$farmId : '' ?>"><?= $h(vayuma_fd_tr('fd_ledger_go', $fdLang)) ?></a></div>
            <?php else: ?>
              <?php if (!$fdCashbookHas): ?><p class="fd-money__empty-copy"><?= $h(vayuma_fd_tr('fd_money_empty', $fdLang)) ?></p><?php endif; ?>
              <div class="fd-cashbook-grid" aria-label="<?= $h($fdLang === 'sw' ? 'Mapato, matumizi na salio la msimu' : 'Season revenue, expenses and net balance') ?>">
                <a class="fd-cashbook-metric fd-cashbook-metric--revenue" href="expenses.php<?= $farmId > 0 ? '?farm=' . (int)$farmId . '&' : '?' ?>period=season&amp;type=sale" data-ledger-filter="sale">
                  <span><?= $h(vayuma_fd_tr('fd_money_revenue', $fdLang)) ?></span>
                  <strong class="tnum" data-money-sales-val><?= $h(vayuma_ledger_kes((int)($fdCashbookSum['sales']['cents'] ?? 0))) ?></strong>
                  <small><?= $h(sprintf(vayuma_fd_tr('fd_zone_sale_records', $fdLang), (int)($fdCashbookSum['sales']['count'] ?? 0))) ?></small>
                </a>
                <a class="fd-cashbook-metric fd-cashbook-metric--expense" href="expenses.php<?= $farmId > 0 ? '?farm=' . (int)$farmId . '&' : '?' ?>period=season&amp;type=expense" data-ledger-filter="expense">
                  <span><?= $h(vayuma_fd_tr('fd_zone_expenses', $fdLang)) ?></span>
                  <strong class="tnum" data-money-expenses-val><?= $h(vayuma_ledger_kes((int)($fdCashbookSum['expenses']['cents'] ?? 0))) ?></strong>
                  <small><?= $h(sprintf(vayuma_fd_tr('fd_zone_expense_records', $fdLang), (int)($fdCashbookSum['expenses']['count'] ?? 0))) ?></small>
                </a>
                <div class="fd-cashbook-metric fd-cashbook-metric--net">
                  <span><?= $h(vayuma_fd_tr('fd_money_balance', $fdLang)) ?></span>
                  <strong class="tnum" data-money-balance><?= $h(vayuma_ledger_kes((int)($fdCashbookSum['net_cents'] ?? 0), true)) ?></strong>
                  <small><?= $h($fdCashbookStateWord) ?></small>
                </div>
              </div>
              <p class="fd-cashbook-entry-count"><?= $fdMoneyIcon('checkmark') ?><span><?= $h((string)$fdCashbookCount) ?> <?= $h($fdLang === 'sw' ? ($fdCashbookPeriod === 'season' ? 'rekodi msimu huu' : 'rekodi') : ($fdCashbookPeriod === 'season' ? 'entries this season' : 'entries recorded')) ?></span></p>
              <button type="button" class="fd-money__waiting" data-money-waiting hidden><?= $fdMoneyIcon('clock') ?><span data-money-waiting-count>0</span>&nbsp;<?= $h(vayuma_fd_tr('fd_money_waiting', $fdLang)) ?></button>
              <div class="fd-money__actions">
                <button type="button" class="btn btn--gold" data-entry-open="sale">+ <?= $h(vayuma_fd_tr('fd_money_sale', $fdLang)) ?></button>
                <button type="button" class="btn btn--tonal" data-entry-open="expense">&minus; <?= $h(vayuma_fd_tr('fd_money_expense', $fdLang)) ?></button>
              </div>
            <?php endif; ?>
            <p class="sr-only" aria-live="polite" data-net-live></p>
          </section>
          <section class="fd-zone-wx <?= $fdZoneWeatherMood ?><?= $fdZoneStale ? ' is-stale' : '' ?>" aria-labelledby="fd-weather-title">
            <div class="fd-zone-wx__lead">
              <span class="fd-zone-wx__icon" aria-hidden="true"><?= ($fdZoneWx !== null && $fdZoneDisplayCode >= 0)
                ? vayuma_wx_dimensional_glyph($fdZoneDisplayCode, true, null, $fdZoneWind)
                : $fdZoneMoneyIcon('weather') ?></span>
              <div>
                <p class="fd-zone-wx__kicker" id="fd-weather-title"><?= $h(vayuma_fd_tr('fd_weather_title', $fdLang)) ?></p>
                <p class="fd-zone-wx__place"><?= $h($fdZonePlace) ?><?= $fdZoneApprox ? ' · ' . $h(vayuma_fd_tr('fd_zone_wx_approximate', $fdLang)) : '' ?></p>
                <span class="fd-zone-wx__status is-<?= $fdZoneWx === null ? 'unavailable' : ($fdZoneStale ? 'saved' : 'live') ?>"><?= $h(vayuma_fd_tr($fdZoneWx === null ? 'fd_weather_unavailable_short' : ($fdZoneStale ? 'fd_weather_saved' : 'fd_weather_live'), $fdLang)) ?></span>
              </div>
              <a class="fd-zone-wx__open" href="<?= $h($fdZoneWeatherHref) ?>" aria-label="<?= $h(vayuma_fd_tr('fd_weather_open', $fdLang)) ?>"><?= $fdZoneArrowIcon ?></a>
            </div>
            <div class="fd-zone-wx__reading">
              <p class="fd-zone-wx__temp tnum"><?= $h($fdZoneTempText) ?><span><?= $h(vayuma_fd_tr('fd_weather_now', $fdLang)) ?></span></p>
              <p class="fd-zone-wx__condition"><?= $h($fdZoneWx === null ? vayuma_fd_tr('fd_zone_wx_unavailable', $fdLang) : ($fdZoneCond !== '' ? $fdZoneCond : '—')) ?></p>
              <p class="fd-zone-wx__feels-like"><?= $h(vayuma_fd_tr('fd_weather_feels_like', $fdLang)) ?> <strong class="tnum"><?= $h($fdZoneFeelsLikeText) ?></strong></p>
            </div>
            <div class="fd-zone-wx__metrics">
              <div class="fd-zone-wx__metric"><?= $fdZoneMetricIcon('rain') ?><span><?= $h(vayuma_fd_tr('fd_weather_rain', $fdLang)) ?></span><strong class="tnum"><?= $h($fdZoneRainText) ?></strong></div>
              <div class="fd-zone-wx__metric"><?= $fdZoneMetricIcon('humidity') ?><span><?= $h(vayuma_fd_tr('fd_weather_humidity', $fdLang)) ?></span><strong class="tnum"><?= $h($fdZoneHumidityText) ?></strong></div>
              <div class="fd-zone-wx__metric"><?= $fdZoneMetricIcon('wind') ?><span><?= $h(vayuma_fd_tr('fd_weather_wind', $fdLang)) ?></span><strong class="tnum"><?= $h($fdZoneWindText) ?></strong></div>
              <div class="fd-zone-wx__metric"><?= $fdZoneMetricIcon('dew') ?><span><?= $h(vayuma_fd_tr('fd_weather_dew_point', $fdLang)) ?></span><strong class="tnum"><?= $h($fdZoneDewPointText) ?></strong></div>
              <div class="fd-zone-wx__metric fd-zone-wx__metric--soil"><?= $fdZoneMetricIcon('soil') ?><span><?= $h(vayuma_fd_tr('fd_weather_soil', $fdLang)) ?></span><strong class="tnum"><?= $h($fdZoneSoilMoistureText) ?></strong>
                <span class="fd-zone-wx__soil-note"><?= $h(vayuma_fd_tr('fd_weather_soil_note', $fdLang)) ?></span>
                <?php if ($fdZoneSoilPercent !== null): ?><span class="fd-zone-wx__soil-track" aria-hidden="true"><span style="width: <?= $fdZoneSoilPercent ?>%"></span></span><?php endif; ?>
              </div>
            </div>
            <div class="fd-zone-wx__advice is-<?= $h($fdZoneTone) ?>">
              <span class="fd-zone-wx__advice-label"><?= $h(vayuma_fd_tr('fd_weather_spray', $fdLang)) ?></span>
              <strong><?= $h($fdZoneWx === null ? vayuma_fd_tr('fd_weather_unavailable_body', $fdLang) : ($fdZoneVerdict !== '' ? $fdZoneVerdict : '—')) ?></strong>
              <?php if ($fdZoneUpdated !== ''): ?><span class="fd-zone-wx__meta"><?= $h($fdZoneUpdated) ?></span><?php endif; ?>
              <?php if ($fdZoneWx === null): ?>
                <a class="fd-zone-wx__action" href="<?= $farmId < 1 ? 'farm_setup.php?step=identity&start=1' : ((($liveWxPayload['coords']['mode'] ?? 'none') === 'none') ? 'farm_setup.php?step=location' : 'farmer_dashboard.php?farm_id=' . (int)$farmId) ?>"><?= $h(vayuma_fd_tr($farmId < 1 || (($liveWxPayload['coords']['mode'] ?? 'none') === 'none') ? 'fd_zone_wx_setup' : 'fd_zone_wx_retry', $fdLang)) ?></a>
              <?php endif; ?>
            </div>
            <?php if ($fdZoneHourly): ?>
              <div class="fd-zone-wx__hourly" aria-label="<?= $h($fdLang === 'sw' ? 'Utabiri wa saa zijazo' : 'Hourly forecast') ?>">
                <div class="fd-zone-wx__forecast-heading"><strong><?= $h($fdLang === 'sw' ? 'Saa zijazo' : 'Next hours') ?></strong><a href="<?= $h($fdZoneWeatherHref) ?>"><?= $h($fdLang === 'sw' ? 'Utabiri wote' : 'Full forecast') ?><?= $fdZoneArrowIcon ?></a></div>
                <div class="fd-zone-wx__hourly-list">
                  <?php foreach ($fdZoneHourly as $fdZoneHour): ?>
                    <div class="fd-zone-wx__hour"><span class="fd-zone-wx__hour-icon" aria-hidden="true"><?= vayuma_wx_dimensional_glyph($fdZoneHour['display_code'], true) ?></span><strong class="tnum"><?= $h($fdZoneHour['temp'] === null ? '—' : number_format($fdZoneHour['temp'], 0) . '°') ?></strong><small><?= $h($fdZoneHour['rain'] === null ? '—' : number_format($fdZoneHour['rain'], 0) . '% ' . ($fdLang === 'sw' ? 'mvua' : 'rain')) ?></small><time><?= $h($fdZoneHour['time']) ?></time></div>
                  <?php endforeach; ?>
                </div>
              </div>
            <?php endif; ?>
            <?php if ($fdZoneOutlook): ?>
              <div class="fd-zone-wx__outlook forecast" aria-label="<?= $h(vayuma_fd_tr('fd_weather_outlook', $fdLang)) ?>">
                <?php foreach ($fdZoneOutlook as $fdZoneOutlookDay): ?>
                  <div class="fd-zone-wx__outlook-day<?= !empty($fdZoneOutlookDay['is_today']) ? ' is-today' : '' ?>">
                    <span class="fd-zone-wx__outlook-label"><?= $fdZoneMetricIcon('rain') ?><?= $h($fdZoneOutlookDay['label']) ?><small><?= $h($fdZoneOutlookDay['date']) ?></small></span>
                    <span class="fd-zone-wx__outlook-temps tnum"><strong><?= $h($fdZoneOutlookDay['high'] === null ? '—' : number_format($fdZoneOutlookDay['high'], 0) . '°') ?></strong><small><?= $h($fdZoneOutlookDay['low'] === null ? '—' : number_format($fdZoneOutlookDay['low'], 0) . '°') ?></small></span>
                    <span class="fd-zone-wx__outlook-rain tnum"><?= $fdZoneMetricIcon('rain') ?><?= $h($fdZoneOutlookDay['rain'] === null ? '—' : number_format($fdZoneOutlookDay['rain'], 0) . '%') ?></span>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </section>


          <?php if ($fdFarmConfigured): ?>
          <div class="fd-overview-primary">
            <section class="vy-bento-card fd-zone-focus" aria-labelledby="fd-zone-focus-title">
              <header class="vy-card-header">
                <div><p class="fd-zone-focus__eyebrow"><?= $h(vayuma_fd_tr('fd_tl_today', $fdLang)) ?></p><h2 class="vy-card-title" id="fd-zone-focus-title"><?= $h(vayuma_fd_tr('fd_zone_today_focus', $fdLang)) ?></h2></div>
                <a class="fd-zone-focus__calendar" href="calendar.php?view=day&amp;date=<?= $h($fdTodayIso) ?>"><?= $h(vayuma_fd_tr('fd_zone_focus_open_plan', $fdLang)) ?><?= $fdZoneArrowIcon ?></a>
              </header>
              <div class="fd-zone-focus__summary">
                <span class="is-due"><?= $fdZoneMoneyIcon('calendar-days') ?><strong class="tnum"><?= count($priorities['due_today']) ?></strong><?= $h(vayuma_fd_tr('fd_focus_due_today', $fdLang)) ?></span>
                <span class="<?= count($priorities['overdue']) > 0 ? 'is-overdue' : 'is-clear' ?>"><?= $fdZoneMoneyIcon('target') ?><strong class="tnum"><?= count($priorities['overdue']) ?></strong><?= $h(count($priorities['overdue']) > 0 ? vayuma_fd_tr('fd_focus_overdue', $fdLang) : vayuma_fd_tr('fd_focus_clear', $fdLang)) ?></span>
              </div>
              <?php if ($fdZoneTask !== null): ?>
                <div class="fd-zone-task" data-fd-focus-task>
                  <?php if ($fdZoneTaskActivityId > 0): ?>
                    <button type="button"
                            class="fd-zone-task__check"
                            data-fd-task-complete
                            data-activity-id="<?= $fdZoneTaskActivityId ?>"
                            data-action="complete"
                            data-csrf-token="<?= $h($_SESSION['vayuma_csrf_token'] ?? '') ?>"
                            data-done-message="<?= $h(vayuma_fd_tr('fd_zone_task_done', $fdLang)) ?>"
                            data-reopen-message="<?= $h(vayuma_fd_tr('fd_zone_task_reopened', $fdLang)) ?>"
                            data-error-message="<?= $h(vayuma_fd_tr('fd_zone_task_error', $fdLang)) ?>"
                            aria-label="<?= $h(vayuma_fd_tr('fd_zone_task_complete', $fdLang)) ?>"
                            aria-pressed="false"><?= $fdZoneCheckIcon ?><span><?= $h(vayuma_fd_tr('fd_zone_task_complete', $fdLang)) ?></span></button>
                  <?php endif; ?>
                  <a class="fd-zone-task__title" href="<?= $h($fdZoneTaskLink) ?>"><?= $h($fdZoneTaskTitle) ?></a>
                  <button type="button" class="fd-zone-task__ai" data-ai-open data-ai-prompt="<?= $h($fdZoneTaskTitle) ?>"><?= $fdZoneMoneyIcon('ai') ?><span><?= $h(vayuma_fd_tr('fd_zone_ask_ai', $fdLang)) ?></span></button>
                </div>
                <p class="fd-zone-task__status" data-fd-task-status role="status" aria-live="polite"></p>
              <?php else: ?>
                <div class="fd-zone-task fd-zone-task--empty">
                  <span class="fd-zone-task__empty-icon" aria-hidden="true"><?= $fdZoneMoneyIcon('checkmark') ?></span>
                  <p><?= $h(vayuma_fd_tr('fd_zone_focus_empty', $fdLang)) ?></p>
                  <a class="fd-zone-task__calendar" href="calendar.php?view=day&amp;date=<?= $h($fdTodayIso) ?>"><?= $h(vayuma_fd_tr('fd_zone_focus_open_plan', $fdLang)) ?><?= $fdZoneArrowIcon ?></a>
                </div>
              <?php endif; ?>
              <?php if (function_exists('vayuma_daily_plan_render') && is_array($dpState) && !empty($dpState['plan'])): ?>
                <div class="fd-zone-focus__plan" id="fd-checklist">
                  <?= vayuma_daily_plan_render($dpState, [
                      'csrf' => (string)($_SESSION['vayuma_csrf_token'] ?? ''),
                      'ai' => $fdAiOn,
                      'dashboard_expanded' => true,
                      'sibling_open' => count(array_filter($intelTodos, static fn(array $todo): bool => ($todo['status'] ?? 'pending') !== 'completed')),
                  ]) ?>
                </div>
              <?php else: ?>
                <p class="fd-plan-unavailable" role="status"><?= $h(vayuma_fd_tr('fd_plan_unavailable', $fdLang)) ?> <a href="calendar.php?view=month"><?= $h(vayuma_fd_tr('fd_calendar_full', $fdLang)) ?> <?= vayuma_svg_glyph('arrow-right') ?></a></p>
              <?php endif; ?>
              <?php /* D20: "Coming up" — same calendar-activities source as the
                        focus counts above; max 3 rows, human dates. */ ?>
              <?php if (!empty($priorities['upcoming'])): ?>
                <details class="fd-zone-focus__coming">
                  <summary class="fd-zone-focus__coming-head"><?= $h($fdLang === 'sw' ? 'Inayokuja' : 'Coming up') ?> <span class="badge badge--muted tnum"><?= count($priorities['upcoming']) ?></span></summary>
                  <ul class="fd-zone-focus__coming-list">
                    <?php foreach (array_slice($priorities['upcoming'], 0, 3) as $fdUpcomingRow): ?>
                      <li><span class="fd-zone-focus__coming-date tnum"><?= $h(vayuma_fd_format_day((string)($fdUpcomingRow['scheduled_date'] ?? ''), $fdLang)) ?></span><a href="calendar.php?view=day&date=<?= $h((string)($fdUpcomingRow['scheduled_date'] ?? '')) ?>"><?= $h((string)($fdUpcomingRow['title'] ?? '')) ?></a></li>
                    <?php endforeach; ?>
                  </ul>
                </details>
              <?php endif; ?>
            </section>

            <?php
            /* ZONE 4: farm-wide lifecycle cards. Every registered crop gets its
               own crop-profile-aware stage, harvest timing and update action. */
            $fdZoneProgressRows = [];
            $fdZoneCsrf = isset($_SESSION['vayuma_csrf_token']) && is_string($_SESSION['vayuma_csrf_token']) ? $_SESSION['vayuma_csrf_token'] : '';
            foreach ($crops as &$c) {
                if (vayuma_fd_valid_date($c['planting_date'] ?? null) === null) $c['planting_date'] = null;
            }
            unset($c);
            foreach ((array)$crops as $fdZoneCropRow) {
                $fdZoneCropId = (int)($fdZoneCropRow['id'] ?? 0);
                if ($fdZoneCropId < 1) continue;
                $fdZoneCropName = vayuma_display_label((string)($fdZoneCropRow['crop_name'] ?? ''), vayuma_fd_tr('fd_setup_step_crop', $fdLang));
                $fdZoneIsLivestock = function_exists('vayuma_fh_is_livestock') && vayuma_fh_is_livestock($fdZoneCropRow);
                $fdZoneProduction = strtolower(trim((string)($fdZoneCropRow['production_type'] ?? '')));
                $fdZoneTypeKey = $fdZoneIsLivestock ? 'fd_zone_progress_type_livestock'
                    : (in_array($fdZoneProduction, ['perennial', 'plantation'], true) ? 'fd_zone_progress_type_perennial' : 'fd_zone_progress_type_seasonal');
                $fdZoneLifecycle = (!$fdZoneIsLivestock && function_exists('vayuma_fh_lifecycle'))
                    ? vayuma_fh_lifecycle($fdZoneCropRow, $fdTodayIso) : null;
                $fdZoneStageLabel = is_array($fdZoneLifecycle) && !empty($fdZoneLifecycle['label_key']) && function_exists('vayuma_fh_tr')
                    ? vayuma_fh_tr((string)$fdZoneLifecycle['label_key'], $fdLang)
                    : vayuma_fd_tr($fdZoneTypeKey, $fdLang);
                $fdZoneIcon = function_exists('vayuma_enterprise_icon')
                    ? vayuma_enterprise_icon((string)($fdZoneCropRow['crop_name'] ?? ''), (string)($fdZoneCropRow['crop_category'] ?? 'crop'))
                    : 'crops';
                $fdZoneManagementHref = 'crops_enterprises.php?farm_id=' . (int)$farmId;
                $fdZoneCounty = trim((string)($selLoc['county_name'] ?? '')) ?: 'Kenya';
                $fdZonePrompt = $fdZoneIsLivestock
                    ? vayuma_fd_tr('fd_zone_progress_ai_prompt_livestock', $fdLang, $fdZoneCropName, $fdZoneCounty)
                    : vayuma_fd_tr('fd_zone_progress_ai_prompt', $fdLang, $fdZoneCropName, $fdZoneStageLabel, $fdZoneCounty);
                $fdZoneCropLedgerHref = $fdZoneLedgerHref . '&crop=' . $fdZoneCropId;
                $fdZoneProgressRows[] = [
                    'id' => $fdZoneCropId, 'name' => $fdZoneCropName, 'type' => $fdZoneTypeKey,
                    'icon' => $fdZoneIcon, 'href' => $fdZoneManagementHref, 'stage' => $fdZoneStageLabel,
                    'lifecycle' => $fdZoneLifecycle, 'livestock' => $fdZoneIsLivestock, 'prompt' => $fdZonePrompt,
                    'ledger_href' => $fdZoneCropLedgerHref, 'main' => !empty($fdZoneCropRow['is_primary']),
                ];
            }
            ?>
            <section class="vy-bento-card fd-zone-crop" data-crop-card id="dash-enterprises" aria-labelledby="fd-zone-crop-title">
              <header class="vy-card-header">
                <div>
                  <h2 class="vy-card-title" id="fd-zone-crop-title"><?= $h(vayuma_fd_tr('fd_zone_crop_progress', $fdLang)) ?></h2>
                  <p class="vy-card-sub"><?= $h(vayuma_fd_tr('fd_zone_progress_count', $fdLang, count($fdZoneProgressRows))) ?></p>
                </div>
                <div class="vy-card-actions">
                  <a class="va-btn va-btn--outline va-btn--sm" href="crops_enterprises.php?farm_id=<?= (int)$farmId ?>"><?= $h(vayuma_fd_tr('fd_bento_manage', $fdLang)) ?><?= $fdZoneArrowIcon ?></a>
                  <a class="va-btn va-btn--primary va-btn--sm" href="crops_enterprises.php?farm_id=<?= (int)$farmId ?>&amp;add=1"><?= $h(vayuma_fd_tr('fd_zone_progress_add_crop', $fdLang)) ?></a>
                </div>
              </header>
              <?php if ($fdZoneProgressRows): ?>
                <div class="fd-farm-progress__grid">
                  <?php foreach ($fdZoneProgressRows as $fdZoneProgress): ?>
                    <article class="fd-farm-progress__item">
                      <header class="fd-farm-progress__head">
                        <a class="fd-farm-progress__icon" href="<?= $h($fdZoneProgress['href']) ?>" aria-label="<?= $h(vayuma_fd_tr('fd_zone_progress_manage_crop', $fdLang, $fdZoneProgress['name'])) ?>"><?= $fdZoneMoneyIcon($fdZoneProgress['icon']) ?></a>
                        <div class="fd-farm-progress__identity">
                          <h3><a href="<?= $h($fdZoneProgress['href']) ?>"><?= $h($fdZoneProgress['name']) ?></a></h3>
                          <p><?= $h(vayuma_fd_tr($fdZoneProgress['type'], $fdLang)) ?><?= $fdZoneProgress['main'] ? ' · ' . $h(vayuma_fd_tr('fd_zone_progress_primary', $fdLang)) : '' ?></p>
                        </div>
                        <?php if ($fdZoneProgress['lifecycle'] !== null): ?><span class="fd-farm-progress__pct tnum"><?= (int)($fdZoneProgress['lifecycle']['pct'] ?? 0) ?>%</span><?php endif; ?>
                      </header>
                      <?php if ($fdZoneProgress['lifecycle'] !== null && function_exists('vayuma_fh_render_lifecycle')): ?>
                        <?= vayuma_fh_render_lifecycle($fdZoneProgress['lifecycle'], (int)$fdZoneProgress['id'], (int)$farmId, $fdZoneCsrf, $fdLang) ?>
                      <?php elseif ($fdZoneProgress['livestock'] && function_exists('vayuma_fh_render_herd_line')): ?>
                        <?= vayuma_fh_render_herd_line(['id' => $fdZoneProgress['id'], 'crop_name' => $fdZoneProgress['name']], (int)$farmId, $fdLang, $livestockMetrics) ?>
                      <?php endif; ?>
                      <div class="fd-farm-progress__actions">
                        <a href="calendar.php#fc-add-h" data-drawer="activity" data-crop-id="<?= (int)$fdZoneProgress['id'] ?>"><?= $fdZoneMoneyIcon('calendar-days') ?><span><?= $h(vayuma_fd_tr('fd_zone_progress_activity', $fdLang)) ?></span></a>
                        <a href="<?= $h($fdZoneProgress['ledger_href']) ?>" data-drawer="money" data-money-mode="expense" data-crop-id="<?= (int)$fdZoneProgress['id'] ?>"><?= $fdZoneMoneyIcon('money') ?><span><?= $h(vayuma_fd_tr('fd_zone_progress_record_expense', $fdLang)) ?></span></a>
                        <a href="<?= $h($fdZoneProgress['ledger_href'] . '#sales') ?>" data-drawer="money" data-money-mode="sale" data-crop-id="<?= (int)$fdZoneProgress['id'] ?>"><?= $fdZoneMoneyIcon('bank') ?><span><?= $h(vayuma_fd_tr('fd_zone_progress_record_sale', $fdLang)) ?></span></a>
                        <button type="button" data-ai-open data-ai-prompt="<?= $h($fdZoneProgress['prompt']) ?>"><?= $fdZoneMoneyIcon('ai') ?><span><?= $h(vayuma_fd_tr('fd_zone_progress_ask_ai', $fdLang)) ?></span></button>
                      </div>
                    </article>
                  <?php endforeach; ?>
                </div>
              <?php else: ?>
                <div class="fd-farm-progress__empty">
                  <p><?= $h(vayuma_fd_tr('fd_zone_progress_empty', $fdLang)) ?></p>
                  <a class="va-btn va-btn--primary va-btn--sm" href="crops_enterprises.php?farm_id=<?= (int)$farmId ?>&amp;add=1"><?= $h(vayuma_fd_tr('fd_zone_progress_add_crop', $fdLang)) ?></a>
                </div>
              <?php endif; ?>
            </section>
          </div>


      <?php require __DIR__ . '/includes/dashboard_command.php'; ?>
      <script src="assets/js/dashboard.js?v=1" defer></script>



          <section class="fd-calendar" id="fd-schedule"
                   aria-labelledby="fd-calendar-title"
                   data-calendar-locale="<?= $fdLang === 'sw' ? 'sw-KE' : 'en-KE' ?>"
                   data-count-pattern="<?= $h(vayuma_fd_tr('fd_calendar_task_count', $fdLang)) ?>"
                   data-empty-message="<?= $h(vayuma_fd_tr('fd_calendar_empty', $fdLang)) ?>"
                   data-error-message="<?= $h(vayuma_fd_tr('fd_calendar_error', $fdLang)) ?>">
            <header class="fd-widget-head">
              <div>
                <h2 id="fd-calendar-title"><?= $h(vayuma_fd_tr('fd_calendar_title', $fdLang)) ?></h2>
                <p class="fd-calendar__month"><?= $h($fdCalendarMonthLabel) ?></p>
              </div>
              <a class="fd-widget-head__link" href="calendar.php?view=month"><?= $h(vayuma_fd_tr('fd_calendar_full', $fdLang)) ?><?= $fdZoneArrowIcon ?></a>
            </header>
            <div class="fd-calendar__weekdays" aria-hidden="true">
              <?php foreach (explode(',', vayuma_fd_tr('fd_calendar_weekdays', $fdLang)) as $fdCalendarWeekday): ?>
                <span><?= $h(trim($fdCalendarWeekday)) ?></span>
              <?php endforeach; ?>
            </div>
            <div class="fd-calendar__grid" role="group" aria-label="<?= $h(vayuma_fd_tr('fd_calendar_select_day', $fdLang)) ?>" data-fd-calendar>
              <?php foreach ($fdCalendarCells as $fdCalendarCell): ?>
                <?php
                $fdCellTasks = $fdCalendarCell['tasks'];
                $fdCellTaskCount = count($fdCellTasks);
                $fdCellAria = vayuma_fd_tr('fd_calendar_day_label', $fdLang, $fdCalendarCell['date'], $fdCellTaskCount);
                ?>
                <?php if (!$fdCalendarCell['in_month']): ?>
                  <span class="fd-calendar__day is-outside" aria-hidden="true"><span class="fd-calendar__number tnum"><?= (int)$fdCalendarCell['day'] ?></span></span>
                <?php else: ?>
                <button type="button"
                        class="fd-calendar__day<?= $fdCalendarCell['is_today'] ? ' is-today' : '' ?><?= $fdCalendarCell['date'] === $fdTodayIso ? ' is-selected' : '' ?><?= $fdCellTaskCount > 0 ? ' has-tasks' : '' ?>"
                        data-fd-calendar-day
                        data-date="<?= $h($fdCalendarCell['date']) ?>"
                        aria-label="<?= $h($fdCellAria) ?>"
                        aria-pressed="<?= $fdCalendarCell['date'] === $fdTodayIso ? 'true' : 'false' ?>">
                  <span class="fd-calendar__number tnum"><?= (int)$fdCalendarCell['day'] ?></span>
                  <?php if ($fdCellTaskCount > 0): ?><span class="fd-calendar__dots" aria-hidden="true"><?php for ($fdDotIndex = 0; $fdDotIndex < min(3, $fdCellTaskCount); $fdDotIndex++): ?><i></i><?php endfor; ?></span><?php endif; ?>
                </button>
                <?php endif; ?>
              <?php endforeach; ?>
            </div>
            <div class="fd-calendar__agenda" data-fd-calendar-agenda aria-live="polite" aria-atomic="true">
              <h3 data-fd-calendar-date><?= $h($fdEatDateLabel . ' · ' . vayuma_fd_tr('fd_calendar_task_count', $fdLang, count($fdCalendarActivities[$fdTodayIso] ?? []))) ?></h3>
              <ul data-fd-calendar-tasks>
                <?php foreach ($fdCalendarActivities[$fdTodayIso] ?? [] as $fdTodayActivity): ?>
                  <li><span class="fd-calendar__task-dot" aria-hidden="true"></span><a href="calendar.php?view=day&amp;date=<?= $h($fdTodayIso) ?>"><?= $h($fdTodayActivity['title']) ?></a></li>
                <?php endforeach; ?>
              </ul>
              <?php if (empty($fdCalendarActivities[$fdTodayIso])): ?><p data-fd-calendar-empty><?= $h(vayuma_fd_tr('fd_calendar_empty', $fdLang)) ?></p><?php else: ?><p data-fd-calendar-empty hidden><?= $h(vayuma_fd_tr('fd_calendar_empty', $fdLang)) ?></p><?php endif; ?>
            </div>
            <script type="application/json" data-fd-calendar-data><?= $fdCalendarDataJson ?></script>
          </section>

          <section class="fd-field-insight" aria-labelledby="fd-field-insight-title">
            <div class="fd-field-insight__art" aria-hidden="true"><?= $fdZoneMoneyIcon('education') ?></div>
            <div class="fd-field-insight__content">
              <p class="fd-field-insight__eyebrow"><?= $h(vayuma_fd_tr('fd_plan_insight_kicker', $fdLang)) ?></p>
              <h2 id="fd-field-insight-title"><?= $h(vayuma_fd_tr('fd_plan_insight_title', $fdLang)) ?></h2>
              <?php if ($fdZoneInsight !== null): ?>
                <?php if (!empty($fdZoneInsight['badge_label'])): ?><span class="fd-field-insight__badge"><?= $h($fdZoneInsight['badge_label']) ?></span><?php endif; ?>
                <h3 class="fd-field-insight__task-title"><?= $h((string)($fdZoneInsight['title'] ?? '')) ?></h3>
                <?php if ($fdInsightSummary !== ''): ?><p class="fd-field-insight__summary"><?= $h($fdInsightSummary) ?></p><?php endif; ?>
                <?php if (!empty($fdZoneInsight['why_today'])): ?>
                  <details class="fd-field-insight__why">
                    <summary><?= $h(vayuma_fd_tr('fd_plan_insight_reason', $fdLang)) ?></summary>
                    <p><?= $h((string)$fdZoneInsight['why_today']) ?></p>
                  </details>
                <?php endif; ?>
                <div class="fd-field-insight__actions">
                  <?php if (!empty($fdZoneInsight['target_route'])): ?><a href="<?= $h((string)$fdZoneInsight['target_route']) ?>"><?= $h(vayuma_fd_tr('fd_plan_insight_more', $fdLang)) ?><?= $fdZoneArrowIcon ?></a><?php endif; ?>
                  <?php if (!empty($fdZoneInsight['ai_prefill_prompt'])): ?><button type="button" data-ai-open data-ai-prompt="<?= $h((string)$fdZoneInsight['ai_prefill_prompt']) ?>"><?= $fdZoneMoneyIcon('ai') ?><span><?= $h(vayuma_fd_tr('fd_zone_ask_ai', $fdLang)) ?></span></button><?php endif; ?>
                </div>
              <?php else: ?>
                <p class="fd-field-insight__summary"><?= $h(vayuma_fd_tr('fd_plan_insight_empty', $fdLang)) ?></p>
              <?php endif; ?>
            </div>
          </section>
          <?php endif; ?>

          <section class="vy-bento-card fd-activity" aria-labelledby="fd-activity-title">
            <header class="fd-activity__head">
              <div>
                <h2 id="fd-activity-title"><?= $h(vayuma_fd_tr('fd_log_title', $fdLang)) ?></h2>
              </div>
              <a class="va-btn va-btn--outline va-btn--sm" href="calendar.php#fc-add-h" data-drawer="activity"><?= $h(vayuma_fd_tr('fd_activity_log_now', $fdLang)) ?><?= $fdZoneArrowIcon ?></a>
            </header>
            <?php if ($fdActivityRows): ?>
              <ol class="fd-activity__list">
                <?php foreach ($fdActivityRows as $fdActivity): ?>
                  <?php
                  $fdActivityIcon = match ($fdActivity['type']) {
                      'farm_registered', 'farm_details_updated', 'farm_location_updated' => 'farm',
                      'enterprise_added', 'enterprise_removed', 'primary_enterprise_set', 'crop_stage_advanced' => 'crops',
                      'livestock_output_logged' => 'livestock',
                      'scouting' => 'diseases',
                      default => 'checkmark',
                  };
                  ?>
                  <li class="fd-activity__item">
                    <span class="fd-activity__mark" aria-hidden="true"><?= $fdZoneMoneyIcon($fdActivityIcon) ?></span>
                    <div class="fd-activity__body">
                      <div class="fd-activity__title-row">
                        <strong><?= $h($fdActivity['label']) ?></strong>
                        <?php if ($fdActivity['date'] !== ''): ?><time class="fd-activity__date tnum" datetime="<?= $h($fdActivity['datetime']) ?>"><?= $h($fdActivity['date']) ?></time><?php endif; ?>
                      </div>
                      <?php if ($fdActivity['detail'] !== ''): ?><p class="fd-activity__detail"><?= $h($fdActivity['detail']) ?></p><?php endif; ?>
                      <?php if ($fdActivity['farm'] !== ''): ?><a class="fd-activity__farm" href="farm_edit.php?id=<?= (int)$fdActivity['farm_id'] ?>"><?= $fdZoneMoneyIcon('farm') ?><span><?= $h($fdActivity['farm']) ?></span></a><?php endif; ?>
                    </div>
                  </li>
                <?php endforeach; ?>
              </ol>
            <?php else: ?>
              <div class="fd-activity__empty" role="status">
                <span class="fd-activity__empty-icon" aria-hidden="true"><?= $fdZoneMoneyIcon('checkmark') ?></span>
                <p><?= $h(vayuma_fd_tr('fd_log_empty', $fdLang)) ?></p>
              </div>
            <?php endif; ?>
          </section>


          <section class="fd-export-row" aria-label="<?= $h($fdLang === 'sw' ? 'Muhtasari wa Msimu (PDF/CSV)' : 'My Season Summary (PDF/CSV)') ?>">
            <span class="fd-export-row__label"><?= $h($fdLang === 'sw' ? 'Muhtasari wa Msimu (PDF/CSV)' : 'My Season Summary (PDF/CSV)') ?></span>
            <div class="fd-export-row__actions">
              <a class="va-btn va-btn--outline va-btn--sm" href="season_report.php?format=print" target="_blank" rel="noopener">PDF</a>
              <a class="va-btn va-btn--outline va-btn--sm" href="season_report.php?format=csv">CSV</a>
            </div>
          </section>

          <?php
          /* Quick-log drawers remain server-rendered and CSRF protected. */
          try {
              require_once __DIR__ . '/includes/quick_drawers.php';
              $fdProduceCats = [];
              $fdPcUnavailable = false;
              try {
                  $fdPcStmt = $conn->prepare('SELECT id, name FROM produce_categories WHERE is_active = 1 ORDER BY sort_order ASC, name ASC LIMIT 60');
                  if ($fdPcStmt) {
                      if ($fdPcStmt->execute()) {
                          $fdPcRes = $fdPcStmt->get_result();
                          while ($fdPcRes && ($fdPcRow = $fdPcRes->fetch_assoc())) $fdProduceCats[] = $fdPcRow;
                      } else {
                          $fdPcUnavailable = true;
                      }
                      $fdPcStmt->close();
                  } else {
                      $fdPcUnavailable = true;
                  }
              } catch (Throwable $e) {
                  $fdPcUnavailable = true;
                  error_log('VAYUMA drawer categories skipped: ' . get_class($e));
              }
              if ($fdPcUnavailable) {
                  echo '<p class="fw-errorbox" role="status">' . $h(vayuma_fd_tr('fd_mk_unavailable', $fdLang)) . '</p>';
              }
              echo vayuma_quick_drawers_render([
                  'farm_id' => $farmId,
                  'crops' => $crops,
                  'produce_categories' => $fdProduceCats,
                  'today' => $fdTodayIso,
                  'county' => is_array($selLoc ?? null) ? (string)($selLoc['county_name'] ?? '') : '',
                  'sw' => $fdLang === 'sw',
              ]);
          } catch (Throwable $e) {
              error_log('VAYUMA quick drawers skipped: ' . get_class($e));
          }
          ?>
          <script src="assets/js/quick-drawers.js?v=3" defer></script>
          <script src="assets/js/daily-plan.js?v=2" defer></script>
        </div>
      <?php endif; ?>

      <footer class="vy-dash-footer" role="contentinfo">
        <p class="vy-dash-footer__copy">&copy; 2026 VAYUMA TRIX &middot; Agritech Innovations Kenya</p>
        <nav class="vy-dash-footer__links" aria-label="Workspace footer">
          <a href="help_support.php"><?= $h(vayuma_fd_tr('fd_qa_help', $fdLang)) ?></a>
          <a href="ai_preferences.php"><?= $h(vayuma_fd_tr('fd_qa_ai_prefs', $fdLang)) ?></a>
          <a href="subscription.php"><?= $h(vayuma_fd_tr('fd_qa_subscription', $fdLang)) ?></a>
        </nav>
      </footer>
    </div>
  </div>
</main>

<div class="va-netstatus" id="vaNetStatus" role="status" aria-live="polite"></div>
<script src="frontend/js/farm-workspace.js?v=2" defer></script>
<script src="assets/js/vayuma-offline-queue.js?v=2" defer></script>
<script src="assets/js/fd-setup-strip.js?v=1" defer></script>
<script src="assets/js/field-actions.js?v=2" defer></script>
<script src="assets/js/farmer-focus.js?v=5" defer></script>
<script>window.VAYUMA_FARM_ID = <?= (int)$farmId ?>;</script>
<script src="assets/js/ledger-live.js?v=3" defer></script>
<?php $hideRecsFab = true; require __DIR__ . '/includes/recommendations_drawer.php'; ?>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/components/ledger_sheets.php';
$fdLedgerViewKey = 'fd_zone_cashflow_view';
echo vayuma_ledger_sheets_html($fdLedgerAvailable ? $fdLedgerSum : ['sales' => ['cents' => 0, 'count' => 0], 'expenses' => ['cents' => 0, 'count' => 0], 'net_cents' => 0, 'recovery_pct' => 0, 'by_category' => []], [
    'lang' => $fdLang,
    'csrf' => (string)($_SESSION['vayuma_csrf_token'] ?? ''),
    'ledger_href' => 'expenses.php' . ($farmId > 0 ? '?farm=' . (int)$farmId : ''),
    'analysis_href' => 'farm_analysis.php' . ($farmId > 0 ? '?farm_id=' . (int)$farmId : ''),
    'farms' => $farms,
    'crops' => $crops,
    'strings' => [
        $fdLedgerViewKey => vayuma_fd_tr($fdLedgerViewKey, $fdLang),
        'fd_zone_sales' => vayuma_fd_tr('fd_zone_sales', $fdLang),
        'fd_zone_expenses' => vayuma_fd_tr('fd_zone_expenses', $fdLang),
        'fd_zone_net' => vayuma_fd_tr('fd_zone_net', $fdLang),
        'fd_zone_sale_records' => vayuma_fd_tr('fd_zone_sale_records', $fdLang),
        'fd_zone_expense_records' => vayuma_fd_tr('fd_zone_expense_records', $fdLang),
        'fd_money_breakdown' => vayuma_fd_tr('fd_money_breakdown', $fdLang),
        'fd_money_where' => vayuma_fd_tr('fd_money_where', $fdLang),
        'fd_money_no_expenses' => vayuma_fd_tr('fd_money_no_expenses', $fdLang),
        'fd_money_open_analysis' => vayuma_fd_tr('fd_money_open_analysis', $fdLang),
        'fd_money_close' => vayuma_fd_tr('fd_money_close', $fdLang),
        'fd_money_new_entry' => vayuma_fd_tr('fd_money_new_entry', $fdLang),
        'fd_money_type' => vayuma_fd_tr('fd_money_type', $fdLang),
        'fd_money_expense' => vayuma_fd_tr('fd_money_expense', $fdLang),
        'fd_money_sale' => vayuma_fd_tr('fd_money_sale', $fdLang),
        'fd_money_farm' => vayuma_fd_tr('fd_money_farm', $fdLang),
        'fd_money_amount' => vayuma_fd_tr('fd_money_amount', $fdLang),
        'fd_money_category' => vayuma_fd_tr('fd_money_category', $fdLang),
        'fd_money_crop' => vayuma_fd_tr('fd_money_crop', $fdLang),
        'fd_money_crop_none' => vayuma_fd_tr('fd_money_crop_none', $fdLang),
        'fd_money_optional' => vayuma_fd_tr('fd_money_optional', $fdLang),
        'fd_money_quantity' => vayuma_fd_tr('fd_money_quantity', $fdLang),
        'fd_money_unit' => vayuma_fd_tr('fd_money_unit', $fdLang),
        'fd_money_date' => vayuma_fd_tr('fd_money_date', $fdLang),
        'fd_money_payment' => vayuma_fd_tr('fd_money_payment', $fdLang),
        'fd_money_none' => vayuma_fd_tr('fd_money_none', $fdLang),
        'fd_money_pay_cash' => vayuma_fd_tr('fd_money_pay_cash', $fdLang),
        'fd_money_pay_mpesa' => vayuma_fd_tr('fd_money_pay_mpesa', $fdLang),
        'fd_money_pay_bank' => vayuma_fd_tr('fd_money_pay_bank', $fdLang),
        'fd_money_note' => vayuma_fd_tr('fd_money_note', $fdLang),
        'fd_money_save_expense' => vayuma_fd_tr('fd_money_save_expense', $fdLang),
        'fd_money_cat_seed' => vayuma_fd_tr('fd_money_cat_seed', $fdLang),
        'fd_money_cat_fertilizer' => vayuma_fd_tr('fd_money_cat_fertilizer', $fdLang),
        'fd_money_cat_labor' => vayuma_fd_tr('fd_money_cat_labor', $fdLang),
        'fd_money_cat_chemicals' => vayuma_fd_tr('fd_money_cat_chemicals', $fdLang),
        'fd_money_cat_transport' => vayuma_fd_tr('fd_money_cat_transport', $fdLang),
        'fd_money_other' => vayuma_fd_tr('fd_money_other', $fdLang),
    ],
]);
require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
