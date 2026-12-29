<?php
/**
 * Editorial review of research records: validation, after-state, transactional write and audit.
 *
 * The database is a FAKE in-memory single-table store (ReviewFakeConn). It models the statements
 * that research_review.php issues: SELECT ... FOR UPDATE, a guarded UPDATE with MySQL's
 * changed-rows semantics, a read-back, and an audit INSERT, with transactions that roll back.
 * This proves the PHP logic and the statement sequence. It does NOT prove TiDB behaviour: the
 * SQL has not been executed against the hosted database by this suite.
 *
 * Usage: php tests/community_research_review_tests.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib/community/research_review.php';
require_once __DIR__ . '/../lib/community/research_staging.php';

$pass = 0;
$fail = 0;
function ok(bool $cond, string $label, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS  $label\n"; return; }
    $fail++;
    echo "FAIL  $label" . ($detail !== '' ? "  [$detail]" : '') . "\n";
}

final class ReviewFakeResult
{
    public function __construct(private array $rows) {}
    public function fetch_assoc(): ?array { return $this->rows ? array_shift($this->rows) : null; }
    public function free(): void {}
}

final class ReviewFakeStmt
{
    public int $affected_rows = 0;
    private array $args = [];
    private array $result = [];

    public function __construct(private string $sql, private ReviewFakeConn $conn) {}

    public function bind_param(string $types, mixed &...$vars): bool
    {
        $this->args = array_values($vars);
        return true;
    }

    public function execute(): bool
    {
        $sql = $this->sql;
        if (str_starts_with($sql, 'SELECT')) {
            $row = $this->conn->rows[(string)$this->args[0]] ?? null;
            $this->result = $row !== null ? [$row] : [];
            return true;
        }
        if (str_starts_with($sql, 'UPDATE community_research_sources SET')) {
            $this->conn->executedUpdates++;
            if ($this->conn->beforeUpdate !== null) {
                ($this->conn->beforeUpdate)($this->conn);
            }
            preg_match('/SET (.+?), reviewed_by = \?/s', $sql, $m);
            preg_match_all('/(\w+) = \?/', $m[1], $setCols);
            preg_match_all("/COALESCE\\((\\w+), ''\\) = \\?/", $sql, $guardCols);
            $n = count($setCols[1]);
            $values = $this->args;
            $setValues = array_slice($values, 0, $n);
            $reviewedBy = $values[$n];
            $reviewedAt = $values[$n + 1];
            $note = $values[$n + 2];
            $externalId = (string)$values[$n + 3];
            $guardValues = array_slice($values, $n + 4);
            $row = $this->conn->rows[$externalId] ?? null;
            $this->affected_rows = 0;
            if ($row === null) return true;
            foreach ($guardCols[1] as $i => $col) {
                if ((string)($row[$col] ?? '') !== (string)$guardValues[$i]) return true; // guard failed: no change
            }
            $changed = false;
            foreach ($setCols[1] as $i => $col) {
                $new = $setValues[$i];
                $new = $new === null ? null : (is_int($new) ? (string)$new : (string)$new);
                if ((string)($row[$col] ?? '') !== (string)($new ?? '')) { $changed = true; }
                $row[$col] = $new;
            }
            foreach (['reviewed_by' => $reviewedBy, 'reviewed_at' => $reviewedAt, 'review_note' => $note] as $col => $v) {
                // Storage returns text for every column (the real driver does the same).
                $v = $v === null ? null : (string)$v;
                if ((string)($row[$col] ?? '') !== (string)($v ?? '')) { $changed = true; }
                $row[$col] = $v;
            }
            $this->conn->rows[$externalId] = $row;
            $this->affected_rows = $changed ? 1 : 0; // MySQL-family: changed rows, not matched rows
            return true;
        }
        if (str_starts_with($sql, 'INSERT INTO community_research_policy_audit')) {
            if ($this->conn->failAudit) return false;
            $this->conn->audit[] = [
                'external_id' => $this->args[0], 'policy_version' => $this->args[1], 'actor_user_id' => $this->args[2],
                'before_state' => $this->args[3], 'after_state' => $this->args[4], 'created_at' => $this->args[5],
            ];
            $this->affected_rows = 1;
            return true;
        }
        return false;
    }

    public function get_result(): ReviewFakeResult { return new ReviewFakeResult($this->result); }
    public function close(): bool { return true; }
}

final class ReviewFakeConn extends mysqli
{
    /** @var array<string,array<string,mixed>> */
    public array $rows = [];
    /** @var list<array<string,mixed>> */
    public array $audit = [];
    public int $commits = 0;
    public int $rollbacks = 0;
    public int $executedUpdates = 0;
    public bool $failAudit = false;
    /** @var callable|null simulates a concurrent writer between the read and the guarded UPDATE */
    public $beforeUpdate = null;
    private ?array $snapshot = null;

    /** A write committed by another session: it survives this transaction's rollback. */
    public function committedWrite(string $externalId, array $fields): void
    {
        $this->rows[$externalId] = array_merge($this->rows[$externalId], $fields);
        if ($this->snapshot !== null) {
            $this->snapshot['rows'][$externalId] = array_merge($this->snapshot['rows'][$externalId], $fields);
        }
    }

    public function __construct() {}

    #[\ReturnTypeWillChange]
    public function prepare(string $query, ...$rest)
    {
        return new ReviewFakeStmt($query, $this);
    }

    public function begin_transaction(int $flags = 0, ?string $name = null): bool
    {
        $this->snapshot = ['rows' => $this->rows, 'audit' => $this->audit];
        return true;
    }

    public function commit(int $flags = 0, ?string $name = null): bool
    {
        $this->commits++;
        $this->snapshot = null;
        return true;
    }

    public function rollback(int $flags = 0, ?string $name = null): bool
    {
        $this->rollbacks++;
        if ($this->snapshot !== null) {
            $this->rows = $this->snapshot['rows'];
            $this->audit = $this->snapshot['audit'];
        }
        $this->snapshot = null;
        return true;
    }
}

const TEST_ID = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

function seed_row(array $over = []): array
{
    return array_merge([
        'editorial_status' => 'needs_review', 'source_terms_status' => 'reviewed_allowed', 'image_rights_status' => 'not_provided',
        'public_feed_eligible' => '0', 'content_format' => 'text', 'policy_reason' => 'source_not_auto',
        'source_image_url' => null, 'image_host' => null, 'image_width' => null, 'image_height' => null,
        'image_content_type' => null, 'image_licence' => null, 'image_kind' => null, 'image_rights_basis' => null,
        'image_verified_at' => null, 'image_attribution' => null,
        'geo_country_code' => null, 'geo_county' => null, 'geo_verification' => 'unverified', 'geo_basis' => null,
        'geo_verified_at' => null, 'reviewed_by' => null, 'reviewed_at' => null, 'review_note' => null,
        'external_id' => TEST_ID, 'source_name' => 'FAO News', 'source_url' => 'https://www.fao.org/private-path/x',
        'title' => 'Secret headline text', 'excerpt' => 'Excerpt text that must not be audited',
        'published_at' => '2026-12-20 08:00:00', 'harvested_at' => '2026-12-21 06:00:00', 'category' => 'crops',
    ], $over);
}

function decision(array $over = []): array|string
{
    return vayuma_research_review_normalize(array_merge([
        'external_id' => TEST_ID, 'editorial_status' => 'approved', 'source_terms_status' => 'reviewed_allowed',
        'image_rights_status' => 'not_provided', 'public_feed_eligible' => true, 'review_note' => 'Checked against source.',
    ], $over));
}

$GRANT = ['source_image_url' => 'https://img.example.org/a.jpg', 'image_licence' => 'CC-BY-4.0', 'image_verified_at' => '2026-12-27 10:00:00'];
$NOW = '2026-12-28 09:00:00';
$GEO_OK = ['geo_verification' => 'verified', 'geo_country_code' => 'KE', 'geo_county' => 'Nakuru',
    'geo_basis' => 'Source article names Nakuru county extension office.'];

// --- A. Validation -----------------------------------------------------------------
ok(decision(['external_id' => 'nope']) === 'invalid_external_id', 'A. invalid external id is refused');
ok(decision(['editorial_status' => 'pending']) === 'invalid_editorial_status', 'A. unknown editorial value is refused');
ok(decision(['source_terms_status' => 'unknown']) === 'invalid_terms_status', 'A. unknown terms value is refused (fail closed)');
ok(decision(['image_rights_status' => 'unverified']) === 'invalid_image_rights', 'A. "unverified" is not an accepted reviewer image decision');
ok(decision(['editorial_status' => 'rejected', 'public_feed_eligible' => true]) === 'eligibility_gates_not_satisfied',
    'A. eligibility cannot be requested when the gates fail');
ok(decision(array_merge($GEO_OK, ['geo_country_code' => 'UG'])) === 'geo_country_must_be_ke', 'A. verified geography must be KE');
ok(decision(array_merge($GEO_OK, ['geo_county' => 'Atlantis'])) === 'invalid_geo_county', 'A. county must be on the Kenya list');
ok(decision(array_merge($GEO_OK, ['geo_basis' => 'Kenya'])) === 'geo_basis_not_specific', 'A. a generic place name is not a verification basis');
ok(decision(array_merge($GEO_OK, ['geo_basis' => 'short'])) === 'geo_basis_required', 'A. a verification basis is required and must be meaningful');
ok(decision(['geo_verification' => 'yes']) === 'invalid_geo_verification', 'A. geo verification takes only verified or unverified');
$d = decision($GEO_OK);
ok(is_array($d) && $d['geo']['mode'] === 'verified' && $d['geo']['county'] === 'Nakuru' && $d['geo']['country'] === 'KE',
    'A. a complete KE verification with a Kenya county validates');
$d = decision();
ok(is_array($d) && $d['geo']['mode'] === 'keep', 'A. omitting geo fields keeps the stored geography unchanged');

// --- B. After-state rules (pure) ----------------------------------------------------
$before = seed_row();
$a = vayuma_research_review_after_state($before, decision() ?: [], $NOW);
ok(is_array($a) && $a['editorial_status'] === 'approved' && $a['public_feed_eligible'] === 1 && $a['policy_reason'] === 'editorial_approved',
    'B. approving with reviewed terms makes a text record eligible');
ok(is_array($a) && $a['geo_verification'] === 'unverified' && $a['geo_verified_at'] === null,
    'B. approval alone does not verify geography');
$withImage = seed_row(array_merge($GRANT, ['content_format' => 'image', 'image_rights_status' => 'verified_reusable']));
$kept = vayuma_research_review_after_state($withImage, decision(['image_rights_status' => 'verified_reusable']) ?: [], $NOW);
ok(is_array($kept) && $kept['image_rights_status'] === 'verified_reusable' && $kept['content_format'] === 'image' && $kept['source_image_url'] === $GRANT['source_image_url'],
    'B. an image is kept only with its stored verified grant');
$noGrant = vayuma_research_review_after_state($before, decision(['image_rights_status' => 'verified_reusable']) ?: [], $NOW);
ok($noGrant === 'image_grant_missing', 'B. verified image rights are refused when no per-image grant is stored');
$dropped = vayuma_research_review_after_state($withImage, decision(['image_rights_status' => 'not_reusable']) ?: [], $NOW);
ok(is_array($dropped) && $dropped['content_format'] === 'text' && $dropped['image_rights_status'] === 'not_provided' && $dropped['source_image_url'] === null,
    'B. not_reusable removes the image and leaves a text card (text stays publishable)');
$geoSet = vayuma_research_review_after_state($before, decision($GEO_OK) ?: [], $NOW);
ok(is_array($geoSet) && $geoSet['geo_verification'] === 'verified' && $geoSet['geo_verified_at'] === $NOW && $geoSet['geo_country_code'] === 'KE' && $geoSet['geo_county'] === 'Nakuru',
    'B. verification records country, county, basis and the verification time');
$geoCleared = vayuma_research_review_after_state(array_merge($before, $GEO_OK, ['geo_verified_at' => $NOW]),
    decision(['geo_verification' => 'unverified']) ?: [], $NOW);
ok(is_array($geoCleared) && $geoCleared['geo_verification'] === 'unverified' && $geoCleared['geo_verified_at'] === null && $geoCleared['geo_country_code'] === null,
    'B. unverifying clears geography back to the default state');
$rejected = vayuma_research_review_after_state($before, decision(['editorial_status' => 'rejected', 'source_terms_status' => 'not_allowed', 'public_feed_eligible' => false]) ?: [], $NOW);
ok(is_array($rejected) && $rejected['public_feed_eligible'] === 0 && $rejected['editorial_status'] === 'rejected',
    'B. rejection is never eligible');

// --- C. Audit snapshot excludes content and link fields -------------------------------
$snap = vayuma_research_review_snapshot($before);
$json = (string)json_encode($snap);
ok(!str_contains($json, 'Secret headline') && !str_contains($json, 'Excerpt text') && !str_contains($json, 'fao.org'),
    'C. audit snapshot carries no title, excerpt or source URL');
ok(($snap['has_image_candidate'] ?? null) === false && !array_key_exists('source_image_url', $snap),
    'C. audit snapshot records only whether an image candidate exists');

// --- D. Transactional write with audit (fake single-table database) --------------------
$conn = new ReviewFakeConn();
$conn->rows[TEST_ID] = seed_row();
$result = vayuma_research_review_apply($conn, decision($GEO_OK) ?: [], 42, $NOW);
ok($result['ok'] === true && $result['error'] === null, 'D. a valid review is applied');
ok($conn->commits === 1 && $conn->rollbacks === 0, 'D. the review commits as one transaction');
ok(($conn->rows[TEST_ID]['editorial_status'] ?? '') === 'approved' && ($conn->rows[TEST_ID]['geo_verification'] ?? '') === 'verified'
    && ($conn->rows[TEST_ID]['geo_county'] ?? '') === 'Nakuru' && ($conn->rows[TEST_ID]['reviewed_by'] ?? '') === '42',
    'D. stored row holds the decision, geography and reviewer');
ok(count($conn->audit) === 1, 'D. exactly one audit row is written');
$audit = $conn->audit[0] ?? [];
$beforeJson = json_decode((string)($audit['before_state'] ?? ''), true);
$afterJson = json_decode((string)($audit['after_state'] ?? ''), true);
ok(($beforeJson['editorial_status'] ?? '') === 'needs_review' && ($afterJson['editorial_status'] ?? '') === 'approved',
    'D. audit records the before and after editorial state');
ok(($afterJson['geo_verification'] ?? '') === 'verified' && ($beforeJson['geo_verification'] ?? '') === 'unverified',
    'D. audit records the before and after geographic state');
ok(($audit['actor_user_id'] ?? null) === 42 && ($audit['policy_version'] ?? '') === VAYUMA_RESEARCH_REVIEW_POLICY_VERSION && ($audit['created_at'] ?? '') === $NOW,
    'D. audit records the reviewer, policy version and time');
ok(!str_contains(json_encode($conn->audit) ?: '', 'Secret headline') && !str_contains(json_encode($conn->audit) ?: '', 'Excerpt text'),
    'D. audit rows contain no title or excerpt');

$noop = vayuma_research_review_apply($conn, decision() ?: [], 42, $NOW);
ok($noop['ok'] === true, 'D. re-confirming an unchanged decision is not reported as a conflict (no-op)');
ok(count($conn->audit) === 2, 'D. a re-confirmation is still audited');

$conn2 = new ReviewFakeConn();
$conn2->rows[TEST_ID] = seed_row();
$conn2->beforeUpdate = static function (ReviewFakeConn $c): void {
    // A concurrent writer commits between this transaction's read and its guarded write.
    $c->committedWrite(TEST_ID, ['editorial_status' => 'rejected']);
};
$race = vayuma_research_review_apply($conn2, decision() ?: [], 42, $NOW);
ok($race['ok'] === false && $race['error'] === 'conflicting_update', 'D. a concurrent change makes the review fail instead of overwriting');
ok(count($conn2->audit) === 0 && $conn2->rollbacks === 1 && ($conn2->rows[TEST_ID]['editorial_status'] ?? '') === 'rejected',
    'D. a failed review writes no audit row and leaves the concurrent value in place');

$conn3 = new ReviewFakeConn();
$conn3->rows[TEST_ID] = seed_row();
$conn3->failAudit = true;
$auditFail = vayuma_research_review_apply($conn3, decision() ?: [], 42, $NOW);
ok($auditFail['ok'] === false && str_starts_with((string)$auditFail['error'], 'review_failed:') && $conn3->rollbacks === 1,
    'D. if the audit row cannot be written, the decision is rolled back');
ok(($conn3->rows[TEST_ID]['editorial_status'] ?? '') === 'needs_review', 'D. the stored row is unchanged after a rolled-back review');

$conn4 = new ReviewFakeConn();
$conn4->rows[TEST_ID] = seed_row();
$grantMissing = vayuma_research_review_apply($conn4, decision(['image_rights_status' => 'verified_reusable']) ?: [], 42, $NOW);
ok($grantMissing['error'] === 'image_grant_missing' && count($conn4->audit) === 0 && $conn4->executedUpdates === 0,
    'D. a refused image decision writes nothing');
$missing = vayuma_research_review_apply($conn4, array_merge(decision() ?: [], ['external_id' => str_repeat('f', 64)]), 42, $NOW);
ok($missing['error'] === 'source_not_found', 'D. an unknown record is reported as not found');
$noReviewer = vayuma_research_review_apply($conn4, decision() ?: [], 0, $NOW);
ok($noReviewer['error'] === 'reviewer_required' && count($conn4->audit) === 0, 'D. a review without a reviewer is refused');

// --- E. Existing caller path delegates to the same write and keeps its gates -----------
$conn5 = new ReviewFakeConn();
$conn5->rows[TEST_ID] = seed_row();
ok(vayuma_community_review_research_source($conn5, TEST_ID, 7, 'approved', 'reviewed_allowed', 'not_provided', true, 'note') === true
    && count($conn5->audit) === 1 && ($conn5->rows[TEST_ID]['public_feed_eligible'] ?? '') === '1',
    'E. the legacy review helper now writes through the audited path');
$threw = false;
try { vayuma_community_review_research_source($conn5, TEST_ID, 7, 'approved', 'unknown', 'not_provided', true); }
catch (InvalidArgumentException) { $threw = true; }
ok($threw, 'E. the legacy helper still refuses an unknown terms value');

// --- F. Endpoint gate order (static) ---------------------------------------------------
$endpoint = (string)file_get_contents(__DIR__ . '/../api/admin/community/review_source.php');
$gatePos = strpos($endpoint, 'vayuma_admin_panel_access()');
$csrfPos = strpos($endpoint, 'vayuma_csrf_valid()');
$getPos = strpos($endpoint, "if (\$method === 'GET')");
$postPos = strpos($endpoint, 'vayuma_research_review_apply(');
ok($gatePos !== false && $csrfPos !== false && $getPos !== false && $postPos !== false && $gatePos < $getPos && $getPos < $csrfPos && $csrfPos < $postPos,
    'F. endpoint: admin gate runs before any read, and CSRF runs before any write');
ok(!str_contains($endpoint, "\$_GET['external_id']") && str_contains($endpoint, 'vayuma_research_review_normalize('),
    'F. endpoint: every write passes through the validator');

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
