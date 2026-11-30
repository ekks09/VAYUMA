<?php
/**
 * VAYUMA — Controlled option catalogues for farmer farm-setup onboarding.
 *
 * Sources:
 *  - Crop/livestock list: curated common Kenyan smallholder enterprises
 *    (open agricultural knowledge, no licensing restrictions; entries are
 *    generic commodity names).
 *  - Counties: the 47 counties established by the Constitution of Kenya,
 *    2010 (public domain legal text). Used only as the manual-entry fallback
 *    when the administrative_units catalogue is unavailable. That catalogue
 *    now holds every county, constituency (sub-county) and IEBC ward
 *    (config/kenya_admin_units.php, seeded by lib/admin_units_seed.php or
 *    database/migrations/2026_12_kenya_admin_units.sql).
 *  - Prefer the administrative_units catalogue (via api/location_options.php)
 *    for county/sub-county/ward; this file is the documented fallback.
 */

function vayuma_farm_units(): array {
    return ['acres', 'hectares'];
}

function vayuma_land_tenure_options(): array {
    return ['Owned', 'Leased', 'Family land', 'Communal land', 'Other'];
}

function vayuma_plantation_type_options(): array {
    return ['Smallholder plot', 'Estate plantation', 'Orchard', 'Agroforestry block', 'Mixed home garden'];
}

/** name => [category crop|livestock, production_type seasonal|perennial] */
function vayuma_crop_catalogue(): array {
    return [
        // Seasonal field & horticultural crops
        'Maize' => ['crop', 'seasonal'],
        'Beans' => ['crop', 'seasonal'],
        'Irish Potato' => ['crop', 'seasonal'],
        'Sweet Potato' => ['crop', 'seasonal'],
        'Cassava' => ['crop', 'seasonal'],
        'Green Grams' => ['crop', 'seasonal'],
        'Cowpeas' => ['crop', 'seasonal'],
        'Groundnuts' => ['crop', 'seasonal'],
        'Sorghum' => ['crop', 'seasonal'],
        'Millet' => ['crop', 'seasonal'],
        'Wheat' => ['crop', 'seasonal'],
        'Barley' => ['crop', 'seasonal'],
        'Rice' => ['crop', 'seasonal'],
        'Sunflower' => ['crop', 'seasonal'],
        'Tomato' => ['crop', 'seasonal'],
        'Kale (Sukuma Wiki)' => ['crop', 'seasonal'],
        'Cabbage' => ['crop', 'seasonal'],
        'Spinach' => ['crop', 'seasonal'],
        'Onion' => ['crop', 'seasonal'],
        'Garlic' => ['crop', 'seasonal'],
        'Carrot' => ['crop', 'seasonal'],
        'Capsicum (Peppers)' => ['crop', 'seasonal'],
        'Chili' => ['crop', 'seasonal'],
        'Watermelon' => ['crop', 'seasonal'],
        'Pumpkin' => ['crop', 'seasonal'],
        'Butternut' => ['crop', 'seasonal'],
        'Cucumber' => ['crop', 'seasonal'],
        'French Beans' => ['crop', 'seasonal'],
        'Snow Peas' => ['crop', 'seasonal'],
        'Broccoli' => ['crop', 'seasonal'],
        'Cauliflower' => ['crop', 'seasonal'],
        'Cotton' => ['crop', 'seasonal'],
        // Perennial crops
        'Tea' => ['crop', 'perennial'],
        'Coffee' => ['crop', 'perennial'],
        'Avocado' => ['crop', 'perennial'],
        'Mango' => ['crop', 'perennial'],
        'Banana' => ['crop', 'perennial'],
        'Macadamia' => ['crop', 'perennial'],
        'Passion Fruit' => ['crop', 'perennial'],
        'Pawpaw (Papaya)' => ['crop', 'perennial'],
        'Citrus (Orange/Lemon)' => ['crop', 'perennial'],
        'Coconut' => ['crop', 'perennial'],
        'Cashew' => ['crop', 'perennial'],
        'Guava' => ['crop', 'perennial'],
        'Pineapple' => ['crop', 'perennial'],
        // Livestock enterprises (continuous production)
        'Dairy Cattle' => ['livestock', 'perennial'],
        'Beef Cattle' => ['livestock', 'perennial'],
        'Goats' => ['livestock', 'perennial'],
        'Sheep' => ['livestock', 'perennial'],
        'Poultry (Chickens)' => ['livestock', 'perennial'],
        'Pigs' => ['livestock', 'perennial'],
        'Rabbits' => ['livestock', 'perennial'],
        'Beekeeping (Honey)' => ['livestock', 'perennial'],
        'Fish Farming (Aquaculture)' => ['livestock', 'perennial'],
    ];
}

/**
 * Catalogue lookup (case-insensitive). The catalogue stores positional
 * [category, production_type] pairs, so the named keys are mapped explicitly
 * — save handlers read 'crop_category' and 'production_type', which are
 * NOT NULL columns in farm_crops. Positional keys stay for older callers.
 */
function vayuma_crop_catalogue_entry(string $name): ?array {
    $catalogue = vayuma_crop_catalogue();
    $name = trim($name);
    if ($name === '') return null;
    foreach ($catalogue as $crop => $meta) {
        if (strcasecmp($crop, $name) === 0) {
            $category = ($meta[0] ?? 'crop') === 'livestock' ? 'livestock' : 'crop';
            $type = ($meta[1] ?? 'seasonal') === 'perennial' ? 'perennial' : 'seasonal';
            return ['name' => $crop, 'crop_category' => $category, 'production_type' => $type, 0 => $category, 1 => $type];
        }
    }
    return null;
}

/** Catalogue grouped for the compact searchable picker: group => [names]. */
function vayuma_crop_catalogue_groups(): array {
    $groups = ['seasonal' => [], 'perennial' => [], 'livestock' => []];
    foreach (vayuma_crop_catalogue() as $name => [$category, $type]) {
        if ($category === 'livestock') $groups['livestock'][] = $name;
        elseif ($type === 'perennial') $groups['perennial'][] = $name;
        else $groups['seasonal'][] = $name;
    }
    return $groups;
}

/** Kenya's bounding box (WGS84) — the same bounds farm_edit / update_farm use. */
function vayuma_kenya_coordinates_valid($lat, $lon): bool {
    if (!is_numeric($lat) || !is_numeric($lon)) return false;
    $lat = (float)$lat; $lon = (float)$lon;
    return is_finite($lat) && is_finite($lon) && $lat >= -5.1 && $lat <= 5.7 && $lon >= 33.4 && $lon <= 42.1;
}

/** Normalised county key ("Murang'a" / "Muranga" / "muranga" → "muranga"). */
function vayuma_county_key(string $name): string {
    return preg_replace('/[^a-z]/', '', strtolower($name)) ?? '';
}

/**
 * County centroids keyed by normalised name, from config/kenya_counties.php.
 * Name-keyed on purpose: farm_locations.county_id holds administrative_units
 * ids, which are a different id space from the config file's keys.
 */
function vayuma_county_centroids(): array {
    static $map = null;
    if ($map !== null) return $map;
    $map = [];
    $config = require __DIR__ . '/../config/kenya_counties.php';
    foreach ($config as $region => $list) {
        foreach ($list as $c) {
            if (!isset($c['name'], $c['latitude'], $c['longitude'])) continue;
            $map[vayuma_county_key((string)$c['name'])] = ['name' => (string)$c['name'], 'region' => (string)$region, 'lat' => (float)$c['latitude'], 'lon' => (float)$c['longitude']];
        }
    }
    return $map;
}

/** Centroid for a county name, or null when the name is unknown. */
function vayuma_county_centroid(?string $name): ?array {
    $key = vayuma_county_key((string)$name);
    if ($key === '') return null;
    return vayuma_county_centroids()[$key] ?? null;
}

/**
 * Nearest county to a GPS fix, by great-circle distance to county centroids.
 * Returns the canonical static county name (e.g. "Murang'a") and distance in
 * km. A centroid match is an estimate near county borders — the farmer can
 * always change it before saving.
 */
function vayuma_nearest_county(float $lat, float $lon): ?array {
    $best = null;
    foreach (vayuma_county_centroids() as $c) {
        $dLat = deg2rad($c['lat'] - $lat); $dLon = deg2rad($c['lon'] - $lon);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat)) * cos(deg2rad($c['lat'])) * sin($dLon / 2) ** 2;
        $km = 6371 * 2 * atan2(sqrt($a), sqrt(1 - $a));
        if ($best === null || $km < $best['km']) $best = ['name' => $c['name'], 'km' => $km];
    }
    if ($best === null) return null;
    foreach (vayuma_kenya_counties_static() as $static) {
        if (vayuma_county_key($static) === vayuma_county_key($best['name'])) { $best['name'] = $static; break; }
    }
    $best['km'] = round($best['km'], 1);
    return $best;
}

/** The 47 counties of Kenya (Constitution of Kenya, 2010) — manual fallback only. */
function vayuma_kenya_counties_static(): array {
    return ['Baringo', 'Bomet', 'Bungoma', 'Busia', 'Elgeyo-Marakwet', 'Embu', 'Garissa',
        'Homa Bay', 'Isiolo', 'Kajiado', 'Kakamega', 'Kericho', 'Kiambu', 'Kilifi',
        'Kirinyaga', 'Kisii', 'Kisumu', 'Kitui', 'Kwale', 'Laikipia', 'Lamu', 'Machakos',
        'Makueni', 'Mandera', 'Marsabit', 'Meru', 'Migori', 'Mombasa', "Murang'a", 'Nairobi',
        'Nakuru', 'Nandi', 'Narok', 'Nyamira', 'Nyandarua', 'Nyeri', 'Samburu', 'Siaya',
        'Taita-Taveta', 'Tana River', 'Tharaka-Nithi', 'Trans Nzoia', 'Turkana',
        'Uasin Gishu', 'Vihiga', 'Wajir', 'West Pokot'];
}

/** Validate a farm size value; returns null or a rounded positive decimal. */
function vayuma_farm_size_valid($raw): ?float {
    if (!is_string($raw) && !is_int($raw) && !is_float($raw)) return null;
    $value = trim((string)$raw);
    if ($value === '' || !is_numeric($value)) return null;
    $value = (float)$value;
    if ($value <= 0 || $value > 1000000) return null;
    return round($value, 2);
}

/** Validate a date string as a calendar date within a sane range.
 * $maxDaysAhead allows planned dates (e.g. a planting booked for next week). */
function vayuma_farm_date_valid($raw, int $maxYearsBack = 80, int $maxDaysAhead = 0): ?string {
    if (!is_string($raw)) return null;
    $raw = trim($raw);
    if ($raw === '') return null;
    $t = strtotime($raw);
    if ($t === false) return null;
    $earliest = strtotime('-' . $maxYearsBack . ' years');
    $latest = strtotime('today 23:59:59') + max(0, $maxDaysAhead) * 86400;
    if ($t < $earliest || $t > $latest) return null;
    return date('Y-m-d', $t);
}

/** Planting dates may be recorded up to 120 days ahead (planned planting). */
function vayuma_farm_planting_date_valid($raw): ?string {
    return vayuma_farm_date_valid($raw, 5, 120);
}
