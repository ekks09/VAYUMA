<?php
/**
 * VAYUMA — Canonical subscription / trial status (PURE, no database).
 *
 * One function decides what a member's plan is called everywhere it is
 * shown: the top account menu (includes/user_menu_data.php), the plan
 * banner (includes/components/ui_kit.php → vayuma_trial_banner) and the
 * farmer dashboard cards. An active free trial always reads
 * "Free Trial (29d left)" — never "Payment due". "Payment due" is only shown
 * when the account really is past due under the same rules the access guard
 * enforces (lib/subscription_lib.php → subscription_is_accessible).
 *
 *   $state = vayuma_subscription_state($subscriptionRow, time(), 'sw');
 *   $state['key']        trial | active | free | negotiated | pending | grace |
 *                        trial_available | payment_due | expired | suspended |
 *                        unavailable
 *   $state['label']      localised label (en / sw)
 *   $state['class']      active | grace | unavailable   (CSS modifier)
 *   $state['date']       the relevant end date (trial / grace / expiry) or null
 *   $state['date_label'] "Trial ends" / "Grace ends" / "Expiry" (localised)
 *   $state['days_left']  whole days left for trial / grace / active, or null
 *   $state['accessible'] bool — the member has working access right now
 *   $state['payment_due'] bool — true only for a genuine past-due account
 */

if (!function_exists('vayuma_subscription_state')) {
    /** Labels for the canonical states, en + sw (a missing sw key falls back to en). */
    function vayuma_subscription_state_strings(): array
    {
        return [
            'en' => [
                'trial' => 'Free Trial (%dd left)',
                'trial_last' => 'Free Trial (last day)',
                'active' => 'Active',
                'free' => 'Free',
                'negotiated' => 'Negotiated',
                'pending' => 'Awaiting approval',
                'grace' => 'Grace Period',
                'trial_available' => 'Free trial available',
                'payment_due' => 'Payment due',
                'expired' => 'Expired',
                'suspended' => 'Suspended',
                'unavailable' => 'Unavailable',
                'date_trial' => 'Trial ends',
                'date_grace' => 'Grace ends',
                'date_expiry' => 'Expiry',
            ],
            'sw' => [
                'trial' => 'Jaribio la Bure (siku %d zimebaki)',
                'trial_last' => 'Jaribio la Bure (siku ya mwisho)',
                'active' => 'Inatumika',
                'free' => 'Bure',
                'negotiated' => 'Mpango wa makubaliano',
                'pending' => 'Inasubiri idhini',
                'grace' => 'Muda wa nyongeza',
                'trial_available' => 'Jaribio la bure linapatikana',
                'payment_due' => 'Malipo yanadaiwa',
                'expired' => 'Imeisha',
                'suspended' => 'Imesimamishwa',
                'unavailable' => 'Haipatikani',
                'date_trial' => 'Jaribio linaisha',
                'date_grace' => 'Muda wa nyongeza unaisha',
                'date_expiry' => 'Mwisho',
            ],
        ];
    }

    /** en | sw — the explicit argument, else the page language, else en. */
    function vayuma_subscription_state_lang(?string $lang = null): string
    {
        if ($lang === null) {
            $lang = (string)($GLOBALS['current_language'] ?? 'en');
        }
        return $lang === 'sw' ? 'sw' : 'en';
    }

    function vayuma_subscription_state_text(string $key, string $lang, ...$args): string
    {
        $strings = vayuma_subscription_state_strings();
        $text = $strings[$lang][$key] ?? $strings['en'][$key] ?? $key;
        return $args ? vsprintf($text, $args) : $text;
    }

    /** Unix time for a stored date string, or null when empty/invalid. */
    function vayuma_subscription_state_time($value): ?int
    {
        if (!is_string($value) || trim($value) === '') return null;
        $ts = strtotime($value);
        return $ts === false ? null : $ts;
    }

    /** Whole days from $now until $until (at least 1 while it is still in the future). */
    function vayuma_subscription_state_days(int $until, int $now): int
    {
        return max(1, (int)ceil(($until - $now) / 86400));
    }

    /**
     * The canonical state for one user_subscriptions row (joined with its
     * plan: plan_type and trial_days are optional). PURE.
     */
    function vayuma_subscription_state(?array $sub, ?int $now = null, ?string $lang = null): array
    {
        $now = $now ?? time();
        $lang = vayuma_subscription_state_lang($lang);
        $make = static function (string $key, ?string $date = null, ?int $days = null, ?string $dateKey = null) use ($lang): array {
            $classes = ['trial' => 'active', 'active' => 'active', 'free' => 'active', 'negotiated' => 'active', 'grace' => 'grace'];
            if ($key === 'trial') {
                $label = $days !== null && $days <= 1
                    ? vayuma_subscription_state_text('trial_last', $lang)
                    : vayuma_subscription_state_text('trial', $lang, (int)$days);
            } else {
                $label = vayuma_subscription_state_text($key, $lang);
            }
            return [
                'key' => $key,
                'label' => $label,
                'class' => $classes[$key] ?? 'unavailable',
                'date' => $date,
                'date_label' => $dateKey !== null ? vayuma_subscription_state_text($dateKey, $lang) : null,
                'days_left' => $days,
                'accessible' => in_array($key, ['trial', 'active', 'free', 'negotiated'], true),
                'payment_due' => $key === 'payment_due',
                'lang' => $lang,
            ];
        };

        if (!$sub) return $make('unavailable');
        $status = (string)($sub['status'] ?? '');
        $trialEnd = vayuma_subscription_state_time($sub['trial_ends_at'] ?? null);
        $graceEnd = vayuma_subscription_state_time($sub['grace_period_ends_at'] ?? null);
        $expires = vayuma_subscription_state_time($sub['expires_at'] ?? null);
        $trialRunning = $trialEnd !== null && $trialEnd > $now;

        switch ($status) {
            case 'suspended':
                return $make('suspended');
            case 'trialing':
                // A trial that has ended is genuinely past due (the guard blocks it too).
                return $trialRunning
                    ? $make('trial', (string)$sub['trial_ends_at'], vayuma_subscription_state_days($trialEnd, $now), 'date_trial')
                    : $make('payment_due', $sub['trial_ends_at'] ?? null, null, 'date_trial');
            case 'payment_due':
                // A claimed trial that is still running is a trial, whatever a
                // role switch left in the status column.
                if ($trialRunning && (int)($sub['has_used_trial'] ?? 0) === 1) {
                    return $make('trial', (string)$sub['trial_ends_at'], vayuma_subscription_state_days($trialEnd, $now), 'date_trial');
                }
                if ($graceEnd !== null) {
                    return $graceEnd >= $now
                        ? $make('grace', (string)$sub['grace_period_ends_at'], vayuma_subscription_state_days($graceEnd, $now), 'date_grace')
                        : $make('expired', (string)$sub['grace_period_ends_at'], null, 'date_grace');
                }
                // Never claimed a free month on a paid plan: offer it, do not bill.
                // Without a `plan_type` column, a plan is "paid" when monthly_price > 0.
                if (array_key_exists('has_used_trial', $sub) && empty($sub['has_used_trial'])
                    && (float)($sub['monthly_price'] ?? 0) > 0 && (int)($sub['trial_days'] ?? 0) > 0) {
                    return $make('trial_available');
                }
                return $make('payment_due');
            case 'active':
                if ($expires === null || $expires >= $now) {
                    return $make('active', $sub['expires_at'] ?? null, $expires !== null ? vayuma_subscription_state_days($expires, $now) : null, $expires !== null ? 'date_expiry' : null);
                }
                return $make('expired', (string)$sub['expires_at'], null, 'date_expiry');
            case 'free_account':
                return $make('free');
            case 'negotiated_plan':
                return (int)($sub['negotiated_approved'] ?? 0) === 1 ? $make('negotiated', $sub['expires_at'] ?? null, null, !empty($sub['expires_at']) ? 'date_expiry' : null) : $make('pending');
            case 'expired':
                return $make('expired', $sub['expires_at'] ?? null, null, !empty($sub['expires_at']) ? 'date_expiry' : null);
        }
        return $make('unavailable');
    }
}
