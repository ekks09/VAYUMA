<?php
/**
 * VAYUMA Community heartbeat — the source-less content engine (2026-12-22).
 *
 * WHY THIS EXISTS
 * The rebuilt community was designed around an external research/ingestion
 * pipeline: public-agronomy sources are harvested by a GitHub Action into a
 * ranked feed artifact, and cron refreshes it. On this deployment (Render Free,
 * GitHub, TiDB) none of that can run: free services have no cron scheduler, the
 * workflow needs a repository secret that has never been set, the artifact
 * directory ships empty, and Render's filesystem is wiped on every redeploy,
 * restart or 15-minute spin-down. The result was a feed that looked dead —
 * "no sources can ever load", "not even one post", while dozens of published
 * posts sat untouched in TiDB.
 *
 * THE REPLACEMENT LOGIC
 * Instead of depending on inflow from outside, the community sustains itself
 * from what the platform already owns: an approved, original editorial bank of
 * Kenyan farming prompts, published by the official VAYUMA desk into whichever
 * circle has gone quiet. It needs no cron, no secret, no network egress and no
 * artifact — it runs at most once per interval, triggered by ordinary feed
 * traffic (or by admin/dashboard action, or by cron on hosts that have one), and
 * every write is idempotent through community_posts.seed_key.
 *
 * RULES THAT ARE NEVER BROKEN
 *  - No invented statistics, prices, harvest numbers or quotes. Every prompt is a
 *    question or a practice description that a human editor approved, and the
 *    member is asked to supply the local facts.
 *  - No fake social proof. Heartbeat posts carry no upvotes, no comments and the
 *    existing 'Field Guide' label, never a fake timestamp or a fake farmer.
 *  - No chemical dosages. Risk tier A only; pest/weed prompts route the reader to
 *    a certified agro-vet dealer or extension officer, matching lib/agronomy_knowledge.
 *  - Never spam the member: one post per quiet circle, a hard daily cap, and a
 *    circle is only filled when it has run dry or run thin (see vayuma_cm_heartbeat_plan()).
 */

require_once __DIR__ . '/core.php';

const VAYUMA_HEARTBEAT_LEASE_KEY = 'community_heartbeat';
const VAYUMA_HEARTBEAT_INTERVAL = 900;      /* seconds between ticks  */
const VAYUMA_HEARTBEAT_DAILY_CAP = 6;       /* posts per day, globally */
const VAYUMA_HEARTBEAT_QUIET_HOURS = 36;   /* a circle this quiet gets a prompt */
const VAYUMA_HEARTBEAT_CIRCLE_MIN_POSTS = 3;
/* Desk profile blurb. Kept under community_profiles.bio's 160-char limit on purpose. */
const VAYUMA_HEARTBEAT_DESK_BIO = 'Practical Kenyan farming guides and discussion prompts from the VAYUMA desk. Confirm rates with your county extension officer or agro-vet.';

/**
 * The editorial bank. circle => list of prompts.
 * Original VAYUMA discussion prompts, derived from the approved starter bank
 * (docs/KENYA_COMMUNITY_POST_STARTERS_2026-12.md) and the platform's agronomy
 * knowledge base. Questions invite the member's own local facts; guides state
 * only widely accepted practice and point to local advisers.
 */
function vayuma_cm_heartbeat_catalogue(): array
{
    return [
        ['k' => 'maize-planting-window', 'circle' => 'maize', 'flair' => 'question', 'risk' => 'A',
            'title' => 'When did you plant your maize this season?',
            'body' => "Planting date is the single biggest difference between a good and a poor ear. Tell us your county and the date you put seed in, and whether the rains met your plan.\n\nIf you missed the usual window, say what you switched to — early-maturing variety, a different crop, or waiting for the next rains."],
        ['k' => 'maize-topdressing-timing', 'circle' => 'maize', 'flair' => 'guide', 'risk' => 'A',
            'title' => 'Top-dressing: timing matters as much as the bag',
            'body' => "Splitting the second application into two smaller doses, and doing it when the soil is moist, usually feeds the plant better than one heavy dose on dry ground. Apply along the row, not against the stem, and earth up afterwards.\n\nWhatever you use, follow the label rate and your soil test. Ask an extension officer or a certified agro-vet dealer before changing rates for your field.\n\nWhat timing worked for you last season?"],
        ['k' => 'maize-storage-moisture', 'circle' => 'maize', 'flair' => 'tip', 'risk' => 'A',
            'title' => 'Dry it properly before you store it',
            'body' => "Most grain losses happen after harvest, not in the field. Dry maize on a raised tarp or slab until the kernels crack rather than dent, store off the floor in a dry, ventilated place, and keep a simple record of when each bag went in.\n\nHow are you drying and storing this year — and what is costing you the most?"],
        ['k' => 'beans-inoculant', 'circle' => 'legumes', 'flair' => 'question', 'risk' => 'A',
            'title' => 'Have you tried inoculant on your beans?',
            'body' => "Bean rhizobium inoculant helps the plant fix its own nitrogen. Some growers see a clear difference, others see little — it depends on soil history, moisture and whether the seed was treated with a fungicide that kills the inoculant.\n\nIf you have used it: which product, which county, and did you notice a difference? Please say whether you applied it separately from any treated seed."],
        ['k' => 'beans-pulling-weeds-early', 'circle' => 'legumes', 'flair' => 'guide', 'risk' => 'A',
            'title' => 'Beans compete worst in the first six weeks',
            'body' => "The first weeding, done early and shallow, usually protects more yield than a later heavy one — beans lodge and damage easily. Work between the rows when the soil is slightly dry so you do not pull the plants with the weeds.\n\nHow many weedings do you make, and which one gives you the biggest difference?"],
        ['k' => 'dairy-milk-hygiene', 'circle' => 'dairy', 'flair' => 'tip', 'risk' => 'A',
            'title' => 'The four things that most change milk quality',
            'body' => "Clean hands and udder before stripping, the first streames milk drawn off and kept away from the bulk, immediate cooling after milking, and a container that is washed and drained upside down. Grade deductions usually trace back to one of those four.\n\nWhich one is hardest to hold to in your setting, and how do you manage it?"],
        ['k' => 'dairy-fodder-plan', 'circle' => 'dairy', 'flair' => 'question', 'risk' => 'A',
            'title' => 'What is your fodder plan for the next 90 days?',
            'body' => "Feed is the biggest monthly cost on most small dairy units. Some growers cut and carry, some conserve (hay, silage, fodder banks), some buy. The plan usually breaks down in the driest weeks, not the wet ones.\n\nShare your district, the animals you carry, and what you are conserving or buying right now. For ration changes, involve a qualified livestock adviser or vet."],
        ['k' => 'poultry-brooding-heat', 'circle' => 'poultry', 'flair' => 'guide', 'risk' => 'A',
            'title' => 'Brooding: watch the chicks, not the thermometer alone',
            'body' => "Evenly spread chicks mean the temperature is right. Huddled under the heat means it is cold; pressed against the walls and panting means it is too hot; a ring around the feeder usually means drafts. Clean water and dry litter matter as much as heat in the first week.\n\nWhat is your brooding setup — coal pot, bulb, gas, or solar — and what is your first-week mortality?"],
        ['k' => 'poultry-vaccination-record', 'circle' => 'poultry', 'flair' => 'question', 'risk' => 'A',
            'title' => 'Do you keep a vaccination calendar on the wall?',
            'body' => "Newcastle and Gumboro schedules are the two that most often get missed in free-range and kienyeji units, usually because the birds arrived without a record. A calendar written on the house door and a note of the batch arrival date keeps the schedule honest.\n\nWhat does your schedule look like, and where do you source your vaccines — vet, government officer, or agro-vet?"],
        ['k' => 'livestock-water-distance', 'circle' => 'livestock', 'flair' => 'question', 'risk' => 'A',
            'title' => 'How far is your nearest reliable watering point?',
            'body' => "Long walking distances to water cost condition, especially in milk and in pregnancy, and they concentrate parasites at the point itself. Some groups solve it with a trough on the grazing, others with a cut-and-carry shift.\n\nTell us your county, species and how you handle water in the driest month."],
        ['k' => 'livestock-housing-night', 'circle' => 'livestock', 'flair' => 'tip', 'risk' => 'A',
            'title' => 'Night housing is a health decision, not only security',
            'body' => "Confined, dry, ventilated overnight housing reduces predation and tick exposure, and it makes manure collection easy. The failure mode is a house that is damp and airless — that is where respiratory problems come from.\n\nHow do you house goats or sheep at night, and do you lime or clean the floor?"],
        ['k' => 'potatoes-seed-source', 'circle' => 'potatoes', 'flair' => 'question', 'risk' => 'A',
            'title' => 'Where did your seed potatoes come from this season?',
            'body' => "Certified seed costs more at planting and usually pays back in tuber size and in the absence of bacterial ring rot and late blight carry-over. Market potatoes used as seed are a common reason for a poor grade.\n\nName your source (certified, cooperative, own saved, market) and what you harvested per acre."],
        ['k' => 'potatoes-blight-scouting', 'circle' => 'potatoes', 'flair' => 'alert', 'risk' => 'A',
            'title' => 'Late blight watch: check the lower leaves after every heavy rain',
            'body' => "Blight moves overnight in wet, mild weather. Walk the field twice a week after rain, look at the lower canopy first, and remove and destroy (do not compost) any leaf with a water-soaked blotch or white sporulation.\n\nIf you need a control programme, take the sample to a certified agro-vet dealer or your extension officer rather than guessing a rate. Which counties are seeing it now?"],
        ['k' => 'vegetables-irrigation-time', 'circle' => 'vegetables', 'flair' => 'tip', 'risk' => 'A',
            'title' => 'Water early, and water the soil not the leaf',
            'body' => "Morning irrigation on kale, sukuma and tomatoes reduces leaf wetness time, which is what drives most fungal problems in a kitchen garden. A short, deep soak at the root beats a frequent sprinkle over the canopy.\n\nWhat are you using — drip, furrow, cans, or rain only — and what does it cost you per week?"],
        ['k' => 'vegetables-planting-calendar', 'circle' => 'vegetables', 'flair' => 'question', 'risk' => 'A',
            'title' => 'Share your vegetable planting calendar for this county',
            'body' => "The same kale seed gives different results in Nyandarua and in Machakos. A shared calendar — crop, sowing date, transplant date, first harvest — is the most useful thing this circle can hold.\n\nReply with county, crop, and the dates you actually used this season."],
        ['k' => 'fruits-pruning-citrus', 'circle' => 'fruits', 'flair' => 'guide', 'risk' => 'A',
            'title' => 'Open the centre of the tree',
            'body' => "In citrus and mango, most of the fruiting wood wants light. Removing crossing and inward-growing branches, and keeping the canopy low enough to pick safely, improves size and spray coverage far more than heavy feeding does.\n\nWhen do you prune, and what do you do with the cut material?"],
        ['k' => 'fruits-avocado-market', 'circle' => 'fruits', 'flair' => 'question', 'risk' => 'A',
            'title' => 'Who is actually buying your avocados, and at what grade?',
            'body' => "Maturity, dry-matter and size decide the price, and the same tree can return very different money depending on whether you sell to a broker, a packhouse, or a cooperative. Harvesting too early costs the most.\n\nWho buys from you, and how is your fruit graded and measured at the farm gate?"],
        ['k' => 'cash-crops-coop-payment', 'circle' => 'cash-crops', 'flair' => 'question', 'risk' => 'A',
            'title' => 'How long between delivering your coffee or tea and being paid?',
            'body' => "Payment timing and the deductions on the payslip are the two things most smallholders cannot compare across factories. Sharing them helps people choose where to deliver.\n\nGive your county, the factory or society, the weeks from delivery to payment, and what was deducted. No personal details or phone numbers, please."],
        ['k' => 'pests-scouting-route', 'circle' => 'pests', 'flair' => 'guide', 'risk' => 'A',
            'title' => 'Scout on a W route, not down the edge',
            'body' => "Walking a W through the field and stopping at five points to inspect plants gives a fair picture; walking only the headland always looks better than the middle. Count insects on ten plants per stop and write the number down — memory is what makes people spray too early.\n\nFor any identification, photograph the pest on a plain background and post it here with your county."],
        ['k' => 'pests-fall-armyworm-signs', 'circle' => 'pests', 'flair' => 'alert', 'risk' => 'A',
            'title' => 'Fall armyworm: the signs to look for in the whorl',
            'body' => "Shredded young leaves with damp frass packed into the whorl, and small rows of eggs on the leaf above the whorl, are the tell. Catching it while the larvae are small is what protects the ear.\n\nIf you are seeing it, post county, stage of the crop, and what you have tried. Speak to a certified agro-vet dealer or your extension officer before applying anything."],
        ['k' => 'soil-test-first', 'circle' => 'soil', 'flair' => 'tip', 'risk' => 'A',
            'title' => 'One soil test can replace three seasons of guessing',
            'body' => "pH, phosphorus and potassium decide whether fertiliser pays you back. In much of the highlands the limiting factor is acidity, not the amount of DAP — and lime is cheaper than wasted fertiliser.\n\nHas anyone here used a soil test to change what they apply? Tell us the lab, the result, and what you changed. Samples: several sub-samples from one zone, 15 cm deep, in a clean bucket."],
        ['k' => 'soil-lime-question', 'circle' => 'soil', 'flair' => 'question', 'risk' => 'A',
            'title' => 'Do you use lime, and how did you decide?',
            'body' => "Some growers apply lime because a neighbour did, others because a test said the pH was low. The response is much clearer when you know the starting pH and you spread it well before planting.\n\nWhat is your county, what did you apply per acre, and what changed in the following season?"],
        ['k' => 'irrigation-drip-cost', 'circle' => 'irrigation', 'flair' => 'question', 'risk' => 'A',
            'title' => 'What did your drip line actually cost per plot?',
            'body' => "Kit price, pump or tank head, filters, and the labour to flush the lines are the four costs people forget when comparing irrigation options. Real numbers help everyone else decide.\n\nGive the size of the plot, the source (river, borehole, tank, rain), and what you paid — no supplier details needed."],
        ['k' => 'irrigation-water-scheduling', 'circle' => 'irrigation', 'flair' => 'guide', 'risk' => 'A',
            'title' => 'Irrigate by the soil, not the clock',
            'body' => "Squeeze a handful of soil from root depth: if it forms a crumb that breaks easily, most vegetables have enough. If it is powdery, they are thirsty. Checking twice a week beats a fixed schedule that ignores the weather.\n\nHow do you decide when to run the lines?"],
        ['k' => 'weather-record-rains', 'circle' => 'weather', 'flair' => 'question', 'risk' => 'A',
            'title' => 'Did the short rains arrive when the outlook said they would?',
            'body' => "Seasonal outlooks are probabilities, not promises, and the value comes from comparing them to what fell on your land. Tell us your ward, the date your first good rain came, and what you planted after it.\n\nIf you keep a simple rain record — even a bottle gauge — say what it measured."],
        ['k' => 'weather-farm-plan-adjust', 'circle' => 'weather', 'flair' => 'tip', 'risk' => 'A',
            'title' => 'Have a plan B seed rate for a late onset',
            'body' => "If the rains arrive three weeks late, the usual response is to switch to an earlier-maturing variety rather than plant the same seed late and hope. Holding a small reserve of early seed, or knowing where you can get it fast, protects the season.\n\nWhat is your plan when the rains do not come?"],
        ['k' => 'market-price-record', 'circle' => 'market', 'flair' => 'question', 'risk' => 'A',
            'title' => 'What is a buyer offering near you this week?',
            'body' => "Reply with county, market, crop, grade or moisture, the date, and the price per bag, crate or kilogram. Please do not post private phone numbers, and do not treat one market's quote as a national price — the spread between two markets 30 km apart is often larger than most expected."],
        ['k' => 'market-transport-cost', 'circle' => 'market', 'flair' => 'question', 'risk' => 'A',
            'title' => 'What does it cost you to get one tonne to the buyer?',
            'body' => "Transport and brokerage often eat the margin people think is price risk. If you share the distance, the mode (my pickup, cooperative truck, broker collects), and the total cost, everyone can compare what a quoted price really means."],
        ['k' => 'market-contract-questions', 'circle' => 'market', 'flair' => 'guide', 'risk' => 'A',
            'title' => 'Four questions before you sign a buy contract',
            'body' => "What quantity and grade will they actually accept? Who pays transport, and to what point? What is the price per grade, and how are rejects treated? When is payment made after delivery, and in what form?\n\nWrite the answers down before harvesting. Which of the four has cost you money in the past?"],
        ['k' => 'fish-bees-pond-tie-up', 'circle' => 'fish-bees', 'flair' => 'question', 'risk' => 'A',
            'title' => 'How do you manage water in a small pond through the dry months?',
            'body' => "Depth, a functioning inlet and outlet, and keeping the bunds clear of trees decide whether a pond survives January. Some growers tie up with a pump from a shallow well; others plan an early harvest instead.\n\nGive your county, pond size, and the water source you rely on."],
        ['k' => 'fish-bees-hive-placement', 'circle' => 'fish-bees', 'flair' => 'tip', 'risk' => 'A',
            'title' => 'Hive placement: morning sun, wind behind, water near',
            'body' => "Entrances facing the morning sun get bees out early; a windbreak behind the hive reduces stress; a water source within short flight keeps them out of neighbouring tanks. Shade in the hottest months and a clear take-off path matter more than the type of hive.\n\nWhere have you placed yours, and how has the season gone?"],
        ['k' => 'general-photo-update', 'circle' => 'general', 'flair' => 'question', 'risk' => 'A',
            'title' => 'Post one photo of your farm this week',
            'body' => "One photo and one sentence — what you are doing and what is worrying you — is the most useful post this circle gets. Photograph the plant, not your home or anyone's face, and leave off your exact location if you would rather."],
        ['k' => 'general-extension-officer', 'circle' => 'general', 'flair' => 'question', 'risk' => 'A',
            'title' => 'When did an extension officer last visit your farm?',
            'body' => "Knowing who covers your ward, and what they can actually help with (soil sampling, vaccination days, farmer records, group registration), changes how useful the visit is. If you were told you would be called, and never were, say so.\n\nWhich services did you get, and what was missing?"],
    ];
}

/**
 * Idempotency key. A prompt republishes only once per cycle (month), so the bank
 * ROTATES instead of running dry: 34 prompts at up to 6/day would be exhausted in a
 * week and the feed would go dead again, which is the failure this engine exists to
 * end. Cycle 2026-12 → 'hb:maize-planting-window:2026-12'.
 */
function vayuma_cm_heartbeat_seed_key(string $k, string $cycle): string
{
    return 'hb:' . preg_replace('/[^a-z0-9_-]/i', '', $k) . ':' . preg_replace('/[^0-9-]/', '', $cycle);
}

/** Pure tick gate, so the behaviour is testable without a database. */
function vayuma_cm_heartbeat_due(int $lastRunTs, int $now, int $intervalSeconds = VAYUMA_HEARTBEAT_INTERVAL): bool
{
    $interval = max(60, (int)$intervalSeconds);
    return $lastRunTs <= 0 || ($now - $lastRunTs) >= $interval;
}

/**
 * Which catalogue items may publish right now.
 * A circle is only filled when it is genuinely quiet, and a key that already
 * exists in the corpus (any week) is skipped so the bank keeps moving forward.
 */
function vayuma_cm_heartbeat_plan(array $catalogue, array $circleLatest, array $publishedKeys, array $everCount, string $cycle, int $cap, int $now, int $corpusTotal = 0, array $circleTotals = []): array
{
    $cap = max(1, $cap);
    $quiet = [];
    foreach ($circleLatest as $slug => $lastTs) {
        // An empty circle (last = 0) is always quiet — that is the priority case.
        $quiet[$slug] = ((int)$lastTs === 0) || (($now - (int)$lastTs) >= VAYUMA_HEARTBEAT_QUIET_HOURS * 3600);
        // A circle that has only ever held one or two posts also counts as needing a
        // prompt even when its last post was minutes ago: an active but visibly empty
        // circle still reads as a dead circle to a member opening it. Only applies when
        // the caller supplied real totals, so a caller checking the pure time rule can
        // leave it out.
        if (array_key_exists($slug, $circleTotals)
            && (int)$circleTotals[$slug] < VAYUMA_HEARTBEAT_CIRCLE_MIN_POSTS) {
            $quiet[$slug] = true;
        }
    }
    $quietPool = [];
    $anyPool = [];
    foreach ($catalogue as $item) {
        $slug = (string)($item['circle'] ?? 'general');
        $key = vayuma_cm_heartbeat_seed_key((string)($item['k'] ?? ''), $cycle);
        if (isset($publishedKeys[$key])) continue;                    // already live this cycle
        $row = ['seed_key' => $key, 'rank' => (int)($everCount[(string)($item['k'] ?? '')] ?? 0)] + $item;
        $anyPool[] = $row;
        // A circle missing from the map has never been posted to: that is the priority
        // case, not a warning.
        if (!array_key_exists($slug, $circleLatest) || !empty($quiet[$slug])) $quietPool[] = $row;
    }
    // Brand-new prompts first, then the oldest-rotating ones, so a first run fills
    // every starved circle before any prompt is repeated.
    $sortRank = static fn(array $a, array $b) => [$a['rank'], $a['circle']] <=> [$b['rank'], $b['circle']];
    usort($quietPool, $sortRank);
    usort($anyPool, $sortRank);

    $take = static function (array $pool, int $max) use ($sortRank): array {
        $perCircle = [];
        $picked = [];
        foreach ($pool as $item) {
            if (count($picked) >= $max) break;
            $slug = (string)$item['circle'];
            if (($perCircle[$slug] ?? 0) >= 1) continue;              // one prompt per circle per tick
            $perCircle[$slug] = 1;
            unset($item['rank']);
            $picked[] = $item;
        }
        return $picked;
    };

    $plan = $take($quietPool, $cap);
    // A near-empty community is its own emergency: if nothing looked quiet but the
    // whole corpus is smaller than a page, publish anyway so the first screen is never
    // blank. A healthy corpus is never touched (that is what keeps the engine silent).
    if (!$plan && $corpusTotal < 12) {
        $plan = $take($anyPool, min($cap, 3));
    }
    return $plan;
}

/**
 * Daily publish allowance for a corpus of this size. The configured cap is the floor;
 * a near-empty community gets up to 12 prompts a day so it can be worth joining within
 * a week, and a corpus that has grown past 60 posts never gets the extra volume.
 */
function vayuma_cm_heartbeat_cap(int $corpusTotal, int $configured = VAYUMA_HEARTBEAT_DAILY_CAP): int
{
    $configured = max(1, (int)$configured);
    if ($corpusTotal < 24) return max($configured, 12);
    if ($corpusTotal < 60) return max($configured, 9);
    return $configured;
}

/** Ensures the state table exists and returns the lease row. */
function vayuma_cm_heartbeat_state($conn, bool $create = true): array
{
    if ($create && !vayuma_cm_table_exists($conn, 'community_heartbeat_state')) {
        $conn->query("CREATE TABLE IF NOT EXISTS community_heartbeat_state (
            lease_key VARCHAR(32) NOT NULL PRIMARY KEY,
            last_run_at DATETIME NULL,
            day_key CHAR(10) NOT NULL DEFAULT '',
            published_today INT NOT NULL DEFAULT 0,
            last_report TEXT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
    $res = $conn->query("SELECT last_run_at, day_key, published_today FROM community_heartbeat_state WHERE lease_key = '" . VAYUMA_HEARTBEAT_LEASE_KEY . "' LIMIT 1");
    $row = $res ? $res->fetch_assoc() : null;
    return [
        'last_run_ts' => empty($row['last_run_at']) ? 0 : (strtotime((string)$row['last_run_at'] . ' UTC') ?: 0),
        'day_key' => (string)($row['day_key'] ?? ''),
        'published_today' => (int)($row['published_today'] ?? 0),
    ];
}

/**
 * Atomic lease. Only one process on the host proceeds per interval; everyone else
 * gets false and carries on serving the feed. Safe on TiDB (no GET_LOCK reliance).
 */
function vayuma_cm_heartbeat_claim($conn, int $now = 0, int $interval = VAYUMA_HEARTBEAT_INTERVAL): bool
{
    $now = $now ?: time();
    $stamp = gmdate('Y-m-d H:i:s', $now);
    $key = VAYUMA_HEARTBEAT_LEASE_KEY;
    $conn->query("INSERT IGNORE INTO community_heartbeat_state (lease_key, last_run_at, day_key, published_today)
        VALUES ('$key', '$stamp', '', 0)");
    $min = max(60, (int)$interval);
    // Conditional UPDATE: affected rows 1 means we took the lease.
    $conn->query("UPDATE community_heartbeat_state SET last_run_at = '$stamp'
        WHERE lease_key = '$key' AND (last_run_at IS NULL OR last_run_at <= DATE_SUB('$stamp', INTERVAL $min SECOND))");
    return $conn->affected_rows === 1;
}

/** Official @Vayuma_VC author profile, created on first use. */
function vayuma_cm_heartbeat_desk_profile($conn): int
{
    $id = vayuma_cm_vc_profile_id($conn);
    if ($id > 0) return $id;
    // community_profiles.bio is VARCHAR(160) and the column is strict on TiDB: an
    // over-length bio threw 'Data Too Long' and the whole heartbeat died with it.
    $GLOBALS['VAYUMA_CM_DESK_BIO'] = (string)($GLOBALS['VAYUMA_CM_DESK_BIO'] ?? VAYUMA_HEARTBEAT_DESK_BIO);
    $bio = $GLOBALS['VAYUMA_CM_DESK_BIO'];
    if (function_exists('mb_strlen') ? mb_strlen($bio) > 160 : strlen($bio) > 160) {
        $bio = function_exists('mb_substr') ? mb_substr($bio, 0, 157) : substr($bio, 0, 157);
        $bio .= '...';
        $GLOBALS['VAYUMA_CM_DESK_BIO'] = $bio;
    }
    $conn->query("INSERT INTO community_profiles
        (user_id, handle, handle_lc, display_name, bio, county, is_official, is_banned, is_trusted, lang, onboarded_at)
        VALUES (NULL, 'Vayuma_VC', 'vayuma_vc', 'Vayuma Agronomist',
        '{$bio}',
        'All Kenya', 1, 0, 1, 'en', UTC_TIMESTAMP())");
    return (int)$conn->insert_id;
}

/** Last published post per circle, as unix timestamps (0 when the circle is empty). */
function vayuma_cm_heartbeat_circle_latest($conn): array
{
    $out = [];
    $res = $conn->query("SELECT circle_slug, UNIX_TIMESTAMP(MAX(created_at)) AS last_ts, COUNT(*) AS total
        FROM community_posts WHERE status = 'published' GROUP BY circle_slug");
    while ($res && ($r = $res->fetch_assoc())) {
        $out[(string)$r['circle_slug']] = ['last' => (int)$r['last_ts'], 'total' => (int)$r['total']];
    }
    // Circles that exist but have never been posted to are the priority.
    $res = $conn->query("SELECT slug FROM community_circles");
    while ($res && ($r = $res->fetch_assoc())) {
        $slug = (string)$r['slug'];
        if (!isset($out[$slug])) $out[$slug] = ['last' => 0, 'total' => 0];
    }
    return $out;
}

/** Full hb:* seed keys currently in the corpus, plus how often each prompt ran. */
function vayuma_cm_heartbeat_existing_keys($conn): array
{
    $publishedKeys = [];
    $everCount = [];
    $res = $conn->query("SELECT seed_key FROM community_posts WHERE seed_key LIKE 'hb:%'");
    while ($res && ($r = $res->fetch_assoc())) {
        $raw = (string)$r['seed_key'];
        $publishedKeys[$raw] = true;
        $parts = explode(':', $raw);
        if (isset($parts[1]) && $parts[1] !== '') {
            $everCount[$parts[1]] = (int)($everCount[$parts[1]] ?? 0) + 1;
        }
    }
    return ['keys' => $publishedKeys, 'ever' => $everCount];
}

/**
 * Publish the due prompts. Returns a report so the caller (feed tick, admin button
 * or cron) can log or display exactly what happened.
 */
function vayuma_cm_heartbeat_run($conn, array $opts = []): array
{
    $now = (int)($opts['now'] ?? time());
    $capOverride = isset($opts['daily_cap']) ? (int)$opts['daily_cap'] : 0;
    $force = !empty($opts['force']);
    $report = ['ran' => false, 'reason' => '', 'published' => [], 'skipped' => [], 'circles' => 0];

    if (!vayuma_cm_table_exists($conn, 'community_posts') || !vayuma_cm_table_exists($conn, 'community_profiles')) {
        $report['reason'] = 'migrate';
        return $report;
    }
    $state = vayuma_cm_heartbeat_state($conn);
    if ($force) {
        // An explicit operator action ignores the lease, but still needs the row to exist
        // so published_today is counted against the same daily cap as the tick.
        //
        // 2026-12-22 live defect: this used 'ON DUPLICATE KEY UPDATE lease_key = lease_key',
        // i.e. an assignment to the primary key. TiDB rejected it, the exception escaped
        // run(), and the Admin button answered "the heartbeat could not run" while ordinary
        // feed traffic (which never takes this branch) kept publishing. INSERT IGNORE is
        // accepted everywhere, and the whole block is non-fatal: losing the state row must
        // degrade the daily-cap counter, never stop the community from getting content.
        try {
            $conn->query("INSERT IGNORE INTO community_heartbeat_state
                (lease_key, last_run_at, day_key, published_today)
                VALUES ('" . VAYUMA_HEARTBEAT_LEASE_KEY . "', '" . gmdate('Y-m-d H:i:s', $now) . "', '', 0)");
            // Stamp the lease too, so the next page of traffic does not immediately re-tick.
            $conn->query("UPDATE community_heartbeat_state SET last_run_at = '" . gmdate('Y-m-d H:i:s', $now)
                . "' WHERE lease_key = '" . VAYUMA_HEARTBEAT_LEASE_KEY . "'");
            $state = vayuma_cm_heartbeat_state($conn, false);
        } catch (Throwable $stateError) {
            error_log('VAYUMA heartbeat state row unavailable (continuing): ' . $stateError->getMessage());
            $report['state_error'] = $stateError->getMessage();
        }
    }
    if (!$force && !vayuma_cm_heartbeat_due((int)$state['last_run_ts'], $now)) {
        $report['reason'] = 'not_due';
        return $report;
    }
    if (!$force && !vayuma_cm_heartbeat_claim($conn, $now)) {
        $report['reason'] = 'leased';
        return $report;
    }

    // An empty community needs filling faster than a stocked one: 6 prompts a day on a
    // corpus of ten posts is two weeks of work, which is not a living feed. The scale-up
    // only applies below the empty thresholds and never runs on a healthy corpus.
    $latest = vayuma_cm_heartbeat_circle_latest($conn);
    $corpusTotal = 0;
    foreach ($latest as $row) {
        $corpusTotal += (int)$row['total'];
    }
    // An explicit cap from the operator (admin form, cron flag) is honoured exactly;
    // the corpus-aware scale-up only applies when nobody asked for a specific number.
    $cap = $capOverride > 0 ? max(1, min(24, $capOverride)) : vayuma_cm_heartbeat_cap($corpusTotal, VAYUMA_HEARTBEAT_DAILY_CAP);
    $report['cap'] = $cap;
    $report['cap_source'] = $capOverride > 0 ? 'operator' : 'automatic';
    $report['corpus'] = $corpusTotal;

    $dayKey = gmdate('Y-m-d', $now);
    $alreadyToday = ((string)$state['day_key'] === $dayKey) ? (int)$state['published_today'] : 0;
    $remaining = max(0, $cap - $alreadyToday);
    if ($remaining === 0) {
        $report['reason'] = 'daily_cap';
        return $report;
    }

    $deskId = vayuma_cm_heartbeat_desk_profile($conn);
    if ($deskId <= 0) {
        $report['reason'] = 'no_desk_profile';
        return $report;
    }

    $report['circles'] = count($latest);
    $quietLatest = [];
    $circleTotals = [];
    foreach ($latest as $slug => $row) {
        $quietLatest[$slug] = (int)$row['last'];
        $circleTotals[$slug] = (int)$row['total'];
    }

    $cycle = gmdate('Y-m', $now);
    $known = vayuma_cm_heartbeat_existing_keys($conn);
    $plan = array_slice(
        vayuma_cm_heartbeat_plan(vayuma_cm_heartbeat_catalogue(), $quietLatest,
            $known['keys'], $known['ever'], $cycle, $remaining, $now, $corpusTotal, $circleTotals),
        0, $remaining
    );
    if (!$plan) {
        $report['reason'] = 'nothing_due';
    }

    $stmt = $conn->prepare("INSERT IGNORE INTO community_posts
        (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text,
         content_hash, seed_key, risk_tier, quality_score, shuffle_bucket, status, created_at)
        VALUES (?, 'vc_guide', ?, ?, NULL, ?, ?, ?, ?, ?, ?, 0.9, ?, 'published', ?)");
    if (!$stmt) {
        $report['reason'] = 'insert_unavailable';
        return $report;
    }
    $publishedAt = gmdate('Y-m-d H:i:s', $now);
    foreach ($plan as $item) {
        $title = (string)$item['title'];
        $body = (string)$item['body'];
        $search = mb_strtolower(preg_replace('/\s+/u', ' ', $title . ' ' . $body));
        // community_posts has UNIQUE(content_hash) as well as UNIQUE(seed_key). The hash
        // must include the monthly seed key, or the same prompt in the next cycle would be
        // silently swallowed by uq_hash and the engine would stop writing after month one.
        $hash = sha1($item['seed_key'] . '|' . preg_replace('/\s+/u', ' ', $title . ' ' . $body));
        $bucket = random_int(0, 63);
        $search = mb_substr($search, 0, 1100);
        $circleSlug = (string)$item['circle'];
        $flair = (string)$item['flair'];
        $seedKey = (string)$item['seed_key'];
        $risk = (string)$item['risk'];
        $stmt->bind_param('issssssssis', $deskId, $circleSlug, $flair, $title, $body,
            $search, $hash, $seedKey, $risk, $bucket, $publishedAt);
        try {
            if ($stmt->execute() && $stmt->affected_rows === 1) {
                $report['published'][] = $item['seed_key'];
            } else {
                $report['skipped'][] = $item['seed_key'];
            }
        } catch (Throwable $rowError) {
            // One rejected row (a column limit, an enum change) must not strand the rest
            // of the page, and must not surface as "the heartbeat could not run".
            $report['skipped'][] = $item['seed_key'];
            $report['errors'][$item['seed_key']] = $rowError->getMessage();
            error_log('VAYUMA heartbeat row skipped: ' . $item['seed_key'] . ' — ' . $rowError->getMessage());
        }
    }
    $stmt->close();

    $report['ran'] = true;
    if ($report['reason'] === '') $report['reason'] = 'ok';
    try {
        $conn->query("UPDATE community_heartbeat_state SET day_key = '$dayKey',
            published_today = published_today + " . (int)count($report['published']) . " WHERE lease_key = '" . VAYUMA_HEARTBEAT_LEASE_KEY . "'");
    } catch (Throwable $counterError) {
        $report['state_error'] = $counterError->getMessage();
    }
    $conn->query("UPDATE community_heartbeat_state SET last_report = '"
        . $conn->real_escape_string(json_encode(['at' => $publishedAt, 'reason' => $report['reason'], 'published' => count($report['published'])]))
        . "' WHERE lease_key = '" . VAYUMA_HEARTBEAT_LEASE_KEY . "'");
    return $report;
}

/** Cheap entry point for ordinary traffic: never throws, never blocks a page. */
function vayuma_cm_heartbeat_tick($conn): void
{
    try {
        $report = vayuma_cm_heartbeat_run($conn);
        if (!empty($report['ran']) && !empty($report['published'])) {
            error_log('VAYUMA community heartbeat published ' . count($report['published']) . ' desk prompt(s).');
        }
    } catch (Throwable $e) {
        error_log('VAYUMA community heartbeat skipped: ' . $e->getMessage());
    }
}

/** Numbers the Admin Control Room shows instead of external-source plumbing. */
function vayuma_cm_heartbeat_health($conn): array
{
    $out = ['available' => false, 'published' => 0, 'visible' => 0, 'example_rows' => 0, 'expired' => 0,
        'pending' => 0, 'members' => 0, 'quiet_circles' => [],
        'starved_circles' => [], 'last_run' => null, 'published_today' => 0, 'corpus' => 0, 'unseen_risk' => null];
    try {
        if (!vayuma_cm_table_exists($conn, 'community_posts')) return $out;
        $out['available'] = true;
        $one = static function (string $sql) use ($conn) {
            $res = $conn->query($sql);
            $row = $res ? $res->fetch_assoc() : null;
            return $row === null ? null : (int)reset($row);
        };
        $out['published'] = (int)$one("SELECT COUNT(*) FROM community_posts WHERE status='published'");
        /*
         * Truthful numbers (2026-12-22, operator report: "the 41 visible posts is a total
         * lie"). community_posts also holds repository example field notes ('vf-*') and
         * generated county copies ('kn:*' editions other than the canonical one), plus
         * expired alerts. Those rows are published in SQL but deliberately unreadable by
         * the feed, so counting them as content made the Control Room claim a community
         * that no member can see. 'visible' is what a member's feed can actually render.
         */
        $out['visible'] = (int)$one("SELECT COUNT(*) FROM community_posts p WHERE p.status = 'published'
            AND (p.valid_until IS NULL OR p.valid_until >= CURDATE())
            AND (p.seed_key IS NULL OR p.seed_key NOT LIKE 'vf-%')
            AND (p.seed_key IS NULL OR p.seed_key NOT LIKE 'kn:%' OR RIGHT(p.seed_key, 4) = ':1:1')");
        $out['example_rows'] = (int)$one("SELECT COUNT(*) FROM community_posts WHERE status = 'published'
            AND (seed_key LIKE 'vf-%' OR (seed_key LIKE 'kn:%' AND RIGHT(seed_key, 4) <> ':1:1'))");
        $out['expired'] = (int)$one("SELECT COUNT(*) FROM community_posts
            WHERE status = 'published' AND valid_until IS NOT NULL AND valid_until < CURDATE()");
        $out['pending'] = (int)$one("SELECT COUNT(*) FROM community_posts WHERE status='pending_review'");
        $out['members'] = $one("SELECT COUNT(*) FROM community_profiles WHERE is_banned = 0");
        $latest = vayuma_cm_heartbeat_circle_latest($conn);
        $now = time();
        foreach ($latest as $slug => $row) {
            if ((int)$row['total'] === 0) $out['starved_circles'][] = $slug;
            elseif (($now - (int)$row['last']) > VAYUMA_HEARTBEAT_QUIET_HOURS * 3600) $out['quiet_circles'][] = $slug;
        }
        /*
         * Repeat risk: the feed recycles what a member has already read once the adaptive
         * cool-down lapses, so the corpus size relative to one page of results (15) is what
         * decides whether Community looks fresh or looks stuck. Numbers a human can act on.
         */
        $out['corpus'] = (int)$out['visible'];
        $out['unseen_risk'] = $out['corpus'] < 15 ? 'critical'
            : ($out['corpus'] < 60 ? 'high' : ($out['corpus'] < 150 ? 'moderate' : 'low'));
        if (vayuma_cm_table_exists($conn, 'community_heartbeat_state')) {
            $res = $conn->query("SELECT last_run_at, published_today FROM community_heartbeat_state WHERE lease_key='" . VAYUMA_HEARTBEAT_LEASE_KEY . "' LIMIT 1");
            $row = $res ? $res->fetch_assoc() : null;
            $out['last_run'] = $row['last_run_at'] ?? null;
            $out['published_today'] = (int)($row['published_today'] ?? 0);
        }
    } catch (Throwable $e) {
        $out['error'] = 'Community health is not readable on this host.';
    }
    return $out;
}
