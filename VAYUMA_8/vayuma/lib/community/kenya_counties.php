<?php

/**
 * Kenya county names for the Community county picker.
 *
 * Source of truth: config/kenya_counties.php (47 counties, grouped by region). This file
 * only flattens it. It opens no database connection, so tests can load it directly.
 */

if (!function_exists('vayuma_cm_kenya_county_names')) {
    /** @return string[] Sorted county names (config spelling). */
    function vayuma_cm_kenya_county_names(): array
    {
        $groups = require __DIR__ . '/../../config/kenya_counties.php';
        $names = [];
        if (is_array($groups)) {
            foreach ($groups as $region) {
                if (!is_array($region)) continue;
                foreach ($region as $county) {
                    if (is_array($county) && isset($county['name']) && is_string($county['name']) && $county['name'] !== '') {
                        $names[] = $county['name'];
                    }
                }
            }
        }
        $names = array_values(array_unique($names));
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);
        return $names;
    }
}
