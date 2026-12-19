<?php
/**
 * VAYUMA — Reusable UI kit (server-rendered partials).
 *
 * Every role dashboard renders KPIs, quick actions and plan status through
 * these functions so geometry, colour and motion never drift between the 19
 * stakeholder workspaces. Styling lives in assets/css/vayuma-tokens.css and
 * frontend/css/brand-system.css (section 10). All output is escaped here;
 * callers pass plain values, never pre-built HTML (except `icon_svg`, which
 * must be trusted markup authored in the codebase).
 *
 *   vayuma_bento_card(array $config): string
 *   vayuma_stat_grid(array $stats): string
 *   vayuma_trial_banner(?array $subscription, array $options = []): string
 *   vayuma_img(string $src, string $alt, array $options = []): string
 *   vayuma_icon(string $name, int $size = 20): string
 */

require_once __DIR__ . '/../subscription_state.php';

if (!function_exists('vayuma_ui_h')) {
    function vayuma_ui_h($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('vayuma_ui_t')) {
    /** Translate through the platform dictionary when it is loaded, otherwise
     * fall back to the supplied English (keeps partials usable in isolation). */
    function vayuma_ui_t(string $key, string $english): string
    {
        if (function_exists('t')) {
            $value = t($key);
            if ($value !== $key) return $value;
        }
        return $english;
    }
}

if (!function_exists('vayuma_icon')) {
    function vayuma_icon(string $name, int $size = 20): string
    {
        $name = preg_replace('/[^a-z0-9-]/', '', strtolower($name)) ?: 'dashboard';
        return '<svg class="va-icon" width="' . $size . '" height="' . $size . '" aria-hidden="true" focusable="false"><use href="frontend/images/icons.svg?v=20261218#va-icon-' . $name . '"/></svg>';
    }
}

if (!function_exists('vayuma_img')) {
    /** Image with reserved box (zero layout shift), lazy decoding and the
     * botanical fallback handled globally by assets/js/vayuma-motion.js. */
    function vayuma_img(string $src, string $alt, array $options = []): string
    {
        $width = (int)($options['width'] ?? 0);
        $height = (int)($options['height'] ?? 0);
        $attrs = [
            'src' => $src,
            'alt' => $alt,
            'decoding' => 'async',
            'loading' => !empty($options['eager']) ? 'eager' : 'lazy',
            'data-fallback' => $options['fallback'] ?? 'assets/images/agro/botanical.svg',
        ];
        if ($width > 0) $attrs['width'] = (string)$width;
        if ($height > 0) $attrs['height'] = (string)$height;
        if (!empty($options['class'])) $attrs['class'] = (string)$options['class'];
        if (!empty($options['fetchpriority'])) $attrs['fetchpriority'] = (string)$options['fetchpriority'];
        $html = '<img';
        foreach ($attrs as $key => $value) $html .= ' ' . $key . '="' . vayuma_ui_h($value) . '"';
        $html .= '>';
        if (!empty($options['webp'])) {
            $html = '<picture><source srcset="' . vayuma_ui_h($options['webp']) . '" type="image/webp">' . $html . '</picture>';
        }
        return $html;
    }
}

if (!function_exists('vayuma_bento_card')) {
    /**
     * Standardised bento card.
     * Keys: title, metric, text, badge => [label, tone ok|warn|danger|info],
     *       icon (icons.svg name), href, cta, image (src), image_webp,
     *       glow (emerald|amber|danger), tone (gold|danger|info), size (wide|half),
     *       stagger (int), class, attrs (array of extra attributes).
     */
    function vayuma_bento_card(array $config): string
    {
        $href = isset($config['href']) && $config['href'] !== '' ? (string)$config['href'] : null;
        $tag = $href !== null ? 'a' : 'article';
        $classes = ['vayuma-bento'];
        if ($href !== null) $classes[] = 'vayuma-bento--link';
        if (!empty($config['size'])) $classes[] = 'vayuma-bento--' . preg_replace('/[^a-z]/', '', (string)$config['size']);
        if (!empty($config['tone'])) $classes[] = 'vayuma-bento--tone-' . preg_replace('/[^a-z]/', '', (string)$config['tone']);
        if (!empty($config['image'])) { $classes[] = 'vayuma-bento--media'; $classes[] = 'vayuma-media-host'; }
        $glow = (string)($config['glow'] ?? '');
        if ($glow !== '') {
            $classes[] = 'vayuma-ambient-glow';
            if ($glow === 'amber') $classes[] = 'vayuma-ambient-glow--amber';
            if ($glow === 'danger') $classes[] = 'vayuma-ambient-glow--danger';
        }
        if (!empty($config['class'])) $classes[] = (string)$config['class'];

        $attr = ' class="' . vayuma_ui_h(implode(' ', $classes)) . '" data-reveal';
        if ($href !== null) $attr .= ' href="' . vayuma_ui_h($href) . '"';
        if (isset($config['stagger'])) $attr .= ' style="--stagger-index:' . max(0, min(12, (int)$config['stagger'])) . '"';
        foreach ((array)($config['attrs'] ?? []) as $key => $value) {
            if (preg_match('/^[a-z][a-z0-9-]*$/', (string)$key)) $attr .= ' ' . $key . '="' . vayuma_ui_h($value) . '"';
        }

        $html = '<' . $tag . $attr . '>';
        if (!empty($config['image'])) {
            $html .= '<div class="vayuma-media-dissolve" aria-hidden="true">'
                . vayuma_img((string)$config['image'], '', ['webp' => $config['image_webp'] ?? null, 'width' => 400, 'height' => 300])
                . '</div>';
        }
        $html .= '<div class="vayuma-bento__body">';
        $head = '';
        if (!empty($config['icon']) || !empty($config['icon_svg'])) {
            $head .= '<span class="vayuma-bento__icon" aria-hidden="true">' . (!empty($config['icon_svg']) ? (string)$config['icon_svg'] : vayuma_icon((string)$config['icon'], 20)) . '</span>';
        }
        if (!empty($config['badge']) && is_array($config['badge'])) {
            $tone = preg_replace('/[^a-z]/', '', (string)($config['badge'][1] ?? ''));
            $head .= '<span class="vy-chip' . ($tone !== '' ? ' vy-chip--' . $tone : '') . '">' . vayuma_ui_h($config['badge'][0] ?? '') . '</span>';
        }
        if ($head !== '') $html .= '<div class="vayuma-bento__head">' . $head . '</div>';
        if (isset($config['title']) && $config['title'] !== '') $html .= '<h3 class="vayuma-bento__title">' . vayuma_ui_h($config['title']) . '</h3>';
        if (isset($config['metric']) && $config['metric'] !== '') $html .= '<p class="vayuma-bento__metric vy-num">' . vayuma_ui_h($config['metric']) . '</p>';
        if (isset($config['text']) && $config['text'] !== '') $html .= '<p class="vayuma-bento__text">' . vayuma_ui_h($config['text']) . '</p>';
        if ($href !== null && !empty($config['cta'])) $html .= '<span class="vayuma-bento__cta">' . vayuma_ui_h($config['cta']) . '<svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span>';
        $html .= '</div></' . $tag . '>';
        return $html;
    }
}

if (!function_exists('vayuma_bento_grid')) {
    /** Wrap pre-rendered bento cards (from vayuma_bento_card) in the grid. */
    function vayuma_bento_grid(array $cards, string $label = ''): string
    {
        $cards = array_values(array_filter($cards, static fn($c) => is_string($c) && $c !== ''));
        if (!$cards) return '';
        return '<div class="vayuma-bento-grid"' . ($label !== '' ? ' role="group" aria-label="' . vayuma_ui_h($label) . '"' : '') . '>' . implode('', $cards) . '</div>';
    }
}

if (!function_exists('vayuma_stat_grid')) {
    /**
     * Two-column (four on desktop) KPI grid with catch-light edges.
     * Each stat:
     *   label (string), value (string|int|null → "—"), hint (string),
     *   href (string: the whole tile becomes a link), cta (string, shown with an arrow when href is set),
     *   tone (ok|warn|danger), icon (icons.svg name, e.g. "transport"), icon_id (full symbol id, e.g. "va-ext-visit"),
     *   value_aria (string: spoken value, e.g. "Count not available" for "—").
     * Values are printed exactly as supplied — callers pass real figures or null.
     */
    function vayuma_stat_grid(array $stats, string $label = ''): string
    {
        if (!$stats) return '';
        $html = '<div class="vy-stat-grid"' . ($label !== '' ? ' role="group" aria-label="' . vayuma_ui_h($label) . '"' : '') . '>';
        $i = 0;
        foreach ($stats as $stat) {
            $href = isset($stat['href']) && $stat['href'] !== '' ? (string)$stat['href'] : null;
            $tag = $href !== null ? 'a' : 'div';
            $tone = preg_replace('/[^a-z]/', '', (string)($stat['tone'] ?? ''));
            $value = $stat['value'] ?? null;
            $shown = $value === null || $value === '' ? '—' : (string)$value;
            $aria = (string)($stat['value_aria'] ?? ($shown === '—' ? 'Not available' : ''));
            $html .= '<' . $tag . ' class="vy-stat' . ($tone !== '' ? ' vy-stat--' . $tone : '') . (!empty($stat['icon']) || !empty($stat['icon_id']) ? ' vy-stat--icon' : '') . '" data-reveal style="--stagger-index:' . $i . '"' . ($href !== null ? ' href="' . vayuma_ui_h($href) . '"' : '') . '>';
            if (!empty($stat['icon_id'])) {
                $symbol = preg_replace('/[^a-z0-9-]/', '', strtolower((string)$stat['icon_id']));
                $html .= '<span class="vy-stat__icon" aria-hidden="true"><svg class="va-icon" width="18" height="18" aria-hidden="true" focusable="false"><use href="frontend/images/icons.svg#' . $symbol . '"/></svg></span>';
            } elseif (!empty($stat['icon'])) {
                $html .= '<span class="vy-stat__icon" aria-hidden="true">' . vayuma_icon((string)$stat['icon'], 18) . '</span>';
            }
            $html .= '<span class="vy-stat__label">' . vayuma_ui_h($stat['label'] ?? '') . '</span>'
                . '<span class="vy-stat__value' . ($shown !== '—' && !preg_match('/\d/', $shown) ? ' vy-stat__value--word' : '') . '"' . ($aria !== '' ? ' aria-label="' . vayuma_ui_h($aria) . '"' : '') . '>' . vayuma_ui_h($shown) . '</span>'
                . (!empty($stat['hint']) ? '<span class="vy-stat__hint">' . vayuma_ui_h($stat['hint']) . '</span>' : '')
                . ($href !== null && !empty($stat['cta']) ? '<span class="vy-stat__cta">' . vayuma_ui_h($stat['cta']) . '<svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span>' : '')
                . '</' . $tag . '>';
            $i++;
        }
        return $html . '</div>';
    }
}

if (!function_exists('vayuma_trial_banner')) {
    /**
     * Plan / free-trial status strip with a tabular countdown and the direct
     * renewal trigger. Reads ONLY the real subscription row.
     * Options: user_id (int), dismiss_free (bool), unavailable (bool),
     * hide_active_trial (bool — caller already shows the trial pill in-page).
     */
    function vayuma_trial_banner(?array $subscription, array $options = []): string
    {
        $userId = (int)($options['user_id'] ?? 0);
        $dismissFree = !empty($options['dismiss_free']);
        if (!empty($options['unavailable'])) {
            return '<div class="vy-trial va-sub-banner va-sub-banner--info" role="status"><div class="vy-trial__body"><p class="vy-trial__title">Subscription status is temporarily unavailable.</p></div></div>';
        }
        if (!$subscription) {
            return '<div class="vy-trial va-sub-banner va-sub-banner--info"><div class="vy-trial__body"><p class="vy-trial__title">' . vayuma_ui_h(vayuma_ui_t('trial_no_plan', 'No subscription plan')) . '</p><p class="vy-trial__sub">' . vayuma_ui_h(vayuma_ui_t('trial_no_plan_sub', 'Contact VAYUMA support to configure your account.')) . '</p></div><div class="vy-trial__actions"><a href="help_support.php" class="va-btn va-btn--outline va-btn--sm">' . vayuma_ui_h(vayuma_ui_t('contact', 'Contact Support')) . '</a></div></div>';
        }

        $status = (string)($subscription['status'] ?? 'payment_due');
        $planType = ((float)($subscription['monthly_price'] ?? 0) > 0) ? 'paid' : 'free';
        // Canonical state (includes/subscription_state.php): the account menu
        // and the dashboard cards read the same label for the same row.
        $state = vayuma_subscription_state($subscription);
        $accessible = function_exists('subscription_is_accessible') ? subscription_is_accessible($subscription) : $state['accessible'];
        if ($state['key'] === 'trial') $accessible = true;
        $dayPass = !$accessible && function_exists('subscription_dashboard_day_accessible') && subscription_dashboard_day_accessible($subscription);
        $now = time();
        $fmtDate = static fn($ts) => date('j M Y', $ts);

        $tone = 'ok';
        $pill = '';
        $title = '';
        $sub = '';
        $countdown = '';
        $actions = '';
        $viewPlan = '<a href="subscription.php" class="va-btn va-btn--outline va-btn--sm">' . vayuma_ui_h(vayuma_ui_t('trial_cta_view', 'View plan')) . '</a>';
        $dismissableState = false;   // informational notices may be dismissed without changing plan access
        $dismissalNotice = 'free-plan-v1';
        $legacy = 'va-sub-banner--active';

        if ($planType === 'free') {
            // `free_account` is the canonical no-payment entitlement used for
            // staff exemptions. Let that account dismiss only this notice; the
            // client-side preference never changes plan or access state.
            // Never persist a dismissal under the shared/ambiguous user_id=0 key.
            $dismissableState = $userId > 0 && ($dismissFree || ($status === 'free_account' && !empty($subscription['is_staff'])));
            $legacy = 'va-sub-banner--free';
            $pill = vayuma_ui_t('trial_pill_free', 'FREE PLAN');
            $title = vayuma_ui_t('trial_title_free', 'Free plan — no payment needed');
            $sub = 'Your account does not require payment. Access is active.';
            $actions = '';
        } elseif ($planType === 'negotiated') {
            $legacy = 'va-sub-banner--negotiated';
            $pill = vayuma_ui_t('trial_pill_negotiated', 'PARTNER PLAN');
            $title = vayuma_ui_t('trial_title_negotiated', 'Partner plan');
            $sub = 'Access follows the terms agreed for your organisation.';
            $actions = $viewPlan;
        } elseif ($dayPass) {
            $legacy = 'va-sub-banner--info';
            $tone = 'gold';
            $pill = vayuma_ui_t('trial_pill_daypass', '24-HOUR PASS');
            $title = vayuma_ui_t('trial_title_daypass', 'Dashboard pass active');
            $until = !empty($subscription['dashboard_free_until_utc']) ? strtotime((string)$subscription['dashboard_free_until_utc'] . ' UTC') : false;
            $sub = $until ? sprintf(vayuma_ui_t('trial_ends_on', 'Ends %s'), date('j M, H:i', $until)) : '';
            $actions = '<a href="subscription.php#subscription-details" class="va-btn va-btn--accent va-btn--sm">' . vayuma_ui_h(vayuma_ui_t('trial_cta_renew', 'Renew')) . '</a>';
        } elseif ($state['key'] === 'trial') {
            $dismissableState = true;
            $dismissalNotice = 'trial-active-v1';
            // Dashboards whose topbar already carries the trial pill (same state +
            // days-left condition) suppress this duplicate strip; every other
            // state — payment due, expired, claimable — always renders in full.
            if (!empty($options['hide_active_trial']) && ($state['days_left'] ?? null) !== null) return '';
            // e.g. "Free Trial (29d left)" — the same words as the account menu.
            $pill = $state['label'];
            $title = vayuma_ui_t('trial_title_trial', 'Your 61 free days are running');
            $ends = !empty($subscription['trial_ends_at']) ? strtotime((string)$subscription['trial_ends_at']) : false;
            $totalDays = max(1, (int)($subscription['trial_days'] ?? 30));
            $left = $ends ? max(0, (int)ceil(($ends - $now) / 86400)) : 0;
            $pct = max(3, min(100, (int)round($left / $totalDays * 100)));
            $leftLabel = $left === 1 ? vayuma_ui_t('trial_day_left', '1 day left') : sprintf(vayuma_ui_t('trial_days_left', '%d days left'), $left);
            $countdown = '<span class="vy-trial__days" data-num>' . vayuma_ui_h($leftLabel) . '</span>'
                . ($ends ? ' · ' . vayuma_ui_h(sprintf(vayuma_ui_t('trial_ends_on', 'Ends %s'), $fmtDate($ends))) : '')
                . '<span class="vy-trial__bar" role="progressbar" aria-valuemin="0" aria-valuemax="' . $totalDays . '" aria-valuenow="' . $left . '" aria-label="' . vayuma_ui_h($leftLabel) . '"><span style="width:' . $pct . '%"></span></span>';
            if ($left <= 5) $tone = 'gold';
            $actions = $left <= 5
                ? '<a href="subscription.php#subscription-details" class="va-btn va-btn--accent va-btn--sm">' . vayuma_ui_h(vayuma_ui_t('trial_cta_renew', 'Renew')) . '</a>'
                : $viewPlan;
        } elseif ($accessible) {
            $pill = vayuma_ui_t('trial_pill_active', 'ACTIVE');
            $title = vayuma_ui_t('trial_title_active', 'Your plan is active');
            $exp = !empty($subscription['expires_at']) ? strtotime((string)$subscription['expires_at']) : false;
            if ($exp) {
                $left = max(0, (int)ceil(($exp - $now) / 86400));
                $countdown = '<span class="vy-trial__days" data-num>' . vayuma_ui_h($left === 1 ? vayuma_ui_t('trial_day_left', '1 day left') : sprintf(vayuma_ui_t('trial_days_left', '%d days left'), $left)) . '</span> · ' . vayuma_ui_h(sprintf(vayuma_ui_t('trial_ends_on', 'Ends %s'), $fmtDate($exp)));
                if ($left <= 5) $tone = 'gold';
            }
            $actions = $viewPlan;
        } else {
            $trialEligible = $planType === 'paid' && (int)($subscription['trial_days'] ?? 0) > 0 && empty($subscription['has_used_trial']);
            $csrf = (string)($_SESSION['vayuma_csrf_token'] ?? '');
            if ($trialEligible) {
                $dismissalNotice = 'trial-claim-v1';
                $legacy = 'va-sub-banner--payment-due';
                $tone = 'gold';
                $dismissableState = true;
                $pill = vayuma_ui_t('trial_pill_trial', 'FREE MONTH');
                $title = vayuma_ui_t('trial_title_claim', '61 free days are waiting for you');
                $sub = vayuma_ui_t('trial_sub_claim', 'Claim once — no card, no M-Pesa, no automatic charges.');
                $actions = $csrf !== ''
                    ? '<form method="post" action="claim_trial.php"><input type="hidden" name="csrf_token" value="' . vayuma_ui_h($csrf) . '"><button type="submit" class="va-btn va-btn--accent va-btn--sm">' . vayuma_ui_h(vayuma_ui_t('trial_cta_claim', 'Claim free plan')) . '</button></form>'
                    : '<a href="subscription.php" class="va-btn va-btn--accent va-btn--sm">' . vayuma_ui_h(vayuma_ui_t('trial_cta_claim', 'Claim free plan')) . '</a>';
            } else {
                $expired = $state['key'] === 'expired';
                $legacy = $expired ? 'va-sub-banner--expired' : 'va-sub-banner--payment-due';
                $tone = $expired ? 'danger' : 'gold';
                // "PAYMENT DUE" only for a genuinely past-due plan; grace,
                // suspension and pending approval say exactly that.
                $pill = $expired ? vayuma_ui_t('trial_pill_expired', 'EXPIRED')
                    : ($state['payment_due'] ? vayuma_ui_t('trial_pill_due', 'PAYMENT DUE') : $state['label']);
                $title = $expired ? vayuma_ui_t('trial_title_expired', 'Your plan has ended') : vayuma_ui_t('trial_title_due', 'Renew to keep full access');
                $sub = vayuma_ui_t('trial_sub_records', 'Your records are safe. Renew via M-Pesa Paybill to reopen everything.');
                $actions = '<a href="subscription.php#subscription-details" class="va-btn va-btn--accent va-btn--sm" data-renew-trigger>' . vayuma_ui_h(vayuma_ui_t('trial_cta_renew', 'Renew')) . '</a>';
            }
        }

        $classes = 'vy-trial va-sub-banner ' . $legacy . ($tone !== 'ok' ? ' vy-trial--' . $tone : '');
        if ($dismissableState) {
            $dismissLabel = $dismissalNotice === 'free-plan-v1'
                ? vayuma_ui_t('dismiss_free_plan_notice', 'Dismiss Free Plan notice')
                : vayuma_ui_t('dismiss_notice', 'Dismiss notice');
            $dismissBtn = '<button type="button" class="va-btn va-btn--ghost va-btn--sm" data-dismiss-free-banner hidden aria-label="' . vayuma_ui_h($dismissLabel) . '"><span aria-hidden="true">×</span><span>' . vayuma_ui_h(vayuma_ui_t('dismiss', 'Dismiss')) . '</span></button>';
            if (strpos($actions, 'data-dismiss-free-banner') === false) { $actions .= $dismissBtn; }
        }
        $freeAttr = $dismissableState ? ' data-free-banner' : '';
        $html = '<div class="' . $classes . '"' . $freeAttr . '>'
            . '<span class="vy-trial__pill va-sub-banner--badge">' . vayuma_ui_h($pill) . '</span>'
            . '<div class="vy-trial__body va-sub-banner--content">'
            . '<p class="vy-trial__title va-sub-banner--title">' . vayuma_ui_h($title) . '</p>'
            . ($countdown !== '' ? '<p class="vy-trial__sub va-sub-banner--sub">' . $countdown . '</p>' : ($sub !== '' ? '<p class="vy-trial__sub va-sub-banner--sub">' . vayuma_ui_h($sub) . '</p>' : ''))
            . '</div>'
            . ($actions !== '' ? '<div class="vy-trial__actions va-sub-banner--actions">' . $actions . '</div>' : '')
            . '</div>';
        if ($dismissableState) {
            // Per-account preference only; losing storage never changes subscription access.
            // Key is scoped to this notice id + this signed-in account, so one
            // staff member's dismissal never mutes another account's notices.
            $key = 'vayuma_subscription_notice_' . $dismissalNotice . '_' . $userId;
            $html .= '<script>(function(){var s=document.currentScript,banner=s&&s.previousElementSibling;if(!banner)return;var button=banner.querySelector("[data-dismiss-free-banner]"),key=' . json_encode($key) . ';if(!button)return;try{if(localStorage.getItem(key)==="1"){banner.hidden=true;}}catch(e){}button.hidden=false;button.addEventListener("click",function(){banner.hidden=true;try{localStorage.setItem(key,"1");}catch(e){}});}());</script>';
        }
        return $html;
    }
}
