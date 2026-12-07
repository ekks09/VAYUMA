<?php
/**
 * VAYUMA — Farmer Dashboard ("Emerald Obsidian" AgriTech Bento Workspace).
 */
session_start();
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
require_once __DIR__ . '/lib/farmer_dashboard.php';
require_once __DIR__ . '/lib/farmer_hub_intelligence.php';
require_once __DIR__ . '/lib/notification_center.php';
require_once __DIR__ . '/includes/dashboard_sync.php';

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

/* Flagship grouped sidebar IA (EN/SW): Overview | Farm | Market & Finance |
   Community & Advisory | Account & Tools. Labels never truncate (CSS).
   Profile & Settings stays absent here: the sidebar renders it once via the
   shared category link, and skips any profile.php entry declared here. */
$fdNavSw = ($current_language ?? 'en') === 'sw';
$navGroups = [
    $fdNavSw ? 'Muhtasari' : 'Overview' => [
        $fdNavSw ? 'Muhtasari' : 'Overview' => 'farmer_dashboard.php',
        $fdNavSw ? 'Mashamba Yangu' : 'My Farms' => 'my_farms.php',
    ],
    $fdNavSw ? 'Shamba' : 'Farm' => [
        $fdNavSw ? 'Mazao na Mifugo' : 'Enterprises' => 'crops_enterprises.php',
        $fdNavSw ? 'Kazi na Dawa' : 'Tasks & Spray' => 'calendar.php',
        $fdNavSw ? 'Afya ya Mazao' : 'Crop Health' => 'crop_health.php',
    ],
    $fdNavSw ? 'Soko na Fedha' : 'Market & Finance' => [
        $fdNavSw ? 'Soko' : 'Marketplace' => 'market_connect.php',
        $fdNavSw ? 'Leja ya Fedha' : 'Cashbook' => 'expenses.php',
        $fdNavSw ? 'Tangaza Mazao Sokoni' : 'List Produce' => 'add_produce.php',
    ],
    $fdNavSw ? 'Jamii na Ushauri' : 'Community & Advisory' => [
        $fdNavSw ? 'Taarifa za Karibu' : 'Local Pulse' => 'farmer_community.php',
        $fdNavSw ? 'Miradi ya Serikali' : 'Gov Schemes' => 'schemes.php',
    ],
    $fdNavSw ? 'Akaunti na Zana' : 'Account & Tools' => [
        'VAYUMA TRIX AI' => 'feature_access.php?feature=ai',
        $fdNavSw ? 'Mwongozo wa Hali ya Hewa' : 'Climate Guidance' => 'climate.php',
        $fdNavSw ? 'Uchambuzi wa Udongo' : 'Soil Analysis' => 'soil_analysis.php',
        $fdNavSw ? 'Alama ya Kilimo' : 'Farming Score' => 'farming_score.php',
        $fdNavSw ? 'Fursa za Mazao' : 'Crop Opportunities' => 'crop_opportunities.php',
        $fdNavSw ? 'Usajili' : 'Subscription' => 'subscription.php',
        $fdNavSw ? 'Msaada' : 'Help & Support' => 'help_support.php',
    ],
];
$navLinks = array_merge(...array_values($navGroups));
$hideSidebarSubscriptionBtn = true;

// ── Category stats for farmer listings ──
$categoryStats = [];
$totalListings = 0;
try {
    $stmt = $conn->prepare(
        'SELECT pc.id, pc.name, pc.color_hex, pc.slug, COUNT(pl.id) AS listing_count
         FROM produce_categories pc
         LEFT JOIN produce_listings pl ON pl.category_id = pc.id AND pl.farmer_id = ? AND pl.status = "available"
         WHERE pc.is_active = 1
         GROUP BY pc.id
         ORDER BY pc.sort_order ASC, pc.name ASC'
    );
    if (!$stmt) throw new RuntimeException('Category prepare failed');
    $stmt->bind_param('i', $userId);
    if (!$stmt->execute()) throw new RuntimeException('Category query failed');
    $catResult = $stmt->get_result();
    if (!$catResult) throw new RuntimeException('Category results unavailable');
    while ($row = $catResult->fetch_assoc()) {
        $categoryStats[] = $row;
        $totalListings += (int)($row['listing_count'] ?? 0);
    }
    $stmt->close();
} catch (Throwable $e) {
    error_log('Farmer listing metrics unavailable: ' . $e->getMessage());
    $categoryStats = [];
    $totalListings = null;
}

/* ---------- Workspace data loaded prior to topbar shell ---------- */
$farms = vayuma_farmer_farms($conn, $userId);
$dbFailed = $farms === null;
$farms = $farms ?? [];
$ownedIds = array_map(static fn($f) => (int)$f['id'], $farms);

$farmId = (int)($_GET['farm_id'] ?? 0);
if ($farmId < 1 || !in_array($farmId, $ownedIds, true)) $farmId = (int)($_SESSION['fw_farm_id'] ?? 0);
if ($farmId < 1 || !in_array($farmId, $ownedIds, true)) $farmId = $ownedIds[0] ?? 0;
if ($farmId > 0) $_SESSION['fw_farm_id'] = $farmId;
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

/* Topbar stays minimal: brand left, EN|SW + bell + profile chip right.
   The farm context pill is intentionally gone — the workspace bar below owns
   the greeting and the farm switcher. */
$bootSkeleton = 'farmer';
$topbarLanguage = 'compact';
$hideTopbarTrialPill = true;
$showTopbarProfilePill = true;
$fdShell = true;
$GLOBALS['vayumaNcSetupPush'] = false;
require_once __DIR__ . '/includes/ui_simple.php';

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
        $locStmt = $conn->prepare('SELECT farm_id, county_id, county_name, sub_county_name, ward_name, village, location_source FROM farm_locations WHERE farm_id=? LIMIT 1');
        if ($locStmt) {
            $locStmt->bind_param('i', $farmId);
            $locStmt->execute();
            $selLoc = $locStmt->get_result()->fetch_assoc() ?: null;
            $locStmt->close();
            $completeness = vayuma_farm_completeness($selectedFarm, $selLoc, $crops, $progress);
        }
    } catch (Throwable $e) {
        /* completeness stays partial rather than lying */
    }
}

$activities = vayuma_recent_farm_activities($conn, $userId, 5);
$marketSummary = ['listings' => null, 'requests' => null];
$recentNotifications = [];
if (!$dbFailed) {
    $marketSummary = vayuma_farmer_marketplace_summary($conn, $userId);
    try {
        $recentNotifications = vayuma_notifications_list($conn, $userId, 3) ?: [];
    } catch (Throwable $e) {
        $recentNotifications = [];
    }
}

/* All-time farm ledger summary for the cashflow cards. Best-effort: the row
   renders the market card alone when the ledger is unavailable. */
$cashSummary = null;
if (!$dbFailed && $farmId > 0) {
    try {
        require_once __DIR__ . '/lib/farm_expenses.php';
        $cashSummary = vayuma_expense_season_summary($conn, $userId, $farmId);
    } catch (Throwable $e) {
        error_log('VAYUMA dashboard cashflow skipped: ' . get_class($e));
        $cashSummary = null;
    }
}

/* Calendar priorities, unread count & pending recommendations. Every dashboard
   date anchors to Africa/Nairobi (EAT) — never the server zone. */
require_once __DIR__ . '/lib/agronomy_scheduler.php';
$fdEatToday = new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi'));
$fdTodayIso = $fdEatToday->format('Y-m-d');
$fdWindowStart = $fdEatToday->modify('-30 days')->format('Y-m-d');
$fdWindowEnd = $fdEatToday->modify('+7 days')->format('Y-m-d');
$cal = [];
$priorities = ['due_today' => [], 'overdue' => [], 'upcoming' => []];
$unread = 0;
if (!$dbFailed && $farmId > 0) {
    try {
        $cal = vayuma_calendar_activities($conn, $userId, $farmId, null, null, null, null, $fdWindowStart, $fdWindowEnd, 300) ?? [];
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
try {
    $fdLocationDone = null;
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
$fdSetupShown = !$dbFailed && !empty($fdSetup['open']);
$vayumaChecklistOpen = ($vayumaActivation && !$vayumaActivation['all_done']) || $fdSetupShown;

/* Sync trial reminders, deterministic evaluators & marketplace demand signals */
vayuma_trial_reminders_sync($conn, $userId);
vayuma_ai_evaluator_sync($conn, $userId, (string)($_SESSION['role'] ?? 'farmer'));
vayuma_ai_marketplace_signals($conn, $userId);

/* Daily checklist + AI Support availability */
$fdAiOn = false;
$dailyPlanHtml = '';
$dailyPlanExcludeIds = [];
$dailyPlanCount = 0;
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

/* Proactive farm intelligence: Check-out strip + daily To-Dos + Explore.
   Ensured here (after the plan, so KB twins of plan items are deduped) and
   rendered above the grid (strip) and in ROW 1 (To-Dos inside the hub schedule card).
   The plan widget renders after this so its sibling note knows the To-Do
   count; failures degrade to no intelligence block, never a broken page. */
$intelStripHtml = '';
$intelTodos = [];
$intelExplore = [];
$intelPersisted = false;
$intelExperience = 'beginner';
$intelPlanOpen = 0;
$intelPlanKeys = [];
try {
    require_once __DIR__ . '/lib/farm_intelligence.php';
    if (!$dbFailed && $selectedFarm && $farmId > 0) {
        foreach ((array)($dpState['items'] ?? []) as $dpItem) {
            if (!empty($dpItem['item_key'])) $intelPlanKeys[] = (string)$dpItem['item_key'];
            if ((string)($dpItem['msg_key'] ?? '') === 'dp_crop_nodate') continue;
            if (empty($dpItem['done'])) $intelPlanOpen++;
        }
        $intelProfile = vayuma_intel_profile($conn, $userId);
        $intelExperience = (string)($intelProfile['experience_level'] ?? 'beginner');
        $intelDate = vayuma_intel_today();
        $intelWx = vayuma_intel_weather_day($conn, $selectedFarm, $intelDate);
        $intelTodoState = vayuma_intel_ensure_todos($conn, $userId, $farmId, [
            'farm' => $selectedFarm, 'crops' => $crops, 'weather' => $intelWx,
            'date' => $intelDate, 'profile' => $intelProfile,
            'plan_keys' => $intelPlanKeys, 'lang' => $current_language ?? null,
        ]);
        $intelNudgeState = vayuma_intel_ensure_nudges($conn, $userId, $farmId, [
            'farm' => $selectedFarm, 'crops' => $crops, 'weather' => $intelWx,
            'date' => $intelDate, 'profile' => $intelProfile, 'lang' => $current_language ?? null,
        ]);
        if (!empty($intelTodoState['ok'])) {
            $intelTodos = (array)($intelTodoState['todos'] ?? []);
            $intelPersisted = !empty($intelTodoState['persisted']);
        }
        if (!empty($intelNudgeState['ok'])) {
            $intelExplore = (array)($intelNudgeState['explore'] ?? []);
            $intelStripHtml = vayuma_intel_render_strip((array)($intelNudgeState['check_out'] ?? []), [
                'csrf' => (string)$_SESSION['vayuma_csrf_token'], 'farm_id' => $farmId,
                'lang' => $current_language ?? null, 'persisted' => !empty($intelNudgeState['persisted']),
            ]);
        }
    }
} catch (Throwable $e) {
    error_log('VAYUMA intelligence block skipped: ' . get_class($e));
    $intelStripHtml = '';
    $intelTodos = [];
    $intelExplore = [];
}
$intelOpenCount = 0;
foreach ($intelTodos as $intelTodoRow) {
    if (($intelTodoRow['status'] ?? 'pending') !== 'completed') $intelOpenCount++;
}
try {
    if (!empty($dpState['ok']) && !empty($dpState['plan'])) {
        $dpAiConsent = !empty($progress['agronomic_consent_at']);
        $dailyPlanHtml = vayuma_daily_plan_render($dpState, [
            'csrf' => (string)$_SESSION['vayuma_csrf_token'],
            'ai' => $fdAiOn && $dpAiConsent,
            'sibling_open' => $intelOpenCount,
        ]);
        foreach ((array)($dpState['items'] ?? []) as $dpItem) {
            if ((string)($dpItem['msg_key'] ?? '') === 'dp_crop_nodate') continue;
            $dailyPlanCount++;
            if (!empty($dpItem['activity_id'])) $dailyPlanExcludeIds[] = (int)$dpItem['activity_id'];
        }
    }
} catch (Throwable $e) {
    error_log('VAYUMA daily plan render skipped: ' . get_class($e));
}
$fdAiHtml = vayuma_fd_render_ai($fdAiOn, $fdLang);

/* Trust badge HTML for Farm Hero Card */
$trustBadgeHtml = '';
if ($verificationStatus !== null) {
    $trust_status = $verificationStatus ?? 'unverified';
    $trust_label = $verificationStatus === 'verified' ? 'Verified' : ($verificationStatus === 'pending' ? 'Verification pending' : 'Unverified');
    ob_start();
    require __DIR__ . '/includes/trust_badge.php';
    $trustBadgeHtml = (string)ob_get_clean();
}

          /* Strict live farm weather: registered-farm coords (stored GPS, else a
             one-time geocode of the saved town that persists to farm_locations,
             else the saved county centroid), then ONE exact-spec Open-Meteo
             fetch. Failures degrade to the explicit unavailable card — the
             dashboard never shows seasonal normals or dummy figures. */
          $syncOpenCount = 0;
          $liveWxPayload = null;
          try {
              require_once __DIR__ . '/lib/farm_weather_live.php';
              $fdSelLoc = null;
              try {
                  $fdLocStmt = $conn->prepare('SELECT farm_id, county_id, county_name, sub_county_name, ward_name, village, latitude, longitude, location_source FROM farm_locations WHERE farm_id=? LIMIT 1');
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
              $liveWx = null;
              if ($liveCoords['lat'] !== null && $liveCoords['lon'] !== null) {
                  $liveWx = vayuma_livewx_fetch((float)$liveCoords['lat'], (float)$liveCoords['lon']);
              }
              $liveWxPayload = ['wx' => $liveWx, 'coords' => $liveCoords, 'farm_id' => $farmId];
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

<style>
  html { scroll-behavior: auto; }
  body { overflow-anchor: none; }
</style>

<main class="va-page-main fd-bento-page" id="va-main-content">
  <div class="va-container va-simple-dashboard-grid" data-va-drawer-until="1023">
    <?php if ($userId > 0): ?>
    <?php $dashboardIconPartial = 'dashboard_farmer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>
    <?php endif; ?>

    <div class="va-main--content fd-dash" style="min-width:0;">
      <link rel="stylesheet" href="frontend/css/farm-workspace.css?v=4">
      <link rel="stylesheet" href="frontend/css/elevate.css?v=3">
      <link rel="stylesheet" href="assets/css/daily-plan.css?v=5">
      <link rel="stylesheet" href="assets/css/today-hub.css?v=6">
      <link rel="stylesheet" href="assets/css/farmer-dashboard.css?v=17">
      <link rel="stylesheet" href="assets/css/four-zone-overview.css?v=2">
      <link rel="stylesheet" href="assets/css/farmer-dashboard-redesign.css?v=3">


      <?php if (!empty($_SESSION['registration_success'] ?? false)): ?>
      <div class="vy-toast-banner va-mb-4" role="status" aria-label="Welcome">
        <div>
          <strong>Welcome to VAYUMA TRIX, <?= $h($greetName) ?>!</strong>
          <p>Your workspace is ready. Register your farm to unlock weather advisories, crop schedules, and buyer matching.</p>
        </div>
        <a href="onboarding/step.php" class="va-btn va-btn--primary va-btn--sm">Register your farm</a>
      </div>
      <?php unset($_SESSION['registration_success']); ?>
      <?php endif; ?>

      <header class="vy-workspace-bar">
        <div class="vy-workspace-bar__left">
          <h1 class="vy-workspace-bar__title fd-greet-2line"><span class="fd-greet-2line__l1"><?= $h($heroGreetingL1) ?></span> <span class="fd-greet-2line__name"><?= $h($firstName) ?></span></h1>
          <p class="fd-farm-badge">
            <span class="fd-farm-badge__name"><?= $h((string)($selectedFarm['farm_name'] ?? '')) ?><?php if (!empty($selectedFarm['farm_size']) && is_numeric($selectedFarm['farm_size'])): ?> · <?= $h(rtrim(rtrim(number_format((float)$selectedFarm['farm_size'], 2, '.', ''), '0'), '.')) ?> <?= $h((string)($selectedFarm['farm_size_unit'] ?? 'ac')) ?><?php endif; ?></span>
            <?php if ((string)($selLoc['location_source'] ?? '') === 'gps'): ?>
              <span class="fd-farm-badge__verified">✓ <?= $h(vayuma_fd_tr('fd_zone_verified', $fdLang)) ?></span>
            <?php endif; ?>
          </p>
          <p class="fd-eat-date tnum"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true" focusable="false"><rect x="3.5" y="5" width="17" height="15" rx="2"/><path d="M7.5 3.5v3M16.5 3.5v3M3.5 9.5h17"/></svg><?= $h($fdEatDateLabel) ?> · EAT</p>
          <?php if (!$selectedFarm && $trustBadgeHtml !== ''): ?><?= $trustBadgeHtml ?><?php endif; ?>
        </div>
        <div class="vy-workspace-bar__right">
          <?php if (count($farms) > 1): ?>
          <form method="GET" action="farmer_dashboard.php" class="fw-farmselect">
            <label for="fwFarmSelect" class="vy-sr">Selected farm</label>
            <select id="fwFarmSelect" name="farm_id" data-base="farmer_dashboard.php" class="vy-input vy-input--select">
              <?php foreach ($farms as $f): ?>
              <option value="<?= (int)$f['id'] ?>" <?= (int)$f['id'] === $farmId ? 'selected' : '' ?>><?= $h(vayuma_display_label((string)$f['farm_name'], 'Farm')) ?></option>
              <?php endforeach; ?>
            </select>
            <noscript><button type="submit" class="va-btn va-btn--outline va-btn--sm">Switch</button></noscript>
          </form>
          <?php endif; ?>
        </div>
      </header>

      <?php if ($fdSetupShown): ?>
      <div class="fd-setup-pin"><?= vayuma_fd_render_setup($fdSetup, $fdLang) ?></div>
      <?php endif; ?>

      <?php
      /* ZONE 1 (4-zone spec): one farm-weather summary with a clear
         unavailable state. Never substitute sample or regional data. */
      $fdZoneWx = is_array($liveWxPayload['wx'] ?? null) ? $liveWxPayload['wx'] : null;
      $fdZonePlace = is_array($selLoc ?? null) ? trim((string)($selLoc['ward_name'] ?? '')) : '';
      if ($fdZonePlace === '') $fdZonePlace = is_array($selLoc ?? null) ? trim((string)($selLoc['sub_county_name'] ?? '')) : '';
      if ($fdZonePlace === '') $fdZonePlace = is_array($selLoc ?? null) ? trim((string)($selLoc['county_name'] ?? '')) : '';
      $fdZoneApprox = ($liveWxPayload['coords']['mode'] ?? '') === 'county' && !empty($liveWxPayload['coords']['approximate']);
      $fdZoneLine = vayuma_fd_tr('fd_zone_wx_unavailable', $fdLang);
      $fdZoneUpdated = '';
      if ($fdZoneWx !== null) {
          $fdZoneCond = '';
          try {
              if (function_exists('vayuma_livewx_condition')) {
                  $fdZoneCondKey = vayuma_livewx_condition(isset($fdZoneWx['code']) && is_numeric($fdZoneWx['code']) ? (int)$fdZoneWx['code'] : null);
                  $fdZoneCond = function_exists('vayuma_aip_tr')
                      ? vayuma_aip_tr('aip_cond_' . $fdZoneCondKey, $fdLang)
                      : ucfirst(str_replace('_', ' ', $fdZoneCondKey));
              }
          } catch (Throwable $e) { $fdZoneCond = ''; }
          $fdZoneRain = null;
          foreach ((array)($fdZoneWx['daily'] ?? []) as $fdZoneDay) {
              if (isset($fdZoneDay['rain_prob']) && is_numeric($fdZoneDay['rain_prob'])) { $fdZoneRain = (float)$fdZoneDay['rain_prob']; break; }
          }
          $fdZoneVerdict = '';
          try {
              $fdZoneNote = function_exists('vayuma_livewx_spray_hourly') ? vayuma_livewx_spray_hourly($fdZoneWx, $fdLang) : null;
              if (!is_array($fdZoneNote)) $fdZoneNote = function_exists('vayuma_livewx_spray_note') ? vayuma_livewx_spray_note($fdZoneWx, $fdLang) : null;
              if (is_array($fdZoneNote)) {
                  $fdZoneTone = (string)($fdZoneNote['tone'] ?? 'info');
                  $fdZoneVerdict = $fdZoneTone === 'bad' ? vayuma_fd_tr('fd_zone_wx_hold', $fdLang)
                      : ($fdZoneTone === 'caution' ? vayuma_fd_tr('fd_zone_wx_caution', $fdLang) : vayuma_fd_tr('fd_zone_wx_go', $fdLang));
              }
          } catch (Throwable $e) { $fdZoneVerdict = ''; }
          $fdZoneParts = [];
          if (isset($fdZoneWx['temp']) && is_numeric($fdZoneWx['temp'])) $fdZoneParts[] = (int)round((float)$fdZoneWx['temp']) . '°C' . ($fdZoneCond !== '' ? ' ' . $fdZoneCond : '');
          elseif ($fdZoneCond !== '') $fdZoneParts[] = $fdZoneCond;
          if ($fdZoneRain !== null) $fdZoneParts[] = (int)round($fdZoneRain) . '% ' . ($fdLang === 'sw' ? 'Mvua' : 'Rain');
          $fdZoneLine = implode(' · ', $fdZoneParts);
          if ($fdZoneLine === '') $fdZoneLine = vayuma_fd_tr('fd_zone_wx_unavailable', $fdLang);
          if ($fdZonePlace !== '') $fdZoneLine .= ($fdZoneLine !== '' ? ' ' : '') . '(' . $fdZonePlace . ')';
          if ($fdZoneApprox) $fdZoneLine .= ' · ' . vayuma_fd_tr('fd_zone_wx_approximate', $fdLang);
          if ($fdZoneVerdict !== '') $fdZoneLine .= ($fdZoneLine !== '' ? ' — ' : '') . $fdZoneVerdict;
          $fdZoneObserved = trim((string)($fdZoneWx['observed_at'] ?? ''));
          if ($fdZoneObserved !== '') {
              try {
                  $fdZoneTz = new DateTimeZone((string)($fdZoneWx['timezone'] ?? 'Africa/Nairobi') ?: 'Africa/Nairobi');
                  $fdZoneObservedAt = new DateTimeImmutable(str_replace('T', ' ', $fdZoneObserved), $fdZoneTz);
                  $fdZoneAgeMinutes = max(0, (int)floor(($fdEatToday->getTimestamp() - $fdZoneObservedAt->getTimestamp()) / 60));
                  if ($fdZoneAgeMinutes < 1) $fdZoneUpdated = vayuma_fd_tr('fd_zone_wx_updated_now', $fdLang);
                  elseif ($fdZoneAgeMinutes < 180) $fdZoneUpdated = vayuma_fd_tr('fd_zone_wx_updated_ago', $fdLang, $fdZoneAgeMinutes);
                  else $fdZoneUpdated = vayuma_fd_tr('fd_zone_wx_updated_at', $fdLang, $fdZoneObservedAt->setTimezone(new DateTimeZone('Africa/Nairobi'))->format('H:i'));
              } catch (Throwable $e) { $fdZoneUpdated = ''; }
          }
      }
          ?>
      <div class="fd-zone-wx<?= $fdZoneWx === null ? ' is-unavailable' : '' ?>" role="status" aria-label="<?= $h(vayuma_fd_tr('fd_weather_title', $fdLang)) ?>">
        <svg class="fd-zone-wx__icon" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 2.7l5.7 5.7a8 8 0 1 1-11.4 0z"/></svg>
        <div class="fd-zone-wx__content">
          <p class="fd-zone-wx__line tnum"><?= $h($fdZoneLine) ?></p>
          <?php if ($fdZoneWx !== null && $fdZoneUpdated !== ''): ?><p class="fd-zone-wx__meta"><?= $h($fdZoneUpdated) ?></p><?php endif; ?>
          <?php if ($fdZoneWx === null): ?>
            <?php if ($farmId < 1 || (($liveWxPayload['coords']['mode'] ?? 'none') === 'none')): ?>
              <a class="fd-zone-wx__action" href="farm_setup.php?step=location<?= $farmId > 0 ? '&amp;farm_id=' . (int)$farmId : '' ?>"><?= $h(vayuma_fd_tr('fd_zone_wx_setup', $fdLang)) ?></a>
            <?php else: ?>
              <a class="fd-zone-wx__action" href="farmer_dashboard.php?farm_id=<?= (int)$farmId ?>"><?= $h(vayuma_fd_tr('fd_zone_wx_retry', $fdLang)) ?></a>
            <?php endif; ?>
          <?php endif; ?>
        </div>
      </div>

      <?php
      /* ZONE 2 (4-zone spec): 2x2 cash grid — all-time farm expenses, recorded
         Sales, Net Cashflow (KES only) and Active Listings with the green
         List pill. Replaces the old pulse/cashflow rows on Overview. */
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
          return '<svg class="va-icon" width="17" height="17" aria-hidden="true" focusable="false"><use href="frontend/images/icons.svg?v=20261202#va-icon-' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '"/></svg>';
      };
      ?>
      <section class="fd-zone-cash" aria-label="<?= $h(vayuma_fd_tr('fd_pulse_title', $fdLang)) ?>">
        <div class="fd-zone-cash__cell">
          <div class="fd-zone-cash__heading">
            <p class="fd-zone-cash__label"><?= $h(vayuma_fd_tr('fd_zone_expenses', $fdLang)) ?></p>
            <a class="fd-zone-cash__icon-action" href="<?= $h($fdZoneLedgerHref) ?>" data-drawer="money" data-money-mode="expense" aria-label="<?= $h(vayuma_fd_tr('fd_zone_progress_record_expense', $fdLang)) ?>"><?= $fdZoneMoneyIcon('money') ?></a>
          </div>
          <p class="fd-zone-cash__value tnum"><?= $h($fdZoneFmt($fdZoneExp)) ?></p>
          <?php if ($fdZoneExpenseCount !== null): ?><p class="fd-zone-cash__meta"><?= $h(vayuma_fd_tr('fd_zone_expense_records', $fdLang, $fdZoneExpenseCount)) ?></p><?php endif; ?>
          <a class="fd-zone-cash__action" href="<?= $h($fdZoneLedgerHref) ?>" data-drawer="money" data-money-mode="expense"><?= $fdZoneMoneyIcon('plus-circle') ?><span><?= $h(vayuma_fd_tr('fd_zone_progress_record_expense', $fdLang)) ?></span></a>
        </div>
        <div class="fd-zone-cash__cell">
          <div class="fd-zone-cash__heading">
            <p class="fd-zone-cash__label"><?= $h(vayuma_fd_tr('fd_zone_sales', $fdLang)) ?></p>
            <a class="fd-zone-cash__icon-action" href="<?= $h($fdZoneLedgerHref . '#sales') ?>" data-drawer="money" data-money-mode="sale" aria-label="<?= $h(vayuma_fd_tr('fd_zone_progress_record_sale', $fdLang)) ?>"><?= $fdZoneMoneyIcon('bank') ?></a>
          </div>
          <p class="fd-zone-cash__value tnum"><?= $h($fdZoneFmt($fdZoneRev)) ?></p>
          <?php if ($fdZoneSaleCount !== null): ?><p class="fd-zone-cash__meta"><?= $h(vayuma_fd_tr('fd_zone_sale_records', $fdLang, $fdZoneSaleCount)) ?></p><?php endif; ?>
          <a class="fd-zone-cash__action" href="<?= $h($fdZoneLedgerHref . '#sales') ?>" data-drawer="money" data-money-mode="sale"><?= $fdZoneMoneyIcon('plus-circle') ?><span><?= $h(vayuma_fd_tr('fd_zone_progress_record_sale', $fdLang)) ?></span></a>
        </div>
        <div class="fd-zone-cash__cell">
          <div class="fd-zone-cash__heading">
            <p class="fd-zone-cash__label"><?= $h(vayuma_fd_tr('fd_zone_net', $fdLang)) ?></p>
            <a class="fd-zone-cash__icon-action" href="<?= $h($fdZoneLedgerHref) ?>" aria-label="<?= $h(vayuma_fd_tr('fd_zone_cashflow_view', $fdLang)) ?>"><?= $fdZoneMoneyIcon('bank') ?></a>
          </div>
          <p class="fd-zone-cash__value tnum"><?= $h($fdZoneFmt($fdZoneNet)) ?></p>
          <p class="fd-zone-cash__meta"><?= $h(vayuma_fd_tr('fd_zone_cashflow_formula', $fdLang)) ?></p>
          <a class="fd-zone-cash__action" href="<?= $h($fdZoneLedgerHref) ?>"><?= $fdZoneMoneyIcon('money') ?><span><?= $h(vayuma_fd_tr('fd_zone_cashflow_view', $fdLang)) ?></span></a>
        </div>
        <div class="fd-zone-cash__cell fd-zone-cash__cell--listings">
          <p class="fd-zone-cash__label"><?= $h(vayuma_fd_tr('fd_zone_listings', $fdLang)) ?></p>
          <div class="fd-zone-cash__listrow">
            <p class="fd-zone-cash__value tnum"><?= $totalListings === null ? '—' : $h((string)(int)$totalListings) ?></p>
            <a class="fd-zone-cash__list" href="add_produce.php">+ <?= $h(vayuma_fd_tr('fd_zone_list', $fdLang)) ?></a>
          </div>
        </div>
      </section>

      <?php $setupBanner = ($_GET['setup'] ?? '') === 'complete' ? 'complete' : (($_GET['setup'] ?? '') === 'done' ? 'done' : null); ?>
      <?php if ($setupBanner !== null && !$dbFailed && $farms): ?>
      <div class="vy-setup-done" role="status">
        <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9"/><path d="M8 12.5l2.8 2.8L16.5 9.5"/></svg>
        <div><strong><?= h(t($setupBanner === 'complete' ? 'su_done_title' : 'dash_setup_done_title')) ?></strong><p><?= h(t($setupBanner === 'complete' ? 'su_done_body' : 'dash_setup_done_body')) ?></p></div>
      </div>
      <?php endif; ?>

      <?php
      /* Subscription banner: the active-trial strip is suppressed here because the
         sticky topbar already carries the "Free Trial: X days left" pill linking to
         subscription.php; payment-due / expired / claimable states still render. */
      echo render_subscription_banner($conn, $userId, false, ['hide_active_trial' => true]);

      if (!$fdSetupShown && $vayumaActivation && !$vayumaActivation['all_done'] && !$farms) {
          echo vayuma_activation_checklist_render($vayumaActivation['steps']);
      }
      if (!$dbFailed && !$farms) {
          echo vayuma_ns_render(vayuma_ns_steps($conn, $userId, 'farmer', [
              'lang' => $current_language ?? null,
              'skip' => array_values(array_unique(array_merge(
                  array_merge(['farm'], $vayumaChecklistOpen ? VAYUMA_NS_CHECKLIST_KEYS : []),
                  $fdSetupShown ? array_merge(['crop', 'planting', 'payout'], vayuma_fd_setup_skip_keys($fdSetup)) : []
              ))),
          ]));
      }
      ?>

      <?php if ($dbFailed): ?>
        <div class="fw-errorbox va-mb-6" role="alert">
          We could not load your farm information right now. Check your connection and <a href="farmer_dashboard.php" style="color:inherit;">refresh</a> — your records are safe on the server.
        </div>
        <?= $fdAiHtml ?>
      <?php elseif (!$farms): ?>
        <div class="vy-bento-card vy-empty-hero va-mb-6">
          <h3>Welcome to your farm workspace</h3>
          <p>Register your farm to unlock VAYUMA's weather &amp; spray advisories, crop calendar, and verified buyer marketplace. Setup takes about three minutes and saves at every step.</p>
          <div class="vy-card-actions">
            <a class="va-btn va-btn--primary" href="farm_setup.php?step=identity&start=1">Register your farm</a>
          </div>
        </div>
        <?= $fdAiHtml ?>
        <?php if ($totalListings === null): ?>
        <?= vayuma_fd_render_market_empty('unavailable', $fdLang) ?>
        <?php endif; ?>
      <?php else: ?>

        <?php if ($intelStripHtml !== ''): ?>
        <?= $intelStripHtml ?>
        <?php endif; ?>

        <?php
        /* Season objectives data (rendered in Row 4 beside the farm snapshot). */
        require_once __DIR__ . '/lib/farm_objectives.php';
        $objectiveNotice = (string)($_SESSION['objective_notice'] ?? '');
        $objectiveNoticeError = (string)($_SESSION['objective_notice_error'] ?? '');
        unset($_SESSION['objective_notice'], $_SESSION['objective_notice_error']);
        if ($objectiveNotice !== '') echo '<div class="va-toast va-toast--success" role="status"><div class="va-toast--msg">' . h($objectiveNotice) . '</div></div>';
        if ($objectiveNoticeError !== '') echo '<div class="va-toast va-toast--error" role="alert"><div class="va-toast--msg">' . h($objectiveNoticeError) . '</div></div>';
        $drawerFlash = (string)($_SESSION['drawer_flash'] ?? '');
        $drawerError = (string)($_SESSION['drawer_error'] ?? '');
        unset($_SESSION['drawer_flash'], $_SESSION['drawer_error']);
        if ($drawerFlash !== '') echo '<div class="va-toast va-toast--success" role="status"><div class="va-toast--msg">' . h($drawerFlash) . '</div></div>';
        if ($drawerError !== '') echo '<div class="va-toast va-toast--error" role="alert"><div class="va-toast--msg">' . h($drawerError) . '</div></div>';
        $stageFlash = (string)($_SESSION['stage_flash'] ?? '');
        unset($_SESSION['stage_flash']);
        if ($stageFlash === 'saved') echo '<div class="va-toast va-toast--success" role="status"><div class="va-toast--msg">' . h(vayuma_fd_tr('fd_stage_saved', $fdLang)) . '</div></div>';
        elseif ($stageFlash === 'error') echo '<div class="va-toast va-toast--error" role="alert"><div class="va-toast--msg">' . h(vayuma_fd_tr('fd_stage_error', $fdLang)) . '</div></div>';
        $livestockFlash = (string)($_SESSION['livestock_flash'] ?? '');
        unset($_SESSION['livestock_flash']);
        if ($livestockFlash === 'saved') echo '<div class="va-toast va-toast--success" role="status"><div class="va-toast--msg">' . h(vayuma_fd_tr('fd_herd_saved', $fdLang)) . '</div></div>';
        elseif ($livestockFlash === 'error') echo '<div class="va-toast va-toast--error" role="alert"><div class="va-toast--msg">' . h(vayuma_fd_tr('fd_herd_error', $fdLang)) . '</div></div>';
        $objectivesHtml = vayuma_objectives_render($conn, $userId, $farms);
        ?>
        <div class="vy-bento-grid fd-workspace" id="dash-farms">
          <?php
          /* ROW 1: Today First — 7-day strip, today preview and the timeline on
             the left, the strict-live farm weather card on the right. */
          /* $fdTodayIso comes from the EAT-anchored base above (single source). */
          $fdPlantingCovered = $fdSetupShown && in_array('planting', vayuma_fd_setup_skip_keys($fdSetup), true);
          $mergedCalRows = array_merge($priorities['overdue'], $priorities['due_today'], $priorities['upcoming']);
          /* Merged Today & Next 7 Days timeline from real calendar rows; the bare
             body embeds in the hub schedule card (its heading lives in the hub).
             The body carries the timeline only: the checklist and the Farm
             To-Dos moved to the Row 2 Action Center below. */
          $fdCategoryLabel = function_exists('vayuma_activity_category_label') ? 'vayuma_activity_category_label' : null;
          $fdTl = vayuma_fd_timeline([
              'activities' => $mergedCalRows ?: $cal,
              'today' => $fdTodayIso,
              'exclude_ids' => $dailyPlanExcludeIds,
              'missing_planting' => $fdSetup['missing_planting'] ?? vayuma_fd_crops_missing_planting($crops),
              'planting_prompt' => !$fdPlantingCovered,
              'farm_id' => $farmId,
          ], $fdLang);
          /* Schedule body is rendered below, merged with the To-Dos and
             checklist into the single Today's Action Hub. */

          /* Farm To-Dos render in the Row 2 Action Center beside the checklist.
             The rest-day line only renders when plan + scheduled rows are free. */
          $intelTodosHtml = '';
          try {
              $intelTodosHtml = vayuma_intel_render_todos($intelTodos, [
                  'csrf' => (string)$_SESSION['vayuma_csrf_token'], 'farm_id' => $farmId,
                  'lang' => $current_language ?? null, 'experience' => $intelExperience,
                  'persisted' => $intelPersisted, 'explore' => $intelExplore,
                  'plan_open' => $intelPlanOpen + (int)($fdTl['count'] ?? 0),
                  // Always show the card for a registered farm: an empty
                  // list renders its honest empty state (add a crop / rest
                  // day) instead of a silently missing section.
                  'force' => true,
                  'has_enterprises' => !empty($crops),
              ]);
          } catch (Throwable $e) {
              error_log('VAYUMA intelligence todos skipped: ' . get_class($e));
              $intelTodosHtml = '';
          }

          /* TODAY'S ACTION HUB (merged): the schedule timeline, Farm To-Dos
             and Today's checklist share ONE status line inside one card, so
             the page never says "nothing due" beside "1 open". Checklist
             activities are excluded from the timeline above, and To-Dos are
             deduped against plan items during ensure — no double counting. */
          $fdChecklistOpen = 0;
          $fdChecklistDone = 0;
          foreach ((array)($dpState['items'] ?? []) as $fdDpItem) {
              if ((string)($fdDpItem['msg_key'] ?? '') === 'dp_crop_nodate') continue;
              if (!empty($fdDpItem['done'])) $fdChecklistDone++; else $fdChecklistOpen++;
          }
          $fdSchedOverdue = 0;
          $fdSchedToday = 0;
          foreach (array_merge($priorities['overdue'] ?? [], $priorities['due_today'] ?? []) as $fdSchedRow) {
              if (in_array((int)($fdSchedRow['id'] ?? 0), $dailyPlanExcludeIds, true)) continue;
              if ((string)($fdSchedRow['effective_status'] ?? '') === 'overdue') $fdSchedOverdue++; else $fdSchedToday++;
          }
          $fdActionOpen = $fdSchedOverdue + $fdSchedToday + $intelOpenCount + $fdChecklistOpen;
          $fdActionSummaryHtml = vayuma_fh_render_action_summary([
              'open' => $fdActionOpen, 'overdue' => $fdSchedOverdue, 'done' => $fdChecklistDone,
          ], $fdLang);
          $fdActionStackHtml = '<div class="fd-actionhub__stack"><span id="fd-checklist" class="vy-anchor" aria-hidden="true"></span>'
              . $intelTodosHtml . $dailyPlanHtml
              . '<div class="vy-card-actions"><a class="va-btn va-btn--outline va-btn--sm" href="calendar.php#fc-add-h">+ ' . $h(vayuma_fd_tr('fd_actions_add', $fdLang)) . '</a></div></div>';
          $scheduleTasksHtml = $fdActionSummaryHtml . vayuma_fd_render_timeline($fdTl, $fdActionStackHtml, $fdLang, $fdCategoryLabel, ['bare' => true, 'farm_id' => $farmId]);


          /* Manual lifecycle stages (migration may not have run yet). */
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
          /* Stage map (built once): the Row 1 verdict and the Row 4
             enterprise cards share it. */
          $cropStageMap = [];
          foreach ($crops as $fdCropIdx => $c) {
              $cid = (int)($c['id'] ?? 0);
              if ($cid > 0) $cropStageMap[$cid] = vayuma_crop_display_status($c);
              /* Zero-dates ('0000-00-00') and NULL never reach the enterprise cards. */
              if (vayuma_fd_valid_date($c['planting_date'] ?? null) === null) $crops[$fdCropIdx]['planting_date'] = null;
          }
          /* Field verdict: spray pill + main-crop stage for the Row 1 card. */
          $fdVerdictHtml = '';
          try {
              $fdMainCrop = null;
              foreach ($crops as $fdC) { if (!empty($fdC['is_primary'])) { $fdMainCrop = $fdC; break; } }
              if ($fdMainCrop === null && $crops) $fdMainCrop = $crops[0];
              $fdStageLabel = '';
              $fdStageDay = null;
              if ($fdMainCrop !== null && function_exists('vayuma_agro_crop_stage')) {
                  $fdStage = vayuma_agro_crop_stage($fdMainCrop, $fdTodayIso);
                  if (function_exists('vayuma_agro_stage_label')) $fdStageLabel = vayuma_agro_stage_label($fdStage['key'] ?? null);
                  if (isset($fdStage['day'])) $fdStageDay = (int)$fdStage['day'];
              }
              $fdVerdictHtml = vayuma_fd_render_field_verdict(
                  is_array($liveWxPayload['wx'] ?? null) ? $liveWxPayload['wx'] : null,
                  $fdMainCrop, $fdStageLabel !== '' ? $fdStageLabel : null, $fdStageDay, $fdLang
              );
          } catch (Throwable $e) {
              error_log('VAYUMA field verdict skipped: ' . get_class($e));
              $fdVerdictHtml = '';
          }
          /* ZONE 3 (4-zone spec): ONE Today's Focus card — Mon-Sun strip with
             today highlighted, the first open task, and the Ask AI pill.
             Data comes from the same timeline/plan/todo rows the full
             schedule below renders; nothing here invents tasks. */
          $fdZoneWeek = [];
          try {
              $fdZoneMonday = $fdEatToday->modify('monday this week');
              for ($fdZoneI = 0; $fdZoneI < 7; $fdZoneI++) {
                  $fdZoneDayObj = $fdZoneMonday->modify('+' . $fdZoneI . ' days');
                  $fdZoneWeek[] = [
                      'label' => $fdWeekdayNames[(int)$fdZoneDayObj->format('N') - 1] ?? $fdZoneDayObj->format('D'),
                      'num' => (int)$fdZoneDayObj->format('j'),
                      'is_today' => $fdZoneDayObj->format('Y-m-d') === $fdTodayIso,
                  ];
              }
          } catch (Throwable $e) { $fdZoneWeek = []; }
          $fdZoneTask = null;
          $fdZoneTaskLink = null;
          foreach ((array)($fdTl['overdue'] ?? []) as $fdZoneRow) { $fdZoneTask = $fdZoneRow; break; }
          if ($fdZoneTask === null) {
              foreach ((array)($fdTl['days'] ?? []) as $fdZoneDayRows) {
                  $fdZoneDate = (string)($fdZoneDayRows['date'] ?? '');
                  if ($fdZoneDate !== '' && $fdZoneDate <= $fdTodayIso && !empty($fdZoneDayRows['rows'])) {
                      $fdZoneTask = $fdZoneDayRows['rows'][0]; break;
                  }
              }
          }
          if ($fdZoneTask === null && !empty($dpState['items'])) {
              foreach ((array)$dpState['items'] as $fdZoneItem) {
                  if ((string)($fdZoneItem['msg_key'] ?? '') === 'dp_crop_nodate') continue;
                  if (!empty($fdZoneItem['done'])) continue;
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
              if ($fdZoneTaskTitle === '') $fdZoneTask = null;
              else {
                  $fdZoneCropName = '';
                  if (!empty($fdMainCrop['crop_name'] ?? '')) $fdZoneCropName = (string)$fdMainCrop['crop_name'];
                  elseif (!empty($crops[0]['crop_name'] ?? '')) $fdZoneCropName = (string)$crops[0]['crop_name'];
                  if ($fdZoneCropName !== '' && strpos($fdZoneTaskTitle, $fdZoneCropName) !== 0) {
                      $fdZoneTaskTitle = $fdZoneCropName . ': ' . $fdZoneTaskTitle;
                  }
                  if ($fdZoneTaskLink === null) {
                      $fdZoneTaskDate = substr((string)($fdZoneTask['scheduled_date'] ?? $fdTodayIso), 0, 10);
                      $fdZoneTaskLink = 'calendar.php?view=day&date=' . $fdZoneTaskDate;
                  }
              }
          }

          $todayHubHtml = '';
          try {
              require_once __DIR__ . '/lib/today_hub.php';
              $todayHubHtml = vayuma_td_render_hub(
                  vayuma_td_hub_state($conn, $userId, $current_language ?? null, ['csrf' => (string)$_SESSION['vayuma_csrf_token']]),
                  [
                      'schedule_html' => $scheduleTasksHtml,
                      'schedule_title' => vayuma_fd_tr('fd_actions_title', $fdLang),
                      // Merged Action Hub count: the day preview only calls
                      // today a "Rest day" when nothing anywhere is open.
                      'today_open' => $fdActionOpen,
                      // Strict live card replaces the multi-place widget body.
                      'live' => $liveWxPayload,
                      'wx_verdict' => $fdVerdictHtml,
                  ]
              );
          } catch (Throwable $e) {
              error_log('VAYUMA today hub unavailable: ' . get_class($e));
              $todayHubHtml = '';
          }
          ?>
          <section class="vy-bento-card fd-zone-focus" aria-labelledby="fd-zone-focus-title">
            <header class="vy-card-header">
              <div><h2 class="vy-card-title" id="fd-zone-focus-title"><?= $h(vayuma_fd_tr('fd_zone_today_focus', $fdLang)) ?></h2></div>
            </header>
            <?php if ($fdZoneWeek !== []): ?>
            <ol class="fd-zone-week" aria-label="<?= $h($fdEatDateLabel) ?> · EAT">
              <?php foreach ($fdZoneWeek as $fdZoneW): ?>
              <li class="fd-zone-week__day<?= $fdZoneW['is_today'] ? ' is-today' : '' ?>"<?= $fdZoneW['is_today'] ? ' aria-current="date"' : '' ?>><span class="fd-zone-week__name"><?= $h($fdZoneW['label']) ?></span><span class="fd-zone-week__num tnum"><?= (int)$fdZoneW['num'] ?></span></li>
              <?php endforeach; ?>
            </ol>
            <?php endif; ?>
            <?php if ($fdZoneTask !== null): ?>
            <div class="fd-zone-task">
              <button type="button"
                      class="fd-zone-task__check"
                      data-fd-focus-check
                      data-focus-title="<?= $h($fdZoneTaskTitle) ?>"
                      data-focus-date="<?= $h($fdEatToday->format('Y-m-d')) ?>"
                      aria-label="<?= $h(vayuma_fd_tr('fd_zone_mark_done', $fdLang)) ?>"
                      aria-pressed="false"></button>
              <a class="fd-zone-task__title" href="<?= $h($fdZoneTaskLink) ?>"><?= $h($fdZoneTaskTitle) ?></a>
              <button type="button" class="fd-zone-task__ai" data-ai-open data-ai-prompt="<?= $h($fdZoneTaskTitle) ?>"><?= $h(vayuma_fd_tr('fd_zone_ask_ai', $fdLang)) ?></button>
            </div>
            <?php endif; ?>
          </section>

          <details class="fd-zone-more">
            <summary class="fd-zone-more__title"><?= $h(vayuma_fd_tr('fd_zone_more_schedule', $fdLang)) ?></summary>
          <?php if ($todayHubHtml !== ''): ?>
          <div id="dash-calendar">
            <span id="fd-schedule" class="vy-anchor" aria-hidden="true"></span>
            <section id="dash-action-hub" aria-label="<?= $h(vayuma_fd_tr('fd_actions_title', $fdLang)) ?>">
            <?= $todayHubHtml ?>
            </section>
            <script src="assets/js/today-hub.js?v=5" defer></script>
          </div>
          <?php endif; ?>
          <?php if ($todayHubHtml === '' && ($intelTodosHtml !== '' || $dailyPlanHtml !== '')): ?>
          <section id="dash-action-hub" class="vy-bento-card" aria-label="<?= $h(vayuma_fd_tr('fd_actions_title', $fdLang)) ?>">
            <h2 class="vy-card-title"><?= $h(vayuma_fd_tr('fd_actions_title', $fdLang)) ?></h2>
            <?= $scheduleTasksHtml ?>
          </section>
          <?php endif; ?>
          <?php /* ROW 2 merged into the Today's Action Hub (Row 1) above. */ ?>
          <?php if ($dailyPlanHtml !== ''): ?>
          <script src="assets/js/daily-plan.js?v=4" defer></script>
          <?php endif; ?>
          <?php if ($intelTodosHtml !== '' || $intelStripHtml !== ''): ?>
          <script src="assets/js/farm-intelligence.js?v=1" defer></script>
          <?php endif; ?>
          </details>

          <?php /* The four daily quick actions live in the dock centre +
             Log sheet now (4-zone spec); the drawer forms below stay as
             their targets. The old Quick Field Actions bar is gone from
             Overview so the actions never repeat down the page. */ ?>
          <?php
          /* Quick-log drawers (Layer 4): server-rendered forms posting back here. */
          try {
              require_once __DIR__ . '/includes/quick_drawers.php';
              $fdProduceCats = [];
              try {
                  $fdPcStmt = $conn->prepare('SELECT id, name FROM produce_categories WHERE is_active = 1 ORDER BY sort_order ASC, name ASC LIMIT 60');
                  if ($fdPcStmt) {
                      $fdPcStmt->execute();
                      $fdPcRes = $fdPcStmt->get_result();
                      while ($fdPcRow = $fdPcRes->fetch_assoc()) $fdProduceCats[] = $fdPcRow;
                      $fdPcStmt->close();
                  }
              } catch (Throwable $e) {
                  error_log('VAYUMA drawer categories skipped: ' . get_class($e));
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

          <?php
          /* ZONE 4: farm-wide lifecycle cards. Every registered crop gets its
             own crop-profile-aware stage, harvest timing and update action. */
          $fdZoneProgressRows = [];
          $fdZoneCsrf = isset($_SESSION['vayuma_csrf_token']) && is_string($_SESSION['vayuma_csrf_token']) ? $_SESSION['vayuma_csrf_token'] : '';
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
                  'ledger_href' => $fdZoneCropLedgerHref,
                  'main' => !empty($fdZoneCropRow['is_primary']),
              ];
          }
          ?>
          <?php if ($farmId > 0): ?>
          <section class="vy-bento-card fd-zone-crop" id="dash-enterprises" aria-labelledby="fd-zone-crop-title">
            <header class="vy-card-header">
              <div>
                <h2 class="vy-card-title" id="fd-zone-crop-title"><?= $h(vayuma_fd_tr('fd_zone_crop_progress', $fdLang)) ?></h2>
                <p class="vy-card-sub"><?= $h(vayuma_fd_tr('fd_zone_progress_count', $fdLang, count($fdZoneProgressRows))) ?></p>
              </div>
              <div class="vy-card-actions">
                <a class="va-btn va-btn--outline va-btn--sm" href="crops_enterprises.php?farm_id=<?= (int)$farmId ?>"><?= $h(vayuma_fd_tr('fd_bento_manage', $fdLang)) ?> →</a>
                <a class="va-btn va-btn--primary va-btn--sm" href="crops_enterprises.php?farm_id=<?= (int)$farmId ?>&amp;add=1"><?= $h(vayuma_fd_tr('fd_zone_progress_add_crop', $fdLang)) ?></a>
              </div>
            </header>
            <?php if ($fdZoneProgressRows): ?>
            <div class="fd-farm-progress__grid">
              <?php foreach ($fdZoneProgressRows as $fdZoneProgress): ?>
              <article class="fd-farm-progress__item">
                <header class="fd-farm-progress__head">
                  <a class="fd-farm-progress__icon" href="<?= $h($fdZoneProgress['href']) ?>" aria-label="<?= $h(vayuma_fd_tr('fd_zone_progress_manage_crop', $fdLang, $fdZoneProgress['name'])) ?>">
                    <svg class="va-icon" width="24" height="24" aria-hidden="true" focusable="false"><use href="frontend/images/icons.svg?v=20261202#va-icon-<?= $h($fdZoneProgress['icon']) ?>"/></svg>
                  </a>
                  <div class="fd-farm-progress__identity">
                    <h3><a href="<?= $h($fdZoneProgress['href']) ?>"><?= $h($fdZoneProgress['name']) ?></a></h3>
                    <p><?= $h(vayuma_fd_tr($fdZoneProgress['type'], $fdLang)) ?><?= $fdZoneProgress['main'] ? ' · ' . $h(vayuma_fd_tr('fd_zone_progress_primary', $fdLang)) : '' ?></p>
                  </div>
                  <?php if ($fdZoneProgress['lifecycle'] !== null): ?>
                  <span class="fd-farm-progress__pct tnum"><?= (int)($fdZoneProgress['lifecycle']['pct'] ?? 0) ?>%</span>
                  <?php endif; ?>
                </header>
                <?php if ($fdZoneProgress['lifecycle'] !== null && function_exists('vayuma_fh_render_lifecycle')): ?>
                  <?= vayuma_fh_render_lifecycle($fdZoneProgress['lifecycle'], (int)$fdZoneProgress['id'], (int)$farmId, $fdZoneCsrf, $fdLang) ?>
                <?php elseif ($fdZoneProgress['livestock'] && function_exists('vayuma_fh_render_herd_line')): ?>
                  <?= vayuma_fh_render_herd_line(['id' => $fdZoneProgress['id'], 'crop_name' => $fdZoneProgress['name']], (int)$farmId, $fdLang) ?>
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
          <?php endif; ?>

          <details class="fd-zone-more">
            <summary class="fd-zone-more__title"><?= $h(vayuma_fd_tr('fd_zone_more_enterprises', $fdLang)) ?></summary>
          <?php
          /* ROW 4: Active Crops & Enterprises | Season Objectives + Farm Snapshot.
             Per-crop season data (agro stage + harvested totals) for the
             enterprise progress blocks. */
          $fdSeasonMap = [];
          try {
              require_once __DIR__ . '/lib/farm_season.php';
              $fdHarvestTotals = $farmId > 0 ? vayuma_harvest_totals($conn, $userId, $farmId) : [];
          } catch (Throwable $e) {
              $fdHarvestTotals = [];
          }
          foreach ($crops as $fdSCrop) {
              $fdSCid = (int)($fdSCrop['id'] ?? 0);
              if ($fdSCid < 1) continue;
              $fdSStage = function_exists('vayuma_agro_crop_stage') ? vayuma_agro_crop_stage($fdSCrop, $fdTodayIso) : [];
              $fdSeasonMap[$fdSCid] = [
                  'key' => $fdSStage['key'] ?? null,
                  'day' => $fdSStage['day'] ?? null,
                  'label' => function_exists('vayuma_agro_stage_label') ? vayuma_agro_stage_label($fdSStage['key'] ?? null) : '',
                  'harvested' => $fdHarvestTotals[$fdSCid] ?? [],
              ];
          }
          ?>
          <div class="vy-bento-row vy-bento-row--65-35">
            <div class="fd-col-main">
            <?php
            $fdFocusState = vayuma_fh_classify(is_array($selectedFarm) ? $selectedFarm : [], $crops);
            $fdFocusState['farm_id'] = $farmId;
            $fdFocusHtml = vayuma_fh_render_focus($fdFocusState, $fdLang);
            /* Real livestock output (milk/eggs/feed) from daily logs when the
               migration has run; all-null metrics render no figures. */
            $fdLivestockMetrics = [];
            try {
                if (function_exists('vayuma_fh_livestock_metrics')) {
                    $fdLivestockMetrics = vayuma_fh_livestock_metrics($conn, $userId, $farmId);
                }
            } catch (Throwable $e) {
                $fdLivestockMetrics = [];
            }
            ?>
            <?= vayuma_fd_render_enterprises_bento($farmId, $crops, $cropStageMap, $fdLang, $fdSeasonMap, $fdFocusHtml, $fdTodayIso, is_array($fdLivestockMetrics) ? $fdLivestockMetrics : []) ?>
            </div>
            <div class="fd-col-side fd-stack">
              <section class="vy-bento-card vy-objectives-card" id="dash-objectives" aria-label="Season objectives">
                <?= $objectivesHtml ?>
              </section>
            </div>
          </div>

          <?php
          /* ROW 4 (addendum priority stack): Marketplace & Cashflow Snapshot.
             All-time farm expenses, recorded sales (+net), active listings, the
             county price ticker and buyer matches — what pays the farmer. */
          $fdPulseListings = $totalListings === null ? null : (int)($marketSummary['listings'] ?? 0);
          ?>
          </details>

          <details class="fd-zone-more">
            <summary class="fd-zone-more__title"><?= $h(vayuma_fd_tr('fd_zone_more_market', $fdLang)) ?></summary>
          <div class="vy-bento-row">
            <?php
            $fdMarketExtraHtml = '';
            try {
                $fdCountyName = is_array($fdSelLoc ?? null) ? (string)($fdSelLoc['county_name'] ?? '') : '';
                $fdMarketExtraHtml = vayuma_fh_render_price_ticker(vayuma_fh_price_rows($conn), $fdLang)
                    . vayuma_fh_render_buyer_matches(vayuma_fh_buyer_matches($conn, $crops, $fdCountyName !== '' ? $fdCountyName : null), $fdLang);
            } catch (Throwable $fdMarketError) {
                error_log('VAYUMA market extras skipped: ' . get_class($fdMarketError));
                $fdMarketExtraHtml = '';
            }
            ?>
            <?= vayuma_fd_render_pulse(is_array($cashSummary) ? $cashSummary : null, $fdPulseListings, $fdLang, $fdMarketExtraHtml) ?>
          </div>

          </details>

          <details class="fd-zone-more">
            <summary class="fd-zone-more__title"><?= $h(vayuma_fd_tr('fd_zone_more_farm', $fdLang)) ?></summary>
          <?php /* ROW 5 (addendum priority stack): Verified Farm Location | Recent Farm Log. */ ?>
          <div class="vy-bento-row vy-bento-row--50-50">
            <div class="fd-col-side">
              <?php if ($selectedFarm):
                try {
                    $fdPlaceLabel = vayuma_fh_place_label(is_array($selLoc ?? null) ? $selLoc : null);
                    echo vayuma_fd_render_farm($selectedFarm, [
                        'farms_count' => count($farms),
                        'badge_html' => $trustBadgeHtml,
                        'place_label' => $fdPlaceLabel !== '' ? $fdPlaceLabel : null,
                        'location_html' => vayuma_fh_render_location_drawer($farmId, is_array($fdSelLoc ?? null) ? $fdSelLoc : (is_array($selLoc ?? null) ? $selLoc : null), $fdLang),
                    ], $fdLang);
                } catch (Throwable $e) {
                    error_log('VAYUMA farm profile card skipped: ' . get_class($e));
                }
              endif; ?>
            </div>
            <section class="vy-bento-card vy-activity-card" id="dash-activity" aria-labelledby="fd-act-title">
              <header class="vy-card-header">
                <h2 class="vy-card-title" id="fd-act-title"><?= $h(vayuma_fd_tr('fd_log_title', $fdLang)) ?></h2>
                <a class="vy-text-cta" href="notifications.php"><?= $h(vayuma_fd_tr('fd_log_alerts', $fdLang)) ?> →</a>
              </header>
              <?php if ($activities): ?>
              <ul class="vy-clean-feed">
                <?php foreach (array_slice($activities, 0, 5) as $a):
                  $actLabel = vayuma_activity_label((string)$a['activity_type']);
                  $actDetail = vayuma_activity_detail((string)$a['activity_type'], $a['description'] ?? null);
                ?>
                <li>
                  <span class="vy-dot vy-dot--emerald" aria-hidden="true"></span>
                  <div class="vy-clean-feed__body">
                    <strong><?= $h($actLabel) ?></strong>
                    <?php if ($actDetail !== ''): ?><span><?= $h($actDetail) ?></span><?php endif; ?>
                  </div>
                  <time class="tnum"><?= $h(vayuma_fd_date_display($a['created_at'] ?? null, $fdLang)) ?></time>
                </li>
                <?php endforeach; ?>
              </ul>
              <?php elseif ($recentNotifications): ?>
              <ul class="vy-clean-feed">
                <?php foreach ($recentNotifications as $rn):
                  /* Same deep-link destination as notifications.php (plan, order, farm,
                     activity, subscription) instead of routing every item to the centre. */
                  $rnPresented = function_exists('vayuma_nc_present') ? vayuma_nc_present($rn) : null;
                  $rnUrl = is_array($rnPresented) ? (string)($rnPresented['url'] ?? '') : '';
                  $rnAction = is_array($rnPresented) ? (string)($rnPresented['action_label'] ?? '') : '';
                ?>
                <li>
                  <span class="vy-dot <?= empty($rn['read_at']) ? 'vy-dot--amber' : 'vy-dot--slate' ?>" aria-hidden="true"></span>
                  <div class="vy-clean-feed__body">
                    <strong><?= $h(mb_substr((string)$rn['title'], 0, 70)) ?></strong>
                    <span><?= $h(mb_substr((string)$rn['body'], 0, 95)) ?></span>
                    <?php if ($rnUrl !== '' && $rnAction !== ''): ?><a class="vy-clean-feed__action" href="<?= $h($rnUrl) ?>"><?= $h($rnAction) ?> →</a><?php endif; ?>
                  </div>
                </li>
                <?php endforeach; ?>
              </ul>
              <?php else: ?>
              <p class="vy-card-copy"><?= $h(vayuma_fd_tr('fd_log_empty', $fdLang)) ?></p>
              <?php endif; ?>
            </section>
          </div>

          </details>

          <details class="fd-zone-more">
            <summary class="fd-zone-more__title"><?= $h(vayuma_fd_tr('fd_zone_more_community', $fdLang)) ?></summary>
          <?php /* ROW 6 (addendum priority stack): Vayuma Value-Chain Community Pulse. */ ?>
            <?php
            try {
                $fdCommCircles = $fdCommPosts = $fdCommBuys = [];
                if ($selectedFarm) {
                    $fdCommCircles = vayuma_fh_ensure_circles($conn, $userId, $selectedFarm, $crops, is_array($fdSelLoc ?? null) ? $fdSelLoc : (is_array($selLoc ?? null) ? $selLoc : null));
                    $fdCommIds = array_map(static fn($fdC) => (int)($fdC['id'] ?? 0), $fdCommCircles);
                    $fdCommPosts = vayuma_fh_circle_posts($conn, $fdCommIds, 5);
                    $fdCommBuys = vayuma_fh_group_buys($conn, $fdCommIds, 3);
                }
                echo vayuma_fh_render_community_preview($fdCommCircles, $fdCommPosts, $fdCommBuys, $fdLang);
            } catch (Throwable $fdCommError) {
                error_log('VAYUMA community preview skipped: ' . get_class($fdCommError));
            }
            ?>
          </details>
        </div>
      <?php endif; ?>

      <footer class="vy-dash-footer" role="contentinfo">
        <p class="vy-dash-footer__copy">&copy; 2026 VAYUMA TRIX &middot; Agritech Innovations Kenya</p>
        <nav class="vy-dash-footer__links" aria-label="Workspace footer">
          <a href="help_support.php">Help &amp; Support</a>
          <a href="ai_preferences.php">Privacy &amp; Data</a>
          <a href="subscription.php">Subscription</a>
        </nav>
      </footer>
    </div>
  </div>
</main>

<div class="va-netstatus" id="vaNetStatus" role="status" aria-live="polite"></div>
<script src="frontend/js/farm-workspace.js?v=1" defer></script>
<script src="assets/js/vayuma-offline-queue.js?v=1" defer></script>
<script src="assets/js/fd-setup-strip.js?v=1" defer></script>
<script src="assets/js/field-actions.js?v=2" defer></script>
<script src="assets/js/farmer-focus.js?v=1" defer></script>
<?php $hideRecsFab = true; require __DIR__ . '/includes/recommendations_drawer.php'; ?>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
