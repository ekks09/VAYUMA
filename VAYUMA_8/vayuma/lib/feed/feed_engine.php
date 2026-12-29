<?php
declare(strict_types=1);

/**
 * VAYUMA community feed — ingestion engine.
 *
 * All state lives in TiDB: sources, items, daily usage, runs and the lease
 * lock. Nothing is written to container disk, so deploys and restarts cannot
 * lose the feed.
 *
 * Flow: acquire lease -> load approved sources -> fetch (conditional GET,
 * retries, host-pinned redirects, rate limit) -> parse -> de-duplicate ->
 * source policy -> image gate -> insert new rows up to today's cap -> record
 * usage and run telemetry -> release lease.
 */

require_once __DIR__ . '/feed_policy.php';

const VAYUMA_FEED_LOCK_NAME = 'vayuma_feed_ingest';
const VAYUMA_FEED_LOCK_TTL = 900;
const VAYUMA_FEED_STALE_RUN_SECONDS = 7200;

/** Upper bound per HTTP page for each connector (the APIs' own maximums). */
function vayuma_feed_page_limit(string $connector): int
{
    return match ($connector) {
        'openalex' => 200,
        'crossref' => 200,
        default => 100,
    };
}

/**
 * Fetch one URL. HTTPS only, redirects must stay on the same host, and
 * 429/5xx responses are retried with backoff. A 304 means "unchanged".
 *
 * @return array{status:int, body:string, etag:?string, last_modified:?string}
 */
function vayuma_feed_http_get(string $url, ?string $etag = null, ?string $lastModified = null, int $timeout = 15): array
{
    if (!preg_match('#^https://#i', $url)) {
        throw new RuntimeException('Only HTTPS feeds are fetched.');
    }
    $host = (string)parse_url($url, PHP_URL_HOST);
    $contact = trim((string)(getenv('FEED_CONTACT') ?: 'VAYUMA'));
    $headers = ['Accept: application/rss+xml, application/atom+xml, application/json;q=0.9, */*;q=0.5'];
    if ($etag !== null && $etag !== '') {
        $headers[] = 'If-None-Match: ' . $etag;
    }
    if ($lastModified !== null && $lastModified !== '') {
        $headers[] = 'If-Modified-Since: ' . $lastModified;
    }

    $attempts = 3;
    for ($attempt = 1; $attempt <= $attempts; $attempt++) {
        $responseHeaders = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIRECT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => 'VAYUMA-FeedBot/1.0 (' . $contact . '; metadata only)',
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders): int {
                $colon = strpos($line, ':');
                if ($colon !== false) {
                    $responseHeaders[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
                }
                return strlen($line);
            },
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $finalHost = (string)parse_url((string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL), PHP_URL_HOST);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($finalHost !== $host) {
            throw new RuntimeException('Redirect left the source host.');
        }
        if ($body === false) {
            if ($attempt === $attempts) {
                throw new RuntimeException('Network error: ' . $curlError);
            }
            sleep(min(8, 2 ** $attempt));
            continue;
        }
        if ($status === 304) {
            return ['status' => 304, 'body' => '', 'etag' => $etag, 'last_modified' => $lastModified];
        }
        if ($status >= 200 && $status < 300) {
            return [
                'status' => $status,
                'body' => (string)$body,
                'etag' => $responseHeaders['etag'] ?? null,
                'last_modified' => $responseHeaders['last-modified'] ?? null,
            ];
        }
        if (($status === 429 || $status >= 500) && $attempt < $attempts) {
            sleep(min(10, 2 ** $attempt));
            continue;
        }
        throw new RuntimeException('HTTP ' . $status);
    }
    throw new RuntimeException('Fetch failed.');
}

/** URL for one page of a connector. RSS and Atom are a single fetch. */
function vayuma_feed_page_url(array $source, int $page): string
{
    $base = (string)$source['endpoint_url'];
    $connector = (string)$source['connector_type'];
    $size = max(1, min(vayuma_feed_page_limit($connector), (int)$source['page_size']));
    $extra = match ($connector) {
        'openalex' => ['per-page' => $size, 'page' => $page + 1],
        'crossref' => ['rows' => $size, 'offset' => $page * $size],
        default => [],
    };
    if ($extra === []) {
        return $base;
    }
    return $base . (str_contains($base, '?') ? '&' : '?') . http_build_query($extra);
}

/**
 * Parse a connector response into normalised items. Each item has:
 * external_id, title, body, source_url, published_at (UTC).
 * Abstracts are deliberately never read: Crossref abstracts are publisher
 * copyright, and OpenAlex abstracts are not needed for a metadata credit.
 *
 * @return list<array{external_id:string,title:string,body:string,source_url:?string,published_at:string}>
 */
function vayuma_feed_parse(string $connector, string $body, int $nowTs): array
{
    return match ($connector) {
        'rss', 'atom' => vayuma_feed_parse_xml($body, $nowTs),
        'openalex' => vayuma_feed_parse_openalex($body, $nowTs),
        'crossref' => vayuma_feed_parse_crossref($body, $nowTs),
        default => throw new RuntimeException('Unknown connector.'),
    };
}

/** @return list<array<string,mixed>> */
function vayuma_feed_parse_xml(string $xml, int $nowTs): array
{
    // LIBXML_NONET blocks network entity loads. No LIBXML_NOENT, so no entity expansion.
    $doc = @simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
    if ($doc === false) {
        throw new RuntimeException('Malformed feed XML.');
    }
    $out = [];
    if (isset($doc->channel->item)) {
        foreach ($doc->channel->item as $item) {
            $link = trim((string)$item->link);
            $out[] = [
                'external_id' => trim((string)($item->guid ?? '')) ?: $link,
                'title' => vayuma_feed_clean_text((string)$item->title, VAYUMA_FEED_TITLE_MAX),
                'body' => vayuma_feed_clean_text((string)$item->description, VAYUMA_FEED_BODY_MAX),
                'source_url' => vayuma_feed_source_url($link),
                'published_at' => vayuma_feed_parse_date((string)$item->pubDate, $nowTs),
            ];
        }
        return $out;
    }
    foreach ($doc->entry ?? [] as $entry) {
        $link = '';
        foreach ($entry->link ?? [] as $candidate) {
            $rel = (string)$candidate['rel'];
            if ($rel === '' || $rel === 'alternate') {
                $link = (string)$candidate['href'];
                break;
            }
        }
        $date = trim((string)$entry->published) ?: trim((string)$entry->updated);
        $out[] = [
            'external_id' => trim((string)$entry->id) ?: $link,
            'title' => vayuma_feed_clean_text((string)$entry->title, VAYUMA_FEED_TITLE_MAX),
            'body' => vayuma_feed_clean_text((string)$entry->summary, VAYUMA_FEED_BODY_MAX),
            'source_url' => vayuma_feed_source_url($link),
            'published_at' => vayuma_feed_parse_date($date, $nowTs),
        ];
    }
    return $out;
}

/** @return list<array<string,mixed>> */
function vayuma_feed_parse_openalex(string $json, int $nowTs): array
{
    $data = json_decode($json, true);
    if (!is_array($data)) {
        throw new RuntimeException('Malformed OpenAlex response.');
    }
    $out = [];
    foreach (($data['results'] ?? []) as $work) {
        if (!is_array($work)) {
            continue;
        }
        $location = is_array($work['primary_location'] ?? null) ? $work['primary_location'] : [];
        $journal = (string)(($location['source']['display_name'] ?? '') ?: '');
        $link = (string)(($location['landing_page_url'] ?? '') ?: ($work['doi'] ?? '') ?: ($work['id'] ?? ''));
        $out[] = [
            'external_id' => (string)($work['id'] ?? $link),
            'title' => vayuma_feed_clean_text((string)($work['title'] ?? $work['display_name'] ?? ''), VAYUMA_FEED_TITLE_MAX),
            'body' => $journal !== ''
                ? vayuma_feed_clean_text('Published in ' . $journal . '.', VAYUMA_FEED_BODY_MAX)
                : 'Open scholarly metadata record.',
            'source_url' => vayuma_feed_source_url($link),
            'published_at' => vayuma_feed_parse_date((string)($work['publication_date'] ?? ''), $nowTs),
        ];
    }
    return $out;
}

/** @return list<array<string,mixed>> */
function vayuma_feed_parse_crossref(string $json, int $nowTs): array
{
    $data = json_decode($json, true);
    if (!is_array($data)) {
        throw new RuntimeException('Malformed Crossref response.');
    }
    $out = [];
    foreach (($data['message']['items'] ?? []) as $work) {
        if (!is_array($work)) {
            continue;
        }
        $title = is_array($work['title'] ?? null) ? (string)($work['title'][0] ?? '') : '';
        $journal = is_array($work['container-title'] ?? null) ? (string)($work['container-title'][0] ?? '') : '';
        $doi = (string)($work['DOI'] ?? '');
        $link = (string)($work['URL'] ?? ($doi !== '' ? 'https://doi.org/' . $doi : ''));
        $dateParts = $work['published']['date-parts'][0] ?? $work['issued']['date-parts'][0] ?? null;
        $date = is_array($dateParts) && isset($dateParts[0])
            ? implode('-', array_map(static fn($p): string => str_pad((string)(int)$p, 2, '0', STR_PAD_LEFT), array_pad($dateParts, 3, 1)))
            : '';
        $out[] = [
            'external_id' => $doi !== '' ? $doi : $link,
            'title' => vayuma_feed_clean_text($title, VAYUMA_FEED_TITLE_MAX),
            'body' => $journal !== ''
                ? vayuma_feed_clean_text('Published in ' . $journal . '.', VAYUMA_FEED_BODY_MAX)
                : 'Open scholarly metadata record.',
            'source_url' => vayuma_feed_source_url($link),
            'published_at' => vayuma_feed_parse_date($date, $nowTs),
        ];
    }
    return $out;
}

/** Schema check: feed tables exist. Returns false instead of throwing. */
function vayuma_feed_tables_ready(mysqli $conn): bool
{
    try {
        $r = $conn->query("SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('feed_sources','feed_items','feed_source_daily_usage','feed_ingestion_runs','feed_ingestion_locks')");
        $row = $r ? $r->fetch_assoc() : null;
        return (int)($row['n'] ?? 0) === 5;
    } catch (Throwable) {
        return false;
    }
}

/** Lease lock. Returns true only for the single run that holds it. */
function vayuma_feed_lock_acquire(mysqli $conn, string $runId, int $ttl): bool
{
    $ttl = max(60, $ttl);
    $take = $conn->prepare('UPDATE feed_ingestion_locks SET owner_run_id = ?, expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? SECOND) WHERE lock_name = ? AND expires_at <= UTC_TIMESTAMP()');
    $take->bind_param('sis', $runId, $ttl, VAYUMA_FEED_LOCK_NAME);
    $take->execute();
    $taken = $conn->affected_rows === 1;
    $take->close();
    if ($taken) {
        return true;
    }
    $insert = $conn->prepare('INSERT IGNORE INTO feed_ingestion_locks (lock_name, owner_run_id, expires_at) VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? SECOND))');
    $insert->bind_param('ssi', VAYUMA_FEED_LOCK_NAME, $runId, $ttl);
    $insert->execute();
    $inserted = $conn->affected_rows === 1;
    $insert->close();
    return $inserted;
}

function vayuma_feed_lock_release(mysqli $conn, string $runId): void
{
    $stmt = $conn->prepare('DELETE FROM feed_ingestion_locks WHERE lock_name = ? AND owner_run_id = ?');
    $stmt->bind_param('ss', VAYUMA_FEED_LOCK_NAME, $runId);
    $stmt->execute();
    $stmt->close();
}

/**
 * Create the sources that are missing from the code registry. Existing rows
 * are never touched, so policy, caps and enablement stay under the database's
 * control after the first insert.
 */
function vayuma_feed_seed_sources(mysqli $conn, array $registry): void
{
    $stmt = $conn->prepare('INSERT IGNORE INTO feed_sources (source_key, display_name, connector_type, endpoint_url, page_size, max_pages, terms_reviewed_at, policy_status, auto_publish, default_image_rights, daily_cap, rate_limit_rpm, enabled) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($registry as $s) {
        $terms = $s['terms_reviewed_at'] ?? null;
        $stmt->bind_param(
            'ssssiissisiii',
            $s['source_key'], $s['display_name'], $s['connector_type'], $s['endpoint_url'],
            $s['page_size'], $s['max_pages'], $terms, $s['policy_status'], $s['auto_publish'],
            $s['default_image_rights'], $s['daily_cap'], $s['rate_limit_rpm'], $s['enabled']
        );
        $stmt->execute();
    }
    $stmt->close();
}

/**
 * Run one ingestion. Returns a summary array and never prints secrets.
 * $dryRun fetches and evaluates everything but writes nothing.
 */
function vayuma_feed_ingest_run(mysqli $conn, string $trigger, ?string $onlySourceKey = null, bool $dryRun = false, ?array $registry = null): array
{
    if (!vayuma_feed_tables_ready($conn)) {
        throw new RuntimeException('Feed tables are missing. Apply database/migrations/2026_12_29_feed_engine.sql first.');
    }
    $raw = random_bytes(16);
    $raw[6] = chr((ord($raw[6]) & 0x0f) | 0x40); // RFC 4122 version 4
    $raw[8] = chr((ord($raw[8]) & 0x3f) | 0x80); // RFC 4122 variant
    $hex = bin2hex($raw);
    $runId = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split($hex, 4));
    // A dry run writes nothing: no lock row, no run record, no seed, no usage.
    if (!$dryRun && !vayuma_feed_lock_acquire($conn, $runId, VAYUMA_FEED_LOCK_TTL)) {
        throw new RuntimeException('Another feed ingestion run holds the lock.');
    }

    $totals = ['fetched' => 0, 'published' => 0, 'pending_review' => 0, 'skipped_cap' => 0, 'errors' => 0];
    $errors = [];
    try {
        if (!$dryRun) {
        $reap = $conn->prepare("UPDATE feed_ingestion_runs SET status = 'failed', finished_at = UTC_TIMESTAMP(), error_summary = 'Reaped stale running ingestion' WHERE status = 'running' AND started_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? SECOND)");
        $staleSeconds = VAYUMA_FEED_STALE_RUN_SECONDS;
        $reap->bind_param('i', $staleSeconds);
        $reap->execute();
        $reap->close();

        $insertRun = $conn->prepare("INSERT INTO feed_ingestion_runs (run_id, trigger_type, status, started_at) VALUES (?, ?, 'running', UTC_TIMESTAMP())");
        $insertRun->bind_param('ss', $runId, $trigger);
        $insertRun->execute();
        $insertRun->close();

        if ($registry !== null) {
            vayuma_feed_seed_sources($conn, $registry);
        }
        }

        $sql = "SELECT id, source_key, display_name, connector_type, endpoint_url, page_size, max_pages, policy_status, auto_publish, default_image_rights, daily_cap, rate_limit_rpm, etag, last_modified FROM feed_sources WHERE enabled = 1 AND policy_status IN ('pending', 'approved')";
        $params = [];
        if ($onlySourceKey !== null && $onlySourceKey !== '') {
            $sql .= ' AND source_key = ?';
            $params[] = $onlySourceKey;
        }
        $sql .= ' ORDER BY id';
        $stmt = $conn->prepare($sql);
        if ($params !== []) {
            $stmt->bind_param('s', $params[0]);
        }
        $stmt->execute();
        $sources = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $usageDate = gmdate('Y-m-d');
        $nowTs = time();
        foreach ($sources as $source) {
            $sourceId = (int)$source['id'];
            $dailyCap = max(0, (int)$source['daily_cap']);
            $accepted = vayuma_feed_accepted_today($conn, $sourceId, $usageDate);
            $remaining = vayuma_feed_remaining_cap($dailyCap, $accepted);
            if ($remaining <= 0) {
                continue;
            }
            try {
                $fetch = vayuma_feed_fetch_source($source, $nowTs, $dryRun);
                if ($fetch['not_modified']) {
                    if (!$dryRun) {
                        vayuma_feed_mark_success($conn, $sourceId, $fetch['etag'], $fetch['last_modified']);
                    }
                    continue;
                }
                $items = $fetch['items'];
                $fetched = count($items);
                $totals['fetched'] += $fetched;
                $sourceAccepted = 0;
                $sourceSkipped = 0;

                foreach ($items as $item) {
                    if ($sourceAccepted >= $remaining) {
                        $sourceSkipped++;
                        continue;
                    }
                    if ($item['title'] === '' || $item['source_url'] === null) {
                        continue;
                    }
                    $rights = (string)$source['default_image_rights'];
                    $status = vayuma_feed_item_status((string)$source['policy_status'], (bool)$source['auto_publish']);
                    $hash = vayuma_feed_canonical_hash((string)$source['source_key'], $item['source_url'], $item['title'], $item['body']);
                    if ($dryRun) {
                        $inserted = true;
                    } else {
                        $inserted = vayuma_feed_insert_item($conn, $sourceId, (string)$source['display_name'], $item, $hash, $status, $rights);
                    }
                    if (!$inserted) {
                        continue;
                    }
                    $sourceAccepted++;
                    if ($status === 'published') {
                        $totals['published']++;
                    } else {
                        $totals['pending_review']++;
                    }
                }
                $totals['skipped_cap'] += $sourceSkipped;

                if (!$dryRun) {
                    vayuma_feed_record_usage($conn, $sourceId, $usageDate, $fetched, $sourceAccepted, $sourceSkipped);
                    vayuma_feed_mark_success($conn, $sourceId, $fetch['etag'], $fetch['last_modified']);
                }
            } catch (Throwable $e) {
                $totals['errors']++;
                $message = (string)$source['source_key'] . ': ' . $e->getMessage();
                $errors[] = $message;
                if (!$dryRun) {
                    vayuma_feed_mark_failure($conn, $sourceId, $message);
                }
            }
        }

        $worked = $totals['published'] + $totals['pending_review'];
        $status = $totals['errors'] === 0 ? 'success' : ($worked > 0 ? 'partial' : 'failed');
        if (!$dryRun) {
            vayuma_feed_finish_run($conn, $runId, $status, $totals, $errors);
        }
        return ['run_id' => $runId, 'status' => $status, 'dry_run' => $dryRun, 'totals' => $totals];
    } catch (Throwable $fatal) {
        $errors[] = 'FATAL: ' . get_class($fatal);
        if (!$dryRun) {
            vayuma_feed_finish_run($conn, $runId, 'failed', $totals, $errors);
        }
        throw $fatal;
    } finally {
        if (!$dryRun) {
            vayuma_feed_lock_release($conn, $runId);
        }
    }
}

/** @return array{items:list<array<string,mixed>>, not_modified:bool, etag:?string, last_modified:?string} */
function vayuma_feed_fetch_source(array $source, int $nowTs, bool $dryRun): array
{
    $connector = (string)$source['connector_type'];
    $pages = in_array($connector, ['rss', 'atom'], true) ? 1 : max(1, min(10, (int)$source['max_pages']));
    $rpm = max(1, (int)$source['rate_limit_rpm']);
    $items = [];
    $etag = null;
    $lastModified = null;

    for ($page = 0; $page < $pages; $page++) {
        $url = vayuma_feed_page_url($source, $page);
        $validatorEtag = $page === 0 ? ($source['etag'] ?? null) : null;
        $validatorModified = $page === 0 ? ($source['last_modified'] ?? null) : null;
        $response = vayuma_feed_http_get($url, $validatorEtag, $validatorModified);
        if ($response['status'] === 304) {
            return ['items' => [], 'not_modified' => true, 'etag' => $response['etag'], 'last_modified' => $response['last_modified']];
        }
        if ($page === 0) {
            $etag = $response['etag'];
            $lastModified = $response['last_modified'];
        }
        $parsed = vayuma_feed_parse($connector, $response['body'], $nowTs);
        if ($parsed === []) {
            break;
        }
        array_push($items, ...$parsed);
        if ($page + 1 < $pages) {
            usleep((int)min(3000000, 60000000 / $rpm));
        }
    }
    return ['items' => $items, 'not_modified' => false, 'etag' => $etag, 'last_modified' => $lastModified];
}

function vayuma_feed_accepted_today(mysqli $conn, int $sourceId, string $usageDate): int
{
    $stmt = $conn->prepare('SELECT accepted_count FROM feed_source_daily_usage WHERE source_id = ? AND usage_date = ? LIMIT 1');
    $stmt->bind_param('is', $sourceId, $usageDate);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (int)($row['accepted_count'] ?? 0);
}

/**
 * Insert one item. Returns true only when a NEW row was created, so re-seen
 * items never count toward the daily cap a second time.
 */
function vayuma_feed_insert_item(mysqli $conn, int $sourceId, string $sourceName, array $item, string $hash, string $status, string $rights): bool
{
    $imageUrl = null;
    $imageCredit = null;
    $rightsForRow = $rights === 'verified_reusable' ? $rights : 'none';
    $externalId = mb_substr((string)$item['external_id'], 0, 255);
    $publishedAt = (string)$item['published_at'];
    $stmt = $conn->prepare(
        'INSERT INTO feed_items (source_id, item_kind, external_id, canonical_hash, title, body_text, source_name, source_url, image_url, image_rights_status, image_credit, status, published_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE updated_at = updated_at'
    );
    $kind = 'external';
    $title = (string)$item['title'];
    $body = (string)$item['body'];
    $sourceUrl = (string)$item['source_url'];
    $name = mb_substr($sourceName, 0, 255);
    $stmt->bind_param('issssssssssss', $sourceId, $kind, $externalId, $hash, $title, $body, $name, $sourceUrl, $imageUrl, $rightsForRow, $imageCredit, $status, $publishedAt);
    $stmt->execute();
    $created = $conn->affected_rows === 1;
    $stmt->close();
    return $created;
}

function vayuma_feed_record_usage(mysqli $conn, int $sourceId, string $usageDate, int $fetched, int $accepted, int $skipped): void
{
    $stmt = $conn->prepare(
        'INSERT INTO feed_source_daily_usage (source_id, usage_date, fetched_count, accepted_count, skipped_cap_count)
         VALUES (?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE fetched_count = fetched_count + VALUES(fetched_count), accepted_count = accepted_count + VALUES(accepted_count), skipped_cap_count = skipped_cap_count + VALUES(skipped_cap_count)'
    );
    $stmt->bind_param('isiii', $sourceId, $usageDate, $fetched, $accepted, $skipped);
    $stmt->execute();
    $stmt->close();
}

function vayuma_feed_mark_success(mysqli $conn, int $sourceId, ?string $etag, ?string $lastModified): void
{
    $etag = $etag !== null ? mb_substr($etag, 0, 255) : null;
    $lastModified = $lastModified !== null ? mb_substr($lastModified, 0, 255) : null;
    $stmt = $conn->prepare('UPDATE feed_sources SET consecutive_failures = 0, last_error = NULL, last_fetched_at = UTC_TIMESTAMP(), etag = COALESCE(?, etag), last_modified = COALESCE(?, last_modified) WHERE id = ?');
    $stmt->bind_param('ssi', $etag, $lastModified, $sourceId);
    $stmt->execute();
    $stmt->close();
}

function vayuma_feed_mark_failure(mysqli $conn, int $sourceId, string $message): void
{
    $message = mb_substr($message, 0, 2000);
    $stmt = $conn->prepare('UPDATE feed_sources SET consecutive_failures = consecutive_failures + 1, last_error = ?, last_fetched_at = UTC_TIMESTAMP() WHERE id = ?');
    $stmt->bind_param('si', $message, $sourceId);
    $stmt->execute();
    $stmt->close();
}

function vayuma_feed_finish_run(mysqli $conn, string $runId, string $status, array $totals, array $errors): void
{
    $summary = $errors === [] ? null : mb_substr(implode(' | ', $errors), 0, 4000);
    $fetched = (int)$totals['fetched'];
    $published = (int)$totals['published'];
    $pending = (int)$totals['pending_review'];
    $skipped = (int)$totals['skipped_cap'];
    $errorCount = (int)$totals['errors'];
    $stmt = $conn->prepare("UPDATE feed_ingestion_runs SET status = ?, total_fetched = ?, total_published = ?, total_pending_review = ?, total_skipped_cap = ?, total_errors = ?, error_summary = ?, finished_at = UTC_TIMESTAMP() WHERE run_id = ?");
    $stmt->bind_param('siiiiiss', $status, $fetched, $published, $pending, $skipped, $errorCount, $summary, $runId);
    $stmt->execute();
    $stmt->close();
}

/**
 * Items the public feed may show: published, from a source that is still
 * approved. Suspending a source hides its items on the next read.
 *
 * @return list<array<string,mixed>>
 */
function vayuma_feed_published_rows(mysqli $conn, int $limit = 300): array
{
    $limit = max(1, min(1000, $limit));
    $stmt = $conn->prepare(
        "SELECT i.id, i.title, i.body_text, i.source_name, i.source_url, i.published_at, s.source_key
         FROM feed_items i
         INNER JOIN feed_sources s ON s.id = i.source_id
         WHERE i.status = 'published' AND s.policy_status = 'approved' AND s.enabled = 1
         ORDER BY i.published_at DESC, i.id DESC
         LIMIT ?"
    );
    $stmt->bind_param('i', $limit);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}
