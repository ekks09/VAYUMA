<?php
/**
 * VAYUMA — Next steps immersive guidance widget (Step 5 of the spec).
 *
 * Renders the deterministic next-steps card produced by lib/next_steps.php
 * (or vayuma_ns_steps_db() for DB-backed state) with:
 *   - hero Focus Action card (primary step, >= 48px CTA, urgency border)
 *   - secondary queue strip (up to 2 follow-ups with 24h snooze)
 *   - journey progress ring / milestone bar
 *   - 1-tap audio readout (window.speechSynthesis, locale-aware, graceful fallback)
 *   - return-path breadcrumb (from=next_steps&step=<key>&return_to=<url>)
 *
 * All colours/radii read from assets/css/vayuma-tokens.css — zero hardcoded
 * hex colours. Audio uses the browser's built-in speech synthesis (no
 * external API, no key, works offline once voices load).
 *
 * Usage:
 *   require_once __DIR__ . '/next_steps_widget.php';
 *   echo vayuma_ns_widget($conn, $userId, $role, ['current_page' => 'weather.php', 'return' => 'farmer_dashboard.php']);
 */

if (!function_exists('vayuma_ns_widget')) {
    function vayuma_ns_widget(mysqli $conn, int $userId, string $role, array $options = []): string
    {
        $lang = vayuma_ns_lang($options['lang'] ?? null);
        $currentPage = basename((string)($options['current_page'] ?? ($_SERVER['REQUEST_URI'] ?? '')));
        $return = (string)($options['return'] ?? 'farmer_dashboard.php');

        // Prefer DB-backed state when the connection is real; fall back to the
        // session/cookie engine otherwise.
        $ns = $conn instanceof mysqli
            ? vayuma_ns_steps_db($conn, $userId, $role, [
                'current_page' => $currentPage,
                'return' => $return,
                'lang' => $lang,
            ])
            : vayuma_ns_steps($conn, $userId, $role, [
                'current_page' => $currentPage,
                'return' => $return,
                'lang' => $lang,
            ]);

        $primary = $ns['primary'] ?? null;
        if (!$primary) return '';

        $more = array_slice((array)($ns['more'] ?? []), 0, 2);
        $stepKey = (string)($primary['key'] ?? '');
        $returnUrl = vayuma_ns_safe_return($return);
        $deepLink = vayuma_ns_add_return_param((string)($primary['url'] ?? '#'), $stepKey, $returnUrl);

        $isUrgent = !empty($primary['urgent']) || ($primary['tone'] ?? '') === 'urgent';
        $urgentClass = $isUrgent ? ' is-urgent' : '';
        $urgentBorder = $isUrgent ? 'var(--accent-gold)' : 'var(--accent-emerald)';

        $audioLabel = $lang === 'sw' ? 'Sikiliza ushauri' : 'Listen to guidance';
        $laterLabel = $lang === 'sw' ? 'Baadaye' : 'Later';
        $progressLabel = $lang === 'sw' ? 'Usekeseji' : 'Progress';

        // Journey progress: share of known setup steps done (deterministic,
        // from the same signals the widget renders).
        $progress = vayuma_ns_widget_progress($conn, $userId, $role, $lang);

        $cssId = 'vayuma-next-steps';
        $audioId = 'vayuma-ns-audio-' . uniqid('', true);

        ob_start();
        ?>
        <section id="<?= htmlspecialchars($cssId) ?>" class="vayuma-ns<?= $urgentClass ?>" role="region"
                 aria-label="<?= htmlspecialchars($lang === 'sw' ? 'Hatua inayofuata' : 'Your next step') ?>"
                 data-ns-step="<?= htmlspecialchars($stepKey) ?>" data-ns-lang="<?= htmlspecialchars($lang) ?>">
            <div class="vayuma-ns__hero">
                <span class="vayuma-ns__priority"><?= $isUrgent ? ($lang === 'sw' ? 'Hechuni' : 'Urgent') : ($lang === 'sw' ? 'Sharifu' : 'Recommended') ?></span>
                <span class="vayuma-ns__step-badge"><?= htmlspecialchars((string)($primary['tier'] ?? 'primary')) ?> <?= $lang === 'sw' ? 'hatua' : 'step' ?></span>
            </div>

            <h2 class="vayuma-ns__title"><?= htmlspecialchars((string)($primary['title'])) ?></h2>
            <p class="vayuma-ns__body"><?= htmlspecialchars((string)($primary['detail'] ?? $primary['body'] ?? '')) ?></p>

            <div class="vayuma-ns__actions">
                <a class="vayuma-ns__cta vayuma-ns__cta--primary"
                   href="<?= htmlspecialchars($deepLink) ?>" aria-label="<?= htmlspecialchars((string)($primary['cta'])) ?>">
                    <?= htmlspecialchars((string)($primary['cta'])) ?>
                    <svg class="vayuma-ns__arrow" viewBox="0 0 24 24" width="14" height="14" fill="none"
                         stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"
                         aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                </a>
                <button class="vayuma-ns__audio" id="<?= $audioId ?>" type="button"
                        title="<?= $audioLabel ?>" aria-label="<?= $audioLabel ?>">
                    <svg class="vayuma-ns__audio-icon" viewBox="0 0 24 24" width="18" height="18" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
                         aria-hidden="true"><path d="M1 15s4 2 7 2 7-2 7-2V4c0-1-1-2-3-2S14 3 14 3v1c0 1-1 2-3 2-2 0-4 1-4 1v9z"/><circle cx="8" cy="15" r="3"/></svg>
                    <span class="vayuma-ns__audio-text"><?= $audioLabel ?></span>
                </button>
                <?php if (!$isUrgent): ?>
                    <form class="vayuma-ns__later" method="post"
                          action="api/next_steps/action.php" data-ns-snooze>
                        <?= vayuma_ns_csrf_field() ?>
                        <input type="hidden" name="action" value="snooze_24h">
                        <input type="hidden" name="step_key" value="<?= htmlspecialchars($stepKey) ?>">
                        <input type="hidden" name="return" value="<?= htmlspecialchars($returnUrl) ?>">
                        <button type="submit"><?= $laterLabel ?></button>
                    </form>
                <?php endif; ?>
            </div>

            <?php if ($more): ?>
                <p class="vayuma-ns__then"><?= $lang === 'sw' ? 'Kisha' : 'Then' ?></p>
                <ul class="vayuma-ns__queue">
                    <?php foreach ($more as $step): ?>
                        <?php
                        $sKey = (string)($step['key'] ?? '');
                        $sDeep = vayuma_ns_add_return_param((string)($step['url'] ?? '#'), $sKey, $returnUrl);
                        $sUrgent = !empty($step['urgent']) || ($step['tone'] ?? '') === 'urgent';
                        ?>
                        <li class="vayuma-ns__queue-item<?= $sUrgent ? ' vayuma-ns__queue-item--urgent' : '' ?>">
                            <a class="vayuma-ns__queue-link" href="<?= htmlspecialchars($sDeep) ?>" aria-label="<?= htmlspecialchars((string)($step['title'])) ?>">
                                <span class="vayuma-ns__queue-title"><?= htmlspecialchars((string)($step['title'])) ?></span>
                                <svg class="vayuma-ns__arrow" viewBox="0 0 24 24" width="12" height="12" fill="none"
                                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
                                     aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                            </a>
                            <?php if (!$sUrgent): ?>
                                <form class="vayuma-ns__later-mini" method="post"
                                      action="api/next_steps/action.php" data-ns-snooze>
                                    <?= vayuma_ns_csrf_field() ?>
                                    <input type="hidden" name="action" value="snooze_24h">
                                    <input type="hidden" name="step_key" value="<?= htmlspecialchars($sKey) ?>">
                                    <input type="hidden" name="return" value="<?= htmlspecialchars($returnUrl) ?>">
                                    <button type="submit" class="vayuma-ns__later-mini-btn"><?= $laterLabel ?></button>
                                </form>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <div class="vayuma-ns__progress">
                <span class="vayuma-ns__progress-label"><?= $progressLabel ?></span>
                <span class="vayuma-ns__progress-pct"><?= (int)$progress['pct'] ?>%</span>
                <div class="vayuma-ns__progress-bar">
                    <div class="vayuma-ns__progress-fill"
                         style="width: <?= (int)$progress['pct'] ?>%;"></div>
                </div>
                <p class="vayuma-ns__progress-note"><?= htmlspecialchars($progress['note']) ?></p>
            </div>

            <div class="vayuma-ns__return">
                <a class="vayuma-ns__return-link" href="<?= htmlspecialchars($returnUrl) ?>">
                    <svg class="vayuma-ns__arrow vayuma-ns__arrow--back" viewBox="0 0 24 24" width="12" height="12"
                         fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                         stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5M11 6l-6 6 6 6"/></svg>
                    <?= $lang === 'sw' ? 'Rudi kwenye dashibodi' : 'Back to dashboard' ?>
                </a>
            </div>
        </section>

        <script id="<?= $audioId ?>-js" defer>
            (function () {
                var btn = document.getElementById(<?= json_encode($audioId) ?>);
                var speaking = false;
                var text = <?= json_encode((string)($primary['title']) . '. ' . (string)($primary['detail'] ?? $primary['body'] ?? '')) ?>;
                if (!btn || !('speechSynthesis' in window)) return;
                btn.addEventListener('click', function () {
                    if (speaking) {
                        window.speechSynthesis.cancel();
                        speaking = false;
                        btn.setAttribute('aria-pressed', 'false');
                        return;
                    }
                    var utterance = new SpeechSynthesisUtterance(text);
                    utterance.lang = <?= json_encode($lang === 'sw' ? 'sw-KE' : 'en-KE') ?>;
                    var voices = window.speechSynthesis.getVoices();
                    var voice = voices.find(function (v) {
                        return v.lang && v.lang.indexOf(<?= json_encode($lang === 'sw' ? 'sw' : 'en') ?>) === 0;
                    }) || voices[0];
                    if (voice) utterance.voice = voice;
                    utterance.onstart = function () { speaking = true; btn.setAttribute('aria-pressed', 'true'); };
                    utterance.onend = utterance.onerror = function () { speaking = false; btn.setAttribute('aria-pressed', 'false'); };
                    window.speechSynthesis.speak(utterance);
                });
            })();
        </script>
        <?php
        return ob_get_clean();
    }
}

/** Append standardized return context to a step URL. */
function vayuma_ns_add_return_param(string $url, string $stepKey, string $returnUrl): string
{
    $sep = strpos($url, '?') === false ? '?' : '&';
    return $url . $sep . 'from=next_steps&step=' . rawurlencode($stepKey) . '&return_to=' . rawurlencode($returnUrl);
}

/** CSRF input field (centralised so the widget never depends on the page). */
function vayuma_ns_csrf_field(): string
{
    $token = (string)($_SESSION['vayuma_csrf_token'] ?? '');
    if ($token === '' && session_status() === PHP_SESSION_ACTIVE) {
        require_once __DIR__ . '/csrf.php';
        $token = (string)($_SESSION['vayuma_csrf_token'] ?? '');
    }
    return $token !== ''
        ? '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($token, ENT_QUOTES, 'UTF-8') . '">'
        : '';
}

/** Deterministic journey progress (0-100) + note, from the same signals. */
function vayuma_ns_widget_progress(mysqli $conn, int $userId, string $role, string $lang): array
{
    $pct = 0;
    $note = $lang === 'sw' ? 'Hakuna hatua iliyopimwa.' : 'No steps completed yet.';
    try {
        $done = 0; $total = 0;
        $stmt = $conn->prepare(
            'SELECT status, COUNT(*) AS n FROM user_step_states WHERE user_id=? AND role_code=? GROUP BY status');
        $roleNorm = vayuma_ns_role($role);
        if ($stmt) {
            $stmt->bind_param('is', $userId, $roleNorm);
            if ($stmt->execute()) {
                $res = $stmt->get_result();
                while ($row = $res->fetch_assoc()) {
                    $total += (int)($row['n'] ?? 0);
                    if ((string)($row['status'] ?? '') === 'completed') $done = (int)($row['n'] ?? 0);
                }
            }
            $stmt->close();
        }
        if ($total > 0) {
            $pct = (int)round(($done / $total) * 100);
            $note = $lang === 'sw'
                ? sprintf('Umekamilika hatua %d kati ya %d.', $done, $total)
                : sprintf('Completed %d of %d steps.', $done, $total);
        } else {
            $note = $lang === 'sw' ? 'Hatua zitakapatikana hapa huenda.' : 'Steps will appear here as you use VAYUMA.';
        }
    } catch (Throwable $e) {
        // table not migrated yet
    }
    return ['pct' => max(0, min(100, $pct)), 'note' => $note];
}
