<?php
/**
 * VAYUMA — Next steps (deterministic workflow guidance).
 *
 * Tells every member what to do next in the VAYUMA workflow, with a real link
 * for each step. No AI and no network: each step comes from an actual database
 * state for this member (pending produce requests, a spraying task on a rainy
 * day, a crop in its harvest window, overdue farm tasks, missing records…).
 * Weather comes from the forecast caches only (weather_cache and
 * kenya_region_weather_cache). Unknown state never produces a step: a query
 * that fails, a missing table or column, or an empty/zero date is skipped and
 * is never shown as a wrong status.
 *
 * Calm by design:
 *   - at most one primary step plus two follow-ups are shown (VAYUMA_NS_MAX),
 *     counted after snoozed and already-shown steps are removed;
 *   - non-urgent steps have a "Later" control that hides them for 24 hours;
 *   - steps already shown by the activation checklist can be skipped;
 *   - pull-only: the engine never writes notifications, push, email or SMS;
 *   - when nothing needs the member, nothing is rendered.
 *
 * Dates are Africa/Nairobi calendar dates.
 *
 * Usage:
 *   $ns = vayuma_ns_steps($conn, $userId, $role, ['skip' => [...], 'current_page' => 'calendar.php']);
 *   echo vayuma_ns_render($ns);                       // dashboard card
 *   echo vayuma_ns_render($ns, ['compact' => true]);  // one-line strip on sub-pages
 *   $steps = vayuma_get_next_steps($conn, $userId, $role, $options); // flat list
 */

const VAYUMA_NS_MAX = 3;

/** Setup steps that the activation checklist already shows while it is open. */
const VAYUMA_NS_CHECKLIST_KEYS = ['profile', 'access', 'crop', 'listing', 'save', 'request'];

/** Calendar for every "today" in this file. */
const VAYUMA_NS_TZ = 'Africa/Nairobi';

/** Weather limits for spraying, foliar feeding, top-dressing and harvesting. */
const VAYUMA_NS_RAIN_LIMIT = 60;   // rain probability, percent (at or above)
const VAYUMA_NS_WIND_LIMIT = 15;   // km/h (above)

/** "Later" hides a non-urgent step for this long. */
const VAYUMA_NS_SNOOZE_SECONDS = 86400;
const VAYUMA_NS_SNOOZE_COOKIE = 'vy_ns_later';
require_once __DIR__ . '/next_steps_rules.php';

/** Localised strings (English and Kiswahili). */
function vayuma_ns_dict(): array
{
    return [
        'en' => [
            'ns_title' => 'Your next step',
            'ns_then' => 'Then',
            'ns_label' => 'Next steps in VAYUMA',
            'requests_t_1' => 'Reply to 1 produce request',
            'requests_t_n' => 'Reply to %d produce requests',
            'requests_b' => 'Buyers are waiting. Accept or decline so they can plan.',
            'requests_c' => 'Open requests',
            'overdue_t_1' => '1 farm task is overdue',
            'overdue_t_n' => '%d farm tasks are overdue',
            'overdue_b' => 'Mark them done or reschedule them in your farm calendar.',
            'overdue_c' => 'Open calendar',
            'profile_t' => 'Complete your farm profile',
            'profile_b' => 'Your county and farm size shape every recommendation.',
            'profile_c' => 'Complete profile',
            'access_t' => 'Activate your free access',
            'access_b' => 'Unlock the farm calendar, weather alerts and the marketplace.',
            'access_b_buyer' => 'Unlock marketplace requests and saved produce.',
            'access_c' => 'Activate',
            'farm_t' => 'Register your farm',
            'farm_b' => 'It takes about three minutes and saves at every step.',
            'farm_c' => 'Start farm setup',
            'crop_t' => 'Add your first crop',
            'crop_b' => 'Crop stages drive your calendar, spraying and top-dressing advice.',
            'crop_c' => 'Add crop',
            'today_t_1' => '1 farm task is due today',
            'today_t_n' => '%d farm tasks are due today',
            'today_b' => 'Check the weather first, then tick them off as you go.',
            'today_c' => 'See today’s tasks',
            'planting_t' => 'Add planting dates',
            'planting_b_1' => '1 crop has no planting date, so its stage advice is only an estimate.',
            'planting_b_n' => '%d crops have no planting date, so their stage advice is only an estimate.',
            'planting_c' => 'Update crops',
            'calendar_t' => 'Generate your farm calendar',
            'calendar_b' => 'Get dated tasks for each crop, from land preparation to harvest.',
            'calendar_c' => 'Generate plan',
            'weather_t' => 'Set your weather location',
            'weather_b' => 'Tap “Use my current location” once. It saves automatically.',
            'weather_c' => 'Set location',
            'listing_t' => 'List your produce',
            'listing_b' => 'Buyers on VAYUMA can find it and request it directly.',
            'listing_c' => 'Create listing',
            'accepted_t_1' => '1 order was accepted',
            'accepted_t_n' => '%d orders were accepted',
            'accepted_b' => 'Confirm payment and delivery with the seller.',
            'accepted_c' => 'View orders',
            'save_t' => 'Save produce you like',
            'save_b' => 'Saved produce makes reordering a single tap.',
            'save_c' => 'Browse produce',
            'request_t' => 'Request produce from a farmer',
            'request_b' => 'Send your first request. The farmer confirms quantity and price.',
            'request_c' => 'Open marketplace',
            'offer_requests_t_1' => 'Reply to 1 request on your offers',
            'offer_requests_t_n' => 'Reply to %d requests on your offers',
            'offer_requests_b' => 'Members asked about your services. Reply to keep them.',
            'offer_requests_c' => 'Open requests',
            'offer_t' => 'Publish your first offer',
            'offer_b' => 'Farmers and buyers find services through the VAYUMA exchange.',
            'offer_c' => 'Publish offer',
            'ns_later' => 'Later',
            'ns_later_label' => 'Hide this step for 24 hours: %s',
            'ns_strip_label' => 'Next step',
            'weather_task_t_1' => '1 task today clashes with the weather',
            'weather_task_t_n' => '%d tasks today clash with the weather',
            'weather_task_b_rain' => 'Rain chance is %d%% today. Spraying, top-dressing or harvesting in the rain is wasted, so move it to a dry day.',
            'weather_task_b_wind' => 'Wind reaches %d km/h today. Above 15 km/h spray drifts off the crop, so move it to a calm day.',
            'weather_task_c' => 'Reschedule',
            'harvest_t_1' => '%s is ready to harvest',
            'harvest_t_n' => '%d crops are ready to harvest',
            'harvest_b' => 'List it now so buyers can request it while it is fresh.',
            'harvest_c' => 'List harvest',
            'inputs_t_1' => '1 crop is due for planting soon',
            'inputs_t_n' => '%d crops are due for planting soon',
            'inputs_b' => 'Planting is 7 to 14 days away. Buy seed and fertiliser now from verified input suppliers.',
            'inputs_c' => 'Find inputs',
            'role_profile_t' => 'Complete your profile',
            'role_profile_b' => 'Members find and trust you through your profile. Add your service area and contacts.',
            'role_profile_c' => 'Complete profile',
            'jobs_t_1' => '1 delivery job is waiting',
            'jobs_t_n' => '%d delivery jobs are waiting',
            'jobs_b' => 'Farmers and buyers need transport. Accept a job before it goes to someone else.',
            'jobs_c' => 'View jobs',
            'deliveries_t_1' => '1 delivery is in progress',
            'deliveries_t_n' => '%d deliveries are in progress',
            'deliveries_b' => 'Update the status so the farmer and the buyer know where it is.',
            'deliveries_c' => 'Update deliveries',
            'support_t_1' => 'Reply to 1 farmer support request',
            'support_t_n' => 'Reply to %d farmer support requests',
            'support_b' => 'Farmers asked for advice or a visit. Accept or decline so they can plan.',
            'support_c' => 'Open requests',
            'visits_t_1' => '1 field visit is due',
            'visits_t_n' => '%d field visits are due',
            'visits_b' => 'Record the outcome or reschedule so your visit log stays accurate.',
            'visits_c' => 'Open visits',
        ],
        'sw' => [
            'ns_title' => 'Hatua yako inayofuata',
            'ns_then' => 'Kisha',
            'ns_label' => 'Hatua zinazofuata kwenye VAYUMA',
            'requests_t_1' => 'Jibu ombi 1 la mazao',
            'requests_t_n' => 'Jibu maombi %d ya mazao',
            'requests_b' => 'Wanunuzi wanasubiri. Kubali au kataa ili waweze kupanga.',
            'requests_c' => 'Fungua maombi',
            'overdue_t_1' => 'Kazi 1 ya shamba imechelewa',
            'overdue_t_n' => 'Kazi %d za shamba zimechelewa',
            'overdue_b' => 'Ziweke kuwa zimekamilika au uzipange upya kwenye kalenda ya shamba.',
            'overdue_c' => 'Fungua kalenda',
            'profile_t' => 'Kamilisha wasifu wa shamba lako',
            'profile_b' => 'Kaunti na ukubwa wa shamba lako huongoza kila ushauri.',
            'profile_c' => 'Kamilisha wasifu',
            'access_t' => 'Washa ufikiaji wako wa bure',
            'access_b' => 'Fungua kalenda ya shamba, tahadhari za hali ya hewa na soko.',
            'access_b_buyer' => 'Fungua maombi ya soko na mazao uliyohifadhi.',
            'access_c' => 'Washa',
            'farm_t' => 'Sajili shamba lako',
            'farm_b' => 'Inachukua takriban dakika tatu na huhifadhiwa kila hatua.',
            'farm_c' => 'Anza usajili wa shamba',
            'crop_t' => 'Ongeza zao lako la kwanza',
            'crop_b' => 'Hatua za zao huongoza kalenda yako na ushauri wa kunyunyizia na kuweka mbolea.',
            'crop_c' => 'Ongeza zao',
            'today_t_1' => 'Kazi 1 ya shamba ni ya leo',
            'today_t_n' => 'Kazi %d za shamba ni za leo',
            'today_b' => 'Angalia hali ya hewa kwanza, kisha uziweke alama unapozikamilisha.',
            'today_c' => 'Ona kazi za leo',
            'planting_t' => 'Ongeza tarehe za kupanda',
            'planting_b_1' => 'Zao 1 halina tarehe ya kupanda, hivyo ushauri wa hatua zake ni makadirio tu.',
            'planting_b_n' => 'Mazao %d hayana tarehe ya kupanda, hivyo ushauri wa hatua zake ni makadirio tu.',
            'planting_c' => 'Sasisha mazao',
            'calendar_t' => 'Tengeneza kalenda ya shamba lako',
            'calendar_b' => 'Pata kazi zenye tarehe kwa kila zao, kuanzia kuandaa shamba hadi kuvuna.',
            'calendar_c' => 'Tengeneza mpango',
            'weather_t' => 'Weka eneo lako la hali ya hewa',
            'weather_b' => 'Gusa “Tumia eneo langu la sasa” mara moja. Linahifadhiwa moja kwa moja.',
            'weather_c' => 'Weka eneo',
            'listing_t' => 'Weka mazao yako sokoni',
            'listing_b' => 'Wanunuzi kwenye VAYUMA wanaweza kuyaona na kuyaomba moja kwa moja.',
            'listing_c' => 'Unda tangazo',
            'accepted_t_1' => 'Oda 1 imekubaliwa',
            'accepted_t_n' => 'Oda %d zimekubaliwa',
            'accepted_b' => 'Thibitisha malipo na usafirishaji na muuzaji.',
            'accepted_c' => 'Ona oda',
            'save_t' => 'Hifadhi mazao unayoyapenda',
            'save_b' => 'Mazao uliyohifadhi hurahisisha kuagiza tena kwa mguso mmoja.',
            'save_c' => 'Vinjari mazao',
            'request_t' => 'Omba mazao kutoka kwa mkulima',
            'request_b' => 'Tuma ombi lako la kwanza. Mkulima atathibitisha kiasi na bei.',
            'request_c' => 'Fungua soko',
            'offer_requests_t_1' => 'Jibu ombi 1 kwenye huduma zako',
            'offer_requests_t_n' => 'Jibu maombi %d kwenye huduma zako',
            'offer_requests_b' => 'Wanachama wameuliza kuhusu huduma zako. Jibu ili uwahifadhi.',
            'offer_requests_c' => 'Fungua maombi',
            'offer_t' => 'Chapisha huduma yako ya kwanza',
            'offer_b' => 'Wakulima na wanunuzi hupata huduma kupitia soko la VAYUMA.',
            'offer_c' => 'Chapisha huduma',
            'ns_later' => 'Baadaye',
            'ns_later_label' => 'Ficha hatua hii kwa saa 24: %s',
            'ns_strip_label' => 'Hatua inayofuata',
            'weather_task_t_1' => 'Kazi 1 ya leo inagongana na hali ya hewa',
            'weather_task_t_n' => 'Kazi %d za leo zinagongana na hali ya hewa',
            'weather_task_b_rain' => 'Uwezekano wa mvua ni %d%% leo. Kunyunyizia, kuweka mbolea ya juu au kuvuna mvua ikinyesha ni hasara, hivyo hamishia siku kavu.',
            'weather_task_b_wind' => 'Upepo unafika km %d kwa saa leo. Ukizidi km 15 kwa saa dawa hupeperushwa nje ya zao, hivyo hamishia siku tulivu.',
            'weather_task_c' => 'Panga upya',
            'harvest_t_1' => '%s iko tayari kuvunwa',
            'harvest_t_n' => 'Mazao %d yako tayari kuvunwa',
            'harvest_b' => 'Yaweke sokoni sasa ili wanunuzi wayaombe yakiwa mabichi.',
            'harvest_c' => 'Weka mavuno sokoni',
            'inputs_t_1' => 'Zao 1 linakaribia kupandwa',
            'inputs_t_n' => 'Mazao %d yanakaribia kupandwa',
            'inputs_b' => 'Kupanda ni baada ya siku 7 hadi 14. Nunua mbegu na mbolea sasa kutoka kwa wasambazaji waliothibitishwa.',
            'inputs_c' => 'Tafuta pembejeo',
            'role_profile_t' => 'Kamilisha wasifu wako',
            'role_profile_b' => 'Wanachama hukupata na kukuamini kupitia wasifu wako. Ongeza eneo lako la huduma na mawasiliano.',
            'role_profile_c' => 'Kamilisha wasifu',
            'jobs_t_1' => 'Kazi 1 ya usafirishaji inasubiri',
            'jobs_t_n' => 'Kazi %d za usafirishaji zinasubiri',
            'jobs_b' => 'Wakulima na wanunuzi wanahitaji usafiri. Kubali kazi kabla haijachukuliwa na mwingine.',
            'jobs_c' => 'Ona kazi',
            'deliveries_t_1' => 'Usafirishaji 1 unaendelea',
            'deliveries_t_n' => 'Usafirishaji %d unaendelea',
            'deliveries_b' => 'Sasisha hali ili mkulima na mnunuzi wajue mzigo ulipofika.',
            'deliveries_c' => 'Sasisha usafirishaji',
            'support_t_1' => 'Jibu ombi 1 la msaada wa mkulima',
            'support_t_n' => 'Jibu maombi %d ya msaada wa wakulima',
            'support_b' => 'Wakulima wameomba ushauri au ziara. Kubali au kataa ili waweze kupanga.',
            'support_c' => 'Fungua maombi',
            'visits_t_1' => 'Ziara 1 ya shambani inadaiwa',
            'visits_t_n' => 'Ziara %d za shambani zinadaiwa',
            'visits_b' => 'Rekodi matokeo au panga upya ili kumbukumbu ya ziara zako ibaki sahihi.',
            'visits_c' => 'Fungua ziara',
        ],
    ];
}

function vayuma_ns_lang(?string $lang = null): string
{
    if ($lang === 'sw' || $lang === 'en') return $lang;
    return function_exists('vayuma_lang_is_sw') && vayuma_lang_is_sw() ? 'sw' : 'en';
}

function vayuma_ns_tr(string $key, string $lang, ...$args): string
{
    $dict = vayuma_ns_dict();
    $text = $dict[$lang][$key] ?? $dict['en'][$key] ?? $key;
    return $args ? sprintf($text, ...$args) : $text;
}

/* ------------------------------------------------------------------ dates */

/** Today's date in Nairobi (Y-m-d). $now is for tests. */
function vayuma_ns_today(?string $now = null): string
{
    $tz = new DateTimeZone(VAYUMA_NS_TZ);
    try {
        return (new DateTimeImmutable($now ?? 'now'))->setTimezone($tz)->format('Y-m-d');
    } catch (Throwable $e) {
        return (new DateTimeImmutable('now'))->setTimezone($tz)->format('Y-m-d');
    }
}

/** A real calendar date (Y-m-d) or null for NULL, '', 0000-00-00 and junk. */
function vayuma_ns_date($value): ?string
{
    if (!is_string($value) || strlen($value) < 10) return null;
    $value = substr($value, 0, 10);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) return null;
    if ((int)$m[1] < 1900 || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return null;
    return $value;
}

/** Whole days from $from to $to (both Y-m-d); negative when $to is earlier. */
function vayuma_ns_days(string $from, string $to): int
{
    $tz = new DateTimeZone(VAYUMA_NS_TZ);
    $a = new DateTimeImmutable($from, $tz);
    $b = new DateTimeImmutable($to, $tz);
    return (int)$a->diff($b)->format('%r%a');
}

function vayuma_ns_add_days(string $date, int $days): string
{
    return (new DateTimeImmutable($date, new DateTimeZone(VAYUMA_NS_TZ)))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
}

/* ------------------------------------------------------------------ queries */

/** Count helper ($conn: mysqli): one prepared COUNT(*) query, or null when it cannot run. */
function vayuma_ns_count($conn, string $sql, string $types, ...$params): ?int
{
    try {
        $stmt = $conn->prepare($sql);
        if (!$stmt) return null;
        if ($types !== '') $stmt->bind_param($types, ...$params);
        if (!$stmt->execute()) { $stmt->close(); return null; }
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return isset($row['n']) ? (int)$row['n'] : null;
    } catch (Throwable $e) {
        error_log('VAYUMA next steps: signal skipped (' . get_class($e) . ')');
        return null;
    }
}

/** Rows helper: at most $max rows, or null when the query cannot run. */
function vayuma_ns_rows($conn, string $sql, string $types, array $params, int $max = 60): ?array
{
    try {
        $stmt = $conn->prepare($sql);
        if (!$stmt) return null;
        if ($types !== '') $stmt->bind_param($types, ...$params);
        if (!$stmt->execute()) { $stmt->close(); return null; }
        $result = $stmt->get_result();
        $rows = [];
        while (count($rows) < $max && ($row = $result->fetch_assoc())) {
            if (is_array($row)) $rows[] = $row;
        }
        $stmt->close();
        return $rows;
    } catch (Throwable $e) {
        error_log('VAYUMA next steps: signal skipped (' . get_class($e) . ')');
        return null;
    }
}

/** Whether the member's plan is accessible (null when unknown). */
function vayuma_ns_access($conn, int $userId): ?bool
{
    try {
        require_once __DIR__ . '/subscription_lib.php';
        $subscription = subscription_for_user($conn, $userId);
        return $subscription !== null && subscription_is_accessible($subscription);
    } catch (Throwable $e) {
        return null;
    }
}

/* ------------------------------------------------------------------ weather (cache only) */

/** Spraying, foliar feeding, top-dressing or harvesting (English or Kiswahili). */
function vayuma_ns_weather_sensitive(string $category, string $title): bool
{
    $category = strtolower(trim($category));
    if (in_array($category, ['spraying', 'pest_disease', 'foliar_feeding', 'top_dressing', 'harvest'], true)) return true;
    return (bool)preg_match('/spray|foliar|top[\s-]?dress|harvest|nyunyiz|mbolea ya juu|kuvuna|mavuno/i', $title);
}

/**
 * Today's rain probability and maximum wind from a cached forecast payload.
 * Reads both cache shapes: the normalised free-weather payload
 * (days[].date/rain_prob/wind_max) and raw Open-Meteo JSON (daily.time[] …).
 * @return array{rain_prob:?float,wind:?float}|null
 */
function vayuma_ns_weather_day(array $payload, string $date): ?array
{
    $num = static fn($v): ?float => is_numeric($v) ? (float)$v : null;
    if (isset($payload['days']) && is_array($payload['days'])) {
        foreach ($payload['days'] as $day) {
            if (!is_array($day) || ($day['date'] ?? null) !== $date) continue;
            return ['rain_prob' => $num($day['rain_prob'] ?? $day['rain_probability'] ?? null), 'wind' => $num($day['wind_max'] ?? null)];
        }
    }
    $daily = $payload['daily'] ?? null;
    if (is_array($daily) && isset($daily['time']) && is_array($daily['time'])) {
        $i = array_search($date, $daily['time'], true);
        if ($i !== false) {
            return ['rain_prob' => $num($daily['precipitation_probability_max'][$i] ?? null), 'wind' => $num($daily['wind_speed_10m_max'][$i] ?? null)];
        }
    }
    return null;
}

/** 'rain', 'wind' or null (fine, or unknown). Rain wins when both apply. */
function vayuma_ns_weather_reason(?array $day): ?string
{
    if (!$day) return null;
    if ($day['rain_prob'] !== null && $day['rain_prob'] >= VAYUMA_NS_RAIN_LIMIT) return 'rain';
    if ($day['wind'] !== null && $day['wind'] > VAYUMA_NS_WIND_LIMIT) return 'wind';
    return null;
}

/** Today's cached forecast near a point (never calls the network). */
function vayuma_ns_weather_lookup($conn, float $lat, float $lon, string $today): ?array
{
    $fresh = static fn($at): bool => is_string($at) && ($t = strtotime($at)) !== false && time() - $t <= 36 * 3600;
    // 1) Farm forecast cache (lib/weather_service.php key: provider + ~1 km grid).
    $rows = vayuma_ns_rows($conn, 'SELECT payload, fetched_at FROM weather_cache WHERE cache_key = ? LIMIT 1', 's', ['open-meteo:' . md5(round($lat, 2) . ',' . round($lon, 2))], 1);
    foreach ((array)$rows as $row) {
        $payload = json_decode((string)($row['payload'] ?? ''), true);
        if ($fresh($row['fetched_at'] ?? null) && is_array($payload) && ($day = vayuma_ns_weather_day($payload, $today))) return $day;
    }
    // 2) Today-hub cache (lib/free_weather_service.php), nearest point within ~6 km.
    $d = 0.06;
    $rows = vayuma_ns_rows($conn, 'SELECT payload_json, fetched_at FROM kenya_region_weather_cache WHERE latitude BETWEEN ? AND ? AND longitude BETWEEN ? AND ? ORDER BY fetched_at DESC LIMIT 1', 'dddd', [$lat - $d, $lat + $d, $lon - $d, $lon + $d], 1);
    foreach ((array)$rows as $row) {
        $payload = json_decode((string)($row['payload_json'] ?? ''), true);
        if ($fresh($row['fetched_at'] ?? null) && is_array($payload) && ($day = vayuma_ns_weather_day($payload, $today))) return $day;
    }
    return null;
}

/**
 * Weather-sensitive tasks due today on farms where today's cached forecast
 * says rain ≥ 60% or wind > 15 km/h.
 * @return array{count:int,reason?:string,rain_prob?:?float,wind?:?float,farm_id?:int}|null
 *         null when unknown (no forecast cached, or a query failed).
 */
function vayuma_ns_weather_conflict($conn, int $userId, array $tasks, string $today, ?int $farmId = null): ?array
{
    $byFarm = [];
    foreach ($tasks as $t) {
        if (vayuma_ns_date($t['scheduled_date'] ?? null) !== $today) continue;
        if (!vayuma_ns_weather_sensitive((string)($t['activity_category'] ?? ''), (string)($t['title'] ?? ''))) continue;
        $fid = (int)($t['farm_id'] ?? 0);
        if ($farmId !== null && $fid !== $farmId) continue;
        $byFarm[$fid] = ($byFarm[$fid] ?? 0) + 1;
    }
    if (!$byFarm) return ['count' => 0];
    $coords = [];
    foreach ((array)vayuma_ns_rows($conn, 'SELECT fl.farm_id, fl.latitude, fl.longitude FROM farm_locations fl INNER JOIN farms f ON f.id = fl.farm_id WHERE f.user_id = ? AND fl.latitude IS NOT NULL AND fl.longitude IS NOT NULL', 'i', [$userId], 20) as $r) {
        if (is_numeric($r['latitude'] ?? null) && is_numeric($r['longitude'] ?? null)) $coords[(int)($r['farm_id'] ?? 0)] = [(float)$r['latitude'], (float)$r['longitude']];
    }
    $place = null;
    foreach ((array)vayuma_ns_rows($conn, 'SELECT latitude, longitude FROM user_weather_locations WHERE user_id = ? ORDER BY is_primary DESC, sort_order ASC, id ASC LIMIT 1', 'i', [$userId], 1) as $r) {
        if (is_numeric($r['latitude'] ?? null) && is_numeric($r['longitude'] ?? null)) $place = [(float)$r['latitude'], (float)$r['longitude']];
    }
    $known = false;
    $hit = ['count' => 0];
    foreach (array_slice($byFarm, 0, 3, true) as $fid => $count) {
        $point = $coords[$fid] ?? $place;
        if (!$point) continue;
        $day = vayuma_ns_weather_lookup($conn, $point[0], $point[1], $today);
        if (!$day) continue;
        $known = true;
        $reason = vayuma_ns_weather_reason($day);
        if ($reason === null) continue;
        if ($hit['count'] === 0) $hit = ['count' => 0, 'reason' => $reason, 'rain_prob' => $day['rain_prob'], 'wind' => $day['wind'], 'farm_id' => (int)$fid];
        $hit['count'] += $count;
    }
    return $known ? $hit : null;
}

/* ------------------------------------------------------------------ crops */

/** Days from planting to harvest for a seasonal crop; null for perennials, livestock and enterprises. */
function vayuma_ns_crop_cycle(string $name, ?string $category = null, ?string $productionType = null): ?int
{
    $n = strtolower(trim($name));
    $category = strtolower(trim((string)$category));
    if ($n === '' || ($category !== '' && !in_array($category, ['crop', 'crops'], true))) return null;
    if (strtolower(trim((string)$productionType)) === 'perennial') return null;
    foreach (['tea', 'coffee', 'banana', 'avocado', 'mango', 'macadamia', 'sugarcane', 'pineapple', 'passion', 'citrus', 'orange', 'cashew', 'coconut', 'pawpaw', 'papaya', 'apple', 'tree tomato', 'pyrethrum', 'sisal'] as $p) {
        if (str_contains($n, $p)) return null;
    }
    $annuals = [
        'sweet potato' => 130, 'irish potato' => 105, 'potato' => 105, 'maize' => 120, 'corn' => 120,
        'green gram' => 75, 'cowpea' => 75, 'groundnut' => 110, 'soy' => 110, 'french bean' => 60, 'bean' => 85, 'pea' => 80,
        'tomato' => 110, 'kale' => 75, 'sukuma' => 75, 'cabbage' => 90, 'spinach' => 50, 'onion' => 120,
        'carrot' => 85, 'capsicum' => 100, 'pepper' => 100, 'chilli' => 100, 'watermelon' => 85, 'sorghum' => 110,
        'millet' => 95, 'rice' => 130, 'wheat' => 120, 'barley' => 115, 'cassava' => 300, 'sunflower' => 110,
        'garlic' => 150, 'cucumber' => 60, 'pumpkin' => 110, 'butternut' => 100,
    ];
    foreach ($annuals as $key => $days) if (str_contains($n, $key)) return $days;
    return 110;
}

/**
 * Seasonal crops in their harvest window (from 88% of the cycle up to 30 days
 * past it) that have no available listing yet. PURE.
 * @param array $crops  rows: id, farm_id, crop_name, crop_category?, production_type?, planting_date?
 * @param string[] $listed available listing names
 * @return array<int,array{id:int,farm_id:int,name:string,day:int}>
 */
function vayuma_ns_harvest_ready(array $crops, array $listed, string $today, ?int $farmId = null): array
{
    $listed = array_values(array_filter(array_map(static fn($v) => strtolower(trim((string)$v)), $listed)));
    $ready = [];
    foreach ($crops as $c) {
        $name = trim((string)($c['crop_name'] ?? ''));
        if ($farmId !== null && (int)($c['farm_id'] ?? 0) !== $farmId) continue;
        $cycle = vayuma_ns_crop_cycle($name, $c['crop_category'] ?? null, $c['production_type'] ?? null);
        $planted = vayuma_ns_date($c['planting_date'] ?? null);
        if ($cycle === null || $planted === null) continue;
        $day = vayuma_ns_days($planted, $today) + 1;
        if ($day < (int)round($cycle * 0.88) || $day > $cycle + 30) continue;
        $lower = strtolower($name);
        foreach ($listed as $l) if (str_contains($l, $lower) || str_contains($lower, $l)) continue 2;
        $ready[] = ['id' => (int)($c['id'] ?? 0), 'farm_id' => (int)($c['farm_id'] ?? 0), 'name' => $name, 'day' => $day];
    }
    usort($ready, static fn($a, $b) => $b['day'] <=> $a['day']);
    return $ready;
}

/** Crops (or planting tasks) planned 7 to 14 days from today. PURE. */
function vayuma_ns_planting_soon(array $crops, array $tasks, string $today, ?int $farmId = null): int
{
    $from = vayuma_ns_add_days($today, 7);
    $to = vayuma_ns_add_days($today, 14);
    $in = static fn(?string $d): bool => $d !== null && $d >= $from && $d <= $to;
    $seen = [];
    foreach ($crops as $c) {
        if ($farmId !== null && (int)($c['farm_id'] ?? 0) !== $farmId) continue;
        if ($in(vayuma_ns_date($c['planting_date'] ?? null))) $seen['c' . (int)($c['id'] ?? 0)] = true;
    }
    foreach ($tasks as $t) {
        if ($farmId !== null && (int)($t['farm_id'] ?? 0) !== $farmId) continue;
        $category = strtolower(trim((string)($t['activity_category'] ?? '')));
        $isPlanting = $category === 'planting'
            || (in_array($category, ['', 'general', 'establishment'], true) && preg_match('/^\s*(plant|sow|transplant)\b|\bkupanda\b/i', (string)($t['title'] ?? '')));
        if (!$isPlanting || !$in(vayuma_ns_date($t['scheduled_date'] ?? null))) continue;
        $cropId = (int)($t['crop_id'] ?? 0);
        $seen[$cropId > 0 ? 'c' . $cropId : 't' . (int)($t['id'] ?? 0)] = true;
    }
    return count($seen);
}

/* ------------------------------------------------------------------ signals */

/** Canonical role id (accepts a few legacy spellings). */
function vayuma_ns_role(string $role): string
{
    $role = strtolower(trim($role));
    $alias = ['finance' => 'financial_institution', 'transport' => 'transport_provider', 'extension' => 'extension_officer'];
    return $alias[$role] ?? $role;
}

/** Member roles with guidance (includes/role_routes.php). Staff/admin get none. */
function vayuma_ns_known_role(string $role): bool
{
    return in_array(vayuma_ns_role($role), ['farmer', 'buyer', 'consumer', 'transport_provider', 'researcher', 'extension_officer',
        'cooperative', 'financial_institution', 'input_supplier', 'manufacturer', 'warehouse_provider', 'retailer', 'agribusiness',
        'veterinary_officer', 'insurance_provider', 'government_officer', 'ngo_partner', 'agricultural_service_provider', 'strategic_partner'], true);
}

/** Profile table and page for the roles that have their own profile form. */
function vayuma_ns_role_profiles(): array
{
    return [
        'transport_provider' => ['transport_profiles', 'transport_profile.php'],
        'researcher' => ['researcher_profiles', 'researcher_profile.php'],
        'extension_officer' => ['extension_profiles', 'extension_profile.php'],
        'cooperative' => ['cooperative_profiles', 'cooperative_profile.php'],
        'financial_institution' => ['financial_profiles', 'finance_profile.php'],
    ];
}

/**
 * Real workflow state for one member. Every value is an int/bool/array or
 * null (unknown). $ctx: today (Y-m-d, tests), farm_id (active farm).
 */
function vayuma_ns_signals($conn, int $userId, string $role, array $ctx = []): array
{
    $role = vayuma_ns_role($role);
    if (!vayuma_ns_known_role($role)) return [];
    $today = vayuma_ns_date($ctx['today'] ?? null) ?? vayuma_ns_today();
    $farmId = isset($ctx['farm_id']) && (int)$ctx['farm_id'] > 0 ? (int)$ctx['farm_id'] : null;
    $active = '"scheduled","due_soon","due_today","rescheduled"';
    if ($role === 'farmer') {
        $farms = vayuma_ns_count($conn, 'SELECT COUNT(*) AS n FROM farms WHERE user_id = ?', 'i', $userId);
        $linkFarmId = $farmId ?? 0;
        if ($linkFarmId < 1) {
            try {
                $farmStmt = $conn->prepare('SELECT id FROM farms WHERE user_id=? AND status="active" ORDER BY id ASC LIMIT 1');
                if ($farmStmt) {
                    $farmStmt->bind_param('i', $userId); $farmStmt->execute();
                    $linkFarmId = (int)($farmStmt->get_result()->fetch_assoc()['id'] ?? 0);
                    $farmStmt->close();
                }
            } catch (Throwable $e) { $linkFarmId = 0; }
        }
        $signals = [
            'requests' => vayuma_ns_count($conn, 'SELECT COUNT(*) AS n FROM orders WHERE seller_id = ? AND status = "pending"', 'i', $userId),
            'overdue' => vayuma_ns_count($conn, 'SELECT COUNT(*) AS n FROM farm_calendar_activities WHERE user_id = ? AND (status = "overdue" OR (status IN (' . $active . ') AND scheduled_date < ?))', 'is', $userId, $today),
            'today' => vayuma_ns_count($conn, 'SELECT COUNT(*) AS n FROM farm_calendar_activities WHERE user_id = ? AND status IN (' . $active . ') AND scheduled_date = ?', 'is', $userId, $today),
            'tasks' => vayuma_ns_count($conn, 'SELECT COUNT(*) AS n FROM farm_calendar_activities WHERE user_id = ?', 'i', $userId),
            'profile' => vayuma_ns_count($conn, 'SELECT COUNT(*) AS n FROM farmer_profiles WHERE user_id = ?', 'i', $userId),
            'access' => vayuma_ns_access($conn, $userId),
            'farms' => $farms,
            'farm_id' => $linkFarmId,
            'crops' => vayuma_ns_count($conn, 'SELECT COUNT(*) AS n FROM farm_crops fc INNER JOIN farms f ON f.id = fc.farm_id WHERE f.user_id = ?', 'i', $userId),
            // Livestock and other enterprises never need a planting date (same
            // rule as the dashboard's Farm Setup Progress card); older schemas
            // without crop_category fall back to counting every enterprise.
            'undated' => vayuma_ns_count($conn, 'SELECT COUNT(*) AS n FROM farm_crops fc INNER JOIN farms f ON f.id = fc.farm_id WHERE f.user_id = ? AND (fc.planting_date IS NULL OR fc.planting_date < "1900-01-01") AND (fc.establishment_date IS NULL OR fc.establishment_date < "1900-01-01") AND (fc.crop_category IS NULL OR LOWER(fc.crop_category) NOT REGEXP "livestock|poultry|dairy|cattle|goat|sheep|pig|fish|aqua|bee|api|rabbit")', 'i', $userId)
                ?? vayuma_ns_count($conn, 'SELECT COUNT(*) AS n FROM farm_crops fc INNER JOIN farms f ON f.id = fc.farm_id WHERE f.user_id = ? AND (fc.planting_date IS NULL OR fc.planting_date < "1900-01-01") AND (fc.establishment_date IS NULL OR fc.establishment_date < "1900-01-01")', 'i', $userId),
            'places' => vayuma_ns_count($conn, 'SELECT (SELECT COUNT(*) FROM user_weather_locations WHERE user_id = ?) + (SELECT COUNT(*) FROM farm_locations fl INNER JOIN farms f ON f.id = fl.farm_id WHERE f.user_id = ? AND (fl.county_id IS NOT NULL OR NULLIF(TRIM(fl.county_name), "") IS NOT NULL)) AS n', 'ii', $userId, $userId),
            'listings' => vayuma_ns_count($conn, 'SELECT COUNT(*) AS n FROM produce_listings WHERE farmer_id = ?', 'i', $userId),
            'weather_conflict' => null, 'harvest_ready' => null, 'planting_soon' => null,
        ];
        if (!$farms) return $signals;
        // Context: tasks from today to two weeks ahead, crops with their dates.
        $tasks = vayuma_ns_rows($conn, 'SELECT id, farm_id, crop_id, activity_category, title, scheduled_date FROM farm_calendar_activities WHERE user_id = ? AND status IN (' . $active . ') AND scheduled_date BETWEEN ? AND ? ORDER BY scheduled_date ASC LIMIT 80', 'iss', [$userId, $today, vayuma_ns_add_days($today, 14)], 80);
        $crops = vayuma_ns_rows($conn, 'SELECT fc.id, fc.farm_id, fc.crop_name, fc.crop_category, fc.production_type, fc.planting_date FROM farm_crops fc INNER JOIN farms f ON f.id = fc.farm_id WHERE f.user_id = ? ORDER BY fc.id ASC LIMIT 60', 'i', [$userId], 60)
            ?? vayuma_ns_rows($conn, 'SELECT fc.id, fc.farm_id, fc.crop_name, fc.planting_date FROM farm_crops fc INNER JOIN farms f ON f.id = fc.farm_id WHERE f.user_id = ? ORDER BY fc.id ASC LIMIT 60', 'i', [$userId], 60);
        if ($tasks !== null) $signals['weather_conflict'] = vayuma_ns_weather_conflict($conn, $userId, $tasks, $today, $farmId);
        if ($crops !== null) {
            $listed = vayuma_ns_rows($conn, 'SELECT produce_name FROM produce_listings WHERE farmer_id = ? AND status = "available" LIMIT 100', 'i', [$userId], 100);
            if ($listed !== null) $signals['harvest_ready'] = vayuma_ns_harvest_ready($crops, array_column($listed, 'produce_name'), $today, $farmId);
            if ($tasks !== null) $signals['planting_soon'] = vayuma_ns_planting_soon($crops, $tasks, $today, $farmId);
        }
        return $signals;
    }
    if ($role === 'buyer' || $role === 'consumer') {
        return [
            'access' => vayuma_ns_access($conn, $userId),
            'accepted' => vayuma_ns_count($conn, 'SELECT COUNT(*) AS n FROM orders WHERE buyer_id = ? AND status = "accepted"', 'i', $userId),
            'saved' => vayuma_ns_count($conn, 'SELECT COUNT(*) AS n FROM saved_items WHERE user_id = ?', 'i', $userId),
            'orders' => vayuma_ns_count($conn, 'SELECT COUNT(*) AS n FROM orders WHERE buyer_id = ?', 'i', $userId),
        ];
    }
    $profiles = vayuma_ns_role_profiles();
    $profile = isset($profiles[$role])
        ? vayuma_ns_count($conn, 'SELECT COUNT(*) AS n FROM ' . $profiles[$role][0] . ' WHERE user_id = ?', 'i', $userId)
        : null;
    if ($role === 'transport_provider') {
        return [
            'profile' => $profile,
            'jobs' => vayuma_ns_count($conn, 'SELECT COUNT(*) AS n FROM delivery_requests WHERE status = "requested" AND (transport_provider_id IS NULL OR transport_provider_id = ?)', 'i', $userId),
            'deliveries' => vayuma_ns_count($conn, 'SELECT COUNT(*) AS n FROM delivery_requests WHERE transport_provider_id = ? AND status IN ("accepted","in_transit")', 'i', $userId),
        ];
    }
    if ($role === 'extension_officer') {
        return [
            'profile' => $profile,
            'support' => vayuma_ns_count($conn, 'SELECT COUNT(*) AS n FROM extension_support_requests WHERE provider_id = ? AND status = "pending"', 'i', $userId),
            'visits' => vayuma_ns_count($conn, 'SELECT COUNT(*) AS n FROM extension_field_visits WHERE extension_officer_id = ? AND status = "planned" AND visit_date < ?', 'is', $userId, vayuma_ns_add_days($today, 1)),
        ];
    }
    $offerRequests = vayuma_ns_count($conn, 'SELECT COUNT(*) AS n FROM stakeholder_offer_requests r INNER JOIN stakeholder_offers o ON o.id = r.offer_id WHERE o.provider_id = ? AND r.status = "pending"', 'i', $userId);
    if ($role === 'researcher') {
        return ['profile' => $profile, 'offer_requests' => $offerRequests];
    }
    return [
        'profile' => $profile,
        'offer_requests' => $offerRequests,
        'offers' => vayuma_ns_count($conn, 'SELECT COUNT(*) AS n FROM stakeholder_offers WHERE provider_id = ?', 'i', $userId),
    ];
}

/* ------------------------------------------------------------------ rules */

/**
 * Turn signals into ordered steps (PURE: no database, no session).
 * Each step: key, rank (lower comes first), tone (urgent|action|setup),
 * urgent (bool, never snoozed), title, detail (= body), cta, url (relative,
 * internal). Unknown (null) signals never produce a step. $today only shapes
 * links (Y-m-d).
 */
function vayuma_ns_build(string $role, array $s, string $lang = 'en', array $skip = [], ?string $today = null): array
{
    $role = vayuma_ns_role($role);
    if (!vayuma_ns_known_role($role)) return [];
    $lang = $lang === 'sw' ? 'sw' : 'en';
    $today = vayuma_ns_date($today) ?? vayuma_ns_today();
    $n = static fn(string $k): ?int => isset($s[$k]) && is_numeric($s[$k]) ? (int)$s[$k] : null;
    $steps = [];
    $add = static function (string $key, int $rank, string $tone, string $url, ?int $count = null, ?string $bodyKey = null, array $titleArgs = [], array $bodyArgs = []) use (&$steps, $lang) {
        if ($count !== null) {
            $title = $count === 1 && $titleArgs ? vayuma_ns_tr($key . '_t_1', $lang, ...$titleArgs) : vayuma_ns_tr($key . '_t_' . ($count === 1 ? '1' : 'n'), $lang, $count);
        } else {
            $title = vayuma_ns_tr($key . '_t', $lang);
        }
        $body = vayuma_ns_tr($bodyKey ?? ($key . '_b'), $lang, ...$bodyArgs);
        $steps[] = [
            'key' => $key, 'rank' => $rank, 'tone' => $tone, 'urgent' => $tone === 'urgent', 'url' => $url, 'title' => $title,
            'detail' => $body, 'body' => $body,
            'cta' => vayuma_ns_tr($key . '_c', $lang),
        ];
    };

    if ($role === 'farmer') {
        $farms = $n('farms');
        $farmId = (int)($s['farm_id'] ?? 0);
        $crops = $n('crops');
        $weather = is_array($s['weather_conflict'] ?? null) ? $s['weather_conflict'] : null;
        $weatherCount = (int)($weather['count'] ?? 0);
        $harvest = is_array($s['harvest_ready'] ?? null) ? array_values($s['harvest_ready']) : [];
        if (($c = $n('requests')) > 0) $add('requests', 10, 'urgent', 'seller_orders.php', $c);
        if ($weatherCount > 0 && in_array($weather['reason'] ?? '', ['rain', 'wind'], true)) {
            $rain = $weather['reason'] === 'rain';
            $add('weather_task', 12, 'urgent', 'calendar.php?view=day&date=' . $today . '&focus=weather#fc-weather-h', $weatherCount,
                $rain ? 'weather_task_b_rain' : 'weather_task_b_wind', [], [(int)round((float)($rain ? $weather['rain_prob'] : $weather['wind']))]);
        }
        if (($c = $n('overdue')) > 0) $add('overdue', 15, 'urgent', 'calendar.php?filter=overdue#fc-overdue-h', $c);
        if ($harvest) {
            $first = $harvest[0];
            $add('harvest', 18, 'action', 'add_produce.php' . ((int)($first['id'] ?? 0) > 0 ? '?crop=' . (int)$first['id'] : ''), count($harvest), null, [(string)($first['name'] ?? '')]);
        }
        if (($c = $n('planting_soon')) > 0) $add('inputs', 22, 'action', 'stakeholder_directory.php?role=input_supplier', $c);
        if (($c = $n('today')) > 0 && $c > $weatherCount) $add('today', 28, 'action', 'calendar.php?view=day&date=' . $today . '&focus=today#fc-day', $c);
        if ($n('profile') === 0) $add('profile', 30, 'setup', 'profile_setup.php');
        if (($s['access'] ?? null) === false) $add('access', 32, 'setup', 'subscription.php');
        if ($farms === 0) $add('farm', 34, 'setup', 'farm_setup.php?step=identity&start=1');
        if ($farms > 0 && $crops === 0) $add('crop', 36, 'setup', $farmId > 0 ? 'crops_enterprises.php?farm_id=' . $farmId . '&add=1' : 'crops_enterprises.php?add=1');
        if ($crops > 0 && ($c = $n('undated')) > 0) {
            $add('planting', 45, 'action', 'crops_enterprises.php');
            $steps[count($steps) - 1]['body'] = $steps[count($steps) - 1]['detail'] = vayuma_ns_tr('planting_b_' . ($c === 1 ? '1' : 'n'), $lang, $c);
        }
        if ($crops > 0 && $n('tasks') === 0) $add('calendar', 50, 'action', 'calendar.php?focus=plan#fc-enterprises-h');
        if ($farms > 0 && $n('places') === 0) $add('weather', 55, 'action', $farmId > 0 ? 'farm_edit.php?id=' . $farmId . '#gpsCardSection' : 'farm_setup.php?step=identity&start=1');
        if ($crops > 0 && $n('listings') === 0 && !$harvest) $add('listing', 60, 'action', 'add_produce.php');
    } elseif ($role === 'buyer' || $role === 'consumer') {
        if (($c = $n('accepted')) > 0) $add('accepted', 10, 'urgent', 'my_orders.php', $c);
        if (($s['access'] ?? null) === false) $add('access', 20, 'setup', 'subscription.php', null, 'access_b_buyer');
        if ($n('saved') === 0) $add('save', 30, 'setup', 'category.php');
        if ($n('orders') === 0) $add('request', 40, 'setup', 'market_connect.php');
    } else {
        $profiles = vayuma_ns_role_profiles();
        if ($role === 'transport_provider') {
            if (($c = $n('jobs')) > 0) $add('jobs', 10, 'urgent', 'transport_deliveries.php', $c);
            elseif (($c = $n('deliveries')) > 0) $add('deliveries', 20, 'action', 'transport_deliveries.php', $c);
        }
        if ($role === 'extension_officer') {
            if (($c = $n('support')) > 0) $add('support', 10, 'urgent', 'agricultural_support_requests.php?view=received', $c);
            if (($c = $n('visits')) > 0) $add('visits', 20, 'action', 'extension_visits.php', $c);
        }
        if (($c = $n('offer_requests')) > 0) $add('offer_requests', 10, 'urgent', 'stakeholder_requests.php', $c);
        if (isset($profiles[$role]) && $n('profile') === 0) $add('role_profile', 30, 'setup', $profiles[$role][1]);
        if (!in_array($role, ['transport_provider', 'extension_officer', 'researcher'], true) && $n('offers') === 0) {
            $add('offer', 40, 'setup', 'stakeholder_offers.php?view=manage');
        }
    }

    $skip = array_flip($skip);
    $steps = array_values(array_filter($steps, static fn($step) => !isset($skip[$step['key']])));
    usort($steps, static fn($a, $b) => $a['rank'] <=> $b['rank']);
    return $steps;
}

/** One primary step and at most VAYUMA_NS_MAX - 1 follow-ups, each tagged with its tier. */
function vayuma_ns_pick(array $steps, int $max = VAYUMA_NS_MAX): array
{
    $steps = array_slice(array_values($steps), 0, max(1, min($max, VAYUMA_NS_MAX)));
    foreach ($steps as $i => $step) $steps[$i]['tier'] = $i === 0 ? 'primary' : 'secondary';
    return ['primary' => $steps[0] ?? null, 'more' => array_slice($steps, 1)];
}

/** The page a step URL opens (file name only). */
function vayuma_ns_page(string $url): string
{
    return (string)preg_replace('/[?#].*$/', '', $url);
}

/**
 * Remove steps that must not be shown, then cap. Order matters: skipped
 * (getting started), snoozed and current-page steps go first, so the cap
 * always fills with steps the member can actually use. Urgent steps ignore
 * snoozing. Two steps that open the exact same link are shown once.
 */
function vayuma_ns_finish(array $steps, array $options = []): array
{
    $skip = array_flip(array_merge((array)($options['skip'] ?? []), (array)($options['getting_started_keys'] ?? [])));
    $snoozed = array_flip((array)($options['snoozed_keys'] ?? []));
    $page = basename((string)($options['current_page'] ?? ''));
    $urls = [];
    $out = [];
    foreach ($steps as $step) {
        if (isset($skip[$step['key']])) continue;
        if (empty($step['urgent']) && isset($snoozed[$step['key']])) continue;
        if ($page !== '' && vayuma_ns_page($step['url']) === $page) continue;
        if (isset($urls[$step['url']])) continue;
        $urls[$step['url']] = true;
        $out[] = $step;
    }
    return $out;
}

/** Steps for already-collected signals (dashboards that count things themselves). */
/**
 * Steps for already-collected signals, enriched with behaviour-triggered
 * discovery rules (lib/next_steps_rules.php) and DB-backed state. $conn may
 * be null when only the cookie/session engine is available.
 */
function vayuma_ns_from_signals(mysqli $conn, string $role, array $signals, array $options = []): array
{
    $lang = vayuma_ns_lang($options['lang'] ?? null);
    if (!array_key_exists('snoozed_keys', $options)) $options['snoozed_keys'] = vayuma_ns_snoozed();
    $userId = isset($options['_ns_user_id']) && (int)$options['_ns_user_id'] > 0 ? (int)$options['_ns_user_id'] : 0;
    // Behaviour signals (module views, unfinished checkpoint) for discovery rules.
    $behavior = [];
    if ($conn instanceof mysqli && $userId > 0) {
        try {
            $stmt = $conn->prepare(
                'SELECT weather_views, calendar_views, market_views, last_module, last_unfinished_url, last_unfinished_label
                 FROM user_behavior_signals WHERE user_id=? LIMIT 1');
            if ($stmt) {
                $stmt->bind_param('i', $userId);
                if ($stmt->execute()) {
                    $row = $stmt->get_result()->fetch_assoc();
                    $stmt->close();
                    if ($row) {
                        $behavior = [
                            'weather_views' => (int)($row['weather_views'] ?? 0),
                            'calendar_views' => (int)($row['calendar_views'] ?? 0),
                            'market_views' => (int)($row['market_views'] ?? 0),
                            'last_module' => (string)($row['last_module'] ?? ''),
                            'last_unfinished_url' => (string)($row['last_unfinished_url'] ?? ''),
                            'last_unfinished_label' => (string)($row['last_unfinished_label'] ?? ''),
                        ];
                    }
                }
            }
        } catch (Throwable $e) {
            // table not migrated yet
        }
    }
    $steps = vayuma_ns_build($role, $signals, $lang, [], $options['today'] ?? null);
    // Merge behaviour-triggered modular role rules.
    $ruleSteps = vayuma_ns_rules($role, $signals, $behavior, $lang);
    foreach ($ruleSteps as $rs) {
        $rs['tier'] = $rs['tier'] ?? 'secondary';
        $steps[] = $rs;
    }
    return vayuma_ns_pick(vayuma_ns_finish($steps, $options)) + ['lang' => $lang];
}

/**
 * Next steps for a member, ready for vayuma_ns_render(). Options:
 *   skip / getting_started_keys (string[])  steps already shown elsewhere
 *                   (for example VAYUMA_NS_CHECKLIST_KEYS while the
 *                   activation checklist is visible)
 *   snoozed_keys (string[])  defaults to the member's "Later" choices
 *   current_page (string)    steps that open this page are left out
 *   active_farm_id (int)     weather, harvest and planting rules for one farm
 *   lang (en|sw)             defaults to the page language
 */
function vayuma_ns_steps($conn, int $userId, string $role, array $options = []): array
{
    $lang = vayuma_ns_lang($options['lang'] ?? null);
    if ($userId < 1) return ['primary' => null, 'more' => [], 'lang' => $lang];
    try {
        $today = vayuma_ns_date($options['today'] ?? null) ?? vayuma_ns_today();
        $signals = vayuma_ns_signals($conn, $userId, $role, ['today' => $today, 'farm_id' => (int)($options['active_farm_id'] ?? 0)]);
        $options['_ns_user_id'] = $userId;
        return vayuma_ns_from_signals($conn, $role, $signals, ['lang' => $lang, 'today' => $today] + $options);
    } catch (Throwable $e) {
        error_log('VAYUMA next steps unavailable: ' . get_class($e));
        return ['primary' => null, 'more' => [], 'lang' => $lang];
    }
}

/**
 * Flat list (at most VAYUMA_NS_MAX) of steps with key, tier, title, detail,
 * cta and url. Same options as vayuma_ns_steps(). $db is a mysqli connection.
 */
function vayuma_get_next_steps($db, int $userId, string $role, array $options = []): array
{
    $ns = vayuma_ns_steps($db, $userId, $role, $options);
    return $ns['primary'] ? array_merge([$ns['primary']], $ns['more']) : [];
}

/* ------------------------------------------------------------------ "Later" (24 h snooze) */

/** Keys that may be snoozed: every step that is never urgent. */
function vayuma_ns_snoozable_keys(): array
{
    return ['harvest', 'inputs', 'today', 'profile', 'access', 'farm', 'crop', 'planting', 'calendar', 'weather', 'listing',
        'save', 'request', 'offer', 'role_profile', 'deliveries', 'visits'];
}

/** Parse "key:until,key:until" → [key => until] (valid keys, unexpired, at most 24 h ahead). */
function vayuma_ns_snooze_parse($raw, ?int $now = null): array
{
    $now = $now ?? time();
    $allowed = array_flip(vayuma_ns_snoozable_keys());
    $out = [];
    if (is_array($raw)) {
        $pairs = [];
        foreach ($raw as $k => $v) $pairs[] = $k . ':' . (is_scalar($v) ? $v : '');
    } else {
        $pairs = explode(',', substr((string)$raw, 0, 600));
    }
    foreach ($pairs as $pair) {
        if (!preg_match('/^([a-z_]{1,20}):(\d{9,11})$/', (string)$pair, $m)) continue;
        $until = (int)$m[2];
        if (!isset($allowed[$m[1]]) || $until <= $now || $until > $now + VAYUMA_NS_SNOOZE_SECONDS + 300) continue;
        $out[$m[1]] = $until;
    }
    return $out;
}

function vayuma_ns_snooze_serialize(array $map): string
{
    $pairs = [];
    foreach ($map as $key => $until) $pairs[] = $key . ':' . (int)$until;
    return implode(',', $pairs);
}

/** Step keys the member chose to see later (session, then the cookie). */
function vayuma_ns_snoozed(?int $now = null): array
{
    $map = vayuma_ns_snooze_parse($_SESSION['vy_ns_later'] ?? [], $now) + vayuma_ns_snooze_parse($_COOKIE[VAYUMA_NS_SNOOZE_COOKIE] ?? '', $now);
    return array_keys($map);
}

/** Hide one non-urgent step for 24 hours. Returns the timestamp it comes back, or 0. */
function vayuma_ns_snooze_store(string $key, ?int $now = null): int
{
    $now = $now ?? time();
    if (!in_array($key, vayuma_ns_snoozable_keys(), true)) return 0;
    $map = vayuma_ns_snooze_parse($_SESSION['vy_ns_later'] ?? [], $now) + vayuma_ns_snooze_parse($_COOKIE[VAYUMA_NS_SNOOZE_COOKIE] ?? '', $now);
    $map[$key] = $now + VAYUMA_NS_SNOOZE_SECONDS;
    $_SESSION['vy_ns_later'] = $map;
    if (!headers_sent()) {
        setcookie(VAYUMA_NS_SNOOZE_COOKIE, vayuma_ns_snooze_serialize($map), [
            'expires' => $now + VAYUMA_NS_SNOOZE_SECONDS, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
            'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https',
        ]);
    }
    return $map[$key];
}

/** Same-site page to return to after "Later": a real top-level page plus a cleaned query. */
function vayuma_ns_safe_return(string $uri, string $fallback = 'dashboard.php'): string
{
    $parts = parse_url($uri);
    if ($parts === false || isset($parts['scheme']) || isset($parts['host'])) return $fallback;
    $page = basename((string)($parts['path'] ?? ''));
    if (!preg_match('/^[a-z0-9_]+\.php$/', $page) || !is_file(dirname(__DIR__) . '/' . $page)) return $fallback;
    parse_str((string)($parts['query'] ?? ''), $query);
    $clean = [];
    foreach ($query as $k => $v) {
        if (is_string($k) && preg_match('/^[a-z_]{1,24}$/', $k) && is_string($v) && strlen($v) <= 64 && preg_match('/^[A-Za-z0-9_.\-]*$/', $v)) $clean[$k] = $v;
    }
    return $page . ($clean ? '?' . http_build_query($clean) : '');
}

/* ------------------------------------------------------------------ rendering */

function vayuma_ns_h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/** The "Later" control for a non-urgent step ('' for urgent steps or without a CSRF token). */
function vayuma_ns_later_form(array $step, string $lang, string $return): string
{
    if (empty($_SESSION['vayuma_csrf_token']) && session_status() === PHP_SESSION_ACTIVE) require_once __DIR__ . '/../includes/csrf.php';
    $token = (string)($_SESSION['vayuma_csrf_token'] ?? '');
    if (!empty($step['urgent']) || ($step['tone'] ?? '') === 'urgent' || $token === '' || !in_array($step['key'], vayuma_ns_snoozable_keys(), true)) return '';
    return '<form class="vy-ns__later" method="post" action="api/next_steps_later.php" data-ns-later>'
        . '<input type="hidden" name="csrf_token" value="' . vayuma_ns_h($token) . '">'
        . '<input type="hidden" name="key" value="' . vayuma_ns_h($step['key']) . '">'
        . '<input type="hidden" name="return" value="' . vayuma_ns_h($return) . '">'
        . '<button type="submit" aria-label="' . vayuma_ns_h(vayuma_ns_tr('ns_later_label', $lang, $step['title'])) . '">' . vayuma_ns_h(vayuma_ns_tr('ns_later', $lang)) . '</button>'
        . '</form>';
}

/**
 * Render the card. Returns '' when nothing needs the member.
 * $opts: compact (bool) one-line strip with the primary step only, for
 *        sub-pages; return (string) page to come back to after "Later".
 */
function vayuma_ns_render(array $ns, array $opts = []): string
{
    $primary = $ns['primary'] ?? null;
    if (!$primary) return '';
    $lang = vayuma_ns_lang($ns['lang'] ?? null);
    $compact = !empty($opts['compact']);
    $return = vayuma_ns_safe_return((string)($opts['return'] ?? ($_SERVER['REQUEST_URI'] ?? '')));
    static $styled = false;
    $arrow = '<svg class="vy-ns__arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg>';
    $isUrgent = static fn(array $s): bool => !empty($s['urgent']) || ($s['tone'] ?? '') === 'urgent';
    $html = '';
    if (!$styled) {
        $styled = true;
        $html .= '<style>
.vy-ns { background: var(--va-surface, #fff); border: 1px solid var(--va-border, #DCE8DD); border-radius: var(--va-radius-lg, 16px); padding: 16px; margin-bottom: var(--va-space-4, 16px); box-shadow: var(--va-shadow-sm, 0 1px 3px rgba(20,60,35,.06)); }
.vy-ns__eyebrow { margin: 0 0 10px; font-size: 12px; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; color: var(--va-green-dark, #066A36); display: flex; align-items: center; gap: 6px; }
.vy-ns__main { display: flex; align-items: center; gap: 14px; flex-wrap: wrap; padding: 14px; border-radius: 14px; background: var(--va-green-light, #EEF8F1); }
.vy-ns__main.is-urgent { background: #FFF6E5; box-shadow: inset 3px 0 0 var(--va-accent, #E2B93B); }
.vy-ns__text { flex: 1 1 220px; min-width: 0; }
.vy-ns__title { margin: 0; font-size: 16px; font-weight: 800; color: var(--va-text-primary, #173D2A); font-variant-numeric: tabular-nums; }
.vy-ns__body { margin: 4px 0 0; font-size: 13.5px; line-height: 1.45; color: var(--va-text-secondary, #4A5A50); font-variant-numeric: tabular-nums; }
.vy-ns__actions { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
.vy-ns__cta { display: inline-flex; align-items: center; gap: 8px; min-height: 44px; padding: 0 18px; border-radius: 999px; background: var(--va-green, #087D42); color: #fff; font-size: 14px; font-weight: 800; text-decoration: none; white-space: nowrap; }
.vy-ns__cta:hover, .vy-ns__cta:focus-visible { background: var(--va-green-dark, #066A36); color: #fff; }
.vy-ns__main.is-urgent .vy-ns__cta { background: #173D2A; }
.vy-ns__later { margin: 0; display: inline-flex; }
.vy-ns__later button { min-height: 44px; min-width: 44px; padding: 0 12px; border: 0; border-radius: 999px; background: transparent; color: var(--va-text-secondary, #4A5A50); font: inherit; font-size: 13px; font-weight: 700; cursor: pointer; }
.vy-ns__later button:hover, .vy-ns__later button:focus-visible { background: rgba(23, 61, 42, .08); color: var(--va-text-primary, #173D2A); }
.vy-ns__then { margin: 12px 0 4px; font-size: 12px; font-weight: 700; color: var(--va-text-muted, #8C958E); }
.vy-ns__list { list-style: none; margin: 0; padding: 0; display: grid; gap: 2px; }
.vy-ns__item { display: flex; align-items: center; gap: 4px; }
.vy-ns__link { flex: 1; display: flex; align-items: center; gap: 10px; min-height: 44px; min-width: 0; padding: 6px 4px; border-radius: 10px; color: var(--va-text-primary, #173D2A); text-decoration: none; font-size: 14px; font-weight: 650; }
.vy-ns__link:hover, .vy-ns__link:focus-visible { background: var(--va-green-light, #EEF8F1); }
.vy-ns__link span { flex: 1; min-width: 0; font-variant-numeric: tabular-nums; }
.vy-ns__dot { flex: 0 0 auto; width: 8px; height: 8px; border-radius: 999px; background: var(--va-green, #087D42); }
.vy-ns__link.is-urgent .vy-ns__dot { background: var(--va-accent, #E2B93B); }
.vy-ns__link .vy-ns__arrow { color: var(--va-green-dark, #066A36); }
.vy-ns--strip { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; padding: 8px 8px 8px 14px; border-radius: 14px; }
.vy-ns--strip.is-urgent { background: #FFF6E5; box-shadow: inset 3px 0 0 var(--va-accent, #E2B93B); }
.vy-ns--strip .vy-ns__eyebrow { margin: 0; }
.vy-ns--strip .vy-ns__title { flex: 1 1 200px; font-size: 14.5px; }
.vy-ns--strip .vy-ns__cta { min-height: 40px; padding: 0 14px; font-size: 13.5px; }
.vy-ns.is-leaving { opacity: 0; transition: opacity .2s ease; }
@media (max-width: 520px) { .vy-ns__actions { width: 100%; } .vy-ns__main .vy-ns__cta { flex: 1; justify-content: center; } }
@media (prefers-reduced-motion: no-preference) { .vy-ns__cta .vy-ns__arrow { transition: transform .18s ease; } .vy-ns__cta:hover .vy-ns__arrow { transform: translateX(3px); } }
</style><script src="assets/js/next-steps.js?v=1" defer></script>';
    }
    $eyebrowIcon = '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M9 18l6-6-6-6"/></svg>';
    if ($compact) {
        return $html . '<section class="vy-ns vy-ns--strip' . ($isUrgent($primary) ? ' is-urgent' : '') . '" data-next-steps="strip" data-ns-step="' . vayuma_ns_h($primary['key']) . '" aria-label="' . vayuma_ns_h(vayuma_ns_tr('ns_label', $lang)) . '">'
            . '<p class="vy-ns__eyebrow">' . $eyebrowIcon . vayuma_ns_h(vayuma_ns_tr('ns_strip_label', $lang)) . '</p>'
            . '<p class="vy-ns__title">' . vayuma_ns_h($primary['title']) . '</p>'
            . '<div class="vy-ns__actions"><a class="vy-ns__cta" href="' . vayuma_ns_h($primary['url']) . '">' . vayuma_ns_h($primary['cta']) . $arrow . '</a>'
            . vayuma_ns_later_form($primary, $lang, $return) . '</div>'
            . '</section>';
    }
    $html .= '<section class="vy-ns" data-next-steps aria-label="' . vayuma_ns_h(vayuma_ns_tr('ns_label', $lang)) . '">'
        . '<p class="vy-ns__eyebrow">' . $eyebrowIcon . vayuma_ns_h(vayuma_ns_tr('ns_title', $lang)) . '</p>'
        . '<div class="vy-ns__main' . ($isUrgent($primary) ? ' is-urgent' : '') . '" data-ns-step="' . vayuma_ns_h($primary['key']) . '" data-ns-tier="primary">'
        . '<div class="vy-ns__text"><h2 class="vy-ns__title">' . vayuma_ns_h($primary['title']) . '</h2><p class="vy-ns__body">' . vayuma_ns_h($primary['detail'] ?? $primary['body'] ?? '') . '</p></div>'
        . '<div class="vy-ns__actions"><a class="vy-ns__cta" href="' . vayuma_ns_h($primary['url']) . '">' . vayuma_ns_h($primary['cta']) . $arrow . '</a>'
        . vayuma_ns_later_form($primary, $lang, $return) . '</div>'
        . '</div>';
    $more = $ns['more'] ?? [];
    if ($more) {
        $html .= '<p class="vy-ns__then">' . vayuma_ns_h(vayuma_ns_tr('ns_then', $lang)) . '</p><ul class="vy-ns__list">';
        foreach ($more as $step) {
            $html .= '<li class="vy-ns__item" data-ns-tier="secondary"><a class="vy-ns__link' . ($isUrgent($step) ? ' is-urgent' : '') . '" href="' . vayuma_ns_h($step['url']) . '" data-ns-step="' . vayuma_ns_h($step['key']) . '">'
                . '<i class="vy-ns__dot" aria-hidden="true"></i><span>' . vayuma_ns_h($step['title']) . '</span>' . $arrow . '</a>'
                . vayuma_ns_later_form($step, $lang, $return) . '</li>';
        }
        $html .= '</ul>';
    }
    return $html . '</section>';
}

/* ---------------------------------------------------------------- DB-backed step state (user_step_states) */
/**
 * Read the member's persisted step state from user_step_states (falls back to
 * an empty array when the table is not yet migrated).
 * Returns ['snoozed'=>[key=>until], 'completed'=>[...], 'dismissed'=>[...]].
 */
function vayuma_ns_db_state(mysqli $conn, int $userId, string $role): array
{
    $out = ['snoozed' => [], 'completed' => [], 'dismissed' => []];
    try {
        $stmt = $conn->prepare(
            'SELECT step_key, status, snoozed_until FROM user_step_states WHERE user_id=? AND role_code=?');
        if (!$stmt) return $out;
        $roleNorm = vayuma_ns_role($role);
        $stmt->bind_param('is', $userId, $roleNorm);
        if (!$stmt->execute()) { $stmt->close(); return $out; }
        $res = $stmt->get_result();
        $now = time();
        while ($row = $res->fetch_assoc()) {
            $key = (string)($row['step_key'] ?? '');
            $status = (string)($row['status'] ?? '');
            if ($key === '') continue;
            if ($status === 'snoozed') {
                $until = $row['snoozed_until'] !== null ? strtotime((string)$row['snoozed_until']) : 0;
                if ($until > $now) $out['snoozed'][$key] = $until;
            } elseif ($status === 'completed') {
                $out['completed'][] = $key;
            } elseif ($status === 'dismissed') {
                $out['dismissed'][] = $key;
            }
        }
        $stmt->close();
    } catch (Throwable $e) {
        // table not migrated yet: caller keeps using cookie/session state
    }
    return $out;
}

/**
 * Persist one step action to user_step_states (idempotent upsert).
 * $action in {snooze_24h, complete, dismiss}. Returns true on success.
 */
function vayuma_ns_db_action(mysqli $conn, int $userId, string $role, string $stepKey, string $action): bool
{
    if ($userId < 1 || $stepKey === '' || !in_array($action, ['snooze_24h', 'complete', 'dismiss'], true)) {
        return false;
    }
    try {
        $roleNorm = vayuma_ns_role($role);
        $now = new DateTimeImmutable('now', new DateTimeZone(VAYUMA_NS_TZ));
        $snoozedUntil = $action === 'snooze_24h' ? $now->modify('+24 hours')->format('Y-m-d H:i:s') : null;
        $completedAt = $action === 'complete' ? $now->format('Y-m-d H:i:s') : null;
        $status = $action === 'snooze_24h' ? 'snoozed' : (($action === 'complete') ? 'completed' : 'dismissed');
        $stmt = $conn->prepare(
            'INSERT INTO user_step_states (user_id, role_code, step_key, status, snoozed_until, completed_at)
             VALUES (?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE status=VALUES(status), snoozed_until=VALUES(snoozed_until),
                 completed_at=VALUES(completed_at), updated_at=CURRENT_TIMESTAMP');
        if (!$stmt) return false;
        $stmt->bind_param('isssss', $userId, $roleNorm, $stepKey, $status, $snoozedUntil, $completedAt);
        $ok = $stmt->execute();
        $stmt->close();
        return (bool)$ok;
    } catch (Throwable $e) {
        error_log('VAYUMA next steps: db action skipped (' . get_class($e) . ')');
        return false;
    }
}

/* ---------------------------------------------------------------- behavior telemetry (user_behavior_signals) */
/**
 * Record a lightweight usage signal (module visit / unfinished checkpoint).
 * Strict URL allowlist prevents open redirects. $label is human-readable.
 */
function vayuma_ns_behavior_record(mysqli $conn, int $userId, string $role, string $module, ?string $url = null, ?string $label = null): bool
{
    $allowed = ['weather','calendar','market_connect','subscribe','add_produce','my_orders','seller_orders','profile_setup','farm_setup','crops_enterprises','intelligence'];
    if ($userId < 1 || !in_array($module, $allowed, true)) return false;
    $url = $url !== null && preg_match('#^[a-z0-9_./?=&-]{0,200}$#', $url) ? $url : null;
    $label = $label !== null && preg_match('#^[A-Za-z0-9 .,_-]{0,120}$#', $label) ? $label : null;
    try {
        $roleNorm = vayuma_ns_role($role);
        $colMap = [
            'weather' => 'weather_views', 'calendar' => 'calendar_views', 'market_connect' => 'market_views',
        ];
        $incCol = $colMap[$module] ?? null;
        $stmt = $conn->prepare(
            'INSERT INTO user_behavior_signals (user_id, role_code, last_module, last_unfinished_url, last_unfinished_label, ' .
            ($incCol !== null ? $incCol . ' = ' . $incCol . ' + 1, ' : '') .
            ' updated_at = CURRENT_TIMESTAMP) VALUES (?,?,?,?,?)
             ON DUPLICATE KEY UPDATE last_module=VALUES(last_module), last_unfinished_url=VALUES(last_unfinished_url),
                 last_unfinished_label=VALUES(last_unfinished_label), ' .
            ($incCol !== null ? $incCol . ' = ' . $incCol . ' + 1, ' : '') .
            ' updated_at = CURRENT_TIMESTAMP');
        if (!$stmt) return false;
        $stmt->bind_param('issss', $userId, $roleNorm, $module, $url, $label);
        $ok = $stmt->execute();
        $stmt->close();
        return (bool)$ok;
    } catch (Throwable $e) {
        error_log('VAYUMA next steps: behavior record skipped (' . get_class($e) . ')');
        return false;
    }
}

/**
 * Merge DB-persisted snoozed keys into the finish options so DB and cookie
 * state are both honoured. Urgent steps are never suppressed.
 */
function vayuma_ns_merge_db_snooze(mysqli $conn, int $userId, string $role, array $options): array
{
    if (!isset($options['snoozed_keys'])) {
        $options['snoozed_keys'] = vayuma_ns_snoozed();
    }
    $db = vayuma_ns_db_state($conn, $userId, $role);
    foreach (array_keys($db['snoozed']) as $k) {
        if (!in_array($k, (array)$options['snoozed_keys'], true)) $options['snoozed_keys'][] = $k;
    }
    // Completed/dismissed steps are treated as skipped.
    $skip = array_merge((array)($options['skip'] ?? []), $db['completed'], $db['dismissed']);
    $options['skip'] = array_values(array_unique($skip));
    return $options;
}

/** Next steps for a member with DB-backed state (preferred entry point). */
function vayuma_ns_steps_db(mysqli $conn, int $userId, string $role, array $options = []): array
{
    $options = vayuma_ns_merge_db_snooze($conn, $userId, $role, $options);
    return vayuma_ns_steps($conn, $userId, $role, $options);
}
