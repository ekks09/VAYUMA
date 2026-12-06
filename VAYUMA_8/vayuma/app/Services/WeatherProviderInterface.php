<?php
declare(strict_types=1);

namespace Vayuma\Services;

/**
 * Contract for meteorological data providers serving VAYUMA Weather Intelligence.
 * Implementations return normalized current, hourly (24h+), and 7-day daily
 * observations/forecasts with explicit attribution and licensing metadata.
 */
interface WeatherProviderInterface
{
    /**
     * Fetch normalized weather data for a geographic coordinate.
     *
     * @param float  $latitude  Decimal latitude (-90..90)
     * @param float  $longitude Decimal longitude (-180..180)
     * @param string $timezone  IANA timezone or 'auto'
     * @return array{
     *   ok: bool,
     *   provider: string,
     *   timezone?: string,
     *   attribution: string,
     *   licence_note: string,
     *   current?: array<string, mixed>,
     *   hourly?: list<array<string, mixed>>,
     *   daily?: list<array<string, mixed>>,
     *   error?: string,
     *   http_status?: int
     * }
     */
    public function fetchForecast(float $latitude, float $longitude, string $timezone = 'auto'): array;

    /**
     * Unique provider slug used in cache records (e.g. 'open-meteo').
     */
    public function getProviderSlug(): string;

    /**
     * Required visible attribution string for UI display.
     */
    public function getAttribution(): string;

    /**
     * Licensing / commercial usage disclosure note.
     */
    public function getLicenceNote(): string;
}
