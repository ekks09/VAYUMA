<?php
/**
 * VAYUMA — Indicative long-term monthly climate normals by Kenyan region.
 *
 * Used ONLY as the last-resort fallback for the farmer weather hero when no
 * live or cached forecast is available (offline upstream, 3-second budget
 * exceeded, first visit before any cache exists). Values are rounded,
 * region-level approximations of the long-term monthly climate pattern —
 * Kenya's bimodal long rains (March–May) and short rains (October–December),
 * the hot, dry north-east and the wetter Lake Victoria basin. They are NOT
 * observations or forecasts, and every surface that shows them labels them
 * "Seasonal norm — live forecast unavailable".
 *
 * Region keys match config/kenya_counties.php. Arrays are January → December.
 *   tmax / tmin  °C mean daily maximum / minimum
 *   rain         mm mean monthly rainfall
 *   humidity     % mean relative humidity
 *   wind         km/h typical daily maximum wind
 */
return [
    'Central' => [
        'tmax' => [25, 26, 26, 24, 23, 22, 21, 21, 24, 24, 23, 23],
        'tmin' => [11, 11, 12, 13, 12, 10, 10, 10, 10, 12, 12, 11],
        'rain' => [35, 40, 90, 220, 170, 30, 25, 30, 30, 110, 150, 70],
        'humidity' => [64, 60, 66, 78, 80, 77, 76, 74, 68, 70, 78, 72],
        'wind' => [11, 12, 12, 10, 9, 10, 10, 11, 12, 12, 11, 11],
    ],
    'Coast' => [
        'tmax' => [32, 32, 32, 31, 29, 28, 28, 28, 29, 30, 31, 32],
        'tmin' => [24, 24, 25, 24, 23, 22, 21, 21, 21, 22, 23, 24],
        'rain' => [30, 15, 55, 155, 240, 90, 65, 65, 65, 90, 95, 70],
        'humidity' => [72, 71, 73, 78, 80, 78, 77, 76, 75, 75, 75, 74],
        'wind' => [16, 16, 15, 14, 15, 17, 17, 17, 17, 16, 14, 15],
    ],
    'Eastern' => [
        'tmax' => [27, 28, 28, 26, 25, 24, 23, 24, 26, 27, 25, 25],
        'tmin' => [14, 14, 15, 16, 14, 12, 12, 12, 13, 15, 15, 14],
        'rain' => [40, 30, 80, 170, 60, 10, 8, 8, 10, 60, 190, 90],
        'humidity' => [62, 58, 63, 74, 72, 68, 67, 64, 58, 60, 75, 70],
        'wind' => [13, 14, 13, 11, 12, 14, 15, 15, 15, 14, 12, 12],
    ],
    'Nairobi' => [
        'tmax' => [26, 27, 27, 25, 24, 23, 22, 23, 25, 26, 24, 24],
        'tmin' => [12, 13, 14, 15, 14, 12, 11, 11, 12, 13, 14, 13],
        'rain' => [55, 45, 75, 190, 140, 35, 15, 20, 25, 50, 135, 75],
        'humidity' => [60, 57, 62, 74, 76, 72, 71, 68, 62, 60, 72, 68],
        'wind' => [13, 14, 13, 12, 11, 12, 13, 14, 15, 15, 13, 13],
    ],
    'North Eastern' => [
        'tmax' => [36, 37, 37, 35, 34, 33, 33, 33, 34, 35, 34, 35],
        'tmin' => [22, 23, 24, 24, 24, 23, 22, 22, 22, 23, 23, 22],
        'rain' => [5, 5, 20, 70, 25, 3, 3, 2, 3, 40, 80, 25],
        'humidity' => [48, 45, 50, 60, 58, 55, 54, 52, 50, 55, 62, 55],
        'wind' => [17, 17, 16, 14, 18, 22, 23, 22, 21, 17, 14, 15],
    ],
    'Nyanza' => [
        'tmax' => [30, 31, 30, 28, 28, 27, 27, 28, 29, 30, 29, 29],
        'tmin' => [16, 17, 17, 17, 17, 16, 15, 15, 16, 16, 16, 16],
        'rain' => [70, 90, 140, 200, 160, 90, 60, 80, 80, 90, 110, 90],
        'humidity' => [62, 60, 66, 72, 72, 68, 66, 66, 64, 64, 68, 66],
        'wind' => [11, 11, 11, 10, 10, 10, 11, 11, 11, 11, 10, 10],
    ],
    'Rift Valley' => [
        'tmax' => [27, 28, 28, 25, 24, 23, 22, 23, 25, 25, 25, 26],
        'tmin' => [9, 9, 10, 11, 11, 10, 10, 10, 9, 10, 10, 9],
        'rain' => [30, 40, 70, 140, 130, 90, 110, 120, 80, 60, 60, 40],
        'humidity' => [55, 52, 58, 70, 72, 70, 72, 72, 65, 62, 66, 60],
        'wind' => [12, 13, 13, 11, 11, 12, 12, 12, 12, 12, 11, 11],
    ],
    'Western' => [
        'tmax' => [29, 29, 28, 27, 26, 25, 25, 25, 26, 27, 27, 28],
        'tmin' => [13, 14, 14, 15, 15, 14, 14, 14, 14, 14, 14, 13],
        'rain' => [80, 100, 160, 260, 230, 150, 150, 180, 160, 160, 140, 100],
        'humidity' => [62, 62, 68, 76, 78, 74, 73, 74, 70, 70, 72, 66],
        'wind' => [9, 9, 9, 8, 8, 9, 9, 9, 9, 9, 8, 8],
    ],
];
