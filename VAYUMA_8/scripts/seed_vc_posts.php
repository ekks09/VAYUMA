<?php
/**
 * VAYUMA community content loader (spec §9.10).
 *   php scripts/seed_vc_posts.php --file=storage/seed_ready.jsonl.gz --wave=1 --batch=500
 *   php scripts/seed_vc_posts.php --file=storage/seed_ready.jsonl.gz --validate
 * Dev/ops machine only — never on the Render web service. Idempotent via
 * seed_key / content_hash. NEVER sets fake votes, comments or timestamps.
 * Plain .jsonl and gzip .jsonl.gz inputs are both accepted (2026-12-12).
 */
if (PHP_SAPI !== 'cli') { fwrite(STDERR, "CLI only\n"); exit(1); }
$opts = getopt('', ['file:', 'wave::', 'batch::', 'dry-run', 'validate', 'shuffle-seed::']);
$file = (string)($opts['file'] ?? '');
$batch = max(1, (int)($opts['batch'] ?? 500));
$dry = isset($opts['dry-run']);
$validate = isset($opts['validate']);
if ($file === '' || !is_file($file)) { fwrite(STDERR, "--file=storage/seed_ready.jsonl[.gz] required\n"); exit(1); }

$lines = [];
if (str_ends_with($file, '.gz')) {
    $fh = gzopen($file, 'rb');
    if (!$fh) { fwrite(STDERR, "cannot open {$file}\n"); exit(1); }
    while (($line = gzgets($fh)) !== false) { $line = trim($line); if ($line !== '') $lines[] = $line; }
    gzclose($fh);
} else {
    $lines = array_values(array_filter(array_map('trim', file($file) ?: [])));
}

if ($validate) {
    // Preflight: no database needed. Verifies schema, hash and seed_key
    // uniqueness so the load run cannot be surprised halfway.
    $hashes = []; $seedKeys = []; $bad = 0; $tiers = []; $withImg = 0;
    foreach ($lines as $i => $line) {
        $p = json_decode($line, true);
        if (!is_array($p) || empty($p['title']) || empty($p['body']) || empty($p['circle']) || empty($p['flair'])) {
            fwrite(STDERR, "line " . ($i + 1) . ": missing required fields\n"); $bad++; continue;
        }
        $norm = mb_strtolower(preg_replace('/[^a-z0-9\s]/i', '', $p['title'] . ' ' . $p['body']));
        $hash = sha1($norm);
        if (isset($hashes[$hash])) { fwrite(STDERR, "line " . ($i + 1) . ": duplicate content_hash\n"); $bad++; continue; }
        $hashes[$hash] = 1;
        $sk = (string)($p['seed_key'] ?? '');
        if ($sk === '' || isset($seedKeys[$sk])) { fwrite(STDERR, "line " . ($i + 1) . ": duplicate/missing seed_key\n"); $bad++; continue; }
        $seedKeys[$sk] = 1;
        $t = (string)($p['risk_tier'] ?? 'A'); $tiers[$t] = ($tiers[$t] ?? 0) + 1;
        if (!empty($p['image_url'])) $withImg++;
    }
    echo "validate: lines=" . count($lines) . " bad={$bad} with_image={$withImg} tiers=" . json_encode($tiers) . "\n";
    exit($bad === 0 ? 0 : 1);
}

require_once __DIR__ . '/../vayuma/config/db.php';
$conn->set_charset('utf8mb4');

$res = $conn->query("SELECT id FROM community_profiles WHERE handle_lc = 'vayuma_vc' LIMIT 1");
$row = $res ? $res->fetch_assoc() : null;
$vcId = (int)($row['id'] ?? 0);
if ($vcId < 1) { fwrite(STDERR, "Run migrations/community/002_seed.sql first (official profile missing)\n"); exit(1); }

mt_srand((int)($opts['shuffle-seed'] ?? 20261212));
shuffle($lines);   // globally shuffled insert order (spec §9.10.2)

$inserted = $skipped = $failed = 0;
$conn->begin_transaction();
$n = 0;
foreach ($lines as $line) {
    $p = json_decode($line, true);
    if (!is_array($p) || empty($p['title']) || empty($p['body'])) { $failed++; continue; }
    $norm = mb_strtolower(preg_replace('/[^a-z0-9\s]/i', '', $p['title'] . ' ' . $p['body']));
    $hash = sha1($norm);
    $seedKey = (string)($p['seed_key'] ?? ($hash . ':' . ($p['chunk_id'] ?? '0')));
    $search = mb_strtolower($p['title'] . ' ' . mb_substr($p['body'], 0, 900) . ' ' . implode(' ', (array)($p['tags'] ?? [])));
    $bucket = random_int(0, 63);
    $type = (string)($p['post_type'] ?? 'vc_guide');
    $tier = (string)($p['risk_tier'] ?? 'A');
    $status = $tier === 'C' ? 'pending_review' : (string)($p['status'] ?? 'published');
    $stmt = $conn->prepare('INSERT IGNORE INTO community_posts
      (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text,
       image_url, image_w, image_h, image_color, image_kind, image_credit, image_license,
       source_name, source_title, source_url, source_license, source_year,
       content_hash, seed_key, risk_tier, quality_score, shuffle_bucket,
       upvotes, downvotes, score, comment_count, status, valid_until, created_at)
      VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,0,0,0,0,?,?,NOW())');
    $imgW = isset($p['image_w']) ? (int)$p['image_w'] : null;
    $imgH = isset($p['image_h']) ? (int)$p['image_h'] : null;
    $srcYear = isset($p['source_year']) ? (int)$p['source_year'] : null;
    $qs = isset($p['quality_score']) ? (float)$p['quality_score'] : 0.5;
    $stmt->bind_param('issssssssiissssssssisssdiss', $vcId, $type, $p['circle'], $p['flair'], $p['county_tag'],
        $p['title'], $p['body'], $search, $p['image_url'], $imgW, $imgH, $p['image_color'],
        $p['image_kind'], $p['image_credit'], $p['image_license'], $p['source_name'], $p['source_title'],
        $p['source_url'], $p['source_license'], $srcYear, $hash, $seedKey, $tier, $qs,
        $bucket, $status, $p['valid_until']);
    $ok = $stmt->execute();
    $id = (int)$conn->insert_id;
    $stmt->close();
    if (!$ok) { $failed++; continue; }
    if ($id > 0) {
        $inserted++;
        $log = $conn->prepare('INSERT INTO community_seed_log (seed_key, source_url, source_license, outcome, post_id) VALUES (?,?,?,?,?)');
        $outcome = $status === 'published' ? 'published' : 'pending_review';
        $log->bind_param('ssssi', $seedKey, $p['source_url'], $p['source_license'], $outcome, $id);
        $log->execute();
        $log->close();
    } else {
        $skipped++;
    }
    if (++$n % $batch === 0) { $conn->commit(); $conn->begin_transaction(); echo "batch: +{$inserted} skip {$skipped} fail {$failed}\n"; }
}
$conn->commit();
echo "done: inserted {$inserted}, skipped {$skipped}, failed {$failed}\n";
echo "verify: SELECT COUNT(*) FROM community_posts WHERE author_id = {$vcId};\n";
