<?php
/**
 * VAYUMA — deterministic agronomy rules: context tips + next-action analyzer.
 *
 * Tips are matched by (crop, activity) from vayuma_agronomy_advice when the
 * table is present, with a built-in fallback so the digest worker and the
 * insights endpoint never go silent. Next-action analysis follows fixed
 * interval rules (planting +14d -> weeding, weeding +14d -> second weeding,
 * fertilizer windows, harvest readiness) over the farmer's real logs.
 */

if (is_file(__DIR__ . '/schema_guard.php')) {
    require_once __DIR__ . '/schema_guard.php';
}

if (!function_exists('vayuma_agro_tip_for')) {
    /** One contextual tip for a (crop, activity) pair. */
    function vayuma_agro_tip_for($conn, string $cropType, string $activityType, string $lang = 'en'): ?string
    {
        $fallback = [
            'beans|weeding' => ['en' => 'Ideal manual weeding for beans is 2 weeks after emergence to avoid root damage.',
                                'sw' => 'Kupalilia maharagwe kwa mkono hufaa wiki 2 baada ya kumea ili kuepuka kuharibu mizizi.'],
            'beans|planting' => ['en' => 'Plant beans with the first reliable rains; space seeds 20 cm apart in rows 45 cm apart.',
                                 'sw' => 'Panda maharagwe na mvua ya kwanza ya kuaminika; weka mbali sm 20 kwenye mistari sm 45.'],
            'maize|weeding' => ['en' => 'Weed maize at 2–3 weeks after emergence and again at 5–6 weeks for the best yield response.',
                                'sw' => 'Kupalilia mahindi wiki 2–3 baada ya kumea na tena wiki 5–6 kwa mazuri zaidi.'],
            'maize|fertilizer' => ['en' => 'Top-dress maize at 4–6 weeks with CAN; apply when the soil is moist, never on dry leaves.',
                                   'sw' => 'Weka mbolea ya CAN mahindi wiki 4–6; wakati udongo ni mvua, kamwe usiwaweke juu ya majani makavu.'],
            'maize|planting' => ['en' => 'Plant maize at the onset of rains, 2–3 seeds per hole, 25 cm apart.',
                                 'sw' => 'Panda mahindi mwanzoni mwa mvua, mbegu 2–3 kwenye shimo, sm 25.'],
            'maize|harvest' => ['en' => 'Harvest maize when the husks dry and the milk line has descended; store only fully dry grain.',
                                'sw' => 'Vuna mahindi maganda yanapokauka; hifadhi nafaka zilizokauka kabisa tu.'],
            'beans|harvest' => ['en' => 'Pick beans in dry weather to avoid mould; thresh on a clean surface.',
                                'sw' => 'Chagua maharagwe siku za ukavu ili kuepuka ukungu; piga juu ya uso safi.'],
            '*|pest_control' => ['en' => 'Scout the crop edges first — pest pressure starts there. Treat only past the economic threshold.',
                                 'sw' => 'Angalia ukingo wa shamba kwanza — wadudu huanzia huko. Tumia dawa tu pale kiasi kinapozidi.'],
            '*|note' => ['en' => 'Log what you see while you are still in the field — notes with GPS unlock smarter advisories.',
                         'sw' => 'Andika ulichoona shambani — maelezo na GPS hufungua ushauri wenye akili zaidi.'],
        ];
        $key = strtolower(trim($cropType)) . '|' . strtolower(trim($activityType));
        $star = '*|' . strtolower(trim($activityType));
        try {
            // vayuma_agronomy_advice is created by no migration in the repo,
            // so on a normal deployment this prepare threw (1146) on every
            // call before falling back. Probe once per request (cached in
            // schema_guard) and only query when the table actually exists.
            $adviceTableReady = !function_exists('vayuma_schema_has_table')
                || vayuma_schema_has_table($conn, 'vayuma_agronomy_advice');
            $st = $adviceTableReady
                ? $conn->prepare('SELECT tip_en, tip_sw FROM vayuma_agronomy_advice WHERE crop_type = ? AND activity_type = ? LIMIT 1')
                : false;
            if ($st) {
                $c = strtolower(trim($cropType)); $a = strtolower(trim($activityType));
                $st->bind_param('ss', $c, $a);
                $st->execute();
                $row = $st->get_result()->fetch_assoc();
                $st->close();
                if ($row) {
                    $tip = $lang === 'sw' ? ($row['tip_sw'] ?? $row['tip_en'] ?? '') : ($row['tip_en'] ?? '');
                    if ((string)$tip !== '') return (string)$tip;
                }
            }
        } catch (Throwable $e) {
            /* table not provisioned: fall through to the built-in rules */
        }
        if (isset($fallback[$key])) return $fallback[$key][$lang] ?? $fallback[$key]['en'];
        if (isset($fallback[$star])) return $fallback[$star][$lang] ?? $fallback[$star]['en'];
        return null;
    }

    /**
     * Next-action analyzer: last 3-5 logs per active crop + fixed interval
     * rules -> structured, 1-click-schedulable action objects.
     */
    function vayuma_agro_next_actions($conn, int $userId, int $limit = 3): array
    {
        $out = [];
        try {
            $st = $conn->prepare(
                'SELECT fc.id AS crop_id, fc.farm_id, fc.crop_name, fc.crop_category, fc.production_type,
                        fc.planting_date
                   FROM farm_crops fc INNER JOIN farms f ON f.id = fc.farm_id
                  WHERE fc.user_id = ? AND f.status = "active"
                  ORDER BY fc.id DESC LIMIT 12');
            $st->bind_param('i', $userId);
            $st->execute();
            $crops = $st->get_result()->fetch_all(MYSQLI_ASSOC);
            $st->close();
        } catch (Throwable $e) {
            return $out;
        }
        $today = new DateTimeImmutable('today', new DateTimeZone('Africa/Nairobi'));
        foreach ($crops as $crop) {
            if (count($out) >= $limit) break;
            $logs = [];
            try {
                $st = $conn->prepare(
                    'SELECT activity_type, activity_date, completed_at FROM farm_activities
                      WHERE user_id = ? AND (crop_id = ? OR (crop_id IS NULL AND farm_id = ?))
                      ORDER BY COALESCE(completed_at, activity_date) DESC, id DESC LIMIT 5');
                $st->bind_param('iii', $userId, $crop['crop_id'], $crop['farm_id']);
                $st->execute();
                $logs = $st->get_result()->fetch_all(MYSQLI_ASSOC);
                $st->close();
            } catch (Throwable $e) {
                $logs = [];
            }
            $last = [];
            foreach ($logs as $log) {
                $t = strtolower((string)$log['activity_type']);
                if (!isset($last[$t])) $last[$t] = (string)($log['activity_date'] ?? '');
            }
            $cropType = strtolower((string)($crop['crop_category'] ?? ''));
            if ($cropType === '' || $cropType === 'crops') $cropType = strtolower((string)$crop['crop_name']);
            $isPerennial = (string)($crop['production_type'] ?? '') === 'perennial';
            $suggestions = [];
            $day = static function (?string $from) use ($today): ?int {
                if (!$from) return null;
                $d = new DateTimeImmutable($from);
                return (int)$today->diff($d)->format('%r%a');
            };
            $plantAge = $day($crop['planting_date'] ?? null);
            if (!$isPerennial) {
                if ($plantAge === null) {
                    $suggestions[] = ['activity_type' => 'planting', 'priority' => 'high',
                        'note' => 'Set the planting date so every later recommendation is timed correctly.'];
                } else {
                    $weeds = array_values(array_filter(array_map(static fn($l) => strtolower((string)$l['activity_type']) === 'weeding' ? $day($l['activity_date']) : null, $logs), static fn($v) => $v !== null));
                    if ($plantAge >= 14 && count($weeds) === 0) {
                        $suggestions[] = ['activity_type' => 'weeding', 'priority' => 'high',
                            'note' => 'First weeding is due about 2 weeks after emergence.'];
                    } elseif (count($weeds) > 0 && $weeds[0] >= 14 && count($weeds) < 2) {
                        $suggestions[] = ['activity_type' => 'weeding', 'priority' => 'medium',
                            'note' => 'Second weeding is due about 2 weeks after the first.'];
                    }
                    if ($plantAge >= 28 && !isset($last['fertilizer'])) {
                        $suggestions[] = ['activity_type' => 'fertilizer', 'priority' => 'medium',
                            'note' => 'Top-dressing window opens around week 4 after planting.'];
                    }
                    if ($plantAge >= 90 && !isset($last['harvest'])) {
                        $suggestions[] = ['activity_type' => 'harvest', 'priority' => 'medium',
                            'note' => 'Check maturity — harvest readiness usually starts around month 3.'];
                    }
                }
            } elseif (!isset($last['pest_control']) && $plantAge !== null && $plantAge >= 30) {
                $suggestions[] = ['activity_type' => 'pest_control', 'priority' => 'low',
                    'note' => 'Perennials: scout for pests monthly from the field edges.'];
            }
            foreach ($suggestions as $sug) {
                if (count($out) >= $limit) break;
                $out[] = [
                    'crop_id' => (int)$crop['crop_id'],
                    'farm_id' => (int)$crop['farm_id'],
                    'crop_name' => (string)$crop['crop_name'],
                    'activity_type' => $sug['activity_type'],
                    'priority' => $sug['priority'],
                    'note' => $sug['note'],
                    'tip' => vayuma_agro_tip_for($conn, $cropType, $sug['activity_type']),
                    'schedule_payload' => [
                        'farm_id' => (int)$crop['farm_id'],
                        'crop_id' => (int)$crop['crop_id'],
                        'activity_type' => $sug['activity_type'],
                        'due_date' => $today->modify('+1 day')->format('Y-m-d'),
                        'priority' => $sug['priority'],
                        'remind_24h' => 1,
                    ],
                ];
            }
        }
        return $out;
    }
}
