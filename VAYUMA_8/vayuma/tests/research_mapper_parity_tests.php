<?php
/**
 * Drift guard: the self-contained research mapper inside Feed.php
 * (vayuma_cm_fetch_approved_research_posts) and the canonical mapper in research_feed.php
 * must agree on every shared field for the same link-free row. Feed.php is extracted
 * verbatim (not included), so no database connection is opened. Deterministic, no network.
 * Usage: php tests/research_mapper_parity_tests.php
 */
declare(strict_types=1);
require __DIR__ . '/../lib/community/research_feed.php';

$passed = 0; $failed = 0;
function check(bool $ok, string $name, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) { $passed++; echo "PASS  $name\n"; return; }
    $failed++; echo "FAIL  $name" . ($detail !== '' ? "  [$detail]" : '') . "\n";
}

// Brace-matched extraction of one PHP function from source text.
function extract_fn(string $src, string $name): string
{
    $at = strpos($src, 'function ' . $name . '(');
    if ($at === false) throw new RuntimeException("missing $name");
    $i = strpos($src, '{', $at); $depth = 0; $len = strlen($src);
    for (; $i < $len; $i++) {
        if ($src[$i] === '{') $depth++;
        elseif ($src[$i] === '}') { $depth--; if ($depth === 0) return substr($src, $at, $i - $at + 1); }
    }
    throw new RuntimeException("unbalanced $name");
}

$feedSrc = (string)file_get_contents(__DIR__ . '/../lib/community/Feed.php');
$coreSrc = (string)file_get_contents(__DIR__ . '/../lib/community/core.php');
$fnBody = str_replace('mysqli $conn', '$conn', extract_fn($feedSrc, 'vayuma_cm_fetch_approved_research_posts'));
$timeBody = extract_fn($coreSrc, 'vayuma_cm_display_time');
$tableBody = extract_fn($coreSrc, 'vayuma_cm_table_exists');
check(str_contains($fnBody, 'function vayuma_cm_fetch_approved_research_posts('), 'Feed.php function extracted');

// Fake connection returning the rows for one call of the function.
$rowsFor = static function (array $rows): string {
    return 'class FakeRowSet { public $d; public $i = 0; public function __construct($d) { $this->d = $d; } public function fetch_assoc() { return $this->d[$this->i++] ?? null; } }'
        . ' class FakeStmtP { public $r; public function __construct($r) { $this->r = $r; } public function bind_param(...$a) { return true; } public function execute() { return true; } public function get_result() { return new FakeRowSet($this->r); } public function close() {} }'
        . ' class FakeConnP { public $r; public function __construct($r) { $this->r = $r; } public function prepare($sql) { if (strpos($sql, "information_schema") !== false) return new FakeStmtP([["1" => "1"]]); return new FakeStmtP($this->r); } }';
};

$fixtures = [
    ['external_id' => str_repeat('a', 64), 'source_name' => 'KALRO', 'source_url' => 'https://www.kalro.org/news/maize', 'title' => 'Maize spacing guidance',
        'excerpt' => 'Plant rows at the recommended spacing for the season.', 'published_at' => '2026-12-20 08:00:00', 'harvested_at' => '2026-12-20 09:00:00',
        'category' => 'crops', 'content_format' => 'text', 'image_rights_status' => 'not_provided', 'source_image_url' => null],
    ['external_id' => str_repeat('b', 64), 'source_name' => 'Kenya Markets', 'source_url' => 'https://example.org/market', 'title' => 'Market update',
        'excerpt' => 'Weekly market summary.', 'published_at' => null, 'harvested_at' => '2026-12-21 10:00:00',
        'category' => 'markets', 'content_format' => 'text', 'image_rights_status' => 'not_provided', 'source_image_url' => null],
    ['external_id' => str_repeat('c', 64), 'source_name' => '', 'source_url' => '', 'title' => 'Bare row',
        'excerpt' => '', 'published_at' => '2026-12-22 07:00:00', 'harvested_at' => null,
        'category' => 'livestock', 'content_format' => 'text', 'image_rights_status' => 'not_provided', 'source_image_url' => null],
];

$grants = [];
$displayTime = 'vayuma_cm_display_time'; // the real core.php function, the same one the Feed.php copy calls

// Evaluate the extracted code in this process. (PHP_BINARY is a wasm wrapper in some
// sandboxes and cannot be spawned with -r reliably, so no subprocess is used.)
$classes = $rowsFor($fixtures);
$codeBody = str_replace('mysqli $conn', '$conn', $tableBody) . "\n" . $timeBody . "\n" . $fnBody;
$json = '';
if (!class_exists('FakeConnP', false)) {
    eval(substr($classes, 0)); // declares FakeRowSet, FakeStmtP, FakeConnP once
}
eval($codeBody);
$conn = new FakeConnP($fixtures);
ob_start();
$out = vayuma_cm_fetch_approved_research_posts($conn, null);
ob_end_clean();
$json = json_encode($out);
$legacy = json_decode((string)$json, true);
check(is_array($legacy) && count($legacy) === count($fixtures), 'extracted Feed.php mapper returns one post per row', substr($json, 0, 200));

foreach ($fixtures as $idx => $row) {
    // Serializer contract: research is recognised by the 'research:' source_id prefix,
    // and the attribution link must survive into the Feed.php output (defect fixed here).
    check(($legacy[$idx]['source_id'] ?? '') === 'research:' . $row['external_id'], "row $idx: legacy output carries research: source_id", json_encode($legacy[$idx]['source_id'] ?? null));
    check(($legacy[$idx]['source_url'] ?? null) === $row['source_url'], "row $idx: legacy output carries the attribution source_url");
    check(array_key_exists('image', $legacy[$idx] ?? []), "row $idx: legacy output has an image key");

    $canon = vayuma_cm_research_db_post_from_row($row, -1 - $idx, $grants, $displayTime);
    $leg = $legacy[$idx] ?? [];
    $pairs = [
        'post_key' => [$canon['post_key'], $leg['post_key'] ?? null],
        'type' => [$canon['type'], $leg['type'] ?? null],
        'flair' => [$canon['flair'], $leg['flair'] ?? null],
        'circle.slug' => [$canon['circle']['slug'], $leg['circle']['slug'] ?? null],
        'title' => [$canon['title'], $leg['title'] ?? null],
        'body' => [$canon['body'], $leg['body'] ?? null],
        'source.name' => [$canon['source']['name'], $leg['source']['name'] ?? null],
        'source.url' => [$canon['source']['url'], $leg['source']['url'] ?? null],
        'created_at' => [$canon['created_at'], $leg['created_at'] ?? null],
        'display_time' => [$canon['display_time'], $leg['display_time'] ?? null],
        'image' => [$canon['image'], $leg['image'] ?? null],
    ];
    foreach ($pairs as $field => [$a, $b]) {
        check($a === $b, "row $idx: $field agrees between the two mappers", json_encode([$a, $b]));
    }
}

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
