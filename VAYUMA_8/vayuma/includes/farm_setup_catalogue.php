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
 *    when the administrative_units catalogue (database/migrations/
 *    phase1_location_foundation.sql) is unavailable.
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

function vayuma_crop_catalogue_entry(string $name): ?array {
    $catalogue = vayuma_crop_catalogue();
    $name = trim($name);
    foreach ($catalogue as $crop => $meta) {
        if (strcasecmp($crop, $name) === 0) return ['name' => $crop] + $meta;
    }
    return null;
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

/** Validate a date string as a calendar date within a sane range. */
function vayuma_farm_date_valid($raw, int $maxYearsBack = 80): ?string {
    if (!is_string($raw)) return null;
    $raw = trim($raw);
    if ($raw === '') return null;
    $t = strtotime($raw);
    if ($t === false) return null;
    $earliest = strtotime('-' . $maxYearsBack . ' years');
    $latest = time();
    if ($t < $earliest || $t > $latest) return null;
    return date('Y-m-d', $t);
}
