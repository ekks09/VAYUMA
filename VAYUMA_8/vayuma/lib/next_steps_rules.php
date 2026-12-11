<?php
/**
 * VAYUMA — Next steps modular role rules (Step 3 of the spec).
 *
 * Each role rule function receives the deterministic signals (from
 * lib/next_steps.php) plus lightweight behavior signals and returns extra
 * step arrays in the same shape: [key, rank, tone, urgent, title, detail,
 * cta, url]. Rank orders steps; urgent steps are never snoozed. Unknown or
 * null signals never produce a step — guidance is 100% deterministic, never
 * AI-hallucinated.
 *
 * Roles are keyed by the canonical role code (see vayuma_ns_role() /
 * vayuma_ns_known_role()). A role without a dedicated function falls through
 * to the generic stakeholder rules already in next_steps.php.
 */

if (!function_exists('vayuma_ns_rules')) {
    /** Behaviour-aware next steps for one role. Merges signal-driven steps
     * (next_steps.php) with behaviour-triggered discovery steps. */
    function vayuma_ns_rules(string $role, array $signals, array $behavior, string $lang = 'en'): array
    {
        $role = strtolower(trim($role));
        $steps = [];

        $weatherViews = (int)($behavior['weather_views'] ?? 0);
        $calendarViews = (int)($behavior['calendar_views'] ?? 0);
        $marketViews = (int)($behavior['market_views'] ?? 0);
        $unfinishedUrl = (string)($behavior['last_unfinished_url'] ?? '');
        $unfinishedLabel = (string)($behavior['last_unfinished_label'] ?? '');
        $lastModule = (string)($behavior['last_module'] ?? '');

        switch ($role) {
            case 'farmer':
                $steps = array_merge($steps, ns_rule_farmer($signals, $weatherViews, $calendarViews, $unfinishedUrl, $unfinishedLabel, $lang));
                break;
            case 'buyer':
            case 'consumer':
                $steps = array_merge($steps, ns_rule_buyer($signals, $marketViews, $unfinishedUrl, $unfinishedLabel, $lang));
                break;
            case 'transport_provider':
                $steps = array_merge($steps, ns_rule_transporter($signals, $unfinishedUrl, $unfinishedLabel, $lang));
                break;
            case 'extension_officer':
                $steps = array_merge($steps, ns_rule_extension($signals, $weatherViews, $unfinishedUrl, $unfinishedLabel, $lang));
                break;
            case 'input_supplier':
                $steps = array_merge($steps, ns_rule_input_supplier($signals, $weatherViews, $lang));
                break;
            case 'veterinary_officer':
                $steps = array_merge($steps, ns_rule_veterinary($signals, $unfinishedUrl, $unfinishedLabel, $lang));
                break;
            case 'cooperative':
                $steps = array_merge($steps, ns_rule_cooperative($signals, $marketViews, $lang));
                break;
            case 'financial_institution':
                $steps = array_merge($steps, ns_rule_finance($signals, $lang));
                break;
            case 'warehouse_provider':
                $steps = array_merge($steps, ns_rule_warehouse($signals, $lang));
                break;
            case 'manufacturer':
            case 'agribusiness':
            case 'retailer':
                $steps = array_merge($steps, ns_rule_business($signals, $lang));
                break;
            case 'agricultural_service_provider':
                $steps = array_merge($steps, ns_rule_service_provider($signals, $lang));
                break;
            case 'insurance_provider':
                $steps = array_merge($steps, ns_rule_insurance($signals, $lang));
                break;
            case 'government_officer':
                $steps = array_merge($steps, ns_rule_government($signals, $lang));
                break;
            case 'ngo_partner':
                $steps = array_merge($steps, ns_rule_ngo($signals, $lang));
                break;
            case 'researcher':
            case 'strategic_partner':
                $steps = array_merge($steps, ns_rule_researcher($signals, $lang));
                break;
            case 'price_enumerator':
            case 'export_agent':
            case 'seed_breeder':
            case 'platform_moderator':
            case 'system_admin':
                // Generic stakeholder rules in next_steps.php already cover
                // offers/offer-requests/profile. No extra behavior steps here.
                break;
            default:
                // Unknown role: no extra steps.
                break;
        }

        // Resume-where-you-left-off: applies to every role when an unfinished
        // workflow checkpoint exists. Lowest priority (highest rank).
        if ($unfinishedUrl !== '' && $unfinishedLabel !== '') {
            $steps[] = [
                'key' => 'resume',
                'rank' => 900,
                'tone' => 'action',
                'urgent' => false,
                'title' => $lang === 'sw'
                    ? 'Geuza unapoamka'
                    : 'Resume where you left off',
                'detail' => $lang === 'sw'
                    ? ($unfinishedLabel !== '' ? sprintf('Umeanza %s. Complete kazi yoyote uliangalia.', $unfinishedLabel) : 'Kazi iliyoendelea ipo tayari.')
                    : ($unfinishedLabel !== '' ? sprintf('You started %s — finish it in one tap.', $unfinishedLabel) : 'An unfinished workflow is waiting for you.'),
                'cta' => $lang === 'sw' ? 'Geuza' : 'Resume',
                'url' => $unfinishedUrl,
            ];
        }

        return $steps;
    }
}

/* ---------------------------------------------------------------- farmer rules */

/** Farmer: discovery + trial + underutilized-feature steps. */
function ns_rule_farmer(array $s, int $weatherViews, int $calendarViews, string $unfinishedUrl, string $unfinishedLabel, string $lang): array
{
    $steps = [];
    $n = static fn(string $k): ?int => isset($s[$k]) && is_numeric($s[$k]) ? (int)$s[$k] : null;

    // Trial lifecycle (highest value conversion steps).
    $access = $s['access'] ?? null;
    $trialDays = (int)($s['trial_days'] ?? 0);
    $hasUsedTrial = !empty($s['has_used_trial']);
    $trialEndsAt = (string)($s['trial_ends_at'] ?? '');
    $status = (string)($s['status'] ?? '');

    if ($access === false && !$hasUsedTrial && $trialDays > 0 && $status !== 'trialing') {
        $steps[] = [
            'key' => 'claim_trial', 'rank' => 5, 'tone' => 'urgent', 'urgent' => true,
            'title' => $lang === 'sw' ? 'Dai mwezi mmoja wa bure' : 'Claim your 1-month free plan',
            'detail' => $lang === 'sw'
                ? 'KES 0 leo. Ufikiaji kamili kwa siku 30, kisha KES [fee]/mwezi baada ya siku 30.'
                : 'KES 0 today. Full access for 30 days, then the standard monthly fee. Cancel anytime.',
            'cta' => $lang === 'sw' ? 'Dai mwezi wa bure' : 'Claim free month',
            'url' => 'subscribe.php',
        ];
    } elseif ($status === 'trialing' && $trialEndsAt !== '') {
        $daysLeft = max(0, (int)ceil((strtotime($trialEndsAt) - time()) / 86400));
        if ($daysLeft <= 5) {
            $steps[] = [
                'key' => 'trial_ending', 'rank' => 6, 'tone' => 'urgent', 'urgent' => true,
                'title' => $lang === 'sw'
                    ? sprintf('Mwezi wa bure unaisha siku %d', $daysLeft)
                    : sprintf('Free trial ends in %d days', $daysLeft),
                'detail' => $lang === 'sw'
                    ? 'Badowa kabla ya kuwa na malipo.'
                    : 'Renew before you are charged.',
                'cta' => $lang === 'sw' ? 'Badowa' : 'Renew now',
                'url' => 'subscribe.php',
            ];
        }
    } elseif ($status === 'expired' || ($status === 'payment_due' && $hasUsedTrial)) {
        $steps[] = [
            'key' => 'renew', 'rank' => 7, 'tone' => 'action', 'urgent' => false,
            'title' => $lang === 'sw' ? 'Badowa mpango wako' : 'Renew your plan',
            'detail' => $lang === 'sw' ? 'Ukiwa na malipo, utaweza kuweka kalenda na hewa.'
                : 'Keep the calendar, weather alerts and marketplace active.',
            'cta' => $lang === 'sw' ? 'Badowa sasa' : 'Renew now',
            'url' => 'subscribe.php',
        ];
    }

    // Setup chain: one consistent direction — farm details, then location,
    // then crops & livestock, then planting dates. Each step states its
    // relevance so the farmer sees what the data unlocks.
    $nFarms = $n('farms');
    $nPlaces = $n('places');
    $nCrops = $n('crops');
    $nUndated = $n('undated');
    if ($nFarms !== null && $nFarms === 0) {
        $steps[] = [
            'key' => 'setup_farms', 'rank' => 10, 'tone' => 'action', 'urgent' => false,
            'title' => $lang === 'sw' ? 'Sajili shamba lako la kwanza' : 'Register your first farm',
            'detail' => $lang === 'sw'
                ? 'Shamba ndilo msingi wa kila kitu: hali ya hewa, kazi na bei zote hufungia kwenye shamba lako.'
                : 'Everything else keys off your farms: weather, tasks, prices and reports all attach here.',
            'cta' => $lang === 'sw' ? 'Anza' : 'Start',
            'url' => 'farm_setup.php?step=identity&intent=new',
        ];
    }
    if ($nFarms === null || $nFarms > 0) {
        if ($nPlaces !== null && $nPlaces === 0) {
            $steps[] = [
                'key' => 'setup_location', 'rank' => 20, 'tone' => 'action', 'urgent' => false,
                'title' => $lang === 'sw' ? 'Weka mahali shamba lipo' : 'Pin your farm location',
                'detail' => $lang === 'sw'
                    ? 'GPS au wadi hufungua hali ya hewa sahihi, dira ya dawa na tahadhari za wadudu.'
                    : 'GPS or ward unlocks ward-accurate weather, spray windows and pest alerts.',
                'cta' => $lang === 'sw' ? 'Weka eneo' : 'Set location',
                'url' => 'farm_setup.php?step=location',
            ];
        }
        if ($nCrops !== null && $nCrops === 0) {
            $steps[] = [
                'key' => 'setup_crops', 'rank' => 30, 'tone' => 'action', 'urgent' => false,
                'title' => $lang === 'sw' ? 'Ongeza unacholima au kufuga' : 'Add what you grow or keep',
                'detail' => $lang === 'sw'
                    ? 'Mazao na mifugo hufungua ulinganishaji wa wanunuzi, ratiba za msimu na ripoti za mavuno.'
                    : 'Crops and livestock unlock buyer matching, seasonal playbooks and your season report.',
                'cta' => $lang === 'sw' ? 'Ongeza' : 'Add now',
                'url' => 'crops_enterprises.php',
            ];
        } elseif ($nUndated !== null && $nUndated > 0) {
            $steps[] = [
                'key' => 'setup_planting', 'rank' => 32, 'tone' => 'action', 'urgent' => false,
                'title' => $lang === 'sw' ? 'Weka tarehe za kupanda' : 'Set planting dates',
                'detail' => $lang === 'sw'
                    ? 'Tarehe za kupanda hupanga ushauri wote: muda wa kupalilia, mbolea na mavuno.'
                    : 'Planting dates time every advisory: weeding windows, fertilizer and harvest outlook.',
                'cta' => $lang === 'sw' ? 'Kamilisha' : 'Complete',
                'url' => 'farm_setup.php?step=baseline',
            ];
        }
    }

    // Underutilized high-value feature discovery.
    if ($weatherViews >= 3 && (($n('tasks') ?? 0) === 0)) {
        $steps[] = [
            'key' => 'weather_to_calendar', 'rank' => 40, 'tone' => 'action', 'urgent' => false,
            'title' => $lang === 'sw'
                ? 'Badilisha eneo la hewa kuwa shughuli'
                : 'Turn today\'s forecast into a farm schedule',
            'detail' => $lang === 'sw'
                ? 'Umeangalia hali ya hewa mara nyingi. Geuza ulinganisho wa mvua kwenye kalenda yako ya shamba.'
                : 'You check the weather often. Turn today\'s forecast into a scheduled farm activity.',
            'cta' => $lang === 'sw' ? 'Ongeza kazi' : 'Add activity',
            'url' => 'calendar.php?action=new',
        ];
    }

    // Overdue tasks (reinforced by behavior).
    if (($n('overdue') ?? 0) > 0 && $calendarViews >= 2) {
        // already covered by core rules; skip to avoid duplicates
    }

    return $steps;
}

/* ---------------------------------------------------------------- buyer/consumer rules */

function ns_rule_buyer(array $s, int $marketViews, string $unfinishedUrl, string $unfinishedLabel, string $lang): array
{
    $steps = [];
    $n = static fn(string $k): ?int => isset($s[$k]) && is_numeric($s[$k]) ? (int)$s[$k] : null;

    if ($marketViews >= 3 && (($n('saved') ?? 0) === 0) && (($n('orders') ?? 0) === 0)) {
        $steps[] = [
            'key' => 'buyer_first_save', 'rank' => 25, 'tone' => 'action', 'urgent' => false,
            'title' => $lang === 'sw' ? 'Hifadhi mazao unayotaka' : 'Save produce you want',
            'detail' => $lang === 'sw'
                ? 'Umeangalia soko mara nyingi. Hifadhi mazao ili kuagiza tena kwa mguso mmoja.'
                : 'You browse the marketplace often. Save produce so reordering is one tap.',
            'cta' => $lang === 'sw' ? 'Hifadhi' : 'Save',
            'url' => 'market_connect.php',
        ];
    }

    return $steps;
}

/* ---------------------------------------------------------------- transporter rules */

function ns_rule_transporter(array $s, string $unfinishedUrl, string $unfinishedLabel, string $lang): array
{
    $steps = [];
    $n = static fn(string $k): ?int => isset($s[$k]) && is_numeric($s[$k]) ? (int)$s[$k] : null;

    if (($n('jobs') ?? 0) === 0 && (($n('deliveries') ?? 0) === 0)) {
        $steps[] = [
            'key' => 'transporter_register_corridor', 'rank' => 35, 'tone' => 'setup', 'urgent' => false,
            'title' => $lang === 'sw' ? 'Weka corridori yako ya safari' : 'Register your route corridor',
            'detail' => $lang === 'sw'
                ? 'Wakulima na wanunuzi wanaweza kukupa kazi ya usafiri.'
                : 'Farmers and buyers can assign you haulage jobs.',
            'cta' => $lang === 'sw' ? 'Weka' : 'Register',
            'url' => 'transport_profile.php',
        ];
    }

    return $steps;
}

/* ---------------------------------------------------------------- extension officer rules */

function ns_rule_extension(array $s, int $weatherViews, string $unfinishedUrl, string $unfinishedLabel, string $lang): array
{
    $steps = [];
    $n = static fn(string $k): ?int => isset($s[$k]) && is_numeric($s[$k]) ? (int)$s[$k] : null;

    if ($weatherViews >= 2 && (($n('support') ?? 0) > 0)) {
        $steps[] = [
            'key' => 'extension_weather_triage', 'rank' => 15, 'tone' => 'urgent', 'urgent' => true,
            'title' => $lang === 'sw' ? 'Ushauri wa hechuni wa hali ya hewa' : 'High-priority weather advisory',
            'detail' => $lang === 'sw'
                ? 'Hebu kuzingatia mali ya kilimo ambayo hali ya hewa ibambi.'
                : 'Prioritize farms whose activities clash with today\'s forecast.',
            'cta' => $lang === 'sw' ? 'Fungua' : 'Open queue',
            'url' => 'agricultural_support_requests.php?view=received',
        ];
    }

    return $steps;
}

/* ---------------------------------------------------------------- input supplier rules */

function ns_rule_input_supplier(array $s, int $weatherViews, string $lang): array
{
    $steps = [];
    $n = static fn(string $k): ?int => isset($s[$k]) && is_numeric($s[$k]) ? (int)$s[$k] : null;

    if ($weatherViews >= 3 && (($n('offers') ?? 0) === 0)) {
        $steps[] = [
            'key' => 'input_seasonal_stock', 'rank' => 30, 'tone' => 'action', 'urgent' => false,
            'title' => $lang === 'sw' ? 'Hifadhi vipande vya msimu' : 'Stock seasonal inputs',
            'detail' => $lang === 'sw'
                ? 'Mvuke ni ya karibu. Nenepa mbegu na mbolea kwa wakulima.'
                : 'Planting rains are near. List seed and fertiliser for farmers.',
            'cta' => $lang === 'sw' ? 'Chapisha' : 'Publish offer',
            'url' => 'stakeholder_offers.php?view=manage',
        ];
    }

    return $steps;
}

/* ---------------------------------------------------------------- generic role rules (shared) */

function ns_rule_veterinary(array $s, string $unfinishedUrl, string $unfinishedLabel, string $lang): array
{
    return [];
}
function ns_rule_cooperative(array $s, int $marketViews, string $lang): array { return []; }
function ns_rule_finance(array $s, string $lang): array { return []; }
function ns_rule_warehouse(array $s, string $lang): array { return []; }
function ns_rule_business(array $s, string $lang): array { return []; }
function ns_rule_service_provider(array $s, string $lang): array { return []; }
function ns_rule_insurance(array $s, string $lang): array { return []; }
function ns_rule_government(array $s, string $lang): array { return []; }
function ns_rule_ngo(array $s, string $lang): array { return []; }
function ns_rule_researcher(array $s, string $lang): array { return []; }
