<?php
/**
 * VAYUMA — Reddit-style community feed data layer and card renderer.
 *
 * 2026-12-10 rebuild: the Farmer Community page is a pure mobile feed of
 * text posts and single images. This library owns the three community tables
 * (community_posts / community_votes / community_comments) and renders the
 * exact card anatomy:
 *
 *   [1] metadata row   topic badge · @author · relative time
 *   [2] content row    bold title (optional) + body 15px / line-height 1.45
 *   [3] media row      full-width rounded image (12px radius, cover crop)
 *   [4] action footer  horizontal flex: [vote pill] [comment pill] [share]
 *
 * No circles, no group orders, no machinery sharing, no trade fields.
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

if (!function_exists('vayuma_cr_insert_post')) {
    /** Insert one feed post; returns the new post id (0 on failure). */
    function vayuma_cr_insert_post($conn, int $userId, string $subTopic, ?string $title, string $body, ?string $imageUrl): int
    {
        $stmt = $conn->prepare(
            'INSERT INTO community_posts (user_id, sub_topic, title, body, image_url) VALUES (?, ?, ?, ?, ?)'
        );
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param('issss', $userId, $subTopic, $title, $body, $imageUrl);
        $ok = $stmt->execute();
        $id = $ok ? (int)$conn->insert_id : 0;
        $stmt->close();
        return $id;
    }
}

if (!function_exists('vayuma_cr_insert_comment')) {
    /** Insert one comment (optionally a nested reply); returns the new id. */
    function vayuma_cr_insert_comment($conn, int $postId, int $userId, ?int $parentCommentId, string $body): int
    {
        $stmt = $conn->prepare(
            'INSERT INTO community_comments (post_id, user_id, parent_comment_id, body) VALUES (?, ?, ?, ?)'
        );
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param('iiis', $postId, $userId, $parentCommentId, $body);
        $ok = $stmt->execute();
        $id = $ok ? (int)$conn->insert_id : 0;
        $stmt->close();
        if ($id > 0) {
            $count = $conn->prepare('UPDATE community_posts SET comment_count = comment_count + 1 WHERE id = ?');
            if ($count) {
                $count->bind_param('i', $postId);
                $count->execute();
                $count->close();
            }
        }
        return $id;
    }
}

if (!function_exists('vayuma_cr_sync_counts')) {
    /** Recompute a post's upvote/downvote tallies from community_votes. */
    function vayuma_cr_sync_counts($conn, int $postId): void
    {
        $stmt = $conn->prepare(
            'UPDATE community_posts p SET
               upvotes = (SELECT COUNT(*) FROM community_votes v WHERE v.post_id = p.id AND v.vote_type = 1),
               downvotes = (SELECT COUNT(*) FROM community_votes v WHERE v.post_id = p.id AND v.vote_type = -1)
             WHERE p.id = ?'
        );
        if ($stmt) {
            $stmt->bind_param('i', $postId);
            $stmt->execute();
            $stmt->close();
        }
    }
}

if (!function_exists('vayuma_cr_set_vote')) {
    /**
     * Record one member vote (1 = upvote, -1 = downvote). One vote per member
     * per post — a second vote replaces the first (UNIQUE user_id, post_id).
     * Returns the fresh score snapshot.
     */
    function vayuma_cr_set_vote($conn, int $userId, int $postId, int $voteType): array
    {
        $voteType = ($voteType === -1) ? -1 : 1;
        $stmt = $conn->prepare(
            'INSERT INTO community_votes (user_id, post_id, vote_type) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE vote_type = VALUES(vote_type)'
        );
        if (!$stmt) {
            return ['score' => 0, 'up' => 0, 'down' => 0];
        }
        $stmt->bind_param('iii', $userId, $postId, $voteType);
        $stmt->execute();
        $stmt->close();
        vayuma_cr_sync_counts($conn, $postId);
        return vayuma_cr_score_snapshot($conn, $postId);
    }
}

if (!function_exists('vayuma_cr_score_snapshot')) {
    /** Current score numbers for one post. */
    function vayuma_cr_score_snapshot($conn, int $postId): array
    {
        $out = ['score' => 0, 'up' => 0, 'down' => 0];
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
        $order = $sort === 'new'
            ? 'p.created_at DESC, p.id DESC'
            : '(p.upvotes - p.downvotes) DESC, p.created_at DESC, p.id DESC';
        $sql = 'SELECT p.id, p.user_id, p.sub_topic, p.title, p.body, p.image_url,
                       p.upvotes, p.downvotes, p.comment_count, p.created_at,
                       u.full_name AS author_name
                FROM community_posts p
                JOIN users u ON u.id = p.user_id';
        $params = [];
        $types = '';
        if ($topic !== 'all') {
            $sql .= ' WHERE p.sub_topic = ?';
            $params[] = $topic;
            $types = 's';
        }
        $sql .= ' ORDER BY ' . $order . ' LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset;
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
            $rows[] = $row;
        }
        $stmt->close();
        return $rows;
    }
}

if (!function_exists('vayuma_cr_fetch_comments')) {
    /** All comments for one post, oldest first, for nested threading. */
    function vayuma_cr_fetch_comments($conn, int $postId): array
    {
        $stmt = $conn->prepare(
            'SELECT c.id, c.post_id, c.user_id, c.parent_comment_id, c.body, c.created_at,
                    u.full_name AS author_name
             FROM community_comments c
             JOIN users u ON u.id = c.user_id
             WHERE c.post_id = ?
             ORDER BY c.created_at ASC, c.id ASC'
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
        // [4] action footer — one horizontal flex row
        $html .= '<div class="vc-post__actions">';
        $html .= '<form class="vc-vote-pill" method="post" action="farmer_community.php" data-vc-vote-form data-post-id="' . $id . '">';
        $html .= '<input type="hidden" name="comm_action" value="vote">';
        $html .= '<input type="hidden" name="post_id" value="' . $id . '">';
        $html .= vayuma_csrf_field();
        $html .= '<button type="submit" class="vc-vote-pill__btn" name="value" value="1" data-vc-vote="1" aria-label="' . $h($upLabel) . '" aria-pressed="false">' . vayuma_svg_glyph('arrow-up') . '</button>';
        $html .= '<span class="vc-vote-pill__score" data-vc-score>' . (int)$score . '</span>';
        $html .= '<button type="submit" class="vc-vote-pill__btn" name="value" value="-1" data-vc-vote="-1" aria-label="' . $h($downLabel) . '" aria-pressed="false">' . vayuma_svg_glyph('arrow-down') . '</button>';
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
