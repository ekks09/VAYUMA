<?php
/** Safe loader for the atomically published community feed artifact. */
function vayuma_cm_load_feed_artifact(?string $configuredPath = null, bool $allowFixture = false): array
{
    $explicitPath = $configuredPath !== null;
    $configuredPath = $configuredPath ?? (string)(getenv('VAYUMA_COMMUNITY_FEED_ARTIFACT') ?: '');
    $appRoot = dirname(__DIR__, 2);
    $repoRoot = dirname($appRoot);
    $currentCandidates = $explicitPath
        ? [$configuredPath]
        : array_values(array_filter([
            $configuredPath !== '' ? $configuredPath : null,
            $appRoot . '/assets/community-feed/community_feed_current.json',
            $repoRoot . '/scripts/community_seed_pipeline/artifacts/community_feed_current.json',
        ], static fn($path) => is_string($path) && $path !== ''));
    // The pipeline publishes current and pool together atomically. If the
    // preferred current artifact is absent/corrupt, a validated pool artifact
    // is still a safe feed source and retains the same post-key/ranking path.
    $poolCandidates = $explicitPath ? [] : [
        $appRoot . '/assets/community-feed/community_feed_pool.json',
        $repoRoot . '/scripts/community_seed_pipeline/artifacts/community_feed_pool.json',
    ];
    $candidates = array_merge($currentCandidates, $poolCandidates);
    $foundReadable = false;
    $failure = null;

    foreach ($candidates as $candidate) {
        if (!is_file($candidate) || !is_readable($candidate)) continue;
        $foundReadable = true;
        $raw = @file_get_contents($candidate);
        $artifact = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($artifact) || !isset($artifact['posts']) || !is_array($artifact['posts'])) {
            $failure = ['code' => 'server', 'message' => 'Community feed artifact is malformed.'];
            continue;
        }
        if (!$allowFixture && (($artifact['pool_meta']['content_origin'] ?? '') === 'fixture_only'
            || ($artifact['pool_meta']['source_health']['run_mode'] ?? '') === 'fixture')) {
            $failure = ['code' => 'server', 'message' => 'Community feed has no verified public content.'];
            continue;
        }
        $valid = true;
        foreach ($artifact['posts'] as $post) {
            if (!is_array($post) || !is_string($post['post_key'] ?? null)
                || !preg_match('/^[a-f0-9]{16,64}$/', trim($post['post_key']))) {
                $valid = false;
                break;
            }
        }
        if (!$valid) {
            $failure = ['code' => 'server', 'message' => 'Community feed artifact is malformed.'];
            continue;
        }
        $artifact['pool_meta'] = is_array($artifact['pool_meta'] ?? null) ? $artifact['pool_meta'] : [];
        return [
            'ok' => true,
            'artifact' => $artifact,
            'path' => $candidate,
            'fallback' => !in_array($candidate, $currentCandidates, true),
        ];
    }

    if (!$foundReadable) {
        return ['ok' => false, 'code' => 'migrate', 'message' => 'Community feed setup is incomplete. Please ask an administrator to check Admin > Database Setup.'];
    }
    return [
        'ok' => false,
        'code' => (string)($failure['code'] ?? 'server'),
        'message' => (string)($failure['message'] ?? 'Community feed is temporarily unavailable.'),
    ];
}
