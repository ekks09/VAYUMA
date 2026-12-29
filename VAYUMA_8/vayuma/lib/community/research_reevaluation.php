<?php
/**
 * Editorial re-evaluation lifecycle for community_research_sources.
 *
 * STATUS (release, 2026-12-28): DORMANT BY DECISION. No runtime caller exists, and none is
 * needed for this release: no policy change is pending (VAYUMA_RESEARCH_POLICY_VERSION is current)
 * and every stored decision is made by ingestion rules or by a named reviewer through
 * api/admin/community/review_source.php. Activating it needs: (1) a new policy version that
 * changes a rule, (2) an admin-only trigger in api/admin/community/ that passes the admin gate
 * and CSRF, with the dry run shown to the admin before applying, and (3) the APPLY confirmation.
 * tests/community_feed_provenance_tests.php (section 27) fails if a caller appears without that
 * documentation being updated.
 *
 * When policy changes (see VAYUMA_RESEARCH_POLICY_VERSION) or a source's terms status
 * changes, stored rows can be re-evaluated against the current rules. This file is
 * the planner and the apply step. Rules:
 *  - DRY RUN is the default. Planning never writes.
 *  - Applying needs an explicit actor id and the confirmation token below.
 *  - Rows with reviewed_by set are never touched: a human decision always wins.
 *  - Only editorial_status, source_terms_status, public_feed_eligible and policy_reason
 *    change. Image columns are never changed here (an image needs its own grant and
 *    probe, and read-time output re-checks the grant anyway).
 *  - Bounded: at most VAYUMA_REEVALUATION_MAX_CHANGES changes per run.
 *  - Idempotent: a row whose stored decision already matches is not planned again.
 *  - Compare-and-set: each write only succeeds if the row still holds the values the
 *    plan read, so a concurrent review or harvest wins over a stale plan.
 *  - Every applied change writes an audit row (policy version, before, after, actor).
 */
declare(strict_types=1);

require_once __DIR__ . '/research_policy.php';

const VAYUMA_REEVALUATION_MAX_CHANGES = 500;
const VAYUMA_REEVALUATION_CONFIRM = 'APPLY_REEVALUATION';

/**
 * Plan re-evaluation for stored rows. Pure: no database, no network.
 *
 * @param list<array<string,mixed>> $rows     stored rows (external_id, source_name, title, excerpt,
 *                                            published_at, editorial_status, source_terms_status,
 *                                            public_feed_eligible, policy_reason, reviewed_by)
 * @param list<array<string,mixed>> $sources  manifest sources (id, name, enabled, public_feed_eligible,
 *                                            auto_publish, terms_status)
 * @return array{mode:string,policy_version:string,scanned:int,changes:list<array>,
 *               skipped:array<string,int>,truncated:bool}
 */
function vayuma_research_reevaluate_plan(array $rows, array $sources, int $limit = VAYUMA_REEVALUATION_MAX_CHANGES): array
{
    $limit = max(1, min($limit, VAYUMA_REEVALUATION_MAX_CHANGES));
    $byName = [];
    foreach ($sources as $source) {
        $name = (string)($source['name'] ?? '');
        if ($name !== '') $byName[$name][] = $source;
    }

    $plan = ['mode' => 'dry_run', 'policy_version' => VAYUMA_RESEARCH_POLICY_VERSION, 'scanned' => 0,
        'changes' => [], 'skipped' => [], 'truncated' => false];
    $skip = static function (string $reason) use (&$plan): void {
        $plan['skipped'][$reason] = ($plan['skipped'][$reason] ?? 0) + 1;
    };

    foreach ($rows as $row) {
        $plan['scanned']++;
        $externalId = (string)($row['external_id'] ?? '');
        if ($externalId === '') { $skip('missing_id'); continue; }
        if (($row['reviewed_by'] ?? null) !== null && (string)$row['reviewed_by'] !== '') { $skip('human_reviewed'); continue; }

        // Source resolution by exact name. Ambiguous or unknown names hide the row.
        $matches = $byName[(string)($row['source_name'] ?? '')] ?? [];
        $source = count($matches) === 1 ? $matches[0] : null;
        if ($source === null) {
            $target = ['editorial_status' => 'needs_review', 'source_terms_status' => 'unknown',
                'public_feed_eligible' => 0, 'policy_reason' => 'source_not_resolved'];
        } elseif (empty($source['enabled']) || empty($source['public_feed_eligible'])) {
            $target = ['editorial_status' => 'needs_review', 'source_terms_status' => 'unknown',
                'public_feed_eligible' => 0, 'policy_reason' => 'source_not_enabled'];
        } else {
            $decision = vayuma_research_editorial_decision(
                ['title' => (string)($row['title'] ?? ''), 'excerpt' => (string)($row['excerpt'] ?? ''),
                    'published_at' => $row['published_at'] ?? null, 'image_url' => '', 'image_verified' => false],
                ['auto_publish' => !empty($source['auto_publish']),
                    'terms_status' => (string)($source['terms_status'] ?? 'unknown'), 'image_rights' => 'not_provided']
            );
            $target = ['editorial_status' => $decision['editorial_status'],
                'source_terms_status' => $decision['source_terms_status'],
                'public_feed_eligible' => (int)$decision['public_feed_eligible'],
                'policy_reason' => (string)$decision['policy_reason']];
        }

        $current = [
            'editorial_status' => (string)($row['editorial_status'] ?? ''),
            'source_terms_status' => (string)($row['source_terms_status'] ?? ''),
            'public_feed_eligible' => (int)($row['public_feed_eligible'] ?? 0),
            'policy_reason' => (string)($row['policy_reason'] ?? ''),
        ];
        if ($current === $target) { $skip('already_current'); continue; }
        if (count($plan['changes']) >= $limit) { $plan['truncated'] = true; $skip('over_limit'); continue; }

        $plan['changes'][] = ['external_id' => $externalId, 'before' => $current, 'after' => $target];
    }
    return $plan;
}

/**
 * Apply a plan. Refuses to run without an actor and the confirmation token.
 * The writer is injected: it receives one change and returns true only when the
 * compare-and-set matched exactly one row (see vayuma_research_reevaluate_db_writer).
 *
 * @param callable(array,int,string):bool $write
 * @return array{applied:int,conflicts:int,failed:int}
 */
function vayuma_research_reevaluate_apply(array $plan, int $actorId, string $confirm, callable $write): array
{
    if ($actorId <= 0) throw new InvalidArgumentException('reevaluation_actor_required');
    if ($confirm !== VAYUMA_REEVALUATION_CONFIRM) throw new InvalidArgumentException('reevaluation_not_confirmed');
    if (($plan['mode'] ?? '') !== 'dry_run') throw new InvalidArgumentException('reevaluation_plan_invalid');
    $result = ['applied' => 0, 'conflicts' => 0, 'failed' => 0];
    foreach ($plan['changes'] as $change) {
        try {
            $ok = $write($change, $actorId, (string)$plan['policy_version']);
        } catch (Throwable) {
            $result['failed']++;
            continue;
        }
        if ($ok) $result['applied']++; else $result['conflicts']++;
    }
    return $result;
}

/**
 * Real writer for TiDB. Compare-and-set UPDATE plus audit row, in one transaction
 * owned by the caller. Only the four planned columns are written.
 */
function vayuma_research_reevaluate_db_writer(mysqli $conn): callable
{
    $update = $conn->prepare('UPDATE community_research_sources SET editorial_status=?, source_terms_status=?,
        public_feed_eligible=?, policy_reason=? WHERE external_id=? AND reviewed_by IS NULL
          AND editorial_status=? AND source_terms_status=? AND public_feed_eligible=? AND policy_reason=?');
    $audit = $conn->prepare('INSERT INTO community_research_policy_audit
        (external_id, policy_version, actor_user_id, before_state, after_state, created_at)
        VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())');
    if (!$update || !$audit) throw new RuntimeException('reevaluation_prepare_failed');
    return static function (array $change, int $actorId, string $policyVersion) use ($update, $audit): bool {
        $b = $change['before']; $a = $change['after'];
        $eid = (string)$change['external_id'];
        $update->bind_param('ssissssis', $a['editorial_status'], $a['source_terms_status'],
            $a['public_feed_eligible'], $a['policy_reason'], $eid,
            $b['editorial_status'], $b['source_terms_status'], $b['public_feed_eligible'], $b['policy_reason']);
        if (!$update->execute()) throw new RuntimeException('reevaluation_update_failed');
        if ($update->affected_rows !== 1) return false;
        $before = json_encode($b, JSON_UNESCAPED_UNICODE);
        $after = json_encode($a, JSON_UNESCAPED_UNICODE);
        $audit->bind_param('sssss', $eid, $policyVersion, $actorId, $before, $after);
        if (!$audit->execute()) throw new RuntimeException('reevaluation_audit_failed');
        return true;
    };
}
