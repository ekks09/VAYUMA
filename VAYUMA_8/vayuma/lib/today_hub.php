<?php
/**
 * VAYUMA — Dashboard "Today" hub: date strip + calendar drawer, multi-location
 * weather with a 7-day forecast, and "How to read this weather" guidance.
 *
 *   Markup     vayuma_td_render_hub()      (dashboard, server-rendered)
 *              vayuma_td_render_weather()  (also returned by the API on switch)
 *   APIs       api/calendar_events.php, api/weather_locations.php
 *   Behaviour  assets/js/today-hub.js · Styles assets/css/today-hub.css
 *   Strings    includes/lang_today.php (en / sw)
 *   Tables     user_weather_locations, user_calendar_events
 *              (database/migrations/2026_12_weather_locations_and_events.sql)
 *
 * Contracts:
 *   • Dates use Africa/Nairobi, whatever the server default is.
 *   • Weather never needs browser GPS. The default place is the primary
 *     registered farm (lib/farm_location_service.php) unless the member made
 *     a saved place "open first". Device location is only used when the
 *     member taps "Use my current location": that saves one device place
 *     (no name needed, coord_source 'here') and opens its weather.
 *   • Weather comes from lib/free_weather_service.php: live Open-Meteo,
 *     then cache, then stale cache, then regional climate normals. The page
 *     render never waits on the network; the browser refreshes after paint.
 *   • Before the migration runs, reads return empty lists and writes return
 *     error "migrate"; the hub still shows farm weather and the date strip.
 */

require_once __DIR__ . '/../includes/escape.php';
require_once __DIR__ . '/ai_preferences.php';
require_once __DIR__ . '/farm_location_service.php';
require_once __DIR__ . '/free_weather_service.php';

const VAYUMA_TD_TZ = 'Africa/Nairobi';
const VAYUMA_TD_STRIP_DAYS = 7;
const VAYUMA_TD_MAX_LOCATIONS = 8;      // saved places, besides the registered farm
const VAYUMA_TD_MAX_EVENTS = 3000;      // per member
const VAYUMA_TD_MAX_RANGE_DAYS = 62;    // one list request (a month grid is ≤ 42 days)
const VAYUMA_TD_CATEGORIES = ['planting', 'fertilising', 'spraying', 'harvest', 'livestock', 'market', 'meeting', 'general'];
const VAYUMA_TD_GEOCODE_URL = 'https://geocoding-api.open-meteo.com/v1/search';

/* ------------------------------------------------------------------ i18n */

function vayuma_td_dict(): array
{
    static $dict = null;
    if ($dict === null) {
        $translations = [];
        include __DIR__ . '/../includes/lang_today.php';
        $dict = is_array($translations) ? $translations : [];
    }
    return $dict;
}

function vayuma_td_lang(?string $lang = null): string
{
    return vayuma_aip_lang($lang);
}

/** Translate (sw → en) and fill sprintf placeholders. */
function vayuma_td_tr(string $key, ?string $lang = null, ...$args): string
{
    $lang = vayuma_td_lang($lang);
    $dict = vayuma_td_dict();
    $text = $dict[$lang][$key] ?? $dict['en'][$key] ?? $key;
    // Strings are sprintf templates: "80%%" must read "80%" even without arguments.
    if (!$args) return str_replace('%%', '%', $text);
    try {
        return vsprintf($text, $args);
    } catch (Throwable $e) {
        return $dict['en'][$key] ?? $key;
    }
}

function vayuma_td_h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/* ----------------------------------------------------------------- dates */

/** Now in Nairobi. $override ("Y-m-d H:i") exists for tests. */
function vayuma_td_now(?string $override = null): DateTimeImmutable
{
    $tz = new DateTimeZone(VAYUMA_TD_TZ);
    if ($override !== null) {
        $d = DateTimeImmutable::createFromFormat('Y-m-d H:i', $override, $tz);
        if ($d) return $d;
    }
    return new DateTimeImmutable('now', $tz);
}

function vayuma_td_valid_date($value): bool
{
    if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) return false;
    return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

/** Weekday/month names, Monday first. */
function vayuma_td_names(string $lang): array
{
    if ($lang === 'en') {
        return [
            'dow' => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'],
            'dow_full' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'],
            'mon' => ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'],
            'mon_full' => ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
        ];
    }
    return [
        'dow' => ['Jtt', 'Jnn', 'Jtn', 'Alh', 'Ijm', 'Jmo', 'Jpi'],
        'dow_full' => ['Jumatatu', 'Jumanne', 'Jumatano', 'Alhamisi', 'Ijumaa', 'Jumamosi', 'Jumapili'],
        'mon' => ['Jan', 'Feb', 'Mac', 'Apr', 'Mei', 'Jun', 'Jul', 'Ago', 'Sep', 'Okt', 'Nov', 'Des'],
        'mon_full' => ['Januari', 'Februari', 'Machi', 'Aprili', 'Mei', 'Juni', 'Julai', 'Agosti', 'Septemba', 'Oktoba', 'Novemba', 'Desemba'],
    ];
}

/** "Mon 30 Nov" / "Jtt 30 Nov"; $full: "Monday, 30 November"; $withYear: "Monday, 30 November 2026". */
function vayuma_td_date_label(string $date, ?string $lang = null, bool $full = false, bool $withYear = false): string
{
    if (!vayuma_td_valid_date($date)) return $date;
    $n = vayuma_td_names(vayuma_td_lang($lang));
    $d = new DateTimeImmutable($date, new DateTimeZone(VAYUMA_TD_TZ));
    $dow = (int)$d->format('N') - 1;
    $mon = (int)$d->format('n') - 1;
    if ($full) {
        return $n['dow_full'][$dow] . ', ' . $d->format('j') . ' ' . $n['mon_full'][$mon] . ($withYear ? ' ' . $d->format('Y') : '');
    }
    return $n['dow'][$dow] . ' ' . $d->format('j') . ' ' . $n['mon'][$mon] . ($withYear ? ' ' . $d->format('Y') : '');
}

/** Dates for the top strip: anchored on $today for VAYUMA_TD_STRIP_DAYS consecutive days (e.g. SUN 6 .. SAT 12). */
function vayuma_td_strip_dates(string $today, int $days = VAYUMA_TD_STRIP_DAYS, bool $mondayStart = false): array
{
    $d = new DateTimeImmutable($today, new DateTimeZone(VAYUMA_TD_TZ));
    $start = $mondayStart ? $d->modify('-' . ((int)$d->format('N') - 1) . ' days') : $d;
    $out = [];
    for ($i = 0; $i < $days; $i++) $out[] = $start->modify('+' . $i . ' days')->format('Y-m-d');
    return $out;
}

/* --------------------------------------------------------- DB error model */

/** 'migrate' when a hub table is missing (MySQL 1146), otherwise 'db'. */
function vayuma_td_db_error($conn, ?Throwable $e = null): string
{
    $code = $e ? (int)$e->getCode() : (int)($conn->errno ?? 0);
    if ($code === 1146) return 'migrate';
    if ($e && stripos($e->getMessage(), 'no such table') !== false) return 'migrate'; // SQLite test double
    return 'db';
}

/** Prepare or throw (so every caller handles one failure path). */
function vayuma_td_prepare($conn, string $sql)
{
    $stmt = $conn->prepare($sql);
    if (!$stmt) throw new RuntimeException('prepare failed', (int)($conn->errno ?? 0));
    return $stmt;
}

/* ------------------------------------------------------- calendar events */

/** Scalar request value as a string; arrays and objects become ''. */
function vayuma_td_str($value): string
{
    return is_scalar($value) ? (string)$value : '';
}

/** Clean single-line text: no control characters, collapsed spaces. */
function vayuma_td_clean_line($value): string
{
    $s = is_string($value) ? $value : '';
    $s = (string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s);
    return trim((string)preg_replace('/\s+/u', ' ', $s));
}

/** Multi-line notes: keep newlines, drop other control characters. */
function vayuma_td_clean_notes($value): string
{
    $s = is_string($value) ? str_replace(["\r\n", "\r"], "\n", $value) : '';
    $s = (string)preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/u', ' ', $s);
    return trim((string)preg_replace("/\n{3,}/", "\n\n", $s));
}

/**
 * Validate event input (PURE). Returns ['ok', 'errors' => [field => key], 'data'].
 * Dates are accepted from one year back to three years ahead of $today.
 */
function vayuma_td_event_input(array $in, string $today): array
{
    $errors = [];
    $title = vayuma_td_clean_line($in['title'] ?? '');
    if ($title === '' || mb_strlen($title) > 120) $errors['title'] = 'td_err_title';

    $date = vayuma_td_str($in['event_date'] ?? '');
    if (!vayuma_td_valid_date($date)) {
        $errors['event_date'] = 'td_err_date';
    } else {
        $min = (new DateTimeImmutable($today))->modify('-1 year')->format('Y-m-d');
        $max = (new DateTimeImmutable($today))->modify('+3 years')->format('Y-m-d');
        if ($date < $min || $date > $max) $errors['event_date'] = 'td_err_date';
    }

    $timeRaw = trim(vayuma_td_str($in['event_time'] ?? ''));
    $time = null;
    if ($timeRaw !== '') {
        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::00)?$/', $timeRaw, $m)) $time = $m[1] . ':' . $m[2] . ':00';
        else $errors['event_time'] = 'td_err_time';
    }

    $category = vayuma_td_str($in['category'] ?? 'general');
    if ($category === '') $category = 'general';
    if (!in_array($category, VAYUMA_TD_CATEGORIES, true)) $errors['category'] = 'td_err_category';

    $location = vayuma_td_clean_line($in['location_label'] ?? '');
    if (mb_strlen($location) > 120) $errors['location_label'] = 'td_err_long';
    $notes = vayuma_td_clean_notes($in['notes'] ?? '');
    if (mb_strlen($notes) > 1000) $errors['notes'] = 'td_err_long';

    return [
        'ok' => !$errors,
        'errors' => $errors,
        'data' => [
            'title' => $title, 'event_date' => $date, 'event_time' => $time, 'category' => $category,
            'location_label' => $location !== '' ? $location : null, 'notes' => $notes !== '' ? $notes : null,
        ],
    ];
}

/** Client shape of an event row. */
function vayuma_td_event_client(array $row): array
{
    $time = $row['event_time'] ?? null;
    return [
        'id' => (int)$row['id'],
        'title' => (string)$row['title'],
        'date' => (string)$row['event_date'],
        'time' => $time !== null && $time !== '' ? substr((string)$time, 0, 5) : null,
        'category' => in_array($row['category'] ?? '', VAYUMA_TD_CATEGORIES, true) ? (string)$row['category'] : 'general',
        'location' => $row['location_label'] !== null ? (string)$row['location_label'] : null,
        'notes' => $row['notes'] !== null ? (string)$row['notes'] : null,
        'done' => (int)$row['is_completed'] === 1,
    ];
}

const VAYUMA_TD_EVENT_COLS = 'id, title, event_date, event_time, category, location_label, notes, is_completed';

/** Events in [from, to]. ['ok' => true, 'events' => [...]] or ['ok' => false, 'error' => 'migrate'|'db']. */
function vayuma_td_events_range($conn, int $userId, string $from, string $to): array
{
    try {
        $stmt = vayuma_td_prepare($conn, 'SELECT ' . VAYUMA_TD_EVENT_COLS . ' FROM user_calendar_events
            WHERE user_id=? AND event_date BETWEEN ? AND ? ORDER BY event_date ASC, event_time IS NULL, event_time ASC, id ASC LIMIT 500');
        $stmt->bind_param('iss', $userId, $from, $to);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return ['ok' => true, 'events' => array_map('vayuma_td_event_client', $rows)];
    } catch (Throwable $e) {
        $err = vayuma_td_db_error($conn, $e);
        if ($err !== 'migrate') error_log('VAYUMA calendar events read failed: ' . get_class($e));
        return ['ok' => false, 'error' => $err, 'events' => []];
    }
}

function vayuma_td_event_get($conn, int $userId, int $id): ?array
{
    $stmt = vayuma_td_prepare($conn, 'SELECT ' . VAYUMA_TD_EVENT_COLS . ' FROM user_calendar_events WHERE id=? AND user_id=? LIMIT 1');
    $stmt->bind_param('ii', $id, $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? vayuma_td_event_client($row) : null;
}

/** Create. ['ok', 'event'] or ['ok' => false, 'error' => 'limit'|'migrate'|'db']. */
function vayuma_td_event_create($conn, int $userId, array $data): array
{
    try {
        $stmt = vayuma_td_prepare($conn, 'SELECT COUNT(*) AS n FROM user_calendar_events WHERE user_id=?');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $count = (int)($stmt->get_result()->fetch_assoc()['n'] ?? 0);
        $stmt->close();
        if ($count >= VAYUMA_TD_MAX_EVENTS) return ['ok' => false, 'error' => 'limit'];

        $stmt = vayuma_td_prepare($conn, 'INSERT INTO user_calendar_events (user_id, title, event_date, event_time, category, location_label, notes, is_completed) VALUES (?,?,?,?,?,?,?,0)');
        $stmt->bind_param('issssss', $userId, $data['title'], $data['event_date'], $data['event_time'], $data['category'], $data['location_label'], $data['notes']);
        $stmt->execute();
        $id = (int)$conn->insert_id;
        $stmt->close();
        $event = $id > 0 ? vayuma_td_event_get($conn, $userId, $id) : null;
        return $event ? ['ok' => true, 'event' => $event] : ['ok' => false, 'error' => 'db'];
    } catch (Throwable $e) {
        $err = vayuma_td_db_error($conn, $e);
        if ($err !== 'migrate') error_log('VAYUMA calendar event create failed: ' . get_class($e));
        return ['ok' => false, 'error' => $err];
    }
}

/** Mark done / not done. Foreign or missing ids → 'notfound'. */
function vayuma_td_event_set_done($conn, int $userId, int $id, bool $done): array
{
    try {
        $flag = $done ? 1 : 0;
        $stmt = vayuma_td_prepare($conn, 'UPDATE user_calendar_events SET is_completed=?, updated_at=CURRENT_TIMESTAMP WHERE id=? AND user_id=?');
        $stmt->bind_param('iii', $flag, $id, $userId);
        $stmt->execute();
        $stmt->close();
        $event = vayuma_td_event_get($conn, $userId, $id);
        return $event ? ['ok' => true, 'event' => $event] : ['ok' => false, 'error' => 'notfound'];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => vayuma_td_db_error($conn, $e)];
    }
}

function vayuma_td_event_delete($conn, int $userId, int $id): array
{
    try {
        $stmt = vayuma_td_prepare($conn, 'DELETE FROM user_calendar_events WHERE id=? AND user_id=?');
        $stmt->bind_param('ii', $id, $userId);
        $stmt->execute();
        $gone = (int)$stmt->affected_rows;
        $stmt->close();
        return $gone > 0 ? ['ok' => true] : ['ok' => false, 'error' => 'notfound'];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => vayuma_td_db_error($conn, $e)];
    }
}

/** Farm-calendar activities (read-only) in [from, to]; [] when unavailable. */
function vayuma_td_farm_tasks($conn, int $userId, string $from, string $to): array
{
    try {
        require_once __DIR__ . '/agronomy_scheduler.php';
        $rows = vayuma_calendar_activities($conn, $userId, null, null, null, null, null, $from, $to, 300) ?? [];
    } catch (Throwable $e) {
        return [];
    }
    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'id' => (int)$r['id'],
            'title' => (string)$r['title'],
            'date' => (string)$r['scheduled_date'],
            'category' => vayuma_activity_category_label((string)($r['activity_category'] ?? 'general')),
            'status' => (string)($r['effective_status'] ?? $r['status'] ?? ''),
            'farm' => (string)($r['farm_name'] ?? ''),
            'href' => 'calendar.php?view=day&date=' . rawurlencode((string)$r['scheduled_date']),
        ];
    }
    return $out;
}

/** Item counts per date (events + farm tasks) for the strip and month grid. */
function vayuma_td_counts(array $events, array $farm): array
{
    $counts = [];
    foreach ($events as $e) $counts[$e['date']] = ($counts[$e['date']] ?? 0) + 1;
    foreach ($farm as $f) $counts[$f['date']] = ($counts[$f['date']] ?? 0) + 1;
    return $counts;
}

/* ------------------------------------------------------ weather locations */

/** [county => [subcounty => [wards]]] from the IEBC catalogue. */
function vayuma_td_admin_units(): array
{
    static $units = null;
    if ($units === null) {
        $units = require __DIR__ . '/../config/kenya_admin_units.php';
        if (!is_array($units)) $units = [];
    }
    return $units;
}

/** Canonical county name for any spelling ("muranga" → "Murang'a"), or null. */
function vayuma_td_county($value): ?string
{
    $key = vayuma_county_key(vayuma_td_str($value));
    if ($key === '') return null;
    foreach (vayuma_kenya_counties_static() as $name) {
        if (vayuma_county_key($name) === $key) return $name;
    }
    return null;
}

/** Sub-counties (with wards) for a county from the catalogue. */
function vayuma_td_units_for(string $county): array
{
    $key = vayuma_county_key($county);
    foreach (vayuma_td_admin_units() as $name => $subs) {
        if (vayuma_county_key((string)$name) === $key && is_array($subs)) return $subs;
    }
    return [];
}

/** Case/spacing-insensitive match in a list; returns the canonical entry or null. */
function vayuma_td_pick_name(string $value, array $names): ?string
{
    $norm = static fn(string $s): string => strtolower((string)preg_replace('/[^a-z0-9]/i', '', $s));
    $want = $norm($value);
    if ($want === '') return null;
    foreach ($names as $name) if ($norm((string)$name) === $want) return (string)$name;
    return null;
}

/**
 * Validate a new weather place (PURE). Either a county (sub-county and ward
 * optional, checked against the IEBC catalogue), or device coordinates inside
 * Kenya (the county is then derived when not chosen).
 */
function vayuma_td_location_input(array $in): array
{
    $errors = [];
    $label = vayuma_td_clean_line($in['label'] ?? '');
    if ($label === '' || mb_strlen($label) > 60) $errors['label'] = 'td_err_label';

    $latRaw = trim(vayuma_td_str($in['latitude'] ?? ''));
    $lonRaw = trim(vayuma_td_str($in['longitude'] ?? ''));
    $lat = $lon = null;
    if ($latRaw !== '' || $lonRaw !== '') {
        if (vayuma_kenya_coordinates_valid($latRaw, $lonRaw)) {
            $lat = round((float)$latRaw, 5);
            $lon = round((float)$lonRaw, 5);
        } else {
            $errors['latitude'] = 'td_err_coords';
        }
    }

    $countyRaw = trim(vayuma_td_str($in['county'] ?? ''));
    $county = $countyRaw !== '' ? vayuma_td_county($countyRaw) : null;
    if ($countyRaw !== '' && $county === null) $errors['county'] = 'td_err_county';
    if ($county === null && $countyRaw === '' && $lat !== null) {
        $near = vayuma_nearest_county($lat, $lon);
        $county = $near ? vayuma_td_county($near['name']) : null;
    }
    if ($county === null && !isset($errors['county']) && !isset($errors['latitude'])) $errors['county'] = 'td_err_county';

    $sub = null;
    $ward = null;
    $subRaw = vayuma_td_clean_line($in['subcounty'] ?? '');
    $wardRaw = vayuma_td_clean_line($in['ward'] ?? '');
    if ($county !== null && $subRaw !== '') {
        $units = vayuma_td_units_for($county);
        $sub = vayuma_td_pick_name($subRaw, array_keys($units));
        if ($sub === null) {
            $errors['subcounty'] = 'td_err_subcounty';
        } elseif ($wardRaw !== '') {
            $ward = vayuma_td_pick_name($wardRaw, $units[$sub] ?? []);
            if ($ward === null) $errors['ward'] = 'td_err_ward';
        }
    } elseif ($wardRaw !== '') {
        $errors['ward'] = 'td_err_ward';
    }

    return [
        'ok' => !$errors,
        'errors' => $errors,
        'data' => ['label' => $label, 'county' => $county, 'subcounty' => $sub, 'ward' => $ward, 'lat' => $lat, 'lon' => $lon],
    ];
}

/**
 * "Use my location" input (PURE): device coordinates inside Kenya, no name.
 * The county (and nothing finer) is derived from the point; the label is the
 * localised "My location". ['ok', 'errors', 'data'] like the manual form.
 */
function vayuma_td_here_input(array $in, ?string $lang = null): array
{
    $latRaw = trim(vayuma_td_str($in['latitude'] ?? ''));
    $lonRaw = trim(vayuma_td_str($in['longitude'] ?? ''));
    if (!vayuma_kenya_coordinates_valid($latRaw, $lonRaw)) {
        return ['ok' => false, 'errors' => ['latitude' => 'td_err_here_outside'], 'data' => []];
    }
    $lat = round((float)$latRaw, 5);
    $lon = round((float)$lonRaw, 5);
    $near = vayuma_nearest_county($lat, $lon);
    $county = $near ? vayuma_td_county($near['name']) : null;
    if ($county === null) return ['ok' => false, 'errors' => ['latitude' => 'td_err_here_outside'], 'data' => []];
    return ['ok' => true, 'errors' => [], 'data' => [
        'label' => vayuma_td_tr('td_loc_here_label', $lang), 'county' => $county, 'subcounty' => null, 'ward' => null,
        'lat' => $lat, 'lon' => $lon,
    ]];
}

/**
 * Save the member's current device location (one row per member, marked
 * coord_source = 'here'): updates that row when it exists, otherwise adds it,
 * then makes it the place that opens first. ['ok', 'id', 'updated'] or
 * ['ok' => false, 'error' => 'limit'|'migrate'|'db'].
 */
function vayuma_td_location_save_here($conn, int $userId, array $data): array
{
    $saved = vayuma_td_saved_locations($conn, $userId);
    if (!$saved['ok']) return ['ok' => false, 'error' => $saved['error']];
    $existing = null;
    foreach ($saved['rows'] as $r) if ((string)$r['coord_source'] === 'here') { $existing = (int)$r['id']; break; }
    $lat = (float)$data['lat'];
    $lon = (float)$data['lon'];
    if ($existing !== null) {
        try {
            $stmt = vayuma_td_prepare($conn, 'UPDATE user_weather_locations SET label=?, county=?, subcounty=NULL, ward=NULL, latitude=?, longitude=? WHERE id=? AND user_id=?');
            $stmt->bind_param('ssddii', $data['label'], $data['county'], $lat, $lon, $existing, $userId);
            $stmt->execute();
            $stmt->close();
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => vayuma_td_db_error($conn, $e)];
        }
        $id = $existing;
        $updated = true;
    } else {
        $res = vayuma_td_location_create($conn, $userId, $data, ['lat' => $lat, 'lon' => $lon, 'source' => 'here']);
        if (!$res['ok']) return $res;
        $id = (int)$res['id'];
        $updated = false;
    }
    $primary = vayuma_td_location_set_primary($conn, $userId, $id);
    if (!$primary['ok']) error_log('VAYUMA weather: could not make the device location primary');
    return ['ok' => true, 'id' => $id, 'updated' => $updated];
}

/** Great-circle distance in km. */
function vayuma_td_km(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
    return 6371 * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

/**
 * Choose a geocoding result for a place name inside $county (PURE): Kenyan,
 * inside Kenya's bounds, and either named in the county (admin1/admin2) or
 * within 150 km of the county centre. Null when nothing is trustworthy.
 */
function vayuma_td_geocode_pick(array $results, string $county): ?array
{
    $centre = vayuma_county_centroid($county);
    $key = vayuma_county_key($county);
    foreach ($results as $r) {
        if (!is_array($r) || strtoupper((string)($r['country_code'] ?? '')) !== 'KE') continue;
        $lat = $r['latitude'] ?? null;
        $lon = $r['longitude'] ?? null;
        if (!vayuma_kenya_coordinates_valid($lat, $lon)) continue;
        $admin = vayuma_county_key((string)($r['admin1'] ?? '')) . '|' . vayuma_county_key((string)($r['admin2'] ?? ''));
        $named = $key !== '' && strpos($admin, $key) !== false;
        $near = $centre && vayuma_td_km((float)$lat, (float)$lon, (float)$centre['lat'], (float)$centre['lon']) <= 150;
        if ($named || $near) return ['lat' => round((float)$lat, 5), 'lon' => round((float)$lon, 5)];
    }
    return null;
}

/** One Open-Meteo geocoding lookup (no key, 3 s budget). Null on any failure. */
function vayuma_td_geocode(string $name, string $county): ?array
{
    if (trim($name) === '') return null;
    if (!function_exists('vayuma_http_get')) {
        require_once __DIR__ . '/../includes/http_client.php';
    }
    $url = VAYUMA_TD_GEOCODE_URL . '?' . http_build_query(['name' => $name, 'count' => 10, 'language' => 'en', 'format' => 'json', 'countryCode' => 'KE']);
    $res = vayuma_http_get($url, 3, 4, 200000, [], 'VAYUMA-TRIX/1.0 (+weather places)');
    if ($res['errno'] !== 0 || $res['status'] !== 200 || $res['body'] === '') return null;
    $data = json_decode($res['body'], true);
    return is_array($data['results'] ?? null) ? vayuma_td_geocode_pick($data['results'], $county) : null;
}

/**
 * The forecast point for validated place data: device coordinates, else the
 * ward, else the sub-county (looked up by name inside the county), else the
 * county centre. $geocoder is injectable for tests.
 */
function vayuma_td_resolve_point(array $data, ?callable $geocoder = null): array
{
    if ($data['lat'] !== null && $data['lon'] !== null) return ['lat' => $data['lat'], 'lon' => $data['lon'], 'source' => 'gps'];
    $geocoder = $geocoder ?? 'vayuma_td_geocode';
    foreach (['ward', 'subcounty'] as $level) {
        if (!empty($data[$level])) {
            $hit = $geocoder((string)$data[$level], (string)$data['county']);
            if (is_array($hit) && isset($hit['lat'], $hit['lon'])) return ['lat' => (float)$hit['lat'], 'lon' => (float)$hit['lon'], 'source' => $level];
        }
    }
    $c = vayuma_county_centroid((string)$data['county']);
    return ['lat' => $c ? (float)$c['lat'] : -1.1714, 'lon' => $c ? (float)$c['lon'] : 36.8356, 'source' => 'county'];
}

/** Saved places. ['ok', 'rows'] or ['ok' => false, 'error']. */
function vayuma_td_saved_locations($conn, int $userId): array
{
    try {
        $stmt = vayuma_td_prepare($conn, 'SELECT id, label, county, subcounty, ward, latitude, longitude, coord_source, is_primary, sort_order
            FROM user_weather_locations WHERE user_id=? ORDER BY sort_order ASC, id ASC LIMIT ' . (VAYUMA_TD_MAX_LOCATIONS + 4));
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return ['ok' => true, 'rows' => $rows];
    } catch (Throwable $e) {
        $err = vayuma_td_db_error($conn, $e);
        if ($err !== 'migrate') error_log('VAYUMA weather locations read failed: ' . get_class($e));
        return ['ok' => false, 'error' => $err, 'rows' => []];
    }
}

/** Save a place. ['ok', 'id'] or ['ok' => false, 'error' => 'limit'|'migrate'|'db']. */
function vayuma_td_location_create($conn, int $userId, array $data, array $point): array
{
    $saved = vayuma_td_saved_locations($conn, $userId);
    if (!$saved['ok']) return ['ok' => false, 'error' => $saved['error']];
    // The single device-location row ('here') never counts against the limit:
    // "Use my current location" must always save.
    $manual = array_filter($saved['rows'], static fn($r) => (string)($r['coord_source'] ?? '') !== 'here');
    if (($point['source'] ?? '') !== 'here' && count($manual) >= VAYUMA_TD_MAX_LOCATIONS) return ['ok' => false, 'error' => 'limit'];
    $order = 0;
    foreach ($saved['rows'] as $r) $order = max($order, (int)$r['sort_order']);
    $order++;
    try {
        $stmt = vayuma_td_prepare($conn, 'INSERT INTO user_weather_locations (user_id, label, county, subcounty, ward, latitude, longitude, coord_source, is_primary, sort_order) VALUES (?,?,?,?,?,?,?,?,0,?)');
        $lat = (float)$point['lat'];
        $lon = (float)$point['lon'];
        $source = (string)$point['source'];
        $stmt->bind_param('issssddsi', $userId, $data['label'], $data['county'], $data['subcounty'], $data['ward'], $lat, $lon, $source, $order);
        $stmt->execute();
        $id = (int)$conn->insert_id;
        $stmt->close();
        return $id > 0 ? ['ok' => true, 'id' => $id] : ['ok' => false, 'error' => 'db'];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => vayuma_td_db_error($conn, $e)];
    }
}

/** Make a saved place open first ($id int), or return to the farm ($id 'farm'). */
function vayuma_td_location_set_primary($conn, int $userId, $id): array
{
    try {
        if ($id !== 'farm') {
            $stmt = vayuma_td_prepare($conn, 'SELECT id FROM user_weather_locations WHERE id=? AND user_id=? LIMIT 1');
            $intId = (int)$id;
            $stmt->bind_param('ii', $intId, $userId);
            $stmt->execute();
            $exists = (bool)$stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$exists) return ['ok' => false, 'error' => 'notfound'];
        }
        $conn->begin_transaction();
        $stmt = vayuma_td_prepare($conn, 'UPDATE user_weather_locations SET is_primary=0 WHERE user_id=?');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $stmt->close();
        if ($id !== 'farm') {
            $stmt = vayuma_td_prepare($conn, 'UPDATE user_weather_locations SET is_primary=1 WHERE id=? AND user_id=?');
            $intId = (int)$id;
            $stmt->bind_param('ii', $intId, $userId);
            $stmt->execute();
            $stmt->close();
        }
        $conn->commit();
        return ['ok' => true];
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $ignored) { /* nothing open */ }
        return ['ok' => false, 'error' => vayuma_td_db_error($conn, $e)];
    }
}

function vayuma_td_location_delete($conn, int $userId, int $id): array
{
    try {
        $stmt = vayuma_td_prepare($conn, 'DELETE FROM user_weather_locations WHERE id=? AND user_id=?');
        $stmt->bind_param('ii', $id, $userId);
        $stmt->execute();
        $gone = (int)$stmt->affected_rows;
        $stmt->close();
        return $gone > 0 ? ['ok' => true] : ['ok' => false, 'error' => 'notfound'];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => vayuma_td_db_error($conn, $e)];
    }
}

/**
 * Every place the member can switch between: the registered farm first
 * (id "farm"), then saved places (id = row id as a string). Returns
 * items, primary (id), saved_ok, saved_error, prefs.
 */
function vayuma_td_locations($conn, int $userId, ?string $lang = null): array
{
    $lang = vayuma_td_lang($lang);
    $prefs = vayuma_aip_load($conn, $userId);
    $farm = vayuma_fls_resolve($conn, $userId, $prefs, $lang);
    $farmPrecision = $farm['stored_coordinates'] ? 'farm' : ($farm['is_fallback'] ? 'default' : 'county');
    $items = [[
        'id' => 'farm',
        'kind' => 'farm',
        // Internal test tags ("[Test Locations]") never reach the farmer.
        'label' => vayuma_display_label($farm['farm_name'] ?? '', vayuma_td_tr('td_loc_farm', $lang)),
        'place' => implode(', ', array_filter(array_map('vayuma_display_label', [$farm['ward'] ?? null, $farm['county'] ?? null]))),
        'precision' => $farmPrecision,
        'approximate' => (bool)$farm['approximate'],
        'fallback' => (bool)$farm['is_fallback'],
        'primary' => false,
        'point' => ['lat' => (float)$farm['lat'], 'lon' => (float)$farm['lon'], 'county' => $farm['county'], 'region_code' => $farm['region_code']],
    ]];
    $saved = vayuma_td_saved_locations($conn, $userId);
    $primary = 'farm';
    foreach ($saved['rows'] as $r) {
        $id = (string)(int)$r['id'];
        if ((int)$r['is_primary'] === 1 && $primary === 'farm') $primary = $id;
        $source = in_array($r['coord_source'], ['here', 'gps', 'ward', 'subcounty', 'county'], true) ? (string)$r['coord_source'] : 'county';
        if ($source !== 'here' && vayuma_is_test_label($r['label'] ?? '')) continue; // test-only rows stay internal
        $items[] = [
            'id' => $id,
            'kind' => $source === 'here' ? 'here' : 'saved',
            // The device-location row always reads "My location" in the current language.
            'label' => $source === 'here' ? vayuma_td_tr('td_loc_here_label', $lang) : vayuma_display_label($r['label'] ?? '', vayuma_td_tr('td_loc_farm', $lang)),
            'place' => implode(', ', array_filter(array_map('vayuma_display_label', [$r['ward'] ?? null, $r['subcounty'] ?? null, $r['county'] ?? null]))),
            'precision' => $source,
            'approximate' => $source === 'county',
            'fallback' => false,
            'primary' => false,
            'point' => ['lat' => (float)$r['latitude'], 'lon' => (float)$r['longitude'], 'county' => (string)$r['county'],
                'region_code' => vayuma_aip_region_for_county((string)$r['county'])],
        ];
    }
    foreach ($items as &$item) $item['primary'] = $item['id'] === $primary;
    unset($item);
    return ['items' => $items, 'primary' => $primary, 'saved_ok' => $saved['ok'], 'saved_error' => $saved['error'] ?? null, 'prefs' => $prefs];
}

/** Client shape of the place list (no coordinates leave the server). */
function vayuma_td_locations_client(array $locs, ?string $lang = null): array
{
    $out = [];
    foreach ($locs['items'] as $item) {
        $precisionKey = ['here' => 'td_loc_precision_here', 'gps' => 'td_loc_precision_gps', 'ward' => 'td_loc_precision_ward', 'subcounty' => 'td_loc_precision_subcounty', 'county' => 'td_loc_precision_county'][$item['precision']] ?? null;
        $out[] = [
            'id' => $item['id'], 'kind' => $item['kind'], 'label' => $item['label'], 'place' => $item['place'],
            'primary' => $item['primary'], 'approximate' => $item['approximate'], 'fallback' => $item['fallback'],
            'precision' => $precisionKey ? vayuma_td_tr($precisionKey, $lang) : '',
        ];
    }
    return $out;
}

/** Normalise a requested place id: 'farm' or a positive integer string; null otherwise. */
function vayuma_td_location_id($value): ?string
{
    $v = is_scalar($value) ? trim((string)$value) : '';
    if ($v === 'farm') return 'farm';
    return preg_match('/^[1-9]\d{0,9}$/', $v) ? $v : null;
}

/* ------------------------------------------------------------- weather */

/** Spray/rain/temperature limits from AI Preferences (defaults 15 km/h, 60 %, 32 °C, 10 °C). */
function vayuma_td_thresholds(array $prefs): array
{
    return [
        'wind' => (float)($prefs['wind_spray_limit_kmh'] ?? 15),
        'rain' => (int)($prefs['rain_alert_threshold_pct'] ?? 60),
        'hot' => (float)($prefs['max_temp_alert_c'] ?? 32),
        'cold' => (float)($prefs['min_temp_alert_c'] ?? 10),
    ];
}

/**
 * Weather for one place. $network=false never waits on Open-Meteo (page
 * render); the API passes true. Unknown ids fall back to the primary place.
 */
function vayuma_td_weather($conn, int $userId, ?string $locationId, ?string $lang = null, array $options = []): array
{
    $lang = vayuma_td_lang($lang);
    $locs = $options['locations'] ?? vayuma_td_locations($conn, $userId, $lang);
    $wanted = $locationId ?? $locs['primary'];
    $item = null;
    foreach ($locs['items'] as $candidate) if ($candidate['id'] === $wanted) $item = $candidate;
    if ($item === null) foreach ($locs['items'] as $candidate) if ($candidate['id'] === $locs['primary']) $item = $candidate;
    $item = $item ?? $locs['items'][0];
    $point = $item['point'];
    $nowLocal = $options['now'] ?? vayuma_td_now()->format('Y-m-d H:i');
    $wx = vayuma_fws_get($conn, ['lat' => $point['lat'], 'lon' => $point['lon'], 'region_code' => $point['region_code'],
        'county' => $point['county'], 'label' => $item['label']], ['network' => (bool)($options['network'] ?? false), 'force' => !empty($options['force']), 'now' => $nowLocal]);
    $thr = vayuma_td_thresholds($locs['prefs']);
    return [
        'location' => $item,
        'locations' => $locs,
        'wx' => $wx,
        'thresholds' => $thr,
        'lang' => $lang,
        'now' => $nowLocal,
    ];
}

/* ------------------------------------------- "How to read this weather" */

/**
 * Plain-language reading of one day's numbers (PURE). Returns three items —
 * rain, wind, temperature — each ['key', 'tone' (good|caution|bad|info),
 * 'head', 'lines' => [...]]. $current (today only) adds the wind and
 * humidity right now; $rain3 is the rain total over the next three days.
 */
function vayuma_td_reading(array $day, ?array $current, array $thr, ?string $lang = null, ?float $rain3 = null): array
{
    $lang = vayuma_td_lang($lang);
    $num = static fn($v, int $d = 0): string => vayuma_aip_num($v, $d);
    $prob = isset($day['rain_prob']) && is_numeric($day['rain_prob']) ? (float)$day['rain_prob'] : null;
    $mm = isset($day['rain_mm']) && is_numeric($day['rain_mm']) ? (float)$day['rain_mm'] : null;
    $wet = ($prob !== null && $prob >= $thr['rain']) || ($mm !== null && $mm >= 10);

    // Rain: planting, top-dressing, muddy paths.
    if ($mm !== null && $mm >= 20) { $rainTone = 'bad'; $rainKey = 'td_rain_heavy'; }
    elseif ($wet) { $rainTone = 'caution'; $rainKey = 'td_rain_wet'; }
    elseif (($prob !== null && $prob >= 30) || ($mm !== null && $mm >= 2)) { $rainTone = 'good'; $rainKey = 'td_rain_some'; }
    else { $rainTone = 'info'; $rainKey = 'td_rain_dry'; }
    $rainLines = [vayuma_td_tr($rainKey, $lang)];
    if ($rainKey !== 'td_rain_heavy' && $rain3 !== null && $rain3 >= 20) $rainLines[] = vayuma_td_tr('td_rain_plant_window', $lang, $num($rain3));
    $items = [[
        'key' => 'rain', 'tone' => $rainTone,
        'head' => vayuma_td_tr('td_read_rain_h', $lang, $num($prob), $num($mm, 1)),
        'lines' => $rainLines,
    ]];

    // Wind: spraying safety (limit from AI Preferences, default 15 km/h).
    $max = isset($day['wind_max']) && is_numeric($day['wind_max']) ? (float)$day['wind_max'] : null;
    $now = $current !== null && isset($current['wind_kmh']) && is_numeric($current['wind_kmh']) ? (float)$current['wind_kmh'] : null;
    $judge = $now ?? $max;
    $limit = $thr['wind'];
    if ($judge === null) { $windTone = 'info'; $windKey = 'td_wind_unknown'; }
    elseif ($judge > $limit) { $windTone = 'bad'; $windKey = 'td_wind_high'; }
    elseif ($judge >= max(10, $limit - 5)) { $windTone = 'caution'; $windKey = 'td_wind_mod'; }
    else { $windTone = $wet ? 'caution' : 'good'; $windKey = 'td_wind_calm'; }
    $items[] = [
        'key' => 'wind', 'tone' => $windTone,
        'head' => $now !== null ? vayuma_td_tr('td_read_wind_h_now', $lang, $num($now), $num($max)) : vayuma_td_tr('td_read_wind_h', $lang, $num($max)),
        'lines' => [vayuma_td_tr($windKey, $lang, $num($limit))],
    ];

    // Temperature and humidity: heat stress, cold, drying and harvesting.
    $tmax = isset($day['t_max']) && is_numeric($day['t_max']) ? (float)$day['t_max'] : null;
    $tmin = isset($day['t_min']) && is_numeric($day['t_min']) ? (float)$day['t_min'] : null;
    $hum = $current !== null && isset($current['humidity_pct']) && is_numeric($current['humidity_pct']) ? (float)$current['humidity_pct'] : null;
    $lines = [];
    $tones = [];
    if ($tmax !== null && $tmax >= $thr['hot']) { $lines[] = vayuma_td_tr('td_temp_heat', $lang, $num($thr['hot'])); $tones[] = 'bad'; }
    if ($tmin !== null && $tmin <= $thr['cold']) { $lines[] = vayuma_td_tr('td_temp_cold', $lang, $num($thr['cold'])); $tones[] = 'caution'; }
    $dryDay = !$wet && ($prob === null || $prob < 30) && ($mm === null || $mm < 2);
    if ($hum !== null && $hum >= 80) { $lines[] = vayuma_td_tr('td_hum_damp', $lang, $num($hum)); $tones[] = 'caution'; }
    elseif ($dryDay && ($hum === null || $hum <= 65)) { $lines[] = vayuma_td_tr('td_hum_dry', $lang); $tones[] = 'good'; }
    if (!$lines) { $lines[] = vayuma_td_tr('td_temp_ok', $lang); $tones[] = 'info'; }
    $rank = ['info' => 0, 'good' => 1, 'caution' => 2, 'bad' => 3];
    usort($tones, static fn($a, $b) => $rank[$b] <=> $rank[$a]);
    $items[] = [
        'key' => 'temp', 'tone' => $tones[0],
        'head' => $hum !== null ? vayuma_td_tr('td_read_temp_h', $lang, $num($tmax), $num($tmin), $num($hum)) : vayuma_td_tr('td_read_temp_h_nohum', $lang, $num($tmax), $num($tmin)),
        'lines' => $lines,
    ];
    return $items;
}

/** Rain total over the first three days starting at index $from. */
function vayuma_td_rain3(array $days, int $from = 0): ?float
{
    $sum = null;
    foreach (array_slice($days, $from, 3) as $d) {
        if (isset($d['rain_mm']) && is_numeric($d['rain_mm'])) $sum = ($sum ?? 0.0) + (float)$d['rain_mm'];
    }
    return $sum;
}

/* --------------------------------------------------------------- icons */

function vayuma_td_icon(string $name, int $size = 20): string
{
    static $paths = [
        'clear' => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
        'partly_cloudy' => '<path d="M12 3v1.5M5.6 5.6l1 1M3 12h1.5M17.4 6.6l1-1"/><path d="M8.5 10.2A4 4 0 0 1 15.6 8"/><path d="M17 19a3.5 3.5 0 0 0 0-7 5 5 0 0 0-9.6 1.5A3 3 0 0 0 8 19z"/>',
        'cloudy' => '<path d="M17.5 19a4.5 4.5 0 1 0-.9-8.9 7 7 0 1 0-11 8.4"/><path d="M6 19h11.5"/>',
        'fog' => '<path d="M4 9h14M3 13h18M6 17h12"/><path d="M8 5h9"/>',
        'drizzle' => '<path d="M17.5 15a4.5 4.5 0 1 0-.9-8.9 7 7 0 1 0-11 8.4"/><path d="M8 18v1M12 18v2M16 18v1"/>',
        'rain' => '<path d="M17.5 15a4.5 4.5 0 1 0-.9-8.9 7 7 0 1 0-11 8.4"/><path d="M8 17l-1 3M12 17l-1 3M16 17l-1 3"/>',
        'heavy_rain' => '<path d="M17.5 13a4.5 4.5 0 1 0-.9-8.9 7 7 0 1 0-11 8.4"/><path d="M7 15l-1.5 4M11 15l-1.5 5M15 15l-1.5 4M19 15l-1.5 4"/>',
        'thunder' => '<path d="M17.5 14a4.5 4.5 0 1 0-.9-8.9 7 7 0 1 0-11 8.4"/><path d="M13 12l-3 5h4l-3 5"/>',
        'unknown' => '<path d="M17.5 19a4.5 4.5 0 1 0-.9-8.9 7 7 0 1 0-11 8.4"/>',
        'seasonal' => '<rect x="3" y="5" width="18" height="16" rx="3"/><path d="M16 3v4M8 3v4M3 11h18"/><path d="M8 15h2M14 15h2"/>',
        'drop' => '<path d="M12 3s6 6.5 6 11a6 6 0 0 1-12 0c0-4.5 6-11 6-11z"/>',
        'wind' => '<path d="M3 8h11a3 3 0 1 0-3-3"/><path d="M3 12h16a3 3 0 1 1-3 3"/><path d="M3 16h7"/>',
        'humidity' => '<path d="M12 3s6 6.5 6 11a6 6 0 0 1-12 0c0-4.5 6-11 6-11z"/><path d="M9.5 14.5h5"/>',
        'pin' => '<path d="M12 21s-7-6.1-7-11.5a7 7 0 0 1 14 0C19 14.9 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.5"/>',
        'plus' => '<path d="M12 5v14M5 12h14"/>',
        'gear' => '<path d="M4 7h10M18 7h2M4 17h2M10 17h10"/><circle cx="16" cy="7" r="2"/><circle cx="8" cy="17" r="2"/>',
        'calendar' => '<rect x="3" y="5" width="18" height="16" rx="3"/><path d="M16 3v4M8 3v4M3 11h18"/>',
        'chevron' => '<path d="M6 9l6 6 6-6"/>',
        'left' => '<path d="M15 6l-6 6 6 6"/>',
        'right' => '<path d="M9 6l6 6-6 6"/>',
        'close' => '<path d="M6 6l12 12M18 6L6 18"/>',
        'star' => '<path d="M12 3.5l2.6 5.3 5.9.9-4.3 4.1 1 5.8-5.2-2.8-5.2 2.8 1-5.8-4.3-4.1 5.9-.9z"/>',
        'refresh' => '<path d="M20 11a8 8 0 0 0-14.3-4.9L4 8"/><path d="M4 4v4h4"/><path d="M4 13a8 8 0 0 0 14.3 4.9L20 16"/><path d="M20 20v-4h-4"/>',
        'spray' => '<path d="M9 9h6v12H9z"/><path d="M12 9V6h3"/><path d="M18 4l2-1M18 7h2.5M18 10l2 1"/>',
        'thermo' => '<path d="M10 14.5V5a2 2 0 1 1 4 0v9.5a4 4 0 1 1-4 0z"/><path d="M12 11v5"/>',
        'book' => '<path d="M4 5a2 2 0 0 1 2-2h13v16H6a2 2 0 0 0-2 2z"/><path d="M4 19V5M8 7h7"/>',
    ];
    $p = $paths[$name] ?? $paths['unknown'];
    return '<svg class="td-ico" viewBox="0 0 24 24" width="' . $size . '" height="' . $size . '" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $p . '</svg>';
}

/* -------------------------------------------------------------- render */

/** Condition key from any producer ('partly', 'showers', 'thunder' and more) -> WMO code.
 *  The live services emit 'partly' / 'showers' while older icon maps keyed
 *  'partly_cloudy' / 'drizzle', which made real conditions fall through to a
 *  blank "unknown" cloud. One bridge, every spelling. */
function vayuma_td_condition_to_wmo(string $cond): int
{
    static $map = [
        'clear' => 0, 'sunny' => 0,
        'partly' => 2, 'partly_cloudy' => 2,
        'cloudy' => 3, 'overcast' => 3,
        'fog' => 45, 'mist' => 45,
        'drizzle' => 55,
        'showers' => 63,
        'rain' => 63, 'light_rain' => 61,
        'heavy_rain' => 65,
        'thunder' => 95, 'thunderstorm' => 95,
        'snow' => 73,
    ];
    $key = strtolower(str_replace(['-', ' '], '_', trim($cond)));
    return $map[$key] ?? 3;
}

/** Live animated scene for a condition key; static icons for unknown/seasonal. */
function vayuma_td_wx_scene(string $cond, int $size = 28): string
{
    $key = strtolower(trim($cond));
    if ($key === '' || $key === 'unknown' || $key === 'seasonal') {
        return vayuma_td_icon($key === 'seasonal' ? 'seasonal' : 'unknown', $size);
    }
    if (!function_exists('vayuma_wx_dimensional_glyph')) {
        require_once __DIR__ . '/../includes/weather_anim.php';
    }
    $svg = vayuma_wx_dimensional_glyph(vayuma_td_condition_to_wmo($key), true);
    return preg_replace('/width="28" height="28"/', 'width="' . $size . '" height="' . $size . '"', $svg, 1);
}

/** "HH:MM" from "YYYY-MM-DD HH:MM:SS" / ISO; '' otherwise. */
function vayuma_td_hm(?string $value): string
{
    return is_string($value) && preg_match('/[ T](\d{2}:\d{2})/', $value, $m) ? $m[1] : '';
}

/** Source line under the weather (live / saved / offline / seasonal normals). */
function vayuma_td_source_line(array $wx, string $lang, string $today): string
{
    $src = (string)($wx['source'] ?? 'regional_fallback');
    // The panel already carries the "Seasonal Fallback (Live Feed Offline)"
    // badge; the footer explains what that means instead of repeating it.
    if ($src === 'regional_fallback') return vayuma_td_tr('td_wx_fallback_note', $lang);
    $fetched = (string)($wx['fetched_at'] ?? '');
    $when = vayuma_td_hm($fetched);
    if (substr($fetched, 0, 10) !== $today && vayuma_td_valid_date(substr($fetched, 0, 10))) $when = vayuma_td_date_label(substr($fetched, 0, 10), $lang) . ' ' . $when;
    if ($src === 'open_meteo_live') return vayuma_td_tr('td_wx_src_live', $lang, $when);
    return vayuma_td_tr(!empty($wx['stale']) ? 'td_wx_src_stale' : 'td_wx_src_cached', $lang, $when);
}

/** Location chip (also rebuilt by the browser from the same fields). */
function vayuma_td_render_chip(array $loc, bool $active, string $lang): string
{
    $icon = $loc['kind'] === 'farm' ? vayuma_td_icon('pin', 16) : vayuma_td_icon('pin', 16);
    return '<button type="button" class="td-loc' . ($active ? ' is-active' : '') . '" data-td-loc="' . vayuma_td_h($loc['id']) . '" aria-pressed="' . ($active ? 'true' : 'false') . '">'
        . $icon . '<span class="td-loc__label">' . vayuma_td_h($loc['label']) . '</span>'
        . ($loc['primary'] ? '<span class="td-loc__star" title="' . vayuma_td_h(vayuma_td_tr('td_loc_is_primary', $lang)) . '">' . vayuma_td_icon('star', 12) . '<span class="td-sr">' . vayuma_td_h(vayuma_td_tr('td_loc_primary', $lang)) . '</span></span>' : '')
        . '</button>';
}

/** One "How to read" card. */
function vayuma_td_render_reading_item(array $item, string $lang): string
{
    $icon = ['rain' => 'drop', 'wind' => 'wind', 'temp' => 'thermo'][$item['key']] ?? 'book';
    $html = '<li class="td-read__item is-' . vayuma_td_h($item['tone']) . '" data-td-read="' . vayuma_td_h($item['key']) . '">'
        . '<p class="td-read__head"><span class="td-read__ico">' . vayuma_td_icon($icon, 18) . '</span><span class="td-read__metric tnum">' . vayuma_td_h($item['head']) . '</span>'
        . '<span class="td-tone td-tone--' . vayuma_td_h($item['tone']) . '">' . vayuma_td_h(vayuma_td_tr('td_tone_' . $item['tone'], $lang)) . '</span></p>';
    foreach ($item['lines'] as $line) $html .= '<p class="td-read__line">' . vayuma_td_h($line) . '</p>';
    return $html . '</li>';
}

/**
 * The weather body for the active place: current conditions (tap to open the
 * 7-day forecast), next hours, "How to read this weather" and the source.
 */
function vayuma_td_render_weather(array $state): string
{
    $lang = $state['lang'];
    $wx = $state['wx'];
    $loc = $state['location'];
    $thr = $state['thresholds'];
    $nowStamp = (string)$state['now'];
    $today = substr($nowStamp, 0, 10);
    $days = array_values($wx['days'] ?? []);
    $d0 = $days[0] ?? null;
    $c = $wx['current'] ?? [];
    $num = static fn($v, int $d = 0): string => vayuma_aip_num($v, $d);
    $src = (string)($wx['source'] ?? 'regional_fallback');
    $hasNow = ($c['temp_c'] ?? null) !== null;
    $estimate = $src === 'regional_fallback';
    // Without a current model reading, show today's HIGH and say so — and for
    // seasonal normals a neutral "seasonal average", never "Rain"/"Now".
    $temp = $hasNow ? $c['temp_c'] : ($d0['t_max'] ?? null);
    if ($hasNow) {
        $cond = ($c['condition'] ?? 'unknown') !== 'unknown' ? (string)$c['condition'] : 'unknown';
    } else {
        $cond = $estimate ? 'seasonal' : (string)($d0['condition'] ?? 'unknown');
    }
    $observed = vayuma_td_hm($c['observed_at'] ?? null) ?: substr($nowStamp, 11, 5);
    if ($hasNow) {
        $nowMeta = vayuma_td_tr('td_wx_now_at', $lang, $observed);
    } elseif ($estimate) {
        $monthIdx = (int)substr($today, 5, 2) - 1;
        $nowMeta = vayuma_td_tr('td_wx_typical', $lang, vayuma_td_names($lang)['mon_full'][$monthIdx] ?? '');
    } else {
        $nowMeta = vayuma_td_tr('td_wx_day_high', $lang);
    }
    $uid = 'td-fc-' . preg_replace('/[^a-z0-9]/', '', strtolower((string)$loc['id']));
    $needsRefresh = $src !== 'open_meteo_live' && ($src !== 'cached' || !empty($wx['stale']));

    // Seasonal normals (or a week of identical numbers) are summarised once;
    // real day-to-day variance is the only thing listed day by day.
    $week = array_slice($days, 0, 7);
    $groups = vayuma_td_day_groups($week);
    $baseline = $week && ($estimate || (count($week) > 1 && count($groups) === 1));
    $placeLabel = (string)($loc['place'] !== '' ? $loc['place'] : $loc['label']);
    $badgeTone = $estimate ? 'amber' : ($src === 'open_meteo_live' ? 'emerald' : 'slate');
    $badgeKey = $estimate ? 'td_wx_badge_baseline' : ($src === 'open_meteo_live' ? 'td_wx_badge_live' : 'td_wx_badge_cached');

    $html = '<div class="td-wx__panel" data-td-panel data-td-loc-id="' . vayuma_td_h($loc['id']) . '" data-source="' . vayuma_td_h($src) . '" data-needs-refresh="' . ($needsRefresh ? '1' : '0') . '">';
    $html .= '<div class="td-wx__status-row">'
        . '<span class="td-fallback td-wx-badge td-wx-badge--' . $badgeTone . '"' . ($estimate ? ' data-td-fallback' : '') . '>'
        . '<span class="td-wx-badge__dot" aria-hidden="true"></span>'
        . '<strong>' . vayuma_td_h(vayuma_td_tr($badgeKey, $lang)) . ' · ' . vayuma_td_h($placeLabel) . '</strong>'
        . ($estimate ? '<span class="td-sr"> — ' . vayuma_td_h(vayuma_td_tr('td_wx_src_normals', $lang)) . '</span>' : '')
        . '</span></div>';

    // A. Current conditions — Hero Weather Strip + 3 clean KPI pills (Rain, Wind, Humidity), tap to open 7-day forecast.
    $rainStat = $num($d0['rain_prob'] ?? null) . '% · ' . $num($d0['rain_mm'] ?? null, 1) . ' mm';
    $windStat = $num($c['wind_kmh'] ?? ($d0['wind_max'] ?? null)) . ' km/h';
    $humVal = $c['humidity_pct'] ?? null;
    $humStat = $humVal !== null ? $num($humVal) . '%' : '—';
    $rangeStat = $d0 ? ($num($d0['t_max'] ?? null) . '° / ' . $num($d0['t_min'] ?? null) . '°') : '—';

    $html .= '<details class="td-wx__card" data-td-forecast><summary class="td-now">'
        . '<span class="td-now__hero">'
        . '<span class="td-now__icon">' . vayuma_td_wx_scene($cond, 40) . '</span>'
        . '<span class="td-now__temp tnum">' . ($temp !== null ? ($estimate ? '<span class="td-approx" title="' . vayuma_td_h(vayuma_td_tr('td_wx_estimate', $lang)) . '">~</span>' : '') . vayuma_td_h($num($temp)) . '<span class="td-deg">°C</span>' : '—') . '</span>'
        . '<span class="td-now__main">'
        . '<strong class="td-now__cond">' . vayuma_td_h(vayuma_aip_tr('aip_cond_' . $cond, $lang)) . ($d0 ? ' <span class="td-now__inline-range tnum">· ' . vayuma_td_h($rangeStat) . '</span>' : '') . '</strong>'
        . '<span class="td-now__meta tnum">' . vayuma_td_h($nowMeta) . '</span>'
        . '</span>'
        . '<span class="td-now__cta"><span class="td-now__open">' . vayuma_td_h(vayuma_td_tr($baseline ? 'td_wx_open_baseline' : 'td_wx_open_forecast', $lang)) . '</span><span class="td-now__close">' . vayuma_td_h(vayuma_td_tr('td_wx_close_forecast', $lang)) . '</span>' . vayuma_td_icon('chevron', 16) . '</span>'
        . '</span>'
        . '<span class="td-now__stats tnum">'
        . '<span class="td-stat-pill td-glass--soft">' . vayuma_td_icon('drop', 14) . '<span class="td-stat-pill__body"><small>' . vayuma_td_h(vayuma_td_tr('td_wx_rain', $lang)) . '</small><b>' . vayuma_td_h($rainStat) . '</b></span></span>'
        . '<span class="td-stat-pill td-glass--soft">' . vayuma_td_icon('wind', 14) . '<span class="td-stat-pill__body"><small>' . vayuma_td_h(vayuma_td_tr('td_wx_wind', $lang)) . '</small><b>' . vayuma_td_h($windStat) . '</b></span></span>'
        . '<span class="td-stat-pill td-glass--soft">' . vayuma_td_icon('humidity', 14) . '<span class="td-stat-pill__body"><small>' . vayuma_td_h(vayuma_td_tr('td_wx_humidity', $lang)) . '</small><b>' . vayuma_td_h($humStat) . '</b></span></span>'
        . '</span>'
        . '</summary>';

    if ($baseline) {
        $html .= '<div class="td-fc td-fc--baseline" id="' . vayuma_td_h($uid) . '" data-td-baseline><h4 class="td-fc__title">' . vayuma_td_h(vayuma_td_tr('td_wx_baseline_h', $lang)) . '</h4>'
            . vayuma_td_render_baseline($groups, $thr, $lang, $today) . '</div></details>';
    } else {
    $html .= '<div class="td-fc" id="' . vayuma_td_h($uid) . '"><h4 class="td-fc__title">' . vayuma_td_h(vayuma_td_tr('td_wx_forecast', $lang)) . '</h4><ol class="td-fc__list">';
    foreach ($week as $i => $day) {
        $reading = vayuma_td_reading($day, $i === 0 ? $c : null, $thr, $lang, vayuma_td_rain3($days, $i));
        $label = (string)$day['date'] === $today ? vayuma_td_tr('td_today', $lang) : vayuma_td_date_label((string)$day['date'], $lang);
        $html .= '<li><details class="td-fc__day"><summary class="td-fc__row tnum">'
            . '<span class="td-fc__date">' . vayuma_td_h($label) . '</span>'
            . '<span class="td-fc__cond">' . vayuma_td_wx_scene((string)$day['condition'], 22) . '<span>' . vayuma_td_h(vayuma_aip_tr('aip_cond_' . $day['condition'], $lang)) . '</span></span>'
            . '<span class="td-fc__t"><b>' . vayuma_td_h($num($day['t_max'])) . '°</b> ' . vayuma_td_h($num($day['t_min'])) . '°</span>'
            . '<span class="td-fc__rain">' . vayuma_td_icon('drop', 13) . vayuma_td_h($num($day['rain_prob'])) . '% <small>' . vayuma_td_h($num($day['rain_mm'], 1)) . ' mm</small></span>'
            . '<span class="td-fc__wind">' . vayuma_td_icon('wind', 13) . vayuma_td_h($num($day['wind_max'])) . ' <small>km/h</small></span>'
            . '</summary><div class="td-fc__more"><p class="td-fc__more-h">' . vayuma_td_h(vayuma_td_tr('td_wx_day_details', $lang)) . '</p><ul class="td-read__list td-read__list--compact">';
        foreach ($reading as $r) $html .= vayuma_td_render_reading_item($r, $lang);
        $html .= '</ul></div></details></li>';
    }
    $html .= '</ol></div></details>';
    }

    // B. Next hours (live payloads only).
    $nowHour = substr(str_replace(' ', 'T', $nowStamp), 0, 13);
    $hours = array_values(array_filter($wx['hours'] ?? [], static fn($h) => is_array($h) && substr((string)$h['time'], 0, 13) >= $nowHour));
    if ($hours) {
        $html .= '<div class="td-hours"><p class="td-hours__title">' . vayuma_td_h(vayuma_td_tr('td_wx_hours', $lang)) . '</p><ol class="td-hours__list tnum">';
        foreach (array_slice($hours, 0, 8) as $h) {
            $windy = ($h['wind_kmh'] ?? null) !== null && (float)$h['wind_kmh'] > $thr['wind'];
            $html .= '<li class="td-hour' . ($windy ? ' is-windy' : '') . '"><span class="td-hour__t">' . vayuma_td_h(substr((string)$h['time'], 11, 5)) . '</span>'
                . vayuma_td_wx_scene((string)$h['condition'], 20)
                . '<span class="td-hour__temp">' . vayuma_td_h($num($h['temp_c'])) . '°</span>'
                . '<span class="td-hour__rain">' . vayuma_td_h($num($h['rain_prob'])) . '%</span>'
                . '<span class="td-hour__wind">' . vayuma_td_h($num($h['wind_kmh'])) . '<small> km/h</small></span></li>';
        }
        $html .= '</ol></div>';
    }

    // C. Precision notes.
    if (!empty($loc['fallback'])) {
        $html .= '<p class="td-note td-note--warn">' . vayuma_td_h(vayuma_td_tr('td_wx_default_region', $lang))
            . ' <button type="button" class="td-link" data-td-here>' . vayuma_td_h(vayuma_td_tr('td_loc_gps', $lang)) . '</button></p>';
    } elseif (!empty($loc['approximate']) && !empty($loc['point']['county'])) {
        $html .= '<p class="td-note">' . vayuma_td_h(vayuma_td_tr('td_wx_approx', $lang, (string)$loc['point']['county'])) . '</p>';
    }

    // D. Concise 2-line Action Summary + closed progressive-disclosure accordion for thresholds & data source.
    if ($d0) {
        $readingItems = vayuma_td_reading($d0, $c, $thr, $lang, vayuma_td_rain3($days, 0));
        $summaryTone = 'good';
        foreach ($readingItems as $ri) {
            if (($ri['tone'] ?? '') === 'bad') { $summaryTone = 'bad'; break; }
            if (($ri['tone'] ?? '') === 'caution') { $summaryTone = 'caution'; }
        }
        $primaryLines = [];
        foreach ($readingItems as $ri) {
            if (!empty($ri['lines'][0])) $primaryLines[] = (string)$ri['lines'][0];
        }
        $actionSummary = implode(' ', array_slice($primaryLines, 0, 2));
        $html .= '<div class="td-advisory-brief is-' . vayuma_td_h($summaryTone) . '">'
            . '<span class="td-tone td-tone--' . vayuma_td_h($summaryTone) . '">' . vayuma_td_h(vayuma_td_tr('td_tone_' . $summaryTone, $lang)) . '</span>'
            . '<p class="td-advisory-brief__text">' . vayuma_td_h($actionSummary) . '</p>'
            . '</div>';

        $html .= '<details class="td-read"><summary class="td-read__summary">' . vayuma_td_icon('book', 16)
            . '<span>' . vayuma_td_h(vayuma_td_tr('td_read_accordion', $lang)) . '</span>' . vayuma_td_icon('chevron', 15) . '</summary>'
            . '<div class="td-read__drawer">'
            . '<ul class="td-read__list">';
        foreach ($readingItems as $r) $html .= vayuma_td_render_reading_item($r, $lang);
        $html .= '</ul><div class="td-read__rules"><ul>'
            . '<li>' . vayuma_td_h(vayuma_td_tr('td_rule_wind', $lang, $num($thr['wind']))) . '</li>'
            . '<li>' . vayuma_td_h(vayuma_td_tr('td_rule_rain', $lang, $num($thr['rain']))) . '</li>'
            . '<li>' . vayuma_td_h(vayuma_td_tr('td_rule_heavy', $lang)) . '</li>'
            . '<li>' . vayuma_td_h(vayuma_td_tr('td_rule_heat', $lang, $num($thr['hot']))) . '</li>'
            . '<li>' . vayuma_td_h(vayuma_td_tr('td_rule_hum', $lang)) . '</li>'
            . '</ul><a href="ai_preferences.php">' . vayuma_td_h(vayuma_td_tr('td_rule_prefs', $lang)) . '</a></div>'
            . '<div class="td-wx__foot"><p class="td-src is-' . vayuma_td_h($src) . (!empty($wx['stale']) ? ' is-stale' : '') . '" data-td-src><span>'
            . vayuma_td_h(vayuma_td_source_line($wx, $lang, $today)) . ' · ' . vayuma_td_h(vayuma_td_tr('td_wx_attrib', $lang))
            . '</span></p></div>'
            . '</div></details>';
    } else {
        $html .= '<div class="td-wx__foot"><p class="td-src is-' . vayuma_td_h($src) . (!empty($wx['stale']) ? ' is-stale' : '') . '" data-td-src><span>'
            . vayuma_td_h(vayuma_td_source_line($wx, $lang, $today)) . ' · ' . vayuma_td_h(vayuma_td_tr('td_wx_attrib', $lang))
            . '</span></p></div>';
    }

    return $html . '</div>';
}

/**
 * Consecutive days with the same numbers, as [['start' => i, 'days' => [...]]]
 * (PURE). Seasonal normals give one group per calendar month.
 */
function vayuma_td_day_groups(array $days): array
{
    $sig = static function (array $d): string {
        $parts = [];
        foreach (['t_max', 't_min', 'rain_prob', 'rain_mm', 'wind_max'] as $k) {
            $parts[] = isset($d[$k]) && is_numeric($d[$k]) ? (string)round((float)$d[$k], 1) : '-';
        }
        return implode('|', $parts);
    };
    $groups = [];
    foreach (array_values($days) as $i => $day) {
        if (!is_array($day)) continue;
        $key = $sig($day);
        $last = count($groups) - 1;
        if ($last < 0 || $groups[$last]['sig'] !== $key) $groups[] = ['sig' => $key, 'start' => $i, 'days' => []];
        $groups[count($groups) - 1]['days'][] = $day;
    }
    return $groups;
}

/** Tone-flagged (caution/bad) guidance lines for one day (PURE). */
function vayuma_td_flag_lines(array $day, array $thr, string $lang): array
{
    $out = [];
    foreach (vayuma_td_reading($day, null, $thr, $lang) as $item) {
        if (!in_array($item['tone'], ['caution', 'bad'], true)) continue;
        foreach ($item['lines'] as $line) $out[] = ['tone' => $item['tone'], 'key' => $item['key'], 'line' => $line];
    }
    return $out;
}

/**
 * The seasonal baseline, summarised once: clean metric cards per run of
 * identical days (with screen-reader text), then only the threshold callouts
 * that a LATER run adds.
 */
function vayuma_td_render_baseline(array $groups, array $thr, string $lang, string $today): string
{
    $num = static fn($v, int $d = 0): string => vayuma_aip_num($v, $d);
    $html = '<ul class="td-base">';
    foreach ($groups as $gi => $g) {
        $d = $g['days'][0];
        $args = [$num($d['t_max'] ?? null), $num($d['t_min'] ?? null), $num($d['rain_prob'] ?? null), $num($d['rain_mm'] ?? null, 1), $num($d['wind_max'] ?? null)];
        $date = (string)($d['date'] ?? '');
        $periodLabel = count($groups) === 1
            ? vayuma_td_tr('td_wx_baseline_daily', $lang)
            : ($date === $today || $gi === 0 ? vayuma_td_tr('td_today', $lang) : (vayuma_td_valid_date($date) ? vayuma_td_date_label($date, $lang) : $date));
        if (count($groups) === 1) {
            $line = vayuma_td_tr('td_wx_baseline', $lang, ...$args);
        } else {
            $label = $date === $today || $gi === 0 ? vayuma_td_tr('td_today', $lang) : (vayuma_td_valid_date($date) ? vayuma_td_date_label($date, $lang) : $date);
            $line = vayuma_td_tr('td_wx_baseline_from', $lang, $label, ...$args);
        }
        $html .= '<li class="td-base__row tnum">'
            . '<div class="td-base__head">' . vayuma_td_icon('seasonal', 16) . '<strong>' . vayuma_td_h($periodLabel) . '</strong><span class="td-sr">' . vayuma_td_h($line) . '</span></div>'
            . '<div class="td-base__metrics">'
            . '<span class="td-base__metric"><small>' . vayuma_td_h(vayuma_td_tr('td_wx_temp_range', $lang)) . '</small><b>' . vayuma_td_h($args[0] . '° / ' . $args[1] . '°') . '</b></span>'
            . '<span class="td-base__metric"><small>' . vayuma_td_h(vayuma_td_tr('td_wx_rain', $lang)) . '</small><b>' . vayuma_td_h($args[2] . '% · ' . $args[3] . ' mm') . '</b></span>'
            . '<span class="td-base__metric"><small>' . vayuma_td_h(vayuma_td_tr('td_wx_wind', $lang)) . '</small><b>' . vayuma_td_h($args[4] . ' km/h') . '</b></span>'
            . '</div></li>';
    }
    $html .= '</ul>';
    // Callouts only where a later run of days crosses a limit today does not.
    $seen = [];
    foreach (vayuma_td_flag_lines($groups[0]['days'][0] ?? [], $thr, $lang) as $f) $seen[$f['line']] = true;
    $extra = [];
    foreach (array_slice($groups, 1) as $g) {
        foreach (vayuma_td_flag_lines($g['days'][0], $thr, $lang) as $f) {
            if (isset($seen[$f['line']])) continue;
            $seen[$f['line']] = true;
            $extra[] = $f;
        }
    }
    if ($extra) {
        $html .= '<p class="td-fc__more-h">' . vayuma_td_h(vayuma_td_tr('td_wx_baseline_flags', $lang)) . '</p><ul class="td-base__flags">';
        foreach ($extra as $f) $html .= '<li class="is-' . vayuma_td_h($f['tone']) . '" data-td-flag="' . vayuma_td_h($f['key']) . '">' . vayuma_td_h($f['line']) . '</li>';
        $html .= '</ul>';
    }
    return $html;
}

/** Strings the browser needs (guidance text stays server-rendered). */
function vayuma_td_client_strings(string $lang): array
{
    $out = [];
    $dict = vayuma_td_dict();
    $lang = vayuma_td_lang($lang);
    foreach (array_keys($dict['en'] ?? []) as $key) {
        if (preg_match('/^td_(rain|wind|temp|hum|rule|read)_/', $key)) continue;
        // Raw templates: the browser's formatter fills %s / %d and reads "%%".
        $out[$key] = (string)($dict[$lang][$key] ?? $dict['en'][$key]);
    }
    return $out;
}

/**
 * One-line spray/field verdict for a forecast day (PURE). Never invents a
 * reading: unknown wind with dry skies stays 'unknown', never 'window'.
 * Returns ['tone' => good|caution|bad|info, 'line' => string].
 */
function vayuma_td_spray_note(array $day, array $thr, ?string $lang = null): array
{
    $lang = vayuma_td_lang($lang);
    $wind = isset($day['wind_max']) && is_numeric($day['wind_max']) ? (float)$day['wind_max'] : null;
    $prob = isset($day['rain_prob']) && is_numeric($day['rain_prob']) ? (float)$day['rain_prob'] : null;
    $mm = isset($day['rain_mm']) && is_numeric($day['rain_mm']) ? (float)$day['rain_mm'] : null;
    if ($wind !== null && $wind > (float)($thr['wind'] ?? 15)) {
        return ['tone' => 'bad', 'line' => vayuma_td_tr('td_pv_spray_hold_wind', $lang, (int)round($wind))];
    }
    if (($prob !== null && $prob >= (int)($thr['rain'] ?? 60)) || ($mm !== null && $mm >= 10)) {
        if ($prob === null) return ['tone' => 'caution', 'line' => vayuma_td_tr('td_pv_spray_unknown', $lang)];
        return ['tone' => 'bad', 'line' => vayuma_td_tr('td_pv_spray_hold_rain', $lang, (int)round($prob))];
    }
    if ($wind !== null && ($prob === null || $prob < 40) && ($mm === null || $mm < 2)) {
        return ['tone' => 'good', 'line' => vayuma_td_tr('td_pv_spray_window', $lang)];
    }
    return ['tone' => 'info', 'line' => vayuma_td_tr('td_pv_spray_unknown', $lang)];
}

/**
 * Slim forecast for the browser day preview: date + numbers + condition per
 * strip day (no coordinates, no guidance text). Keyed by YYYY-MM-DD.
 */
function vayuma_td_forecast_client(array $days): array
{
    $out = [];
    foreach (array_slice(array_values($days), 0, VAYUMA_TD_STRIP_DAYS) as $day) {
        if (!is_array($day) || !vayuma_td_valid_date($day['date'] ?? null)) continue;
        $num = static fn($v): ?float => is_numeric($v) ? (float)$v : null;
        $out[(string)$day['date']] = [
            'date' => (string)$day['date'],
            't_max' => $num($day['t_max'] ?? null), 't_min' => $num($day['t_min'] ?? null),
            'rain_prob' => $num($day['rain_prob'] ?? null), 'rain_mm' => $num($day['rain_mm'] ?? null),
            'wind_max' => $num($day['wind_max'] ?? null),
            'condition' => (string)($day['condition'] ?? 'unknown'),
        ];
    }
    return $out;
}

/**
 * The glass day-preview panel under the strip: selected day's weather stat
 * pills, one-line spray verdict, and that day's scheduled items. $options:
 * today_open (int: open checklist items below, for today's rest-day rule),
 * humidity (float|null: current humidity, today only).
 */
function vayuma_td_preview(array $s, string $date, array $options = []): string
{
    $lang = $s['lang'];
    $h = 'vayuma_td_h';
    $today = $s['today'];
    $label = $date === $today
        ? vayuma_td_tr('td_today', $lang) . ' · ' . vayuma_td_date_label($date, $lang, true)
        : vayuma_td_date_label($date, $lang, true);
    $day = null;
    foreach ((array)($s['weather']['wx']['days'] ?? []) as $d) {
        if (is_array($d) && (string)($d['date'] ?? '') === $date) {
            $day = $d;
            break;
        }
    }
    $num = static fn($v, int $d = 0): string => vayuma_aip_num($v, $d);
    $thr = $s['weather']['thresholds'] ?? ['wind' => 15, 'rain' => 60];

    $html = '<div class="td-preview td-glass" data-td-preview data-td-preview-date="' . $h($date) . '" aria-live="polite">';
    $html .= '<div class="td-preview__head"><h3 class="td-preview__title">' . $h($label) . '</h3>'
        . '<a class="td-preview__open" href="calendar.php?view=day&amp;date=' . $h($date) . '">' . $h(vayuma_td_tr('td_pv_open', $lang)) . '</a></div>';

    if ($day) {
        $verdict = vayuma_td_spray_note($day, $thr, $lang);
        $hum = $options['humidity'] ?? null;
        $html .= '<div class="td-preview__stats tnum">'
            . '<span class="td-stat-pill td-glass--soft">' . vayuma_td_icon('thermo', 14) . '<span class="td-stat-pill__body"><small>' . $h(vayuma_td_tr('td_pv_range', $lang)) . '</small><b>' . $h($num($day['t_max'] ?? null) . '° / ' . $num($day['t_min'] ?? null) . '°') . '</b></span></span>'
            . '<span class="td-stat-pill td-glass--soft">' . vayuma_td_icon('drop', 14) . '<span class="td-stat-pill__body"><small>' . $h(vayuma_td_tr('td_wx_rain', $lang)) . '</small><b>' . $h($num($day['rain_prob'] ?? null) . '% · ' . $num($day['rain_mm'] ?? null, 1) . ' mm') . '</b></span></span>'
            . '<span class="td-stat-pill td-glass--soft">' . vayuma_td_icon('wind', 14) . '<span class="td-stat-pill__body"><small>' . $h(vayuma_td_tr('td_wx_wind', $lang)) . '</small><b>' . $h($num($day['wind_max'] ?? null) . ' km/h') . '</b></span></span>'
            . '<span class="td-stat-pill td-glass--soft">' . vayuma_td_icon('humidity', 14) . '<span class="td-stat-pill__body"><small>' . $h(vayuma_td_tr('td_wx_humidity', $lang)) . '</small><b>' . $h($hum !== null ? $num($hum) . '%' : '—') . '</b></span></span>'
            . '</div>';
        $html .= '<p class="td-preview__spray is-' . $h($verdict['tone']) . '">' . vayuma_td_icon('spray', 15) . '<span>' . $h($verdict['line']) . '</span></p>';
    } else {
        $html .= '<p class="td-preview__empty">' . $h(vayuma_td_tr('td_pv_no_wx', $lang)) . '</p>';
    }

    $events = [];
    foreach ((array)($s['events'] ?? []) as $e) {
        if (($e['date'] ?? '') === $date) $events[] = $e;
    }
    usort($events, static fn($a, $b) => [($a['time'] ?? '99:99'), ($a['id'] ?? 0)] <=> [($b['time'] ?? '99:99'), ($b['id'] ?? 0)]);
    $farm = [];
    foreach ((array)($s['farm'] ?? []) as $f) {
        if (($f['date'] ?? '') === $date) $farm[] = $f;
    }
    $items = array_merge($events, $farm);
    $todayOpen = max(0, (int)($options['today_open'] ?? 0));
    $quickAdd = '<a class="td-preview__quickadd" href="calendar.php?view=day&amp;date=' . $h($date) . '">' . $h(vayuma_td_tr('td_pv_quickadd', $lang)) . '</a>';
    if (!$items) {
        // "Rest day" only when genuinely free: scheduled items AND (for today)
        // the checklist below must both be clear.
        if ($date !== $today || $todayOpen === 0) {
            $html .= '<p class="td-preview__rest">' . $h(vayuma_td_tr('td_pv_rest', $lang)) . '</p>';
        } else {
            $html .= '<p class="td-preview__checklist">' . $h(vayuma_td_tr('td_pv_checklist', $lang, $todayOpen)) . '</p>';
        }
        $html .= '<p class="td-preview__add">' . $quickAdd . '</p>';
    } else {
        $html .= '<p class="td-preview__tasks-h">' . $h(vayuma_td_tr('td_pv_tasks', $lang)) . '</p><ul class="td-preview__tasks">';
        foreach (array_slice($items, 0, 4) as $item) {
            $isEvent = isset($item['is_completed']) || array_key_exists('done', $item);
            $title = (string)($item['title'] ?? '');
            $meta = $isEvent ? (string)($item['time'] ?? '') : (string)($item['category'] ?? '');
            $done = !empty($item['done']) || (($item['status'] ?? '') === 'completed');
            $html .= '<li class="td-preview__task' . ($done ? ' is-done' : '') . '"><span class="td-preview__dot" aria-hidden="true"></span>'
                . '<span class="td-preview__task-title">' . $h($title) . '</span>'
                . ($meta !== '' ? '<span class="td-preview__task-meta tnum">' . $h($meta) . '</span>' : '') . '</li>';
        }
        $html .= '</ul>';
        if (count($items) > 4) {
            $html .= '<p class="td-preview__more"><a href="calendar.php?view=day&amp;date=' . $h($date) . '">' . $h(vayuma_td_tr('td_pv_more', $lang, count($items) - 4)) . '</a></p>';
        }
        if ($date === $today && $todayOpen > 0) {
            $html .= '<p class="td-preview__checklist">' . $h(vayuma_td_tr('td_pv_checklist', $lang, $todayOpen)) . '</p>';
        }
        $html .= '<p class="td-preview__add">' . $quickAdd . '</p>';
    }
    return $html . '</div>';
}

/**
 * Everything the dashboard needs, without any network wait: strip dates and
 * counts, events for the strip range, places, and cached/normals weather.
 */
function vayuma_td_hub_state($conn, int $userId, ?string $lang = null, array $options = []): array
{
    $lang = vayuma_td_lang($lang);
    $now = vayuma_td_now($options['now'] ?? null);
    $today = $now->format('Y-m-d');
    $dates = vayuma_td_strip_dates($today);
    $from = $dates[0];
    $to = end($dates);
    $events = vayuma_td_events_range($conn, $userId, $from, $to);
    $farm = vayuma_td_farm_tasks($conn, $userId, $from, $to);
    $locs = vayuma_td_locations($conn, $userId, $lang);
    $weather = vayuma_td_weather($conn, $userId, null, $lang, ['locations' => $locs, 'network' => false, 'now' => $now->format('Y-m-d H:i')]);
    return [
        'lang' => $lang,
        'today' => $today,
        'now' => $now->format('Y-m-d H:i'),
        'dates' => $dates,
        'events' => $events['events'],
        'events_ok' => $events['ok'],
        'events_error' => $events['error'] ?? null,
        'farm' => $farm,
        'counts' => vayuma_td_counts($events['events'], $farm),
        'locations' => $locs,
        'weather' => $weather,
        'csrf' => (string)($options['csrf'] ?? ($_SESSION['vayuma_csrf_token'] ?? '')),
    ];
}

/** The whole hub: Bento 2-column Row 2 (Today's Schedule & Tasks 6 cols | Weather & Spray Advisory 6 cols) + the two drawers. */
function vayuma_td_render_hub(array $s, array $options = []): string
{
    $lang = $s['lang'];
    $tr = static fn(string $k, ...$a): string => vayuma_td_h(vayuma_td_tr($k, $lang, ...$a));
    $names = vayuma_td_names($lang);
    $active = $s['weather']['location']['id'];
    $scheduleHtml = (string)($options['schedule_html'] ?? '');

    // Strict live dashboard: the caller passes ['wx' => ?array, 'coords' => array].
    // Seasonal normals are never displayed anywhere: the day preview and the
    // browser forecast say "no forecast yet" instead of dummy figures.
    $live = $options['live'] ?? null;
    $strictLive = is_array($live) && isset($live['coords']) && is_array($live['coords']);
    if ($strictLive && (string)($s['weather']['wx']['source'] ?? '') === 'regional_fallback') {
        $s['weather']['wx']['days'] = [];
    }

    $boot = [
        'today' => $s['today'], 'lang' => $lang,
        'range' => ['from' => $s['dates'][0], 'to' => end($s['dates'])],
        'events' => $s['events'], 'farm' => $s['farm'], 'eventsOk' => $s['events_ok'], 'eventsError' => $s['events_error'],
        'locations' => vayuma_td_locations_client($s['locations'], $lang), 'primary' => $s['locations']['primary'],
        'active' => $active, 'savedOk' => $s['locations']['saved_ok'], 'savedError' => $s['locations']['saved_error'],
        'maxLocations' => VAYUMA_TD_MAX_LOCATIONS, 'categories' => VAYUMA_TD_CATEGORIES,
        'names' => $names, 'i18n' => vayuma_td_client_strings($lang),
        // Day preview: slim per-day numbers, spray limits, open checklist count.
        'forecast' => vayuma_td_forecast_client($s['weather']['wx']['days'] ?? []),
        'thresholds' => $s['weather']['thresholds'] ?? ['wind' => 15, 'rain' => 60, 'hot' => 32, 'cold' => 10],
        'todayOpen' => max(0, (int)($options['today_open'] ?? 0)),
        'humidity' => $s['weather']['wx']['current']['humidity_pct'] ?? null,
    ];
    $boot['wxScenes'] = [];
    foreach (['clear', 'partly', 'partly_cloudy', 'cloudy', 'fog', 'drizzle', 'showers', 'rain', 'heavy_rain', 'thunder', 'unknown', 'seasonal'] as $wxKey) {
        $boot['wxScenes'][$wxKey] = vayuma_td_wx_scene($wxKey, 26);
    }
    $previewTodayOpen = (int)$boot['todayOpen'];
    $previewHumidity = is_numeric($boot['humidity']) ? (float)$boot['humidity'] : null;

    $html = '<section class="td-hub' . ($scheduleHtml !== '' ? ' td-hub--bento' : '') . '" data-td-hub data-csrf="' . vayuma_td_h($s['csrf']) . '" aria-label="' . $tr('td_hub_label') . '">';

    if ($scheduleHtml !== '') {
        $html .= '<div class="td-hub__bento-row"><div class="td-schedule-card td-glass" id="today-tasks">';
    }

    // 1. Date strip (7-day horizontal strip without list bullets/numbering).
    $html .= '<div class="td-strip"><div class="td-strip__head">'
        . '<div class="td-strip__title-group">'
        . '<h2 class="td-strip__heading">' . vayuma_td_icon('calendar', 18) . '<span>' . vayuma_td_h($options['schedule_title'] ?? vayuma_td_tr('td_hub_label', $lang)) . '</span></h2>'
        . '<p class="td-strip__today"><span>' . $tr('td_today') . ' ·</span> <strong>' . vayuma_td_h(vayuma_td_date_label($s['today'], $lang, true, true)) . '</strong></p>'
        . '</div>'
        . '<button type="button" class="td-btn td-btn--ghost td-btn--sm" data-td-open-cal="' . vayuma_td_h($s['today']) . '">' . vayuma_td_icon('calendar', 15) . '<span>' . $tr('td_open_calendar') . '</span></button>'
        . '</div><div class="td-strip__days" role="list" aria-label="' . $tr('td_strip_label') . '">';
    foreach ($s['dates'] as $date) {
        $count = (int)($s['counts'][$date] ?? 0);
        $d = new DateTimeImmutable($date, new DateTimeZone(VAYUMA_TD_TZ));
        $isToday = $date === $s['today'];
        $aria = ($isToday ? vayuma_td_tr('td_today', $lang) . ', ' : '') . vayuma_td_date_label($date, $lang, true)
            . ($count ? ', ' . ($count === 1 ? vayuma_td_tr('td_events_one', $lang) : vayuma_td_tr('td_events_n', $lang, $count)) : '');
        $html .= '<div class="td-strip__item" role="listitem"><a class="td-date' . ($isToday ? ' is-today is-selected' : '') . ($date < $s['today'] ? ' is-past' : '') . '" href="calendar.php?view=day&amp;date=' . vayuma_td_h($date) . '" data-td-date="' . vayuma_td_h($date) . '"'
            . ($isToday ? ' aria-current="date"' : '') . ' aria-label="' . vayuma_td_h($aria) . '">'
            . '<span class="td-date__dow">' . vayuma_td_h($names['dow'][(int)$d->format('N') - 1]) . '</span>'
            . '<span class="td-date__num tnum">' . $d->format('j') . '</span>'
            . '<span class="td-date__dots" data-td-dots>' . str_repeat('<i></i>', min(3, $count)) . '</span></a></div>';
    }
    $html .= '</div></div>';

    // 1b. Glass day preview: selected day's weather, spray verdict, tasks.
    $html .= vayuma_td_preview($s, $s['today'], ['today_open' => $previewTodayOpen, 'humidity' => $previewHumidity]);

    if ($scheduleHtml !== '') {
        $html .= '<div class="td-schedule-card__tasks">' . $scheduleHtml . '</div></div>';
    }

    // 2. Weather & Spray Advisory widget.
    if ($strictLive) {
        // Compact strict-live card for the registered farm: temperature +
        // icon + label, Rain / Humidity / Wind, spray note only when
        // relevant. No places toolbar — this card is the farm's own sky.
        if (!function_exists('vayuma_livewx_render_card')) {
            $liveLib = __DIR__ . '/farm_weather_live.php';
            if (is_file($liveLib)) require_once $liveLib;
        }
        $wxVerdict = (string)($options['wx_verdict'] ?? '');
        $liveFarmId = (int)($live['farm_id'] ?? 0);
        $liveCard = function_exists('vayuma_livewx_render_card')
            ? vayuma_livewx_render_card(is_array($live['wx'] ?? null) ? $live['wx'] : null, $live['coords'], $lang, [
                'spray' => $wxVerdict === '',
                'location_href' => $liveFarmId > 0 ? 'farm_edit.php?id=' . $liveFarmId . '#location' : '',
            ])
            : '';
        $html .= '<div class="td-wx td-glass td-wx--live"><div class="td-wx__head"><h2 class="td-wx__title">' . vayuma_td_icon('partly_cloudy', 18) . '<span>' . $tr('td_wx_title') . '</span></h2></div>'
            . '<div class="td-wx__body" data-td-wx-body aria-live="polite" aria-busy="false">' . $liveCard . $wxVerdict . '</div></div>';
    } else {
        // Unified header bar (title + compact location chips + icon-only refresh + manage) + body.
        $html .= '<div class="td-wx td-glass"><div class="td-wx__head"><h2 class="td-wx__title">' . vayuma_td_icon('partly_cloudy', 18) . '<span>' . $tr('td_wx_title') . '</span></h2>'
            . '<div class="td-wx__toolbar">'
            . '<div class="td-locs" role="group" aria-label="' . $tr('td_wx_locations') . '" data-td-locs>';
        foreach ($s['locations']['items'] as $loc) $html .= vayuma_td_render_chip($loc, $loc['id'] === $active, $lang);
        $html .= '<button type="button" class="td-loc td-loc--add" data-td-loc-add>' . vayuma_td_icon('plus', 14) . '<span>' . $tr('td_loc_add') . '</span></button></div>'
            . '<div class="td-wx__actions">'
            . '<button type="button" class="td-icon-btn td-wx__icon-action" data-td-refresh title="' . $tr('td_wx_refresh') . '" aria-label="' . $tr('td_wx_refresh') . '">' . vayuma_td_icon('refresh', 15) . '</button>'
            . '<button type="button" class="td-icon-btn td-wx__icon-action" data-td-loc-manage title="' . $tr('td_loc_manage') . '" aria-label="' . $tr('td_loc_manage') . '">' . vayuma_td_icon('gear', 15) . '</button>'
            . '</div></div></div>'
            . '<div class="td-wx__body" data-td-wx-body aria-live="polite" aria-busy="false">' . vayuma_td_render_weather($s['weather']) . '</div></div>';
    }

    if ($scheduleHtml !== '') {
        $html .= '</div>';
    }

    // 3. Calendar drawer.
    $catOptions = '';
    foreach (VAYUMA_TD_CATEGORIES as $cat) $catOptions .= '<option value="' . $cat . '"' . ($cat === 'general' ? ' selected' : '') . '>' . $tr('td_cat_' . $cat) . '</option>';
    $html .= '<div class="td-sheet" id="td-cal" role="dialog" aria-modal="true" aria-labelledby="td-cal-h" hidden data-td-sheet="cal">'
        . '<div class="td-sheet__backdrop" data-td-close></div><div class="td-sheet__panel" tabindex="-1">'
        . '<header class="td-sheet__head"><h2 id="td-cal-h">' . vayuma_td_icon('calendar', 18) . '<span>' . $tr('td_cal_title') . '</span></h2>'
        . '<button type="button" class="td-icon-btn" data-td-close aria-label="' . $tr('td_close') . '">' . vayuma_td_icon('close', 18) . '</button></header>'
        . '<div class="td-sheet__body">'
        . '<div class="td-cal__nav"><button type="button" class="td-icon-btn" data-td-month="-1" aria-label="' . $tr('td_prev_month') . '">' . vayuma_td_icon('left', 18) . '</button>'
        . '<p class="td-cal__month" data-td-month-label aria-live="polite"></p>'
        . '<button type="button" class="td-icon-btn" data-td-month="1" aria-label="' . $tr('td_next_month') . '">' . vayuma_td_icon('right', 18) . '</button>'
        . '<button type="button" class="td-btn td-btn--ghost td-btn--sm" data-td-go-today>' . $tr('td_go_today') . '</button></div>'
        . '<div class="td-cal__grid" role="grid" data-td-grid></div>'
        . '<section class="td-cal__day" aria-labelledby="td-day-h"><div class="td-cal__day-head"><h3 id="td-day-h" data-td-day-title></h3>'
        . '<button type="button" class="td-btn td-btn--primary td-btn--sm" data-td-add-toggle aria-expanded="false" aria-controls="td-ev-form">' . vayuma_td_icon('plus', 15) . '<span>' . $tr('td_add_event') . '</span></button></div>'
        . '<form class="td-form" id="td-ev-form" data-td-ev-form hidden novalidate><p class="td-form__title">' . $tr('td_ev_new') . '</p>'
        . '<label class="td-field td-field--wide"><span>' . $tr('td_ev_title') . '</span><input name="title" maxlength="120" required autocomplete="off" placeholder="' . $tr('td_ev_title_ph') . '"></label>'
        . '<label class="td-field"><span>' . $tr('td_ev_date') . '</span><input type="date" name="event_date" required></label>'
        . '<label class="td-field"><span>' . $tr('td_ev_time') . ' <small>(' . $tr('td_optional') . ')</small></span><input type="time" name="event_time" step="60"></label>'
        . '<label class="td-field"><span>' . $tr('td_ev_category') . '</span><select name="category">' . $catOptions . '</select></label>'
        . '<label class="td-field"><span>' . $tr('td_ev_location') . ' <small>(' . $tr('td_optional') . ')</small></span><input name="location_label" maxlength="120" autocomplete="off" placeholder="' . $tr('td_ev_location_ph') . '"></label>'
        . '<label class="td-field td-field--wide"><span>' . $tr('td_ev_notes') . ' <small>(' . $tr('td_optional') . ')</small></span><textarea name="notes" rows="2" maxlength="1000"></textarea></label>'
        . '<p class="td-form__error" data-td-form-error role="alert" hidden></p>'
        . '<div class="td-form__actions"><button type="button" class="td-btn td-btn--ghost" data-td-add-cancel>' . $tr('td_cancel') . '</button><button type="submit" class="td-btn td-btn--primary">' . $tr('td_ev_save') . '</button></div></form>'
        . '<div class="td-cal__list" data-td-day-list aria-live="polite"></div></section>'
        . '</div></div></div>';

    // 4. Weather places drawer.
    $countyOptions = '<option value="">' . $tr('td_loc_choose') . '</option>';
    foreach (vayuma_kenya_counties_static() as $county) $countyOptions .= '<option value="' . vayuma_td_h($county) . '">' . vayuma_td_h($county) . '</option>';
    $html .= '<div class="td-sheet" id="td-locs" role="dialog" aria-modal="true" aria-labelledby="td-locs-h" hidden data-td-sheet="locs">'
        . '<div class="td-sheet__backdrop" data-td-close></div><div class="td-sheet__panel" tabindex="-1">'
        . '<header class="td-sheet__head"><h2 id="td-locs-h">' . vayuma_td_icon('pin', 18) . '<span>' . $tr('td_loc_title') . '</span></h2>'
        . '<button type="button" class="td-icon-btn" data-td-close aria-label="' . $tr('td_close') . '">' . vayuma_td_icon('close', 18) . '</button></header>'
        . '<div class="td-sheet__body"><p class="td-sheet__intro">' . $tr('td_loc_intro', VAYUMA_TD_MAX_LOCATIONS) . '</p>'
        . '<ul class="td-loclist" data-td-loclist></ul>'
        // One tap: device location saves itself (no name) and opens first.
        . '<div class="td-here"><button type="button" class="td-btn td-btn--primary td-here__btn" data-td-gps>' . vayuma_td_icon('pin', 16) . '<span>' . $tr('td_loc_gps') . '</span></button>'
        . '<p class="td-form__hint" data-td-gps-status role="status">' . $tr('td_loc_gps_hint') . '</p></div>'
        . '<p class="td-or"><span>' . $tr('td_loc_or') . '</span></p>'
        . '<form class="td-form" data-td-loc-form novalidate><p class="td-form__title" id="td-loc-add-h">' . $tr('td_loc_add') . '</p>'
        . '<label class="td-field td-field--wide"><span>' . $tr('td_loc_label') . '</span><input name="label" maxlength="60" required autocomplete="off" placeholder="' . $tr('td_loc_label_ph') . '"></label>'
        . '<label class="td-field"><span>' . $tr('td_loc_county') . '</span><select name="county" data-td-county>' . $countyOptions . '</select></label>'
        . '<label class="td-field"><span>' . $tr('td_loc_subcounty') . ' <small>(' . $tr('td_optional') . ')</small></span><select name="subcounty" data-td-subcounty disabled><option value="">' . $tr('td_loc_choose') . '</option></select></label>'
        . '<label class="td-field"><span>' . $tr('td_loc_ward') . ' <small>(' . $tr('td_optional') . ')</small></span><select name="ward" data-td-ward disabled><option value="">' . $tr('td_loc_choose') . '</option></select></label>'
        . '<input type="hidden" name="latitude" value=""><input type="hidden" name="longitude" value="">'
        . '<p class="td-form__error" data-td-form-error role="alert" hidden></p>'
        . '<div class="td-form__actions"><button type="submit" class="td-btn td-btn--primary">' . vayuma_td_icon('plus', 15) . '<span>' . $tr('td_loc_save') . '</span></button></div></form>'
        . '</div></div></div>';

    $html .= '<p class="td-toast" data-td-toast role="status" aria-live="polite" hidden></p>';
    $html .= '<script type="application/json" data-td-boot>' . json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) . '</script>';
    return $html . '</section>';
}

/** Localised API error message for an error code. */
function vayuma_td_error_message(string $code, ?string $lang = null): string
{
    $map = ['migrate' => 'td_err_migrate', 'notfound' => 'td_err_notfound', 'session' => 'td_err_session', 'limit' => 'td_err_limit'];
    return vayuma_td_tr($map[$code] ?? 'td_err_generic', $lang);
}
