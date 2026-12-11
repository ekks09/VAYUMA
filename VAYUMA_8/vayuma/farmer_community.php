<?php
/**
 * VAYUMA — Farmer Community: county & enterprise circles.
 *
 * Farmers are auto-grouped by county and enterprise (lib/farmer_hub_intelligence.php
 * vayuma_fh_ensure_circles) into circles for localized pest/fall-armyworm
 * alerts, rainfall observations, agronomy Q&A, pinned extension advisories
 * and pooled input/machinery group orders. Extension officers can pin
 * seasonal advisories into any circle. All writes are CSRF-checked and
 * membership-checked server-side; missing migration tables degrade to an
 * honest notice, never a fatal page.
 */
session_start();
require_once __DIR__ . '/includes/escape.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/farm_workspace.php';
require_once __DIR__ . '/lib/farmer_dashboard.php';
require_once __DIR__ . '/includes/svg_glyphs.php';
require_once __DIR__ . '/lib/farmer_hub_intelligence.php';
require_once __DIR__ . '/includes/roles.php';
require_once __DIR__ . '/lib/value_chain_community.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: login.php');
    exit;
}
$role = strtolower((string)($_SESSION['role'] ?? ''));
/* Value-chain community: every signed-in account role (all 19) may read;
   posting, commenting, following and inquiries require a completed
   account setup (enforced server-side below). */
$userId = (int)$_SESSION['user_id'];
$canPin = in_array($role, ['extension_officer', 'government_officer', 'admin'], true);
$canNationwide = $canPin || in_array($role, ['veterinary_officer', 'cooperative', 'ngo_partner', 'strategic_partner'], true);
$vcSetupComplete = vayuma_vc_setup_complete($conn, $userId);
$vcCoreSchemaReady = null;
try {
    $vcCoreSchemaReady = true;
    foreach (['farmer_circles', 'farmer_circle_members', 'farmer_circle_posts'] as $vcTable) {
        $vcTableStmt = $conn->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1');
        if (!$vcTableStmt) throw new RuntimeException('community schema check unavailable');
        $vcTableStmt->bind_param('s', $vcTable);
        $vcTableStmt->execute();
        $vcTableFound = $vcTableStmt->get_result()->fetch_assoc() !== null;
        $vcTableStmt->close();
        if (!$vcTableFound) { $vcCoreSchemaReady = false; break; }
    }
} catch (Throwable $e) {
    $vcCoreSchemaReady = null;
    error_log('VAYUMA community schema check unavailable: ' . get_class($e));
}
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

$commFlash = static function (string $kind) use ($userId): void {
    $_SESSION['comm_flash'] = $kind;
};
$threadPostId = 0;

$isMember = static function (int $circleId) use ($conn, $userId): bool {
    if ($circleId < 1) return false;
    try {
        $stmt = $conn->prepare('SELECT 1 FROM farmer_circle_members WHERE circle_id = ? AND user_id = ? LIMIT 1');
        if (!$stmt) return false;
        $stmt->bind_param('ii', $circleId, $userId);
        $stmt->execute();
        $found = $stmt->get_result()->fetch_assoc() !== null;
        $stmt->close();
        return $found;
    } catch (Throwable $e) {
        return false;
    }
};

/* ------------------------------------------------------------- POST writes */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = (string)($_POST['comm_action'] ?? '');
    $circleId = (int)($_POST['circle_id'] ?? 0);
    if (!vayuma_csrf_valid()) {
        $commFlash('error');
        header('Location: farmer_community.php' . ($circleId > 0 ? '?circle=' . $circleId : ''));
        exit;
    }
    try {
        if ($action === 'join' && $circleId > 0) {
            $farmIdJoin = 0;
            try {
                $farmStmt = $conn->prepare('SELECT id FROM farms WHERE user_id = ? AND status = "active" ORDER BY id ASC LIMIT 1');
                if ($farmStmt) {
                    $farmStmt->bind_param('i', $userId);
                    $farmStmt->execute();
                    $farmIdJoin = (int)($farmStmt->get_result()->fetch_assoc()['id'] ?? 0);
                    $farmStmt->close();
                }
            } catch (Throwable $e) {
                $farmIdJoin = 0;
            }
            $stmt = $conn->prepare('INSERT IGNORE INTO farmer_circle_members (circle_id, user_id, farm_id) VALUES (?,?,?)');
            if (!$stmt) throw new RuntimeException('join unavailable');
            $stmt->bind_param('iii', $circleId, $userId, $farmIdJoin);
            $stmt->execute();
            $stmt->close();
            $commFlash('joined');
        } elseif ($action === 'leave' && $circleId > 0) {
            $stmt = $conn->prepare('DELETE FROM farmer_circle_members WHERE circle_id = ? AND user_id = ?');
            if (!$stmt) throw new RuntimeException('leave unavailable');
            $stmt->bind_param('ii', $circleId, $userId);
            $stmt->execute();
            $stmt->close();
            $commFlash('left');
            $circleId = 0;
        } elseif ($action === 'create_circle') {
            if (!$vcSetupComplete) { $commFlash('setup'); }
            else {
                $cName = mb_substr(trim((string)($_POST['circle_name'] ?? '')), 0, 160);
                $cScope = trim((string)($_POST['circle_scope'] ?? 'county'));
                if (!in_array($cScope, ['county', 'nationwide'], true)) $cScope = 'county';
                $cCounty = $cScope === 'nationwide' ? 'Nationwide' : mb_substr(trim((string)($_POST['circle_county'] ?? '')), 0, 120);
                $cMode = trim((string)($_POST['circle_mode'] ?? 'open'));
                if (!in_array($cMode, ['open', 'role', 'approval'], true)) $cMode = 'open';
                $cDesc = mb_substr(trim((string)($_POST['circle_description'] ?? '')), 0, 500);
                $focusMap = [
                    'general' => 'General farming', 'maize' => 'Maize', 'dairy' => 'Dairy',
                    'livestock' => 'Livestock', 'vegetables' => 'Vegetables', 'fruits' => 'Fruits',
                    'poultry' => 'Poultry', 'groupbuy' => 'Group buying',
                ];
                $cFocusKey = trim((string)($_POST['circle_focus'] ?? 'general'));
                if (!isset($focusMap[$cFocusKey])) $cFocusKey = 'general';
                if ($cName === '' || $cCounty === '') throw new RuntimeException('circle name and county required');
                $createdCircle = vayuma_vc_create_circle($conn, $userId, $cName, $cCounty, $cFocusKey, $focusMap[$cFocusKey], $cDesc, $cMode);
                if (!is_array($createdCircle) || (int)$createdCircle['id'] < 1) throw new RuntimeException('circle create unavailable');
                $circleId = (int)$createdCircle['id'];
                $commFlash(!empty($createdCircle['created']) ? 'circle_created' : 'circle_exists');
            }
        } elseif ($action === 'post' && $circleId > 0 && ($canPin || $isMember($circleId) || $vcSetupComplete)) {
            if (!$vcSetupComplete) { $commFlash('setup'); }
            else {
            $kind = 'update';
            $category = 'field_reports';
            if (!empty($_POST['category']) && in_array((string)$_POST['category'], vayuma_vc_category_keys(), true)) {
                $category = (string)$_POST['category'];
            }
            $visibility = 'circle';
            if (($_POST['visibility'] ?? '') === 'nationwide') {
                $visibility = 'nationwide';
            }
            $body = mb_substr(trim((string)($_POST['body'] ?? '')), 0, 2000);
            $title = mb_substr($body !== '' ? $body : 'Photo update', 0, 160);
            $pinned = (!empty($_POST['is_pinned']) && $canPin) ? 1 : 0;
            $mediaIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['media_ids'] ?? [])), static fn($id) => $id > 0)));
            if (!$mediaIds || count($mediaIds) > 3) throw new RuntimeException('Add 1 to 3 photos before posting.');
            // Posting joins the circle implicitly (setup-complete members).
            $joinStmt = $conn->prepare('INSERT IGNORE INTO farmer_circle_members (circle_id, user_id) VALUES (?,?)');
            if ($joinStmt) { $joinStmt->bind_param('ii', $circleId, $userId); $joinStmt->execute(); $joinStmt->close(); }
            $tradeCommodity = mb_substr(trim((string)($_POST['trade_commodity'] ?? '')), 0, 120);
            $tradeQty = mb_substr(trim((string)($_POST['trade_quantity'] ?? '')), 0, 60);
            $tradePrice = isset($_POST['trade_price_kes']) && is_numeric($_POST['trade_price_kes']) ? (float)$_POST['trade_price_kes'] : null;
            $stmt = $conn->prepare('INSERT INTO farmer_circle_posts (circle_id, user_id, kind, category, visibility, title, body, is_pinned, trade_commodity, trade_quantity, trade_price_kes) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
            if (!$stmt) {
                // Pre-migration fallback: legacy columns only.
                $stmt = $conn->prepare('INSERT INTO farmer_circle_posts (circle_id, user_id, kind, title, body, is_pinned) VALUES (?,?,?,?,?,?)');
                if (!$stmt) throw new RuntimeException('post unavailable');
                $stmt->bind_param('iisssi', $circleId, $userId, $kind, $title, $body, $pinned);
            } else {
                $stmt->bind_param('iisssssisss', $circleId, $userId, $kind, $category, $visibility, $title, $body, $pinned, $tradeCommodity, $tradeQty, $tradePrice);
            }
            $stmt->execute();
            $newPostId = (int)$conn->insert_id;
            $stmt->close();
            if ($newPostId < 1 || vayuma_vc_attach_media($conn, $newPostId, $userId, $mediaIds) !== count($mediaIds)) {
                if ($newPostId > 0) { $deletePost = $conn->prepare('DELETE FROM farmer_circle_posts WHERE id=? AND user_id=?'); if ($deletePost) { $deletePost->bind_param('ii', $newPostId, $userId); $deletePost->execute(); $deletePost->close(); } }
                throw new RuntimeException('Photo upload expired. Please add the photos again.');
            }
            $commFlash('saved');
            }
        } elseif ($action === 'follow_toggle') {
            if (!$vcSetupComplete) { $commFlash('setup'); }
            else {
                $targetId = (int)($_POST['target_user_id'] ?? 0);
                $nowFollowing = vayuma_vc_toggle_follow($conn, $userId, $targetId);
                $commFlash($nowFollowing ? 'followed' : 'saved');
            }
        } elseif ($action === 'reaction') {
            if (!$vcSetupComplete) { $commFlash('setup'); }
            else {
                $postId = (int)($_POST['post_id'] ?? 0);
                $reactionType = trim((string)($_POST['reaction_type'] ?? ''));
                $activeRaw = (string)($_POST['active'] ?? '');
                $reactionScope = (string)($_POST['feed_scope'] ?? 'local');
                if (!in_array($reactionScope, ['local', 'all', 'following'], true)) $reactionScope = 'local';
                if (!in_array($activeRaw, ['0', '1'], true)
                    || vayuma_vc_set_reaction($conn, $userId, $postId, $reactionType, $activeRaw === '1', $reactionScope) === null) {
                    throw new RuntimeException('reaction unavailable');
                }
                $commFlash('saved');
            }
        } elseif ($action === 'presence') {
            if (!$vcSetupComplete) { $commFlash('setup'); }
            else {
                if (!vayuma_vc_presence_touch($conn, $userId, !empty($_POST['visible']))) {
                    throw new RuntimeException('presence unavailable');
                }
                $commFlash('saved');
            }
        } elseif ($action === 'vote') {
    $postId = (int)($_POST['post_id'] ?? 0);
    $voteValue = (int)($_POST['value'] ?? 0);
    if (!in_array($voteValue, [-1, 0, 1], true)) $voteValue = 0;
    try {
        $current = vayuma_vc_votes_for_posts($conn, [$postId], $userId)[$postId] ?? ['score' => 0, 'mine' => 0];
        $currentMine = (int)($current['mine'] ?? 0);
        if ($voteValue !== 0 && $currentMine === $voteValue) $voteValue = 0;
        vayuma_vc_set_vote($conn, $postId, $userId, $voteValue);
        // Karma: the POST AUTHOR earns (or loses) a point as votes change.
        try {
            $karmaDelta = $voteValue - $currentMine;
            if ($karmaDelta !== 0) {
                $kaStmt = $conn->prepare('SELECT user_id FROM farmer_circle_posts WHERE id = ? LIMIT 1');
                if ($kaStmt) {
                    $kaStmt->bind_param('i', $postId);
                    $kaStmt->execute();
                    $kaAuthor = (int)($kaStmt->get_result()->fetch_assoc()['user_id'] ?? 0);
                    $kaStmt->close();
                    if ($kaAuthor > 0 && $kaAuthor !== $userId) {
                        $kaStmt = $conn->prepare('INSERT INTO user_karma (user_id, karma_points) VALUES (?, ?) ON DUPLICATE KEY UPDATE karma_points = karma_points + VALUES(karma_points)');
                        if ($kaStmt) { $kaStmt->bind_param('ii', $kaAuthor, $karmaDelta); $kaStmt->execute(); $kaStmt->close(); }
                    }
                }
            }
        } catch (Throwable $e) { /* user_karma optional until the sync runs */ }
        $commFlash('success', 'Vote saved.');
    } catch (Throwable $e) {
        $commFlash('error', 'That vote could not be saved.');
    }
    $redirectUrl = 'farmer_community.php?feed=1&post=' . $postId . '#vc-post-' . $postId;
    header('Location: ' . $redirectUrl, true, 303);
    exit;
} elseif ($action === 'comment') {
            if (!$vcSetupComplete) { $commFlash('setup'); }
            else {
                $postId = (int)($_POST['post_id'] ?? 0);
                $threadPostId = $postId;
                $parentId = max(0, (int)($_POST['parent_id'] ?? 0));
                $commentBody = mb_substr(trim((string)($_POST['body'] ?? '')), 0, 2000);
                if (!vayuma_vc_add_comment($conn, $userId, $postId, $parentId, $commentBody)) throw new RuntimeException('comment unavailable');
                $commFlash('commented');
            }
        } elseif ($action === 'inquiry') {
            if (!$vcSetupComplete) { $commFlash('setup'); }
            else {
                $targetId = (int)($_POST['target_user_id'] ?? 0);
                $inquiryPostId = max(0, (int)($_POST['post_id'] ?? 0));
                $subject = (string)($_POST['subject'] ?? '');
                $message = (string)($_POST['message'] ?? '');
                if (!vayuma_vc_send_inquiry($conn, $userId, $targetId, $inquiryPostId, $subject, $message)) throw new RuntimeException('inquiry unavailable');
                $commFlash('inquiry');
            }
        } elseif ($action === 'flag') {
    // Extension officers / senior moderators: Flag Misinformation / Spam.
    $postId = (int)($_POST['post_id'] ?? 0);
    $flagReason = mb_substr(trim((string)($_POST['reason'] ?? 'spam')), 0, 120);
    if (!empty($canPin) && $postId > 0) {
        try {
            $stmt = $conn->prepare('UPDATE farmer_circle_posts SET flagged_at = UTC_TIMESTAMP(), flagged_by = ?, flag_reason = ? WHERE id = ?');
            if ($stmt) { $stmt->bind_param('isi', $userId, $flagReason, $postId); $stmt->execute(); $stmt->close(); }
            $commFlash('saved');
        } catch (Throwable $e) { $commFlash('error'); }
    } else { $commFlash('error'); }
        } elseif ($action === 'groupbuy' && $circleId > 0 && ($canPin || $isMember($circleId) || $vcSetupComplete)) {
            if (!$vcSetupComplete) { $commFlash('setup'); }
            else {
            $item = mb_substr(trim((string)($_POST['item_name'] ?? '')), 0, 160);
            $qty = isset($_POST['quantity']) && is_numeric($_POST['quantity']) ? (float)$_POST['quantity'] : null;
            $unit = mb_substr(trim((string)($_POST['unit'] ?? '')), 0, 40);
            $price = isset($_POST['target_price']) && is_numeric($_POST['target_price']) ? (float)$_POST['target_price'] : null;
            $closes = trim((string)($_POST['closes_at'] ?? ''));
            $closes = preg_match('/^\d{4}-\d{2}-\d{2}$/', $closes) ? $closes : null;
            if ($item === '') throw new RuntimeException('item required');
            $stmt = $conn->prepare('INSERT INTO farmer_circle_group_buys (circle_id, organizer_id, item_name, quantity, unit, target_price, closes_at) VALUES (?,?,?,?,?,?,?)');
            if (!$stmt) throw new RuntimeException('group buy unavailable');
            $stmt->bind_param('iisddss', $circleId, $userId, $item, $qty, $unit, $price, $closes);
            $stmt->execute();
            $stmt->close();
            $commFlash('saved');
            }
        } elseif ($action === 'close_groupbuy') {
            $buyId = (int)($_POST['groupbuy_id'] ?? 0);
            if ($buyId > 0) {
                if ($canPin) {
                    $stmt = $conn->prepare('UPDATE farmer_circle_group_buys SET status = "closed" WHERE id = ?');
                    $stmt->bind_param('i', $buyId);
                } else {
                    $stmt = $conn->prepare('UPDATE farmer_circle_group_buys SET status = "closed" WHERE id = ? AND organizer_id = ?');
                    $stmt->bind_param('ii', $buyId, $userId);
                }
                if (!$stmt) throw new RuntimeException('close unavailable');
                $stmt->execute();
                $stmt->close();
                $commFlash('saved');
            }
        } else {
            $commFlash('error');
        }
    } catch (Throwable $e) {
        error_log('VAYUMA community write failed: ' . get_class($e));
        $commFlash('error');
    }
    $redirectQuery = [];
    if ($circleId > 0) $redirectQuery['circle'] = $circleId;
    if ($threadPostId > 0) $redirectQuery['thread'] = $threadPostId;
    header('Location: farmer_community.php' . ($redirectQuery ? '?' . http_build_query($redirectQuery) : ''));
    exit;
}

/* ------------------------------------------------------------------- data */
$simpleShellOnly = true;
$showSidebarMenu = true;
$dashboardShell = true;
$showNav = false;
$mobileNav = true;
$fdShell = true;
$bootSkeleton = 'farmer';
$topbarLanguage = 'compact';
$hideNonStaffTopbarEntry = false;
$hideTopbarTrialPill = true;
$showTopbarProfilePill = true;
$pageTitle = 'Farmer Community';
$activePage = basename($_SERVER['PHP_SELF']);
$fdNavSw = ($current_language ?? 'en') === 'sw';
$vcForumSel = (string)($_GET['forum'] ?? 'home');
if (!in_array($vcForumSel, ['home', 'beans', 'maize', 'soil', 'logistics'], true)) $vcForumSel = 'home';
// Per-post sub-forum tag for the client-side tab filter.
$vcForumFor = static function (array $post): string {
    $hay = strtolower((string)($post['category'] ?? '') . ' ' . (string)($post['title'] ?? '') . ' ' . mb_substr((string)($post['body'] ?? ''), 0, 200));
    if (str_contains($hay, 'bean')) return 'beans';
    if (str_contains($hay, 'maize') || str_contains($hay, 'corn') || str_contains($hay, 'mahindi')) return 'maize';
    if (str_contains($hay, 'soil') || str_contains($hay, 'pest') || str_contains($hay, 'fertil') || str_contains($hay, 'udongo')) return 'soil';
    if (str_contains($hay, 'transport') || str_contains($hay, 'logistic') || str_contains($hay, 'deliver') || str_contains($hay, 'usafir')) return 'logistics';
    return 'home';
};
$navGroups = [
    $fdNavSw ? 'Muhtasari' : 'Overview' => [
        $fdNavSw ? 'Muhtasari' : 'Overview' => 'farmer_dashboard.php',
        $fdNavSw ? 'Mashamba Yangu' : 'My Farms' => 'my_farms.php',
    ],
    $fdNavSw ? 'Shamba' : 'Farm' => [
        $fdNavSw ? 'Mazao na Mifugo' : 'Crops & Livestock' => 'crops_enterprises.php',
        $fdNavSw ? 'Kazi na Dawa' : 'Tasks' => 'calendar.php',
        $fdNavSw ? 'Afya ya Mazao' : 'Crop Health' => 'crop_health.php',
    ],
    $fdNavSw ? 'Soko na Fedha' : 'Market & Finance' => [
        $fdNavSw ? 'Soko' : 'Marketplace' => 'market_connect.php',
        $fdNavSw ? 'Leja ya Fedha' : 'Ledger' => 'expenses.php',
        $fdNavSw ? 'Tangaza Mazao Sokoni' : 'List Produce' => 'add_produce.php',
    ],
    $fdNavSw ? 'Jamii na Ushauri' : 'Community & Advisory' => [
        $fdNavSw ? 'Taarifa za Karibu' : 'Community' => 'farmer_community.php',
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

$farms = vayuma_farmer_farms($conn, $userId) ?? [];
$ownedIds = array_map(static fn($f) => (int)$f['id'], $farms);
$farmId = (int)($_GET['farm_id'] ?? 0);
if ($farmId < 1 || !in_array($farmId, $ownedIds, true)) $farmId = $ownedIds[0] ?? 0;
$selectedFarm = null;
foreach ($farms as $f) if ((int)$f['id'] === $farmId) $selectedFarm = $f;
$crops = $farmId > 0 ? vayuma_farm_crops($conn, $farmId) : [];
$loc = null;
if ($farmId > 0) {
    try {
        $locStmt = $conn->prepare('SELECT farm_id, county_id, county_name, sub_county_name, ward_name, village, latitude, longitude, location_source FROM farm_locations WHERE farm_id = ? LIMIT 1');
        if ($locStmt) {
            $locStmt->bind_param('i', $farmId);
            $locStmt->execute();
            $loc = $locStmt->get_result()->fetch_assoc() ?: null;
            $locStmt->close();
        }
    } catch (Throwable $e) {
        $loc = null;
    }
}

$myCircles = [];
$countyCircles = [];
$allCircles = [];
try {
    if ($role === 'farmer' && $selectedFarm) {
        $myCircles = vayuma_fh_ensure_circles($conn, $userId, $selectedFarm, $crops, $loc);
    } elseif ($role === 'farmer') {
        $myCircles = vayuma_fh_my_circles($conn, $userId);
    }
    $county = trim((string)($loc['county_name'] ?? ($selectedFarm['county_name'] ?? '')));
    if ($county === '') {
        try {
            $countyStmt = $conn->prepare('SELECT county FROM stakeholder_profiles WHERE user_id = ? LIMIT 1');
            if ($countyStmt) {
                $countyStmt->bind_param('i', $userId);
                $countyStmt->execute();
                $county = trim((string)($countyStmt->get_result()->fetch_assoc()['county'] ?? ''));
                $countyStmt->close();
            }
        } catch (Throwable $e) {
            $county = '';
        }
    }
    if ($county !== '') {
        $stmt = $conn->prepare(
            'SELECT c.id, c.county_name, c.enterprise_key, c.enterprise_label, c.name,
                    (SELECT COUNT(*) FROM farmer_circle_members m WHERE m.circle_id = c.id) AS member_count
             FROM farmer_circles c WHERE c.county_name = ? ORDER BY c.enterprise_key = \'general\' DESC, c.name ASC LIMIT 50'
        );
        if ($stmt) {
            $stmt->bind_param('s', $county);
            $stmt->execute();
            $countyCircles = $stmt->get_result()->fetch_all(MYSQLI_ASSOC) ?: [];
            $stmt->close();
        }
    }
    if ($canPin) {
        $stmt = $conn->prepare(
            'SELECT c.id, c.county_name, c.enterprise_key, c.enterprise_label, c.name,
                    (SELECT COUNT(*) FROM farmer_circle_members m WHERE m.circle_id = c.id) AS member_count
             FROM farmer_circles c ORDER BY c.county_name ASC, c.name ASC LIMIT 100'
        );
        if ($stmt) {
            $stmt->execute();
            $allCircles = $stmt->get_result()->fetch_all(MYSQLI_ASSOC) ?: [];
            $stmt->close();
        }
    }
} catch (Throwable $e) {
    error_log('VAYUMA community circles unavailable: ' . get_class($e));
}

$myIds = array_map(static fn($c) => (int)$c['id'], $myCircles);
$availableCircles = array_merge($myCircles, $countyCircles, $allCircles);
$requestedCircleId = max(0, (int)($_GET['circle'] ?? 0));
$activeCircleId = 0;
$activeCircle = null;
foreach ($availableCircles as $circle) {
    if ($requestedCircleId > 0 && (int)$circle['id'] === $requestedCircleId) {
        $activeCircleId = $requestedCircleId;
        $activeCircle = $circle;
        break;
    }
}
if ($activeCircleId < 1) {
    $activeCircleId = $myIds[0] ?? (int)($countyCircles[0]['id'] ?? ($allCircles[0]['id'] ?? 0));
    foreach ($availableCircles as $circle) {
        if ((int)$circle['id'] === $activeCircleId) { $activeCircle = $circle; break; }
    }
}
$selectedCircleId = $requestedCircleId > 0 && $activeCircleId === $requestedCircleId ? $activeCircleId : 0;
/* Value-chain feed: scoped (local pulse vs all counties), topic + role filters. */
$feedScopeRaw = (string)($_GET['scope'] ?? 'local');
$feedScope = in_array($feedScopeRaw, ['all', 'following'], true) ? $feedScopeRaw : 'local';
$feedSearch = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 100));
$feedCategory = trim((string)($_GET['cat'] ?? ''));
if (!in_array($feedCategory, vayuma_vc_category_keys(), true)) $feedCategory = '';
$feedRole = strtolower(trim((string)($_GET['role'] ?? '')));
if ($feedRole !== '' && !in_array($feedRole, vayuma_role_keys(), true)) $feedRole = '';
$posts = vayuma_vc_feed($conn, [
    'county' => $county !== '' ? $county : null,
    'circle_ids' => $myIds,
    'category' => $feedCategory !== '' ? $feedCategory : null,
    'role' => $feedRole !== '' ? $feedRole : null,
    'scope' => $feedScope,
    'viewer_id' => $userId,
    'circle_id' => $selectedCircleId,
    'search' => $feedSearch,
    'limit' => 20,
]);
$commentsByPost = vayuma_vc_comments_for_posts($conn, array_map(static fn($post) => (int)$post['id'], $posts));
$mediaByPost = vayuma_vc_media_for_posts($conn, array_map(static fn($post) => (int)$post['id'], $posts));
$reactionsByPost = vayuma_vc_reactions_for_posts($conn, array_map(static fn($post) => (int)$post['id'], $posts), $userId);
$votesByPost = vayuma_vc_votes_for_posts($conn, array_map(static fn($post) => (int)$post['id'], $posts), $userId);
$feedSort = in_array($_GET['sort'] ?? '', ['hot', 'new', 'top'], true) ? (string)$_GET['sort'] : 'hot';
if ($feedSort !== 'new') {
    $scoreMap = [];
    foreach ($votesByPost as $vpId => $vp) $scoreMap[(int)$vpId] = (int)($vp['score'] ?? 0);
    usort($posts, static function ($a, $b) use ($scoreMap, $feedSort) {
        $aScore = $scoreMap[(int)($a['id'] ?? 0)] ?? 0;
        $bScore = $scoreMap[(int)($b['id'] ?? 0)] ?? 0;
        if ($feedSort === 'top') return $bScore <=> $aScore;
        $aHot = $aScore * 1000 + (int) strtotime((string)($a['created_at'] ?? ''));
        $bHot = $bScore * 1000 + (int) strtotime((string)($b['created_at'] ?? ''));
        return $bHot <=> $aHot;
    });
}
$vcInboxNew = 0;
try {
    $inboxStmt = $conn->prepare('SELECT COUNT(*) AS n FROM community_inquiries WHERE to_user_id = ? AND status = "sent"');
    if ($inboxStmt) {
        $inboxStmt->bind_param('i', $userId);
        $inboxStmt->execute();
        $vcInboxNew = (int)($inboxStmt->get_result()->fetch_assoc()['n'] ?? 0);
        $inboxStmt->close();
    }
} catch (Throwable $e) {
    $vcInboxNew = 0;
}
$groupBuys = $activeCircleId > 0 ? vayuma_fh_group_buys($conn, [$activeCircleId], 10) : [];

/* Member directory across all 19 roles (county-scoped by default). */
$memberRole = strtolower(trim((string)($_GET['mrole'] ?? '')));
if ($memberRole !== '' && !in_array($memberRole, vayuma_role_keys(), true)) $memberRole = '';
$memberScope = (string)($_GET['mscope'] ?? 'county') === 'all' ? 'all' : 'county';
$members = vayuma_vc_members($conn, [
    'role' => $memberRole !== '' ? $memberRole : null,
    'county' => ($memberScope === 'county' && $county !== '') ? $county : null,
    'limit' => 24,
]);
$membersById = [];
foreach ($members as $member) $membersById[(int)$member['user_id']] = $member;
$presenceByUser = vayuma_vc_presence_for_users($conn, array_map(static fn($member) => (int)$member['user_id'], $members));
$presenceOptIn = vayuma_vc_presence_opted_in($conn, $userId);
if ($presenceOptIn && is_array($presenceByUser)) $presenceByUser[$userId] = 'online';
$networkMembers = $members;
foreach ($networkMembers as $i => $member) {
    $networkMembers[$i]['presence_state'] = is_array($presenceByUser)
        ? ($presenceByUser[(int)$member['user_id']] ?? 'unknown')
        : 'unknown';
}
usort($networkMembers, static function ($a, $b): int {
    $rank = ['online' => 0, 'recent' => 1, 'away' => 2, 'unknown' => 3];
    return ($rank[$a['presence_state'] ?? 'unknown'] ?? 3) <=> ($rank[$b['presence_state'] ?? 'unknown'] ?? 3);
});
$networkMembers = array_slice($networkMembers, 0, 6);
$activeDiscussions = $posts;
usort($activeDiscussions, static function ($a, $b) use ($commentsByPost): int {
    $aCount = count($commentsByPost[(int)$a['id']] ?? []);
    $bCount = count($commentsByPost[(int)$b['id']] ?? []);
    return ($bCount <=> $aCount) ?: strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? ''));
});
$activeDiscussions = array_slice($activeDiscussions, 0, 4);
$openThreadId = max(0, (int)($_GET['thread'] ?? 0));
$socialFeaturesAvailable = is_array($presenceByUser) && $presenceOptIn !== null && $reactionsByPost !== null;
$followingIds = vayuma_vc_following_ids($conn, $userId);
$isMemberActive = $activeCircleId > 0 && ($canPin || $isMember($activeCircleId));
$flash = (string)($_SESSION['comm_flash'] ?? '');
unset($_SESSION['comm_flash']);
$fdLang = vayuma_fd_lang($current_language ?? null);

require_once __DIR__ . '/includes/ui_simple.php';
?>
<link rel="stylesheet" href="assets/css/farmer-dashboard.css?v=18">
<link rel="stylesheet" href="assets/css/community-media.css?v=3">
<link rel="stylesheet" href="assets/css/community-feed.css?v=2">
<link rel="stylesheet" href="assets/css/community-social.css?v=5">

<main class="va-page-main" id="va-main-content">
  <div class="va-container va-simple-dashboard-grid" data-va-drawer-until="1023">
    <?php $dashboardIconPartial = 'dashboard_farmer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>
    <div class="va-main--content" style="min-width:0;">
      <header class="vy-workspace-bar">
        <div class="vy-workspace-bar__left">
          <h1 class="vy-workspace-bar__title"><?= $h(vayuma_fd_tr('fd_comm_title', $fdLang)) ?></h1>
          <p class="vy-card-sub"><?= $h(vayuma_fd_tr('fd_comm_sub', $fdLang)) ?><?= trim((string)($county ?? '')) !== '' ? ' · ' . $h($county) : '' ?></p>
        </div>
      </header>

      <section class="vc-social-hero" aria-labelledby="vc-social-title">
        <div class="vc-social-hero__copy">
          <p class="vc-social-hero__eyebrow"><?= $h(vayuma_fd_tr('fd_vc_social_kicker', $fdLang)) ?></p>
          <h2 id="vc-social-title"><?= $h(vayuma_fd_tr('fd_vc_social_headline', $fdLang)) ?></h2>
          <p><?= $h(vayuma_fd_tr('fd_vc_social_intro', $fdLang)) ?></p>
        </div>
        <a class="vc-social-hero__inbox" href="community_inbox.php">
          <span class="vc-social-hero__inbox-icon" aria-hidden="true"><?= vayuma_svg_glyph('email') ?></span>
          <span><strong><?= $h(vayuma_fd_tr('fd_vc_inbox', $fdLang)) ?></strong><small><?= $vcInboxNew ?> <?= $h(vayuma_fd_tr('fd_vc_inbox_new', $fdLang)) ?></small></span>
          <span aria-hidden="true"><?= vayuma_svg_glyph('arrow-right') ?></span>
        </a>
      </section>

      <?php if ($vcCoreSchemaReady === false): ?>
        <div class="vc-social-notice" role="status">
          Community circles are not installed on this server yet. Ask your administrator to apply the community migrations listed in <code>VAYUMA_MASTER_INSTALL.md</code>.
        </div>
      <?php endif; ?>

      <?php if (!$socialFeaturesAvailable): ?>
      <div class="vc-social-notice" role="status"><?= $h(vayuma_fd_tr('fd_vc_social_migration_notice', $fdLang)) ?></div>
      <?php endif; ?>

      <?php if ($flash === 'saved'): ?><div class="va-toast va-toast--success" role="status"><div class="va-toast--msg">Saved.</div></div><?php endif; ?>
      <?php if ($flash === 'joined'): ?><div class="va-toast va-toast--success" role="status"><div class="va-toast--msg">You joined the circle.</div></div><?php endif; ?>
      <?php if ($flash === 'left'): ?><div class="va-toast va-toast--success" role="status"><div class="va-toast--msg">You left the circle.</div></div><?php endif; ?>
      <?php if ($flash === 'error'): ?><div class="va-toast va-toast--error" role="alert"><div class="va-toast--msg">That could not be saved. If community tables are missing, ask your administrator to run the December 2026 community migration, then try again.</div></div><?php endif; ?>
      <?php if ($flash === 'setup'): ?><div class="va-toast va-toast--error" role="alert"><div class="va-toast--msg"><?= $h(vayuma_fd_tr('fd_vc_setup_gate_t', $fdLang)) ?></div></div><?php endif; ?>
      <?php if ($flash === 'followed'): ?><div class="va-toast va-toast--success" role="status"><div class="va-toast--msg"><?= $h(vayuma_fd_tr('fd_vc_followed', $fdLang)) ?></div></div><?php endif; ?>
      <?php if ($flash === 'commented'): ?><div class="va-toast va-toast--success" role="status"><div class="va-toast--msg"><?= $h(vayuma_fd_tr('fd_vc_comment_saved', $fdLang)) ?></div></div><?php endif; ?>
      <?php if ($flash === 'inquiry'): ?><div class="va-toast va-toast--success" role="status"><div class="va-toast--msg"><?= $h(vayuma_fd_tr('fd_vc_inquiry_sent', $fdLang)) ?></div></div><?php endif; ?>
      <?php
      /* "Tailored for your farm" cards (mechanization, bulk inputs, buyer
         leads) moved off Overview per the 4-zone spec — they live on the
         Community tab now, where group buying and leads belong. */
      try {
          $fdFocusState = vayuma_fh_classify(is_array($selectedFarm) ? $selectedFarm : [], is_array($crops ?? null) ? $crops : []);
          $fdFocusState['farm_id'] = $farmId;
          $fdFocusHtml = vayuma_fh_render_focus($fdFocusState, $fdLang);
          if ($fdFocusHtml !== ''): ?><?= $fdFocusHtml ?><?php endif;
      } catch (Throwable $e) {
          error_log('VAYUMA tailored focus skipped: ' . get_class($e));
      }
      ?>
      <?php if ($flash === 'circle_created'): ?><div class="va-toast va-toast--success" role="status"><div class="va-toast--msg"><?= $h(vayuma_fd_tr('fd_vc_circle_created', $fdLang)) ?></div></div><?php endif; ?>
      <?php if ($flash === 'circle_exists'): ?><div class="va-toast va-toast--success" role="status"><div class="va-toast--msg"><?= $h(vayuma_fd_tr('fd_vc_circle_exists', $fdLang)) ?></div></div><?php endif; ?>

      <?php if (!$vcSetupComplete): ?>
      <section class="vy-bento-card comm-card" aria-labelledby="vc-gate-title" style="margin-bottom:16px;">
        <h2 class="vy-card-title" id="vc-gate-title"><?= $h(vayuma_fd_tr('fd_vc_setup_gate_t', $fdLang)) ?></h2>
        <p class="vy-card-copy"><?= $h(vayuma_fd_tr('fd_vc_setup_gate_b', $fdLang)) ?></p>
        <div class="vy-card-actions"><a class="va-btn va-btn--primary va-btn--sm" href="<?= $h(vayuma_role_route($role, 'profile') ?? 'profile.php') ?>"><?= $h(vayuma_fd_tr('fd_vc_setup_gate_cta', $fdLang)) ?> <?= vayuma_svg_glyph('arrow-right') ?></a></div>
      </section>
      <?php endif; ?>

      <p class="vc-social-live-status" data-vc-social-status role="status" aria-live="polite" hidden></p>
      <?php $composerCircleId = $activeCircleId > 0 ? $activeCircleId : (int)($myCircles[0]['id'] ?? ($countyCircles[0]['id'] ?? 0)); ?>
          <?php if ($vcSetupComplete && $composerCircleId > 0): ?>
          <section class="vy-bento-card comm-card" id="vc-composer" aria-label="Create a post">
            <div class="vc-composer-head">
              <?= vayuma_media_avatar_html($userId, $currentUserAvatar ?? null, (string)($currentUserName ?? 'Farmer'), $userId, 'vc-avatar vc-avatar--sm') ?>
              <div><h2 class="vy-card-title"><?= $h(vayuma_fd_tr('fd_vc_create_post', $fdLang)) ?></h2><p>What is happening on your farm? Share an update with photos — farmers nearby see it in their feed.</p></div>
            </div>
            <form method="post" action="farmer_community.php" class="comm-form vc-photo-composer">
              <?= vayuma_csrf_field() ?>
              <input type="hidden" name="comm_action" value="post">
              <input type="hidden" name="circle_id" value="<?= $composerCircleId ?>">
              <label class="vc-caption-label"><span class="sr-only">Caption (optional)</span><textarea name="body" rows="2" maxlength="2000" class="vy-input" placeholder="Write a caption… (optional)"></textarea></label>
              <details class="vc-more"><summary>More options — topic, visibility, trade, photos</summary>
              <label class="vc-topic-label"><span>Topic</span>
                <select name="category" class="vy-input">
                  <?php foreach (vayuma_vc_categories($fdLang) as $topicKey => $topicLabel): ?>
                    <option value="<?= $h($topicKey) ?>"<?= ($_POST['category'] ?? '') === $topicKey ? ' selected' : '' ?>><?= $h($topicLabel) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
              <label class="vc-visibility-label"><span>Visibility</span>
                <select name="visibility" class="vy-input">
                  <option value="circle">My circle</option>
                  <option value="nationwide">Nationwide</option>
                </select>
              </label>
              <div class="comm-row vc-trade-row">
                <label>Trade offer (optional)<input type="text" name="trade_commodity" maxlength="120" class="vy-input" placeholder="e.g. Grade A tea leaves"></label>
                <label>Quantity<input type="text" name="trade_quantity" maxlength="60" class="vy-input" placeholder="40 kg"></label>
                <label>Price (KES)<input type="text" name="trade_price_kes" inputmode="decimal" class="vy-input" placeholder="3200"></label>
              </div>
              <label class="vc-photo-picker"><span aria-hidden="true"><?= vayuma_svg_glyph('plus-circle') ?></span><strong>Add photos</strong><small>Choose up to 3 images</small><input type="file" name="media_files[]" accept="image/jpeg,image/png,image/webp" multiple data-post-media-input></label>
              <div class="vc-media-previews" data-post-media-previews></div>
              <p class="vc-photo-error" data-photo-error role="status" aria-live="polite"></p>
              <?php if ($canPin): ?>
              <label class="vc-pin-toggle"><input type="checkbox" name="is_pinned" value="1"> Pin this post as a community advisory</label>
              <?php endif; ?>
              </details>
              <div class="vc-composer-foot"><span>Images only · text + photos, shared with your community</span><button type="submit" class="va-btn va-btn--primary va-btn--sm" data-photo-submit>Post update</button></div>
            </form>
          </section>
          <?php endif; ?>

      <div class="comm-grid vc-social-grid vc-feed-grid" id="vc-social-app" data-vc-feed-scope="<?= $h($feedScope) ?>" data-vc-current-user="<?= $userId ?>"
        data-vc-presence-url="api/community/presence.php" data-vc-reaction-url="api/community/reaction.php"
        data-vc-presence-saved="<?= $h(vayuma_fd_tr('fd_vc_presence_saved', $fdLang)) ?>"
        data-vc-presence-error="<?= $h(vayuma_fd_tr('fd_vc_presence_error', $fdLang)) ?>"
        data-vc-reaction-error="<?= $h(vayuma_fd_tr('fd_vc_reaction_error', $fdLang)) ?>">
        <div class="vc-social-left">
          <details class="vy-bento-card vc-groups">
            <summary><?= $h(vayuma_fd_tr('fd_vc_browse_circles', $fdLang)) ?> — groups & circles (optional)</summary>
            <div class="vc-groups__inner">
          <section class="vy-bento-card comm-card" aria-label="<?= $h(vayuma_fd_tr('fd_vc_my_circles', $fdLang)) ?>">
            <h2 class="vy-card-title"><?= $h(vayuma_fd_tr('fd_vc_my_circles', $fdLang)) ?></h2>
            <?php if ($myCircles): foreach ($myCircles as $circle):
              $embInit = '';
              foreach (array_slice(preg_split('/\s+/', trim((string)($circle['name'] ?? ''))) ?: [], 0, 2) as $embPart) $embInit .= mb_strtoupper(mb_substr($embPart, 0, 1));
              $embMode = (string)($circle['membership_mode'] ?? 'open');
              $embModeLabel = $embMode === 'role' ? vayuma_fd_tr('fd_vc_mode_role', $fdLang) : ($embMode === 'approval' ? vayuma_fd_tr('fd_vc_mode_approval', $fdLang) : vayuma_fd_tr('fd_vc_mode_open', $fdLang));
            ?>
            <a class="comm-circle<?= (int)$circle['id'] === $selectedCircleId ? ' is-active' : '' ?>" href="farmer_community.php?circle=<?= (int)$circle['id'] ?>">
              <span class="comm-circle__emblem" aria-hidden="true"><?= $h($embInit) ?></span>
              <span class="comm-circle__main">
                <strong><?= $h($circle['name']) ?></strong>
                <span class="comm-circle-meta"><?= $h((string)($circle['county_name'] ?? '')) ?> · <span class="tnum"><?= (int)($circle['member_count'] ?? 0) ?></span> <?= $h(vayuma_fd_tr('fd_vc_members_label', $fdLang)) ?></span>
                <span class="comm-circle__tags"><span class="comm-pill"><?= $h($embModeLabel) ?></span></span>
              </span>
            </a>
            <?php endforeach; else: ?>
            <p class="vy-card-copy"><?= $h(vayuma_fd_tr('fd_vc_no_joined', $fdLang)) ?></p>
            <?php endif; ?>
          </section>

          <?php if ($countyCircles): ?>
          <section class="vy-bento-card comm-card" aria-label="County circles">
            <h2 class="vy-card-title"><?= $h($county) ?> circles</h2>
            <?php foreach ($countyCircles as $circle):
              $joined = in_array((int)$circle['id'], $myIds, true); ?>
            <div class="comm-circle<?= (int)$circle['id'] === $selectedCircleId ? ' is-active' : '' ?>">
              <?php $embInitC = '';
              foreach (array_slice(preg_split('/\s+/', trim((string)($circle['name'] ?? ''))) ?: [], 0, 2) as $embPartC) $embInitC .= mb_strtoupper(mb_substr($embPartC, 0, 1)); ?>
              <span class="comm-circle__emblem" aria-hidden="true"><?= $h($embInitC) ?></span>
              <a class="comm-circle__main" href="farmer_community.php?circle=<?= (int)$circle['id'] ?>" style="color:inherit;text-decoration:none;min-width:0;">
                <strong><?= $h($circle['name']) ?></strong>
                <span class="comm-circle-meta"><span class="tnum"><?= (int)($circle['member_count'] ?? 0) ?></span> <?= $h(vayuma_fd_tr('fd_vc_members_label', $fdLang)) ?></span>
              </a>
              <?php if ($joined): ?>
              <span class="comm-pill is-joined"><?= vayuma_svg_glyph('checkmark') ?> <?= $h(vayuma_fd_tr('fd_vc_joined', $fdLang)) ?></span>
              <form method="post" action="farmer_community.php"><?= vayuma_csrf_field() ?><input type="hidden" name="comm_action" value="leave"><input type="hidden" name="circle_id" value="<?= (int)$circle['id'] ?>"><button type="submit" class="va-btn va-btn--outline va-btn--sm"><?= $h(vayuma_fd_tr('fd_vc_leave', $fdLang)) ?></button></form>
              <?php else: ?>
              <form method="post" action="farmer_community.php"><?= vayuma_csrf_field() ?><input type="hidden" name="comm_action" value="join"><input type="hidden" name="circle_id" value="<?= (int)$circle['id'] ?>"><button type="submit" class="va-btn va-btn--primary va-btn--sm"><?= $h(vayuma_fd_tr('fd_vc_join', $fdLang)) ?></button></form>
              <?php endif; ?>
            </div>
            <?php endforeach; ?>
          </section>
          <?php endif; ?>

          <section class="vy-bento-card comm-card" id="vc-circles" aria-label="Browse or join circles">
            <h2 class="vy-card-title"><?= $h(vayuma_fd_tr('fd_vc_browse_circles', $fdLang)) ?></h2>
            <?php $vcAllCircles = vayuma_vc_all_circles($conn, $userId); ?>
            <?php if ($vcAllCircles): foreach ($vcAllCircles as $circleDir):
              $joinedDir = !empty($circleDir['joined']); ?>
            <div class="comm-circle<?= (int)$circleDir['id'] === $selectedCircleId ? ' is-active' : '' ?>">
              <?php
              $embInitD = '';
              foreach (array_slice(preg_split('/\s+/', trim((string)($circleDir['name'] ?? ''))) ?: [], 0, 2) as $embPartD) $embInitD .= mb_strtoupper(mb_substr($embPartD, 0, 1));
              $dirMode = (string)($circleDir['membership_mode'] ?? 'open');
              $dirModeLabel = $dirMode === 'role' ? vayuma_fd_tr('fd_vc_mode_role', $fdLang) : ($dirMode === 'approval' ? vayuma_fd_tr('fd_vc_mode_approval', $fdLang) : vayuma_fd_tr('fd_vc_mode_open', $fdLang));
              ?>
              <span class="comm-circle__emblem" aria-hidden="true"><?= $h($embInitD) ?></span>
              <a class="comm-circle__main" href="farmer_community.php?circle=<?= (int)$circleDir['id'] ?>" style="color:inherit;text-decoration:none;min-width:0;">
                <strong><?= $h($circleDir['name']) ?></strong>
                <span class="comm-circle-meta"><?= $h($circleDir['county_name']) ?> · <span class="tnum"><?= (int)$circleDir['member_count'] ?></span> <?= $h(vayuma_fd_tr('fd_vc_members_label', $fdLang)) ?> · <span class="tnum"><?= (int)$circleDir['post_count'] ?></span> <?= $h(vayuma_fd_tr('fd_vc_posts_label', $fdLang)) ?></span>
                <?php if (!empty($circleDir['description'])): ?><span class="comm-circle-meta"><?= $h($circleDir['description']) ?></span><?php endif; ?>
                <span class="comm-circle__tags">
                  <span class="comm-pill"><?= $h($circleDir['enterprise_label']) ?></span>
                  <span class="comm-pill"><?= $h($dirModeLabel) ?></span>
                  <?php if (!empty($circleDir['creator_name'])): ?><span class="comm-pill"><?= $h(vayuma_fd_tr('fd_vc_host', $fdLang)) ?>: <?= $h((string)$circleDir['creator_name']) ?></span><?php endif; ?>
                  <?php if (!empty($circleDir['last_activity'])): ?><span class="comm-pill"><?= $h(sprintf(vayuma_fd_tr('fd_vc_last_activity', $fdLang), substr((string)$circleDir['last_activity'], 0, 10))) ?></span><?php endif; ?>
                </span>
              </a>
              <?php if ($joinedDir): ?>
              <span class="comm-pill is-joined"><?= vayuma_svg_glyph('checkmark') ?> <?= $h(vayuma_fd_tr('fd_vc_joined', $fdLang)) ?></span>
              <form method="post" action="farmer_community.php"><?= vayuma_csrf_field() ?><input type="hidden" name="comm_action" value="leave"><input type="hidden" name="circle_id" value="<?= (int)$circleDir['id'] ?>"><button type="submit" class="va-btn va-btn--outline va-btn--sm"><?= $h(vayuma_fd_tr('fd_vc_leave', $fdLang)) ?></button></form>
              <?php else: ?>
              <form method="post" action="farmer_community.php"><?= vayuma_csrf_field() ?><input type="hidden" name="comm_action" value="join"><input type="hidden" name="circle_id" value="<?= (int)$circleDir['id'] ?>"><button type="submit" class="va-btn va-btn--primary va-btn--sm"><?= $h(vayuma_fd_tr('fd_vc_join', $fdLang)) ?></button></form>
              <?php endif; ?>
            </div>
            <?php endforeach; else: ?>
            <p class="vy-card-copy"><?= $h(vayuma_fd_tr('fd_vc_no_circles', $fdLang)) ?></p>
            <?php endif; ?>
          </section>

          <details class="vy-bento-card comm-card" id="vc-create-circle" aria-label="Create a new circle">
            <summary class="vy-card-title" style="cursor:pointer;"><?= $h(vayuma_fd_tr('fd_vc_create_circle', $fdLang)) ?></summary>
            <?php if ($vcSetupComplete): ?>
            <form method="post" action="farmer_community.php" class="comm-form">
              <?= vayuma_csrf_field() ?>
              <input type="hidden" name="comm_action" value="create_circle">
              <label><?= $h(vayuma_fd_tr('fd_vc_circle_name', $fdLang)) ?><input type="text" name="circle_name" maxlength="160" required class="vy-input" placeholder="e.g. Ruiru Maize Growers"></label>
              <label><?= $h(vayuma_fd_tr('fd_vc_circle_county', $fdLang)) ?><input type="text" name="circle_county" maxlength="120" class="vy-input" value="<?= $h($county ?? '') ?>" placeholder="e.g. Kiambu"></label>
              <label><?= $h(vayuma_fd_tr('fd_vc_scope_label', $fdLang)) ?>
                <select name="circle_scope" class="vy-input vy-input--select">
                  <option value="county"><?= $h(vayuma_fd_tr('fd_vc_scope_county', $fdLang)) ?></option>
                  <option value="nationwide"><?= $h(vayuma_fd_tr('fd_vc_scope_nationwide', $fdLang)) ?></option>
                </select>
              </label>
              <label><?= $h(vayuma_fd_tr('fd_vc_circle_mode', $fdLang)) ?>
                <select name="circle_mode" class="vy-input vy-input--select">
                  <option value="open"><?= $h(vayuma_fd_tr('fd_vc_mode_open', $fdLang)) ?></option>
                  <option value="role"><?= $h(vayuma_fd_tr('fd_vc_mode_role', $fdLang)) ?></option>
                  <option value="approval"><?= $h(vayuma_fd_tr('fd_vc_mode_approval', $fdLang)) ?></option>
                </select>
              </label>
              <label><?= $h(vayuma_fd_tr('fd_vc_circle_focus', $fdLang)) ?>
                <select name="circle_focus" class="vy-input vy-input--select">
                  <option value="general">General farming</option>
                  <option value="maize">Maize</option>
                  <option value="dairy">Dairy</option>
                  <option value="livestock">Livestock</option>
                  <option value="vegetables">Vegetables</option>
                  <option value="fruits">Fruits</option>
                  <option value="poultry">Poultry</option>
                  <option value="groupbuy">Group buying</option>
                </select>
              </label>
              <label><?= $h(vayuma_fd_tr('fd_vc_circle_desc', $fdLang)) ?><textarea name="circle_description" maxlength="500" rows="3" class="vy-input" placeholder="What is this circle for? Who should join?"></textarea></label>
              <div><button type="submit" class="va-btn va-btn--primary va-btn--sm"><?= $h(vayuma_fd_tr('fd_vc_create_circle', $fdLang)) ?></button></div>
            </form>
            <?php else: ?>
            <p class="vy-card-copy"><?= $h(vayuma_fd_tr('fd_vc_setup_gate_b', $fdLang)) ?></p>
            <div class="vy-card-actions"><a class="va-btn va-btn--primary va-btn--sm" href="<?= $h(vayuma_role_route($role, 'profile') ?? 'profile.php') ?>"><?= $h(vayuma_fd_tr('fd_vc_setup_gate_cta', $fdLang)) ?> <?= vayuma_svg_glyph('arrow-right') ?></a></div>
            <?php endif; ?>
          </details>

          <?php if ($canPin && $allCircles): ?>
          <section class="vy-bento-card comm-card" aria-label="All circles">
            <h2 class="vy-card-title">All circles (extension view)</h2>
            <?php foreach ($allCircles as $circle): ?>
            <a class="comm-circle<?= (int)$circle['id'] === $selectedCircleId ? ' is-active' : '' ?>" href="farmer_community.php?circle=<?= (int)$circle['id'] ?>"><strong><?= $h($circle['name']) ?></strong><span class="tnum"><?= (int)($circle['member_count'] ?? 0) ?></span></a>
            <?php endforeach; ?>
          </section>
          <?php endif; ?>
            </div>
          </details>
        </div>

        <div class="vc-social-column">
          <section class="vy-bento-card comm-card vc-social-actions" id="vc-community-actions" aria-label="Community actions">
            <div class="comm-hub-actions">
              <?php if ($vcSetupComplete && $composerCircleId > 0): ?>
              <a class="va-btn va-btn--primary" href="#vc-composer"><?= $h(vayuma_fd_tr('fd_vc_create_post', $fdLang)) ?></a>
              <?php elseif (!$vcSetupComplete): ?>
              <a class="va-btn va-btn--primary" href="<?= $h(vayuma_role_route($role, 'profile') ?? 'profile.php') ?>"><?= $h(vayuma_fd_tr('fd_vc_create_post', $fdLang)) ?></a>
              <?php else: ?>
              <a class="va-btn va-btn--primary" href="#vc-create-circle" data-open-circle-form><?= $h(vayuma_fd_tr('fd_vc_create_post', $fdLang)) ?></a>
              <?php endif; ?>
              <a class="va-btn va-btn--outline" href="#vc-circles"><?= $h(vayuma_fd_tr('fd_vc_browse_circles', $fdLang)) ?></a>
              <a class="va-btn va-btn--outline" href="#vc-create-circle" data-open-circle-form><?= $h(vayuma_fd_tr('fd_vc_create_circle', $fdLang)) ?></a>
            </div>
          </section>

          <section class="vy-bento-card comm-card vc-social-feed" id="vc-feed" aria-labelledby="vc-feed-title">
            <h2 class="vy-card-title" id="vc-feed-title"><?= $h(vayuma_fd_tr('fd_vc_feed_title', $fdLang)) ?><?= $requestedCircleId > 0 && $activeCircle ? ' · ' . $h($activeCircle['name']) : '' ?></h2>
            <nav class="vc-sort-tabs" aria-label="Feed sort">
              <a class="vc-sort-tab<?= $feedSort === 'hot' ? ' is-active' : '' ?>" href="?sort=hot&amp;scope=<?= $h($feedScope) ?>"><?= vayuma_svg_glyph('fire') ?> Hot</a>
              <a class="vc-sort-tab<?= $feedSort === 'new' ? ' is-active' : '' ?>" href="?sort=new&amp;scope=<?= $h($feedScope) ?>"><?= vayuma_svg_glyph('spark') ?> New</a>
              <a class="vc-sort-tab<?= $feedSort === 'top' ? ' is-active' : '' ?>" href="?sort=top&amp;scope=<?= $h($feedScope) ?>"><?= vayuma_svg_glyph('trophy') ?> Top</a>
            </nav>
            <div class="vc-role-chips" role="group" aria-label="<?= $h(vayuma_fd_tr('fd_vc_filter_role', $fdLang)) ?>">
              <?php $vcChipBase = ['scope' => $feedScope]; if ($feedCategory !== '') $vcChipBase['cat'] = $feedCategory; if ($feedSearch !== '') $vcChipBase['q'] = $feedSearch; if ($selectedCircleId > 0) $vcChipBase['circle'] = $selectedCircleId; ?>
              <a class="vc-chip<?= $feedRole === '' ? ' is-active' : '' ?>" href="farmer_community.php?<?= $h(http_build_query($vcChipBase)) ?>"><?= $h(vayuma_fd_tr('fd_vc_all_roles', $fdLang)) ?></a>
              <?php foreach (vayuma_roles() as $chipRole => $chipDef): ?>
              <a class="vc-chip<?= $feedRole === $chipRole ? ' is-active' : '' ?>" href="farmer_community.php?<?= $h(http_build_query($vcChipBase + ['role' => $chipRole])) ?>"><?= $h(vayuma_role_label($chipRole, $fdLang)) ?></a>
              <?php endforeach; ?>
            </div>
            <nav class="vc-forums" aria-label="Sub-forums">
              <?php foreach (['home' => ($fdNavSw ? 'Nyumbani' : 'Home'), 'beans' => 'Beans', 'maize' => ($fdNavSw ? 'Mahindi' : 'Maize'), 'soil' => ($fdNavSw ? 'Udongo na Wadudu' : 'Soil & Pests'), 'logistics' => ($fdNavSw ? 'Usafirishaji' : 'Logistics')] as $vcFKey => $vcFLabel): ?>
                <a class="vc-forums__tab<?= ($vcForumSel === $vcFKey) ? ' is-active' : '' ?>" href="farmer_community.php?forum=<?= $h($vcFKey) ?>"><?= $h($vcFLabel) ?></a>
              <?php endforeach; ?>
              <a class="vc-forums__post va-btn va-btn--primary va-btn--sm" href="#vc-composer">+ Post</a>
            </nav>
            <form method="get" action="farmer_community.php" class="vc-filters">
              <?php if ($selectedCircleId > 0): ?><input type="hidden" name="circle" value="<?= $selectedCircleId ?>"><?php endif; ?>
              <label class="vc-search-field"><?= $h(vayuma_fd_tr('fd_vc_search_label', $fdLang)) ?>
                <input type="search" name="q" maxlength="100" value="<?= $h($feedSearch) ?>" class="vy-input" placeholder="<?= $h(vayuma_fd_tr('fd_vc_search_placeholder', $fdLang)) ?>">
              </label>
              <label><?= $h(vayuma_fd_tr('fd_vc_scope_local', $fdLang)) ?>
                <select name="scope" class="vy-input vy-input--select">
                  <option value="local"<?= $feedScope === 'local' ? ' selected' : '' ?>><?= $h(vayuma_fd_tr('fd_vc_scope_local', $fdLang)) ?></option>
                  <option value="all"<?= $feedScope === 'all' ? ' selected' : '' ?>><?= $h(vayuma_fd_tr('fd_vc_scope_all', $fdLang)) ?></option>
                  <option value="following"<?= $feedScope === 'following' ? ' selected' : '' ?>><?= $h(vayuma_fd_tr('fd_vc_scope_following', $fdLang)) ?></option>
                </select>
              </label>
              <label><?= $h(vayuma_fd_tr('fd_vc_category', $fdLang)) ?>
                <select name="cat" class="vy-input vy-input--select">
                  <option value=""><?= $h(vayuma_fd_tr('fd_vc_all_topics', $fdLang)) ?></option>
                  <?php foreach (vayuma_vc_categories($fdLang) as $catKey => $catLabel): ?>
                  <option value="<?= $h($catKey) ?>"<?= $feedCategory === $catKey ? ' selected' : '' ?>><?= $h($catLabel) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
              <label><?= $h(vayuma_fd_tr('fd_vc_all_roles', $fdLang)) ?>
                <select name="role" class="vy-input vy-input--select">
                  <option value=""><?= $h(vayuma_fd_tr('fd_vc_all_roles', $fdLang)) ?></option>
                  <?php foreach (vayuma_roles() as $roleKey => $roleDef): ?>
                  <option value="<?= $h($roleKey) ?>"<?= $feedRole === $roleKey ? ' selected' : '' ?>><?= $h(vayuma_role_label($roleKey, $fdLang)) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
              <button type="submit" class="va-btn va-btn--outline va-btn--sm"><?= $h(vayuma_fd_tr('fd_vc_filter', $fdLang)) ?></button>
            </form>
            <?php
            // Community karma (advisor badges). Table optional until sync runs.
            $vcKarmaByUser = [];
            try {
                $vcKStmt = $conn->query('SELECT user_id, karma_points, advisor_earned_at FROM user_karma');
                if ($vcKStmt) { while ($vcKRow = $vcKStmt->fetch_assoc()) { $vcKarmaByUser[(int)$vcKRow['user_id']] = $vcKRow; } $vcKStmt->close(); }
            } catch (Throwable $e) { $vcKarmaByUser = []; }
            ?>
            <?php if ($posts): foreach ($posts as $post):
              $postId = (int)$post['id'];
              $authorId = (int)($post['user_id'] ?? 0);
              $authorProfile = $membersById[$authorId] ?? [];
              $postComments = $commentsByPost[$postId] ?? [];
              $topComments = array_values(array_filter($postComments, static fn($c) => empty($c['parent_id'])));
              $authorDisplay = trim((string)($post['author_org'] ?? '')) !== '' ? (string)$post['author_org'] : (string)($post['author_name'] ?? 'Member');
            ?>
            <article class="comm-post<?= !empty($post['is_pinned']) ? ' is-pinned' : '' ?><?= !empty($post['flagged_at']) ? ' is-flagged' : '' ?>" id="vc-post-<?= $postId ?>" data-forum="<?= $h($vcForumFor($post)) ?>">
            <div class="vc-post">
              <?php $voteRow = $votesByPost[$postId] ?? null; $voteScore = (int)($voteRow['score'] ?? 0); $voteMine = (int)($voteRow['mine'] ?? 0); ?>
              <div class="vc-vote<?= $voteMine === 1 ? ' is-upvoted' : ($voteMine === -1 ? ' is-downvoted' : '') ?>" data-post="<?= $postId ?>" data-mine="<?= $voteMine ?>">
                <form method="post" action="farmer_community.php" data-vc-vote data-post-id="<?= $postId ?>" data-vote-value="1"><?= vayuma_csrf_field() ?><input type="hidden" name="comm_action" value="vote"><input type="hidden" name="post_id" value="<?= $postId ?>"><input type="hidden" name="value" value="1"><button type="submit" class="vc-vote__btn vc-vote__up" aria-label="Upvote" aria-pressed="<?= $voteMine === 1 ? 'true' : 'false' ?>"><?= vayuma_svg_glyph('arrow-up') ?></button></form>
                <span class="vc-vote__score" data-vc-score="<?= $voteScore ?>"><?= $voteScore ?></span>
                <form method="post" action="farmer_community.php" data-vc-vote data-post-id="<?= $postId ?>" data-vote-value="-1"><?= vayuma_csrf_field() ?><input type="hidden" name="comm_action" value="vote"><input type="hidden" name="post_id" value="<?= $postId ?>"><input type="hidden" name="value" value="-1"><button type="submit" class="vc-vote__btn vc-vote__down" aria-label="Downvote" aria-pressed="<?= $voteMine === -1 ? 'true' : 'false' ?>"><?= vayuma_svg_glyph('arrow-down') ?></button></form>
              </div>
              <div class="vc-post__body">
              <div class="comm-meta">
                <?php if (!empty($post['is_pinned'])): ?><span class="comm-tag"><?= $h(vayuma_fd_tr('fd_comm_pinned', $fdLang)) ?></span><?php endif; ?>
                <?php if (!empty($post['flagged_at'])): ?><span class="comm-tag vc-flagged-tag">Flagged: <?= $h((string)($post['flag_reason'] ?? 'review')) ?></span><?php endif; ?>
                <?php if (!empty($canPin) && empty($post['flagged_at'])): ?><form method="post" action="farmer_community.php" class="vc-flag-form"><?= vayuma_csrf_field() ?><input type="hidden" name="comm_action" value="flag"><input type="hidden" name="post_id" value="<?= $postId ?>"><input type="hidden" name="reason" value="misinformation"><button type="submit" class="vc-flag-btn">Flag</button></form><?php endif; ?>
                <span class="comm-tag"><?= $h(vayuma_vc_category_label($post['category'] ?? null, $fdLang)) ?></span>
                <?= vayuma_media_avatar_html((int)($post['user_id'] ?? 0), $post['author_avatar'] ?? null, $authorDisplay, $userId, 'vc-avatar vc-avatar--sm') ?>
                <?= vayuma_vc_render_role_pill((string)($post['author_role'] ?? ''), $fdLang) ?>
                <span><a href="profile.php?id=<?= $authorId ?>" data-vc-profile-trigger data-profile-name="<?= $h($authorDisplay) ?>" data-profile-role="<?= $h(vayuma_role_label((string)($post['author_role'] ?? ''), $fdLang)) ?>" data-profile-bio="<?= $h((string)($authorProfile['description'] ?? $authorProfile['service_focus'] ?? '')) ?>" data-profile-location="<?= $h((string)($authorProfile['member_county'] ?? $authorProfile['profile_county'] ?? '')) ?>" data-profile-posts="<?= (int)($authorProfile['posts_count'] ?? 0) ?>"><?= $h($authorDisplay) ?></a></span><?php $vcKarma = (int)($vcKarmaByUser[$authorId]['karma_points'] ?? 0); if ($vcKarma >= 50 || !empty($vcKarmaByUser[$authorId]['advisor_earned_at'])): ?><span class="vc-advisor" title="Community Advisor · <?= $vcKarma ?> karma"><?= vayuma_svg_glyph('star') ?> Community Advisor</span><?php endif; ?>
                <?php if ($vcSetupComplete && $userId > 0 && (int)($post['user_id'] ?? 0) !== $userId):
                  $postIsFollowing = in_array((int)$post['user_id'], $followingIds, true); ?>
                <form method="post" action="farmer_community.php" data-field-action="community_follow" class="vc-post-follow"><?= vayuma_csrf_field() ?><input type="hidden" name="comm_action" value="follow_toggle"><input type="hidden" name="target_user_id" value="<?= (int)$post['user_id'] ?>"><button type="submit" data-vc-follow-toggle aria-pressed="<?= $postIsFollowing ? 'true' : 'false' ?>" data-follow-alt="<?= $h($postIsFollowing ? vayuma_fd_tr('fd_vc_follow', $fdLang) : vayuma_fd_tr('fd_vc_unfollow', $fdLang)) ?>" class="va-btn <?= $postIsFollowing ? 'va-btn--outline' : 'va-btn--primary' ?> va-btn--sm"><?= $h($postIsFollowing ? vayuma_fd_tr('fd_vc_unfollow', $fdLang) : vayuma_fd_tr('fd_vc_follow', $fdLang)) ?></button></form>
                <?php endif; ?>
                <span><?= $h((string)($post['circle_name'] ?? '')) ?><?= !empty($post['circle_county']) ? ' · ' . $h((string)$post['circle_county']) : '' ?></span>
                <?php if (($post['visibility'] ?? 'circle') === 'nationwide'): ?><span class="comm-tag"><?= $h(vayuma_fd_tr('fd_vc_vis_nationwide', $fdLang)) ?></span><?php endif; ?>
                <time><?= $h((string)($post['created_at'] ?? '')) ?></time>
              </div>
              <strong class="vc-post__title"><?= $h($post['title']) ?></strong>
              <?php if (trim((string)($post['body'] ?? '')) !== ''): ?><p><?= $h($post['body']) ?></p><?php endif; ?>
              <?php if (!empty($post['trade_commodity'])): ?>
              <p class="vc-trade"><strong><?= $h(vayuma_fd_tr('fd_vc_trade', $fdLang)) ?>:</strong> <?= $h((string)$post['trade_commodity']) ?><?php if (!empty($post['trade_quantity'])): ?> · <?= $h((string)$post['trade_quantity']) ?><?php endif; ?><?php if ((float)($post['trade_price_kes'] ?? 0) > 0): ?> · <span class="tnum">KES <?= $h(number_format((float)$post['trade_price_kes'], 0)) ?></span><?php endif; ?><?php if (!empty($post['trade_window'])): ?> · <?= $h((string)$post['trade_window']) ?><?php endif; ?></p>
              <?php endif; ?>
              <?php $postMedia = $mediaByPost[(int)$post['id']] ?? []; if ($postMedia): ?>
              <div class="vc-media-row">
                <?php foreach (array_slice($postMedia, 0, 3) as $mediaItem): if (!preg_match('#^(https?://|uploads/)#', (string)($mediaItem['url'] ?? ''))) continue; ?>
                <button type="button" class="vc-media-thumb" data-lightbox-src="<?= $h((string)$mediaItem['url']) ?>" aria-label="<?= $h(vayuma_fd_tr('fd_vc_view_profile', $fdLang)) ?>"><img src="<?= $h((string)$mediaItem['url']) ?>" alt="" loading="lazy" width="320" height="240"></button>
                <?php endforeach; ?>
              </div>
              <?php endif; ?>
              <div class="vc-post__actions">
              <?php if (is_array($reactionsByPost) && $vcSetupComplete): ?>
              <div class="vc-post-reactions" aria-label="<?= $h(vayuma_fd_tr('fd_vc_reactions', $fdLang)) ?>">
                <?php foreach ([
                  'like' => ['icon' => 'heart', 'label' => 'fd_vc_react_like'],
                  'support' => ['icon' => 'support', 'label' => 'fd_vc_react_support'],
                  'insightful' => ['icon' => 'spark', 'label' => 'fd_vc_react_insightful'],
                ] as $reactionType => $reactionDef):
                  $reaction = $reactionsByPost[$postId][$reactionType] ?? ['count' => 0, 'active' => false];
                ?>
                <form method="post" action="farmer_community.php" data-vc-reaction-form>
                  <?= vayuma_csrf_field() ?>
                  <input type="hidden" name="comm_action" value="reaction">
                  <input type="hidden" name="post_id" value="<?= $postId ?>">
                  <input type="hidden" name="feed_scope" value="<?= $h($feedScope) ?>">
                  <input type="hidden" name="reaction_type" value="<?= $h($reactionType) ?>">
                  <input type="hidden" name="active" value="<?= !empty($reaction['active']) ? '0' : '1' ?>">
                  <button type="submit" class="vc-reaction<?= !empty($reaction['active']) ? ' is-active' : '' ?>" aria-pressed="<?= !empty($reaction['active']) ? 'true' : 'false' ?>">
                    <span class="vc-reaction__icon" aria-hidden="true"><?= vayuma_svg_glyph($reactionDef['icon']) ?></span>
                    <span><?= $h(vayuma_fd_tr($reactionDef['label'], $fdLang)) ?></span>
                    <span class="vc-reaction__count tnum" data-vc-reaction-count><?= (int)$reaction['count'] ?></span>
                  </button>
                </form>
                <?php endforeach; ?>
              </div>
              <?php endif; ?>
              <details class="vc-thread" id="vc-thread-<?= $postId ?>" data-vc-thread="<?= $postId ?>"<?= $openThreadId === $postId ? ' open' : '' ?>>
                <summary>
                  <?= vayuma_svg_glyph('comment') ?><span><?= $h(vayuma_fd_tr('fd_vc_open_thread', $fdLang)) ?></span>
                  <span class="vc-thread__count tnum"><?= count($postComments) ?></span>
                </summary>
                <?php if ($postComments): ?>
                <div class="comm-comments">
                <?php foreach ($topComments as $comment): ?>
                <div class="comm-comment<?= vayuma_vc_is_highlight_role($comment['author_role'] ?? '', $comment['author_verified'] ?? null) ? ' is-highlight' : '' ?>">
                  <div class="comm-meta"><?= vayuma_media_avatar_html((int)($comment['user_id'] ?? 0), $comment['author_avatar'] ?? null, (string)($comment['author_name'] ?? 'Member'), $userId, 'vc-avatar vc-avatar--sm') ?><strong><a href="profile.php?id=<?= (int)($comment['user_id'] ?? 0) ?>"><?= $h((string)($comment['author_name'] ?? 'Member')) ?></a></strong><?= vayuma_vc_render_role_pill((string)($comment['author_role'] ?? ''), $fdLang) ?><time><?= $h((string)($comment['created_at'] ?? '')) ?></time></div>
                  <p><?= $h($comment['body']) ?></p>
                  <?php foreach (array_values(array_filter($postComments, static fn($c) => (int)($c['parent_id'] ?? 0) === (int)$comment['id'])) as $reply): ?>
                  <div class="comm-comment is-reply<?= vayuma_vc_is_highlight_role($reply['author_role'] ?? '', $reply['author_verified'] ?? null) ? ' is-highlight' : '' ?>">
                    <div class="comm-meta"><?= vayuma_media_avatar_html((int)($reply['user_id'] ?? 0), $reply['author_avatar'] ?? null, (string)($reply['author_name'] ?? 'Member'), $userId, 'vc-avatar vc-avatar--sm') ?><strong><a href="profile.php?id=<?= (int)($reply['user_id'] ?? 0) ?>"><?= $h((string)($reply['author_name'] ?? 'Member')) ?></a></strong><?= vayuma_vc_render_role_pill((string)($reply['author_role'] ?? ''), $fdLang) ?><time><?= $h((string)($reply['created_at'] ?? '')) ?></time></div>
                    <p><?= $h($reply['body']) ?></p>
                  </div>
                  <?php endforeach; ?>
                  <?php if ($vcSetupComplete): ?>
                  <details><summary class="vy-text-cta"><?= $h(vayuma_fd_tr('fd_vc_reply', $fdLang)) ?></summary>
                    <form method="post" action="farmer_community.php" class="comm-comment-form" data-busy-label="Posting…" data-field-action="community_comment"><?= vayuma_csrf_field() ?>
                      <input type="hidden" name="comm_action" value="comment">
                      <input type="hidden" name="post_id" value="<?= (int)$post['id'] ?>">
                      <input type="hidden" name="parent_id" value="<?= (int)$comment['id'] ?>">
                      <input type="hidden" name="circle_id" value="<?= $activeCircleId ?>">
                      <input type="text" name="body" maxlength="2000" required class="vy-input" placeholder="<?= $h(vayuma_fd_tr('fd_vc_comment_ph', $fdLang)) ?>">
                      <button type="submit" class="va-btn va-btn--outline va-btn--sm"><?= $h(vayuma_fd_tr('fd_vc_post_comment', $fdLang)) ?></button>
                    </form>
                  </details>
              </div>
                  <?php endif; ?>
                </div>
                <?php endforeach; ?>
                </div>
                <?php else: ?>
                <p class="vc-thread__empty"><?= $h(vayuma_fd_tr('fd_vc_start_discussion', $fdLang)) ?></p>
                <?php endif; ?>
              <?php if ($vcSetupComplete): ?>
              <form method="post" action="farmer_community.php" class="comm-comment-form" data-busy-label="Posting…" data-field-action="community_comment"><?= vayuma_csrf_field() ?>
                <input type="hidden" name="comm_action" value="comment">
                <input type="hidden" name="post_id" value="<?= $postId ?>">
                <input type="hidden" name="circle_id" value="<?= $activeCircleId ?>">
                <input type="text" name="body" maxlength="2000" required class="vy-input" placeholder="<?= $h(vayuma_fd_tr('fd_vc_comment_ph', $fdLang)) ?>">
                <button type="submit" class="va-btn va-btn--outline va-btn--sm"><?= $h(vayuma_fd_tr('fd_vc_comment', $fdLang)) ?></button>
              </form>
              <?php endif; ?>
              </details>
              <?php if ($vcSetupComplete): ?>
              <?php if ((int)($post['user_id'] ?? 0) !== $userId && (int)($post['user_id'] ?? 0) > 0): ?>
              <details class="vc-inquiry"><summary class="vy-text-cta"><?= $h(vayuma_role_inquiry_cta((string)($post['author_role'] ?? ''), $fdLang)) ?></summary>
                <form method="post" action="farmer_community.php" class="comm-form" data-field-action="community_inquiry"><?= vayuma_csrf_field() ?>
                  <input type="hidden" name="comm_action" value="inquiry">
                  <input type="hidden" name="target_user_id" value="<?= (int)$post['user_id'] ?>">
                  <input type="hidden" name="post_id" value="<?= (int)$post['id'] ?>">
                  <input type="hidden" name="circle_id" value="<?= $activeCircleId ?>">
                  <label><?= $h(vayuma_fd_tr('fd_vc_inquiry_subject', $fdLang)) ?><input type="text" name="subject" maxlength="160" required class="vy-input"></label>
                  <label><?= $h(vayuma_fd_tr('fd_vc_inquiry_message', $fdLang)) ?><textarea name="message" rows="3" maxlength="2000" required class="vy-input" placeholder="<?= $h(vayuma_fd_tr('fd_vc_inquiry_ph', $fdLang)) ?>"></textarea></label>
                  <button type="submit" class="va-btn va-btn--primary va-btn--sm"><?= $h(vayuma_fd_tr('fd_vc_inquiry', $fdLang)) ?></button>
                </form>
              </details>
              <?php endif; ?>
              <?php endif; ?>
              </div>
            </div>
            </article>
            <?php endforeach; else: ?>
            <p class="vy-card-copy"><?= $h(vayuma_fd_tr('fd_vc_no_posts', $fdLang)) ?></p>
            <div class="vc-feed-empty" role="status">
              <a class="va-btn va-btn--primary va-btn--sm" href="#vc-composer">Create a post</a>
              <a class="va-btn va-btn--outline va-btn--sm" href="#vc-circles">Browse circles</a>
            </div>
            <?php endif; ?>
          </section>

          <section class="vy-bento-card comm-card" id="vc-group-orders" aria-label="Group orders">
            <h2 class="vy-card-title">Group orders & machinery sharing</h2>
            <?php if ($groupBuys): foreach ($groupBuys as $buy): ?>
            <article class="comm-post">
              <div class="comm-meta"><span class="comm-tag"><?= $h(vayuma_fd_tr('fd_comm_groupbuy', $fdLang)) ?></span>
                <?php if (!empty($buy['closes_at'])): ?><span>Closes <?= $h((string)$buy['closes_at']) ?></span><?php endif; ?></div>
              <strong><?= $h($buy['item_name']) ?></strong>
              <p><?php
                $bits = [];
                if (isset($buy['quantity']) && $buy['quantity'] !== null && $buy['quantity'] !== '') $bits[] = rtrim(rtrim((string)(float)$buy['quantity'], '0'), '.') . ' ' . (string)($buy['unit'] ?? '');
                if (isset($buy['target_price']) && $buy['target_price'] !== null && $buy['target_price'] !== '') $bits[] = 'Target KES ' . number_format((float)$buy['target_price'], 0);
                echo $h(implode(' · ', $bits));
              ?></p>
              <?php if ($canPin || (int)($buy['organizer_id'] ?? 0) === $userId): ?>
              <form method="post" action="farmer_community.php"><?= vayuma_csrf_field() ?><input type="hidden" name="comm_action" value="close_groupbuy"><input type="hidden" name="circle_id" value="<?= $activeCircleId ?>"><input type="hidden" name="groupbuy_id" value="<?= (int)$buy['id'] ?>"><button type="submit" class="va-btn va-btn--outline va-btn--sm">Close order</button></form>
              <?php endif; ?>
            </article>
            <?php endforeach; else: ?>
            <p class="vy-card-copy">No open group orders. Pool a seed or fertilizer order, or book a shared tractor, sheller or sprayer below.</p>
            <?php endif; ?>
          </section>

          <section class="vy-bento-card comm-card" id="vc-members" aria-labelledby="vc-members-title">
            <h2 class="vy-card-title" id="vc-members-title"><?= $h(vayuma_fd_tr('fd_vc_members_title', $fdLang)) ?></h2>
            <form method="get" action="farmer_community.php" class="vc-filters">
              <?php if ($activeCircleId > 0): ?><input type="hidden" name="circle" value="<?= $activeCircleId ?>"><?php endif; ?>
              <label><?= $h(vayuma_fd_tr('fd_vc_all_roles', $fdLang)) ?>
                <select name="mrole" class="vy-input vy-input--select">
                  <option value=""><?= $h(vayuma_fd_tr('fd_vc_all_roles', $fdLang)) ?></option>
                  <?php foreach (vayuma_roles() as $roleKey => $roleDef): ?>
                  <option value="<?= $h($roleKey) ?>"<?= $memberRole === $roleKey ? ' selected' : '' ?>><?= $h(vayuma_role_label($roleKey, $fdLang)) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
              <label><?= $h(vayuma_fd_tr('fd_vc_scope_local', $fdLang)) ?>
                <select name="mscope" class="vy-input vy-input--select">
                  <option value="county"<?= $memberScope === 'county' ? ' selected' : '' ?>><?= $h($county !== '' ? $county : vayuma_fd_tr('fd_vc_scope_local', $fdLang)) ?></option>
                  <option value="all"<?= $memberScope === 'all' ? ' selected' : '' ?>><?= $h(vayuma_fd_tr('fd_vc_scope_all', $fdLang)) ?></option>
                </select>
              </label>
              <button type="submit" class="va-btn va-btn--outline va-btn--sm"><?= $h(vayuma_fd_tr('fd_vc_filter', $fdLang)) ?></button>
            </form>
            <?php if ($members): ?>
            <div class="vc-members">
              <?php foreach ($members as $member): echo vayuma_vc_render_member_card($member, $fdLang, $userId, $followingIds, $vcSetupComplete, vayuma_csrf_field()); endforeach; ?>
            </div>
            <?php else: ?>
            <p class="vy-card-copy"><?= $h(vayuma_fd_tr('fd_vc_no_members', $fdLang)) ?></p>
            <?php endif; ?>
          </section>

          <?php if ($vcSetupComplete && $activeCircle): ?>
          <section class="vy-bento-card comm-card" id="vc-start-group-order" aria-label="Start a group order">
            <h2 class="vy-card-title">Start a group order</h2>
            <form method="post" action="farmer_community.php" class="comm-form">
              <?= vayuma_csrf_field() ?>
              <input type="hidden" name="comm_action" value="groupbuy">
              <input type="hidden" name="circle_id" value="<?= $activeCircleId ?>">
              <label>Item (seed, fertilizer, tractor hire…)<input type="text" name="item_name" maxlength="160" required class="vy-input" placeholder="e.g. Certified maize seed — 50kg bags"></label>
              <div class="comm-row">
                <label>Quantity<input type="text" name="quantity" inputmode="decimal" class="vy-input" placeholder="20"></label>
                <label>Unit<input type="text" name="unit" maxlength="40" class="vy-input" placeholder="bags / acres / hours"></label>
                <label>Target price (KES, optional)<input type="text" name="target_price" inputmode="decimal" class="vy-input" placeholder="3200"></label>
                <label>Closes on<input type="date" name="closes_at" class="vy-input"></label>
              </div>
              <div><button type="submit" class="va-btn va-btn--outline va-btn--sm">Open group order</button></div>
            </form>
          </section>
          <?php elseif ($activeCircle): ?>
          <section class="vy-bento-card comm-card">
            <p class="vy-card-copy"><?= $h(vayuma_fd_tr('fd_vc_setup_gate_b', $fdLang)) ?></p>
            <div class="vy-card-actions"><a class="va-btn va-btn--primary va-btn--sm" href="<?= $h(vayuma_role_route($role, 'profile') ?? 'profile.php') ?>"><?= $h(vayuma_fd_tr('fd_vc_setup_gate_cta', $fdLang)) ?> <?= vayuma_svg_glyph('arrow-right') ?></a></div>
          </section>
          <?php endif; ?>
        </div>
        <aside class="vc-social-right" aria-label="<?= $h(vayuma_fd_tr('fd_vc_social_sidebar', $fdLang)) ?>">
          <section class="vy-bento-card vc-side-card" aria-labelledby="vc-presence-title">
            <div class="vc-side-card__heading">
              <div>
                <p class="vc-side-card__eyebrow"><?= $h(vayuma_fd_tr('fd_vc_network_label', $fdLang)) ?></p>
                <h2 id="vc-presence-title"><?= $h(vayuma_fd_tr('fd_vc_people_now', $fdLang)) ?></h2>
              </div>
              <?php if (is_array($presenceByUser)): ?><span class="vc-online-total"><i aria-hidden="true"></i><?= count(array_filter($presenceByUser, static fn($state) => $state === 'online')) ?></span><?php endif; ?>
            </div>
            <?php if (is_array($presenceByUser) && $vcSetupComplete): ?>
            <form method="post" action="farmer_community.php" class="vc-presence-setting" data-vc-presence-setting>
              <?= vayuma_csrf_field() ?>
              <input type="hidden" name="comm_action" value="presence">
              <label><input type="checkbox" name="visible" value="1"<?= $presenceOptIn ? ' checked' : '' ?>> <?= $h(vayuma_fd_tr('fd_vc_share_presence', $fdLang)) ?></label>
              <button type="submit" class="va-btn va-btn--outline va-btn--sm"><?= $h(vayuma_fd_tr('fd_vc_save_presence', $fdLang)) ?></button>
              <p data-vc-presence-feedback role="status"><?= $h(vayuma_fd_tr($presenceOptIn ? 'fd_vc_presence_sharing' : 'fd_vc_presence_private', $fdLang)) ?></p>
            </form>
            <?php elseif (!is_array($presenceByUser)): ?>
            <p class="vc-side-card__note"><?= $h(vayuma_fd_tr('fd_vc_presence_unavailable', $fdLang)) ?></p>
            <?php else: ?>
            <p class="vc-side-card__note"><?= $h(vayuma_fd_tr('fd_vc_setup_gate_b', $fdLang)) ?></p>
            <?php endif; ?>
            <?php
            $visibleNetworkMembers = array_values(array_filter($networkMembers, static function ($member) use ($userId, $presenceOptIn): bool {
                return in_array($member['presence_state'] ?? 'unknown', ['online', 'recent', 'away'], true)
                    || ((int)($member['user_id'] ?? 0) === $userId && $presenceOptIn === false);
            }));
            ?>
            <?php if ($visibleNetworkMembers): ?>
            <ul class="vc-presence-list">
              <?php foreach ($visibleNetworkMembers as $member):
                $personId = (int)$member['user_id'];
                $personName = trim((string)($member['display_name'] ?? $member['full_name'] ?? 'Member'));
                $personRoleKey = (string)($member['effective_role'] ?? '');
                $personRole = vayuma_role_label($personRoleKey, $fdLang);
                $personPlace = trim((string)($member['member_county'] ?? $member['profile_county'] ?? ''));
                $personState = (string)($member['presence_state'] ?? 'unknown');
                if ($personId === $userId && $presenceOptIn === false) $personState = 'private';
                $personStateLabel = $personState === 'online' ? 'fd_vc_presence_online'
                    : ($personState === 'recent' ? 'fd_vc_presence_recent'
                        : ($personState === 'private' ? 'fd_vc_presence_private' : 'fd_vc_presence_away'));
              ?>
              <li class="vc-presence-person" data-vc-presence-user="<?= $personId ?>" data-presence-state="<?= $h($personState) ?>">
                <a class="vc-presence-person__link" href="profile.php?id=<?= $personId ?>" data-vc-profile-trigger data-profile-name="<?= $h($personName) ?>" data-profile-role="<?= $h($personRole) ?>" data-profile-bio="<?= $h((string)($member['description'] ?? $member['service_focus'] ?? '')) ?>" data-profile-location="<?= $h($personPlace) ?>" data-profile-posts="<?= (int)($member['posts_count'] ?? 0) ?>">
                  <?= vayuma_media_avatar_html($personId, $member['avatar_url'] ?? null, $personName, $userId, 'vc-avatar vc-avatar--sm') ?>
                  <span class="vc-presence-person__identity"><strong><?= $h($personName) ?></strong><small><?= $h($personRole) ?><?= $personPlace !== '' ? ' · ' . $h($personPlace) : '' ?></small></span>
                  <span class="vc-presence-person__state is-<?= $h($personState) ?>" data-online-label="<?= $h(vayuma_fd_tr('fd_vc_presence_online', $fdLang)) ?>" data-private-label="<?= $h(vayuma_fd_tr('fd_vc_presence_private', $fdLang)) ?>"><i aria-hidden="true"></i><?= $h(vayuma_fd_tr($personStateLabel, $fdLang)) ?></span>
                </a>
              </li>
              <?php endforeach; ?>
            </ul>
            <?php else: ?>
            <p class="vc-side-card__note"><?= $h(vayuma_fd_tr('fd_vc_presence_empty', $fdLang)) ?></p>
            <?php endif; ?>
          </section>

          <section class="vy-bento-card vc-side-card" aria-labelledby="vc-discussions-title">
            <div class="vc-side-card__heading">
              <div>
                <p class="vc-side-card__eyebrow"><?= $h(vayuma_fd_tr('fd_vc_live_label', $fdLang)) ?></p>
                <h2 id="vc-discussions-title"><?= $h(vayuma_fd_tr('fd_vc_active_discussions', $fdLang)) ?></h2>
              </div>
            </div>
            <?php if ($activeDiscussions): ?>
            <ol class="vc-discussion-list">
              <?php foreach ($activeDiscussions as $discussion):
                $discussionId = (int)$discussion['id'];
                $discussionReplies = count($commentsByPost[$discussionId] ?? []);
                $discussionQuery = ['thread' => $discussionId, 'scope' => $feedScope];
                if ($selectedCircleId > 0) $discussionQuery['circle'] = $selectedCircleId;
                if ($feedCategory !== '') $discussionQuery['cat'] = $feedCategory;
                if ($feedRole !== '') $discussionQuery['role'] = $feedRole;
                if ($feedSearch !== '') $discussionQuery['q'] = $feedSearch;
              ?>
              <li>
                <a href="farmer_community.php?<?= $h(http_build_query($discussionQuery)) ?>#vc-thread-<?= $discussionId ?>" data-vc-open-thread="<?= $discussionId ?>">
                  <span class="vc-discussion-list__title"><?= $h((string)$discussion['title']) ?></span>
                  <span class="vc-discussion-list__meta"><?= $h(vayuma_vc_category_label($discussion['category'] ?? null, $fdLang)) ?> <span aria-hidden="true">·</span> <?= $discussionReplies ?> <?= $h(vayuma_fd_tr('fd_vc_replies', $fdLang)) ?></span>
                </a>
              </li>
              <?php endforeach; ?>
            </ol>
            <?php else: ?>
            <p class="vc-side-card__note"><?= $h(vayuma_fd_tr('fd_vc_no_active_discussions', $fdLang)) ?></p>
            <?php endif; ?>
          </section>

          <?php if ($activeCircle): ?>
          <section class="vy-bento-card vc-side-card vc-current-circle" aria-label="<?= $h(vayuma_fd_tr('fd_vc_current_circle', $fdLang)) ?>">
            <p class="vc-side-card__eyebrow"><?= $h(vayuma_fd_tr('fd_vc_current_circle', $fdLang)) ?></p>
            <h2><?= $h((string)$activeCircle['name']) ?></h2>
            <p><?= $h((string)($activeCircle['county_name'] ?? '')) ?> <span aria-hidden="true">·</span> <?= (int)($activeCircle['member_count'] ?? 0) ?> <?= $h(vayuma_fd_tr('fd_vc_members_label', $fdLang)) ?></p>
            <a href="farmer_community.php?circle=<?= $activeCircleId ?>" class="vc-side-link"><?= $h(vayuma_fd_tr('fd_vc_open_circle', $fdLang)) ?> <?= vayuma_svg_glyph('arrow-right') ?></a>
          </section>
          <?php endif; ?>
        </aside>
      </div>

      <dialog class="vc-profile-dialog" id="vc-profile-dialog" aria-labelledby="vc-profile-dialog-title">
        <div class="vc-profile-dialog__head">
          <div class="vc-profile-dialog__avatar" data-profile-avatar aria-hidden="true"></div>
          <button type="button" class="vc-profile-dialog__close" data-vc-profile-close aria-label="<?= $h(vayuma_fd_tr('fd_vc_close_profile', $fdLang)) ?>">×</button>
        </div>
        <div class="vc-profile-dialog__body">
          <p class="vc-side-card__eyebrow"><?= $h(vayuma_fd_tr('fd_vc_profile_preview', $fdLang)) ?></p>
          <h2 id="vc-profile-dialog-title" data-profile-name></h2>
          <p class="vc-profile-dialog__role" data-profile-role></p>
          <p class="vc-profile-dialog__location" data-profile-location></p>
          <p class="vc-profile-dialog__bio" data-profile-bio></p>
          <p class="vc-profile-dialog__posts"><strong data-profile-posts>0</strong> <?= $h(vayuma_fd_tr('fd_vc_posts_label', $fdLang)) ?></p>
          <a class="va-btn va-btn--primary" data-profile-full-link href="#"><?= $h(vayuma_fd_tr('fd_vc_view_full_profile', $fdLang)) ?> <?= vayuma_svg_glyph('arrow-right') ?></a>
        </div>
      </dialog>
      <footer class="vy-dash-footer" role="contentinfo">
        <p class="vy-dash-footer__copy">&copy; 2026 VAYUMA TRIX &middot; Agritech Innovations Kenya</p>
      </footer>
    </div>
  </div>
</main>
<div class="va-netstatus" id="vaNetStatus" role="status" aria-live="polite"></div>
<script src="assets/js/vayuma-offline-queue.js?v=1" defer></script>
<script src="assets/js/field-actions.js?v=2" defer></script>
<script src="assets/js/post-media.js?v=1" defer></script>
<script>
/* Sub-forum tab filter (Home shows everything; topic tabs show their posts). */
(function () {
  var params = new URLSearchParams(window.location.search);
  var forum = params.get('forum') || 'home';
  function apply(f) {
    document.querySelectorAll('article[data-forum]').forEach(function (a) {
      var tag = a.getAttribute('data-forum');
      a.style.display = (f === 'home' || tag === f) ? '' : 'none';
    });
    document.querySelectorAll('.vc-forums__tab').forEach(function (t) {
      t.classList.toggle('is-active', t.getAttribute('href') === 'farmer_community.php?forum=' + f);
    });
  }
  document.querySelectorAll('.vc-forums__tab').forEach(function (t) {
    t.addEventListener('click', function (ev) {
      ev.preventDefault();
      var f = (t.getAttribute('href').split('forum=')[1] || 'home');
      apply(f);
      try { history.replaceState(null, '', 'farmer_community.php?forum=' + f); } catch (e) {}
    });
  });
  if (forum !== 'home') apply(forum);
})();
</script>
<script src="assets/js/community-votes.js" defer></script>
<script src="assets/js/social-community.js?v=1" defer></script>
<script>(function(){var d=document.getElementById('vc-create-circle');if(d&&location.hash==='#vc-create-circle')d.open=true;document.querySelectorAll('[data-open-circle-form]').forEach(function(a){a.addEventListener('click',function(){if(d)d.open=true;});});})();</script>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
