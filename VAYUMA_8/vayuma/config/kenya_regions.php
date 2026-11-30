<?php
/**
 * VAYUMA — Kenyan agro-climatic regions for farmer-preference AI weather.
 *
 * Every one of the 47 counties maps to ONE region_code. Each region carries:
 *   labels       en / sw / sheng display names
 *   normals      key into config/kenya_climate_normals.php (seasonal fallback)
 *   anchor       representative county whose centroid stands in for the region
 *                when only a region (no county, no coordinates) is known
 *   rain_seasons short climate note per language (shown with fallback data)
 *
 * County centroids are NOT repeated here: they come from
 * config/kenya_counties.php through vayuma_county_centroid(), matched by the
 * normalised county name (so "Murang'a" and "Muranga" are the same county).
 *
 * The default fallback (no farm location and no preference) is Kiambu in the
 * Central Highlands and is ALWAYS flagged as a fallback — never presented as
 * the farmer's real location and never as live GPS.
 */
return [
    'default' => ['county' => 'Kiambu', 'region_code' => 'central_highlands'],

    'regions' => [
        'central_highlands' => [
            'labels' => ['en' => 'Central Highlands', 'sw' => 'Nyanda za Juu za Kati', 'sheng' => 'Central Highlands'],
            'normals' => 'Central', 'anchor' => 'Kiambu',
            'rain_seasons' => [
                'en' => 'Long rains March–May, short rains October–December; cool nights in June–August.',
                'sw' => 'Masika Machi–Mei, vuli Oktoba–Desemba; usiku wa baridi Juni–Agosti.',
                'sheng' => 'Long rains ni Machi–Mei, short rains Oktoba–Desemba; usiku ni baridi Juni–Agosti.',
            ],
        ],
        'nairobi_metro' => [
            'labels' => ['en' => 'Nairobi Metro', 'sw' => 'Jiji la Nairobi', 'sheng' => 'Nairobi Metro'],
            'normals' => 'Nairobi', 'anchor' => 'Nairobi',
            'rain_seasons' => [
                'en' => 'Long rains March–May, short rains October–December; dry and cool mid-year.',
                'sw' => 'Masika Machi–Mei, vuli Oktoba–Desemba; kiangazi na baridi katikati ya mwaka.',
                'sheng' => 'Mvua kubwa Machi–Mei, ndogo Oktoba–Desemba; katikati ya mwaka ni kavu na baridi.',
            ],
        ],
        'mt_kenya_east' => [
            'labels' => ['en' => 'Mt Kenya East', 'sw' => 'Mashariki mwa Mlima Kenya', 'sheng' => 'Mt Kenya East'],
            'normals' => 'Central', 'anchor' => 'Meru',
            'rain_seasons' => [
                'en' => 'Short rains October–December are the main season; long rains March–May.',
                'sw' => 'Vuli Oktoba–Desemba ndio msimu mkuu; masika Machi–Mei.',
                'sheng' => 'Short rains Oktoba–Desemba ndio msimu kubwa; long rains Machi–Mei.',
            ],
        ],
        'eastern_drylands' => [
            'labels' => ['en' => 'Eastern Drylands', 'sw' => 'Nyanda Kame za Mashariki', 'sheng' => 'Eastern Drylands'],
            'normals' => 'Eastern', 'anchor' => 'Machakos',
            'rain_seasons' => [
                'en' => 'Short rains October–December are most reliable; hot and dry January–February and June–September.',
                'sw' => 'Vuli Oktoba–Desemba ni za kutegemewa zaidi; joto na ukame Januari–Februari na Juni–Septemba.',
                'sheng' => 'Short rains Oktoba–Desemba ndio za kutegemea; kuna joto na ukame Januari–Februari na Juni–Septemba.',
            ],
        ],
        'coast' => [
            'labels' => ['en' => 'Coast', 'sw' => 'Pwani', 'sheng' => 'Coast'],
            'normals' => 'Coast', 'anchor' => 'Kilifi',
            'rain_seasons' => [
                'en' => 'Main rains April–June, lighter rains October–November; hot and humid all year.',
                'sw' => 'Mvua kuu Aprili–Juni, mvua chache Oktoba–Novemba; joto na unyevu mwaka mzima.',
                'sheng' => 'Mvua kubwa Aprili–Juni, kidogo Oktoba–Novemba; ni joto na unyevu mwaka mzima.',
            ],
        ],
        'north_eastern_arid' => [
            'labels' => ['en' => 'North Eastern Arid', 'sw' => 'Kaskazini Mashariki (Kame)', 'sheng' => 'North Eastern'],
            'normals' => 'North Eastern', 'anchor' => 'Garissa',
            'rain_seasons' => [
                'en' => 'Short, erratic rains April–May and October–November; very hot and dry otherwise.',
                'sw' => 'Mvua fupi zisizotabirika Aprili–Mei na Oktoba–Novemba; joto kali na ukame nyakati nyingine.',
                'sheng' => 'Mvua kidogo na haitabiriki Aprili–Mei na Oktoba–Novemba; time zingine ni joto kali na ukame.',
            ],
        ],
        'northern_rangelands' => [
            'labels' => ['en' => 'Northern Rangelands', 'sw' => 'Nyanda za Malisho za Kaskazini', 'sheng' => 'Northern Rangelands'],
            'normals' => 'North Eastern', 'anchor' => 'Isiolo',
            'rain_seasons' => [
                'en' => 'Low, erratic rainfall in April–May and November; strong winds and high heat are common.',
                'sw' => 'Mvua chache zisizotabirika Aprili–Mei na Novemba; upepo mkali na joto kali ni kawaida.',
                'sheng' => 'Mvua ni kidogo Aprili–Mei na Novemba; upepo mkali na joto ni kawaida.',
            ],
        ],
        'rift_highlands' => [
            'labels' => ['en' => 'Rift Valley Highlands', 'sw' => 'Nyanda za Juu za Bonde la Ufa', 'sheng' => 'Rift Highlands'],
            'normals' => 'Rift Valley', 'anchor' => 'Nakuru',
            'rain_seasons' => [
                'en' => 'One long season March–September in the west, bimodal near Nakuru; frost risk on high ground.',
                'sw' => 'Msimu mmoja mrefu Machi–Septemba upande wa magharibi, misimu miwili karibu na Nakuru; hatari ya barafu sehemu za juu.',
                'sheng' => 'Msimu mmoja mrefu Machi–Septemba upande wa west, misimu mbili karibu na Nakuru; sehemu za juu kuna risk ya frost.',
            ],
        ],
        'rift_drylands' => [
            'labels' => ['en' => 'Rift Valley Drylands', 'sw' => 'Nyanda Kame za Bonde la Ufa', 'sheng' => 'Rift Drylands'],
            'normals' => 'Rift Valley', 'anchor' => 'Kajiado',
            'rain_seasons' => [
                'en' => 'Two short rainy seasons, March–May and October–December; long dry spells and heat.',
                'sw' => 'Misimu miwili mifupi ya mvua, Machi–Mei na Oktoba–Desemba; vipindi virefu vya ukame na joto.',
                'sheng' => 'Misimu mbili fupi za mvua, Machi–Mei na Oktoba–Desemba; ukame mrefu na joto.',
            ],
        ],
        'lake_basin' => [
            'labels' => ['en' => 'Lake Victoria Basin', 'sw' => 'Bonde la Ziwa Victoria', 'sheng' => 'Lake Basin'],
            'normals' => 'Nyanza', 'anchor' => 'Kisumu',
            'rain_seasons' => [
                'en' => 'Long rains March–June, short rains September–November; warm and humid with afternoon storms.',
                'sw' => 'Masika Machi–Juni, vuli Septemba–Novemba; joto na unyevu, dhoruba za mchana.',
                'sheng' => 'Long rains Machi–Juni, short rains Septemba–Novemba; ni joto na unyevu, na storms za mchana.',
            ],
        ],
        'gusii_highlands' => [
            'labels' => ['en' => 'Gusii Highlands', 'sw' => 'Nyanda za Juu za Gusii', 'sheng' => 'Gusii Highlands'],
            'normals' => 'Nyanza', 'anchor' => 'Kisii',
            'rain_seasons' => [
                'en' => 'Rain in most months, peaking March–May and September–November; high disease pressure.',
                'sw' => 'Mvua karibu kila mwezi, kilele Machi–Mei na Septemba–Novemba; magonjwa ya mimea ni mengi.',
                'sheng' => 'Mvua karibu kila mwezi, mingi Machi–Mei na Septemba–Novemba; magonjwa ya mimea ni mengi.',
            ],
        ],
        'western' => [
            'labels' => ['en' => 'Western', 'sw' => 'Magharibi', 'sheng' => 'Western'],
            'normals' => 'Western', 'anchor' => 'Kakamega',
            'rain_seasons' => [
                'en' => 'Wet most of the year, peaking March–May; afternoon thunderstorms are common.',
                'sw' => 'Mvua sehemu kubwa ya mwaka, kilele Machi–Mei; radi za mchana ni kawaida.',
                'sheng' => 'Mvua karibu mwaka mzima, mingi Machi–Mei; thunderstorms za mchana ni kawaida.',
            ],
        ],
    ],

    /* County → region_code. All 47 counties of Kenya, canonical spelling. */
    'counties' => [
        'Kiambu' => 'central_highlands', "Murang'a" => 'central_highlands', 'Nyeri' => 'central_highlands',
        'Kirinyaga' => 'central_highlands', 'Nyandarua' => 'central_highlands',
        'Nairobi' => 'nairobi_metro',
        'Meru' => 'mt_kenya_east', 'Embu' => 'mt_kenya_east', 'Tharaka-Nithi' => 'mt_kenya_east',
        'Machakos' => 'eastern_drylands', 'Makueni' => 'eastern_drylands', 'Kitui' => 'eastern_drylands',
        'Mombasa' => 'coast', 'Kilifi' => 'coast', 'Kwale' => 'coast', 'Lamu' => 'coast',
        'Tana River' => 'coast', 'Taita-Taveta' => 'coast',
        'Garissa' => 'north_eastern_arid', 'Wajir' => 'north_eastern_arid', 'Mandera' => 'north_eastern_arid',
        'Marsabit' => 'northern_rangelands', 'Isiolo' => 'northern_rangelands', 'Turkana' => 'northern_rangelands',
        'Samburu' => 'northern_rangelands',
        'Nakuru' => 'rift_highlands', 'Uasin Gishu' => 'rift_highlands', 'Nandi' => 'rift_highlands',
        'Kericho' => 'rift_highlands', 'Bomet' => 'rift_highlands', 'Elgeyo-Marakwet' => 'rift_highlands',
        'Laikipia' => 'rift_highlands', 'Narok' => 'rift_highlands',
        'Kajiado' => 'rift_drylands', 'Baringo' => 'rift_drylands', 'West Pokot' => 'rift_drylands',
        'Kisumu' => 'lake_basin', 'Siaya' => 'lake_basin', 'Homa Bay' => 'lake_basin', 'Migori' => 'lake_basin',
        'Kisii' => 'gusii_highlands', 'Nyamira' => 'gusii_highlands',
        'Kakamega' => 'western', 'Bungoma' => 'western', 'Busia' => 'western', 'Vihiga' => 'western',
        'Trans Nzoia' => 'western',
    ],
];
