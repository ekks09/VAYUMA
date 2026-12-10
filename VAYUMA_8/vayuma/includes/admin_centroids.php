<?php
/** Ward/sub-county/county centroids for location-accurate weather.
 *  Companion to config/kenya_admin_centroids.php (GENERATED — do not edit).
 *  Keys must match database/tools/build_kenya_admin_centroids.py. */

function vayuma_admin_centroid_key(string $name): string
{
    $name = str_replace('\\', '/', $name);
    $name = preg_replace('/\s*\/\s*/', '/', $name);
    $name = preg_replace('/\s+-\s+/', '-', $name);
    $name = preg_replace('/\s+/u', ' ', trim($name));
    return (string)preg_replace('/[^a-z0-9]/', '', strtolower($name));
}

/** @return array{lat: float, lon: float, level: string}|null */
function vayuma_admin_centroid(?string $county, ?string $subCounty = null, ?string $ward = null): ?array
{
    static $data = null;
    $countyKey = trim((string)$county) === '' ? '' : vayuma_admin_centroid_key($county);
    if ($countyKey === '') return null;
    if ($data === null) {
        $loaded = require __DIR__ . '/../config/kenya_admin_centroids.php';
        $data = is_array($loaded) ? $loaded : ['ward' => [], 'sub_county' => [], 'county' => []];
    }
    $ck = vayuma_admin_centroid_key($county);
    $sk = trim((string)$subCounty) === '' ? '' : vayuma_admin_centroid_key($subCounty);
    $wk = trim((string)$ward) === '' ? '' : vayuma_admin_centroid_key($ward);
    if ($wk !== '' && $sk !== '') {
        $pt = $data['ward'][$ck . '|' . $sk . '|' . $wk] ?? null;
        if ($pt !== null) return ['lat' => (float)$pt[0], 'lon' => (float)$pt[1], 'level' => 'ward'];
    }
    if ($wk !== '') {
        // The same ward name under another sub-county spelling (33 ward names
        // repeat across Kenya; a county-scoped match is unambiguous enough to
        // beat a county centroid).
        $prefix = $ck . '|';
        $found = null; $foundSk = '';
        foreach ($data['ward'] as $k => $pt) {
            if (str_starts_with($k, $prefix) && str_ends_with($k, '|' . $wk)) {
                if ($found !== null) { $found = 'ambiguous'; break; }
                $found = $pt; $foundSk = $k;
            }
        }
        if (is_array($found)) return ['lat' => (float)$found[0], 'lon' => (float)$found[1], 'level' => 'ward'];
    }
    if ($sk !== '') {
        $pt = $data['sub_county'][$ck . '|' . $sk] ?? null;
        if ($pt !== null) return ['lat' => (float)$pt[0], 'lon' => (float)$pt[1], 'level' => 'sub_county'];
    }
    $pt = $data['county'][$ck] ?? null;
    if ($pt !== null) return ['lat' => (float)$pt[0], 'lon' => (float)$pt[1], 'level' => 'county'];
    return null;
}
