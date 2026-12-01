<?php
/**
 * VAYUMA — Weather places and weather for the dashboard Today hub.
 *
 * POST csrf_token, action:
 *   list         → { locations[], primary }
 *   weather      id ('farm' or a saved id), force? (1 = skip fresh cache)
 *                → { id, html, source, locations[], primary }
 *   units        county → { subcounties: [{ name, wards[] }] } (IEBC catalogue)
 *   create       label, county?, subcounty?, ward?, latitude?, longitude?
 *                → { id, locations[], primary }
 *   here         latitude, longitude (device location the member just
 *                shared; no name) → saves/updates the one "My location"
 *                place, makes it open first → { id, locations[], primary }
 *   set_primary  id ('farm' returns the farm to first place) → { locations[], primary }
 *   delete       id → { locations[], primary }
 * → JSON { ok, … } or { ok:false, error, code, field? }
 *
 * Any signed-in member (401), POST only (405), valid CSRF (403). Every query is
 * scoped to the session user; foreign ids answer 404. Weather never needs the
 * browser's location: coordinates are only stored when the member chose to
 * share them for a place they are adding. Coordinates are never returned.
 */
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/language.php';
require_once __DIR__ . '/../lib/today_hub.php';

function vayuma_wl_json(int $code, array $payload): void
{
    if (!headers_sent()) {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Content-Type-Options: nosniff');
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$lang = vayuma_td_lang();
if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    vayuma_wl_json(401, ['ok' => false, 'code' => 'session', 'error' => vayuma_td_tr('td_err_session', $lang)]);
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    if (!headers_sent()) header('Allow: POST');
    vayuma_wl_json(405, ['ok' => false, 'code' => 'method', 'error' => 'Method not allowed.']);
}
require_once __DIR__ . '/../includes/csrf.php';
if (!vayuma_csrf_valid()) {
    vayuma_wl_json(403, ['ok' => false, 'code' => 'session', 'error' => vayuma_td_tr('td_err_session', $lang)]);
}

$userId = (int)$_SESSION['user_id'];
$action = (string)($_POST['action'] ?? 'list');
if (!in_array($action, ['list', 'weather', 'units', 'create', 'here', 'set_primary', 'delete'], true)) {
    vayuma_wl_json(400, ['ok' => false, 'code' => 'invalid', 'error' => 'Invalid request.']);
}

$listPayload = static function () use ($conn, $userId, $lang): array {
    $locs = vayuma_td_locations($conn, $userId, $lang);
    return ['locations' => vayuma_td_locations_client($locs, $lang), 'primary' => $locs['primary']];
};
$fail = static function (string $code, array $extra = []) use ($lang): void {
    $status = ['notfound' => 404, 'migrate' => 503][$code] ?? ($code === 'limit' ? 422 : 500);
    $message = $code === 'limit' ? vayuma_td_tr('td_err_loc_limit', $lang, VAYUMA_TD_MAX_LOCATIONS) : vayuma_td_error_message($code, $lang);
    vayuma_wl_json($status, ['ok' => false, 'code' => $code, 'error' => $message] + $extra);
};

if ($action === 'units') {
    session_write_close();
    $county = vayuma_td_county($_POST['county'] ?? '');
    if ($county === null) vayuma_wl_json(422, ['ok' => false, 'code' => 'invalid', 'field' => 'county', 'error' => vayuma_td_tr('td_err_county', $lang)]);
    $subs = [];
    foreach (vayuma_td_units_for($county) as $name => $wards) $subs[] = ['name' => (string)$name, 'wards' => array_values(array_map('strval', (array)$wards))];
    vayuma_wl_json(200, ['ok' => true, 'county' => $county, 'subcounties' => $subs]);
}

if ($action === 'list') {
    session_write_close();
    vayuma_wl_json(200, ['ok' => true] + $listPayload());
}

if ($action === 'weather') {
    // The session stays open here: lib/free_weather_service.php keeps its
    // short-lived cache and failure back-off in the session (≤ 4 s request).
    $id = vayuma_td_location_id($_POST['id'] ?? 'farm');
    if ($id === null) vayuma_wl_json(400, ['ok' => false, 'code' => 'invalid', 'error' => 'Invalid request.']);
    $locs = vayuma_td_locations($conn, $userId, $lang);
    $known = false;
    foreach ($locs['items'] as $item) if ($item['id'] === $id) $known = true;
    if (!$known) $fail('notfound', ['locations' => vayuma_td_locations_client($locs, $lang), 'primary' => $locs['primary']]);
    $state = vayuma_td_weather($conn, $userId, $id, $lang, ['locations' => $locs, 'network' => true, 'force' => ($_POST['force'] ?? '') === '1']);
    session_write_close();
    vayuma_wl_json(200, [
        'ok' => true, 'id' => $id, 'source' => (string)$state['wx']['source'], 'stale' => !empty($state['wx']['stale']),
        'html' => vayuma_td_render_weather($state),
        'locations' => vayuma_td_locations_client($locs, $lang), 'primary' => $locs['primary'],
    ]);
}

if ($action === 'create') {
    session_write_close();
    $input = vayuma_td_location_input($_POST);
    if (!$input['ok']) {
        $field = (string)array_key_first($input['errors']);
        vayuma_wl_json(422, ['ok' => false, 'code' => 'invalid', 'field' => $field, 'error' => vayuma_td_tr($input['errors'][$field], $lang)]);
    }
    // Check the table and the limit before spending time on a place-name lookup.
    $saved = vayuma_td_saved_locations($conn, $userId);
    if (!$saved['ok']) $fail($saved['error']);
    $manualRows = array_filter($saved['rows'], static fn($r) => (string)($r['coord_source'] ?? '') !== 'here');
    if (count($manualRows) >= VAYUMA_TD_MAX_LOCATIONS) $fail('limit');
    $point = vayuma_td_resolve_point($input['data']);
    $res = vayuma_td_location_create($conn, $userId, $input['data'], $point);
    if (!$res['ok']) $fail($res['error']);
    vayuma_wl_json(201, ['ok' => true, 'id' => (string)$res['id'], 'message' => vayuma_td_tr('td_loc_saved', $lang)] + $listPayload());
}

if ($action === 'here') {
    session_write_close();
    $input = vayuma_td_here_input($_POST, $lang);
    if (!$input['ok']) {
        vayuma_wl_json(422, ['ok' => false, 'code' => 'invalid', 'field' => 'latitude', 'error' => vayuma_td_tr($input['errors']['latitude'], $lang)]);
    }
    $res = vayuma_td_location_save_here($conn, $userId, $input['data']);
    if (!$res['ok']) $fail($res['error']);
    vayuma_wl_json($res['updated'] ? 200 : 201, ['ok' => true, 'id' => (string)$res['id'], 'message' => vayuma_td_tr('td_loc_here_saved', $lang)] + $listPayload());
}

$id = vayuma_td_location_id($_POST['id'] ?? '');
session_write_close();
if ($id === null || ($action === 'delete' && $id === 'farm')) {
    vayuma_wl_json(400, ['ok' => false, 'code' => 'invalid', 'error' => 'Invalid request.']);
}

if ($action === 'set_primary') {
    $res = vayuma_td_location_set_primary($conn, $userId, $id === 'farm' ? 'farm' : (int)$id);
    if (!$res['ok']) $fail($res['error']);
    $payload = $listPayload();
    $label = '';
    foreach ($payload['locations'] as $loc) if ($loc['id'] === $payload['primary']) $label = $loc['label'];
    vayuma_wl_json(200, ['ok' => true, 'message' => vayuma_td_tr('td_loc_primary_set', $lang, $label)] + $payload);
}

$res = vayuma_td_location_delete($conn, $userId, (int)$id);
if (!$res['ok']) $fail($res['error']);
vayuma_wl_json(200, ['ok' => true, 'message' => vayuma_td_tr('td_loc_removed', $lang)] + $listPayload());
