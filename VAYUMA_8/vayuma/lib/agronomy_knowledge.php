<?php
/**
 * VAYUMA — Agronomic knowledge base access + retrieval (Step 4).
 * Structured records with verification provenance; retrieval is structured
 * keyword + crop matching (no external vector dependency required).
 */

const VAYUMA_KNOWLEDGE_STATUSES = ['verified_institutional', 'reviewed_extension', 'vayuma_authored', 'ai_generated', 'pending_review', 'archived'];

function vayuma_knowledge_status_label(string $status): string
{
    $labels = [
        'verified_institutional' => 'Verified institutional guidance',
        'reviewed_extension' => 'Reviewed extension guidance',
        'vayuma_authored' => 'VAYUMA educational material',
        'ai_generated' => 'AI-generated (unverified)',
        'pending_review' => 'Pending review',
        'archived' => 'Archived',
    ];
    return $labels[$status] ?? ucfirst(str_replace('_', ' ', $status));
}

/** Retrieval rank: verified institutional first, AI-generated last. */
function vayuma_knowledge_status_rank(string $status): int
{
    $ranks = ['verified_institutional' => 0, 'reviewed_extension' => 1, 'vayuma_authored' => 2, 'pending_review' => 3, 'archived' => 5, 'ai_generated' => 4];
    return $ranks[$status] ?? 4;
}

/** Structured retrieval for a crop (optionally narrowed to a stage/keywords). */
function vayuma_knowledge_for_crop($conn, string $cropName, int $limit = 8): array
{
    $stmt = $conn->prepare('SELECT * FROM agro_knowledge_records WHERE is_active=1 AND (crop_name=? OR crop_name IS NULL) ORDER BY (crop_name=?) DESC, FIELD(verification_status,"verified_institutional","reviewed_extension","vayuma_authored","pending_review","ai_generated"), updated_at DESC LIMIT ?');
    if (!$stmt) return [];
    $stmt->bind_param('ssi', $cropName, $cropName, $limit);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/** Keyword search across active knowledge with a simple, transparent score.
 * Pure scoring: crop hit > title hit > recommendation hit > content hit. */
function vayuma_knowledge_score(array $record, array $keywords, string $cropName = ''): int
{
    $score = 0;
    if ($cropName !== '' && strcasecmp((string)$record['crop_name'], $cropName) === 0) $score += 4;
    $title = mb_strtolower((string)$record['title']);
    $recommendation = mb_strtolower((string)($record['recommendation'] ?? ''));
    $content = mb_strtolower((string)$record['content']);
    foreach ($keywords as $keyword) {
        $keyword = mb_strtolower(trim($keyword));
        if ($keyword === '') continue;
        if (mb_strpos($title, $keyword) !== false) $score += 3;
        if (mb_strpos($recommendation, $keyword) !== false) $score += 2;
        if (mb_strpos($content, $keyword) !== false) $score += 1;
    }
    return $score;
}

function vayuma_knowledge_search($conn, string $query, int $limit = 10, ?string $category = null, ?string $status = null, string $cropName = ''): array
{
    $keywords = preg_split('/[\s,]+/u', mb_strtolower(trim($query))) ?: [];
    $keywords = array_slice(array_filter($keywords, static fn($k) => mb_strlen($k) >= 2), 0, 12);
    $sql = 'SELECT * FROM agro_knowledge_records WHERE is_active=1';
    $types = '';
    $params = [];
    if ($category !== null && $category !== '') { $sql .= ' AND category=?'; $types .= 's'; $params[] = $category; }
    if ($status !== null && $status !== '') { $sql .= ' AND verification_status=?'; $types .= 's'; $params[] = $status; }
    $sql .= ' LIMIT 200';
    $stmt = $conn->prepare($sql);
    if (!$stmt) return [];
    if ($types !== '') $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $scored = [];
    foreach ($rows as $record) {
        $score = vayuma_knowledge_score($record, $keywords, $cropName);
        if ($query === '' || $score > 0) $scored[] = ['score' => $score * 100 - vayuma_knowledge_status_rank($record['verification_status']), 'record' => $record];
    }
    usort($scored, static fn($a, $b) => $b['score'] <=> $a['score']);
    return array_slice(array_column($scored, 'record'), 0, $limit);
}

/** Single record fetch. */
function vayuma_knowledge_get($conn, int $id): ?array
{
    $stmt = $conn->prepare('SELECT * FROM agro_knowledge_records WHERE id=? LIMIT 1');
    if (!$stmt) return null;
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/** Snapshot current record into revision history (called before an update). */
function vayuma_knowledge_snapshot($conn, int $recordId, ?int $actorId, string $note): bool
{
    $record = vayuma_knowledge_get($conn, $recordId);
    if (!$record) return false;
    $stmt = $conn->prepare('INSERT INTO agro_knowledge_revisions (record_id, version, snapshot, change_note, changed_by) VALUES (?,?,?,?,?)');
    if (!$stmt) return false;
    $snapshot = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    $version = (int)$record['version'];
    $stmt->bind_param('iissi', $recordId, $version, $snapshot, $note, $actorId);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

/** Admin update that preserves version history. */
function vayuma_knowledge_update($conn, int $recordId, array $fields, ?int $actorId, string $note): bool
{
    // Phase 7 Milestone 7.4: source_publication_date (DATE) and
    // geographic_scope (applicability, e.g. "Kenya — highlands") enrich the
    // provenance shown to administrators and the AI retrieval payload.
    $allowed = ['title', 'category', 'crop_name', 'crop_category', 'growth_stage', 'agroecological_context', 'content', 'recommendation', 'prerequisites', 'warnings', 'source_institution', 'source_document', 'source_url', 'source_date', 'source_publication_date', 'geographic_scope', 'verification_status', 'is_active'];
    $sets = [];
    $types = '';
    $params = [];
    foreach ($allowed as $field) {
        if (!array_key_exists($field, $fields)) continue;
        $sets[] = "$field=?";
        $types .= ($field === 'is_active') ? 'i' : 's';
        $params[] = $fields[$field];
    }
    if (!$sets) return false;
    $sets[] = 'version=version+1';
    $sets[] = 'updated_by=?';
    $types .= 'i';
    $params[] = $actorId;
    $params[] = $recordId;
    $types .= 'i';
    if (!vayuma_knowledge_snapshot($conn, $recordId, $actorId, $note)) return false;
    $stmt = $conn->prepare('UPDATE agro_knowledge_records SET ' . implode(', ', $sets) . ' WHERE id=?');
    if (!$stmt) return false;
    $stmt->bind_param($types, ...$params);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

/** Controlled ingestion: structured sections entered against an approved
 * source become SEPARATE pending_review records. Nothing auto-publishes as
 * verified; a reviewer must approve. Imported text is stored with its source
 * metadata; copyrighted material must only be ingested with permission. */
function vayuma_knowledge_ingest_sections($conn, array $sections, array $meta, ?int $actorId): array
{
    $created = 0;
    $baseSlug = preg_replace('/[^a-z0-9]+/', '-', strtolower((string)($meta['source_document'] ?? 'ingest')));
    $baseSlug = trim((string)$baseSlug, '-') ?: 'ingest';
    $stamp = date('ymdHis');
    $i = 0;
    foreach ($sections as $section) {
        if (!is_array($section)) continue;
        $title = trim((string)($section['title'] ?? ''));
        $content = trim((string)($section['content'] ?? ''));
        if ($title === '' || $content === '') continue;
        $i++;
        $slug = mb_substr($baseSlug, 0, 80) . '-' . $stamp . '-' . $i;
        $stmt = $conn->prepare('INSERT IGNORE INTO agro_knowledge_records (slug, title, category, crop_name, crop_category, growth_stage, content, recommendation, source_institution, source_document, source_url, source_date, source_publication_date, geographic_scope, verification_status, version, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,?)');
        if (!$stmt) break;
        $category = (string)($meta['category'] ?? 'general');
        $cropName = ($meta['crop_name'] ?? null) !== null ? (string)$meta['crop_name'] : null;
        $cropCategory = ($meta['crop_category'] ?? null) !== null ? (string)$meta['crop_category'] : null;
        $growthStage = ($meta['growth_stage'] ?? null) !== null ? (string)$meta['growth_stage'] : null;
        $recommendation = trim((string)($section['recommendation'] ?? '')) ?: null;
        $institution = (string)($meta['source_institution'] ?? 'Imported document');
        $document = (string)($meta['source_document'] ?? '');
        $url = ($meta['source_url'] ?? null) !== null ? (string)$meta['source_url'] : null;
        $date = ($meta['source_date'] ?? null) !== null ? (string)$meta['source_date'] : null;
        $publicationDate = ($meta['source_publication_date'] ?? null) !== null ? (string)$meta['source_publication_date'] : null;
        $geographicScope = ($meta['geographic_scope'] ?? null) !== null ? (string)$meta['geographic_scope'] : null;
        $status = 'pending_review'; // bind_param binds by reference
        $stmt->bind_param('sssssssssssssssi', $slug, $title, $category, $cropName, $cropCategory, $growthStage, $content, $recommendation, $institution, $document, $url, $date, $publicationDate, $geographicScope, $status, $actorId);
        if ($stmt->execute()) $created++;
        $stmt->close();
    }
    return ['created' => $created];
}
