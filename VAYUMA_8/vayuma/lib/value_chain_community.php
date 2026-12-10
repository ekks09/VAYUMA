<?php
/**
 * VAYUMA — Value-chain community (addendum): role-filtered feed, member
 * directory across all 19 roles, follow/connect, structured comments and
 * role-appropriate direct inquiries.
 *
 * Every query is best-effort: before the value-chain migration runs the
 * helpers degrade to empty results / false instead of fataling, and the
 * pages render honest empty states. Writes are ownership-checked and the
 * caller (farmer_community.php) enforces CSRF + the account-setup gate.
 */
require_once __DIR__ . '/../includes/roles.php';
require_once __DIR__ . '/media_storage.php';

if (!function_exists('vayuma_vc_tr')) {
    function vayuma_vc_tr(string $key, ?string $lang = null, ...$args): string
    {
        if (function_exists('vayuma_fd_tr')) {
            $v = vayuma_fd_tr($key, $lang, ...$args);
            if ($v !== $key) return $v;
        }
        return $key;
    }
}
if (!function_exists('vayuma_vc_h')) {
    function vayuma_vc_h($v): string
    {
        return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    }
}

/** The nine structured feed topics (keys stored on farmer_circle_posts.category). */
if (!function_exists('vayuma_vc_category_keys')) {
    function vayuma_vc_category_keys(): array
    {
        return ['pest_disease', 'field_reports', 'produce_offtake', 'inputs_groupbuy',
            'logistics_storage', 'livestock_vet', 'finance_insurance', 'extension_research', 'schemes_grants'];
    }
}
if (!function_exists('vayuma_vc_categories')) {
    function vayuma_vc_categories(?string $lang = null): array
    {
        $out = [];
        foreach (vayuma_vc_category_keys() as $key) {
            $label = vayuma_vc_tr('fd_vcc_' . $key, $lang);
            $out[$key] = $label === 'fd_vcc_' . $key ? ucfirst(str_replace('_', ' ', $key)) : $label;
        }
        return $out;
    }
}
if (!function_exists('vayuma_vc_category_label')) {
    function vayuma_vc_category_label(?string $category, ?string $lang = null): string
    {
        $key = trim((string)$category);
        $cats = vayuma_vc_categories($lang);
        return $cats[$key] ?? ucfirst(str_replace('_', ' ', $key));
    }
}
/** Legacy post kind derived from a feed category (dashboard preview tags). */
if (!function_exists('vayuma_vc_kind_for_category')) {
    function vayuma_vc_kind_for_category(string $category, bool $canPin = false): string
    {
        return match ($category) {
            'pest_disease' => 'alert',
            'extension_research' => $canPin ? 'advisory' : 'update',
            'livestock_vet' => 'question',
            default => 'update',
        };
    }
}
/** Category backfilled from a legacy kind when the column is absent. */
if (!function_exists('vayuma_vc_category_for_kind')) {
    function vayuma_vc_category_for_kind(?string $kind): string
    {
        return match ((string)$kind) {
            'alert' => 'pest_disease',
            'advisory' => 'extension_research',
            default => 'field_reports',
        };
    }
}

/**
 * Pure completeness predicate for a stakeholder_profiles row (spec §2):
 * completed flag + county + ward/sub-county/location + a value-chain
 * description (bio, service focus, tags or capacity). Kept pure so the
 * harness can test the gate without a database.
 */
if (!function_exists('vayuma_vc_profile_row_complete')) {
    function vayuma_vc_profile_row_complete(array $row): bool
    {
        if (empty($row['profile_completed'])) return false;
        $county = trim((string)($row['county'] ?? ''));
        if ($county === '') return false;
        $place = trim((string)($row['ward'] ?? '')) . trim((string)($row['sub_county'] ?? '')) . trim((string)($row['location'] ?? ''));
        if ($place === '') return false;
        $value = trim((string)($row['description'] ?? '')) . trim((string)($row['service_focus'] ?? ''))
            . trim((string)($row['tags'] ?? '')) . trim((string)($row['capacity'] ?? ''));
        return $value !== '';
    }
}

/**
 * Account-setup gate: a member may post/comment/follow/inquire once their
 * profile is complete — a completed stakeholder profile, or a farmer with
 * a recorded farm location. Reading is always allowed.
 */
if (!function_exists('vayuma_vc_setup_complete')) {
    function vayuma_vc_setup_complete(mysqli $conn, int $userId): bool
    {
        if ($userId < 1) return false;
        try {
            // Rich columns first (tags/ward/sub_county arrive with the media
            // migration); legacy select keeps the gate working before it.
            $row = null;
            foreach ([
                'SELECT profile_completed, county, description, service_focus, capacity, location, tags, sub_county, ward FROM stakeholder_profiles WHERE user_id = ? LIMIT 1',
                'SELECT profile_completed, county, description, service_focus, capacity, location FROM stakeholder_profiles WHERE user_id = ? LIMIT 1',
                'SELECT profile_completed, county FROM stakeholder_profiles WHERE user_id = ? LIMIT 1',
            ] as $sql) {
                try {
                    $stmt = $conn->prepare($sql);
                    if (!$stmt) continue;
                    $stmt->bind_param('i', $userId);
                    $stmt->execute();
                    $row = $stmt->get_result()->fetch_assoc() ?: null;
                    $stmt->close();
                    break;
                } catch (Throwable $e) {
                    $row = null;
                    continue;
                }
            }
            if (is_array($row) && vayuma_vc_profile_row_complete($row)) return true;
        } catch (Throwable $e) {
            // stakeholder_profiles pending — fall through to the farmer path.
        }
        try {
            $stmt = $conn->prepare(
                'SELECT 1 FROM farms f INNER JOIN farm_locations fl ON fl.farm_id = f.id
                 WHERE f.user_id = ? AND fl.county_name IS NOT NULL AND fl.county_name <> \'\' LIMIT 1'
            );
            if (!$stmt) return false;
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $found = $stmt->get_result()->fetch_assoc() !== null;
            $stmt->close();
            return $found;
        } catch (Throwable $e) {
            return false;
        }
    }
}

/**
 * Scoped, filtered feed. $opts: county (?string), circle_ids (int[]),
 * category (?string), role (?string), scope ('local'|'all'), limit (int).
 * Local = my circles + my county + nationwide posts. Best-effort [] on
 * any DB failure (including pre-migration missing columns).
 */
if (!function_exists('vayuma_vc_feed')) {
    function vayuma_vc_feed(mysqli $conn, array $opts = []): array
    {
        $limit = max(1, min(50, (int)($opts['limit'] ?? 20)));
        $scopeRaw = (string)($opts['scope'] ?? 'local');
        $scope = in_array($scopeRaw, ['all', 'following'], true) ? $scopeRaw : 'local';
        $viewerId = max(0, (int)($opts['viewer_id'] ?? 0));
        $county = trim((string)($opts['county'] ?? ''));
        $category = trim((string)($opts['category'] ?? ''));
        if ($category !== '' && !in_array($category, vayuma_vc_category_keys(), true)) $category = '';
        $role = strtolower(trim((string)($opts['role'] ?? '')));
        if ($role !== '' && !in_array($role, vayuma_role_keys(), true)) $role = '';
        $circleIds = array_values(array_filter(array_map('intval', (array)($opts['circle_ids'] ?? []))));
        $circleId = max(0, (int)($opts['circle_id'] ?? 0));
        $search = trim(mb_substr((string)($opts['search'] ?? ''), 0, 100));

        $where = [];
        $types = '';
        $params = [];
        if ($scope === 'local') {
            $or = ["p.visibility = 'nationwide'"];
            if ($circleIds) {
                $or[] = 'p.circle_id IN (' . implode(',', array_fill(0, count($circleIds), '?')) . ')';
                $types .= str_repeat('i', count($circleIds));
                foreach ($circleIds as $cid) $params[] = $cid;
            }
            if ($county !== '') {
                $or[] = 'c.county_name = ?';
                $types .= 's';
                $params[] = $county;
            }
            $where[] = '(' . implode(' OR ', $or) . ')';
        } elseif ($scope === 'following' && $viewerId > 0) {
            // "Following" tab: people I follow + my own posts (spec §3.1).
            $where[] = '(p.user_id = ? OR p.user_id IN (SELECT following_id FROM community_connections WHERE follower_id = ?))';
            $types .= 'ii';
            $params[] = $viewerId;
            $params[] = $viewerId;
        }
        if ($category !== '') { $where[] = 'p.category = ?'; $types .= 's'; $params[] = $category; }
        if ($role !== '') { $where[] = 'LOWER(COALESCE(u.role, \'farmer\')) = ?'; $types .= 's'; $params[] = $role; }
        if ($circleId > 0) { $where[] = 'p.circle_id = ?'; $types .= 'i'; $params[] = $circleId; }
        if ($search !== '') {
            $where[] = '(LOCATE(?, p.title) > 0 OR LOCATE(?, p.body) > 0)';
            $types .= 'ss';
            $params[] = $search;
            $params[] = $search;
        }
        $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

        $selectFull = "SELECT p.id, p.circle_id, p.user_id, p.kind, p.category, p.visibility, p.title, p.body,
                              p.is_pinned, p.created_at, c.name AS circle_name, c.county_name AS circle_county,
                              p.trade_commodity, p.trade_quantity, p.trade_price_kes, p.trade_window,
                              u.full_name AS author_name, u.role AS author_role, u.avatar_url AS author_avatar,
                              sp.organization_name AS author_org, sp.verification_status AS author_verified
                       FROM farmer_circle_posts p
                       INNER JOIN farmer_circles c ON c.id = p.circle_id
                       LEFT JOIN users u ON u.id = p.user_id
                       LEFT JOIN stakeholder_profiles sp ON sp.user_id = p.user_id";
        $selectLegacy = "SELECT p.id, p.circle_id, p.user_id, p.kind, 'field_reports' AS category, 'circle' AS visibility,
                                p.title, p.body, p.is_pinned, p.created_at, c.name AS circle_name, c.county_name AS circle_county,
                                NULL AS trade_commodity, NULL AS trade_quantity, NULL AS trade_price_kes, NULL AS trade_window,
                                u.full_name AS author_name, u.role AS author_role, NULL AS author_avatar,
                                NULL AS author_org, NULL AS author_verified
                         FROM farmer_circle_posts p
                         INNER JOIN farmer_circles c ON c.id = p.circle_id
                         LEFT JOIN users u ON u.id = p.user_id";

        foreach ([$selectFull, $selectLegacy] as $select) {
            try {
                $stmt = $conn->prepare($select . $whereSql . ' ORDER BY p.is_pinned DESC, p.created_at DESC LIMIT ' . $limit);
                if (!$stmt) continue;
                if ($types !== '') $stmt->bind_param($types, ...$params);
                $stmt->execute();
                $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $stmt->close();
                if (!is_array($rows)) return [];
                foreach ($rows as $i => $row) {
                    if (trim((string)($row['category'] ?? '')) === '') {
                        $rows[$i]['category'] = vayuma_vc_category_for_kind($row['kind'] ?? 'update');
                    }
                }
                return $rows;
            } catch (Throwable $e) {
                continue;
            }
        }
        return [];
    }
}

/** Presence lookup is limited to the member ids already visible to the viewer. */
if (!function_exists('vayuma_vc_presence_for_users')) {
    function vayuma_vc_presence_for_users(mysqli $conn, array $userIds): ?array
    {
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn($id) => $id > 0)));
        if (!$userIds) return [];
        try {
            $stmt = $conn->prepare(
                'SELECT user_id, TIMESTAMPDIFF(MINUTE, last_active_at, UTC_TIMESTAMP()) AS minutes_since
                 FROM community_presence
                 WHERE is_visible = 1 AND last_active_at IS NOT NULL
                   AND last_active_at >= UTC_TIMESTAMP() - INTERVAL 1 DAY
                   AND user_id IN (' . implode(',', array_fill(0, count($userIds), '?')) . ')'
            );
            if (!$stmt) return null;
            $stmt->bind_param(str_repeat('i', count($userIds)), ...$userIds);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC) ?: [];
            $stmt->close();
            $presence = [];
            foreach ($rows as $row) {
                $minutes = max(0, (int)($row['minutes_since'] ?? 0));
                $presence[(int)$row['user_id']] = $minutes <= 3 ? 'online' : ($minutes <= 30 ? 'recent' : 'away');
            }
            return $presence;
        } catch (Throwable $e) {
            return null;
        }
    }
}

/** Whether the signed-in user has chosen to share active status. */
if (!function_exists('vayuma_vc_presence_opted_in')) {
    function vayuma_vc_presence_opted_in(mysqli $conn, int $userId): ?bool
    {
        if ($userId < 1) return false;
        try {
            $stmt = $conn->prepare('SELECT is_visible FROM community_presence WHERE user_id = ? LIMIT 1');
            if (!$stmt) return null;
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            return is_array($row) && (int)($row['is_visible'] ?? 0) === 1;
        } catch (Throwable $e) {
            return null;
        }
    }
}

/** Update the viewer's own presence, respecting their explicit sharing choice. */
if (!function_exists('vayuma_vc_presence_touch')) {
    function vayuma_vc_presence_touch(mysqli $conn, int $userId, bool $visible): bool
    {
        if ($userId < 1) return false;
        try {
            $stmt = $conn->prepare(
                'INSERT INTO community_presence (user_id, last_active_at, is_visible)
                 VALUES (?, IF(? = 1, UTC_TIMESTAMP(), NULL), ?)
                 ON DUPLICATE KEY UPDATE
                   last_active_at = IF(VALUES(is_visible) = 1, UTC_TIMESTAMP(), NULL),
                   is_visible = VALUES(is_visible)'
            );
            if (!$stmt) return false;
            $visibleInt = $visible ? 1 : 0;
            $stmt->bind_param('iii', $userId, $visibleInt, $visibleInt);
            $ok = (bool)$stmt->execute();
            $stmt->close();
            return $ok;
        } catch (Throwable $e) {
            return false;
        }
    }
}

/** Match reaction access to the feed's local, all-counties, or following scope. */
if (!function_exists('vayuma_vc_can_view_post')) {
    function vayuma_vc_can_view_post(mysqli $conn, int $userId, int $postId, string $scope = 'local'): bool
    {
        if ($userId < 1 || $postId < 1) return false;
        if (!in_array($scope, ['local', 'all', 'following'], true)) $scope = 'local';
        try {
            $stmt = $conn->prepare(
                'SELECT p.user_id, p.visibility, c.county_name,
                        EXISTS(SELECT 1 FROM farmer_circle_members m WHERE m.circle_id = p.circle_id AND m.user_id = ?) AS is_member,
                        EXISTS(SELECT 1 FROM community_connections cc WHERE cc.follower_id = ? AND cc.following_id = p.user_id) AS is_following,
                        COALESCE(NULLIF(sp.county, \'\'),
                          (SELECT fl.county_name FROM farms f
                           INNER JOIN farm_locations fl ON fl.farm_id = f.id
                           WHERE f.user_id = ? ORDER BY f.id DESC LIMIT 1)) AS viewer_county
                 FROM farmer_circle_posts p
                 INNER JOIN farmer_circles c ON c.id = p.circle_id
                 LEFT JOIN stakeholder_profiles sp ON sp.user_id = ?
                 WHERE p.id = ? LIMIT 1'
            );
            if (!$stmt) return false;
            $stmt->bind_param('iiiii', $userId, $userId, $userId, $userId, $postId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!is_array($row)) return false;
            if ($scope === 'all') return true;
            if ($scope === 'following') {
                return (int)$row['user_id'] === $userId || (int)($row['is_following'] ?? 0) === 1;
            }
            if ((string)($row['visibility'] ?? '') === 'nationwide' || (int)($row['is_member'] ?? 0) === 1) return true;
            $circleCounty = trim((string)($row['county_name'] ?? ''));
            $viewerCounty = trim((string)($row['viewer_county'] ?? ''));
            return $circleCounty !== '' && $viewerCounty !== '' && strcasecmp($circleCounty, $viewerCounty) === 0;
        } catch (Throwable $e) {
            return false;
        }
    }
}

/** Aggregated reactions and the viewer's state, keyed by post and reaction type. */
if (!function_exists('vayuma_vc_reactions_for_posts')) {
    function vayuma_vc_reactions_for_posts(mysqli $conn, array $postIds, int $viewerId = 0): ?array
    {
        $postIds = array_values(array_unique(array_filter(array_map('intval', $postIds), static fn($id) => $id > 0)));
        if (!$postIds) return [];
        $types = ['like', 'support', 'insightful'];
        $summary = [];
        foreach ($postIds as $postId) {
            foreach ($types as $type) $summary[$postId][$type] = ['count' => 0, 'active' => false];
        }
        try {
            $stmt = $conn->prepare(
                'SELECT post_id, reaction_type, COUNT(*) AS reaction_count,
                        MAX(user_id = ?) AS viewer_active
                 FROM community_post_reactions
                 WHERE post_id IN (' . implode(',', array_fill(0, count($postIds), '?')) . ')
                 GROUP BY post_id, reaction_type'
            );
            if (!$stmt) return null;
            $params = array_merge([$viewerId], $postIds);
            $stmt->bind_param('i' . str_repeat('i', count($postIds)), ...$params);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC) ?: [];
            $stmt->close();
            foreach ($rows as $row) {
                $postId = (int)$row['post_id'];
                $type = (string)$row['reaction_type'];
                if (!isset($summary[$postId][$type])) continue;
                $summary[$postId][$type] = [
                    'count' => (int)$row['reaction_count'],
                    'active' => (int)$row['viewer_active'] === 1,
                ];
            }
            return $summary;
        } catch (Throwable $e) {
            return null;
        }
    }
}

/** Set a reaction to the requested state (safe to retry); returns its count or null on failure. */
if (!function_exists('vayuma_vc_set_reaction')) {
    function vayuma_vc_set_reaction(mysqli $conn, int $userId, int $postId, string $reactionType, bool $active, string $scope = 'local'): ?int
    {
        if (!in_array($reactionType, ['like', 'support', 'insightful'], true)
            || !vayuma_vc_can_view_post($conn, $userId, $postId, $scope)) return null;
        try {
            if ($active) {
                $stmt = $conn->prepare(
                    'INSERT IGNORE INTO community_post_reactions (post_id, user_id, reaction_type) VALUES (?, ?, ?)'
                );
            } else {
                $stmt = $conn->prepare(
                    'DELETE FROM community_post_reactions WHERE post_id = ? AND user_id = ? AND reaction_type = ?'
                );
            }
            if (!$stmt) return null;
            $stmt->bind_param('iis', $postId, $userId, $reactionType);
            $ok = (bool)$stmt->execute();
            $stmt->close();
            if (!$ok) return null;
            $count = $conn->prepare(
                'SELECT COUNT(*) AS n FROM community_post_reactions WHERE post_id = ? AND reaction_type = ?'
            );
            if (!$count) return null;
            $count->bind_param('is', $postId, $reactionType);
            $count->execute();
            $result = $count->get_result()->fetch_assoc();
            $count->close();
            return (int)($result['n'] ?? 0);
        } catch (Throwable $e) {
            return null;
        }
    }
}

/** Comments grouped by post id (parents first, replies nested by parent_id). */
if (!function_exists('vayuma_vc_comments_for_posts')) {
    function vayuma_vc_comments_for_posts(mysqli $conn, array $postIds): array
    {
        $postIds = array_values(array_filter(array_map('intval', $postIds)));
        if (!$postIds) return [];
        $rows = null;
        foreach ([
            'SELECT cm.id, cm.post_id, cm.user_id, cm.parent_id, cm.body, cm.created_at,
                    u.full_name AS author_name, u.role AS author_role, u.avatar_url AS author_avatar,
                    sp.verification_status AS author_verified, sp.organization_name AS author_org
             FROM farmer_circle_comments cm
             LEFT JOIN users u ON u.id = cm.user_id
             LEFT JOIN stakeholder_profiles sp ON sp.user_id = cm.user_id
             WHERE cm.post_id IN (' . implode(',', array_fill(0, count($postIds), '?')) . ')
             ORDER BY cm.created_at ASC',
            'SELECT cm.id, cm.post_id, cm.user_id, cm.parent_id, cm.body, cm.created_at,
                    u.full_name AS author_name, u.role AS author_role, NULL AS author_avatar,
                    NULL AS author_verified, NULL AS author_org
             FROM farmer_circle_comments cm
             LEFT JOIN users u ON u.id = cm.user_id
             WHERE cm.post_id IN (' . implode(',', array_fill(0, count($postIds), '?')) . ')
             ORDER BY cm.created_at ASC',
        ] as $sql) {
            try {
                $stmt = $conn->prepare($sql);
                if (!$stmt) continue;
                $stmt->bind_param(str_repeat('i', count($postIds)), ...$postIds);
                $stmt->execute();
                $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $stmt->close();
                break;
            } catch (Throwable $e) {
                $rows = null;
                continue;
            }
        }
        if (!is_array($rows)) return [];
            $grouped = [];
            foreach (is_array($rows) ? $rows : [] as $row) {
                $grouped[(int)$row['post_id']][] = $row;
            }
            return $grouped;
    }
}

/** Ids the viewer follows (empty pre-migration). */
if (!function_exists('vayuma_vc_following_ids')) {
    function vayuma_vc_following_ids(mysqli $conn, int $userId): array
    {
        if ($userId < 1) return [];
        try {
            $stmt = $conn->prepare('SELECT following_id FROM community_connections WHERE follower_id = ?');
            if (!$stmt) return [];
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
            return array_map(static fn($r) => (int)$r['following_id'], is_array($rows) ? $rows : []);
        } catch (Throwable $e) {
            return [];
        }
    }
}

/**
 * Member directory across the 19 roles. $opts: role (?string key),
 * county (?string), limit (int). Trust signals: post count, active
 * listings, follower count (best-effort zeros pre-migration).
 */
if (!function_exists('vayuma_vc_members')) {
    function vayuma_vc_members(mysqli $conn, array $opts = []): array
    {
        $limit = max(1, min(48, (int)($opts['limit'] ?? 24)));
        $role = strtolower(trim((string)($opts['role'] ?? '')));
        if ($role !== '' && !in_array($role, vayuma_role_keys(), true)) $role = '';
        $county = trim((string)($opts['county'] ?? ''));

        $where = ["COALESCE(NULLIF(LOWER(TRIM(sp.role)), ''), LOWER(TRIM(COALESCE(u.role, '')))) <> ''"];
        $types = '';
        $params = [];
        if ($role !== '') {
            $where[] = "COALESCE(NULLIF(LOWER(TRIM(sp.role)), ''), LOWER(TRIM(COALESCE(u.role, '')))) = ?";
            $types .= 's';
            $params[] = $role;
        }
        if ($county !== '') {
            $where[] = "COALESCE(sp.county, (SELECT fl.county_name FROM farms f INNER JOIN farm_locations fl ON fl.farm_id = f.id WHERE f.user_id = u.id ORDER BY f.id DESC LIMIT 1)) = ?";
            $types .= 's';
            $params[] = $county;
        }
        $sqlFull = "SELECT u.id AS user_id, u.full_name, u.role AS user_role, u.avatar_url AS avatar_url,
                       sp.role AS profile_role, sp.organization_name, sp.county AS profile_county,
                       sp.location, sp.service_area, sp.description, sp.capacity, sp.service_focus,
                       sp.verification_status, sp.license_number, sp.tags, sp.sub_county, sp.ward,
                       COALESCE(sp.county, (SELECT fl.county_name FROM farms f INNER JOIN farm_locations fl ON fl.farm_id = f.id WHERE f.user_id = u.id ORDER BY f.id DESC LIMIT 1)) AS member_county,
                       (SELECT COUNT(*) FROM farmer_circle_posts p WHERE p.user_id = u.id) AS posts_count,
                       (SELECT COUNT(*) FROM produce_listings pl WHERE pl.farmer_id = u.id AND pl.status = 'available') AS listings_count,
                       (SELECT COUNT(*) FROM farms f INNER JOIN farm_locations fl ON fl.farm_id = f.id WHERE f.user_id = u.id AND fl.latitude IS NOT NULL) AS gps_pins
                FROM users u
                LEFT JOIN stakeholder_profiles sp ON sp.user_id = u.id
                WHERE " . implode(' AND ', $where) . "
                ORDER BY (sp.verification_status = 'verified') DESC, u.full_name ASC
                LIMIT " . $limit;
        $sqlLegacy = "SELECT u.id AS user_id, u.full_name, u.role AS user_role, NULL AS avatar_url,
                       sp.role AS profile_role, sp.organization_name, sp.county AS profile_county,
                       sp.location, sp.service_area, sp.description, sp.capacity, sp.service_focus,
                       sp.verification_status, sp.license_number, NULL AS tags, NULL AS sub_county, NULL AS ward,
                       COALESCE(sp.county, (SELECT fl.county_name FROM farms f INNER JOIN farm_locations fl ON fl.farm_id = f.id WHERE f.user_id = u.id ORDER BY f.id DESC LIMIT 1)) AS member_county,
                       (SELECT COUNT(*) FROM farmer_circle_posts p WHERE p.user_id = u.id) AS posts_count,
                       (SELECT COUNT(*) FROM produce_listings pl WHERE pl.farmer_id = u.id AND pl.status = 'available') AS listings_count,
                       0 AS gps_pins
                FROM users u
                LEFT JOIN stakeholder_profiles sp ON sp.user_id = u.id
                WHERE " . implode(' AND ', $where) . "
                ORDER BY (sp.verification_status = 'verified') DESC, u.full_name ASC
                LIMIT " . $limit;
        $rows = null;
        foreach ([$sqlFull, $sqlLegacy] as $sql) {
            try {
                $stmt = $conn->prepare($sql);
                if (!$stmt) continue;
                if ($types !== '') $stmt->bind_param($types, ...$params);
                $stmt->execute();
                $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $stmt->close();
                break;
            } catch (Throwable $e) {
                $rows = null;
                continue;
            }
        }
        if (!is_array($rows)) return [];
        // Follower counts best-effort (table arrives with the migration).
        $followerCounts = [];
        try {
            $ids = array_map(static fn($r) => (int)$r['user_id'], $rows);
            if ($ids) {
                $cStmt = $conn->prepare('SELECT following_id, COUNT(*) AS n FROM community_connections WHERE following_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') GROUP BY following_id');
                if ($cStmt) {
                    $cStmt->bind_param(str_repeat('i', count($ids)), ...$ids);
                    $cStmt->execute();
                    foreach ($cStmt->get_result()->fetch_all(MYSQLI_ASSOC) ?: [] as $crow) {
                        $followerCounts[(int)$crow['following_id']] = (int)$crow['n'];
                    }
                    $cStmt->close();
                }
            }
        } catch (Throwable $e) {
            $followerCounts = [];
        }
        foreach ($rows as $i => $row) {
            $rows[$i]['followers_count'] = $followerCounts[(int)$row['user_id']] ?? 0;
            $rows[$i]['effective_role'] = trim((string)($row['profile_role'] ?? '')) !== ''
                ? strtolower(trim((string)$row['profile_role']))
                : strtolower(trim((string)($row['user_role'] ?? '')));
            $rows[$i]['display_name'] = trim((string)($row['organization_name'] ?? '')) !== ''
                ? (string)$row['organization_name']
                : (string)($row['full_name'] ?? '');
        }
        return $rows;
    }
}

/** Toggle a follow connection. Returns true when now following. */
if (!function_exists('vayuma_vc_toggle_follow')) {
    function vayuma_vc_toggle_follow(mysqli $conn, int $followerId, int $followingId): bool
    {
        if ($followerId < 1 || $followingId < 1 || $followerId === $followingId) return false;
        try {
            $stmt = $conn->prepare('SELECT 1 FROM community_connections WHERE follower_id = ? AND following_id = ? LIMIT 1');
            if (!$stmt) return false;
            $stmt->bind_param('ii', $followerId, $followingId);
            $stmt->execute();
            $exists = $stmt->get_result()->fetch_assoc() !== null;
            $stmt->close();
            if ($exists) {
                $del = $conn->prepare('DELETE FROM community_connections WHERE follower_id = ? AND following_id = ?');
                if (!$del) return false;
                $del->bind_param('ii', $followerId, $followingId);
                $ok = (bool)$del->execute();
                $del->close();
                return !$ok;
            }
            $ins = $conn->prepare('INSERT IGNORE INTO community_connections (follower_id, following_id) VALUES (?, ?)');
            if (!$ins) return false;
            $ins->bind_param('ii', $followerId, $followingId);
            $ok = (bool)$ins->execute();
            $ins->close();
            return $ok;
        } catch (Throwable $e) {
            return false;
        }
    }
}

/** Add a comment (parent_id 0 = top-level). Replies nest one level. */
if (!function_exists('vayuma_vc_add_comment')) {
    function vayuma_vc_add_comment(mysqli $conn, int $userId, int $postId, int $parentId, string $body): bool
    {
        $body = trim($body);
        if ($userId < 1 || $postId < 1 || $body === '') return false;
        try {
            $check = $conn->prepare('SELECT 1 FROM farmer_circle_posts WHERE id = ? LIMIT 1');
            if (!$check) return false;
            $check->bind_param('i', $postId);
            $check->execute();
            $postOk = $check->get_result()->fetch_assoc() !== null;
            $check->close();
            if (!$postOk) return false;
            if ($parentId > 0) {
                $pStmt = $conn->prepare('SELECT post_id FROM farmer_circle_comments WHERE id = ? LIMIT 1');
                if (!$pStmt) return false;
                $pStmt->bind_param('i', $parentId);
                $pStmt->execute();
                $pRow = $pStmt->get_result()->fetch_assoc();
                $pStmt->close();
                if (!is_array($pRow) || (int)$pRow['post_id'] !== $postId) return false;
            }
            if ($parentId > 0) {
                $stmt = $conn->prepare('INSERT INTO farmer_circle_comments (post_id, user_id, parent_id, body) VALUES (?, ?, ?, ?)');
                if (!$stmt) return false;
                $stmt->bind_param('iiis', $postId, $userId, $parentId, $body);
            } else {
                $stmt = $conn->prepare('INSERT INTO farmer_circle_comments (post_id, user_id, body) VALUES (?, ?, ?)');
                if (!$stmt) return false;
                $stmt->bind_param('iis', $postId, $userId, $body);
            }
            $ok = (bool)$stmt->execute();
            $stmt->close();
            return $ok;
        } catch (Throwable $e) {
            return false;
        }
    }
}

/** Send a direct inquiry/request to another member (optionally tied to a post). */
if (!function_exists('vayuma_vc_send_inquiry')) {
    function vayuma_vc_send_inquiry(mysqli $conn, int $fromId, int $toId, int $postId, string $subject, string $message): bool
    {
        $subject = mb_substr(trim($subject), 0, 160);
        $message = mb_substr(trim($message), 0, 2000);
        if ($fromId < 1 || $toId < 1 || $fromId === $toId || $subject === '' || $message === '') return false;
        try {
            if ($postId > 0) {
                $stmt = $conn->prepare('INSERT INTO community_inquiries (from_user_id, to_user_id, post_id, subject, message) VALUES (?, ?, ?, ?, ?)');
                if (!$stmt) return false;
                $stmt->bind_param('iiiss', $fromId, $toId, $postId, $subject, $message);
            } else {
                $stmt = $conn->prepare('INSERT INTO community_inquiries (from_user_id, to_user_id, subject, message) VALUES (?, ?, ?, ?)');
                if (!$stmt) return false;
                $stmt->bind_param('iiss', $fromId, $toId, $subject, $message);
            }
            $ok = (bool)$stmt->execute();
            $newId = $ok ? (int)$conn->insert_id : 0;
            $stmt->close();
            if ($ok && $newId > 0) {
                // Async notification (best-effort; the inbox row is the record).
                try {
                    require_once __DIR__ . '/farm_notifications.php';
                    if (function_exists('vayuma_notification_push')) {
                        vayuma_notification_push($conn, $toId, 'community_inquiry',
                            'New inquiry: ' . $subject, mb_substr($message, 0, 180), 'vc_inquiry_' . $newId);
                    }
                } catch (Throwable $e) {
                    // Notifications pending — the inquiry itself persisted.
                }
            }
            return $ok;
        } catch (Throwable $e) {
            return false;
        }
    }
}

/** Neutral role pill (accent discipline: saturated color is for actions). */
if (!function_exists('vayuma_vc_render_role_pill')) {
    function vayuma_vc_render_role_pill(?string $role, ?string $lang = null): string
    {
        $label = vayuma_role_label($role, $lang);
        if ($label === '') return '';
        return '<span class="vc-role-pill vc-flair vc-flair--' . vayuma_vc_h((string)($role ?? '')) . '">' . vayuma_vc_h($label) . '</span>';
    }
}

/**
 * Member card: identity + role pill + verification, bio, coverage/capacity,
 * trust signals, follow + role-appropriate inquiry actions. Never clipped.
 */
if (!function_exists('vayuma_vc_render_member_card')) {
    function vayuma_vc_render_member_card(array $m, ?string $lang = null, int $viewerId = 0, array $followingIds = [], bool $setupComplete = false, string $csrfField = ''): string
    {
        $h = 'vayuma_vc_h';
        $uid = (int)($m['user_id'] ?? 0);
        $name = trim((string)($m['display_name'] ?? $m['full_name'] ?? ''));
        if ($name === '') $name = 'Member';
        $roleKey = (string)($m['effective_role'] ?? '');
        $initials = '';
        foreach (array_slice(preg_split('/\s+/', $name) ?: [], 0, 2) as $part) {
            $initials .= mb_strtoupper(mb_substr($part, 0, 1));
        }
        $verified = (string)($m['verification_status'] ?? '') === 'verified';
        $licensed = $verified && vayuma_role_is_licensed($roleKey);
        $verifLabel = $licensed ? vayuma_vc_tr('fd_vc_licensed', $lang)
            : ($verified ? vayuma_vc_tr('fd_vc_verified', $lang) : vayuma_vc_tr('fd_vc_pending', $lang));
        $bio = trim((string)($m['description'] ?? ''));
        if ($bio === '') $bio = trim((string)($m['service_focus'] ?? ''));
        $placeBits = array_values(array_filter([
            trim((string)($m['member_county'] ?? ($m['profile_county'] ?? ''))),
            trim((string)($m['location'] ?? '')),
            trim((string)($m['service_area'] ?? '')),
        ], static fn($v) => $v !== ''));
        $capacity = trim((string)($m['capacity'] ?? ''));
        $focus = trim((string)($m['service_focus'] ?? ''));
        $trust = [];
        $trust[] = vayuma_vc_tr('fd_vc_posts_n', $lang, (int)($m['posts_count'] ?? 0));
        if ((int)($m['listings_count'] ?? 0) > 0) $trust[] = vayuma_vc_tr('fd_vc_listings_n', $lang, (int)$m['listings_count']);
        if ((int)($m['followers_count'] ?? 0) > 0) $trust[] = vayuma_vc_tr('fd_vc_followers_n', $lang, (int)$m['followers_count']);

        $gpsVerified = (int)($m['gps_pins'] ?? 0) > 0
            || trim((string)($m['ward'] ?? '')) !== '' || trim((string)($m['sub_county'] ?? '')) !== '';
        $html = '<article class="vc-member" data-vc-member="' . $uid . '">'
            . '<div class="vc-member__head">' . vayuma_media_avatar_html($uid, $m['avatar_url'] ?? null, $name, $viewerId, 'vc-member__avatar')
            . '<div class="vc-member__id"><strong class="vc-member__name">'
            . ($uid > 0 ? '<a href="profile.php?id=' . $uid . '" data-vc-profile-trigger data-profile-name="' . $h($name)
                . '" data-profile-role="' . $h(vayuma_role_label($roleKey, $lang))
                . '" data-profile-bio="' . $h($bio)
                . '" data-profile-location="' . $h(implode(' · ', $placeBits))
                . '" data-profile-posts="' . (int)($m['posts_count'] ?? 0) . '">' . $h($name) . '</a>' : $h($name)) . '</strong>'
            . '<span class="vc-member__badges">' . vayuma_vc_render_role_pill($roleKey, $lang)
            . '<span class="vc-verif-pill' . ($verified ? ' is-verified' : '') . '">' . $h($verifLabel) . '</span>'
            . ($gpsVerified ? '<span class="vc-verif-pill is-verified">' . $h(vayuma_vc_tr('fd_vc_gps_verified', $lang)) . '</span>' : '')
            . '</span></div></div>';
        if ($bio !== '') $html .= '<p class="vc-member__bio">' . $h(mb_substr($bio, 0, 280)) . '</p>';
        if ($placeBits) $html .= '<p class="vc-member__meta">' . $h(implode(' · ', $placeBits)) . '</p>';
        if ($capacity !== '') $html .= '<p class="vc-member__meta"><span>' . $h(vayuma_vc_tr('fd_vc_capacity', $lang)) . ':</span> ' . $h($capacity) . '</p>';
        if ($focus !== '' && $focus !== $bio) $html .= '<p class="vc-member__meta"><span>' . $h(vayuma_vc_tr('fd_vc_focus', $lang)) . ':</span> ' . $h($focus) . '</p>';
        $tags = trim((string)($m['tags'] ?? ''));
        if ($tags !== '') $html .= '<p class="vc-member__meta vc-member__tags">' . $h($tags) . '</p>';
        $html .= '<p class="vc-member__trust tnum">' . $h(implode(' · ', $trust)) . '</p>';

        if ($uid > 0 && $viewerId > 0 && $uid !== $viewerId) {
            $isFollowing = in_array($uid, $followingIds, true);
            $html .= '<div class="vc-member__actions">'
                . '<form method="post" action="farmer_community.php" data-field-action="community_follow">' . $csrfField
                . '<input type="hidden" name="comm_action" value="follow_toggle">'
                . '<input type="hidden" name="target_user_id" value="' . $uid . '">'
                . '<button type="submit" data-vc-follow-toggle aria-pressed="' . ($isFollowing ? 'true' : 'false') . '" data-follow-alt="' . $h($isFollowing ? vayuma_vc_tr('fd_vc_follow', $lang) : vayuma_vc_tr('fd_vc_unfollow', $lang)) . '" class="va-btn ' . ($isFollowing ? 'va-btn--outline' : 'va-btn--primary') . ' va-btn--sm">'
                . $h($isFollowing ? vayuma_vc_tr('fd_vc_unfollow', $lang) : vayuma_vc_tr('fd_vc_follow', $lang)) . '</button></form>';
            if ($setupComplete) {
                $html .= '<details class="vc-inquiry"><summary class="va-btn va-btn--outline va-btn--sm">' . $h(vayuma_role_inquiry_cta($roleKey, $lang)) . '</summary>'
                    . '<form method="post" action="farmer_community.php" class="comm-form" data-field-action="community_inquiry">'
                    . $csrfField
                    . '<input type="hidden" name="comm_action" value="inquiry">'
                    . '<input type="hidden" name="target_user_id" value="' . $uid . '">'
                    . '<label>' . $h(vayuma_vc_tr('fd_vc_inquiry_subject', $lang)) . '<input type="text" name="subject" maxlength="160" required class="vy-input"></label>'
                    . '<label>' . $h(vayuma_vc_tr('fd_vc_inquiry_message', $lang)) . '<textarea name="message" rows="3" maxlength="2000" required class="vy-input" placeholder="' . $h(vayuma_vc_tr('fd_vc_inquiry_ph', $lang)) . '"></textarea></label>'
                    . '<button type="submit" class="va-btn va-btn--primary va-btn--sm">' . $h(vayuma_vc_tr('fd_vc_inquiry', $lang)) . '</button>'
                    . '</form></details>';
            }
            $html .= '</div>';
        } elseif ($uid === $viewerId && $viewerId > 0) {
            $html .= '<p class="vc-member__you">' . $h(vayuma_vc_tr('fd_vc_you', $lang)) . '</p>';
        }
        return $html . '</article>';
    }
}

/** Post media grouped by post id (best-effort [] pre-migration). */
if (!function_exists('vayuma_vc_media_for_posts')) {
    function vayuma_vc_media_for_posts(mysqli $conn, array $postIds): array
    {
        $postIds = array_values(array_filter(array_map('intval', $postIds)));
        if (!$postIds) return [];
        try {
            $stmt = $conn->prepare(
                'SELECT id, post_id, user_id, url, width, height FROM community_post_media
                 WHERE post_id IN (' . implode(',', array_fill(0, count($postIds), '?')) . ')
                 ORDER BY created_at ASC, id ASC'
            );
            if (!$stmt) return [];
            $stmt->bind_param(str_repeat('i', count($postIds)), ...$postIds);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC) ?: [];
            $stmt->close();
            $grouped = [];
            foreach ($rows as $row) $grouped[(int)$row['post_id']][] = $row;
            return $grouped;
        } catch (Throwable $e) {
            return [];
        }
    }
}

/** Link up to 3 of the author's still-unattached uploads to a new post. */
if (!function_exists('vayuma_vc_attach_media')) {
    function vayuma_vc_attach_media(mysqli $conn, int $postId, int $userId, array $mediaIds): int
    {
        $mediaIds = array_values(array_unique(array_filter(array_map('intval', $mediaIds))));
        if ($postId < 1 || $userId < 1 || !$mediaIds) return 0;
        $mediaIds = array_slice($mediaIds, 0, 3);
        try {
            $stmt = $conn->prepare(
                'UPDATE community_post_media SET post_id = ? WHERE id IN (' . implode(',', array_fill(0, count($mediaIds), '?')) . ')
                 AND user_id = ? AND post_id IS NULL'
            );
            if (!$stmt) return 0;
            $bindParams = array_merge([$postId], $mediaIds, [$userId]);
            $stmt->bind_param('i' . str_repeat('i', count($mediaIds)) . 'i', ...$bindParams);
            $stmt->execute();
            $n = (int)$stmt->affected_rows;
            $stmt->close();
            return $n;
        } catch (Throwable $e) {
            return 0;
        }
    }
}

/** Verified extension officers, vets and buyers get a highlight in threads. */
if (!function_exists('vayuma_vc_is_highlight_role')) {
    function vayuma_vc_is_highlight_role(?string $role, $verifiedStatus): bool
    {
        return (string)$verifiedStatus === 'verified'
            && in_array(strtolower(trim((string)$role)), ['extension_officer', 'veterinary_officer', 'buyer'], true);
    }
}

/**
 * Verification tiers for a member (spec §2): account verified, GPS
 * verified (pinned farm GPS or ward-level stakeholder location), and
 * licensed/accredited (regulated roles once account-verified).
 */
if (!function_exists('vayuma_vc_verification_tiers')) {
    function vayuma_vc_verification_tiers(mysqli $conn, int $userId, ?string $roleKey, $verifiedStatus): array
    {
        $account = (string)$verifiedStatus === 'verified';
        $gps = false;
        if ($userId > 0) {
            try {
                $stmt = $conn->prepare('SELECT 1 FROM farms f INNER JOIN farm_locations fl ON fl.farm_id = f.id WHERE f.user_id = ? AND fl.latitude IS NOT NULL LIMIT 1');
                if ($stmt) {
                    $stmt->bind_param('i', $userId);
                    $stmt->execute();
                    $gps = $stmt->get_result()->fetch_assoc() !== null;
                    $stmt->close();
                }
            } catch (Throwable $e) { $gps = false; }
            if (!$gps) {
                foreach ([
                    'SELECT county, location, sub_county, ward FROM stakeholder_profiles WHERE user_id = ? LIMIT 1',
                    'SELECT county, location FROM stakeholder_profiles WHERE user_id = ? LIMIT 1',
                ] as $sql) {
                    try {
                        $stmt = $conn->prepare($sql);
                        if (!$stmt) continue;
                        $stmt->bind_param('i', $userId);
                        $stmt->execute();
                        $row = $stmt->get_result()->fetch_assoc() ?: [];
                        $stmt->close();
                        $gps = trim((string)($row['county'] ?? '')) !== ''
                            && (trim((string)($row['ward'] ?? '')) !== '' || trim((string)($row['sub_county'] ?? '')) !== '' || trim((string)($row['location'] ?? '')) !== '');
                        break;
                    } catch (Throwable $e) {
                        continue;
                    }
                }
            }
        }
        return [
            'account' => $account,
            'gps' => $gps,
            'licensed' => $account && vayuma_role_is_licensed($roleKey),
        ];
    }
}

/**
 * Public profile bundle for profile.php?id=… (best-effort nulls). Includes
 * follower/following/post counts and the verification tiers.
 */
if (!function_exists('vayuma_vc_public_profile')) {
    function vayuma_vc_public_profile(mysqli $conn, int $userId): ?array
    {
        if ($userId < 1) return null;
        $user = null;
        try {
            $stmt = $conn->prepare('SELECT id, full_name, role, avatar_url FROM users WHERE id = ? LIMIT 1');
            if (!$stmt) return null;
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $user = $stmt->get_result()->fetch_assoc() ?: null;
            $stmt->close();
        } catch (Throwable $e) {
            return null;
        }
        if (!is_array($user)) return null;

        $profile = [];
        foreach ([
            'SELECT role AS profile_role, organization_name, organization_type, county, sub_county, ward, location, service_area, description, capacity, service_focus, tags, license_number, verification_status, profile_completed FROM stakeholder_profiles WHERE user_id = ? LIMIT 1',
            'SELECT role AS profile_role, organization_name, organization_type, county, location, service_area, description, capacity, service_focus, license_number, verification_status, profile_completed FROM stakeholder_profiles WHERE user_id = ? LIMIT 1',
        ] as $sql) {
            try {
                $stmt = $conn->prepare($sql);
                if (!$stmt) continue;
                $stmt->bind_param('i', $userId);
                $stmt->execute();
                $profile = $stmt->get_result()->fetch_assoc() ?: [];
                $stmt->close();
                break;
            } catch (Throwable $e) {
                $profile = [];
                continue;
            }
        }

        $counts = ['followers' => 0, 'following' => 0, 'posts' => 0];
        try {
            $stmt = $conn->prepare('SELECT (SELECT COUNT(*) FROM community_connections WHERE following_id = ?) AS followers, (SELECT COUNT(*) FROM community_connections WHERE follower_id = ?) AS following, (SELECT COUNT(*) FROM farmer_circle_posts WHERE user_id = ?) AS posts');
            if ($stmt) {
                $stmt->bind_param('iii', $userId, $userId, $userId);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc() ?: [];
                $stmt->close();
                $counts = [
                    'followers' => (int)($row['followers'] ?? 0),
                    'following' => (int)($row['following'] ?? 0),
                    'posts' => (int)($row['posts'] ?? 0),
                ];
            }
        } catch (Throwable $e) {
            // counts stay zero pre-migration
        }

        $roleKey = trim((string)($profile['profile_role'] ?? '')) !== ''
            ? strtolower(trim((string)$profile['profile_role']))
            : strtolower(trim((string)($user['role'] ?? '')));
        $org = trim((string)($profile['organization_name'] ?? ''));
        return [
            'user_id' => $userId,
            'full_name' => (string)($user['full_name'] ?? ''),
            'display_name' => $org !== '' ? $org : (string)($user['full_name'] ?? ''),
            'role' => $roleKey,
            'avatar_url' => $user['avatar_url'] ?? null,
            'profile' => $profile,
            'counts' => $counts,
            'tiers' => vayuma_vc_verification_tiers($conn, $userId, $roleKey, $profile['verification_status'] ?? null),
        ];
    }
}

/** Inquiries received by a member (inbox), newest first. */
if (!function_exists('vayuma_vc_inquiries_for')) {
    function vayuma_vc_inquiries_for(mysqli $conn, int $userId, int $limit = 50): array
    {
        if ($userId < 1) return [];
        $limit = max(1, min(100, $limit));
        try {
            $stmt = $conn->prepare(
                'SELECT i.id, i.from_user_id, i.post_id, i.subject, i.message, i.status, i.created_at,
                        u.full_name AS sender_name, u.role AS sender_role, u.avatar_url AS sender_avatar
                 FROM community_inquiries i
                 LEFT JOIN users u ON u.id = i.from_user_id
                 WHERE i.to_user_id = ?
                 ORDER BY i.created_at DESC LIMIT ' . $limit
            );
            if (!$stmt) return [];
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC) ?: [];
            $stmt->close();
            return $rows;
        } catch (Throwable $e) {
            return [];
        }
    }
}

/** Set an inquiry's status (recipient only): sent|replied|closed. */
if (!function_exists('vayuma_vc_set_inquiry_status')) {
    function vayuma_vc_set_inquiry_status(mysqli $conn, int $inquiryId, int $toUserId, string $status): bool
    {
        if ($inquiryId < 1 || $toUserId < 1 || !in_array($status, ['sent', 'replied', 'closed'], true)) return false;
        try {
            $stmt = $conn->prepare('UPDATE community_inquiries SET status = ? WHERE id = ? AND to_user_id = ?');
            if (!$stmt) return false;
            $stmt->bind_param('sii', $status, $inquiryId, $toUserId);
            $ok = $stmt->execute();
            $stmt->close();
            return $ok;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** Whether farmer_circles.description exists (2026_12_circle_descriptions.sql). */
    function vayuma_vc_circle_has_description(mysqli $conn): bool
    {
        try {
            $stmt = $conn->prepare("SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE table_schema = DATABASE() AND table_name = 'farmer_circles' AND column_name = 'description' LIMIT 1");
            if (!$stmt) return false;
            $stmt->execute();
            $found = $stmt->get_result()->fetch_assoc() !== null;
            $stmt->close();
            return $found;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Circle directory for Browse / Join: every circle with member/post
     * counts, latest activity and the viewer's joined state. [] when the
     * community tables are unavailable (page degrades to an honest notice).
     */
    function vayuma_vc_circle_membership_columns(mysqli $conn): array
    {
        static $cache = null;
        if (is_array($cache)) return $cache;
        $cache = ['mode' => false, 'creator' => false];
        try {
            $res = $conn->query("SHOW COLUMNS FROM farmer_circles LIKE 'membership_mode'");
            if ($res) { $cache['mode'] = $res->num_rows > 0; $res->close(); }
            $res = $conn->query("SHOW COLUMNS FROM farmer_circles LIKE 'created_by'");
            if ($res) { $cache['creator'] = $res->num_rows > 0; $res->close(); }
        } catch (Throwable $e) {
            $cache = ['mode' => false, 'creator' => false];
        }
        return $cache;
    }

    function vayuma_vc_all_circles(mysqli $conn, int $userId): array
    {
        try {
            $descCol = vayuma_vc_circle_has_description($conn) ? ', c.description AS description' : ', NULL AS description';
            // Membership mode + creator (2026_12_circle_membership.sql): only
            // selected when the migration has run, so cards degrade honestly.
            $memCols = vayuma_vc_circle_membership_columns($conn);
            $modeCol = $memCols['mode'] ? ', c.membership_mode AS membership_mode' : ", 'open' AS membership_mode";
            $creatorCol = $memCols['creator'] ? ', c.created_by AS created_by, cu.full_name AS creator_name' : ', NULL AS created_by, NULL AS creator_name';
            $creatorJoin = $memCols['creator'] ? ' LEFT JOIN users cu ON cu.id = c.created_by' : '';
            $sql = "SELECT c.id, c.county_name, c.enterprise_key, c.enterprise_label, c.name" . $descCol . $modeCol . $creatorCol . ",
                    (SELECT COUNT(*) FROM farmer_circle_members m WHERE m.circle_id = c.id) AS member_count,
                    (SELECT COUNT(*) FROM farmer_circle_posts p WHERE p.circle_id = c.id) AS post_count,
                    (SELECT MAX(p.created_at) FROM farmer_circle_posts p WHERE p.circle_id = c.id) AS last_activity,
                    EXISTS(SELECT 1 FROM farmer_circle_members jm WHERE jm.circle_id = c.id AND jm.user_id = ?) AS joined
                    FROM farmer_circles c" . $creatorJoin . " ORDER BY c.county_name ASC, c.name ASC LIMIT 100";
            $stmt = $conn->prepare($sql);
            if (!$stmt) return [];
            $stmt->bind_param('i', $userId);
            if (!$stmt->execute()) { $stmt->close(); return []; }
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC) ?: [];
            $stmt->close();
            return $rows;
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Create a circle (county + focus is unique in the schema): on a
     * duplicate county/focus pair the existing circle is returned with
     * created=false so the caller can join it instead of erroring. The
     * creator is added as a member immediately. Null on failure.
     */
    function vayuma_vc_create_circle(mysqli $conn, int $userId, string $name, string $county, string $focusKey, string $focusLabel, string $description, string $membershipMode = 'open'): ?array
    {
        if ($userId < 1 || $name === '' || $county === '') return null;
        if (!in_array($membershipMode, ['open', 'role', 'approval'], true)) $membershipMode = 'open';
        try {
            $id = 0;
            $created = true;
            try {
                // Optional columns are only written when the migration has
                // run (feature-detected), so create works on any schema state.
                $memCols = vayuma_vc_circle_membership_columns($conn);
                $cols = 'county_name, enterprise_key, enterprise_label, name';
                $marks = '?,?,?,?';
                $types = 'ssss';
                $vals = [$county, $focusKey, $focusLabel, $name];
                if ($description !== '' && vayuma_vc_circle_has_description($conn)) {
                    $cols .= ', description'; $marks .= ',?'; $types .= 's'; $vals[] = $description;
                }
                if ($memCols['mode']) { $cols .= ', membership_mode'; $marks .= ',?'; $types .= 's'; $vals[] = $membershipMode; }
                if ($memCols['creator']) { $cols .= ', created_by'; $marks .= ',?'; $types .= 'i'; $vals[] = $userId; }
                $stmt = $conn->prepare('INSERT INTO farmer_circles (' . $cols . ') VALUES (' . $marks . ')');
                if ($stmt) { $stmt->bind_param($types, ...$vals); $stmt->execute(); $id = (int)$conn->insert_id; $stmt->close(); }
            } catch (Throwable $e) {
                $created = false; // most likely: duplicate county + focus pair
            }
            if ($id < 1) {
                $created = false;
                $sel = $conn->prepare('SELECT id FROM farmer_circles WHERE county_name = ? AND enterprise_key = ? LIMIT 1');
                if (!$sel) return null;
                $sel->bind_param('ss', $county, $focusKey);
                if (!$sel->execute()) { $sel->close(); return null; }
                $id = (int)($sel->get_result()->fetch_assoc()['id'] ?? 0);
                $sel->close();
            }
            if ($id < 1) return null;
            $join = $conn->prepare('INSERT IGNORE INTO farmer_circle_members (circle_id, user_id) VALUES (?,?)');
            if ($join) { $join->bind_param('ii', $id, $userId); $join->execute(); $join->close(); }
            return ['id' => $id, 'created' => $created];
        } catch (Throwable $e) {
            error_log('VAYUMA circle create unavailable: ' . $e->getMessage());
            return null;
        }
    }
}


/**
 * Reddit-style post votes (+1 / -1). Aggregated scores per post plus the
 * viewer's own vote. Returns [postId => ['score'=>int,'mine'=>?int]] — empty
 * array when the community_post_votes migration has not been applied yet.
 */
function vayuma_vc_votes_for_posts(mysqli $conn, array $postIds, int $viewerId = 0): array
{
    $ids = array_values(array_filter(array_map('intval', $postIds), static fn($id) => $id > 0));
    if (!$ids) return [];
    try {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $conn->prepare("SELECT post_id, SUM(value) AS score FROM community_post_votes WHERE post_id IN ($in) GROUP BY post_id");
        if (!$stmt) return [];
        $stmt->bind_param(str_repeat('i', count($ids)), ...$ids);
        $stmt->execute();
        $out = [];
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $out[(int)$row['post_id']] = ['score' => (int)$row['score'], 'mine' => null];
        }
        $stmt->close();
        if ($viewerId > 0) {
            $stmt = $conn->prepare("SELECT post_id, value FROM community_post_votes WHERE user_id = ? AND post_id IN ($in)");
            if ($stmt) {
                $all = array_merge([$viewerId], $ids);
                $stmt->bind_param('i' . str_repeat('i', count($ids)), ...$all);
                $stmt->execute();
                foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
                    $pid = (int)$row['post_id'];
                    if (!isset($out[$pid])) $out[$pid] = ['score' => 0, 'mine' => null];
                    $out[$pid]['mine'] = (int)$row['value'];
                }
                $stmt->close();
            }
        }
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Cast, change or retract a vote. $value: 1 upvote, -1 downvote, 0 retract.
 * Returns the new score for the post, or null when unavailable.
 */
function vayuma_vc_set_vote(mysqli $conn, int $userId, int $postId, int $value): ?int
{
    if ($userId < 1 || $postId < 1 || !in_array($value, [-1, 0, 1], true)) return null;
    try {
        if ($value === 0) {
            $stmt = $conn->prepare('DELETE FROM community_post_votes WHERE post_id = ? AND user_id = ?');
        } else {
            $stmt = $conn->prepare('INSERT INTO community_post_votes (post_id, user_id, value) VALUES (?,?,?) ON DUPLICATE KEY UPDATE value = VALUES(value)');
        }
        if (!$stmt) return null;
        if ($value === 0) {
            $stmt->bind_param('ii', $postId, $userId);
        } else {
            $stmt->bind_param('iii', $postId, $userId, $value);
        }
        $stmt->execute();
        $stmt->close();
        $stmt = $conn->prepare('SELECT COALESCE(SUM(value), 0) AS score FROM community_post_votes WHERE post_id = ?');
        if (!$stmt) return null;
        $stmt->bind_param('i', $postId);
        $stmt->execute();
        $score = (int)($stmt->get_result()->fetch_assoc()['score'] ?? 0);
        $stmt->close();
        return $score;
    } catch (Throwable $e) {
        return null;
    }
}
