<?php
/**
 * VAYUMA — Dashboard "Today" hub: date strip + calendar drawer, weather places,
 * forecast and "How to read this weather" (CLI only, no network, no database).
 *
 *   php tests/today_hub_tests.php
 *
 * Covers Nairobi dates and the strip, event and place validation against the
 * IEBC catalogue, place-name lookups (injected), the reading rules (wind over
 * 15 km/h is flagged), en/sw rendering and escaping, event/place CRUD
 * ownership through an in-memory connection (incl. the missing-table path),
 * the hourly normaliser, the migration, API guards and dashboard wiring.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }

$appRoot = dirname(__DIR__);
date_default_timezone_set('UTC'); // prove the hub does not depend on the server zone
if (session_status() !== PHP_SESSION_ACTIVE) { $_SESSION = []; }
require_once $appRoot . '/lib/today_hub.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $name\n"; }
    else { $fail++; echo "  FAIL  $name\n"; }
}
$src = static fn(string $f): string => (string)file_get_contents(dirname(__DIR__) . '/' . $f);

/* ------------------------------------------------ in-memory connection */
final class TdFakeResult {
    public function __construct(private array $rows) {}
    public function fetch_all($mode = null): array { return $this->rows; }
    public function fetch_assoc(): ?array { return $this->rows[0] ?? null; }
}
final class TdFakeStmt {
    private array $refs = [];
    public int $affected_rows = 0;
    private ?TdFakeResult $result = null;
    public function __construct(private TdFakeConn $c, private string $sql) {}
    public function bind_param(string $types, &...$vars): bool { $this->refs = &$vars; return true; }
    public function execute(): bool {
        $v = [];
        foreach ($this->refs as $r) $v[] = $r;
        [$this->result, $this->affected_rows] = $this->c->run($this->sql, $v);
        return true;
    }
    public function get_result(): TdFakeResult { return $this->result ?? new TdFakeResult([]); }
    public function close(): bool { return true; }
}
final class TdFakeConn {
    public array $events = [];
    public array $places = [];
    public int $insert_id = 0;
    public int $errno = 0;
    public bool $missing = false;
    private int $seq = 100;
    public function prepare(string $sql) {
        if ($this->missing && preg_match('/user_(calendar_events|weather_locations)/', $sql)) {
            throw new mysqli_sql_exception("Table 'vayuma.user_calendar_events' doesn't exist", 1146);
        }
        return new TdFakeStmt($this, preg_replace('/\s+/', ' ', $sql));
    }
    public function begin_transaction(): bool { return true; }
    public function commit(): bool { return true; }
    public function rollback(): bool { return true; }
    public function run(string $sql, array $v): array {
        $none = [null, 0];
        if (str_starts_with($sql, 'SELECT COUNT(*) AS n FROM user_calendar_events')) {
            return [new TdFakeResult([['n' => count(array_filter($this->events, fn($e) => $e['user_id'] === $v[0]))]]), 0];
        }
        if (str_starts_with($sql, 'INSERT INTO user_calendar_events')) {
            $this->insert_id = ++$this->seq;
            $this->events[$this->insert_id] = ['id' => $this->insert_id, 'user_id' => $v[0], 'title' => $v[1], 'event_date' => $v[2],
                'event_time' => $v[3], 'category' => $v[4], 'location_label' => $v[5], 'notes' => $v[6], 'is_completed' => 0];
            return [null, 1];
        }
        if (str_starts_with($sql, 'SELECT id, title') && str_contains($sql, 'WHERE id=? AND user_id=?')) {
            $e = $this->events[$v[0]] ?? null;
            return [new TdFakeResult($e && $e['user_id'] === $v[1] ? [$e] : []), 0];
        }
        if (str_starts_with($sql, 'SELECT id, title') && str_contains($sql, 'event_date BETWEEN')) {
            $rows = array_values(array_filter($this->events, fn($e) => $e['user_id'] === $v[0] && $e['event_date'] >= $v[1] && $e['event_date'] <= $v[2]));
            return [new TdFakeResult($rows), 0];
        }
        if (str_starts_with($sql, 'UPDATE user_calendar_events SET is_completed=?')) {
            $e = $this->events[$v[1]] ?? null;
            if (!$e || $e['user_id'] !== $v[2]) return $none;
            $this->events[$v[1]]['is_completed'] = $v[0];
            return [null, 1];
        }
        if (str_starts_with($sql, 'DELETE FROM user_calendar_events')) {
            $e = $this->events[$v[0]] ?? null;
            if (!$e || $e['user_id'] !== $v[1]) return $none;
            unset($this->events[$v[0]]);
            return [null, 1];
        }
        if (str_starts_with($sql, 'SELECT id, label')) {
            $rows = array_values(array_filter($this->places, fn($p) => $p['user_id'] === $v[0]));
            usort($rows, fn($a, $b) => [$a['sort_order'], $a['id']] <=> [$b['sort_order'], $b['id']]);
            return [new TdFakeResult($rows), 0];
        }
        if (str_starts_with($sql, 'INSERT INTO user_weather_locations')) {
            $this->insert_id = ++$this->seq;
            $this->places[$this->insert_id] = ['id' => $this->insert_id, 'user_id' => $v[0], 'label' => $v[1], 'county' => $v[2], 'subcounty' => $v[3],
                'ward' => $v[4], 'latitude' => $v[5], 'longitude' => $v[6], 'coord_source' => $v[7], 'is_primary' => 0, 'sort_order' => $v[8]];
            return [null, 1];
        }
        if (str_starts_with($sql, 'UPDATE user_weather_locations SET label=?')) {
            $p = $this->places[$v[4]] ?? null;
            if (!$p || $p['user_id'] !== $v[5]) return $none;
            $this->places[$v[4]] = ['label' => $v[0], 'county' => $v[1], 'subcounty' => null, 'ward' => null, 'latitude' => $v[2], 'longitude' => $v[3]] + $p;
            return [null, 1];
        }
        if (str_starts_with($sql, 'SELECT id FROM user_weather_locations')) {
            $p = $this->places[$v[0]] ?? null;
            return [new TdFakeResult($p && $p['user_id'] === $v[1] ? [['id' => $p['id']]] : []), 0];
        }
        if (str_starts_with($sql, 'UPDATE user_weather_locations SET is_primary=0')) {
            foreach ($this->places as &$p) if ($p['user_id'] === $v[0]) $p['is_primary'] = 0;
            unset($p);
            return [null, 1];
        }
        if (str_starts_with($sql, 'UPDATE user_weather_locations SET is_primary=1')) {
            if (($this->places[$v[0]]['user_id'] ?? null) !== $v[1]) return $none;
            $this->places[$v[0]]['is_primary'] = 1;
            return [null, 1];
        }
        if (str_starts_with($sql, 'DELETE FROM user_weather_locations')) {
            $p = $this->places[$v[0]] ?? null;
            if (!$p || $p['user_id'] !== $v[1]) return $none;
            unset($this->places[$v[0]]);
            return [null, 1];
        }
        throw new RuntimeException('Unexpected SQL in test: ' . $sql);
    }
}

echo "== Part A: Nairobi dates + strip ==\n";
check('timezone constant is Africa/Nairobi', VAYUMA_TD_TZ === 'Africa/Nairobi');
$nowN = vayuma_td_now();
check('"now" is in Nairobi even when the server runs UTC', $nowN->getTimezone()->getName() === 'Africa/Nairobi'
    && $nowN->format('Y-m-d H') === (new DateTime('now', new DateTimeZone('Africa/Nairobi')))->format('Y-m-d H'));
$late = (new DateTimeImmutable('2026-11-30 22:30', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Africa/Nairobi'));
check('22:30 UTC on 30 Nov is already 1 Dec in Nairobi', $late->format('Y-m-d') === '2026-12-01');
$strip = vayuma_td_strip_dates('2026-12-03'); // a Thursday
check('strip starts on the Monday of the week', $strip[0] === '2026-11-30');
check('strip covers the current 7-day week', count($strip) === VAYUMA_TD_STRIP_DAYS && end($strip) === '2026-12-06');
check('strip includes today', in_array('2026-12-03', $strip, true));
check('Monday strip starts on itself', vayuma_td_strip_dates('2026-11-30')[0] === '2026-11-30');
check('Sunday strip starts 6 days back', vayuma_td_strip_dates('2026-12-06')[0] === '2026-11-30');
check('valid date check', vayuma_td_valid_date('2028-02-29') && !vayuma_td_valid_date('2026-02-29') && !vayuma_td_valid_date('2026-1-5') && !vayuma_td_valid_date(['x']));
check('English and Kiswahili date labels', vayuma_td_date_label('2026-12-03', 'en') === 'Thu 3 Dec'
    && vayuma_td_date_label('2026-12-03', 'sw', true) === 'Alhamisi, 3 Desemba');

echo "\n== Part B: event validation ==\n";
$today = '2026-11-30';
$ok = vayuma_td_event_input(['title' => "  Top-dress\tmaize  ", 'event_date' => '2026-12-03', 'event_time' => '07:30', 'category' => 'fertilising',
    'location_label' => 'Lower plot', 'notes' => "Bring CAN\r\n\r\n\r\n\r\n2 bags"], $today);
check('valid event accepted', $ok['ok'] && $ok['data']['title'] === 'Top-dress maize' && $ok['data']['event_time'] === '07:30:00');
check('notes keep at most one blank line', $ok['data']['notes'] === "Bring CAN\n\n2 bags");
$min = vayuma_td_event_input(['title' => 'Co-op meeting', 'event_date' => '2026-12-01'], $today);
check('time, place and notes are optional; category defaults to general', $min['ok'] && $min['data']['event_time'] === null
    && $min['data']['category'] === 'general' && $min['data']['location_label'] === null && $min['data']['notes'] === null);
check('missing title rejected', vayuma_td_event_input(['title' => '  ', 'event_date' => '2026-12-01'], $today)['errors']['title'] === 'td_err_title');
check('title over 120 characters rejected', isset(vayuma_td_event_input(['title' => str_repeat('a', 121), 'event_date' => '2026-12-01'], $today)['errors']['title']));
check('impossible date rejected', vayuma_td_event_input(['title' => 'x', 'event_date' => '2026-02-30'], $today)['errors']['event_date'] === 'td_err_date');
check('far-future date rejected', isset(vayuma_td_event_input(['title' => 'x', 'event_date' => '2031-01-01'], $today)['errors']['event_date']));
check('bad time rejected', vayuma_td_event_input(['title' => 'x', 'event_date' => '2026-12-01', 'event_time' => '25:00'], $today)['errors']['event_time'] === 'td_err_time');
check('unknown category rejected', vayuma_td_event_input(['title' => 'x', 'event_date' => '2026-12-01', 'category' => 'party'], $today)['errors']['category'] === 'td_err_category');
check('notes over 1000 characters rejected', isset(vayuma_td_event_input(['title' => 'x', 'event_date' => '2026-12-01', 'notes' => str_repeat('n', 1001)], $today)['errors']['notes']));
check('array input is rejected without warnings', !vayuma_td_event_input(['title' => ['x'], 'event_date' => ['y'], 'event_time' => ['z'], 'category' => ['q']], $today)['ok']
    && !vayuma_td_location_input(['label' => 'x', 'county' => ['Nyeri'], 'latitude' => ['1']])['ok']);
check('client shape trims seconds and maps done', vayuma_td_event_client(['id' => '7', 'title' => 'T', 'event_date' => '2026-12-01', 'event_time' => '07:30:00',
    'category' => 'harvest', 'location_label' => null, 'notes' => null, 'is_completed' => '1']) === ['id' => 7, 'title' => 'T', 'date' => '2026-12-01',
    'time' => '07:30', 'category' => 'harvest', 'location' => null, 'notes' => null, 'done' => true]);

echo "\n== Part C: place validation (IEBC catalogue) ==\n";
$p = vayuma_td_location_input(['label' => 'Port plot', 'county' => 'mombasa', 'subcounty' => 'changamwe', 'ward' => 'port reitz']);
check('county / sub-county / ward canonicalised from the catalogue', $p['ok'] && $p['data']['county'] === 'Mombasa' && $p['data']['subcounty'] === 'Changamwe' && $p['data']['ward'] === 'Port Reitz');
check("Murang'a matches any spelling", vayuma_td_county('Muranga') === "Murang'a" && vayuma_td_county("murang'a") === "Murang'a");
check('unknown county rejected', vayuma_td_location_input(['label' => 'x', 'county' => 'Atlantis'])['errors']['county'] === 'td_err_county');
check('sub-county from another county rejected', vayuma_td_location_input(['label' => 'x', 'county' => 'Nyeri', 'subcounty' => 'Changamwe'])['errors']['subcounty'] === 'td_err_subcounty');
check('ward from another sub-county rejected', vayuma_td_location_input(['label' => 'x', 'county' => 'Mombasa', 'subcounty' => 'Changamwe', 'ward' => 'Bamburi'])['errors']['ward'] === 'td_err_ward');
check('ward without a sub-county rejected', isset(vayuma_td_location_input(['label' => 'x', 'county' => 'Mombasa', 'ward' => 'Bamburi'])['errors']['ward']));
check('name required', vayuma_td_location_input(['county' => 'Nyeri'])['errors']['label'] === 'td_err_label');
check('no county and no device location rejected', vayuma_td_location_input(['label' => 'x'])['errors']['county'] === 'td_err_county');
check('device location outside Kenya rejected', vayuma_td_location_input(['label' => 'x', 'latitude' => '51.5', 'longitude' => '-0.12'])['errors']['latitude'] === 'td_err_coords');
$g = vayuma_td_location_input(['label' => 'Shamba', 'latitude' => '-0.4201', 'longitude' => '36.9476']);
check('device location inside Kenya fills the county', $g['ok'] && $g['data']['county'] === 'Nyeri' && $g['data']['lat'] === -0.4201);
check('place ids: farm or positive integers only', vayuma_td_location_id('farm') === 'farm' && vayuma_td_location_id('12') === '12'
    && vayuma_td_location_id('0') === null && vayuma_td_location_id('1 OR 1=1') === null && vayuma_td_location_id(['x']) === null);

echo "\n== Part D: forecast point ==\n";
$calls = [];
$geo = function (string $name, string $county) use (&$calls) { $calls[] = $name; return $name === 'Port Reitz' ? ['lat' => -4.03, 'lon' => 39.6] : null; };
$pt = vayuma_td_resolve_point($p['data'], $geo);
check('ward lookup is tried first', $pt['source'] === 'ward' && $pt['lat'] === -4.03 && $calls[0] === 'Port Reitz');
$calls = [];
$pt = vayuma_td_resolve_point(['ward' => 'Nowhere', 'subcounty' => 'Changamwe', 'county' => 'Mombasa', 'lat' => null, 'lon' => null],
    fn($n, $c) => $n === 'Changamwe' ? ['lat' => -4.02, 'lon' => 39.63] : null);
check('then the sub-county', $pt['source'] === 'subcounty');
$c = vayuma_county_centroid('Mombasa');
$pt = vayuma_td_resolve_point(['ward' => null, 'subcounty' => null, 'county' => 'Mombasa', 'lat' => null, 'lon' => null], fn() => null);
check('then the county centre (approximate)', $pt['source'] === 'county' && abs($pt['lat'] - (float)$c['lat']) < 1e-6);
check('device location wins without any lookup', vayuma_td_resolve_point($g['data'], function () { throw new Exception('no lookup'); })['source'] === 'gps');
$results = [
    ['name' => 'Kipevu', 'country_code' => 'TZ', 'latitude' => -5.0, 'longitude' => 39.0, 'admin1' => 'Tanga'],
    ['name' => 'Kipevu', 'country_code' => 'KE', 'latitude' => 0.5, 'longitude' => 35.3, 'admin1' => 'Uasin Gishu'],
    ['name' => 'Kipevu', 'country_code' => 'KE', 'latitude' => -4.04, 'longitude' => 39.64, 'admin1' => 'Mombasa'],
];
check('lookup keeps only a Kenyan match in or near the chosen county', vayuma_td_geocode_pick($results, 'Mombasa') === ['lat' => -4.04, 'lon' => 39.64]);
check('lookup refuses far-away namesakes', vayuma_td_geocode_pick(array_slice($results, 0, 2), 'Mombasa') === null);

echo "\n== Part E: how to read this weather ==\n";
$thr = vayuma_td_thresholds(vayuma_aip_defaults(1));
check('default spray limit is 15 km/h', $thr['wind'] == 15.0 && $thr['rain'] === 60);
$tone = static fn(array $items, string $key) => array_values(array_filter($items, fn($i) => $i['key'] === $key))[0];
$dry = ['date' => '2026-12-01', 'condition' => 'clear', 't_max' => 26, 't_min' => 14, 'rain_prob' => 10, 'rain_mm' => 0, 'wind_max' => 9];
$r = vayuma_td_reading($dry, ['wind_kmh' => 8, 'humidity_pct' => 50], $thr, 'en');
check('three readings: rain, wind, temperature', array_column($r, 'key') === ['rain', 'wind', 'temp']);
check('calm dry day: safe to spray', $tone($r, 'wind')['tone'] === 'good');
check('dry day: harvest/drying advice', str_contains(implode(' ', $tone($r, 'temp')['lines']), 'drying'));
$windy = vayuma_td_reading($dry, ['wind_kmh' => 16, 'humidity_pct' => 50], $thr, 'en');
check('wind 16 km/h (> 15) is flagged: do not spray', $tone($windy, 'wind')['tone'] === 'bad' && str_contains($tone($windy, 'wind')['lines'][0], '15 km/h'));
check('wind exactly 15 km/h is not over the limit', $tone(vayuma_td_reading($dry, ['wind_kmh' => 15, 'humidity_pct' => 50], $thr, 'en'), 'wind')['tone'] === 'caution');
check('forecast days judge the daily max wind', $tone(vayuma_td_reading(['wind_max' => 22] + $dry, null, $thr, 'en'), 'wind')['tone'] === 'bad');
check('farmer limit from AI Preferences is respected', $tone(vayuma_td_reading($dry, ['wind_kmh' => 16], ['wind' => 20.0] + $thr, 'en'), 'wind')['tone'] !== 'bad');
$heavy = vayuma_td_reading(['rain_prob' => 90, 'rain_mm' => 25] + $dry, ['wind_kmh' => 5, 'humidity_pct' => 88], $thr, 'en');
check('25 mm: heavy rain (muddy paths, no top-dressing)', $tone($heavy, 'rain')['tone'] === 'bad' && str_contains($tone($heavy, 'rain')['lines'][0], 'mud'));
check('88% humidity: slow drying', str_contains(implode(' ', $tone($heavy, 'temp')['lines']), '88%'));
$wet = vayuma_td_reading(['rain_prob' => 70, 'rain_mm' => 6] + $dry, null, $thr, 'en');
check('70% chance: wet day guidance', $tone($wet, 'rain')['tone'] === 'caution');
$some = vayuma_td_reading(['rain_prob' => 40, 'rain_mm' => 4] + $dry, null, $thr, 'en', 26.0);
check('some rain + 26 mm over 3 days: planting window', $tone($some, 'rain')['tone'] === 'good' && count($tone($some, 'rain')['lines']) === 2);
$hot = vayuma_td_reading(['t_max' => 34, 't_min' => 8] + $dry, null, $thr, 'en');
check('34° hot + 8° cold night both explained', $tone($hot, 'temp')['tone'] === 'bad' && str_contains(implode(' ', $tone($hot, 'temp')['lines']), 'heat stress')
    && str_contains(implode(' ', $tone($hot, 'temp')['lines']), 'Cold night'));
check('missing numbers never throw', count(vayuma_td_reading([], null, $thr, 'en')) === 3);
$sw = vayuma_td_reading($dry, ['wind_kmh' => 16], $thr, 'sw');
check('Kiswahili readings differ from English', $tone($sw, 'wind')['lines'][0] !== $tone($windy, 'wind')['lines'][0]);
check('a stored Sheng preference reads in Kiswahili', $tone(vayuma_td_reading($dry, ['wind_kmh' => 16], $thr, 'sheng'), 'wind')['lines'][0] === $tone($sw, 'wind')['lines'][0]);
check('rain total over three days', vayuma_td_rain3([['rain_mm' => 2], ['rain_mm' => 3.5], ['rain_mm' => null], ['rain_mm' => 9]]) === 5.5 && vayuma_td_rain3([]) === null);

echo "\n== Part F: weather rendering ==\n";
$days = [];
for ($i = 0; $i < 7; $i++) $days[] = ['date' => date('Y-m-d', strtotime("2026-11-30 +$i day")), 'condition' => ['clear', 'rain', 'thunder', 'cloudy', 'clear', 'partly_cloudy', 'drizzle'][$i],
    't_max' => 25 + $i, 't_min' => 13, 'rain_prob' => 10 * $i, 'rain_mm' => $i * 2.5, 'wind_max' => 8 + 2 * $i];
$hours = [];
for ($h = 8; $h < 20; $h++) $hours[] = ['time' => sprintf('2026-11-30T%02d:00', $h), 'temp_c' => 20 + $h / 2, 'rain_prob' => 10, 'rain_mm' => 0, 'wind_kmh' => $h === 14 ? 18 : 9, 'condition' => 'clear'];
$farmItem = ['id' => 'farm', 'kind' => 'farm', 'label' => 'Kamau <Farm> & Sons', 'place' => 'Nyeri', 'precision' => 'county', 'approximate' => true, 'fallback' => false, 'primary' => true,
    'point' => ['lat' => -0.42, 'lon' => 36.95, 'county' => 'Nyeri', 'region_code' => 'central_highlands']];
$state = ['location' => $farmItem, 'locations' => ['items' => [$farmItem], 'primary' => 'farm', 'saved_ok' => true, 'saved_error' => null, 'prefs' => vayuma_aip_defaults(1)],
    'wx' => ['current' => ['temp_c' => 23.4, 'humidity_pct' => 64, 'wind_kmh' => 17, 'condition' => 'partly_cloudy', 'observed_at' => '2026-11-30T09:00'],
        'days' => $days, 'hours' => $hours, 'source' => 'open_meteo_live', 'stale' => false, 'fetched_at' => '2026-11-30 09:05:00'],
    'thresholds' => $thr, 'lang' => 'en', 'now' => '2026-11-30 09:20'];
$html = vayuma_td_render_weather($state);
check('weather card opens a 7-day forecast (details/summary, works without JS)', str_contains($html, '<details class="td-wx__card" data-td-forecast><summary class="td-now">')
    && substr_count($html, 'class="td-fc__day"') === 7);
check('forecast rows show temperature, rain % and mm, wind, condition', str_contains($html, '<b>26°</b>') && str_contains($html, '10% <small>2.5 mm</small>')
    && str_contains($html, '10 <small>km/h</small>') && str_contains($html, 'Rain'));
check('current temperature and stats', str_contains($html, '23<span class="td-deg">°</span>') && str_contains($html, '17 km/h') && str_contains($html, '64%'));
check('first forecast day is labelled Today', str_contains($html, '<span class="td-fc__date">Today</span>'));
check('next hours start at the current hour', str_contains($html, '<span class="td-hour__t">09:00</span>') && !str_contains($html, '<span class="td-hour__t">08:00</span>'));
check('a windy hour (> 15 km/h) is marked', str_contains($html, 'td-hour is-windy'));
check('"How to read this weather" block is present with three cards', str_contains($html, 'How to read this weather') && substr_count($html, 'data-td-read="') >= 3 * 8);
check('wind now 17 km/h → Avoid (spray warning) in today\'s reading', (bool)preg_match('/data-td-read="wind">.*?td-tone--bad/s', explode('class="td-read" open', $html)[1] ?? ''));
check('rules list names the 15 km/h limit', str_contains($html, 'Wind over 15 km/h: do not spray.'));
check('live source line with time', str_contains($html, 'Live · updated 09:05'));
check('approximate county note', str_contains($html, 'Approximate — Nyeri centre'));
check('place label escaped', !str_contains($html, '<Farm>'));
check('numbers use tabular figures', str_contains($html, 'td-now__temp tnum') && str_contains($html, 'td-fc__row tnum'));
$normals = $state;
$normals['wx'] = ['current' => ['temp_c' => null, 'condition' => 'unknown'], 'days' => $days, 'source' => 'regional_fallback', 'stale' => true, 'fetched_at' => null];
$nh = vayuma_td_render_weather($normals);
check('offline: seasonal normals render (no current reading) and ask for a refresh', str_contains($nh, 'Seasonal average') && str_contains($nh, 'data-needs-refresh="1"')
    && str_contains($nh, '25<span class="td-deg">°</span>'));
check('offline normals are marked as an estimate (≈, "Typical high for …"), never "Rain · Now"', str_contains($nh, 'td-approx') && str_contains($nh, '≈')
    && str_contains($nh, 'Typical high for') && !str_contains($nh, 'td-now__cond">Rain<'));
$stale = $state;
$stale['wx']['source'] = 'cached'; $stale['wx']['stale'] = true; $stale['wx']['fetched_at'] = '2026-11-29 18:00:00';
check('stale cache names the day it was saved', str_contains(vayuma_td_render_weather($stale), 'Offline — last saved forecast from Sun 29 Nov 18:00'));
foreach (['sw' => 'Jinsi ya kusoma'] as $l => $needle) {
    $s2 = $state; $s2['lang'] = $l;
    $h2 = vayuma_td_render_weather($s2);
    check("$l weather renders in $l", str_contains($h2, $needle) || !str_contains($h2, 'How to read this weather'));
}

echo "\n== Part G: hub rendering ==\n";
$hubState = ['lang' => 'en', 'today' => '2026-12-03', 'now' => '2026-12-03 09:20', 'dates' => vayuma_td_strip_dates('2026-12-03'),
    'events' => [['id' => 5, 'title' => 'Spray beans', 'date' => '2026-12-03', 'time' => '07:00', 'category' => 'spraying', 'location' => null, 'notes' => null, 'done' => false]],
    'events_ok' => true, 'events_error' => null, 'farm' => [], 'counts' => ['2026-12-03' => 1],
    'locations' => $state['locations'], 'weather' => ['now' => '2026-12-03 09:20'] + $state, 'csrf' => 'tok"en'];
$hub = vayuma_td_render_hub($hubState);
check('strip renders 7 dates', preg_match_all('/class="td-date[ "]/', $hub) === VAYUMA_TD_STRIP_DAYS);
check('today highlighted with aria-current', (bool)preg_match('/class="td-date is-today"[^>]*data-td-date="2026-12-03" aria-current="date"/', $hub));
check('each date links to the day view without JS', str_contains($hub, 'href="calendar.php?view=day&amp;date=2026-12-05"'));
check('strip numbers are tabular', str_contains($hub, 'td-date__num tnum'));
check('dates with items get a dot and a spoken count', str_contains($hub, 'aria-label="Today, Thursday, 3 December, 1 item"') && str_contains($hub, '<i></i>'));
check('calendar drawer is a modal dialog', str_contains($hub, 'id="td-cal" role="dialog" aria-modal="true"'));
foreach (['title', 'event_date', 'event_time', 'location_label', 'category', 'notes'] as $field) {
    check("event form has $field", (bool)preg_match('/name="' . $field . '"/', $hub));
}
check('all eight categories offered', substr_count($hub, '<option value="') >= 8 + 47);
check('CSRF token carried (escaped)', str_contains($hub, 'data-csrf="tok&quot;en"'));
$bootJson = preg_match('/<script type="application\/json" data-td-boot>(.*?)<\/script>/s', $hub, $m) ? json_decode($m[1], true) : null;
check('boot JSON parses', is_array($bootJson) && $bootJson['today'] === '2026-12-03' && count($bootJson['events']) === 1);
check('boot never contains coordinates', !str_contains($m[1] ?? '', '36.95') && !str_contains($m[1] ?? '', '"lat"'));
check('boot JSON cannot close the script tag', !str_contains($m[1] ?? '', '</'));
check('guidance text stays server-side (not duplicated into JS strings)', !isset($bootJson['i18n']['td_wind_high']) && isset($bootJson['i18n']['td_ev_save']));
check('place chips: farm + add', str_contains($hub, 'data-td-loc="farm"') && str_contains($hub, 'data-td-loc-add'));
check('places drawer: county list + IEBC sub-county/ward selects + optional GPS button', str_contains($hub, '<option value="Nyeri">Nyeri</option>')
    && str_contains($hub, 'data-td-subcounty disabled') && str_contains($hub, 'data-td-ward disabled') && str_contains($hub, 'data-td-gps'));
foreach (['sw' => 'Ongeza tukio'] as $l => $needle) {
    $hs = $hubState; $hs['lang'] = $l; $hs['weather']['lang'] = $l;
    $hh = vayuma_td_render_hub($hs);
    check("$l hub renders localised dates and labels", str_contains($hh, $needle) && str_contains($hh, 'Alhamisi, 3 Desemba') && !str_contains($hh, '>Add event<'));
}

echo "\n== Part G2: glass day widget (strip preview + spray verdict) ==\n";
$windy = vayuma_td_spray_note(['wind_max' => 18, 'rain_prob' => 10, 'rain_mm' => 0], $thr, 'en');
check('spray verdict: wind over the limit holds', $windy['tone'] === 'bad' && str_contains($windy['line'], 'wind 18 km/h'));
$rainy = vayuma_td_spray_note(['wind_max' => 8, 'rain_prob' => 70, 'rain_mm' => 1], $thr, 'en');
check('spray verdict: high rain chance holds', $rainy['tone'] === 'bad' && str_contains($rainy['line'], 'rain likely (70%)'));
$calm = vayuma_td_spray_note(['wind_max' => 8, 'rain_prob' => 10, 'rain_mm' => 0], $thr, 'en');
check('spray verdict: calm dry day opens a window', $calm['tone'] === 'good' && str_contains($calm['line'], 'Calm dry window'));
$mmOnly = vayuma_td_spray_note(['wind_max' => 8, 'rain_mm' => 12], $thr, 'en');
check('spray verdict: mm-only rain never invents a % reading', $mmOnly['tone'] === 'caution' && !str_contains($mmOnly['line'], '%'));
$blind = vayuma_td_spray_note([], $thr, 'en');
check('spray verdict: no readings stays unknown, never a window', $blind['tone'] === 'info');
$pvToday = vayuma_td_preview($hubState, '2026-12-03', ['today_open' => 0, 'humidity' => 64]);
check('preview renders pills, spray and that day\'s tasks', str_contains($pvToday, 'data-td-preview-date="2026-12-03"')
    && str_contains($pvToday, '28° / 13°') && str_contains($pvToday, 'Spray beans') && str_contains($pvToday, '07:00')
    && str_contains($pvToday, 'td-preview__spray') && str_contains($pvToday, 'calendar.php?view=day&amp;date=2026-12-03'));
$emptyState = $hubState; $emptyState['events'] = []; $emptyState['farm'] = [];
$pvBusy = vayuma_td_preview($emptyState, '2026-12-03', ['today_open' => 2]);
check('today with open checklist items never says Rest day', str_contains($pvBusy, 'checklist items open below') && !str_contains($pvBusy, 'Rest day'));
$pvFree = vayuma_td_preview($emptyState, '2026-12-04', ['today_open' => 2]);
check('a free future day says Rest day', str_contains($pvFree, 'Rest day'));
check('hub carries the glass cards + selected today + preview boot data', str_contains($hub, 'td-wx td-glass')
    && str_contains($hub, 'td-date is-today is-selected') && str_contains($hub, 'data-td-preview')
    && isset($bootJson['forecast']['2026-12-03']) && ($bootJson['thresholds']['wind'] ?? 0) == 15
    && array_key_exists('todayOpen', $bootJson) && !isset($bootJson['forecast']['2026-12-08']));
$pvNoWx = vayuma_td_preview($emptyState, '2026-12-08', ['today_open' => 0]);
check('a day past the forecast says so honestly', str_contains($pvNoWx, 'No forecast for this day yet'));
$bento = vayuma_td_render_hub($hubState, ['schedule_html' => '<p>tasks</p>', 'today_open' => 3]);
check('bento schedule card is glass and previews inside it', str_contains($bento, 'td-schedule-card td-glass')
    && (int)strpos($bento, 'data-td-preview') > (int)strpos($bento, 'td-schedule-card')
    && (int)strpos($bento, 'data-td-preview') < (int)strpos($bento, 'td-schedule-card__tasks'));

echo "\n== Part H: events CRUD + ownership (in-memory DB) ==\n";
$db = new TdFakeConn();
$in = vayuma_td_event_input(['title' => 'Plant beans', 'event_date' => '2026-12-04', 'event_time' => '06:30', 'category' => 'planting'], '2026-11-30')['data'];
$cr = vayuma_td_event_create($db, 7, $in);
check('create returns the saved event', $cr['ok'] && $cr['event']['title'] === 'Plant beans' && $cr['event']['time'] === '06:30' && $cr['event']['done'] === false);
$eid = $cr['event']['id'];
vayuma_td_event_create($db, 8, $in);
$list = vayuma_td_events_range($db, 7, '2026-11-30', '2026-12-13');
check('list returns only my events in range', $list['ok'] && count($list['events']) === 1 && $list['events'][0]['id'] === $eid);
check('toggle marks done', vayuma_td_event_set_done($db, 7, $eid, true)['event']['done'] === true);
check('toggle back to not done', vayuma_td_event_set_done($db, 7, $eid, false)['event']['done'] === false);
check("another member cannot toggle my event", vayuma_td_event_set_done($db, 8, $eid, true)['error'] === 'notfound' && $db->events[$eid]['is_completed'] === 0);
check("another member cannot delete my event", vayuma_td_event_delete($db, 8, $eid)['error'] === 'notfound' && isset($db->events[$eid]));
check('delete removes it', vayuma_td_event_delete($db, 7, $eid)['ok'] && !isset($db->events[$eid]));
check('deleting twice → notfound', vayuma_td_event_delete($db, 7, $eid)['error'] === 'notfound');
$full = new TdFakeConn();
for ($i = 0; $i < VAYUMA_TD_MAX_EVENTS; $i++) $full->events[$i + 1] = ['id' => $i + 1, 'user_id' => 3, 'event_date' => '2026-12-01'];
check('event limit enforced', vayuma_td_event_create($full, 3, $in)['error'] === 'limit');
$missing = new TdFakeConn(); $missing->missing = true;
check('missing table: list is empty with code migrate', vayuma_td_events_range($missing, 7, '2026-11-30', '2026-12-13') === ['ok' => false, 'error' => 'migrate', 'events' => []]);
check('missing table: create says migrate', vayuma_td_event_create($missing, 7, $in)['error'] === 'migrate');
check('counts merge events and farm tasks per day', vayuma_td_counts([['date' => 'a'], ['date' => 'a']], [['date' => 'a'], ['date' => 'b']]) === ['a' => 3, 'b' => 1]);

echo "\n== Part I: places CRUD + ownership (in-memory DB) ==\n";
$db = new TdFakeConn();
$pd = vayuma_td_location_input(['label' => 'Market', 'county' => 'Nyeri'])['data'];
$a1 = vayuma_td_location_create($db, 7, $pd, ['lat' => -0.42, 'lon' => 36.95, 'source' => 'county']);
$a2 = vayuma_td_location_create($db, 7, ['label' => 'Plot 2'] + $pd, ['lat' => -0.5, 'lon' => 37.0, 'source' => 'ward']);
check('two places saved in order', $a1['ok'] && $a2['ok'] && $db->places[$a2['id']]['sort_order'] === 2);
check('set primary', vayuma_td_location_set_primary($db, 7, $a2['id'])['ok'] && $db->places[$a2['id']]['is_primary'] === 1);
check('only one primary at a time', vayuma_td_location_set_primary($db, 7, $a1['id'])['ok'] && $db->places[$a2['id']]['is_primary'] === 0 && $db->places[$a1['id']]['is_primary'] === 1);
check("farm can be made first again", vayuma_td_location_set_primary($db, 7, 'farm')['ok'] && $db->places[$a1['id']]['is_primary'] === 0);
check("another member cannot make my place primary", vayuma_td_location_set_primary($db, 8, $a1['id'])['error'] === 'notfound');
check("another member cannot delete my place", vayuma_td_location_delete($db, 8, $a1['id'])['error'] === 'notfound');
check('delete my place', vayuma_td_location_delete($db, 7, $a1['id'])['ok'] && count($db->places) === 1);
for ($i = 0; $i < VAYUMA_TD_MAX_LOCATIONS; $i++) vayuma_td_location_create($db, 9, $pd, ['lat' => -0.42, 'lon' => 36.95, 'source' => 'county']);
check('place limit enforced', vayuma_td_location_create($db, 9, $pd, ['lat' => -0.42, 'lon' => 36.95, 'source' => 'county'])['error'] === 'limit');
check('missing table: create says migrate', vayuma_td_location_create($missing, 7, $pd, ['lat' => 0, 'lon' => 37, 'source' => 'county'])['error'] === 'migrate');
// "Use my current location": one tap, no name, saved automatically.
$here = vayuma_td_here_input(['latitude' => '-0.42', 'longitude' => '36.95'], 'en');
check('device location needs no name: label "My location", county derived', $here['ok'] && $here['data']['label'] === 'My location' && $here['data']['county'] === 'Nyeri' && $here['data']['ward'] === null);
check('device location in Kiswahili is "Eneo langu"', vayuma_td_here_input(['latitude' => '-0.42', 'longitude' => '36.95'], 'sw')['data']['label'] === 'Eneo langu');
check('device location outside Kenya is refused', vayuma_td_here_input(['latitude' => '51.5', 'longitude' => '-0.12'], 'en')['errors'] === ['latitude' => 'td_err_here_outside']);
$h1 = vayuma_td_location_save_here($db, 9, $here['data']);
check('device location saves even when the manual place limit is full', $h1['ok'] && $h1['updated'] === false && $db->places[$h1['id']]['coord_source'] === 'here');
check('device location opens first (primary)', $db->places[$h1['id']]['is_primary'] === 1);
$before = count($db->places);
$h2 = vayuma_td_location_save_here($db, 9, ['lat' => -0.5, 'lon' => 37.0] + $here['data']);
check('using it again updates the same place (one per member)', $h2['ok'] && $h2['updated'] === true && $h2['id'] === $h1['id'] && count($db->places) === $before && $db->places[$h1['id']]['latitude'] === -0.5);
check('device location does not unlock extra manual places', vayuma_td_location_create($db, 9, $pd, ['lat' => -0.42, 'lon' => 36.95, 'source' => 'county'])['error'] === 'limit');
check('missing table: device location says migrate', vayuma_td_location_save_here($missing, 7, $here['data'])['error'] === 'migrate');
$client = vayuma_td_locations_client(['items' => [$farmItem]], 'en');
check('client place list has no coordinates', !array_key_exists('point', $client[0]) && $client[0]['precision'] === 'county centre (approximate)');

echo "\n== Part J: hourly forecast normaliser ==\n";
$hourly = ['time' => [], 'temperature_2m' => [], 'precipitation_probability' => [], 'precipitation' => [], 'weather_code' => [], 'wind_speed_10m' => []];
for ($h = 0; $h < 30; $h++) {
    $hourly['time'][] = date('Y-m-d\TH:00', strtotime("2026-11-30 00:00 +$h hour"));
    $hourly['temperature_2m'][] = 15 + $h % 10; $hourly['precipitation_probability'][] = 20; $hourly['precipitation'][] = 0; $hourly['weather_code'][] = 0; $hourly['wind_speed_10m'][] = 7; $hourly['relative_humidity_2m'][] = 70;
}
$hrs = vayuma_fws_normalise_hours($hourly, '2026-11-30T09:15');
check('hours start at the current hour', $hrs[0]['time'] === '2026-11-30T09:00');
check('at most 24 hours kept', count($hrs) === 21 || count($hrs) === 24);
check('hour shape', array_keys($hrs[0]) === ['time', 'temp_c', 'rain_prob', 'rain_mm', 'wind_kmh', 'condition', 'humidity_pct']);
check('malformed hourly → []', vayuma_fws_normalise_hours(['time' => 'x'], null) === [] && vayuma_fws_normalise_hours(null, null) === []);
// "Now" stays honest for cached forecasts (the "24° and Rain" report).
$cachedWx = ['current' => ['temp_c' => 24, 'condition' => 'rain', 'observed_at' => '2026-11-30T06:00', 'humidity_pct' => 80, 'wind_kmh' => 5],
    'hours' => [['time' => '2026-11-30T09:00', 'temp_c' => 19.5, 'rain_prob' => 10, 'rain_mm' => 0, 'wind_kmh' => 8, 'condition' => 'partly_cloudy', 'humidity_pct' => 61]]];
$fresh = vayuma_fws_current_now($cachedWx, '2026-11-30 06:40');
check('fresh current reading is kept', $fresh['current']['temp_c'] === 24 && $fresh['current']['condition'] === 'rain');
$moved = vayuma_fws_current_now($cachedWx, '2026-11-30 09:20');
check('old current reading is replaced by the model row for this hour', $moved['current']['temp_c'] === 19.5 && $moved['current']['condition'] === 'partly_cloudy'
    && $moved['current']['humidity_pct'] === 61 && $moved['current']['observed_at'] === '2026-11-30T09:00');
$gone = vayuma_fws_current_now($cachedWx, '2026-11-30 15:00');
check('old reading with no hour row is cleared, never shown as now', $gone['current']['temp_c'] === null && $gone['current']['condition'] === 'unknown');
check('seasonal normals never claim rain', vayuma_fws_current_now(['current' => ['temp_c' => null, 'observed_at' => null], 'hours' => []], '2026-11-30 09:00')['current']['temp_c'] === null);
$fws = $src('lib/free_weather_service.php');
check('Open-Meteo request asks for current, hourly and daily in Africa/Nairobi', str_contains($fws, "'hourly' => 'temperature_2m,precipitation_probability,precipitation,weather_code,wind_speed_10m,relative_humidity_2m'")
    && str_contains($fws, "'timezone' => 'Africa/Nairobi'"));

echo "\n== Part K: migration ==\n";
$sql = $src('database/migrations/2026_12_weather_locations_and_events.sql');
check('both tables, idempotent', preg_match_all('/^CREATE TABLE IF NOT EXISTS /m', $sql) === 2 && !preg_match('/^\s*DROP\b/im', $sql));
foreach (['id', 'user_id', 'label', 'county', 'subcounty', 'ward', 'latitude', 'longitude', 'is_primary', 'sort_order', 'created_at'] as $col) {
    check("user_weather_locations.$col", (bool)preg_match('/CREATE TABLE IF NOT EXISTS user_weather_locations \((?:(?!CREATE TABLE).)*\n  ' . $col . ' /s', $sql));
}
foreach (['id', 'user_id', 'title', 'event_date', 'event_time', 'category', 'location_label', 'notes', 'is_completed', 'created_at', 'updated_at'] as $col) {
    check("user_calendar_events.$col", (bool)preg_match('/CREATE TABLE IF NOT EXISTS user_calendar_events \((?:(?!CREATE TABLE).)*\n  ' . $col . ' /s', $sql));
}
check('rows belong to a user and go with the account', substr_count($sql, 'REFERENCES users(id) ON DELETE CASCADE') === 2);
check('install guide lists the migration', str_contains($src('VAYUMA_MASTER_INSTALL.md'), '2026_12_weather_locations_and_events.sql'));

echo "\n== Part L: API guards ==\n";
foreach (['api/calendar_events.php', 'api/weather_locations.php'] as $api) {
    $a = $src($api);
    check("$api: signed-in only (401)", str_contains($a, "vayuma_ce_json(401") || str_contains($a, "vayuma_wl_json(401"));
    check("$api: POST only (405)", (bool)preg_match('/json\(405/', $a));
    check("$api: CSRF checked before any write (403)", strpos($a, 'vayuma_csrf_valid()') !== false && strpos($a, 'vayuma_csrf_valid()') < strpos($a, "\$action ="));
    check("$api: user id from the session only", str_contains($a, "\$userId = (int)\$_SESSION['user_id'];") && !preg_match('/\$_(POST|GET|REQUEST)\[\'user_id\'\]/', $a));
    check("$api: no-store JSON", str_contains($a, 'no-store') && str_contains($a, 'application/json'));
    check("$api: releases the session lock", str_contains($a, 'session_write_close()'));
}
$hubSrc = $src('lib/today_hub.php');
preg_match_all("/'([^']*\\b(?:FROM|INTO|UPDATE) user_(?:calendar_events|weather_locations)\\b[^']*)'/", $hubSrc, $sqls);
check('every event/place query is scoped by user_id (' . count($sqls[1]) . ' statements)', count($sqls[1]) === 13
    && count(array_filter($sqls[1], static fn($q) => !str_contains($q, 'user_id'))) === 0);
check('no browser GPS in the server markup by default (button only)', !str_contains($hubSrc, 'getCurrentPosition'));

echo "\n== Part M: dictionary + front end + dashboard ==\n";
$dict = vayuma_td_dict();
check('English and Kiswahili only (Sheng retired)', isset($dict['en'], $dict['sw']) && !isset($dict['sheng']) && count($dict) === 2);
check('same keys in both languages', array_keys($dict['en']) == array_keys($dict['sw']));
$ph = true;
foreach ($dict['en'] as $k => $v) {
    preg_match_all('/%(?:%|[sd])/', $v, $e);
    foreach (['sw'] as $l) { preg_match_all('/%(?:%|[sd])/', $dict[$l][$k], $o); if ($e[0] !== $o[0]) { $ph = false; echo "    $l:$k\n"; } }
}
check('placeholders match across languages', $ph);
check('every key used in PHP exists', (function () use ($hubSrc, $dict, $src) {
    preg_match_all("/'(td_[a-z0-9_]+)'/", $hubSrc . $src('api/calendar_events.php') . $src('api/weather_locations.php'), $m);
    foreach (array_unique($m[1]) as $k) if (!str_ends_with($k, '_') && !isset($dict['en'][$k])) { echo "    missing $k\n"; return false; }
    return true;
})());
check('every key used in JS exists', (function () use ($dict, $src) {
    preg_match_all("/t\\('(td_[a-z0-9_]+)'/", $src('assets/js/today-hub.js'), $m);
    foreach (array_unique($m[1]) as $k) if (!str_ends_with($k, '_') && !isset($dict['en'][$k])) { echo "    missing $k\n"; return false; }
    return true;
})());
check('language.php merges the dictionary', str_contains($src('includes/language.php'), "lang_today.php"));
$js = $src('assets/js/today-hub.js');
check('JS posts the CSRF token', str_contains($js, "body.append('csrf_token', csrf)"));
check('JS uses the two endpoints', str_contains($js, "'api/calendar_events.php'") && str_contains($js, "'api/weather_locations.php'"));
check('JS asks for device location only from the opt-in button', substr_count($js, 'getCurrentPosition') === 1 && str_contains($js, "gpsBtn.addEventListener('click'"));
check('JS writes user text with textContent, never innerHTML', !preg_match('/innerHTML\s*=\s*[^;]*(ev\.(title|notes|location)|loc\.label|p\.(label|place)|f\.(title|farm)|res\.message|err\.message)/', $js)
    && str_contains($js, "el('p', 'td-ev__title', ev.title)"));
$css = $src('assets/css/today-hub.css');
foreach (['#090D0B', '#111814', '#18221D', '#10B981', '#F59E0B', '22px', '14px', '10px', 'tabular-nums', 'safe-area', 'prefers-reduced-motion'] as $tok) {
    check("CSS keeps $tok", str_contains($css, $tok) || ($tok === 'safe-area' && str_contains($css, '--safe-bottom')));
}
check('CSS has 360px rules and 44px tap targets', str_contains($css, 'max-width: 399px') && substr_count($css, '44px') >= 3);
$dash = $src('farmer_dashboard.php');
check('dashboard renders the hub right after the header', strpos($dash, 'vayuma_td_render_hub(') > strpos($dash, '</header>') && strpos($dash, 'vayuma_td_render_hub(') < strpos($dash, 'id="dash-farms"'));
check('dashboard hub is guarded (never breaks the page)', (bool)preg_match('/try \{\s*require_once __DIR__ \. \'\/lib\/today_hub\.php\';/', $dash));
check('dashboard loads the hub CSS and JS', str_contains($dash, 'assets/css/today-hub.css') && str_contains($dash, 'assets/js/today-hub.js'));
check('the legacy weather card is gone (one Weather & Spray Advisory block)', !str_contains($dash, 'm-weather--v2') && !str_contains($dash, 'Rain outlook, next three days'));
check('no second location-weather flow on the dashboard', !str_contains($dash, 'weather_here=clear') && !str_contains($dash, 'Use farm weather instead'));

/* --- Weather cache with an older table shape never breaks a page --- */
require_once $appRoot . '/lib/weather_service.php';
$vyBadCacheDb = new class {
    public int $calls = 0;
    public function prepare($sql) { $this->calls++; throw new mysqli_sql_exception("Unknown column 'cache_key' in 'where clause'", 1054); }
};
$vyWx = null; $vyWxErr = null;
try { $vyWx = vayuma_weather_forecast($vyBadCacheDb, -1.258345, 36.717584, 'Nairobi', false, ['cache_only' => true]); }
catch (Throwable $e) { $vyWxErr = $e; }
check('weather cache with an old table shape (1054) is a cache miss, not a fatal', $vyWxErr === null && is_array($vyWx) && ($vyWx['status'] ?? '') === 'unavailable');
$vyCallsAfterFirst = $vyBadCacheDb->calls;
try { vayuma_weather_forecast($vyBadCacheDb, -1.25, 36.71, 'Nairobi', false, ['cache_only' => true]); } catch (Throwable $e) { $vyWxErr = $e; }
check('broken weather cache is skipped for the rest of the request (queried once)', $vyWxErr === null && $vyBadCacheDb->calls === $vyCallsAfterFirst);
$vyDashSrc = $src('farmer_dashboard.php');
check('dashboard cards load independently (calendar, weather, unread, recommendations guarded)',
    substr_count($vyDashSrc, 'catch (Throwable $e)') >= 5 && str_contains($vyDashSrc, 'VAYUMA dashboard calendar card skipped') && str_contains($vyDashSrc, 'VAYUMA dashboard recommendations card skipped'));

echo "\nResult: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
