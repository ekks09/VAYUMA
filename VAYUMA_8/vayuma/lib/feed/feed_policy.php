<?php
declare(strict_types=1);

/**
 * VAYUMA community feed — policy gates and normalisation.
 *
 * Pure functions only (no database, no network) so they can be tested
 * directly. Every rule that decides whether an external item may be shown,
 * and with which image, lives here and nowhere else.
 */

const VAYUMA_FEED_TITLE_MAX = 500;
const VAYUMA_FEED_BODY_MAX = 600;

/**
 * Source-level approval policy. An item publishes automatically only when its
 * source is explicitly approved AND marked auto_publish. Everything else waits
 * in pending_review and is not shown to users.
 */
function vayuma_feed_item_status(string $policyStatus, bool $autoPublish): string
{
    return ($policyStatus === 'approved' && $autoPublish) ? 'published' : 'pending_review';
}

/**
 * Image-rights gate. Only a verified_reusable image over HTTPS survives.
 * Anything else returns null, so the item still shows its text and credit.
 */
function vayuma_feed_image_url(?string $candidate, string $rightsStatus): ?string
{
    if ($rightsStatus !== 'verified_reusable' || $candidate === null) {
        return null;
    }
    $url = trim($candidate);
    if ($url === '' || strlen($url) > 2048 || !preg_match('#^https://#i', $url)) {
        return null;
    }
    return filter_var($url, FILTER_VALIDATE_URL) === false ? null : $url;
}

/**
 * The link back to the original publisher item. An item without a valid
 * http(s) link cannot be credited, so it is dropped (returns null).
 */
function vayuma_feed_source_url(?string $candidate): ?string
{
    $url = trim((string)$candidate);
    if ($url === '' || strlen($url) > 2048 || !preg_match('#^https?://#i', $url)) {
        return null;
    }
    return filter_var($url, FILTER_VALIDATE_URL) === false ? null : $url;
}

/** Strip markup, decode entities, collapse whitespace, and bound the length. */
function vayuma_feed_clean_text(string $raw, int $max): string
{
    $text = html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = trim((string)preg_replace('/\s+/u', ' ', $text));
    if (mb_strlen($text) > $max) {
        $text = rtrim(mb_substr($text, 0, $max - 1)) . '…';
    }
    return $text;
}

/**
 * Publication timestamp as a UTC 'Y-m-d H:i:s' string. Unparseable dates fall
 * back to now. Dates more than a day in the future are clamped to now so a
 * bad feed cannot pin an item to the top of the feed.
 */
function vayuma_feed_parse_date(?string $raw, int $nowTs): string
{
    $ts = $nowTs;
    $text = trim((string)$raw);
    if ($text !== '') {
        try {
            $parsed = new DateTimeImmutable($text, new DateTimeZone('UTC'));
            $ts = $parsed->getTimestamp();
        } catch (Exception) {
            $ts = $nowTs;
        }
    }
    if ($ts > $nowTs + 86400) {
        $ts = $nowTs;
    }
    return gmdate('Y-m-d H:i:s', $ts);
}

/**
 * Stable identity for de-duplication. The link's query string and fragment
 * are ignored, and title and body are whitespace- and case-normalised.
 * The same item from a re-fetch or a tracking-parameter variant hashes equal.
 */
function vayuma_feed_canonical_hash(string $sourceKey, string $url, string $title, string $body): string
{
    $parts = parse_url(strtolower(trim($url))) ?: [];
    $host = (string)($parts['host'] ?? '');
    $path = rtrim((string)($parts['path'] ?? ''), '/');
    $normTitle = trim((string)preg_replace('/\s+/u', ' ', mb_strtolower($title)));
    $normBody = mb_substr(trim((string)preg_replace('/\s+/u', ' ', mb_strtolower($body))), 0, 280);
    return hash('sha256', $sourceKey . '|' . $host . $path . '|' . $normTitle . '|' . $normBody);
}

/** Items the source may still add today. Never negative. */
function vayuma_feed_remaining_cap(int $dailyCap, int $acceptedToday): int
{
    return max(0, $dailyCap - $acceptedToday);
}
