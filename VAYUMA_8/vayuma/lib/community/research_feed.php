<?php
/**
 * Canonical research-post contract.
 *
 * Every research retrieval path (the mixed lane, the database fallback in Feed.php and
 * the artifact-path merge in api/community/feed.php) builds its post through
 * vayuma_cm_research_db_post_from_row(). That is the ONE internal representation.
 * Legacy consumers receive a compatibility projection, vayuma_mf_research_card(),
 * which is derived from the canonical post, so the two cannot drift apart.
 *
 * Pure: no database and no network. Documented in docs/community_mixed_feed_architecture.md.
 */
declare(strict_types=1);

require_once __DIR__ . '/research_image.php';
require_once __DIR__ . '/feed_safety.php';
require_once __DIR__ . '/mixed_feed.php';

/** Circle mapping for research categories. Single source for every path. */
const VAYUMA_MF_RESEARCH_CIRCLE = ['crops' => 'maize', 'livestock' => 'livestock', 'markets' => 'market', 'weather' => 'weather'];

/**
 * Canonical research post.
 *
 * @param array<string,mixed> $item   research row (external_id, source_name, source_url, title, excerpt,
 *                                    published_at, harvested_at, category, optional image_* and geo_* columns)
 * @param array<string, array{hosts: list<string>, grants: list<array>}> $grants
 * @param callable(string,string):string $displayTime vayuma_cm_display_time (core.php)
 * @return array<string,mixed>
 */
function vayuma_cm_research_db_post_from_row(array $item, int $id, array $grants, callable $displayTime): array
{
    $category = strtolower((string)($item['category'] ?? ''));
    $circle = VAYUMA_MF_RESEARCH_CIRCLE[$category] ?? 'general';
    $time = vayuma_mf_time_key((string)($item['published_at'] ?? '')) ?: vayuma_mf_time_key((string)($item['harvested_at'] ?? ''));
    $createdAt = $time !== '' ? str_replace(' ', 'T', $time) . '+00:00' : '';
    $type = $category === 'markets' ? 'vc_market' : 'vc_guide';
    $title = strip_external_links_php((string)($item['title'] ?? ''));
    $excerpt = trim(strip_external_links_php((string)($item['excerpt'] ?? '')));
    $sourceName = strip_external_links_php((string)($item['source_name'] ?? ''));
    $image = vayuma_research_image_output($item, $grants);
    $geo = vayuma_mf_research_geo_from_row($item);
    return [
        'id' => $id,
        'post_key' => (string)($item['external_id'] ?? ''),
        'content_type' => 'research',
        'type' => $type,
        'post_type' => $type,
        'flair' => $type === 'vc_market' ? 'market' : 'guide',
        'circle' => ['slug' => $circle, 'name' => ucfirst($circle), 'accent' => '#34D399'],
        'author' => [
            'id' => 0, 'handle' => '', 'display_name' => $sourceName,
            'is_official' => false, 'is_following' => false, 'is_external' => true,
        ],
        'county' => $geo['county'] !== '' ? $geo['county'] : null,
        'geo' => $geo,
        'title' => $title,
        'body' => $excerpt,
        'image' => $image,
        'source' => [
            'name' => $sourceName,
            'title' => $title,
            'url' => (string)($item['source_url'] ?? ''),
            'license' => $image !== null ? (string)$image['license'] : null,
            'year' => null,
        ],
        // Research has no stored engagement, so these are zero by construction and are
        // never shown as popularity. Trending does not rank research (see mixed_feed.php).
        'score' => 0,
        'my_vote' => 0,
        'comment_count' => 0,
        'saved' => false,
        'display_time' => $createdAt !== '' ? $displayTime($type, $time) : '',
        'created_at' => $createdAt,
        'risk_tier' => 'A',
        'badges' => [],
    ];
}

/**
 * Geography for a research row. Only the stored, verified columns are read. Missing
 * or conflicting values stay unverified, and nothing is inferred from the text.
 *
 * @return array{country:string,county:string,verification:string}
 */
function vayuma_mf_research_geo_from_row(array $item): array
{
    $country = strtoupper(trim((string)($item['geo_country_code'] ?? '')));
    $county = trim((string)($item['geo_county'] ?? ''));
    $verification = (string)($item['geo_verification'] ?? 'unverified');
    if ($verification !== 'verified') {
        return ['country' => $country, 'county' => '', 'verification' => 'unverified'];
    }
    return ['country' => $country, 'county' => $county, 'verification' => 'verified'];
}

/**
 * Compatibility projection for the artifact-card consumers (the serializer in
 * api/community/feed.php). Every legacy key is derived from the canonical post.
 * Missing optional values become empty strings or null, never a crash.
 *
 * @param array<string,mixed> $canonical output of vayuma_cm_research_db_post_from_row()
 * @return array<string,mixed>
 */
function vayuma_mf_research_card(array $canonical): array
{
    $source = is_array($canonical['source'] ?? null) ? $canonical['source'] : [];
    $circle = is_array($canonical['circle'] ?? null) ? $canonical['circle'] : [];
    $key = (string)($canonical['post_key'] ?? '');
    $title = (string)($canonical['title'] ?? '');
    $body = (string)($canonical['body'] ?? '');
    $image = is_array($canonical['image'] ?? null) ? $canonical['image'] : null;
    return [
        'post_key' => $key,
        'type' => (string)($canonical['type'] ?? 'vc_guide'),
        'post_type' => (string)($canonical['post_type'] ?? 'vc_guide'),
        'flair' => (string)($canonical['flair'] ?? 'guide'),
        'circle_slug' => (string)($circle['slug'] ?? 'general'),
        'author' => is_array($canonical['author'] ?? null) ? $canonical['author'] : null,
        'title' => $title,
        'summary' => $body,
        'body' => $body,
        'body_paragraphs' => $body !== '' ? [$body] : [],
        'image' => $image,
        'image_url' => '',
        'image_path' => '',
        'image_alt' => $image !== null ? $title : '',
        'created_at' => (string)($canonical['created_at'] ?? ''),
        'published_at' => (string)($canonical['created_at'] ?? ''),
        'desk_label' => (string)($source['name'] ?? ''),
        'source_id' => 'research:' . $key,
        'source_name' => (string)($source['name'] ?? ''),
        'source_title' => $title,
        'source_url' => (string)($source['url'] ?? ''),
        'source_type' => 'publisher_metadata',
        'source_license_tier' => 'metadata_only_attribution_required',
        'county' => (string)($canonical['county'] ?? ''),
        'risk_tier' => (string)($canonical['risk_tier'] ?? 'A'),
        'quality_score' => 0.8,
    ];
}
