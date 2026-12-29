<?php
/**
 * Deterministic tests for the external-content editorial policy (no DB, no network).
 * Usage: php tests/research_policy_tests.php
 */
declare(strict_types=1);
require __DIR__ . '/../lib/community/research_policy.php';

$passed = 0; $failed = 0;
function check(bool $ok, string $name, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) { $passed++; echo "PASS  $name\n"; return; }
    $failed++; echo "FAIL  $name" . ($detail !== '' ? "  [$detail]" : '') . "\n";
}

$agriRecord = ['title' => 'Farmers adopt climate-smart maize and bean irrigation in Kenya',
    'excerpt' => 'Smallholder crop trials show higher yields.', 'published_at' => '2026-12-20 08:00:00', 'image_url' => null];
$autoFao = ['auto_publish' => true, 'terms_status' => 'reviewed_allowed', 'image_rights' => 'not_provided'];

// --- Relevance -------------------------------------------------------------
$r = vayuma_research_relevance_score($agriRecord['title'], $agriRecord['excerpt']);
check($r['score'] >= 2, 'strong agricultural text scores at least the publish threshold', (string)$r['score']);
$r = vayuma_research_relevance_score('Pigment research for paintings', 'Steamy cafés and pigments');
check($r['score'] === 0.0, 'whole-word matching: "pig" in "pigment" and "tea" in "steam" do not score', (string)$r['score']);
$r = vayuma_research_relevance_score('UN General Assembly adopts budget', 'Diplomats met in New York.');
check($r['score'] === 0.0, 'non-agricultural news scores zero', (string)$r['score']);
$r = vayuma_research_relevance_score('Drought and disease reported in the region', '');
check($r['score'] === 1.0, 'weak terms alone (drought + disease = 1.0) fall below the publish threshold', (string)$r['score']);
$r = vayuma_research_relevance_score('Maize farmers', '');
check($r['score'] === 2.0 && in_array('maize', $r['terms'], true), 'matched terms are reported');

// --- Canonical key (syndication dedupe) ------------------------------------
$k1 = vayuma_research_canonical_key('FAO Launches New Maize Guide!', '2026-12-20 08:00:00');
$k2 = vayuma_research_canonical_key('  fao launches new   maize guide ', '2026-12-20 17:30:00');
check($k1 === $k2, 'same title on the same day, different case/punctuation/time, gives one key');
$k3 = vayuma_research_canonical_key('FAO Launches New Maize Guide', '2026-12-21 08:00:00');
check($k1 !== $k3, 'same title on a different day gives a different key');
check(vayuma_research_canonical_key('X', null) === vayuma_research_canonical_key('X', 'garbage'), 'undated items share an undated key');
check(preg_match('/^[a-f0-9]{64}$/', $k1) === 1, 'canonical key is a 64-char hex sha256');

// --- Decision matrix -------------------------------------------------------
$d = vayuma_research_editorial_decision($agriRecord, $autoFao);
check($d['editorial_status'] === 'approved' && $d['public_feed_eligible'] === 1 && $d['policy_reason'] === 'auto_policy',
    'reviewed FAO-style text, auto source, relevant: auto-publishes', json_encode($d));
check($d['source_terms_status'] === 'reviewed_allowed' && $d['image_rights_status'] === 'not_provided', 'auto text card stores reviewed terms and no image');

$d = vayuma_research_editorial_decision($agriRecord, ['auto_publish' => true, 'terms_status' => 'unknown', 'image_rights' => 'not_provided']);
check($d['editorial_status'] === 'needs_review' && $d['public_feed_eligible'] === 0 && $d['policy_reason'] === 'terms_unreviewed',
    'UNKNOWN terms are never auto-publishable', json_encode($d));

$d = vayuma_research_editorial_decision($agriRecord, ['auto_publish' => true, 'terms_status' => 'conditional', 'image_rights' => 'not_provided']);
check($d['editorial_status'] === 'needs_review' && $d['public_feed_eligible'] === 0, 'CONDITIONAL terms are treated as unknown, not publishable');

$d = vayuma_research_editorial_decision($agriRecord, ['auto_publish' => true, 'terms_status' => 'Reviewed_Allowed', 'image_rights' => 'not_provided']);
check($d['editorial_status'] === 'needs_review', 'terms string is matched exactly (misspelt or differently cased value is not trusted)');

$d = vayuma_research_editorial_decision($agriRecord, ['auto_publish' => false, 'terms_status' => 'reviewed_allowed', 'image_rights' => 'not_provided']);
check($d['editorial_status'] === 'needs_review' && $d['policy_reason'] === 'source_not_auto', 'reviewed terms without auto_publish still go to review');

$d = vayuma_research_editorial_decision($agriRecord, ['auto_publish' => true, 'terms_status' => 'not_allowed', 'image_rights' => 'not_provided']);
check($d['editorial_status'] === 'rejected' && $d['public_feed_eligible'] === 0, 'source terms not_allowed: rejected even when auto');

$weak = ['title' => 'Drought and disease reported', 'excerpt' => '', 'published_at' => null, 'image_url' => null];
$d = vayuma_research_editorial_decision($weak, $autoFao);
check($d['editorial_status'] === 'needs_review' && $d['policy_reason'] === 'relevance_borderline', 'borderline relevance goes to review, not auto-publish');

$offTopic = ['title' => 'Parliament debates road budget', 'excerpt' => 'Members of parliament met.', 'published_at' => null, 'image_url' => null];
$d = vayuma_research_editorial_decision($offTopic, $autoFao);
check($d['editorial_status'] === 'rejected' && $d['policy_reason'] === 'not_agricultural', 'non-agricultural item is rejected');

// --- Image rights ----------------------------------------------------------
$withImage = array_merge($agriRecord, ['image_url' => 'https://www.example.org/photo.jpg']);
$d = vayuma_research_editorial_decision($withImage, $autoFao);
check($d['image_allowed'] === false && $d['image_rights_status'] === 'not_provided' && $d['public_feed_eligible'] === 1,
    'image without verified rights is dropped; the item still publishes as a text card');

$verified = ['auto_publish' => true, 'terms_status' => 'reviewed_allowed', 'image_rights' => 'verified_reusable'];
// A source-level flag alone is NOT a rights basis (rejected by the user): the image needs its own grant.
$d = vayuma_research_editorial_decision($withImage, $verified);
check($d['image_allowed'] === false && $d['image_rights_status'] === 'not_provided' && $d['public_feed_eligible'] === 1,
    'source-level verified_reusable alone does not allow an image (per-image grant required)');
$verifiedImage = array_merge($withImage, ['image_verified' => true]);
$d = vayuma_research_editorial_decision($verifiedImage, $verified);
check($d['image_allowed'] === true && $d['image_rights_status'] === 'verified_reusable' && $d['public_feed_eligible'] === 1,
    'per-image verified grant keeps the image and the item publishes with it');

$d = vayuma_research_editorial_decision($agriRecord, $verified);
check($d['image_allowed'] === false && $d['image_rights_status'] === 'not_provided', 'verified rights with no image candidate stores not_provided');

$d = vayuma_research_editorial_decision(array_merge($withImage, ['image_verified' => false]), ['auto_publish' => true, 'terms_status' => 'reviewed_allowed', 'image_rights' => 'not_reusable']);
check($d['image_allowed'] === false, 'image that failed verification is never allowed');

// --- Consistency with the reader gate --------------------------------------
// Every decision that is publicly visible must satisfy the reader gate, and the
// reader gate must never admit a row the policy would not publish.
$violations = 0; $visible = 0; $cases = 0;
$terms = ['reviewed_allowed', 'unknown', 'conditional', 'not_allowed'];
$rights = ['verified_reusable', 'not_provided', 'unverified', 'not_reusable'];
$records = [$agriRecord, $withImage, $weak, $offTopic];
foreach ($records as $rec) foreach ([true, false] as $auto) foreach ($terms as $t) foreach ($rights as $ri) {
    $cases++;
    $dec = vayuma_research_editorial_decision($rec, ['auto_publish' => $auto, 'terms_status' => $t, 'image_rights' => $ri]);
    $row = ['editorial_status' => $dec['editorial_status'], 'source_terms_status' => $dec['source_terms_status'],
        'image_rights_status' => $dec['image_rights_status'], 'public_feed_eligible' => $dec['public_feed_eligible']];
    $gate = vayuma_research_is_publicly_visible($row);
    if ($gate) $visible++;
    if ($gate !== ($dec['public_feed_eligible'] === 1)) $violations++;
    if ($gate && ($t !== 'reviewed_allowed' || !$auto)) $violations++;
}
check($violations === 0, "policy and reader gate agree across $cases combinations", "violations=$violations");
check($visible > 0 && $visible < $cases, "some but not all combinations are publicly visible ($visible of $cases)");

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
