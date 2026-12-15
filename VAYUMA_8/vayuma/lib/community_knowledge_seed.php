<?php
/**
 * VAYUMA community knowledge seeder (T64).
 *
 * Ships 182 distinct, sourced farming facts as one canonical feed post each.
 * Earlier county × season expansion repeated the same advice up to 282 times;
 * the feed now hides those legacy variants and the seeder no longer creates them.
 * Safe to re-run (seed_key unique keys).
 */
declare(strict_types=1);

function vayuma_ck_sql(): string
{
    $sql = file_get_contents(__DIR__ . '/../database/migrations/community/community_knowledge_seed.sql');
    return $sql === false ? '' : $sql;
}

function vayuma_ck_seed(mysqli $conn, int $target = 182): array
{
    $out = ['seeded' => 0, 'have' => 0, 'errors' => []];
    if ($target > 182) {
        $target = 182;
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
