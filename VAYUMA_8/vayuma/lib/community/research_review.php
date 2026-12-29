<?php

/**
 * Human editorial review of stored research records (community_research_sources).
 *
 * This is the only path that turns a stored research record into a reviewed decision.
 * Callers are the authenticated admin endpoint (api/admin/community/review_source.php),
 * which enforces session, admin-panel access and CSRF before calling in here.
 *
 * Rules:
 *  - Text eligibility, image rights and geographic verification are three separate decisions.
 *  - A public-feed eligible row needs: editorial 'approved', terms 'reviewed_allowed', and an
 *    image state the public reader accepts. Nothing here can make a row eligible on its own.
 *  - An image is kept only as 'verified_reusable', and only when the stored row already carries
 *    a verified per-image grant (source_image_url, image_licence and image_verified_at). Any other
 *    image decision drops the image and leaves a text card, which does not need image rights.
 *  - Geographic verification is explicit. 'verified' needs country KE, a meaningful basis and an
 *    optional county from the closed Kenya list. Nothing is inferred from article text.
 *  - Every applied decision is written with the before and after state to
 *    community_research_policy_audit, in the same transaction, using compare-and-set on the
 *    values that were read, so a concurrent change makes the write fail instead of overwriting.
 *
 * Pure functions (validation and after-state) have no database access and are unit tested.
 */

require_once __DIR__ . '/research_policy.php';
require_once __DIR__ . '/kenya_counties.php';

const VAYUMA_RESEARCH_REVIEW_POLICY_VERSION = 'editorial-2026-12-28';
const VAYUMA_RESEARCH_GEO_BASIS_MIN = 20;
const VAYUMA_RESEARCH_GEO_BASIS_MAX = 255;
const VAYUMA_RESEARCH_REVIEW_NOTE_MAX = 500;

/** Basis phrases that name a place but do not justify a verification on their own. */
const VAYUMA_RESEARCH_GEO_GENERIC_BASIS = ['kenya', 'kenyan', 'east africa', 'africa', 'nairobi', 'county', 'kenya county'];

/** Columns read for a review (also the audit snapshot source). */
const VAYUMA_RESEARCH_REVIEW_STATE_COLUMNS = [
    'editorial_status', 'source_terms_status', 'image_rights_status', 'public_feed_eligible',
    'content_format', 'policy_reason', 'source_image_url', 'image_licence', 'image_verified_at',
    'geo_country_code', 'geo_county', 'geo_verification', 'geo_basis', 'geo_verified_at',
];

/** Image columns cleared whenever the record becomes a text card. */
const VAYUMA_RESEARCH_IMAGE_COLUMNS = [
    'source_image_url', 'image_host', 'image_width', 'image_height', 'image_content_type', 'image_licence',
    'image_kind', 'image_rights_basis', 'image_verified_at', 'image_attribution',
];

/**
 * Validate and normalise one review request. Returns the decision, or an error code string.
 *
 * Input keys: external_id, editorial_status, source_terms_status, image_rights_status,
 * public_feed_eligible (bool, optional), review_note (optional), geo_verification (optional:
 * 'verified' | 'unverified'; omitted keeps the stored value), geo_country_code (must be KE when
 * verifying), geo_county (optional, Kenya list), geo_basis (required when verifying).
 *
 * @param array<string,mixed> $input
 * @return array<string,mixed>|string
 */
function vayuma_research_review_normalize(array $input): array|string
{
    $id = (string)($input['external_id'] ?? '');
    if (!preg_match('/^[a-f0-9]{64}$/D', $id)) return 'invalid_external_id';
    $editorial = (string)($input['editorial_status'] ?? '');
    if (!in_array($editorial, ['approved', 'rejected'], true)) return 'invalid_editorial_status';
    $terms = (string)($input['source_terms_status'] ?? '');
    if (!in_array($terms, ['reviewed_allowed', 'not_allowed'], true)) return 'invalid_terms_status';
    $rights = (string)($input['image_rights_status'] ?? '');
    if (!in_array($rights, ['verified_reusable', 'not_provided', 'not_reusable'], true)) return 'invalid_image_rights';

    $note = trim((string)($input['review_note'] ?? ''));
    $note = function_exists('mb_substr') ? mb_substr($note, 0, VAYUMA_RESEARCH_REVIEW_NOTE_MAX, 'UTF-8') : substr($note, 0, VAYUMA_RESEARCH_REVIEW_NOTE_MAX);

    // Eligibility is recomputed from the gates; a request that asks for eligibility the gates
    // do not allow is refused rather than silently downgraded.
    $eligible = filter_var($input['public_feed_eligible'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $gatesPass = $editorial === 'approved' && $terms === 'reviewed_allowed';
    if ($eligible && !$gatesPass) return 'eligibility_gates_not_satisfied';

    $geoMode = array_key_exists('geo_verification', $input) ? (string)$input['geo_verification'] : 'keep';
    if (!in_array($geoMode, ['keep', 'verified', 'unverified'], true)) return 'invalid_geo_verification';
    $geo = ['mode' => $geoMode, 'country' => null, 'county' => null, 'basis' => null];
    if ($geoMode === 'verified') {
        $country = strtoupper(trim((string)($input['geo_country_code'] ?? '')));
        if ($country !== 'KE') return 'geo_country_must_be_ke';
        $county = trim((string)($input['geo_county'] ?? ''));
        if ($county !== '' && !in_array($county, vayuma_cm_kenya_county_names(), true)) return 'invalid_geo_county';
        $basis = trim((string)($input['geo_basis'] ?? ''));
        $basis = function_exists('mb_substr') ? mb_substr($basis, 0, VAYUMA_RESEARCH_GEO_BASIS_MAX, 'UTF-8') : substr($basis, 0, VAYUMA_RESEARCH_GEO_BASIS_MAX);
        $length = function_exists('mb_strlen') ? mb_strlen($basis, 'UTF-8') : strlen($basis);
        if (in_array(strtolower(trim($basis, " .\t")), VAYUMA_RESEARCH_GEO_GENERIC_BASIS, true)) return 'geo_basis_not_specific';
        if ($length < VAYUMA_RESEARCH_GEO_BASIS_MIN) return 'geo_basis_required';
        $geo['country'] = 'KE';
        $geo['county'] = $county !== '' ? $county : null;
        $geo['basis'] = $basis;
    }

    return [
        'external_id' => $id,
        'editorial_status' => $editorial,
        'source_terms_status' => $terms,
        'image_rights_status' => $rights,
        'public_feed_eligible' => $gatesPass,
        'review_note' => $note,
        'geo' => $geo,
    ];
}

/**
 * Compute the stored state after a decision, from the stored state before it. Pure.
 *
 * @param array<string,mixed> $before  row values (see VAYUMA_RESEARCH_REVIEW_STATE_COLUMNS)
 * @param array<string,mixed> $decision output of vayuma_research_review_normalize()
 * @return array<string,mixed>|string   the after state, or an error code
 */
function vayuma_research_review_after_state(array $before, array $decision, string $nowUtc): array|string
{
    $after = [];
    $after['editorial_status'] = $decision['editorial_status'];
    $after['source_terms_status'] = $decision['source_terms_status'];
    $after['public_feed_eligible'] = $decision['public_feed_eligible'] ? 1 : 0;
    $after['policy_reason'] = 'editorial_' . $decision['editorial_status'];

    $rights = $decision['image_rights_status'];
    if ($rights === 'verified_reusable') {
        // Only a row that already holds a verified per-image grant can keep its image.
        $hasGrant = trim((string)($before['source_image_url'] ?? '')) !== ''
            && trim((string)($before['image_licence'] ?? '')) !== ''
            && trim((string)($before['image_verified_at'] ?? '')) !== '';
        if (!$hasGrant) return 'image_grant_missing';
        $after['image_rights_status'] = 'verified_reusable';
        $after['content_format'] = 'image';
        foreach (VAYUMA_RESEARCH_IMAGE_COLUMNS as $column) {
            $after[$column] = $before[$column] ?? null;
        }
    } else {
        // 'not_provided' and 'not_reusable' both make a text card: the image is removed and the
        // text remains publishable under the text rules.
        $after['image_rights_status'] = 'not_provided';
        $after['content_format'] = 'text';
        foreach (VAYUMA_RESEARCH_IMAGE_COLUMNS as $column) {
            $after[$column] = null;
        }
    }

    $geo = $decision['geo'];
    if ($geo['mode'] === 'verified') {
        $after['geo_country_code'] = 'KE';
        $after['geo_county'] = $geo['county'];
        $after['geo_verification'] = 'verified';
        $after['geo_basis'] = $geo['basis'];
        $after['geo_verified_at'] = $nowUtc;
    } elseif ($geo['mode'] === 'unverified') {
        $after['geo_country_code'] = null;
        $after['geo_county'] = null;
        $after['geo_verification'] = 'unverified';
        $after['geo_basis'] = null;
        $after['geo_verified_at'] = null;
    } else {
        foreach (['geo_country_code', 'geo_county', 'geo_verification', 'geo_basis', 'geo_verified_at'] as $column) {
            $after[$column] = $before[$column] ?? null;
        }
    }
    return $after;
}

/**
 * Snapshot of the audited fields, as stored in the audit JSON. Never includes excerpts,
 * titles, URLs or reviewer identity beyond the audit row's own actor column.
 *
 * @param array<string,mixed> $row
 * @return array<string,mixed>
 */
function vayuma_research_review_snapshot(array $row): array
{
    $snapshot = [];
    foreach (VAYUMA_RESEARCH_REVIEW_STATE_COLUMNS as $column) {
        if ($column === 'source_image_url') {
            // Record only whether an image grant exists, not the URL itself.
            $snapshot['has_image_candidate'] = trim((string)($row[$column] ?? '')) !== '';
            continue;
        }
        $value = $row[$column] ?? null;
        // Normalise storage types so a value read back from TiDB compares equal to the value written.
        $snapshot[$column] = match ($column) {
            'public_feed_eligible' => $value === null ? null : (int)$value,
            default => $value === null ? null : (string)$value,
        };
    }
    return $snapshot;
}

/** Equality on the audited snapshot (both sides normalised by vayuma_research_review_snapshot). */
function vayuma_research_review_same(array $a, array $b): bool
{
    ksort($a);
    ksort($b);
    return $a === $b;
}

/** Columns read under lock: the audited state plus the image fields a "keep" must preserve. */
function vayuma_research_review_read_columns(): array
{
    return array_values(array_unique(array_merge(VAYUMA_RESEARCH_REVIEW_STATE_COLUMNS, VAYUMA_RESEARCH_IMAGE_COLUMNS)));
}

/**
 * Apply one reviewed decision inside a single transaction, with audit.
 *
 * The row is read with FOR UPDATE, the UPDATE is guarded by the values read, and the row is
 * read back and compared with the intended after state before the audit row is written. The
 * read-back check does not rely on affected-row counts, which report zero for a no-op update.
 *
 * @param array<string,mixed> $decision output of vayuma_research_review_normalize()
 * @return array{ok:bool, error:?string, before?:array, after?:array}
 */
function vayuma_research_review_apply(mysqli $conn, array $decision, int $reviewerId, string $nowUtc): array
{
    if ($reviewerId < 1) return ['ok' => false, 'error' => 'reviewer_required'];
    $externalId = (string)$decision['external_id'];
    $readColumns = vayuma_research_review_read_columns();
    $columnList = implode(', ', $readColumns);
    $guardColumns = ['editorial_status', 'source_terms_status', 'image_rights_status', 'public_feed_eligible',
        'policy_reason', 'geo_country_code', 'geo_county', 'geo_verification'];

    $conn->begin_transaction();
    try {
        $select = $conn->prepare("SELECT {$columnList} FROM community_research_sources WHERE external_id = ? LIMIT 1 FOR UPDATE");
        if (!$select) throw new RuntimeException('review_prepare_failed');
        $select->bind_param('s', $externalId);
        $select->execute();
        $row = $select->get_result()->fetch_assoc();
        $select->close();
        if (!is_array($row)) {
            $conn->rollback();
            return ['ok' => false, 'error' => 'source_not_found'];
        }

        $after = vayuma_research_review_after_state($row, $decision, $nowUtc);
        if (is_string($after)) {
            $conn->rollback();
            return ['ok' => false, 'error' => $after];
        }
        $before = vayuma_research_review_snapshot($row);
        $afterSnapshot = vayuma_research_review_snapshot($after + $row);

        // Write: every column the decision sets, guarded by the values that were read.
        $setColumns = array_keys($after);
        $setSql = implode(', ', array_map(static fn(string $c): string => "{$c} = ?", $setColumns));
        $guardSql = implode(' AND ', array_map(static fn(string $c): string => "COALESCE({$c}, '') = ?", $guardColumns));
        $update = $conn->prepare("UPDATE community_research_sources SET {$setSql}, reviewed_by = ?, reviewed_at = ?, review_note = ?
            WHERE external_id = ? AND {$guardSql}");
        if (!$update) throw new RuntimeException('review_prepare_failed');
        $values = [];
        foreach ($setColumns as $c) {
            $values[] = $after[$c];
        }
        $values[] = $reviewerId;
        $values[] = $nowUtc;
        $values[] = (string)$decision['review_note'];
        $values[] = $externalId;
        foreach ($guardColumns as $c) {
            $values[] = (string)($row[$c] ?? '');
        }
        $bound = [];
        foreach ($values as $v) {
            $bound[] = is_int($v) ? $v : (is_float($v) ? $v : ($v === null ? null : (string)$v));
        }
        $update->bind_param(vayuma_research_bind_types_nullable($bound), ...$bound);
        if (!$update->execute()) throw new RuntimeException('review_update_failed');
        $update->close();

        // Read back and verify the stored row now holds the intended after state.
        $check = $conn->prepare("SELECT {$columnList} FROM community_research_sources WHERE external_id = ? LIMIT 1");
        if (!$check) throw new RuntimeException('review_prepare_failed');
        $check->bind_param('s', $externalId);
        $check->execute();
        $stored = $check->get_result()->fetch_assoc();
        $check->close();
        if (!is_array($stored) || !vayuma_research_review_same(vayuma_research_review_snapshot($stored), vayuma_research_review_snapshot($after + $row))) {
            $conn->rollback();
            return ['ok' => false, 'error' => 'conflicting_update'];
        }

        $audit = $conn->prepare('INSERT INTO community_research_policy_audit
            (external_id, policy_version, actor_user_id, before_state, after_state, created_at)
            VALUES (?, ?, ?, ?, ?, ?)');
        if (!$audit) throw new RuntimeException('audit_prepare_failed');
        $beforeJson = json_encode($before, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $afterJson = json_encode($afterSnapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $version = VAYUMA_RESEARCH_REVIEW_POLICY_VERSION;
        $audit->bind_param('ssisss', $externalId, $version, $reviewerId, $beforeJson, $afterJson, $nowUtc);
        if (!$audit->execute()) throw new RuntimeException('audit_write_failed');
        $audit->close();

        $conn->commit();
        return ['ok' => true, 'error' => null, 'before' => $before, 'after' => $afterSnapshot];
    } catch (Throwable $error) {
        $conn->rollback();
        // Class name only: messages can carry SQL or row data.
        return ['ok' => false, 'error' => 'review_failed:' . get_class($error)];
    }
}

/** mysqli bind types for a mixed list that may contain nulls (null binds as a string type). */
function vayuma_research_bind_types_nullable(array $values): string
{
    $types = '';
    foreach ($values as $v) {
        $types .= is_int($v) ? 'i' : (is_float($v) ? 'd' : 's');
    }
    return $types;
}

/**
 * Read-only queue for the reviewer. Limited columns; never returns reviewer identity.
 *
 * @return list<array<string,mixed>>
 */
function vayuma_research_review_list(mysqli $conn, string $status, int $limit): array
{
    $allowed = ['needs_review' => "editorial_status = 'needs_review'", 'approved' => "editorial_status = 'approved'",
        'rejected' => "editorial_status = 'rejected'", 'all' => '1 = 1'];
    if (!isset($allowed[$status])) return [];
    $limit = max(1, min(100, $limit));
    $sql = "SELECT external_id, source_name, source_url, title, excerpt, published_at, category,
            editorial_status, source_terms_status, image_rights_status, content_format, public_feed_eligible,
            policy_reason, source_image_url, image_licence, geo_country_code, geo_county, geo_verification,
            geo_basis, geo_verified_at, reviewed_at, review_note
        FROM community_research_sources WHERE {$allowed[$status]}
        ORDER BY COALESCE(published_at, harvested_at) DESC, external_id DESC LIMIT {$limit}";
    $result = $conn->query($sql);
    if (!$result) return [];
    $rows = [];
    while ($row = $result->fetch_assoc()) {
        $rows[] = $row;
    }
    $result->free();
    return $rows;
}
