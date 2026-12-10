<?php
/**
 * VAYUMA — Soil intelligence & day-to-day practice engine.
 *
 * Deterministic interpretation of live soil conditions (Open-Meteo soil
 * temperature/moisture + forecast) and the farmer's own soil test records,
 * plus a context-aware "practice of the day" picked from the curated
 * KALRO-aligned knowledge base (agro_knowledge_records). Pure logic — no
 * network; safe from pages, APIs and cron. Every insight carries a knowledge
 * slug so the surface can deep-link into the reviewed source record.
 */

/**
 * Interpret live soil conditions into farmer actions.
 *
 * @param float|null $soilTempC   0 cm soil temperature (°C)
 * @param float|null $soilMoist   0-1 cm volumetric soil moisture (m³/m³)
 * @param array      $days        forecast day rows (date, rain_mm, rain_prob_pct, temp_max_c)
 * @return list<array{level:string,title:string,detail:string,kb:string}>
 */
function vayuma_soil_intel(?float $soilTempC, ?float $soilMoist, array $days = []): array
{
    $out = [];
    $rain3d = 0.0;
    foreach (array_slice($days, 0, 3) as $d) {
        if (isset($d['rain_mm']) && is_numeric($d['rain_mm'])) $rain3d += (float)$d['rain_mm'];
    }

    if ($soilMoist !== null) {
        if ($soilMoist < 0.15) {
            $out[] = [
                'level' => 'action',
                'title' => 'Soil is dry at root depth',
                'detail' => 'Hold off planting until rain soaks the root zone (about 15-25 mm) or irrigate first. '
                    . ($rain3d >= 10 ? 'Good rain is expected in the next 3 days — prepare to plant right after.' : 'Little rain is expected in the next 3 days.'),
                'kb' => 'soil-moisture-planting-window',
            ];
        } elseif ($soilMoist >= 0.35) {
            $out[] = [
                'level' => 'action',
                'title' => 'Soil is very wet — protect its structure',
                'detail' => 'Avoid tractor or heavy tillage work while the soil is this wet (compaction risk). Drain waterlogged patches and delay operations until it crumbles rather than smears.',
                'kb' => 'conservation-agriculture',
            ];
        } else {
            $out[] = [
                'level' => 'good',
                'title' => 'Soil moisture is in the working range',
                'detail' => 'Good conditions for planting, weeding and top-dressing. Keep the soil covered with mulch to hold this moisture.',
                'kb' => 'soil-organic-matter',
            ];
        }
    }

    if ($soilTempC !== null) {
        if ($soilTempC < 10.0) {
            $out[] = [
                'level' => 'action',
                'title' => 'Soil is cold for warm-season crops',
                'detail' => 'At about ' . (int)round($soilTempC) . ' °C, maize, beans and tomato germinate slowly and rot risk rises. Delay planting until soil warms above 10-12 °C.',
                'kb' => 'soil-moisture-planting-window',
            ];
        } elseif ($soilTempC >= 30.0) {
            $out[] = [
                'level' => 'watch',
                'title' => 'Hot soil — mulch and moisture matter',
                'detail' => 'Soil near ' . (int)round($soilTempC) . ' °C dries seedbeds fast. Mulch after emergence and prefer afternoon irrigation to cool the root zone.',
                'kb' => 'soil-organic-matter',
            ];
        } else {
            $out[] = [
                'level' => 'good',
                'title' => 'Soil temperature suits germination',
                'detail' => 'About ' . (int)round($soilTempC) . ' °C is a workable seedbed temperature for most Kenyan staples.',
                'kb' => 'soil-testing-ph',
            ];
        }
    }

    return $out;
}

/**
 * Interpret the farmer's own soil test record (soil_test_records.results_json).
 * Defensive key lookup — lab JSON shapes vary. Honest bands only; never a
 * fertiliser prescription (that needs local extension guidance).
 *
 * @param array $record row from soil_test_records (decoded results under 'results')
 */
function vayuma_soil_lab_intel(array $record): array
{
    $results = is_array($record['results'] ?? null) ? $record['results'] : [];
    $pick = static function (array $keys) use ($results): ?float {
        foreach ($keys as $k) {
            foreach ($results as $rk => $rv) {
                if (strcasecmp((string)$rk, $k) === 0 && is_numeric($rv)) return (float)$rv;
            }
        }
        return null;
    };
    $out = [];
    $ph = $pick(['ph', 'pH', 'soil_ph']);
    if ($ph !== null) {
        if ($ph < 5.5) {
            $out[] = ['level' => 'action', 'title' => 'Your soil test shows acidic soil (pH ' . number_format($ph, 1) . ')',
                'detail' => 'Phosphorus availability drops and aluminium toxicity rises at this pH. Discuss lime rates from your test with your extension office before the next planting.',
                'kb' => 'soil-testing-ph'];
        } elseif ($ph > 7.5) {
            $out[] = ['level' => 'watch', 'title' => 'Your soil test shows alkaline soil (pH ' . number_format($ph, 1) . ')',
                'detail' => 'Some micronutrients (iron, zinc) become less available at high pH. Confirm interpretation with your lab or extension office.',
                'kb' => 'soil-testing-ph'];
        } else {
            $out[] = ['level' => 'good', 'title' => 'Your soil pH is in the workable range (' . number_format($ph, 1) . ')',
                'detail' => 'Most Kenyan staples perform across this pH band. Re-test every 2-3 seasons.',
                'kb' => 'soil-testing-ph'];
        }
    }
    $oc = $pick(['organic_carbon', 'organic_c', 'carbon', 'oc', 'org_c']);
    if ($oc !== null && $oc < 1.5) {
        $out[] = ['level' => 'watch', 'title' => 'Low organic carbon in your test',
            'detail' => 'Build organic matter with compost, well-decomposed manure, residue mulch and legume rotations — the cheapest long-term fertility input.',
            'kb' => 'soil-organic-matter'];
    }
    return $out;
}

/**
 * Practice of the day: a deterministic, day-stable pick from the curated
 * knowledge base, biased to practice/soil categories and the farmer's crops.
 *
 * @param array $options {crop?: string, categories?: string[], keywords?: string[]}
 */
function vayuma_practice_of_day($conn, array $options = []): ?array
{
    try {
        require_once __DIR__ . '/agronomy_knowledge.php';
        $categories = $options['categories'] ?? ['practice', 'soil', 'general'];
        $keywords = $options['keywords'] ?? ['soil', 'scout', 'weed', 'spray', 'water', 'harvest', 'records', 'manure'];
        $crop = trim((string)($options['crop'] ?? ''));

        $sql = "SELECT * FROM agro_knowledge_records
                WHERE is_active=1 AND category IN ('practice','soil','general','livestock')
                ORDER BY FIELD(verification_status, 'verified_institutional', 'reviewed_extension', 'vayuma_authored'), id ASC
                LIMIT 60";
        $res = $conn->query($sql);
        $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
        if (!$rows) return null;

        $scored = [];
        foreach ($rows as $row) {
            $score = vayuma_knowledge_score($row, $keywords, $crop);
            if ($crop !== '' && $row['crop_name'] === null) $score += 1; // cross-crop records suit every farm
            if (in_array($row['category'], $categories, true)) $score += 2;
            if ($score > 0) $scored[] = [$score, $row];
        }
        if (!$scored) {
            $scored = array_map(static fn($r) => [1, $r], $rows);
        }
        usort($scored, static fn($a, $b) => [$b[0], $b[1]['id']] <=> [$a[0], $a[1]['id']]);

        // Day-stable rotation across the top picks so the tip changes daily.
        $top = array_slice($scored, 0, 6);
        $idx = ((int)date('z')) % count($top);
        return $top[$idx][1];
    } catch (Throwable $e) {
        error_log('VAYUMA practice-of-day unavailable: ' . $e->getMessage());
        return null;
    }
}
