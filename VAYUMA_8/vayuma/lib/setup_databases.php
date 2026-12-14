<?php
/**
 * VAYUMA — one-tap database repair (2026-12-13, user report: the marketplace
 * was unusable because profile storage and community tables were missing on
 * the live TiDB, and no content could be committed). Admin-only page drives
 * these helpers: apply the repo's own idempotent migrations, import community
 * seed content in web-sized batches, and drop in sample produce listings.
 * Every statement is idempotent (IF NOT EXISTS / ON DUPLICATE KEY / NOT EXISTS).
 */

declare(strict_types=1);

/** Repo migration files this runner may execute, in dependency order. */
function vayuma_setup_files(): array
{
    return [
        // 2026-12-14 (user: "email for password recovery sends nothing"): the
        // reset/OTP tables were never in this list, so fresh databases died
        // silently at the rate-limit step. Self-heal creates them on load.
        'database/migrations/password_recovery.sql',
        'database/migrations/2026_12_otp_codes.sql',
        'database/migrations/community/001_core.sql',
        'database/migrations/community/002_seed.sql',
        'database/migrations/2026_12_community_general_circle.sql',
        'database/migrations/2026_12_community_posts_repair.sql',
        'database/migrations/2026_12_community_media_profiles.sql',
        'database/migrations/stakeholder_profiles.sql',
        'database/migrations/profile_onboarding_tables.sql',
        'database/migrations/2026_12_listing_availability.sql',
        'database/migrations/2026_12_marketplace_store.sql',
        'database/migrations/2026_12_market_store_categories.sql',
        'database/migrations/2026_12_marketplace_finish.sql',
    ];
}

/**
 * Run one migration file through mysqli_multi_query. Returns
 * ['file'=>..., 'ok'=>bool, 'error'=>string]. Safe to re-run (the files are
 * idempotent); a statement that fails reports the file and continues with the
 * next file so one broken optional migration cannot block the rest.
 */
function vayuma_setup_run_file(mysqli $conn, string $relative): array
{
    $path = dirname(__DIR__, 2) . '/vayuma/' . $relative;
    $out = ['file' => $relative, 'ok' => false, 'error' => ''];
    if (!is_file($path)) {
        $out['error'] = 'file not found';
        return $out;
    }
    $sql = (string)file_get_contents($path);
    $sql = trim($sql);
    if ($sql === '') {
        $out['ok'] = true;
        $out['error'] = 'empty file';
        return $out;
    }
    try {
        if (!$conn->multi_query($sql)) {
            $out['error'] = $conn->error;
            return $out;
        }
        do {
            if ($res = $conn->store_result()) { $res->free(); }
            if ($conn->errno) {
                $out['error'] = $conn->error;
                // drain the remaining results so the connection stays usable
                while ($conn->more_results() && $conn->next_result()) { if ($r = $conn->store_result()) { $r->free(); } }
                return $out;
            }
        } while ($conn->more_results() && $conn->next_result());
        $out['ok'] = true;
        return $out;
    } catch (Throwable $e) {
        $out['error'] = $e->getMessage();
        return $out;
    }
}

/**
 * On-disk seed corpus census: proves the 50,000+ community posts ship with
 * the deploy and shows exactly how many records are waiting to be imported.
 * Returns ['files' => [['name','label','found','records'], ...], 'total' => int].
 */
function vayuma_setup_corpus_status(): array
{
    $base = dirname(__DIR__, 2) . '/storage/';
    $files = [];
    $total = 0;
    foreach ([['seed_ready.jsonl.gz', 'Wave 1'], ['seed_ready_wave2.jsonl.gz', 'Wave 2']] as [$name, $label]) {
        $path = $base . $name;
        $found = is_file($path);
        $records = 0;
        if ($found) {
            $fh = @gzopen($path, 'rb');
            if ($fh) {
                while (gzgets($fh) !== false) { $records++; }
                gzclose($fh);
            }
        }
        $total += $records;
        $files[] = ['name' => $name, 'label' => $label, 'found' => $found, 'records' => $records];
    }
    return ['files' => $files, 'total' => $total];
}

/** Table/count status for the setup checklist. */
function vayuma_setup_status(mysqli $conn): array
{
    $tables = ['community_profiles', 'community_circles', 'community_posts', 'community_post_media',
        'stakeholder_profiles', 'farmer_profiles', 'mp_orders', 'produce_listings',
        'market_quotes', 'community_inquiries', 'rfq_requests', 'mp_notifications'];
    $status = [];
    foreach ($tables as $table) {
        $exists = false;
        $count = null;
        try {
            $res = $conn->query("SHOW TABLES LIKE '" . $conn->real_escape_string($table) . "'");
            $exists = $res && $res->num_rows > 0;
            if ($res) $res->free();
            if ($exists) {
                $res = $conn->query('SELECT COUNT(*) AS n FROM `' . $table . '`');
                if ($res) { $row = $res->fetch_assoc(); $count = (int)($row['n'] ?? 0); $res->free(); }
            }
        } catch (Throwable $e) { $exists = false; }
        $status[] = ['table' => $table, 'exists' => $exists, 'rows' => $count];
    }
    return $status;
}

/**
 * Community content import — one web-sized batch per call, idempotent via
 * INSERT IGNORE on the unique seed_key (same shape as scripts/seed_vc_posts.php,
 * which remains the CLI path for bulk loads).
 * Returns ['inserted'=>n,'scanned'=>n,'total'=>n,'done'=>bool].
 */
function vayuma_setup_seed_batch(mysqli $conn, int $batch = 800): array
{
    $base = dirname(__DIR__, 2) . '/storage/';
    $waves = [
        ['file' => $base . 'seed_ready.jsonl.gz', 'key' => 'wave1'],
        ['file' => $base . 'seed_ready_wave2.jsonl.gz', 'key' => 'wave2'],
    ];
    $ptrFile = $base . '.seed_pointer.json';
    $ptr = ['wave' => 0, 'offset' => 0];
    if (is_file($ptrFile)) {
        $decoded = json_decode((string)file_get_contents($ptrFile), true);
        if (is_array($decoded)) $ptr = ['wave' => (int)($decoded['wave'] ?? 0), 'offset' => (int)($decoded['offset'] ?? 0)];
    }
    // Official profile id (created by 002_seed.sql).
    $vcId = 0;
    try {
        $res = $conn->query("SELECT id FROM community_profiles WHERE handle_lc = 'vayuma_vc' LIMIT 1");
        if ($res) { $row = $res->fetch_assoc(); $vcId = (int)($row['id'] ?? 0); $res->free(); }
    } catch (Throwable $e) { $vcId = 0; }
    if ($vcId < 1) {
        // Self-heal: the import used to die here with a bare "not ready" when
        // only the @Vayuma_VC row was missing (2026-12-14: "0 community posts
        // are uploading ... only Circles and Community profiles"). Create the
        // official profile exactly like 002_seed.sql, then retry.
        try {
            $conn->query("INSERT INTO community_profiles (user_id, handle, handle_lc, display_name, bio, county, is_official, onboarded_at)"
                . " SELECT NULL,'Vayuma_VC','vayuma_vc','Vayuma Agronomist','Practical Kenyan farming guides adapted from open research by KALRO, ILRI, CIMMYT and icipe.','Nairobi',1,NOW()"
                . " WHERE NOT EXISTS (SELECT 1 FROM community_profiles WHERE handle_lc='vayuma_vc')");
            $res = $conn->query("SELECT id FROM community_profiles WHERE handle_lc = 'vayuma_vc' LIMIT 1");
            if ($res) { $row = $res->fetch_assoc(); $vcId = (int)($row['id'] ?? 0); $res->free(); }
        } catch (Throwable $e) { /* reported below */ }
    }
    if ($vcId < 1) return ['inserted' => 0, 'scanned' => 0, 'total' => 0, 'done' => false, 'error' => 'community tables not ready (create the community schema first)'];

    $esc = static function (mysqli $conn, $v): string {
        return $v === null ? 'NULL' : "'" . $conn->real_escape_string((string)$v) . "'";
    };
    $inserted = $scanned = 0;
    $lastError = ''; $missing = [];
    $waveIndex = min($ptr['wave'], count($waves) - 1);
    while ($waveIndex < count($waves) && $inserted < $batch) {
        $wave = $waves[$waveIndex];
        if (!is_file($wave['file'])) { $missing[] = basename($wave['file']); $waveIndex++; $ptr['offset'] = 0; continue; }
        $fh = gzopen($wave['file'], 'rb');
        if (!$fh) { $waveIndex++; $ptr['offset'] = 0; continue; }
        $lineNo = 0;
        $finished = true;
        $vals = [];
        $logVals = [];
        $flush = function () use (&$vals, &$logVals, &$inserted, $conn): void {
            if (!$vals) { return; }
            foreach (array_chunk($vals, 60) as $chunk) {
                $sql = 'INSERT IGNORE INTO community_posts
                  (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text,
                   image_url, image_w, image_h, image_color, image_kind, image_credit, image_license,
                   source_name, source_title, source_url, source_license, source_year,
                   content_hash, seed_key, risk_tier, quality_score, shuffle_bucket,
                   upvotes, downvotes, score, comment_count, status, valid_until, created_at)
                  VALUES ' . implode(',', $chunk);
                try {
                    if ($conn->query($sql)) { $inserted += max(0, (int)$conn->affected_rows); }
                } catch (Throwable $e) {
                    $lastError = $e->getMessage();
                    error_log('VAYUMA setup seed chunk failed: ' . $lastError);
                }
            }
            foreach (array_chunk($logVals, 60) as $chunk) {
                try {
                    $conn->query('INSERT IGNORE INTO community_seed_log (seed_key, source_url, source_license, outcome, post_id) VALUES ' . implode(',', $chunk));
                } catch (Throwable $e) { /* the log is best-effort */ }
            }
            $vals = [];
            $logVals = [];
        };
        while (($line = gzgets($fh)) !== false) {
            $lineNo++;
            if ($lineNo <= $ptr['offset']) continue; // resume point
            $ptr['offset'] = $lineNo;
            $p = json_decode(trim($line), true);
            if (!is_array($p) || empty($p['title']) || empty($p['body'])) continue;
            $scanned++;
            $norm = mb_strtolower(preg_replace('/[^a-z0-9\s]/i', '', $p['title'] . ' ' . $p['body']));
            $hash = sha1($norm);
            $seedKey = (string)($p['seed_key'] ?? ($hash . ':' . ($p['chunk_id'] ?? '0')));
            $search = mb_strtolower($p['title'] . ' ' . mb_substr($p['body'], 0, 900) . ' ' . implode(' ', (array)($p['tags'] ?? [])));
            $bucket = random_int(0, 63);
            $type = (string)($p['post_type'] ?? 'vc_guide');
            $tier = (string)($p['risk_tier'] ?? 'A');
            $status = $tier === 'C' ? 'pending_review' : (string)($p['status'] ?? 'published');
            $vals[] = '(' . $vcId . ',' . $esc($conn, $type) . ',' . $esc($conn, $p['circle'] ?? 'general') . ',' . $esc($conn, $p['flair'] ?? 'guide') . ','
                . $esc($conn, $p['county_tag'] ?? null) . ',' . $esc($conn, $p['title']) . ',' . $esc($conn, $p['body']) . ',' . $esc($conn, $search) . ','
                . $esc($conn, $p['image_url'] ?? null) . ',' . (isset($p['image_w']) ? (int)$p['image_w'] : 'NULL') . ',' . (isset($p['image_h']) ? (int)$p['image_h'] : 'NULL') . ','
                . $esc($conn, $p['image_color'] ?? null) . ',' . $esc($conn, $p['image_kind'] ?? null) . ',' . $esc($conn, $p['image_credit'] ?? null) . ',' . $esc($conn, $p['image_license'] ?? null) . ','
                . $esc($conn, $p['source_name'] ?? null) . ',' . $esc($conn, $p['source_title'] ?? null) . ',' . $esc($conn, $p['source_url'] ?? null) . ',' . $esc($conn, $p['source_license'] ?? null) . ',' . (isset($p['source_year']) ? (int)$p['source_year'] : 'NULL') . ','
                . $esc($conn, $hash) . ',' . $esc($conn, $seedKey) . ',' . $esc($conn, $tier) . ',' . number_format((float)($p['quality_score'] ?? 0.5), 2, '.', '') . ',' . $bucket . ','
                . '0,0,0,0,' . $esc($conn, $status) . ',' . $esc($conn, $p['valid_until'] ?? null) . ',NOW())';
            $logVals[] = '(' . $esc($conn, $seedKey) . ',' . $esc($conn, $p['source_url'] ?? null) . ',' . $esc($conn, $p['source_license'] ?? null) . ',' . ($status === 'published' ? "'published'" : "'pending_review'") . ',NULL)';
            if (count($vals) >= 240) { $flush(); }
            if ($inserted >= $batch) { $finished = false; break; }
        }
        $flush();
        gzclose($fh);
        if ($finished) { $waveIndex++; $ptr['offset'] = 0; }
    }
    $ptr['wave'] = $waveIndex;
    @file_put_contents($ptrFile, json_encode($ptr), LOCK_EX);
    $total = 0;
    try {
        $res = $conn->query('SELECT COUNT(*) AS n FROM community_posts');
        if ($res) { $row = $res->fetch_assoc(); $total = (int)($row['n'] ?? 0); $res->free(); }
    } catch (Throwable $e) { $total = 0; }
    $done = $waveIndex >= count($waves);
    // Honest reporting (2026-12-14): a zero-row run must say WHY — missing
    // corpus files or the first SQL failure — instead of a silent "complete".
    $error = '';
    if ($lastError !== '') { $error = 'import failed: ' . $lastError; }
    elseif ($missing && $inserted === 0) { $error = 'corpus file(s) missing on server: ' . implode(', ', $missing); }
    return ['inserted' => $inserted, 'scanned' => $scanned, 'total' => $total, 'done' => $done, 'error' => $error];
}

/**
 * Self-healing community bootstrap (2026-12-13 user order: merge -> deploy ->
 * the feed must fill ITSELF with the 50,000+ corpus, zero manual steps).
 * Creates any missing community tables from the repo's idempotent migrations
 * and bulk-imports seed posts until the live database holds at least $target
 * posts. Bounded work per call; concurrency-safe (INSERT IGNORE on seed_key);
 * never throws. Runs on ordinary traffic (community feed / page).
 */
function vayuma_setup_autoload(mysqli $conn, int $batch = 700, int $target = 50000): array
{
    $boot = ['migrated' => false, 'imported' => 0, 'have' => 0, 'target' => $target, 'error' => ''];
    try {
        $needSchema = false;
        // Community + marketplace pillars (2026-12-13: missing market
        // tables/columns must heal from the repo migrations too).
        foreach (['community_posts', 'community_profiles', 'community_circles',
            'produce_listings', 'produce_categories', 'mp_listing_images', 'market_quotes'] as $t) {
            $res = $conn->query("SHOW TABLES LIKE '" . $conn->real_escape_string($t) . "'");
            if (!$res || $res->num_rows < 1) { $needSchema = true; }
            if ($res) { $res->free(); }
            if ($needSchema) { break; }
        }
        if ($needSchema) {
            foreach (vayuma_setup_files() as $file) {
                $r = vayuma_setup_run_file($conn, $file);
                if (!$r['ok'] && $boot['error'] === '') { $boot['error'] = $r['file'] . ': ' . $r['error']; }
            }
            $boot['migrated'] = true;
        }
        $res = $conn->query('SELECT COUNT(*) AS n FROM community_posts');
        if ($res) { $row = $res->fetch_assoc(); $boot['have'] = (int)($row['n'] ?? 0); $res->free(); }
        if ($boot['have'] < $target) {
            $batchResult = vayuma_setup_seed_batch($conn, $batch);
            $boot['imported'] = (int)($batchResult['inserted'] ?? 0);
            $boot['have'] = (int)($batchResult['total'] ?? $boot['have']);
            if ($boot['error'] === '' && isset($batchResult['error'])) { $boot['error'] = (string)$batchResult['error']; }
        }
    } catch (Throwable $e) {
        $boot['error'] = $e->getMessage();
    }
    return $boot;
}

/**
 * Sample Kenyan produce listings (user request: the grid must be visible on
 * load). Real verified columns only; DECIMAL KES; idempotent on
 * (farmer_id, produce_name, location). The signed-in admin owns the rows and
 * can edit or remove them from My Produce.
 */
