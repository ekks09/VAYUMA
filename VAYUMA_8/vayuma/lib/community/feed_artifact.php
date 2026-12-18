<?php
/** Safe loader for the atomically published community feed artifact. */
function vayuma_cm_load_feed_artifact(?string $configuredPath = null): array
{
    $explicitPath = $configuredPath !== null;
    $configuredPath = $configuredPath ?? (string)(getenv('VAYUMA_COMMUNITY_FEED_ARTIFACT') ?: '');
    $appRoot = dirname(__DIR__, 2);
    $repoRoot = dirname($appRoot);
    $candidates = $explicitPath
        ? [$configuredPath]
        : array_values(array_filter([
            $configuredPath !== '' ? $configuredPath : null,
            $appRoot . '/assets/community-feed/community_feed_current.json',
            $repoRoot . '/scripts/community_seed_pipeline/artifacts/community_feed_current.json',
        ], static fn($path) => is_string($path) && $path !== ''));

    $artifactPath = '';
    foreach ($candidates as $candidate) {
        if (is_file($candidate) && is_readable($candidate)) {
            $artifactPath = $candidate;
            break;
        }
    }
    if ($artifactPath === '') {
        return ['ok' => false, 'code' => 'migrate', 'message' => 'Community feed artifact not yet built. Run refresh_feed.py once.'];
    }

    $raw = @file_get_contents($artifactPath);
    $artifact = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($artifact) || !isset($artifact['posts']) || !is_array($artifact['posts'])) {
        return ['ok' => false, 'code' => 'server', 'message' => 'Community feed artifact is malformed.'];
    }
    foreach ($artifact['posts'] as $post) {
        if (!is_array($post) || !is_string($post['post_key'] ?? null) || trim($post['post_key']) === '') {
            return ['ok' => false, 'code' => 'server', 'message' => 'Community feed artifact is malformed.'];
        }
    }
    $artifact['pool_meta'] = is_array($artifact['pool_meta'] ?? null) ? $artifact['pool_meta'] : [];
    return ['ok' => true, 'artifact' => $artifact, 'path' => $artifactPath];
}
