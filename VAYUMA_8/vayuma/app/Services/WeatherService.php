<?php
declare(strict_types=1);

namespace Vayuma\Services;

use mysqli;
use Throwable;
use Vayuma\Repositories\WeatherRepository;

require_once __DIR__ . '/WeatherProviderInterface.php';
require_once __DIR__ . '/OpenMeteoProvider.php';
require_once __DIR__ . '/WeatherAdvisoryService.php';
require_once __DIR__ . '/../Repositories/WeatherRepository.php';

/**
 * Orchestrates VAYUMA Weather Intelligence (PHP 8.3).
 *
 * Responsibilities:
 *   1. Enforce strict `farm_id` ownership (`farms.user_id = ?`).
 *   2. Resolve GPS coordinates or county-centroid fallback cleanly without
 *      ever fabricating or mocking weather numbers.
 *   3. Serve cached weather from `farm_weather_cache` when within the 30–60 min TTL.
 *   4. On upstream Open-Meteo failure, gracefully return stale cached payload
 *      with `is_stale = true` and original `fetched_at` timestamp; if no cache
 *      exists, return `ok = false` + `code = 'unavailable'` for explicit retry UI.
 */
final class WeatherService
{
    private $conn;
    private WeatherRepository $repository;
    private WeatherProviderInterface $provider;
    private WeatherAdvisoryService $advisoryService;
    private int $ttlMinutes;

    public function __construct(
        $conn,
        ?WeatherRepository $repository = null,
        ?WeatherProviderInterface $provider = null,
        ?WeatherAdvisoryService $advisoryService = null,
        int $ttlMinutes = 45
    ) {
        $this->conn = $conn;
        $this->repository = $repository ?? new WeatherRepository($conn);
        $this->provider = $provider ?? new OpenMeteoProvider();
        $this->advisoryService = $advisoryService ?? new WeatherAdvisoryService($conn);
        $envTtl = getenv('VAYUMA_WEATHER_TTL_MINUTES');
        $resolvedTtl = $envTtl !== false && is_numeric($envTtl) ? (int)$envTtl : $ttlMinutes;
        $this->ttlMinutes = max(30, min(60, $resolvedTtl));
    }

    /** Calculate bounded upstream retry delay with jitter (seconds). */
    private static function providerRetryDelaySeconds(int $status, int $attempt): int
    {
        $attempt = min(10, max(1, $attempt));
        $baseSeconds = $status === 429 ? 300 : 30;
        $capSeconds = $status === 429 ? 3600 : 1200;
        $delay = min($capSeconds, $baseSeconds * (2 ** min(7, $attempt - 1)));
        $jitterMax = min(60, (int)ceil($delay * 0.20), max(0, $capSeconds - $delay));
        $jitter = $jitterMax > 0 ? random_int(0, $jitterMax) : 0;
        return min($capSeconds, $delay + $jitter);
    }

    /**
     * Fetch full weather intelligence bundle for a user-owned farm.
     *
     * @return array<string, mixed>
     */
    public function getWeatherForFarm(int $farmId, int $userId, bool $forceRefresh = false): array
    {
        $farm = $this->repository->getOwnedFarm($farmId, $userId);
        if ($farm === null) {
            return [
                'ok' => false,
                'http_status' => 403,
                'code' => 'forbidden',
                'error' => 'Farm not found or access denied for this account.',
            ];
        }

        $coords = $this->resolveCoordinates($farm);
        if ($coords === null) {
            return [
                'ok' => false,
                'http_status' => 422,
                'code' => 'missing_coordinates',
                'farm' => [
                    'id' => (int)$farm['id'],
                    'name' => (string)$farm['farm_name'],
                    'county' => (string)($farm['county_name'] ?? ''),
                ],
                'error' => 'No coordinates or county location saved for this farm yet.',
            ];
        }

        $locationKey = hash('sha256', sprintf('%.4f,%.4f', $coords['lat'], $coords['lon']));
        $cached = $this->repository->getCachedWeather($farmId, $userId);
        // A farm can change counties or GPS points. Never display a prior-place
        // forecast under the newly saved location, even while that row is fresh.
        if ($cached !== null && (abs($cached['latitude'] - $coords['lat']) > 0.0001
            || abs($cached['longitude'] - $coords['lon']) > 0.0001)) {
            $cached = null;
        }
        $crops = $this->repository->getFarmCrops($farmId, $userId);
        $retryState = $this->repository->getProviderRetryState($farmId, $userId, $locationKey);
        $retryTs = $retryState ? strtotime((string)$retryState['retry_after'] . ' UTC') : false;

        // Shared persistent cooldown is checked even for explicit refresh clicks;
        // this prevents page reloads and concurrent workers from bypassing a 429.
        if ($retryTs !== false && $retryTs > time()) {
            $retryAt = gmdate('c', $retryTs);
            if ($cached !== null) {
                $this->repository->markCacheStale($farmId, $userId, 'provider_cooldown', $retryTs - time());
                return $this->assembleBundle(
                    farm: $farm, coords: $coords, payload: $cached['payload'],
                    fetchedAt: $cached['fetched_at'], expiresAt: $cached['expires_at'],
                    isStale: true, fromCache: true, crops: $crops, userId: $userId,
                    staleReason: 'Weather provider is cooling down; showing the last saved forecast.'
                );
            }
            return $this->unavailableWeatherBundle($farm, $coords, $retryAt);
        }

        if ($cached !== null && !$cached['is_expired'] && (!$forceRefresh || !empty($cached['is_stale']))) {
            return $this->assembleBundle(
                farm: $farm,
                coords: $coords,
                payload: $cached['payload'],
                fetchedAt: $cached['fetched_at'],
                expiresAt: $cached['expires_at'],
                isStale: !empty($cached['is_stale']),
                fromCache: true,
                crops: $crops,
                userId: $userId,
                staleReason: !empty($cached['is_stale']) ? 'Showing the last saved forecast while a refresh is pending.' : null
            );
        }

        // Fetch at most once per request. The dashboard must not issue a second,
        // compact Open-Meteo call when this full provider request has failed.
        // Fetch live from Open-Meteo (or configured provider)
        $live = $this->provider->fetchForecast($coords['lat'], $coords['lon'], 'auto');
        if (!empty($live['ok'])) {
            $this->repository->clearProviderFailure($farmId, $userId, $locationKey);
            $tz = (string)($live['timezone'] ?? 'Africa/Nairobi');
            $nowUtc = gmdate('Y-m-d H:i:s');
            $expUtc = gmdate('Y-m-d H:i:s', time() + ($this->ttlMinutes * 60));

            $this->repository->saveCachedWeather(
                farmId: $farmId,
                userId: $userId,
                provider: $this->provider->getProviderSlug(),
                latitude: $coords['lat'],
                longitude: $coords['lon'],
                timezone: $tz,
                locationLabel: $coords['label'],
                approximate: $coords['approximate'],
                payload: $live,
                ttlMinutes: $this->ttlMinutes
            );

            return $this->assembleBundle(
                farm: $farm,
                coords: $coords,
                payload: $live,
                fetchedAt: $nowUtc,
                expiresAt: $expUtc,
                isStale: false,
                fromCache: false,
                crops: $crops,
                userId: $userId
            );
        }

        // Provider failures use bounded exponential backoff plus jitter. The
        // shared row prevents concurrent requests from retrying on every page.
        $attempt = min(10, max(1, (int)($retryState['failure_count'] ?? 0) + 1));
        $status = max(0, (int)($live['http_status'] ?? 0));
        $retrySeconds = self::providerRetryDelaySeconds($status, $attempt);
        $retryAt = gmdate('c', time() + $retrySeconds);
        $this->repository->recordProviderFailure($farmId, $userId, $locationKey, $status, $retrySeconds);

        // Live fetch failed: serve stale cache if present, preserving original fetched_at.
        if ($cached !== null) {
            $this->repository->markCacheStale(
                $farmId, $userId,
                $status === 429 ? 'provider_429' : 'provider_unavailable',
                $retrySeconds
            );
            return $this->assembleBundle(
                farm: $farm, coords: $coords, payload: $cached['payload'],
                fetchedAt: $cached['fetched_at'], expiresAt: $cached['expires_at'],
                isStale: true, fromCache: true, crops: $crops, userId: $userId,
                staleReason: $status === 429
                    ? 'Weather provider rate-limited this refresh; showing the last saved forecast.'
                    : 'Live refresh is unavailable; showing the last saved forecast.'
            );
        }

        // Grounding rule: NEVER invent mock weather numbers when live fails and no cache exists.
        return $this->unavailableWeatherBundle($farm, $coords, $retryAt);
    }

    /** Safe unavailable state; never invents weather observations. */
    private function unavailableWeatherBundle(array $farm, array $coords, string $retryAt): array
    {
        return [
            'ok' => false,
            'http_status' => 503,
            'code' => 'unavailable',
            'retry_after' => $retryAt,
            'farm' => [
                'id' => (int)$farm['id'],
                'name' => (string)$farm['farm_name'],
                'county' => $coords['county'],
                'label' => $coords['label'],
                'latitude' => round($coords['lat'], 4),
                'longitude' => round($coords['lon'], 4),
                'approximate' => $coords['approximate'],
                'mode' => $coords['mode'],
            ],
            'attribution' => $this->provider->getAttribution(),
            'licence_note' => $this->provider->getLicenceNote(),
            'error' => 'Live weather forecast is unavailable and no saved forecast exists yet.',
        ];
    }

    /**
     * Fetch ad-hoc coordinates weather for manual town search (authenticated farmer only, not saved to profile).
     *
     * @return array<string, mixed>
     */
    public function getWeatherForCoordinates(float $lat, float $lon, string $label): array
    {
        $live = $this->provider->fetchForecast($lat, $lon, 'auto');
        if (empty($live['ok'])) {
            return [
                'ok' => false,
                'http_status' => 503,
                'code' => 'unavailable',
                'attribution' => $this->provider->getAttribution(),
                'licence_note' => $this->provider->getLicenceNote(),
                'error' => (string)($live['error'] ?? 'Weather provider unavailable.'),
            ];
        }

        $nowUtc = gmdate('Y-m-d H:i:s');
        $live['fetched_at'] = $nowUtc;
        $briefing = $this->advisoryService->buildAgronomicBriefing($live, []);
        $slicedHourly = $this->sliceNext24Hours($live['hourly'] ?? [], (string)($live['timezone'] ?? 'Africa/Nairobi'));

        return [
            'ok' => true,
            'http_status' => 200,
            'farm' => [
                'id' => 0,
                'name' => $label !== '' ? $label : sprintf('%.4f, %.4f', $lat, $lon),
                'county' => '',
                'label' => $label !== '' ? $label : sprintf('%.4f, %.4f', $lat, $lon),
                'latitude' => round($lat, 4),
                'longitude' => round($lon, 4),
                'approximate' => false,
                'mode' => 'manual',
            ],
            'provider' => $live['provider'],
            'timezone' => $live['timezone'] ?? 'Africa/Nairobi',
            'attribution' => $live['attribution'],
            'licence_note' => $live['licence_note'],
            'fetched_at' => $nowUtc,
            'expires_at' => gmdate('Y-m-d H:i:s', time() + ($this->ttlMinutes * 60)),
            'minutes_ago' => 0,
            'is_stale' => false,
            'from_cache' => false,
            'stale_reason' => null,
            'current' => $live['current'] ?? [],
            'hourly_24h' => $slicedHourly,
            'daily_7d' => $live['daily'] ?? [],
            'briefing' => $briefing,
            'advisories' => [],
            'crops' => [],
        ];
    }

    /**
     * Resolve exact farm coordinates or honest county centroid fallback.
     *
     * @param array<string, mixed> $farm
     * @return array{lat:float,lon:float,label:string,county:string,approximate:bool,mode:string}|null
     */
    public function resolveCoordinates(array $farm): ?array
    {
        $countyName = trim((string)($farm['county_name'] ?? ''));
        $village = trim((string)($farm['village'] ?? ''));
        $ward = trim((string)($farm['ward_name'] ?? ''));
        $subCounty = trim((string)($farm['sub_county_name'] ?? $farm['sub_county'] ?? ''));
        $recordPoint = null;

        // Compatibility bridge: older farmer profile screens stored place
        // names in farmer_profiles while dashboard weather reads the
        // canonical farm_locations table. Use those saved names when the
        // canonical row is empty, then resolve a real county centroid below.
        if (($countyName === '' || ($village === '' && $ward === '')) && (int)($farm['user_id'] ?? 0) > 0) {
            try {
                $profileStmt = $this->conn->prepare('SELECT county,sub_county,farm_location FROM farmer_profiles WHERE user_id=? ORDER BY id LIMIT 1');
                if ($profileStmt) {
                    $profileUserId = (int)$farm['user_id'];
                    $profileStmt->bind_param('i', $profileUserId);
                    $profileStmt->execute();
                    $profilePlace = $profileStmt->get_result()->fetch_assoc() ?: [];
                    $profileStmt->close();
                    if ($countyName === '') $countyName = trim((string)($profilePlace['county'] ?? ''));
                    if ($village === '') $village = trim((string)($profilePlace['farm_location'] ?? ''));
                    if ($ward === '') $ward = trim((string)($profilePlace['sub_county'] ?? ''));
                }
            } catch (Throwable $e) {
                // Keep canonical farm data as the primary source of truth.
            }
        }

        // Staff onboarding records carry the ward (and often captured GPS) for
        // claimed farmers, so dashboards get ward-accurate weather even before
        // farm setup is finished.
        if ((int)($farm['user_id'] ?? 0) > 0 && ($countyName === '' || ($village === '' && $ward === '') || !isset($farm['latitude']))) {
            try {
                $recStmt = $this->conn->prepare('SELECT county, sub_county, ward, latitude, longitude, location_source, farmer_location FROM onboarding_records WHERE claimed_by_user_id=? ORDER BY id DESC LIMIT 1');
                if ($recStmt) {
                    $recUserId = (int)$farm['user_id'];
                    $recStmt->bind_param('i', $recUserId);
                    $recStmt->execute();
                    $recRow = $recStmt->get_result()->fetch_assoc() ?: null;
                    $recStmt->close();
                    if ($recRow) {
                        if ($countyName === '') $countyName = trim((string)($recRow['county'] ?? ''));
                        if ($subCounty === '') $subCounty = trim((string)($recRow['sub_county'] ?? ''));
                        if ($ward === '') $ward = trim((string)($recRow['ward'] ?? ''));
                        if ($village === '') $village = trim((string)($recRow['farmer_location'] ?? ''));
                        if (($recRow['latitude'] ?? null) !== null && ($recRow['longitude'] ?? null) !== null) {
                            $recordPoint = [
                                'lat' => (float)$recRow['latitude'], 'lon' => (float)$recRow['longitude'],
                                'gps' => (string)($recRow['location_source'] ?? '') === 'gps',
                            ];
                        }
                    }
                }
            } catch (Throwable $e) {
                // Keep canonical farm data as the primary source of truth.
            }
        }

        if ($countyName === '' && !empty($farm['county_id'])) {
            try {
                $stmt = $this->conn->prepare("SELECT name FROM administrative_units WHERE id = ? AND unit_type = 'county' LIMIT 1");
                if ($stmt) {
                    $cid = (int)$farm['county_id'];
                    $stmt->bind_param('i', $cid);
                    $stmt->execute();
                    $r = $stmt->get_result()->fetch_assoc();
                    $stmt->close();
                    $countyName = trim((string)($r['name'] ?? ''));
                }
            } catch (Throwable $e) {
                $countyName = '';
            }
        }

        $placeParts = array_values(array_filter([$village ?: $ward, $countyName]));
        $labelBase = $placeParts !== [] ? implode(' · ', $placeParts) : (string)$farm['farm_name'];

        if (isset($farm['latitude'], $farm['longitude']) && is_numeric($farm['latitude']) && is_numeric($farm['longitude'])) {
            $lat = (float)$farm['latitude'];
            $lon = (float)$farm['longitude'];
            if ($lat >= -90.0 && $lat <= 90.0 && $lon >= -180.0 && $lon <= 180.0 && !($lat === 0.0 && $lon === 0.0)) {
                return [
                    'lat' => $lat,
                    'lon' => $lon,
                    'label' => $labelBase,
                    'county' => $countyName,
                    'approximate' => false,
                    'mode' => 'gps',
                ];
            }
        }

        if ($recordPoint !== null && $recordPoint['gps']) {
            return [
                'lat' => $recordPoint['lat'],
                'lon' => $recordPoint['lon'],
                'label' => trim(implode(' · ', array_filter([$village ?: $ward, $countyName]))) ?: 'Recorded farm location',
                'county' => $countyName,
                'approximate' => false,
                'mode' => 'gps',
            ];
        }

        // Ward/sub-county centroids: much closer to the farm than a county
        // centre, so Open-Meteo resolves the right local forecast.
        $centroidPath = dirname(__DIR__, 2) . '/includes/admin_centroids.php';
        if (is_file($centroidPath)) {
            require_once $centroidPath;
            if (function_exists('vayuma_admin_centroid')) {
                $adminPt = vayuma_admin_centroid($countyName, $subCounty, $ward);
                if ($adminPt !== null && $adminPt['level'] !== 'county') {
                    return [
                        'lat' => (float)$adminPt['lat'],
                        'lon' => (float)$adminPt['lon'],
                        'label' => trim(implode(' · ', array_filter([$village ?: ($ward ?: $subCounty), $countyName]))) ?: 'Ward centre',
                        'county' => $countyName,
                        'approximate' => true,
                        'mode' => $adminPt['level'],
                    ];
                }
            }
        }

        if ($countyName !== '') {
            $cataloguePath = dirname(__DIR__, 2) . '/includes/farm_setup_catalogue.php';
            if (is_file($cataloguePath)) {
                require_once $cataloguePath;
                if (function_exists('vayuma_county_centroid')) {
                    $centroid = vayuma_county_centroid($countyName);
                    if (is_array($centroid) && isset($centroid['lat'], $centroid['lon'])) {
                        return [
                            'lat' => (float)$centroid['lat'],
                            'lon' => (float)$centroid['lon'],
                            'label' => $countyName . ' County',
                            'county' => $countyName,
                            'approximate' => true,
                            'mode' => 'county',
                        ];
                    }
                }
            }
        }

        return null;
    }

    /**
     * Slice the hourly series starting at the current hour in the farm's timezone (next 24 slots).
     *
     * @param list<array<string, mixed>> $hourly
     * @return list<array<string, mixed>>
     */
    public function sliceNext24Hours(array $hourly, string $timezone = 'Africa/Nairobi'): array
    {
        if ($hourly === []) {
            return [];
        }
        try {
            $tzObj = new \DateTimeZone($timezone !== '' ? $timezone : 'Africa/Nairobi');
        } catch (Throwable $e) {
            $tzObj = new \DateTimeZone('Africa/Nairobi');
        }
        $nowHourPrefix = (new \DateTimeImmutable('now', $tzObj))->format('Y-m-d\TH');

        $startIndex = 0;
        foreach ($hourly as $idx => $slot) {
            $t = (string)($slot['time'] ?? '');
            if ($t !== '' && substr($t, 0, 13) >= $nowHourPrefix) {
                $startIndex = $idx;
                break;
            }
        }

        $slice = array_slice($hourly, $startIndex, 24);
        foreach ($slice as $k => &$item) {
            $item['is_now'] = ($k === 0);
        }
        unset($item);
        return $slice;
    }

    /**
     * @param array<string, mixed>       $farm
     * @param array<string, mixed>       $coords
     * @param array<string, mixed>       $payload
     * @param list<array<string, mixed>> $crops
     * @return array<string, mixed>
     */
    private function assembleBundle(
        array $farm,
        array $coords,
        array $payload,
        string $fetchedAt,
        string $expiresAt,
        bool $isStale,
        bool $fromCache,
        array $crops,
        int $userId,
        ?string $staleReason = null
    ): array {
        $payload['fetched_at'] = $fetchedAt;
        $tz = (string)($payload['timezone'] ?? 'Africa/Nairobi');
        $fetchedTs = strtotime($fetchedAt . ' UTC') ?: strtotime($fetchedAt) ?: time();
        $minutesAgo = max(0, (int)round((time() - $fetchedTs) / 60));

        $slicedHourly = $this->sliceNext24Hours($payload['hourly'] ?? [], $tz);
        $briefing = $this->advisoryService->buildAgronomicBriefing($payload, $crops);
        $current = is_array($payload['current'] ?? null) ? $payload['current'] : [];
        $groundObservation = $this->repository->getRecentGroundObservation((int)$farm['id'], $userId);
        if ($groundObservation !== null) {
            $current['is_ground_verified'] = true;
            $current['ground_rain_observed'] = (bool)$groundObservation['rain_observed'];
            $current['ground_reported_at'] = (string)$groundObservation['reported_at'];
        }
        $advisories = $this->advisoryService->evaluateAdvisories((int)$farm['id'], $userId, $payload);

        return [
            'ok' => true,
            'http_status' => 200,
            'farm' => [
                'id' => (int)$farm['id'],
                'name' => (string)$farm['farm_name'],
                'county' => $coords['county'],
                'label' => $coords['label'],
                'latitude' => round($coords['lat'], 4),
                'longitude' => round($coords['lon'], 4),
                'approximate' => $coords['approximate'],
                'mode' => $coords['mode'],
            ],
            'provider' => (string)($payload['provider'] ?? $this->provider->getProviderSlug()),
            'timezone' => $tz,
            'attribution' => (string)($payload['attribution'] ?? $this->provider->getAttribution()),
            'licence_note' => (string)($payload['licence_note'] ?? $this->provider->getLicenceNote()),
            'fetched_at' => $fetchedAt,
            'expires_at' => $expiresAt,
            'minutes_ago' => $minutesAgo,
            'is_stale' => $isStale,
            'from_cache' => $fromCache,
            'stale_reason' => $staleReason,
            'current' => $current,
            'ground_observation' => $groundObservation,
            'hourly_24h' => $slicedHourly,
            'daily_7d' => $payload['daily'] ?? [],
            'briefing' => $briefing,
            'advisories' => $advisories,
            'crops' => array_map(
                static fn(array $c): array => [
                    'id' => (int)$c['id'],
                    'name' => (string)$c['crop_name'],
                    'category' => (string)($c['crop_category'] ?? 'crop'),
                ],
                $crops
            ),
        ];
    }
}
