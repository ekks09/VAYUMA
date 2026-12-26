<?php
/**
 * VAYUMA — Reddit-style community feed data layer and card renderer.
 *
 * 2026-12-10 rebuild: the Farmer Community page is a pure mobile feed of
 * text posts and single images. This library renders the exact card anatomy:
 *
 *   [1] metadata row   topic badge · @author · relative time
 *   [2] content row    bold title (optional) + body 15px / line-height 1.45
 *   [3] media row      full-width rounded image (12px radius, cover crop)
 *   [4] action footer  horizontal flex: [vote pill] [comment pill] [share]
 *
 * No circles, no group orders, no machinery sharing, no trade fields.
 *
 * Schema alignment (2026-12-24 bug fix): this library originally targeted a
 * first-draft schema — community_posts(user_id, sub_topic),
 * community_votes(user_id, post_id, vote_type) — that never shipped. The
 * live schema (database/migrations/community/001_core.sql, rebuilt by
 * 2026_12_14_full_rebuild.sql) is community_posts(author_id → profiles,
 * circle_slug, flair), community_comments(author_id, parent_id), the
 * profile-keyed legacy community_votes(profile_id, target_type, target_id,
 * vote), and the decoupled 020 tables keyed by users.id + post_key
 * (community_post_votes) with community_post_metrics as the authoritative
 * counter store. Every query below now speaks that schema — the same one
 * api/community/create_post.php and vote.php write — so a vote cast through
 * this layer is visible in the live feed and vice versa. The card markup
 * (vc-* classes / data-vc-* hooks) is unchanged.
 *
 * Parameter convention after the alignment: post/comment authors are
 * community_profiles.id (callers resolve it from users.id via
 * vayuma_cm_profile()); votes are keyed by users.id, exactly as vote.php.
 */

if (!defined('VAYUMA_CR_PAGE_LIMIT')) {
    define('VAYUMA_CR_PAGE_LIMIT', 15);
}

if (!function_exists('vayuma_cr_topics')) {
    /** Feed sub-topics (stored with the r/ prefix). */
    function vayuma_cr_topics(): array
    {
        return ['r/Maize', 'r/Dairy', 'r/Pests', 'r/Soil', 'r/General', 'r/Weather'];
    }
}

if (!function_exists('vayuma_cr_sort_key')) {
    /** Sanitise the sort selector: hot (default) or new. */
    function vayuma_cr_sort_key(string $sort): string
    {
        return $sort === 'new' ? 'new' : 'hot';
    }
}

if (!function_exists('vayuma_cr_topic_key')) {
    /** Sanitise the topic filter: all (default) or one of the sub-topics. */
    function vayuma_cr_topic_key(string $topic): string
    {
        return in_array($topic, vayuma_cr_topics(), true) ? $topic : 'all';
    }
}

if (!function_exists('vayuma_cr_relative_time')) {
    /** '2h ago' style relative timestamp for the metadata row. */
    function vayuma_cr_relative_time(string $timestamp): string
    {
        $then = strtotime($timestamp);
        if ($then === false) {
            return '';
        }
        $delta = max(0, time() - $then);
        if ($delta < 60) {
            return 'just now';
        }
        if ($delta < 3600) {
            return (string)intdiv($delta, 60) . 'm ago';
        }
        if ($delta < 86400) {
            return (string)intdiv($delta, 3600) . 'h ago';
        }
        return (string)intdiv($delta, 86400) . 'd ago';
    }
}

if (!function_exists('vayuma_cr_post_key')) {
    /** Deterministic decoupled key of a farmer post (matches vote.php/Feed.php). */
    function vayuma_cr_post_key(int $postId): string
    {
        return sprintf('%016x', max(0, $postId));
    }
}

if (!function_exists('vayuma_cr_table_exists')) {
    /** Optional-table probe (same contract as vayuma_cm_table_exists). */
    function vayuma_cr_table_exists($conn, string $name): bool
    {
        static $cache = [];
        if (isset($cache[$name])) {
            return $cache[$name];
        }
        try {
            $stmt = $conn->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1');
            if (!$stmt) {
                return $cache[$name] = false;
            }
            $stmt->bind_param('s', $name);
            $stmt->execute();
            $res = $stmt->get_result();
            $row = $res ? $res->fetch_assoc() : null;
            $stmt->close();
            return $cache[$name] = (bool)$row;
        } catch (Throwable $e) {
            return $cache[$name] = false;
        }
    }
}

if (!function_exists('vayuma_cr_insert_post')) {
    /**
     * Insert one feed post; returns the new post id (0 on failure).
     * $userId is the author's community_profiles.id (author_id column);
     * $subTopic is the legacy 'r/Maize' label, stored as circle_slug.
     * Mirrors api/community/create_post.php's insert (dedup hash, search
     * text, shuffle bucket) so both composers produce identical rows.
     */
    function vayuma_cr_insert_post($conn, int $userId, string $subTopic, ?string $title, string $body, ?string $imageUrl): int
    {
        $slug = strtolower(ltrim($subTopic, '/'));
        if (strpos($slug, 'r/') === 0) {
            $slug = substr($slug, 2);
        }
        $slug = preg_replace('/[^a-z0-9_-]/', '', $slug);
        if ($slug === '' || $slug === null) {
            $slug = 'general';
        }
        $title = (string)($title ?? '');
        $flair = (strpos($title, '?') !== false || strpos($body, '?') !== false) ? 'question' : 'tip';
        $normalized = mb_strtolower(preg_replace('/[^a-z0-9\s]/i', '', $title . ' ' . $body));
        $contentHash = sha1($normalized);
        $searchText = mb_strtolower($title . ' ' . mb_substr($body, 0, 900)) . ' ' . $flair . ' ' . $slug;
        $type = 'farmer_live';
        $county = null;
        $risk = 'A';
        $quality = 0.6;
        $bucket = random_int(0, 63);
        $status = 'published';
        try {
            $stmt = $conn->prepare(
                'INSERT INTO community_posts
                   (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text,
                    image_url, content_hash, risk_tier, quality_score, shuffle_bucket, status, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())'
            );
            if (!$stmt) {
                return 0;
            }
            $stmt->bind_param('issssssssssdis', $userId, $type, $slug, $flair, $county, $title, $body, $searchText, $imageUrl, $contentHash, $risk, $quality, $bucket, $status);
            $ok = $stmt->execute();
            $id = $ok ? (int)$conn->insert_id : 0;
            $stmt->close();
            return $id;
        } catch (Throwable $e) {
            return 0;
        }
    }
}

if (!function_exists('vayuma_cr_insert_comment')) {
    /**
     * Insert one comment (optionally a nested reply); returns the new id.
     * $userId is the author's community_profiles.id (author_id column);
     * the parent column is parent_id and depth is denormalized, matching
     * api/community/comment_create.php.
     */
    function vayuma_cr_insert_comment($conn, int $postId, int $userId, ?int $parentCommentId, string $body): int
    {
        $depth = 0;
        if ($parentCommentId !== null && $parentCommentId > 0) {
            $depth = 1;
            try {
                $pstmt = $conn->prepare('SELECT depth FROM community_comments WHERE id = ? AND post_id = ? LIMIT 1');
                if ($pstmt) {
                    $pstmt->bind_param('ii', $parentCommentId, $postId);
                    if ($pstmt->execute()) {
                        $prow = $pstmt->get_result()->fetch_assoc();
                        if ($prow) {
                            $depth = (int)$prow['depth'] + 1;
                        }
                    }
                    $pstmt->close();
                }
            } catch (Throwable $e) {
                $depth = 1;
            }
        }
        try {
            $stmt = $conn->prepare(
                "INSERT INTO community_comments (post_id, author_id, parent_id, depth, body, status)
                 VALUES (?, ?, ?, ?, ?, 'published')"
            );
            if (!$stmt) {
                return 0;
            }
            $body = mb_substr($body, 0, 1000);
            $stmt->bind_param('iiiis', $postId, $userId, $parentCommentId, $depth, $body);
            $ok = $stmt->execute();
            $id = $ok ? (int)$conn->insert_id : 0;
            $stmt->close();
        } catch (Throwable $e) {
            return 0;
        }
        if ($id > 0) {
            try {
                $count = $conn->prepare('UPDATE community_posts SET comment_count = comment_count + 1 WHERE id = ?');
                if ($count) {
                    $count->bind_param('i', $postId);
                    $count->execute();
                    $count->close();
                }
                if (vayuma_cr_table_exists($conn, 'community_post_metrics')) {
                    $mk = $conn->prepare("INSERT INTO community_post_metrics (post_key, upvotes, downvotes, score, comment_count) VALUES (?,0,0,0,1) ON DUPLICATE KEY UPDATE comment_count = comment_count + 1, updated_at = UTC_TIMESTAMP()");
                    if ($mk) {
                        $key = vayuma_cr_post_key($postId);
                        $mk->bind_param('s', $key);
                        $mk->execute();
                        $mk->close();
                    }
                }
            } catch (Throwable $e) {
                // The comment itself is stored; a counter hiccup must not
                // turn a successful insert into a reported failure.
            }
        }
        return $id;
    }
}

if (!function_exists('vayuma_cr_sync_counts')) {
    /**
     * Recompute a post's denormalized upvote/downvote tallies. The source of
     * truth is the decoupled community_post_votes table (post_key, users.id)
     * that vote.php writes; the profile-keyed legacy community_votes shape
     * is only read when the decoupled table has not been migrated yet.
     */
    function vayuma_cr_sync_counts($conn, int $postId): void
    {
        try {
            if (vayuma_cr_table_exists($conn, 'community_post_votes')) {
                $stmt = $conn->prepare(
                    "UPDATE community_posts p SET
                       upvotes = (SELECT COUNT(*) FROM community_post_votes v WHERE v.post_key = LPAD(HEX(p.id), 16, '0') AND v.vote = 1),
                       downvotes = (SELECT COUNT(*) FROM community_post_votes v WHERE v.post_key = LPAD(HEX(p.id), 16, '0') AND v.vote = -1)
                     WHERE p.id = ?"
                );
            } elseif (vayuma_cr_table_exists($conn, 'community_votes')) {
                $stmt = $conn->prepare(
                    "UPDATE community_posts p SET
                       upvotes = (SELECT COUNT(*) FROM community_votes v WHERE v.target_type = 'post' AND v.target_id = p.id AND v.vote = 1),
                       downvotes = (SELECT COUNT(*) FROM community_votes v WHERE v.target_type = 'post' AND v.target_id = p.id AND v.vote = -1)
                     WHERE p.id = ?"
                );
            } else {
                return;
            }
            if ($stmt) {
                $stmt->bind_param('i', $postId);
                $stmt->execute();
                $stmt->close();
            }
        } catch (Throwable $e) {
            // Counters are a cache; the vote row itself is already stored.
        }
    }
}

if (!function_exists('vayuma_cr_set_vote')) {
    /**
     * Record one member vote (1 = upvote, -1 = downvote). One vote per member
     * per post — a second vote replaces the first. $userId is users.id.
     *
     * Writes the same tables as api/community/vote.php (decoupled
     * community_post_votes by post_key + community_post_metrics counters),
     * falling back to the profile-keyed legacy community_votes only when
     * the decoupled table does not exist yet. (The original draft shape —
     * community_votes(user_id, post_id, vote_type) — never existed in any
     * migration, so votes cast here used to vanish into a failed prepare.)
     * Returns the fresh score snapshot.
     */
    function vayuma_cr_set_vote($conn, int $userId, int $postId, int $voteType): array
    {
        $voteType = ($voteType === -1) ? -1 : 1;
        $postKey = vayuma_cr_post_key($postId);
        try {
            if (vayuma_cr_table_exists($conn, 'community_post_votes')) {
                $old = 0;
                $sel = $conn->prepare('SELECT vote FROM community_post_votes WHERE post_key = ? AND user_id = ? LIMIT 1');
                if ($sel) {
                    $sel->bind_param('si', $postKey, $userId);
                    if ($sel->execute()) {
                        $row = $sel->get_result()->fetch_assoc();
                        $old = (int)($row['vote'] ?? 0);
                    }
                    $sel->close();
                }
                if ($old !== $voteType) {
                    $stmt = $conn->prepare(
                        'INSERT INTO community_post_votes (post_key, user_id, vote, created_at)
                         VALUES (?, ?, ?, UTC_TIMESTAMP())
                         ON DUPLICATE KEY UPDATE vote = VALUES(vote), updated_at = UTC_TIMESTAMP()'
                    );
                    if (!$stmt) {
                        return vayuma_cr_score_snapshot($conn, $postId);
                    }
                    $stmt->bind_param('sii', $postKey, $userId, $voteType);
                    $stmt->execute();
                    $stmt->close();
                    if (vayuma_cr_table_exists($conn, 'community_post_metrics')) {
                        $upDelta = ($voteType === 1 ? 1 : 0) - ($old === 1 ? 1 : 0);
                        $downDelta = ($voteType === -1 ? 1 : 0) - ($old === -1 ? 1 : 0);
                        $netDelta = $voteType - $old;
                        $ins = $conn->prepare('INSERT IGNORE INTO community_post_metrics (post_key, upvotes, downvotes, score, comment_count) VALUES (?,0,0,0,0)');
                        if ($ins) {
                            $ins->bind_param('s', $postKey);
                            $ins->execute();
                            $ins->close();
                        }
                        $upd = $conn->prepare('UPDATE community_post_metrics SET upvotes = GREATEST(0, upvotes + ?), downvotes = GREATEST(0, downvotes + ?), score = score + ?, updated_at = UTC_TIMESTAMP() WHERE post_key = ?');
                        if ($upd) {
                            $upd->bind_param('iiis', $upDelta, $downDelta, $netDelta, $postKey);
                            $upd->execute();
                            $upd->close();
                        }
                    }
                }
            } elseif (vayuma_cr_table_exists($conn, 'community_votes')) {
                $profileId = 0;
                $psel = $conn->prepare('SELECT id FROM community_profiles WHERE user_id = ? LIMIT 1');
                if ($psel) {
                    $psel->bind_param('i', $userId);
                    if ($psel->execute()) {
                        $prow = $psel->get_result()->fetch_assoc();
                        $profileId = (int)($prow['id'] ?? 0);
                    }
                    $psel->close();
                }
                if ($profileId > 0) {
                    $stmt = $conn->prepare(
                        "INSERT INTO community_votes (profile_id, target_type, target_id, vote) VALUES (?, 'post', ?, ?)
                         ON DUPLICATE KEY UPDATE vote = VALUES(vote)"
                    );
                    if ($stmt) {
                        $stmt->bind_param('iii', $profileId, $postId, $voteType);
                        $stmt->execute();
                        $stmt->close();
                    }
                }
            }
        } catch (Throwable $e) {
            return vayuma_cr_score_snapshot($conn, $postId);
        }
        vayuma_cr_sync_counts($conn, $postId);
        return vayuma_cr_score_snapshot($conn, $postId);
    }
}

if (!function_exists('vayuma_cr_score_snapshot')) {
    /**
     * Current score numbers for one post. community_post_metrics is the
     * authoritative counter store (Feed.php reads it the same way); the
     * denormalized community_posts columns are the fallback.
     */
    function vayuma_cr_score_snapshot($conn, int $postId): array
    {
        $out = ['score' => 0, 'up' => 0, 'down' => 0];
        try {
            if (vayuma_cr_table_exists($conn, 'community_post_metrics')) {
                $key = vayuma_cr_post_key($postId);
                $stmt = $conn->prepare('SELECT upvotes, downvotes, score FROM community_post_metrics WHERE post_key = ? LIMIT 1');
                if ($stmt) {
                    $stmt->bind_param('s', $key);
                    $stmt->execute();
                    $row = $stmt->get_result() ? $stmt->get_result()->fetch_assoc() : null;
                    $stmt->close();
                    if (is_array($row)) {
                        $out['up'] = (int)($row['upvotes'] ?? 0);
                        $out['down'] = (int)($row['downvotes'] ?? 0);
                        $out['score'] = (int)($row['score'] ?? ($out['up'] - $out['down']));
                        return $out;
                    }
                }
            }
            $stmt = $conn->prepare('SELECT upvotes, downvotes FROM community_posts WHERE id = ?');
            if (!$stmt) {
                return $out;
            }
            $stmt->bind_param('i', $postId);
            $stmt->execute();
            $row = $stmt->get_result() ? $stmt->get_result()->fetch_assoc() : null;
            $stmt->close();
            if (is_array($row)) {
                $out['up'] = (int)($row['upvotes'] ?? 0);
                $out['down'] = (int)($row['downvotes'] ?? 0);
                $out['score'] = $out['up'] - $out['down'];
            }
        } catch (Throwable $e) {
            return ['score' => 0, 'up' => 0, 'down' => 0];
        }
        return $out;
    }
}

if (!function_exists('vayuma_cr_fetch_posts')) {
    /**
     * One page of feed rows (newest first for 'new'; best score first for
     * 'hot'). LIMIT 15 per request supports the endless scroll contract.
     */
    function vayuma_cr_fetch_posts($conn, string $sort, string $topic, int $offset, int $limit = VAYUMA_CR_PAGE_LIMIT): array
    {
        $sort = vayuma_cr_sort_key($sort);
        $topic = vayuma_cr_topic_key($topic);
        $offset = max(0, $offset);
        $limit = max(1, min(50, $limit));
        // Live schema: author is a community profile, the topic label is
        // the circle slug, and counters prefer community_post_metrics.
        $hasMetrics = vayuma_cr_table_exists($conn, 'community_post_metrics');
        $metricsJoin = $hasMetrics
            ? " LEFT JOIN community_post_metrics m ON m.post_key = LPAD(HEX(p.id), 16, '0')" : '';
        $scoreExpr = $hasMetrics
            ? '(COALESCE(m.upvotes, p.upvotes) - COALESCE(m.downvotes, p.downvotes))'
            : '(p.upvotes - p.downvotes)';
        $order = $sort === 'new'
            ? 'p.created_at DESC, p.id DESC'
            : $scoreExpr . ' DESC, p.created_at DESC, p.id DESC';
        $sql = 'SELECT p.id, p.author_id AS user_id, p.circle_slug, p.title, p.body, p.image_url,
                       ' . ($hasMetrics ? 'COALESCE(m.upvotes, p.upvotes)' : 'p.upvotes') . ' AS upvotes,
                       ' . ($hasMetrics ? 'COALESCE(m.downvotes, p.downvotes)' : 'p.downvotes') . ' AS downvotes,
                       ' . ($hasMetrics ? 'COALESCE(m.comment_count, p.comment_count)' : 'p.comment_count') . ' AS comment_count,
                       p.created_at,
                       COALESCE(NULLIF(a.display_name, \'\'), a.handle, \'Farmer\') AS author_name
                FROM community_posts p
                JOIN community_profiles a ON a.id = p.author_id' . $metricsJoin;
        $params = [];
        $types = '';
        $sql .= " WHERE p.status = 'published'";
        if ($topic !== 'all') {
            $slug = strtolower(substr($topic, 2));
            if (preg_match('/^[a-z0-9_-]{1,32}$/', $slug)) {
                $sql .= ' AND p.circle_slug = ?';
                $params[] = $slug;
                $types = 's';
            }
        }
        $sql .= ' ORDER BY ' . $order . ' LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset;
        try {
            $stmt = $conn->prepare($sql);
            if (!$stmt) {
                return [];
            }
            if ($params) {
                $stmt->bind_param($types, ...$params);
            }
            $stmt->execute();
            $result = $stmt->get_result();
            $rows = [];
            while ($result && ($row = $result->fetch_assoc())) {
                // Renderers expect the legacy 'r/Maize' topic label and a
                // users.id-shaped user_id key; map them from the live columns.
                $row['sub_topic'] = 'r/' . ucfirst((string)($row['circle_slug'] ?? 'general'));
                $rows[] = $row;
            }
            $stmt->close();
            return $rows;
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('vayuma_cr_fetch_comments')) {
    /** All comments for one post, oldest first, for nested threading. */
    function vayuma_cr_fetch_comments($conn, int $postId): array
    {
        try {
            $stmt = $conn->prepare(
                "SELECT c.id, c.post_id, c.author_id AS user_id, c.parent_id AS parent_comment_id,
                        c.body, c.created_at,
                        COALESCE(NULLIF(a.display_name, ''), a.handle, 'Farmer') AS author_name
                 FROM community_comments c
                 JOIN community_profiles a ON a.id = c.author_id
                 WHERE c.post_id = ? AND c.status = 'published'
                 ORDER BY c.created_at ASC, c.id ASC"
            );
            if (!$stmt) {
                return [];
            }
            $stmt->bind_param('i', $postId);
            $stmt->execute();
            $result = $stmt->get_result();
            $rows = [];
            while ($result && ($row = $result->fetch_assoc())) {
                $rows[] = $row;
            }
            $stmt->close();
            return $rows;
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('vayuma_cr_render_comment')) {
    /** One comment body (children are appended by vayuma_cr_render_thread). */
    function vayuma_cr_render_comment(array $comment, string $lang = 'en'): string
    {
        $h = static function (string $s): string {
            return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        };
        $author = (string)($comment['author_name'] ?? '');
        $body = (string)($comment['body'] ?? '');
        $when = vayuma_cr_relative_time((string)($comment['created_at'] ?? ''));
        $authorLabel = $lang === 'sw' ? 'mwandishi' : 'author';
        $replyLabel = $lang === 'sw' ? 'Jibu' : 'Reply';
        $id = (int)($comment['id'] ?? 0);
        $html = '<li class="vc-comment" id="vc-comment-' . $id . '">';
        $html .= '<div class="vc-comment__meta"><strong>@' . $h($author) . '</strong><span>' . $h($when) . '</span></div>';
        $html .= '<p class="vc-comment__body">' . nl2br($h($body)) . '</p>';
        $html .= '<button type="button" class="vc-comment__reply" data-vc-reply="' . $id . '">' . $h($replyLabel) . '</button>';
        $html .= '</li>';
        return $html;
    }
}

if (!function_exists('vayuma_cr_render_thread')) {
    /** Nested comment thread: top-level comments wrapping their replies. */
    function vayuma_cr_render_thread(array $comments, string $lang = 'en'): string
    {
        $byParent = [];
        foreach ($comments as $comment) {
            $parent = $comment['parent_comment_id'] !== null ? (int)$comment['parent_comment_id'] : 0;
            $byParent[$parent][] = $comment;
        }
        $renderLevel = static function (int $parent) use (&$renderLevel, &$byParent, $lang): string {
            if (empty($byParent[$parent])) {
                return '';
            }
            $html = '<ul class="vc-comment-list">';
            foreach ($byParent[$parent] as $comment) {
                $html .= vayuma_cr_render_comment($comment, $lang);
                $children = $renderLevel((int)($comment['id'] ?? 0));
                if ($children !== '') {
                    $html .= '<ul class="vc-comment-list vc-comment-list--replies">' . $children . '</ul>';
                }
            }
            $html .= '</ul>';
            return $html;
        };
        return $renderLevel(0);
    }
}

if (!function_exists('vayuma_cr_render_post')) {
    /**
     * Feed card — the exact Reddit-style anatomy (metadata / content / media
     * / single horizontal action footer). Every post ships the same four rows.
     */
    function vayuma_cr_render_post(array $post, string $lang = 'en'): string
    {
        $h = static function (string $s): string {
            return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        };
        $id = (int)($post['id'] ?? 0);
        $topic = (string)($post['sub_topic'] ?? 'r/General');
        $author = (string)($post['author_name'] ?? '');
        $title = trim((string)($post['title'] ?? ''));
        $body = trim((string)($post['body'] ?? ''));
        $image = trim((string)($post['image_url'] ?? ''));
        $when = vayuma_cr_relative_time((string)($post['created_at'] ?? ''));
        $up = (int)($post['upvotes'] ?? 0);
        $down = (int)($post['downvotes'] ?? 0);
        $score = $up - $down;
        $comments = (int)($post['comment_count'] ?? 0);

        $upLabel = $lang === 'sw' ? 'Penda' : 'Upvote';
        $downLabel = $lang === 'sw' ? 'Hapendi' : 'Downvote';
        $commentLabel = $lang === 'sw' ? 'Maoni' : 'Comments';
        $shareLabel = $lang === 'sw' ? 'Shiriki' : 'Share';

        $html = '<article class="vc-post" id="vc-post-' . $id . '" data-post-id="' . $id . '">';
        // [1] metadata row
        $html .= '<div class="vc-post__meta">';
        $html .= '<span class="vc-post__topic">' . $h($topic) . '</span>';
        $html .= '<span class="vc-post__author">@' . $h($author) . '</span>';
        $html .= '<span class="vc-post__time">' . $h($when) . '</span>';
        $html .= '</div>';
        // [2] content row
        $html .= '<div class="vc-post__content">';
        if ($title !== '') {
            $html .= '<h3 class="vc-post__title">' . $h($title) . '</h3>';
        }
        if ($body !== '') {
            $html .= '<p class="vc-post__body">' . nl2br($h($body)) . '</p>';
        }
        $html .= '</div>';
        // [3] media row
        if ($image !== '') {
            $html .= '<div class="vc-post__media-row">';
            $html .= '<img class="vc-post__media" src="' . $h($image) . '" alt="" loading="lazy">';
            $html .= '</div>';
        }
        // [4] action footer — one horizontal flex row. The form speaks
        // vote.php's real contract (post_key + direction); it used to post
        // comm_action/post_id/value to farmer_community.php, which is now
        // a bare redirect — the POST body was discarded there and the
        // vote never reached any handler.
        $html .= '<div class="vc-post__actions">';
        $html .= '<form class="vc-vote-pill" method="post" action="api/community/vote.php" data-vc-vote-form data-post-id="' . $id . '" data-post-key="' . vayuma_cr_post_key($id) . '">';
        $html .= '<input type="hidden" name="post_key" value="' . vayuma_cr_post_key($id) . '">';
        $html .= vayuma_csrf_field();
        $html .= '<button type="submit" class="vc-vote-pill__btn" name="direction" value="up" data-vc-vote="1" aria-label="' . $h($upLabel) . '" aria-pressed="false">' . vayuma_svg_glyph('arrow-up') . '</button>';
        $html .= '<span class="vc-vote-pill__score" data-vc-score>' . (int)$score . '</span>';
        $html .= '<button type="submit" class="vc-vote-pill__btn" name="direction" value="down" data-vc-vote="-1" aria-label="' . $h($downLabel) . '" aria-pressed="false">' . vayuma_svg_glyph('arrow-down') . '</button>';
        $html .= '</form>';
        $html .= '<button type="button" class="vc-cmt-pill" data-vc-comments data-post-id="' . $id . '" aria-expanded="false">' . vayuma_svg_glyph('comment') . '<span data-vc-comment-count>' . (int)$comments . '</span></button>';
        $html .= '<button type="button" class="vc-share-pill" data-vc-share data-post-id="' . $id . '">' . vayuma_svg_glyph('arrow-right') . '<span>' . $h($shareLabel) . '</span></button>';
        $html .= '</div>';
        $html .= '</article>';
        return $html;
    }
}

if (!function_exists('vayuma_cr_render_feed')) {
    /** Render one page of feed cards into the endless-scroll container. */
    function vayuma_cr_render_feed(array $posts, string $lang = 'en'): string
    {
        $html = '';
        foreach ($posts as $post) {
            $html .= vayuma_cr_render_post($post, $lang);
        }
        return $html;
    }
}
