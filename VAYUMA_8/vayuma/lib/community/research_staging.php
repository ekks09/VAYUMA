<?php
/** Metadata-only, idempotent persistence for configured public research sources. */
declare(strict_types=1);

function vayuma_community_stage_research_metadata(string $jsonlPath, string $manifestPath, mysqli $conn, bool $dryRun = false): array
{
    $stats = ['fetched_count' => 0, 'filtered_host_count' => 0, 'upserted_count' => 0,
        'skipped_existing_count' => 0, 'http_status' => null, 'db_error' => null,
        'manifest_mismatches' => [], 'inserted_count' => 0, 'refreshed_count' => 0,
        'invalid_count' => 0, 'validated_count' => 0, 'dry_run' => $dryRun];
    $manifest = json_decode((string)@file_get_contents($manifestPath), true);
    if (!is_array($manifest) || !is_array($manifest['sources'] ?? null)) {
        throw new RuntimeException('source_manifest_invalid');
    }
    $allowed = [];
    foreach ($manifest['sources'] as $source) {
        if (!is_array($source) || empty($source['enabled']) || empty($source['public_feed_eligible'])) continue;
        $allowed[(string)$source['id']] = [
            'name' => (string)$source['name'],
            'hosts' => array_map('strtolower', (array)($source['allowed_hosts'] ?? [])),
        ];
    }
    if (!is_file($jsonlPath)) throw new RuntimeException('fetched_metadata_missing');
    $stmt = $conn->prepare("INSERT INTO community_research_sources
        (external_id,source_name,source_url,title,excerpt,published_at,category,county_mentions,crop_mentions,discussion_prompt,source_image_url,harvested_at,editorial_status,source_terms_status,image_rights_status,public_feed_eligible)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),'needs_review','unknown','unverified',0)
        ON DUPLICATE KEY UPDATE source_name=VALUES(source_name),source_url=VALUES(source_url),title=VALUES(title),excerpt=VALUES(excerpt),published_at=VALUES(published_at),category=VALUES(category),county_mentions=VALUES(county_mentions),crop_mentions=VALUES(crop_mentions),discussion_prompt=VALUES(discussion_prompt),source_image_url=VALUES(source_image_url),harvested_at=UTC_TIMESTAMP()");
    if (!$stmt) throw new RuntimeException('research_prepare_failed');
    if (!$dryRun) $conn->begin_transaction();
    $handle = @fopen($jsonlPath, 'rb');
    if (!$handle) { if (!$dryRun) $conn->rollback(); $stmt->close(); throw new RuntimeException('fetched_metadata_unreadable'); }
    try {
        while (($line = fgets($handle)) !== false) {
            if (trim($line) === '') continue;
            $stats['fetched_count']++;
            $record = json_decode($line, true);
            $sourceId = is_array($record) ? (string)($record['_source_id'] ?? '') : '';
            $source = $allowed[$sourceId] ?? null;
            $url = trim((string)($record['source_url'] ?? ''));
            $parts = parse_url($url);
            $host = strtolower((string)($parts['host'] ?? ''));
            $title = trim(strip_tags((string)($record['title'] ?? '')));
            if (!$source || !is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
                || !in_array($host, $source['hosts'], true)) {
                $stats['filtered_host_count']++;
                if (count($stats['manifest_mismatches']) < 25 && $host !== '') $stats['manifest_mismatches'][] = $host;
                continue;
            }
            if ($title === '' || strlen($title) > 300) {
                $stats['invalid_count']++;
                continue;
            }
            $identity = hash('sha256', $sourceId . "\n" . $url);
            $excerpt = trim(strip_tags((string)($record['excerpt'] ?? '')));
            $excerpt = function_exists('mb_substr') ? mb_substr($excerpt, 0, 500, 'UTF-8') : substr($excerpt, 0, 500);
            $title = function_exists('mb_substr') ? mb_substr($title, 0, 300, 'UTF-8') : substr($title, 0, 300);
            $published = trim((string)($record['published_at'] ?? ''));
            if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $published)) $published = null;
            $category = preg_match('/^[a-z0-9_-]{1,32}$/D', (string)($record['category'] ?? '')) ? (string)$record['category'] : 'general';
            $counties = is_array($record['county_mentions'] ?? null) ? json_encode(array_slice($record['county_mentions'], 0, 30), JSON_UNESCAPED_UNICODE) : null;
            $crops = is_array($record['crop_mentions'] ?? null) ? json_encode(array_slice($record['crop_mentions'], 0, 50), JSON_UNESCAPED_UNICODE) : null;
            $prompt = trim(strip_tags((string)($record['discussion_prompt'] ?? '')));
            $prompt = function_exists('mb_substr') ? mb_substr($prompt, 0, 300, 'UTF-8') : substr($prompt, 0, 300);
            $imageUrl = trim((string)($record['image_url'] ?? ''));
            $imageParts = $imageUrl !== '' ? parse_url($imageUrl) : false;
            if (!is_array($imageParts) || strtolower((string)($imageParts['scheme'] ?? '')) !== 'https'
                || !in_array(strtolower((string)($imageParts['host'] ?? '')), $source['hosts'], true)) $imageUrl = null;
            else $imageUrl = substr($imageUrl, 0, 1200);
            $stmt->bind_param('sssssssssss', $identity, $source['name'], $url, $title, $excerpt, $published, $category, $counties, $crops, $prompt, $imageUrl);
            if ($dryRun) { $stats['validated_count']++; continue; }
            if (!$stmt->execute()) throw new RuntimeException('research_upsert_failed');
            $stats['upserted_count']++;
            if ($stmt->affected_rows === 1) $stats['inserted_count']++;
            else $stats['refreshed_count']++;
        }
        fclose($handle);
        if (!$dryRun && !$conn->commit()) throw new RuntimeException('research_commit_failed');
    } catch (Throwable $error) {
        if (is_resource($handle)) fclose($handle);
        if (!$dryRun) $conn->rollback();
        $stmt->close();
        throw $error;
    }
    $stmt->close();
    return $stats;
}

/** Review update has a fail-closed eligibility gate; CLI/admin callers must supply all decisions. */
function vayuma_community_review_research_source(mysqli $conn, string $externalId, int $reviewerId,
    string $editorial, string $terms, string $imageRights, bool $eligible, string $note = ''): bool
{
    if (!preg_match('/^[a-f0-9]{64}$/D', $externalId) || $reviewerId < 1
        || !in_array($editorial, ['approved', 'rejected'], true)
        || !in_array($terms, ['reviewed_allowed', 'not_allowed'], true)
        || !in_array($imageRights, ['verified_reusable', 'not_provided', 'not_reusable'], true)) {
        throw new InvalidArgumentException('Invalid editorial decision.');
    }
    $eligible = $eligible && $editorial === 'approved' && $terms === 'reviewed_allowed'
        && in_array($imageRights, ['verified_reusable', 'not_provided'], true);
    $stmt = $conn->prepare("UPDATE community_research_sources SET editorial_status=?,source_terms_status=?,image_rights_status=?,public_feed_eligible=?,reviewed_by=?,reviewed_at=UTC_TIMESTAMP(),review_note=? WHERE external_id=?");
    if (!$stmt) throw new RuntimeException('research_review_prepare_failed');
    $eligibleInt = $eligible ? 1 : 0;
    $note = function_exists('mb_substr') ? mb_substr($note, 0, 500, 'UTF-8') : substr($note, 0, 500);
    $stmt->bind_param('sssiiss', $editorial, $terms, $imageRights, $eligibleInt, $reviewerId, $note, $externalId);
    $ok = $stmt->execute() && $stmt->affected_rows >= 0;
    $stmt->close();
    return $ok;
}
