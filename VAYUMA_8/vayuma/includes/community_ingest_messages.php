<?php
/**
 * Human-readable Community ingestion messages (2026-12-22).
 *
 * Why this file exists: the Community panel used to render whatever JSON the
 * ingestion endpoint returned, so a session problem surfaced to an admin as
 * `{"http_response": 403, "ok": false, "error": "admin_required"}`. Raw error
 * payloads are developer artifacts, not an interface. Every ingestion outcome
 * now has one sentence here, plus a tone the UI can style, and the endpoints
 * ship that sentence in the response body (`message`) so no client has to
 * interpret a code by itself.
 *
 * Codes stay in the payload for logs and for the workflow summary — they are
 * simply never the only thing a human is shown.
 */

/** @param array<string,mixed> $payload */
function vayuma_community_ingest_notice(?string $error, array $payload = []): array
{
    $code = strtolower(trim((string)($error ?? '')));
    $retryAfter = (int)($payload['retry_after_sec'] ?? 0);
    $posts = (int)($payload['artifact_posts'] ?? 0);
    $overall = strtolower(trim((string)($payload['overall'] ?? '')));
    $sources = is_array($payload['sources'] ?? null) ? $payload['sources'] : [];
    $healthy = 0;
    $unhealthy = [];
    foreach ($sources as $row) {
        if (!is_array($row)) {
            continue;
        }
        $state = strtolower((string)($row['status'] ?? ''));
        if (in_array($state, ['ok', 'empty', 'unchanged'], true)) {
            $healthy++;
        } elseif (in_array($state, ['failed', 'cooldown', 'degraded'], true)) {
            $unhealthy[] = (string)($row['id'] ?? 'source') . ' (' . $state . ')';
        }
    }

    switch ($code) {
        case '':
        case '0':
            if ($posts > 0) {
                $message = number_format($posts) . ' external updates are cached on this host';
                if ($overall === 'degraded' && $unhealthy) {
                    $message .= ', but ' . count($unhealthy) . ' source(s) need attention: '
                        . implode(', ', array_slice($unhealthy, 0, 3));
                } else {
                    $message .= ' from ' . $healthy . ' healthy source(s).';
                }
                return ['tone' => ($overall === 'degraded' && $unhealthy) ? 'warning' : 'success',
                        'message' => $message];
            }
            if ($overall === 'unavailable') {
                return ['tone' => 'warning', 'message' => 'The refresh ran but no publisher returned usable '
                    . 'metadata, so the previous feed cache is still in place.'];
            }
            return ['tone' => 'warning', 'message' => 'The refresh finished without publishing new updates. '
                . 'The previous feed cache is untouched.'];

        case 'admin_required':
            return ['tone' => 'error', 'message' => 'Admin session required — sign in again from Staff Access '
                . 'with an account that has admin tools unlocked.'];
        case 'admin_gate_unavailable':
            // Never tell an administrator to sign in again because of a code fault.
            return ['tone' => 'error', 'message' => 'The admin access check could not load on this host '
                . '(missing includes/account_admin.php). This is a server-side fault, not your account — '
                . 'check the deployment, not your session.'];
        case 'csrf_invalid':
            return ['tone' => 'error', 'message' => 'Your security token expired. Reload this page and try again.'];
        case 'method_not_allowed':
            return ['tone' => 'error', 'message' => 'Feed refreshes must be requested with the button on this page.'];
        case 'ingest_token_not_configured':
        case 'trigger_not_configured':
            return ['tone' => 'error', 'message' => 'This host has no ingestion trigger secret set. Add '
                . 'VAYUMA_COMMUNITY_INGEST_TOKEN to the application environment (Render → Environment) and to '
                . 'GitHub → Settings → Secrets and variables → Actions, then redeploy.'];
        case 'unauthorized':
            return ['tone' => 'error', 'message' => 'The ingestion trigger secret was rejected. Check that the '
                . 'application environment value and the GitHub Actions secret are identical.'];
        case 'ingestion_already_running':
            return ['tone' => 'warning', 'message' => 'A feed refresh is already running on this host'
                . ($retryAfter > 0 ? '; try again in about ' . $retryAfter . ' seconds.' : '.')];
        case 'min_interval':
            return ['tone' => 'warning', 'message' => 'The feed was refreshed moments ago'
                . ($retryAfter > 0 ? '; the next manual sync can run in about ' . $retryAfter . ' seconds.' : '.')];
        case 'python_unavailable':
            return ['tone' => 'error', 'message' => 'The ingestion image on this host has no Python runtime. '
                . 'Rebuild and redeploy from the current Dockerfile.'];
        case 'pipeline_unavailable':
            return ['tone' => 'error', 'message' => 'The ingestion pipeline is not packaged on this host '
                . '(/opt/vayuma/community_seed_pipeline). Redeploy the current image.'];
        case 'workdir_unavailable':
            return ['tone' => 'error', 'message' => 'The host could not create a temporary directory for the '
                . 'refresh, so nothing was changed. Check disk space and permissions.'];
        case 'timeout':
            return ['tone' => 'error', 'message' => 'The refresh exceeded its time limit and stopped safely. '
                . 'The previous feed cache is still in place.'];
        case 'health_report_missing':
            return ['tone' => 'error', 'message' => 'The refresh ended without writing a source-health report, '
                . 'so no result can be confirmed. The previous feed cache is still in place.'];
        case 'research_stage_failed':
            return ['tone' => 'warning', 'message' => 'Feed metadata refreshed, but the research staging step '
                . 'failed. Review the ingestion log before publishing.'];
        case 'invalid_host':
            return ['tone' => 'error', 'message' => 'The request host is not a valid address, so the refresh '
                . 'was not forwarded.'];
        case 'forwarding_unavailable':
            return ['tone' => 'error', 'message' => 'This host cannot forward the refresh request (the PHP curl '
                . 'extension is missing). Redeploy the current image.'];
        case 'ingest_forward_failed':
            return ['tone' => 'error', 'message' => 'The application host did not accept the refresh request'
                . (isset($payload['forward_http_status']) ? ' (HTTP ' . (int)$payload['forward_http_status'] . ')' : '')
                . '. Nothing was changed.'];
        case 'invalid_ingest_response':
            return ['tone' => 'error', 'message' => 'The ingestion trigger returned an unreadable response. '
                . 'Nothing was changed.'];
        default:
            if (str_starts_with($code, 'pipeline_exit_')) {
                return ['tone' => 'warning', 'message' => 'The refresh stopped early (pipeline exit '
                    . substr($code, strlen('pipeline_exit_')) . '). The previous feed cache is still in place; '
                    . 'check the latest Community Feed Refresh workflow run for the failing source.'];
            }
            return ['tone' => 'error', 'message' => 'The feed refresh could not be completed. No feed content '
                . 'was changed.'];
    }
}

/** Convenience for JSON endpoints: the same sentence keyed as `message`. */
function vayuma_community_ingest_message(?string $error, array $payload = []): string
{
    return vayuma_community_ingest_notice($error, $payload)['message'];
}
