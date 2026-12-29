<?php
declare(strict_types=1);

/**
 * Single authority for how externally harvested Community items are classified.
 *
 * Pure functions only: no database, no network, no globals. The staging writer
 * (research_staging.php) calls these; the feed reader gates on the values they
 * produce; admin review uses the same eligibility rule. Keeping one definition
 * prevents the three from drifting apart.
 *
 * Publishing rules (conditional automatic publishing):
 *  - An item auto-publishes only when ALL of these hold:
 *      1. the source carries an auto_publish decision. The staging writer passes FALSE for every
 *         source (release 2026-12-28): the Python manifest's flag never authorises publication, so
 *         rule 1 is currently never satisfied and every item waits for editorial review;
 *      2. the source's terms are reviewed_allowed (never unknown or conditional);
 *      3. the item is agriculturally relevant (score >= 2);
 *      4. any image it carries has verified_reusable rights.
 *  - Relevant items that miss any rule wait in needs_review.
 *  - Items with no agricultural signal, or whose source is not_allowed, are rejected.
 *  - Items with no verified image rights are stored as TEXT cards: the image
 *    is dropped, and image_rights_status becomes not_provided. A text card
 *    needs no image permission, so it can still publish.
 *  - An image is allowed only with its own per-image grant (record image_verified),
 *    never from a source-level flag. Text and image decisions are separate.
 */

const VAYUMA_RESEARCH_RELEVANCE_PUBLISH = 2;
const VAYUMA_RESEARCH_RELEVANCE_REVIEW = 1;

/**
 * Agricultural vocabulary. Strong terms count 1; weak terms count 0.5 because
 * they are common outside agriculture (e.g. "disease", "drought").
 * @var array<string,float>
 */
const VAYUMA_RESEARCH_AGRI_TERMS = [
    'agriculture' => 1, 'agricultural' => 1, 'agronomy' => 1, 'agribusiness' => 1,
    'farmer' => 1, 'farmers' => 1, 'farming' => 1, 'smallholder' => 1, 'smallholders' => 1,
    'crop' => 1, 'crops' => 1, 'harvest' => 1, 'seed' => 1, 'seeds' => 1, 'planting' => 1,
    'maize' => 1, 'beans' => 1, 'rice' => 1, 'wheat' => 1, 'tea' => 1, 'coffee' => 1,
    'horticulture' => 1, 'vegetable' => 1, 'vegetables' => 1, 'potato' => 1, 'potatoes' => 1,
    'livestock' => 1, 'dairy' => 1, 'cattle' => 1, 'poultry' => 1, 'goat' => 1, 'goats' => 1,
    'sheep' => 1, 'pig' => 1, 'pigs' => 1, 'pastoralist' => 1, 'pastoralists' => 1,
    'soil' => 1, 'irrigation' => 1, 'fertiliser' => 1, 'fertilizer' => 1, 'pest' => 1, 'pests' => 1,
    'extension' => 1, 'livelihood' => 1, 'livelihoods' => 1, 'food security' => 1,
    'climate-smart' => 1, 'pasture' => 1, 'fisheries' => 1, 'aquaculture' => 1,
    'disease' => 0.5, 'drought' => 0.5, 'rainfall' => 0.5, 'flood' => 0.5, 'market' => 0.5,
];

/**
 * @return array{score: float, terms: list<string>}
 */
function vayuma_research_relevance_score(string $title, string $excerpt): array
{
    $text = ' ' . strtolower(preg_replace('/[^\pL\pN\-]+/u', ' ', $title . ' ' . $excerpt) ?? '') . ' ';
    $score = 0.0;
    $matched = [];
    foreach (VAYUMA_RESEARCH_AGRI_TERMS as $term => $weight) {
        // Whole-word match so "pig" does not match "pigment" and "tea" does not match "steam".
        if (preg_match('/(?<![\pL\pN])' . preg_quote($term, '/') . '(?![\pL\pN])/u', $text) === 1) {
            $score += $weight;
            $matched[] = $term;
        }
    }
    return ['score' => $score, 'terms' => $matched];
}

/**
 * Canonical key for syndication dedupe: the same story republished by two
 * outlets on the same day gets one key. Title case, punctuation and spacing
 * are ignored; the calendar day of publication is included.
 */
function vayuma_research_canonical_key(string $title, ?string $publishedAt): string
{
    $normal = strtolower(preg_replace('/[^\pL\pN]+/u', ' ', $title) ?? '');
    $normal = trim((string)preg_replace('/\s+/', ' ', $normal));
    $day = $publishedAt !== null && preg_match('/^\d{4}-\d{2}-\d{2}/', $publishedAt) === 1
        ? substr($publishedAt, 0, 10) : 'undated';
    return hash('sha256', $normal . '|' . $day);
}

/**
 * Decide the stored editorial state for one harvested item.
 *
 * @param array{title:string, excerpt:string, published_at:?string, image_url:?string} $record
 * @param array{auto_publish:bool, terms_status:string, image_rights:string} $source
 * @return array{
 *   editorial_status:string, source_terms_status:string, image_rights_status:string,
 *   public_feed_eligible:int, image_allowed:bool, relevance_score:float, policy_reason:string
 * }
 */
function vayuma_research_editorial_decision(array $record, array $source): array
{
    $terms = (string)($source['terms_status'] ?? 'unknown');
    // Only an explicit reviewed_allowed or not_allowed is trusted. Anything else
    // (unknown, conditional, misspelt) is stored as unknown and cannot publish.
    if ($terms === 'not_allowed') {
        $storedTerms = 'not_allowed';
    } elseif ($terms === 'reviewed_allowed') {
        $storedTerms = 'reviewed_allowed';
    } else {
        $storedTerms = 'unknown';
    }

    $relevance = vayuma_research_relevance_score((string)($record['title'] ?? ''), (string)($record['excerpt'] ?? ''));
    $score = $relevance['score'];

    // Image: kept only when THIS image has its own verified grant and passed the
    // ingest probe (record['image_verified']). A source-level flag never allows an
    // image: a publisher's text reuse or a blanket image flag is not a rights basis.
    $hasImageCandidate = trim((string)($record['image_url'] ?? '')) !== '';
    $imageAllowed = $hasImageCandidate && ($record['image_verified'] ?? false) === true;
    $storedRights = $imageAllowed ? 'verified_reusable' : 'not_provided';

    $base = [
        'source_terms_status' => $storedTerms,
        'image_rights_status' => $storedRights,
        'image_allowed' => $imageAllowed,
        'relevance_score' => $score,
    ];

    if ($storedTerms === 'not_allowed') {
        return $base + ['editorial_status' => 'rejected', 'public_feed_eligible' => 0, 'policy_reason' => 'terms_not_allowed'];
    }
    if ($score < VAYUMA_RESEARCH_RELEVANCE_REVIEW) {
        return $base + ['editorial_status' => 'rejected', 'public_feed_eligible' => 0, 'policy_reason' => 'not_agricultural'];
    }
    if ($score < VAYUMA_RESEARCH_RELEVANCE_PUBLISH) {
        return $base + ['editorial_status' => 'needs_review', 'public_feed_eligible' => 0, 'policy_reason' => 'relevance_borderline'];
    }
    if ($storedTerms !== 'reviewed_allowed') {
        return $base + ['editorial_status' => 'needs_review', 'public_feed_eligible' => 0, 'policy_reason' => 'terms_unreviewed'];
    }
    if (empty($source['auto_publish'])) {
        return $base + ['editorial_status' => 'needs_review', 'public_feed_eligible' => 0, 'policy_reason' => 'source_not_auto'];
    }
    return $base + ['editorial_status' => 'approved', 'public_feed_eligible' => 1, 'policy_reason' => 'auto_policy'];
}

/**
 * The reader's eligibility gate, stated once. Mirrors the SQL in
 * api/community/feed.php and the review rule in research_staging.php.
 */
function vayuma_research_is_publicly_visible(array $row): bool
{
    return ($row['editorial_status'] ?? '') === 'approved'
        && ($row['source_terms_status'] ?? '') === 'reviewed_allowed'
        && in_array($row['image_rights_status'] ?? '', ['verified_reusable', 'not_provided'], true)
        && (int)($row['public_feed_eligible'] ?? 0) === 1;
}

/**
 * Version of the editorial rules above. Stored on every automatically evaluated
 * row so a later re-evaluation can show which rules produced each decision.
 * Bump this whenever a rule in this file changes behaviour.
 */
const VAYUMA_RESEARCH_POLICY_VERSION = '2026-12-28.2';

/**
 * Agricultural visual categories. Assigned from a verified image grant or from
 * editorial input only. Never inferred from pixels, so no diagnosis is implied.
 * @var array<string,string>
 */
const VAYUMA_RESEARCH_VISUAL_CATEGORIES = [
    'crop_health_comparison' => 'Healthy vs stressed crop',
    'nutrient_pest_disease' => 'Deficiency, pest or disease symptoms',
    'growth_stage_harvest' => 'Growth stages and harvest readiness',
    'produce_quality_grading' => 'Produce quality and market grading',
    'inputs_counterfeit_awareness' => 'Certified inputs and counterfeit awareness',
    'soil_erosion' => 'Soil health and erosion control',
    'irrigation_water' => 'Irrigation and water conservation',
    'climate_smart' => 'Climate-smart farming',
    'post_harvest_handling' => 'Post-harvest handling and storage',
    'hermetic_aflatoxin' => 'Hermetic storage and aflatoxin prevention',
    'livestock_health' => 'Livestock health and management',
    'equipment_demonstration' => 'Equipment and practical demonstration',
];

/** @return bool true when the key is one of the allowed visual categories */
function vayuma_research_visual_category_valid(string $key): bool
{
    return array_key_exists($key, VAYUMA_RESEARCH_VISUAL_CATEGORIES);
}

/** Kenya-specific place evidence. Generic words such as "Africa" never qualify. */
const VAYUMA_RESEARCH_GEO_KENYA = ['kenya', 'kenyan', 'nairobi', 'mombasa', 'kisumu', 'nakuru', 'eldoret',
    'kiambu', 'machakos', 'meru', 'nyeri', 'kakamega', 'embu', 'kitui', 'kalro', 'kamis'];
const VAYUMA_RESEARCH_GEO_EAST_AFRICA = ['uganda', 'ugandan', 'tanzania', 'tanzanian', 'rwanda', 'rwandan',
    'ethiopia', 'ethiopian', 'burundi', 'east africa', 'east african'];

/**
 * Geographic scope of a research item: 'kenya', 'east_africa' or 'unspecified'.
 * Kenya requires either a Kenyan source (manifest geo_scope) or a Kenya-specific
 * place or institution name in the text. "Africa" alone is never enough.
 */
function vayuma_research_geo_scope(string $title, string $excerpt, string $sourceGeo = ''): string
{
    if (strtolower(trim($sourceGeo)) === 'kenya') return 'kenya';
    $text = ' ' . strtolower(preg_replace('/[^\pL\pN]+/u', ' ', $title . ' ' . $excerpt) ?? '') . ' ';
    foreach (VAYUMA_RESEARCH_GEO_KENYA as $term) {
        if (preg_match('/(?<![\pL\pN])' . preg_quote($term, '/') . '(?![\pL\pN])/u', $text) === 1) return 'kenya';
    }
    foreach (VAYUMA_RESEARCH_GEO_EAST_AFRICA as $term) {
        if (preg_match('/(?<![\pL\pN])' . preg_quote($term, '/') . '(?![\pL\pN])/u', $text) === 1) return 'east_africa';
    }
    return 'unspecified';
}
