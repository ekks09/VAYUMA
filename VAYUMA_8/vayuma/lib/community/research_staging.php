<?php
/** Metadata-only, idempotent persistence for configured public research sources. */
declare(strict_types=1);

require_once __DIR__ . '/research_policy.php';
require_once __DIR__ . '/research_image.php';

/**
 * Persist harvested metadata into community_research_sources (the persistent
 * TiDB store). Editorial state comes from vayuma_research_editorial_decision();
 * image permission comes from vayuma_research_grant_for_url() plus the ingest probe.
 * This function never decides policy itself.
 *
 * Write model (no harvest can overwrite an editorial decision):
 *  1. INSERT writes the safe defaults for the four decision columns as literal SQL
 *     (VAYUMA_RESEARCH_SAFE_INSERT_VALUES). A new row is never publicly visible
 *     before its policy is applied.
 *  2. Only a fresh insert (affected_rows === 1) gets the policy values, through an
 *     UPDATE guarded by reviewed_by IS NULL, in the same transaction.
 *  3. A retry (a duplicate external_id) refreshes descriptive columns only. The
 *     decision columns are not in the upsert's update clause at all.
 *
 * @param array{transport?:callable, resolver?:callable}|null $imageProbe injected for tests;
 *        null uses the real HTTPS transport and DNS resolver. Dry runs never probe.
 */
/**
 * Safe insert defaults for the decision columns, as SQL. Must match the DDL defaults
 * in database/migrations/2026_12_community_research_queue.sql (editorial needs_review,
 * terms unknown, image rights unverified, eligible 0). Order is significant.
 */
const VAYUMA_RESEARCH_SAFE_INSERT_VALUES = "'needs_review','unknown','unverified',0";
const VAYUMA_RESEARCH_SAFE_INSERT_COLUMNS = ['editorial_status', 'source_terms_status', 'image_rights_status', 'public_feed_eligible'];

function vayuma_community_stage_research_metadata(string $jsonlPath, string $manifestPath, mysqli $conn, bool $dryRun = false, ?array $imageProbe = null): array
{
    $stats = ['fetched_count' => 0, 'filtered_host_count' => 0, 'upserted_count' => 0,
        'skipped_existing_count' => 0, 'http_status' => null, 'db_error' => null,
        'manifest_mismatches' => [], 'inserted_count' => 0, 'refreshed_count' => 0,
        'invalid_count' => 0, 'validated_count' => 0, 'dry_run' => $dryRun,
        'policy' => ['approved' => 0, 'needs_review' => 0, 'rejected' => 0],
        'images_kept' => 0, 'images_dropped' => 0, 'images_would_probe' => 0,
        'image_reasons' => [], 'duplicate_syndication_count' => 0];
    $manifest = json_decode((string)@file_get_contents($manifestPath), true);
    if (!is_array($manifest) || !is_array($manifest['sources'] ?? null)) {
        throw new RuntimeException('source_manifest_invalid');
    }
    $grantsBySource = vayuma_research_source_grants($manifest);
    $allowed = [];
    foreach ($manifest['sources'] as $source) {
        if (!is_array($source) || empty($source['enabled']) || empty($source['public_feed_eligible'])) continue;
        $allowed[(string)$source['id']] = [
            'name' => (string)$source['name'],
            'hosts' => array_map('strtolower', (array)($source['allowed_hosts'] ?? [])),
            // Publication authority is NOT the manifest. The Python manifest's auto_publish flag
            // never authorises publication: every staged item waits for an explicit editorial
            // decision (api/admin/community/review_source.php). Fail closed.
            'auto_publish' => false,
            'terms_status' => (string)($source['terms_status'] ?? 'unknown'),
            'terms_basis' => substr((string)($source['terms_basis'] ?? ''), 0, 255),
        ];
    }
    if (!is_file($jsonlPath)) throw new RuntimeException('fetched_metadata_missing');

    $transport = $imageProbe['transport'] ?? 'vayuma_research_http_transport';
    $resolver = $imageProbe['resolver'] ?? 'vayuma_research_dns_resolver';

    // Insert column list: identity, descriptive text (refreshed on retry), and the
    // terms basis. The four decision columns are written as literal safe defaults.
    $plainUpdate = ['source_name', 'source_url', 'title', 'excerpt', 'published_at', 'category', 'county_mentions',
        'crop_mentions', 'discussion_prompt', 'harvested_at', 'relevance_score', 'canonical_key'];
    $insertBound = ['external_id', ...$plainUpdate, 'terms_basis'];
    // Policy columns: written by the guarded UPDATE for fresh rows only, never by a retry.
    $policyColumns = ['content_format', 'policy_reason', 'source_image_url', 'image_host', 'image_width',
        'image_height', 'image_content_type', 'image_licence', 'image_kind', 'image_rights_basis',
        'image_verified_at', 'image_attribution'];
    $policyAll = [...VAYUMA_RESEARCH_SAFE_INSERT_COLUMNS, ...$policyColumns];

    // Build the VALUES list in column order. The four safe columns are emitted as the
    // literal constant in one place; no value for them is ever bound.
    $insertColumns = [...$insertBound, ...VAYUMA_RESEARCH_SAFE_INSERT_COLUMNS];
    $valueTokens = [];
    foreach ($insertColumns as $c) {
        if ($c === 'editorial_status') { $valueTokens[] = VAYUMA_RESEARCH_SAFE_INSERT_VALUES; continue; }
        if (in_array($c, VAYUMA_RESEARCH_SAFE_INSERT_COLUMNS, true)) continue;
        $valueTokens[] = '?';
    }
    $update = [];
    foreach ($plainUpdate as $c) $update[] = "$c=VALUES($c)";
    $sql = 'INSERT INTO community_research_sources (' . implode(',', $insertColumns) . ') VALUES ('
        . implode(',', $valueTokens) . ') ON DUPLICATE KEY UPDATE ' . implode(',', $update);
    $stmt = $conn->prepare($sql);
    if (!$stmt) throw new RuntimeException('research_prepare_failed');
    $policySql = 'UPDATE community_research_sources SET ' . implode(',', array_map(
        static fn(string $c): string => "$c=?", $policyAll)) . ' WHERE external_id=? AND reviewed_by IS NULL';
    $policyStmt = $conn->prepare($policySql);
    if (!$policyStmt) { $stmt->close(); throw new RuntimeException('research_prepare_failed'); }
    $dupStmt = $conn->prepare('SELECT external_id FROM community_research_sources WHERE canonical_key = ? AND external_id <> ? LIMIT 1');
    if (!$dupStmt) { $stmt->close(); $policyStmt->close(); throw new RuntimeException('research_prepare_failed'); }

    $probeCache = [];
    if (!$dryRun) $conn->begin_transaction();
    $handle = @fopen($jsonlPath, 'rb');
    if (!$handle) { if (!$dryRun) $conn->rollback(); $stmt->close(); $dupStmt->close(); throw new RuntimeException('fetched_metadata_unreadable'); }
    $seenCanonical = [];
    $harvestedAt = gmdate('Y-m-d H:i:s');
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
            $canonical = vayuma_research_canonical_key($title, $published);

            // Image: the candidate needs its own verified grant, then an ingest probe.
            $imageCandidate = trim((string)($record['image_url'] ?? ''));
            $image = ['verified' => false, 'reason' => $imageCandidate === '' ? 'no_candidate' : 'no_verified_grant'];
            $grant = $imageCandidate !== '' ? vayuma_research_grant_for_url($imageCandidate, [$sourceId => $grantsBySource[$sourceId] ?? ['hosts' => [], 'grants' => []]]) : null;
            if ($grant !== null) {
                if ($dryRun) {
                    $stats['images_would_probe']++;
                    $image = ['verified' => false, 'reason' => 'dry_run_unprobed'];
                } else {
                    if (!isset($probeCache[$imageCandidate])) {
                        $probeCache[$imageCandidate] = vayuma_research_image_probe(
                            $imageCandidate, $transport, $resolver, [$grant['host']]);
                    }
                    $probe = $probeCache[$imageCandidate];
                    $image = $probe['ok']
                        ? ['verified' => true, 'reason' => 'verified', 'grant' => $grant, 'probe' => $probe]
                        : ['verified' => false, 'reason' => $probe['reason']];
                }
            }

            $decision = vayuma_research_editorial_decision(
                ['title' => $title, 'excerpt' => $excerpt, 'published_at' => $published,
                    'image_url' => $imageCandidate, 'image_verified' => $image['verified']],
                ['auto_publish' => $source['auto_publish'], 'terms_status' => $source['terms_status'], 'image_rights' => 'not_provided']
            );
            $imageOn = $decision['image_allowed'];
            $imageFields = $imageOn ? [
                'source_image_url' => substr($imageCandidate, 0, 1200),
                'image_host' => $grant['host'],
                'image_width' => (int)$image['probe']['width'],
                'image_height' => (int)$image['probe']['height'],
                'image_content_type' => (string)$image['probe']['content_type'],
                'image_licence' => $grant['licence'],
                'image_kind' => $grant['kind'],
                'image_rights_basis' => substr($grant['basis'], 0, 255),
                'image_verified_at' => $harvestedAt,
                'image_attribution' => $grant['attribution'],
            ] : [
                'source_image_url' => null, 'image_host' => null, 'image_width' => null, 'image_height' => null,
                'image_content_type' => null, 'image_licence' => null, 'image_kind' => null,
                'image_rights_basis' => null, 'image_verified_at' => null, 'image_attribution' => null,
            ];
            $stats['image_reasons'][$image['reason']] = ($stats['image_reasons'][$image['reason']] ?? 0) + 1;

            // Syndication dedupe: the same story from another publisher on the same day is not stored twice.
            if (isset($seenCanonical[$canonical]) && $seenCanonical[$canonical] !== $identity) {
                $stats['duplicate_syndication_count']++;
                continue;
            }
            $dupStmt->bind_param('ss', $canonical, $identity);
            $dupStmt->execute();
            $dupResult = $dupStmt->get_result();
            $isDuplicate = $dupResult && $dupResult->fetch_row() !== null;
            if ($dupResult) $dupResult->free();
            if ($isDuplicate) {
                $stats['duplicate_syndication_count']++;
                continue;
            }
            $seenCanonical[$canonical] = $identity;
            $stats['policy'][$decision['editorial_status']] = ($stats['policy'][$decision['editorial_status']] ?? 0) + 1;
            if ($imageOn) { $stats['images_kept']++; }
            elseif ($imageCandidate !== '') { $stats['images_dropped']++; }

            $values = array_merge(
                ['external_id' => $identity, 'source_name' => $source['name'], 'source_url' => $url, 'title' => $title,
                    'excerpt' => $excerpt, 'published_at' => $published, 'category' => $category,
                    'county_mentions' => $counties, 'crop_mentions' => $crops, 'discussion_prompt' => $prompt,
                    'harvested_at' => $harvestedAt, 'relevance_score' => (float)$decision['relevance_score'],
                    'canonical_key' => $canonical, 'terms_basis' => $source['terms_basis']],
                $imageFields
            );
            $policyValues = array_merge(
                ['editorial_status' => $decision['editorial_status'],
                    'source_terms_status' => $decision['source_terms_status'],
                    'image_rights_status' => $decision['image_rights_status'],
                    'public_feed_eligible' => (int)$decision['public_feed_eligible'],
                    'content_format' => $imageOn ? 'image' : 'text',
                    'policy_reason' => $decision['policy_reason']],
                $imageFields
            );
            $stats['validated_count']++;
            if ($dryRun) { continue; }

            $ordered = [];
            foreach ($insertColumns as $c) {
                if (!in_array($c, VAYUMA_RESEARCH_SAFE_INSERT_COLUMNS, true)) $ordered[] = $values[$c];
            }
            $stmt->bind_param(vayuma_research_bind_types($ordered), ...$ordered);
            if (!$stmt->execute()) throw new RuntimeException('research_upsert_failed');
            $stats['upserted_count']++;
            if ($stmt->affected_rows === 1) {
                // Fresh row: apply the policy, guarded so it can never touch a reviewed row.
                $stats['inserted_count']++;
                $policyOrdered = [];
                foreach ($policyAll as $c) $policyOrdered[] = $policyValues[$c];
                $policyOrdered[] = $identity;
                $policyStmt->bind_param(vayuma_research_bind_types($policyOrdered), ...$policyOrdered);
                if (!$policyStmt->execute()) throw new RuntimeException('research_policy_failed');
            } else {
                $stats['refreshed_count']++;
            }
        }
        fclose($handle);
        if (!$dryRun && !$conn->commit()) throw new RuntimeException('research_commit_failed');
    } catch (Throwable $error) {
        if (is_resource($handle)) fclose($handle);
        if (!$dryRun) $conn->rollback();
        $stmt->close();
        $policyStmt->close();
        $dupStmt->close();
        throw $error;
    }
    $stmt->close();
    $policyStmt->close();
    $dupStmt->close();
    return $stats;
}

/**
 * Review one stored research record. Kept for existing callers; delegates the write to
 * vayuma_research_review_apply() (research_review.php), which runs in one transaction and
 * writes a before/after audit row. The gates below are the same ones the admin endpoint uses.
 */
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
    require_once __DIR__ . '/research_review.php';
    $decision = vayuma_research_review_normalize([
        'external_id' => $externalId, 'editorial_status' => $editorial, 'source_terms_status' => $terms,
        'image_rights_status' => $imageRights, 'public_feed_eligible' => $eligible, 'review_note' => $note,
    ]);
    if (is_string($decision)) {
        return false;
    }
    $result = vayuma_research_review_apply($conn, $decision, $reviewerId, gmdate('Y-m-d H:i:s'));
    return $result['ok'] === true;
}

/** mysqli bind types for an ordered list of bound values. */
function vayuma_research_bind_types(array $ordered): string
{
    $types = '';
    foreach ($ordered as $v) $types .= is_int($v) ? 'i' : (is_float($v) ? 'd' : 's');
    return $types;
}
