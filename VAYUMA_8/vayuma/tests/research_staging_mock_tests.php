<?php
/**
 * MOCKED database tests for research_staging.php. These verify the per-record
 * policy decisions and the bound values sent to the INSERT. They do NOT verify
 * TiDB behaviour: no real connection, no real SQL execution. Integration against
 * the hosted database is a separate, unexecuted step.
 * Usage: php tests/research_staging_mock_tests.php
 */
declare(strict_types=1);
require __DIR__ . '/../lib/community/research_staging.php';

$passed = 0; $failed = 0;
function check(bool $ok, string $name, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) { $passed++; echo "PASS  $name\n"; return; }
    $failed++; echo "FAIL  $name" . ($detail !== '' ? "  [$detail]" : '') . "\n";
}

final class FakeResult
{
    public function __construct(private array $rows) {}
    public function fetch_row(): ?array { return $this->rows ? array_values(array_shift($this->rows)) : null; }
    public function free(): void {}
}

final class FakeStmt
{
    public array $bound = [];
    /** @var array<int,mixed> references, as with mysqli::bind_param */
    private array $refs = [];
    public int $affected_rows = 0;
    public function __construct(public string $sql, private FakeConn $conn) {}
    public function bind_param(string $types, mixed &...$vars): bool
    {
        // Like mysqli: keep references and read the values when executed, not when bound.
        $this->refs = $vars;
        $this->bound = [$types, []];
        return true;
    }
    public function execute(): bool
    {
        if (str_starts_with(ltrim($this->sql), 'SELECT')) { return true; }
        $snapshot = [];
        foreach ($this->refs as $v) { $snapshot[] = $v; }
        if (str_starts_with(ltrim($this->sql), 'UPDATE community_research_sources SET')) {
            // Policy UPDATE: the external_id is the last bound value (WHERE external_id=?).
            $externalId = end($snapshot);
            foreach ($this->conn->inserts as $i => $row) {
                if ((named_insert_base($row)['external_id'] ?? null) === $externalId) {
                    $this->conn->inserts[$i]['updates'][] = ['sql' => $this->sql, 'values' => $snapshot];
                    $this->affected_rows = 1;
                    return true;
                }
            }
            $this->affected_rows = 0;
            return true;
        }
        $this->conn->inserts[] = ['sql' => $this->sql, 'types' => $this->bound[0], 'values' => $snapshot, 'updates' => []];
        $this->affected_rows = 1;
        return true;
    }
    public function get_result(): FakeResult
    {
        $canon = $this->refs[0] ?? '';
        $rows = [];
        foreach ($this->conn->inserts as $i) {
            if (($i['named']['canonical_key'] ?? null) === $canon) { $rows[] = ['x']; break; }
        }
        return new FakeResult($rows);
    }
    public function close(): bool { return true; }
}

final class FakeConn extends mysqli
{
    public array $inserts = [];
    public int $commits = 0;
    public int $rollbacks = 0;
    public function __construct() {}
    #[\ReturnTypeWillChange]
    public function prepare(string $query, ...$rest) { return new FakeStmt($query, $this); }
    public function begin_transaction(int $flags = 0, ?string $name = null): bool { return true; }
    public function commit(int $flags = 0, ?string $name = null): bool { $this->commits++; return true; }
    public function rollback(int $flags = 0, ?string $name = null): bool { $this->rollbacks++; return true; }
}

/**
 * Map an INSERT to column => value using the column list AND the VALUES list in the
 * SQL itself. A '?' takes the next bound value; a quoted token or a number is a literal
 * written in the SQL (the safe insert defaults). Fails loudly on any mismatch.
 */
function named_insert_base(array $insert): array
{
    if (!preg_match('/INSERT INTO community_research_sources \(([^)]*)\) VALUES \((.*)\) ON DUPLICATE KEY UPDATE/s', $insert['sql'], $m)) {
        throw new RuntimeException('insert shape not recognised');
    }
    $cols = array_map('trim', explode(',', $m[1]));
    preg_match_all("/'[^']*'|\?|[^,\s]+/", $m[2], $tokens);
    $tokens = $tokens[0];
    if (count($tokens) !== count($cols)) throw new RuntimeException('column and value counts differ');
    $row = []; $bound = 0;
    foreach ($cols as $i => $col) {
        $t = $tokens[$i];
        if ($t === '?') { $row[$col] = $insert['values'][$bound++] ?? null; continue; }
        $row[$col] = str_starts_with($t, "'") ? trim($t, "'") : (is_numeric($t) ? $t + 0 : $t);
    }
    if ($bound !== count($insert['values'])) throw new RuntimeException('bound value count differs');
    return $row;
}

/** Final row as the database would hold it: the insert, then each guarded policy UPDATE. */
function named_insert(array $insert): array
{
    $row = named_insert_base($insert);
    foreach ($insert['updates'] ?? [] as $u) {
        preg_match('/SET (.*) WHERE/s', $u['sql'], $m);
        $cols = array_map(static fn(string $p): string => trim(explode('=', $p)[0]), explode(',', $m[1]));
        foreach ($cols as $i => $col) $row[$col] = $u['values'][$i];
    }
    return $row;
}

// --- Fixture manifest and harvest --------------------------------------------
$tmp = sys_get_temp_dir() . '/vayuma_staging_' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);
$tomatoGrant = ['image_url' => 'https://img.example.org/photos/tomato.jpg', 'rights_status' => 'verified_reusable',
    'licence' => 'CC-BY-4.0', 'licence_url' => 'https://creativecommons.org/licenses/by/4.0/', 'kind' => 'photo',
    'visual_category' => 'produce_quality_grading', 'creator' => 'Growers Desk photographer',
    'institution' => 'Verified Source', 'commercial_use' => 'permitted', 'modifications' => 'not_permitted',
    'verification_process' => 'Licence read on the image page and confirmed against the source file',
    'verified_by' => 'Editorial reviewer', 'basis' => 'CC BY 4.0 on the image page, checked 2026-12-20',
    'attribution' => 'Photo: Verified Source / Growers Desk', 'verified_at' => '2026-12-20'];
// The broken file has its own verified grant: the probe must reach the 404, not stop at "no grant".
$missingGrant = $tomatoGrant;
$missingGrant['image_url'] = 'https://img.example.org/photos/missing.jpg';
$missingGrant['visual_category'] = 'growth_stage_harvest';
$missingGrant['creator'] = 'Growers Desk photographer';
$manifest = ['sources' => [
    ['id' => 'fao_news_en', 'name' => 'FAO', 'enabled' => true, 'public_feed_eligible' => true,
     'allowed_hosts' => ['www.fao.org'], 'auto_publish' => true, 'terms_status' => 'reviewed_allowed',
     'terms_basis' => 'https://www.fao.org/contact-us/terms/en/'],
    ['id' => 'kalro_official_feed', 'name' => 'KALRO', 'enabled' => true, 'public_feed_eligible' => true,
     'allowed_hosts' => ['kalro.org'], 'auto_publish' => false, 'terms_status' => 'unknown', 'terms_basis' => ''],
    ['id' => 'verified_img', 'name' => 'Verified Source', 'enabled' => true, 'public_feed_eligible' => true,
     'allowed_hosts' => ['img.example.org'], 'auto_publish' => true, 'terms_status' => 'reviewed_allowed',
     'image_rights' => 'verified_reusable', 'terms_basis' => 'https://img.example.org/terms',
     'image_grants' => [$tomatoGrant, $missingGrant]],
]];
file_put_contents($tmp . '/manifest.json', json_encode($manifest));

$rows = [
    // FAO newsroom, relevant, reviewed, auto, no image -> approved text card
    ['_source_id' => 'fao_news_en', 'source_url' => 'https://www.fao.org/news/a1', 'title' => 'Farmers adopt climate-smart maize and bean irrigation',
     'excerpt' => 'Smallholder crop trials.', 'published_at' => '2026-12-20 08:00:00', 'category' => 'crops', 'image_url' => ''],
    // KALRO, relevant, but terms unknown -> needs_review
    ['_source_id' => 'kalro_official_feed', 'source_url' => 'https://kalro.org/a2', 'title' => 'Dairy cattle feeding practices explained',
     'excerpt' => 'Dairy ration guidance.', 'published_at' => '2026-12-20 09:00:00', 'category' => 'livestock', 'image_url' => ''],
    // Image with its own verified grant, probed OK -> approved image card
    ['_source_id' => 'verified_img', 'source_url' => 'https://img.example.org/a3', 'title' => 'Tomato production techniques for growers',
     'excerpt' => 'Horticulture guidance for farmers.', 'published_at' => '2026-12-20 10:00:00', 'category' => 'crops',
     'image_url' => 'https://img.example.org/photos/tomato.jpg'],
    // Same story syndicated by FAO on the same day -> duplicate, not stored twice
    ['_source_id' => 'fao_news_en', 'source_url' => 'https://www.fao.org/news/a1-copy', 'title' => 'Farmers adopt climate smart maize and bean irrigation!',
     'excerpt' => 'Smallholder crop trials.', 'published_at' => '2026-12-20 17:00:00', 'category' => 'crops', 'image_url' => ''],
    // Off-topic from an approved source -> rejected
    ['_source_id' => 'fao_news_en', 'source_url' => 'https://www.fao.org/news/a4', 'title' => 'Ministers meet about the road budget',
     'excerpt' => 'Budget talks.', 'published_at' => '2026-12-20 11:00:00', 'category' => 'general', 'image_url' => ''],
    // Image on a host with no grant -> dropped, text card kept (source-level flag does not help)
    ['_source_id' => 'verified_img', 'source_url' => 'https://img.example.org/a5', 'title' => 'Poultry housing guidance for farmers',
     'excerpt' => 'Farm housing for chickens.', 'published_at' => '2026-12-20 12:00:00', 'category' => 'livestock',
     'image_url' => 'https://cdn.elsewhere.net/poultry.jpg'],
    // Host not in manifest -> filtered entirely
    ['_source_id' => 'fao_news_en', 'source_url' => 'https://evil.example.com/a6', 'title' => 'Maize farmers', 'excerpt' => '', 'published_at' => null, 'category' => 'crops', 'image_url' => ''],
];
$jsonl = $tmp . '/fetched.jsonl';
file_put_contents($jsonl, implode("\n", array_map(fn($r) => json_encode($r), $rows)) . "\n");

// Deterministic probe: the tomato image is a real 800x600 JPEG on the granted host.
$probeCalls = 0;
$probe = [
    'transport' => static function (string $url, string $ip) use (&$probeCalls): array {
        $probeCalls++;
        $i = imagecreatetruecolor(800, 600); ob_start(); imagejpeg($i); $bytes = (string)ob_get_clean();
        return ['status' => 200, 'location' => null, 'content_type' => 'image/jpeg', 'body' => $bytes];
    },
    'resolver' => static fn(string $host): array => ['93.184.216.34'],
];

// --- Live (mocked) run -------------------------------------------------------
$conn = new FakeConn();
$stats = vayuma_community_stage_research_metadata($jsonl, $tmp . '/manifest.json', $conn, false, $probe);

check($stats['fetched_count'] === 7, 'all seven fixture rows were read', (string)$stats['fetched_count']);
check($stats['filtered_host_count'] === 1, 'row from a host outside the manifest is filtered', (string)$stats['filtered_host_count']);
check($stats['duplicate_syndication_count'] === 1, 'same-day syndicated copy is detected as duplicate', (string)$stats['duplicate_syndication_count']);
// Release 2026-12-28: the manifest auto_publish flag no longer authorises publication. The fixture still
// sets auto_publish:true on FAO and the verified source, so this proves the flag is ignored.
check($stats['policy']['approved'] === 0, 'no item is auto-approved from the manifest auto_publish flag (fail closed)', json_encode($stats['policy']));
check($stats['policy']['needs_review'] === 4, 'all four relevant items wait for editorial review (FAO, KALRO, verified image, verified text card)', json_encode($stats['policy']));
check($stats['policy']['rejected'] === 1, 'off-topic item is rejected', json_encode($stats['policy']));
check($stats['images_kept'] === 1 && $stats['images_dropped'] === 1, 'one granted image kept, one ungranted image dropped', json_encode(['kept' => $stats['images_kept'], 'dropped' => $stats['images_dropped']]));
check($probeCalls === 1, 'the ingest probe ran once, for the one granted candidate', (string)$probeCalls);
check($stats['upserted_count'] === 5 && count($conn->inserts) === 5, 'five rows written (filtered and syndicated-duplicate rows are not)', (string)$stats['upserted_count']);
check($conn->commits === 1 && $conn->rollbacks === 0, 'one transaction committed, no rollback');

$byUrl = [];
foreach ($conn->inserts as $i) { $n = named_insert($i); $i['named'] = $n; $byUrl[$n['source_url']] = $n; }
$allTypesOk = true;
foreach ($conn->inserts as $i) {
    $n = named_insert($i);
    $cols = array_keys($n);
    // Placeholders, bound values and type letters must agree. Literal columns carry no placeholder.
    if (strlen($i['types']) !== count($i['values']) || substr_count($i['sql'], '?') !== count($i['values']) || count($cols) < count($i['values'])) $allTypesOk = false;
    foreach ($i['values'] as $k => $v) {
        $want = is_int($v) ? 'i' : (is_float($v) ? 'd' : 's');
        if ($i['types'][$k] !== $want) $allTypesOk = false;
    }
}
check($allTypesOk, 'every INSERT: value count, column count and type letters agree, and each type matches its value');
$firstSql = $conn->inserts[0]['sql'];
check(substr_count($firstSql, '?') === count($conn->inserts[0]['values']), 'placeholder count equals the bound value count');

$fao = $byUrl['https://www.fao.org/news/a1'] ?? null;
check($fao !== null && $fao['editorial_status'] === 'needs_review' && $fao['source_terms_status'] === 'reviewed_allowed'
    && $fao['image_rights_status'] === 'not_provided' && $fao['public_feed_eligible'] === 0,
    'FAO text item binds needs_review / reviewed_allowed / not_provided / eligible=0', $fao ? json_encode(array_intersect_key($fao, array_flip(['editorial_status','source_terms_status','image_rights_status','public_feed_eligible']))) : 'missing');
check($fao !== null && $fao['content_format'] === 'text' && $fao['policy_reason'] === 'source_not_auto' && $fao['terms_basis'] === 'https://www.fao.org/contact-us/terms/en/',
    'FAO item binds content_format=text, policy_reason=source_not_auto and the terms basis');
check($fao !== null && $fao['source_image_url'] === null && $fao['image_attribution'] === null && $fao['image_host'] === null
    && $fao['image_width'] === null && $fao['image_verified_at'] === null, 'text item binds NULL for every image field');

$kal = $byUrl['https://kalro.org/a2'] ?? null;
check($kal !== null && $kal['editorial_status'] === 'needs_review' && $kal['source_terms_status'] === 'unknown' && $kal['public_feed_eligible'] === 0,
    'KALRO item binds needs_review / unknown terms / eligible=0');

$img = $byUrl['https://img.example.org/a3'] ?? null;
check($img !== null && $img['source_image_url'] === 'https://img.example.org/photos/tomato.jpg' && $img['image_rights_status'] === 'verified_reusable'
    && $img['content_format'] === 'image' && $img['editorial_status'] === 'needs_review',
    'verified image item keeps the image and verified_reusable rights, but waits for editorial review');
check($img !== null && $img['image_attribution'] === 'Photo: Verified Source / Growers Desk' && $img['image_licence'] === 'CC-BY-4.0'
    && $img['image_kind'] === 'photo' && $img['image_host'] === 'img.example.org' && $img['image_width'] === 800 && $img['image_height'] === 600
    && $img['image_content_type'] === 'image/jpeg' && $img['image_rights_basis'] !== null && $img['image_verified_at'] !== null,
    'verified image carries its rights metadata and measured dimensions from the probe');

$dropped = $byUrl['https://img.example.org/a5'] ?? null;
check($dropped !== null && $dropped['source_image_url'] === null && $dropped['content_format'] === 'text' && $dropped['image_rights_status'] === 'not_provided'
    && $dropped['editorial_status'] === 'needs_review', 'ungranted image is NOT stored; the item stays a text card awaiting review');

// Probe failure: grant exists but the image is broken -> text card, no image, no invented dimensions.
$brokenRows = [['_source_id' => 'verified_img', 'source_url' => 'https://img.example.org/a7', 'title' => 'Maize spacing guidance for farmers',
    'excerpt' => 'Crop spacing for farmers.', 'published_at' => '2026-12-21 10:00:00', 'category' => 'crops',
    'image_url' => 'https://img.example.org/photos/missing.jpg']];
$brokenJsonl = $tmp . '/broken.jsonl';
file_put_contents($brokenJsonl, implode("\n", array_map(fn($r) => json_encode($r), $brokenRows)) . "\n");
$brokenProbe = ['transport' => static fn(string $u, string $ip): array => ['status' => 404, 'location' => null, 'content_type' => 'text/html', 'body' => ''],
    'resolver' => static fn(string $h): array => ['93.184.216.34']];
$brokenConn = new FakeConn();
$brokenStats = vayuma_community_stage_research_metadata($brokenJsonl, $tmp . '/manifest.json', $brokenConn, false, $brokenProbe);
$bn = named_insert($brokenConn->inserts[0] ?? ['sql' => '', 'values' => []]);
check(($brokenStats['image_reasons']['http_status_404'] ?? 0) === 1, 'broken image is recorded with its reason (http_status_404)', json_encode($brokenStats['image_reasons']));
check(($bn['content_format'] ?? '') === 'text' && array_key_exists('source_image_url', $bn) && $bn['source_image_url'] === null
    && array_key_exists('image_width', $bn) && $bn['image_width'] === null,
    'broken image: the item stays a text card, with no image fields and no invented size');

// Source-level image flag alone (no grant) never allows an image.
$flagConn = new FakeConn();
$flagRows = [['_source_id' => 'verified_img', 'source_url' => 'https://img.example.org/a8', 'title' => 'Bean planting spacing for farmers',
    'excerpt' => 'Planting for farmers.', 'published_at' => '2026-12-22 10:00:00', 'category' => 'crops',
    'image_url' => 'https://img.example.org/other/unlicensed.jpg']];
$flagJsonl = $tmp . '/flag.jsonl';
file_put_contents($flagJsonl, json_encode($flagRows[0]) . "\n");
$flagCalls = 0;
$flagProbe = ['transport' => static function () use (&$flagCalls): array { $flagCalls++; return ['status' => 200, 'location' => null, 'content_type' => 'image/jpeg', 'body' => '']; },
    'resolver' => static fn(string $h): array => ['93.184.216.34']];
vayuma_community_stage_research_metadata($flagJsonl, $tmp . '/manifest.json', $flagConn, false, $flagProbe);
$fn = named_insert($flagConn->inserts[0] ?? ['sql' => '', 'values' => []]);
check($flagCalls === 0 && array_key_exists('source_image_url', $fn) && $fn['source_image_url'] === null,
    'image on the same source but outside the granted path is not probed and not stored');

check(!isset($byUrl['https://www.fao.org/news/a1-copy']), 'syndicated duplicate is not stored');
check(!isset($byUrl['https://evil.example.com/a6']), 'filtered-host row is not stored');

$offTopic = $byUrl['https://www.fao.org/news/a4'] ?? null;
check($offTopic !== null && $offTopic['editorial_status'] === 'rejected' && $offTopic['public_feed_eligible'] === 0, 'off-topic row is stored as rejected, never visible');

// Visibility rule across all stored rows: only approved, reviewed, permitted, eligible rows are visible.
$visibleRows = array_filter($conn->inserts, fn($i) => ($i['named'] ?? named_insert($i))['editorial_status'] === 'approved'
    && (named_insert($i))['source_terms_status'] === 'reviewed_allowed'
    && in_array((named_insert($i))['image_rights_status'], ['verified_reusable', 'not_provided'], true)
    && (named_insert($i))['public_feed_eligible'] === 1);
check(count($visibleRows) === 0, 'no staged row is publicly visible before editorial approval', (string)count($visibleRows));

// --- Dry run never probes and never writes ------------------------------------
$dryConn = new FakeConn();
$dryCalls = 0;
$dryProbe = ['transport' => static function () use (&$dryCalls): array { $dryCalls++; return ['status' => 200, 'location' => null, 'content_type' => 'image/jpeg', 'body' => '']; },
    'resolver' => static fn(string $h): array => ['93.184.216.34']];
$dry = vayuma_community_stage_research_metadata($jsonl, $tmp . '/manifest.json', $dryConn, true, $dryProbe);
check(count($dryConn->inserts) === 0 && $dryConn->commits === 0, 'dry run writes nothing and never commits');
check($dryCalls === 0 && $dry['images_would_probe'] === 1, 'dry run does not probe the network (reports one candidate that would be probed)', (string)$dryCalls);
check($dry['validated_count'] === 5, 'dry run reports what would be written', (string)$dry['validated_count']);

// --- Cleanup -----------------------------------------------------------------
foreach (glob($tmp . '/*') ?: [] as $f) { @unlink($f); }
@rmdir($tmp);

// --- Write-model guarantees, checked on the SQL actually produced -----------------
$firstInsert = $conn->inserts[0]['sql'] ?? '';
check(str_contains($firstInsert, "'needs_review','unknown','unverified',0"),
    'INSERT writes the literal safe defaults for the four decision columns');
check(!str_contains(substr($firstInsert, (int)strpos($firstInsert, 'ON DUPLICATE KEY UPDATE')), 'editorial_status'),
    'upsert update clause never names editorial_status');
$policyUpdates = array_values(array_filter(array_map(static fn($i) => $i['updates'] ?? [], $conn->inserts)));
$guarded = true;
foreach ($policyUpdates as $list) { foreach ($list as $u) { if (!str_contains($u['sql'], 'reviewed_by IS NULL')) $guarded = false; } }
check($policyUpdates !== [] && $guarded, 'every policy UPDATE is guarded by reviewed_by IS NULL');

echo "\n$passed passed, $failed failed (MOCKED database: not integration)\n";
exit($failed === 0 ? 0 : 1);
