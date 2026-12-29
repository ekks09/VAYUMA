<?php
/**
 * Post signal rules for Interested / Show more like this.
 *
 * Pure functions: no database, no session, no includes. post_signal.php gathers
 * the facts (signed-in user, CSRF, handle, table presence) and asks this file
 * what to answer. Keeping the decision here lets the tests cover every branch
 * without a live database.
 *
 * Response envelopes match vayuma_cm_json(): success => data, failure => error{code,message}.
 */

const VAYUMA_CM_POST_SIGNALS = ['interested', 'more_like_this'];

/** Largest value of an unsigned BIGINT (community_profiles.id and community_post_signals.profile_id). */
const VAYUMA_CM_UNSIGNED_BIGINT_MAX = '18446744073709551615';

/**
 * Normalise a profile id to its canonical decimal string, or null when it is not a valid
 * positive unsigned BIGINT. The value is never cast to a PHP integer or float: an int from
 * mysqlnd is converted to its exact decimal string, a string is validated character by character.
 * Accepts only canonical decimals: no sign, no leading zeros, no whitespace, no exponent.
 */
function vayuma_cm_profile_id_string($raw): ?string
{
    if (is_int($raw)) {
        if ($raw < 1) {
            return null;
        }
        $s = (string)$raw;
    } elseif (is_string($raw)) {
        $s = $raw;
    } else {
        return null;
    }
    if (preg_match('/^[1-9][0-9]{0,19}$/D', $s) !== 1) {
        return null;
    }
    // Equal-length decimal strings compare in numeric order, so this is an exact range check.
    if (strlen($s) === 20 && strcmp($s, VAYUMA_CM_UNSIGNED_BIGINT_MAX) > 0) {
        return null;
    }
    return $s;
}

/** CSRF for this endpoint: session token must match the header or the JSON/form `csrf` field. */
function vayuma_cm_post_signal_csrf_ok(string $sessionToken, string $headerToken, $bodyToken): bool
{
    if ($sessionToken === '') {
        return false;
    }
    if ($headerToken !== '' && hash_equals($sessionToken, $headerToken)) {
        return true;
    }
    return is_string($bodyToken) && $bodyToken !== '' && hash_equals($sessionToken, $bodyToken);
}

/**
 * Validate the request fields.
 * Returns ['ok'=>true, 'post_key'=>string, 'signal'=>string, 'active'=>bool]
 * or ['ok'=>false, 'code'=>string, 'message'=>string, 'status'=>int].
 */
function vayuma_cm_post_signal_validate(array $in): array
{
    $rawKey = $in['post_key'] ?? null;
    $postKey = is_scalar($rawKey) ? strtolower(trim((string)$rawKey)) : '';
    if (!preg_match('/^[a-f0-9]{16,64}$/D', $postKey)) {
        return ['ok' => false, 'code' => 'validation', 'message' => 'This post cannot take a preference (missing post key).', 'status' => 422];
    }

    $rawSignal = $in['signal'] ?? null;
    $signal = is_string($rawSignal) ? strtolower(trim($rawSignal)) : '';
    if (!in_array($signal, VAYUMA_CM_POST_SIGNALS, true)) {
        return ['ok' => false, 'code' => 'validation', 'message' => 'Unknown preference.', 'status' => 422];
    }

    // `active` is required: 1/true turns the preference on, 0/false turns it off.
    $rawActive = $in['active'] ?? null;
    if (is_bool($rawActive)) {
        $active = $rawActive;
    } elseif ($rawActive === 1 || $rawActive === '1' || $rawActive === 'true') {
        $active = true;
    } elseif ($rawActive === 0 || $rawActive === '0' || $rawActive === 'false') {
        $active = false;
    } else {
        return ['ok' => false, 'code' => 'validation', 'message' => 'Preference state is required (active must be 0 or 1).', 'status' => 422];
    }

    return ['ok' => true, 'post_key' => $postKey, 'signal' => $signal, 'active' => $active];
}

/** SQL for a validated request. Insert is idempotent through the unique key; removal is scoped to the profile. */
function vayuma_cm_post_signal_sql(bool $active): string
{
    // CAST(? AS UNSIGNED): the profile id is bound as a decimal string. Comparing a BIGINT UNSIGNED
    // column with a string makes MySQL/TiDB compare as floating point, which is not exact above 2^53.
    // The cast makes both insert and removal integer-exact.
    return $active
        ? 'INSERT IGNORE INTO community_post_signals (profile_id, post_key, signal) VALUES (CAST(? AS UNSIGNED),?,?)'
        : 'DELETE FROM community_post_signals WHERE profile_id = CAST(? AS UNSIGNED) AND post_key = ? AND signal = ?';
}

function vayuma_cm_post_signal_failure(string $code, string $message, int $status): array
{
    return ['ok' => false, 'status' => $status, 'error' => ['code' => $code, 'message' => $message]];
}

/**
 * Decide the response. Check order: sign-in, CSRF, handle, validation, table.
 * On success the caller must execute $result['plan']; nothing is reported as
 * saved until that execution succeeds.
 */
function vayuma_cm_post_signal_decide(bool $authenticated, bool $csrfOk, $rawProfileId, bool $tableExists, array $in): array
{
    if (!$authenticated) {
        return vayuma_cm_post_signal_failure('auth_required', 'Sign in first.', 401);
    }
    if (!$csrfOk) {
        return vayuma_cm_post_signal_failure('csrf_invalid', 'Your session has expired. Reload the page and try again.', 403);
    }
    if ($rawProfileId === null || $rawProfileId === '' || $rawProfileId === false) {
        return vayuma_cm_post_signal_failure('handle_required', 'Choose your community name first.', 403);
    }
    $profileId = vayuma_cm_profile_id_string($rawProfileId);
    if ($profileId === null) {
        // A profile row exists but its id is not a valid unsigned BIGINT: a data fault, never a save.
        return vayuma_cm_post_signal_failure('profile_invalid', 'Could not save this preference.', 500);
    }
    $v = vayuma_cm_post_signal_validate($in);
    if (!$v['ok']) {
        return vayuma_cm_post_signal_failure($v['code'], $v['message'], $v['status']);
    }
    if (!$tableExists) {
        return vayuma_cm_post_signal_failure(
            'feature_unavailable',
            'Saving preferences awaits the database update (community_post_signals). Nothing was saved.',
            503
        );
    }
    return [
        'ok' => true,
        'status' => 200,
        'data' => ['post_key' => $v['post_key'], 'signal' => $v['signal'], 'active' => $v['active']],
        'plan' => [
            'sql' => vayuma_cm_post_signal_sql($v['active']),
            'profile_id' => $profileId,
            'post_key' => $v['post_key'],
            'signal' => $v['signal'],
        ],
    ];
}

/**
 * Run the planned statement. Returns true only when the database accepted it.
 * $conn is a mysqli-compatible object (prepare/bind_param/execute/close).
 */
function vayuma_cm_post_signal_execute($conn, string $profileId, array $plan): bool
{
    // Re-validate: the id must still be a canonical unsigned BIGINT decimal string.
    if (vayuma_cm_profile_id_string($profileId) !== $profileId) {
        return false;
    }
    $stmt = $conn->prepare((string)$plan['sql']);
    if (!$stmt) {
        return false;
    }
    // 's' for every bound value: the profile id is a decimal string, never narrowed to a 32-bit int.
    $stmt->bind_param('sss', $profileId, $plan['post_key'], $plan['signal']);
    $ok = (bool)$stmt->execute();
    $stmt->close();
    return $ok;
}
