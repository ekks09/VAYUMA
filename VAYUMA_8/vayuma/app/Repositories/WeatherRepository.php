<?php
declare(strict_types=1);

namespace Vayuma\Repositories;

use mysqli;
use Throwable;

/**
 * Persistence and ownership layer for VAYUMA Weather Intelligence (`farm_weather_cache`).
 *
 * Enforces strict multi-farm ownership (`farms.user_id = ?`) on every farm lookup,
 * resolves farm coordinates or county-centroid fallbacks honestly, and gracefully
 * handles environments where the 2026_12 migration has not yet been applied.
 */
final class WeatherRepository
{
    private $conn;

    public function __construct($conn)
    {
        $this->conn = $conn;
    }

    /**
     * Fetch all active farms owned by $userId with their location metadata.
     *
     * @return list<array<string, mixed>>
     */
    public function getOwnedFarms(int $userId): array
    {
        if ($userId < 1) {
            return [];
        }
        try {
            $stmt = $this->conn->prepare(
                'SELECT f.id, f.user_id, f.farm_name, f.farm_size, f.farm_size_unit,
                        fl.county_name, fl.sub_county_name, fl.ward_name, fl.village,
                        fl.latitude, fl.longitude, fl.location_source
                 FROM farms f
                 LEFT JOIN farm_locations fl ON fl.farm_id = f.id
                 WHERE f.user_id = ? AND f.status = "active"
                 ORDER BY f.id ASC'
            );
            if (!$stmt) {
                return [];
            }
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $res = $stmt->get_result();
            $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
            $stmt->close();
            return $rows;
        } catch (Throwable $e) {
            error_log('WeatherRepository::getOwnedFarms error: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Verify ownership of $farmId by $userId and return farm + location record, or null if unauthorized/missing.
     *
     * @return array<string, mixed>|null
     */
    public function getOwnedFarm(int $farmId, int $userId): ?array
    {
        if ($farmId < 1 || $userId < 1) {
            return null;
        }
        try {
            $stmt = $this->conn->prepare(
                'SELECT f.id, f.user_id, f.farm_name, f.farm_size, f.farm_size_unit,
                        fl.county_id, fl.county_name, fl.sub_county_name, fl.ward_name, fl.village,
                        fl.latitude, fl.longitude, fl.location_source
                 FROM farms f
                 LEFT JOIN farm_locations fl ON fl.farm_id = f.id
                 WHERE f.id = ? AND f.user_id = ? AND f.status = "active"
                 LIMIT 1'
            );
            if (!$stmt) {
                return null;
            }
            $stmt->bind_param('ii', $farmId, $userId);
            $stmt->execute();
            $res = $stmt->get_result();
            $row = $res ? $res->fetch_assoc() : null;
            $stmt->close();
            return is_array($row) ? $row : null;
        } catch (Throwable $e) {
            error_log('WeatherRepository::getOwnedFarm error: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Fetch cultivated crops for an owned farm to ground agronomic weather briefings.
     *
     * @return list<array<string, mixed>>
     */
    public function getFarmCrops(int $farmId, int $userId): array
    {
        if ($farmId < 1 || $userId < 1) {
            return [];
        }
        try {
            $stmt = $this->conn->prepare(
                'SELECT fc.id, fc.crop_name, fc.crop_category, fc.production_type,
                        fc.is_primary, fc.planting_date, fc.establishment_date
                 FROM farm_crops fc
                 INNER JOIN farms f ON f.id = fc.farm_id
                 WHERE fc.farm_id = ? AND f.user_id = ?
                 ORDER BY fc.is_primary DESC, fc.id ASC'
            );
            if (!$stmt) {
                return [];
            }
            $stmt->bind_param('ii', $farmId, $userId);
            $stmt->execute();
            $res = $stmt->get_result();
            $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
            $stmt->close();
            return $rows;
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Save a direct farmer observation. Caller must first verify farm ownership.
     */
    public function saveGroundObservation(int $farmId, int $userId, bool $rainObserved): bool
    {
        if ($farmId < 1 || $userId < 1) {
            return false;
        }
        try {
            $value = $rainObserved ? 1 : 0;
            $stmt = $this->conn->prepare(
                'INSERT INTO farm_weather_ground_observations (farm_id, user_id, rain_observed, reported_at)
                 VALUES (?, ?, ?, UTC_TIMESTAMP())'
            );
            if (!$stmt) {
                return false;
            }
            $stmt->bind_param('iii', $farmId, $userId, $value);
            $ok = $stmt->execute();
            $stmt->close();
            return $ok;
        } catch (Throwable $e) {
            error_log('WeatherRepository::saveGroundObservation error: ' . $e->getMessage());
            return false;
        }
    }

    /** Most recent first-hand rain/no-rain observation from the last two hours. */
    public function getRecentGroundObservation(int $farmId, int $userId): ?array
    {
        if ($farmId < 1 || $userId < 1) {
            return null;
        }
        try {
            $stmt = $this->conn->prepare(
                'SELECT rain_observed, reported_at
                 FROM farm_weather_ground_observations
                 WHERE farm_id = ? AND user_id = ?
                   AND reported_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 HOUR)
                 ORDER BY reported_at DESC, id DESC LIMIT 1'
            );
            if (!$stmt) {
                return null;
            }
            $stmt->bind_param('ii', $farmId, $userId);
            $stmt->execute();
            $res = $stmt->get_result();
            $row = $res ? $res->fetch_assoc() : null;
            $stmt->close();
            return is_array($row) ? [
                'rain_observed' => ((int)$row['rain_observed']) === 1,
                'reported_at' => (string)$row['reported_at'],
            ] : null;
        } catch (Throwable $e) {
            // The additive migration may not yet be installed; forecasts still work without verification.
            return null;
        }
    }

    /**
     * Read cached weather row for a farm owned by $userId.
     *
     * @return array{
     *   payload: array<string, mixed>,
     *   fetched_at: string,
     *   expires_at: string,
     *   is_expired: bool,
     *   is_stale: bool,
     *   provider: string,
     *   latitude: float,
     *   longitude: float,
     *   timezone: string,
     *   location_label: string,
     *   approximate_location: bool
     * }|null
     */
    public function getCachedWeather(int $farmId, int $userId): ?array
    {
        if ($farmId < 1 || $userId < 1) {
            return null;
        }
        try {
            $stmt = $this->conn->prepare(
                'SELECT provider, latitude, longitude, timezone, location_label,
                        approximate_location, payload_json, fetched_at, expires_at, is_stale
                 FROM farm_weather_cache
                 WHERE farm_id = ? AND user_id = ?
                 LIMIT 1'
            );
            if (!$stmt) {
                return null;
            }
            $stmt->bind_param('ii', $farmId, $userId);
            $stmt->execute();
            $res = $stmt->get_result();
            $row = $res ? $res->fetch_assoc() : null;
            $stmt->close();
            if (!is_array($row)) {
                return null;
            }
            $decoded = json_decode((string)$row['payload_json'], true);
            if (!is_array($decoded)) {
                return null;
            }
            $expiresTs = strtotime((string)$row['expires_at']);
            $isExpired = $expiresTs === false || $expiresTs <= time();
            return [
                'payload' => $decoded,
                'fetched_at' => (string)$row['fetched_at'],
                'expires_at' => (string)$row['expires_at'],
                'is_expired' => $isExpired,
                'is_stale' => ((int)$row['is_stale']) === 1 || $isExpired,
                'provider' => (string)$row['provider'],
                'latitude' => (float)$row['latitude'],
                'longitude' => (float)$row['longitude'],
                'timezone' => (string)$row['timezone'],
                'location_label' => (string)$row['location_label'],
                'approximate_location' => ((int)$row['approximate_location']) === 1,
            ];
        } catch (Throwable $e) {
            // Table may not be migrated yet; degrade cleanly to live fetch.
            return null;
        }
    }

    /**
     * Save or update fresh weather payload in `farm_weather_cache` with a configurable TTL (default 45 mins).
     *
     * @param array<string, mixed> $payload
     */
    public function saveCachedWeather(
        int $farmId,
        int $userId,
        string $provider,
        float $latitude,
        float $longitude,
        string $timezone,
        string $locationLabel,
        bool $approximate,
        array $payload,
        int $ttlMinutes = 45
    ): bool {
        if ($farmId < 1 || $userId < 1) {
            return false;
        }
        $ttlMinutes = max(30, min(60, $ttlMinutes));
        $nowStr = gmdate('Y-m-d H:i:s');
        $expStr = gmdate('Y-m-d H:i:s', time() + ($ttlMinutes * 60));
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($json) || $json === '') {
            return false;
        }
        $approxInt = $approximate ? 1 : 0;

        try {
            $stmt = $this->conn->prepare(
                'INSERT INTO farm_weather_cache
                    (farm_id, user_id, provider, latitude, longitude, timezone,
                     location_label, approximate_location, payload_json,
                     fetched_at, expires_at, is_stale, last_error)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, NULL)
                 ON DUPLICATE KEY UPDATE
                    user_id = VALUES(user_id),
                    provider = VALUES(provider),
                    latitude = VALUES(latitude),
                    longitude = VALUES(longitude),
                    timezone = VALUES(timezone),
                    location_label = VALUES(location_label),
                    approximate_location = VALUES(approximate_location),
                    payload_json = VALUES(payload_json),
                    fetched_at = VALUES(fetched_at),
                    expires_at = VALUES(expires_at),
                    is_stale = 0,
                    last_error = NULL'
            );
            if (!$stmt) {
                return false;
            }
            $stmt->bind_param(
                'iisddssisss',
                $farmId,
                $userId,
                $provider,
                $latitude,
                $longitude,
                $timezone,
                $locationLabel,
                $approxInt,
                $json,
                $nowStr,
                $expStr
            );
            $ok = $stmt->execute();
            $stmt->close();
            return $ok;
        } catch (Throwable $e) {
            error_log('WeatherRepository::saveCachedWeather skipped: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Mark an existing cache entry as stale when upstream fetch fails, preserving original `fetched_at`.
     */
    public function markCacheStale(int $farmId, int $userId, string $errorNote): void
    {
        if ($farmId < 1 || $userId < 1) {
            return;
        }
        $shortErr = mb_substr(trim($errorNote), 0, 250);
        try {
            $stmt = $this->conn->prepare(
                'UPDATE farm_weather_cache
                 SET is_stale = 1, last_error = ?
                 WHERE farm_id = ? AND user_id = ?'
            );
            if ($stmt) {
                $stmt->bind_param('sii', $shortErr, $farmId, $userId);
                $stmt->execute();
                $stmt->close();
            }
        } catch (Throwable $e) {
            // Best-effort metadata update
        }
    }

    /**
     * Invalidate expiry of a farm's cache entry to force an immediate live fetch while preserving fallback payload.
     */
    public function expireCacheForRefresh(int $farmId, int $userId): void
    {
        if ($farmId < 1 || $userId < 1) {
            return;
        }
        try {
            $past = gmdate('Y-m-d H:i:s', time() - 60);
            $stmt = $this->conn->prepare(
                'UPDATE farm_weather_cache
                 SET expires_at = ?
                 WHERE farm_id = ? AND user_id = ?'
            );
            if ($stmt) {
                $stmt->bind_param('sii', $past, $farmId, $userId);
                $stmt->execute();
                $stmt->close();
            }
        } catch (Throwable $e) {
            // Safe no-op when table absent
        }
    }
}
