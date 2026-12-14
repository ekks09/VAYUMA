<?php
/**
 * VAYUMA community knowledge seeder (T64).
 *
 * Ships the SAME idempotent SQL that is delivered in chat: 182 real farming
 * facts (KALRO, ILRI, CIMMYT, CIP, ICRISAT, IITA, icipe, IWMI, CIFOR-ICRAF,
 * KEFRI, KMFRI, Farmers Trend) x 47 counties x 6 season editions -> 50,000
 * community posts with credited photography. Seed once via Staff Access >
 * "Seed community"; safe to re-run (seed_key unique keys).
 */
declare(strict_types=1);

function vayuma_ck_sql(): string
{
    $sql = file_get_contents(__DIR__ . '/../database/migrations/community/community_knowledge_seed.sql');
    return $sql === false ? '' : $sql;
}

function vayuma_ck_seed(mysqli $conn, int $target = 50000): array
{
    $out = ['seeded' => 0, 'have' => 0, 'errors' => []];
    if ($target > 50000) {
        $target = 50000;
    }
    $before = 0;
    $res = $conn->query('SELECT COUNT(*) AS c FROM community_posts');
    if ($res instanceof mysqli_result) {
        $row = $res->fetch_assoc();
        $before = (int) ($row['c'] ?? 0);
        $res->free();
    }
    $sql = vayuma_ck_sql();
    if ($sql === '') {
        $out['errors'][] = 'knowledge seed SQL missing';
        return $out;
    }
    if ($conn->multi_query($sql)) {
        do {
            if ($r = $conn->store_result()) {
                $r->free();
            }
        } while ($conn->more_results() && $conn->next_result());
        if ($conn->errno) {
            $out['errors'][] = 'knowledge seed: ' . $conn->error;
        }
    } else {
        $out['errors'][] = 'knowledge seed: ' . $conn->error;
    }
    $res = $conn->query('SELECT COUNT(*) AS c FROM community_posts');
    if ($res instanceof mysqli_result) {
        $row = $res->fetch_assoc();
        $out['have'] = (int) ($row['c'] ?? 0);
        $res->free();
    }
    $out['seeded'] = max(0, $out['have'] - $before);
    return $out;
}
