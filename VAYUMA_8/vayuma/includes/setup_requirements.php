<?php
/**
 * VAYUMA — THE setup progress model (single source of truth).
 *
 * Before this file existed, four different numbers answered "how far along is
 * this farmer?": the 3-step wizard, the 5-step farm_setup.php flow, the
 * dashboard's 4-step strip (location / any crop / planting date / payout) and
 * the notification bell's 5-step checklist. Only one of them — the completion
 * gate in includes/setup_lifecycle.php — decided whether a farmer could reach
 * the dashboard, and none of the others measured the same thing. A farmer could
 * be shown "4/4 · 100%" while the gate refused them, or "2/4" while the gate was
 * already satisfied.
 *
 * This file defines the requirements ONCE:
 *   - vayuma_setup_requirement_defs()  what each requirement means and where it
 *                                      is satisfied (also the wizard step that
 *                                      collects it),
 *   - vayuma_setup_flags_sql()         the one SELECT that reads them,
 *   - vayuma_setup_eval_flags()        the PURE evaluator (PHP is the judge, so
 *                                      NULL/''/0 handling is identical for every
 *                                      caller),
 *   - vayuma_setup_requirements()      the read model the UI consumes.
 *
 * includes/setup_lifecycle.php (the gate), lib/farmer_dashboard.php (the strip),
 * setup_wizard.php (the journey), includes/next_steps_widget.php and
 * lib/notification_center.php (the reminders) all consume this model. The gate
 * and the read model cannot drift because they share both the SQL and the
 * evaluator.
 *
 * Requirements split in two tiers, and the distinction matters:
 *   required    — the gate will not stamp setup_completed_at without them.
 *   recommended — real capability the farmer is missing (GPS pin, M-Pesa payout,
 *                 AI alert thresholds) but which must never be presented as
 *                 "setup incomplete", because it isn't. Progress counts the
 *                 required tier only.
 *
 * Every function here is defensive: a missing table or a DB fault yields
 * null/'available' => false, never a wrong tick and never an exception, so a
 * schema problem cannot hide the dashboard (2026-12-14 outage rule).
 */

if (!function_exists('vayuma_setup_requirement_defs')) {

    /**
     * Ordered requirement catalogue.
     *   tier     required|recommended
     *   step     the setup_wizard.php step that satisfies it (0 = not in the wizard)
     *   route    href builder: %d is the farm id when the page needs one
     *   icon     glyph key from frontend/images/nav-icons.svg
     *
     * @return array<string, array<string, mixed>>
     */
    function vayuma_setup_requirement_defs(): array
    {
        return [
            'name' => ['tier' => 'required', 'step' => 1, 'route' => 'setup_wizard.php?step=1', 'icon' => 'farms',
                'label_key' => 'sr_name', 'cta_key' => 'sr_name_cta'],
            'size' => ['tier' => 'required', 'step' => 1, 'route' => 'setup_wizard.php?step=1', 'icon' => 'score',
                'label_key' => 'sr_size', 'cta_key' => 'sr_size_cta'],
            'unit' => ['tier' => 'required', 'step' => 1, 'route' => 'setup_wizard.php?step=1', 'icon' => 'score',
                'label_key' => 'sr_unit', 'cta_key' => 'sr_unit_cta'],
            // land_tenure was a completion requirement until 2026-12-22, when the
            // operator removed it: most smallholders farm family or communal land
            // and could not answer "Owned / Leased / Other" meaningfully, so the
            // field stalled setup for people whose farm data was otherwise complete.
            // The column stays (farms.land_tenure, still editable in Profile and on
            // the farm editor) but nothing in the setup journey asks for it, blocks
            // on it, or nudges about it.
            'location' => ['tier' => 'required', 'step' => 1, 'route' => 'setup_wizard.php?step=1', 'icon' => 'climate',
                'label_key' => 'sr_location', 'cta_key' => 'sr_location_cta'],
            'enterprise' => ['tier' => 'required', 'step' => 2, 'route' => 'setup_wizard.php?step=2', 'icon' => 'livestock',
                'label_key' => 'sr_enterprise', 'cta_key' => 'sr_enterprise_cta'],
            'consent' => ['tier' => 'required', 'step' => 3, 'route' => 'setup_wizard.php?step=3', 'icon' => 'verify',
                'label_key' => 'sr_consent', 'cta_key' => 'sr_consent_cta'],

            // Recommended: capability, not completion.
            'gps' => ['tier' => 'recommended', 'step' => 0, 'route' => 'farm_edit.php?id=%d#gpsCardSection', 'icon' => 'weather',
                'label_key' => 'sr_gps', 'cta_key' => 'sr_gps_cta'],
            'payout' => ['tier' => 'recommended', 'step' => 0, 'route' => 'profile.php#su-personal', 'icon' => 'cashbook',
                'label_key' => 'sr_payout', 'cta_key' => 'sr_payout_cta'],
            'ai_prefs' => ['tier' => 'recommended', 'step' => 0, 'route' => 'ai_preferences.php', 'icon' => 'ai',
                'label_key' => 'sr_ai_prefs', 'cta_key' => 'sr_ai_prefs_cta'],
        ];
    }

    /**
     * The single SELECT behind both the gate and the read model.
     * Placeholders are replaced by the caller: :farm (int), :user (int).
     *
     * farm_name / farm_size / farm_size_unit are returned RAW and judged in
     * PHP by vayuma_eval_flags(), because "numeric AND > 0" and "unit is one of
     * two values" read differently in MySQL and PHP for rows like '0.0', '' and
     * NULL — and a farmer must never be told a step is done that the gate then
     * refuses.
     */
    function vayuma_setup_flags_sql(): string
    {
        return 'SELECT
                    f.id AS farm_id,
                    f.farm_name, f.farm_size, f.farm_size_unit, f.status AS farm_status,
                    EXISTS(SELECT 1 FROM farm_locations fl WHERE fl.farm_id = f.id
                        AND (NULLIF(TRIM(fl.county_name), \'\') IS NOT NULL
                             OR fl.county_id IS NOT NULL
                             OR (fl.latitude IS NOT NULL AND fl.longitude IS NOT NULL))) AS has_location,
                    EXISTS(SELECT 1 FROM farm_locations fl2 WHERE fl2.farm_id = f.id
                        AND fl2.latitude IS NOT NULL AND fl2.longitude IS NOT NULL) AS has_gps,
                    EXISTS(SELECT 1 FROM farm_crops fc WHERE fc.farm_id = f.id
                        AND fc.is_primary = 1 AND NULLIF(TRIM(fc.crop_name), \'\') IS NOT NULL) AS has_primary,
                    (SELECT p.agronomic_consent_at FROM farmer_onboarding_progress p WHERE p.user_id = f.user_id LIMIT 1) AS consent_at,
                    (SELECT COUNT(*) FROM farmer_ai_preferences ap WHERE ap.user_id = f.user_id) AS ai_prefs,
                    u.phone AS user_phone,
                    p.primary_farm_id, p.setup_current_step, p.setup_completed_at,
                    p.experience_level, p.preferred_language, p.daily_reminder_time, p.timezone
                FROM farms f
                INNER JOIN users u ON u.id = f.user_id
                LEFT JOIN farmer_intelligence_profiles p ON p.user_id = f.user_id
                WHERE f.user_id = :user AND f.id = :farm
                LIMIT 1';
    }

    /**
     * PURE: one SQL row in, requirement flags out.
     * Deliberately independent of the connection so it can be unit-tested and
     * reused by the gate (which fetches the same row inside its transaction).
     *
     * @return array<string, bool>
     */
    function vayuma_setup_eval_flags(array $row): array
    {
        $size = $row['farm_size'] ?? null;
        $unit = strtolower(trim((string)($row['farm_size_unit'] ?? '')));
        return [
            'name' => trim((string)($row['farm_name'] ?? '')) !== '',
            'size' => is_numeric($size) && (float)$size > 0,
            'unit' => in_array($unit, ['acres', 'hectares'], true),
            'location' => (int)($row['has_location'] ?? 0) === 1,
            'enterprise' => (int)($row['has_primary'] ?? 0) === 1,
            'consent' => trim((string)($row['consent_at'] ?? '')) !== '',
            'gps' => (int)($row['has_gps'] ?? 0) === 1,
            'payout' => trim((string)($row['user_phone'] ?? '')) !== '',
            'ai_prefs' => (int)($row['ai_prefs'] ?? 0) > 0,
        ];
    }

    /** Requirement keys the completion gate enforces. */
    function vayuma_setup_required_keys(): array
    {
        return array_keys(array_filter(vayuma_setup_requirement_defs(),
            static fn(array $d): bool => $d['tier'] === 'required'));
    }

    /** Do the flags satisfy every REQUIRED requirement? (the gate's question) */
    function vayuma_setup_gate_satisfied(array $flags): bool
    {
        foreach (vayuma_setup_required_keys() as $key) {
            if (empty($flags[$key])) return false;
        }
        return true;
    }

    /**
     * Which wizard step this farmer should be on. Required items come first;
     * recommended ones never pull a completed farmer back into the wizard.
     */
    function vayuma_setup_wizard_step(array $flags, int $savedStep = 1): int
    {
        $defs = vayuma_setup_requirement_defs();
        foreach ($defs as $key => $def) {
            if ($def['tier'] !== 'required') continue;
            if (empty($flags[$key])) return max(1, min(3, (int)$def['step']));
        }
        return $savedStep > 3 ? 3 : max(1, $savedStep);
    }

    /**
     * Read model for the UI.
     *
     * Picks the farmer's PRIMARY farm the same way the dashboard does
     * (farmer_intelligence_profiles.primary_farm_id, else the oldest active
     * farm) — the notification bell used to read the oldest farm only, so a
     * member with two farms was reminded about the one they were not working
     * on.
     *
     * @return array{available:bool,farm_id:int,items:array,required:array,recommended:array,
     *               done:int,total:int,pct:int,open:bool,next:?array,next_recommended:?array,
     *               flags:array,gate_done:bool,completed_at:?string,wizard_step:int,
     *               experience:string,language:string,reminder_time:string,reminder_ready:bool}|null
     *         null when the state cannot be read at all (never guess).
     */
    function vayuma_setup_requirements($conn, int $userId, int $farmId = 0, ?string $lang = null): ?array
    {
        if ($userId < 1) return null;
        try {
            $defs = vayuma_setup_requirement_defs();
            $profile = vayuma_setup_read_profile($conn, $userId);

            // Which farm are we measuring?
            if ($farmId < 1) $farmId = (int)($profile['primary_farm_id'] ?? 0);
            $farmLookupFailed = false;
            if ($farmId < 1) {
                $farmId = vayuma_setup_oldest_active_farm($conn, $userId);
                if ($farmId < 0) $farmLookupFailed = true;   // unreadable, not empty
                $farmId = max(0, $farmId);
            }
            if ($farmLookupFailed) return null;
            if ($farmId < 1) {
                // No farm yet: nothing is satisfied and every step funnels into
                // the wizard. total/done stay honest (0/6).
                $items = [];
                foreach ($defs as $key => $def) {
                    $items[$key] = $defs[$key] + ['key' => $key, 'done' => false,
                        'label' => vayuma_setup_label($def['label_key'], $lang),
                        'cta' => vayuma_setup_label($def['cta_key'], $lang),
                        'href' => 'setup_wizard.php?step=' . max(1, (int)($def['step'] ?: 1))];
                }
                return vayuma_setup_pack($items, [], $userId, 0, $profile, 1);
            }

            $row = vayuma_setup_fetch_flags($conn, $userId, $farmId);
            if ($row === null) return null;
            foreach (['setup_current_step', 'experience_level', 'preferred_language', 'daily_reminder_time', 'timezone'] as $k) {
                if (($row[$k] ?? null) === null && isset($profile[$k]) && $profile[$k] !== null) $row[$k] = $profile[$k];
            }

            $flags = vayuma_setup_eval_flags($row);
            $items = [];
            foreach ($defs as $key => $def) {
                $href = $def['route'];
                if (str_contains($href, '%d')) $href = sprintf($href, $farmId);
                $items[$key] = $def + ['key' => $key, 'done' => !empty($flags[$key]),
                    'label' => vayuma_setup_label($def['label_key'], $lang),
                    'cta' => vayuma_setup_label($def['cta_key'], $lang),
                    'href' => $href];
            }
            $step = vayuma_setup_wizard_step($flags, (int)($row['setup_current_step'] ?? $profile['setup_current_step'] ?? 1));
            return vayuma_setup_pack($items, $flags, $userId, $farmId,
                ['setup_current_step' => $step, 'setup_completed_at' => $row['setup_completed_at'] ?? $profile['setup_completed_at'] ?? null,
                 'experience_level' => $row['experience_level'] ?? 'beginner', 'preferred_language' => $row['preferred_language'] ?? 'en',
                 'daily_reminder_time' => $row['daily_reminder_time'] ?? '06:30:00', 'timezone' => $row['timezone'] ?? 'Africa/Nairobi'],
                $step);
        } catch (Throwable $e) {
            error_log('VAYUMA setup requirements skipped: ' . get_class($e));
            return null;
        }
    }

    /**
     * Same model, pre-fetched rows — used by the wizard (which already holds the
     * farm/location/crop rows) and by tests, with no extra queries.
     */
    function vayuma_setup_requirements_from_rows(array $farm, array $flags = [], ?array $profile = null, ?string $lang = null): array
    {
        $defs = vayuma_setup_requirement_defs();
        if (!$flags) $flags = vayuma_setup_eval_flags($farm + ['has_location' => 0, 'has_gps' => 0, 'has_primary' => 0, 'ai_prefs' => 0]);
        $farmId = (int)($farm['id'] ?? 0);
        $items = [];
        foreach ($defs as $key => $def) {
            $href = $def['route'];
            if (str_contains($href, '%d')) $href = sprintf($href, $farmId);
            $items[$key] = $def + ['key' => $key, 'done' => !empty($flags[$key]),
                'label' => vayuma_setup_label($def['label_key'], $lang),
                'cta' => vayuma_setup_label($def['cta_key'], $lang), 'href' => $href];
        }
        return vayuma_setup_pack($items, $flags, (int)($farm['user_id'] ?? 0), $farmId, $profile ?? [],
            (int)($profile['setup_current_step'] ?? 1));
    }

    /* ---------------------------------------------------------- internals */

    /** @internal shared tail of both builders */
    function vayuma_setup_pack(array $items, array $flags, int $userId, int $farmId, ?array $profile, int $step): array
    {
        $required = array_values(array_filter($items, static fn(array $i): bool => $i['tier'] === 'required'));
        $recommended = array_values(array_filter($items, static fn(array $i): bool => $i['tier'] === 'recommended'));
        $done = count(array_filter($required, static fn(array $i): bool => $i['done']));
        $total = count($required);
        $next = null;
        foreach ($required as $i) if (!$i['done']) { $next = $i; break; }
        $nextRecommended = null;
        foreach ($recommended as $i) if (!$i['done']) { $nextRecommended = $i; break; }
        $flags = $flags ?: array_column($items, 'done', 'key');
        $gateDone = $next === null;
        return [
            'available' => true,
            'user_id' => $userId,
            'farm_id' => $farmId,
            'items' => $items,
            'required' => $required,
            'recommended' => $recommended,
            'done' => $done,
            'total' => $total,
            'pct' => $total > 0 ? (int)round($done / $total * 100) : 0,
            'open' => !$gateDone,
            'next' => $next,
            'next_recommended' => $nextRecommended,
            'flags' => $flags,
            'gate_done' => $gateDone,
            'completed_at' => $profile['setup_completed_at'] ?? null,
            'wizard_step' => max(1, min(3, $step)),
            'experience' => (string)($profile['experience_level'] ?? 'beginner'),
            'language' => (string)($profile['preferred_language'] ?? 'en'),
            'reminder_time' => (string)($profile['daily_reminder_time'] ?? '06:30:00'),
            'timezone' => (string)($profile['timezone'] ?? 'Africa/Nairobi'),
        ];
    }

    /**
     * Where a legacy farm_setup.php URL should now go, or null to render here.
     *
     * setup_wizard.php is the single setup journey: it is the only page that
     * collects everything the completion gate demands (six essentials), and the only one
     * that records the farmer signals the Intelligence Engine and the
     * Notification Centre read (experience, advice language, reminder time).
     * farm_setup.php asked for a subset and kept its own progress ledger, so a
     * farmer could finish it and still be refused by the dashboard.
     *
     * Returning null is deliberate in three cases, and each one is a trap:
     *   POST          — queued offline saves still land on auth/save_farm_step.php
     *   intent=new    — the wizard edits the PRIMARY farm; an "add another farm"
     *                   click must not overwrite farm #1
     *   no sync tables— setup_wizard.php redirects to farm_setup.php in exactly
     *                   that case; honouring both directions would loop forever
     *
     * A farmer who already completed setup is EDITING, not setting up, so they
     * get the real editor for that data instead of being bounced out of the
     * dashboard.
     *
     * @param array $get   the query string ($_GET)
     * @param string $method HTTP method
     * @param array|null $gate vayuma_setup_gate_state() result
     * @param bool $wizardAvailable sync tables present and the wizard can run
     * @param int $farmId resolved farm id for this request
     * @return array{href:string,reason:string}|null null = render farm_setup.php
     */
    function vayuma_setup_legacy_route(array $get, string $method = 'GET', ?array $gate = null, bool $wizardAvailable = true, int $farmId = 0): ?array
    {
        // Wizard step each legacy farm_setup.php step corresponds to. 'review' is the
        // wizard's own step 3 (review + agronomic consent), not a step to redo.
        $map = ['welcome' => 1, 'identity' => 1, 'location' => 1, 'baseline' => 2, 'review' => 3];
        $step = (string)($get['step'] ?? '');
        if ($step === 'crop') $step = 'baseline';        // next-step deep link
        if ($method !== 'GET' || isset($get['intent']) || !isset($map[$step]) || !$wizardAvailable) return null;
        if (is_array($gate) && !empty($gate['setup_completed_at'])) {
            $href = in_array($step, ['identity', 'location'], true)
                ? ($farmId > 0 ? 'farm_edit.php?id=' . $farmId : 'my_farms.php')
                : ($farmId > 0 ? 'crops_enterprises.php?farm_id=' . $farmId : 'my_farms.php');
            return ['href' => $href, 'reason' => 'already_setup'];
        }
        $wanted = $map[$step];
        if ($farmId < 1 && $wanted > 1) $wanted = 1;     // no farm to attach an enterprise to yet
        return ['href' => 'setup_wizard.php?step=' . $wanted, 'reason' => 'single_journey'];
    }

    /**
     * @internal Read the requirement row for one farm.
     *
     * Two statements instead of one: the intelligence columns
     * (preferred_language, daily_reminder_time, …) are added by guarded ALTERs,
     * so on a database that has not run them yet the full SELECT cannot even be
     * prepared. Falling back to the core projection keeps progress working and
     * lets the caller fill personalisation from farmer_intelligence_profiles
     * separately — a half-migrated host must not lose the setup strip.
     */
    function vayuma_setup_fetch_flags($conn, int $userId, int $farmId): ?array
    {
        $core = 'SELECT
                    f.id AS farm_id,
                    f.farm_name, f.farm_size, f.farm_size_unit, f.status AS farm_status,
                    EXISTS(SELECT 1 FROM farm_locations fl WHERE fl.farm_id = f.id
                        AND (NULLIF(TRIM(fl.county_name), \'\') IS NOT NULL
                             OR fl.county_id IS NOT NULL
                             OR (fl.latitude IS NOT NULL AND fl.longitude IS NOT NULL))) AS has_location,
                    EXISTS(SELECT 1 FROM farm_locations fl2 WHERE fl2.farm_id = f.id
                        AND fl2.latitude IS NOT NULL AND fl2.longitude IS NOT NULL) AS has_gps,
                    EXISTS(SELECT 1 FROM farm_crops fc WHERE fc.farm_id = f.id
                        AND fc.is_primary = 1 AND NULLIF(TRIM(fc.crop_name), \'\') IS NOT NULL) AS has_primary,
                    (SELECT p2.agronomic_consent_at FROM farmer_onboarding_progress p2 WHERE p2.user_id = f.user_id LIMIT 1) AS consent_at,
                    (SELECT COUNT(*) FROM farmer_ai_preferences ap WHERE ap.user_id = f.user_id) AS ai_prefs,
                    u.phone AS user_phone
                FROM farms f
                INNER JOIN users u ON u.id = f.user_id
                WHERE f.user_id = ? AND f.id = ?
                LIMIT 1';
        foreach ([vayuma_setup_flags_sql(), $core] as $sql) {
            try {
                $stmt = $conn->prepare(str_replace([':user', ':farm'], ['?', '?'], $sql));
                if (!$stmt) continue;
                $stmt->bind_param('ii', $farmId, $userId);
                if (!$stmt->execute()) { $stmt->close(); continue; }
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($row !== null) return $row;
            } catch (Throwable $e) {
                continue;   // next projection
            }
        }
        return null;
    }

    /** @internal label lookup that tolerates language.php not being loaded yet. */
    function vayuma_setup_label(string $key, ?string $lang = null): string
    {
        static $dict = null;
        if ($dict === null) {
            // lang_setup.php merges itself into language.php's $translations and
            // unsets its own variable, so read the merge target. When
            // language.php has not run (CLI probes, POST redirect handlers) the
            // include builds a fresh local array instead.
            $translations = $GLOBALS['translations'] ?? [];
            include __DIR__ . '/lang_setup.php';
            $dict = is_array($translations ?? null) ? $translations : [];
        }
        if ($lang === null) {
            // language.php keeps the active language in $current_language; pages
            // that run before it loads (CLI probes, POST redirects) default to en.
            $active = $GLOBALS['current_language'] ?? (function_exists('vayuma_lang_is_sw') && vayuma_lang_is_sw() ? 'sw' : 'en');
            $lang = $active === 'sw' ? 'sw' : 'en';
        } else {
            $lang = strtolower(substr($lang, 0, 2)) === 'sw' ? 'sw' : 'en';
        }
        $label = $dict[$lang][$key] ?? $dict['en'][$key] ?? null;
        return is_string($label) && $label !== '' ? $label : $key;
    }

    /** @internal */
    function vayuma_setup_read_profile($conn, int $userId): array
    {
        try {
            $stmt = $conn->prepare('SELECT primary_farm_id, setup_current_step, setup_completed_at, experience_level,
                        preferred_language, daily_reminder_time, timezone
                    FROM farmer_intelligence_profiles WHERE user_id = ? LIMIT 1');
            if (!$stmt) return [];
            $stmt->bind_param('i', $userId);
            if (!$stmt->execute()) { $stmt->close(); return []; }
            $row = $stmt->get_result()->fetch_assoc() ?: [];
            $stmt->close();
            return $row;
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * @internal Oldest active farm id: 0 = the member genuinely has no farm,
     * -1 = the question could not be answered. Callers must not render "0 of 7"
     * for a database fault; that would tell an established farmer to start over.
     */
    function vayuma_setup_oldest_active_farm($conn, int $userId): int
    {
        try {
            $stmt = $conn->prepare('SELECT id FROM farms WHERE user_id = ? AND status = "active" ORDER BY id ASC LIMIT 1');
            if (!$stmt) return -1;
            $stmt->bind_param('i', $userId);
            if (!$stmt->execute()) { $stmt->close(); return -1; }
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            return (int)($row['id'] ?? 0);
        } catch (Throwable $e) {
            return -1;
        }
    }
}
