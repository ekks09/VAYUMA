<?php
/** VAYUMA — Dashboard quick-log drawers (pipeline Layer 4).
 *
 * Server-rendered slide-over forms posting to the existing handlers with
 * return_to=farmer_dashboard.php. Every trigger is a real link to the full
 * page, so without JavaScript the drawers simply never open and the links
 * work as before.
 *
 * vayuma_quick_drawers_render($ctx) with:
 *   farm_id, crops (id/crop_name/is_primary), produce_categories (id/name),
 *   today (Y-m-d), county, sw (bool Kiswahili).
 */
function vayuma_quick_drawers_render(array $ctx): string
{
    $farmId = (int)($ctx['farm_id'] ?? 0);
    if ($farmId < 1) return '';
    $crops = is_array($ctx['crops'] ?? null) ? array_values(array_filter($ctx['crops'], 'is_array')) : [];
    $produceCats = is_array($ctx['produce_categories'] ?? null) ? $ctx['produce_categories'] : [];
    $today = (string)($ctx['today'] ?? date('Y-m-d'));
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $today) !== 1) $today = date('Y-m-d');
    $county = trim((string)($ctx['county'] ?? ''));
    $sw = !empty($ctx['sw']);
    $h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $csrf = function_exists('vayuma_csrf_field') ? vayuma_csrf_field() : '';
    $t = static fn(string $en, string $swText): string => $sw ? $swText : $en;

    /* Inline SVG fallbacks so badges never render empty when the lucide
       runtime is absent; the data-lucide attrs stay for lucide to take over. */
    $iconSvg = [
        'calendar-days' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3.5" y="5" width="17" height="16" rx="2"/><path d="M7.5 3v4M16.5 3v4M3.5 9.5h17"/><path d="M8 13h.01M12 13h.01M16 13h.01M8 17h.01M12 17h.01"/></svg>',
        'wallet' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2.5" y="6" width="19" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/><path d="M6 10v4m12-4v4"/></svg>',
        'package' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 8 12 3 3 8v8l9 5 9-5z"/><path d="M3 8l9 5 9-5"/><path d="M12 13v8"/></svg>',
        'search' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="10.5" cy="10.5" r="6.5"/><path d="m15.5 15.5 5 5"/></svg>',
        'egg' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3c3.5 0 6.5 5.4 6.5 9.5A6.5 6.5 0 0 1 5.5 12.5C5.5 8.4 8.5 3 12 3z"/></svg>',
        'target' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="4"/><path d="m14.8 9.2 5-5"/></svg>',
        'clipboard-list' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="5" y="4" width="14" height="17" rx="2"/><rect x="9" y="2" width="6" height="4" rx="1"/><path d="M9 11h6M9 15h6"/></svg>',
        'shield-check' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l7 3v5c0 4.7-3 8-7 10-4-2-7-5.3-7-10V6z"/><path d="m9 12 2 2 4-4"/></svg>',
    ];

    $shell = static function (string $id, string $title, string $body, string $closeLabel, string $icon = 'clipboard-list', string $accent = 'green') use ($h, $iconSvg): string {
        return '<div class="vy-drawer vy-drawer--' . $h($accent) . '" id="vy-drawer-' . $id . '" role="dialog" aria-modal="true" aria-labelledby="vy-drawer-' . $id . '-t" hidden>'
            . '<div class="vy-drawer__backdrop" data-drawer-close></div>'
            . '<div class="vy-drawer__panel"><div class="vy-drawer__head vy-drawer__head--' . $h($accent) . '">'
            . '<span class="vy-drawer__badge" aria-hidden="true"><i data-lucide="' . $h($icon) . '" width="18" height="18">' . ($iconSvg[$icon] ?? '') . '</i></span>'
            . '<h2 id="vy-drawer-' . $id . '-t">' . $h($title) . '</h2>'
            . '<button type="button" class="vy-drawer__close" data-drawer-close aria-label="' . $h($closeLabel) . '">×</button>'
            . '</div><div class="vy-drawer__body">' . $body . '</div></div></div>';
    };

    /* Tap-to-fill suggestion chips and native datalists: farmers log with one
       tap instead of typing. Values are what appears in the field. */
    $chips = static function (string $target, array $labels, string $label = '') use ($h): string {
        $out = ($label !== '' ? '<p class="vy-chips__label">' . $h($label) . '</p>' : '') . '<div class="vy-chips" role="group">';
        foreach ($labels as $lbl) {
            $out .= '<button type="button" class="vy-chip" aria-pressed="false" data-vy-fill="' . $h($target) . '" data-vy-value="' . $h($lbl) . '">' . $h($lbl) . '</button>';
        }
        return $out . '</div>';
    };
    $dl = static function (string $id, array $values) use ($h): string {
        $out = '<datalist id="' . $h($id) . '">';
        foreach ($values as $v) $out .= '<option value="' . $h($v) . '">';
        return $out . '</datalist>';
    };
    /* Accountability receipt: every entry is attributed and timestamped. */
    $receipt = static fn(string $extra = ''): string => '<p class="vy-receipt"><i data-lucide="shield-check" width="13" height="13" aria-hidden="true">' . ($iconSvg['shield-check'] ?? '') . '</i> '
        . 'Saved to your farm records with your name and the date you choose — auditable later in your ledgers.' . ($extra !== '' ? ' ' . $extra : '') . '</p>';
    $closeLabel = $t('Close', 'Funga');
    $fallback = static function (string $href, string $label) use ($h): string {
        return '<p class="vy-drawer__fallback"><a href="' . $h($href) . '">' . $h($label) . ' →</a></p>';
    };

    $cropOptions = '';
    $cropNames = [];
    $primaryName = '';
    foreach ($crops as $c) {
        $cid = (int)($c['id'] ?? 0);
        $cname = trim((string)($c['crop_name'] ?? ''));
        if ($cid < 1 || $cname === '') continue;
        $cropOptions .= '<option value="' . $cid . '">' . $h($cname) . '</option>';
        $cropNames[] = $cname;
        if ($primaryName === '' && !empty($c['is_primary'])) $primaryName = $cname;
    }
    if ($primaryName === '' && $cropNames) $primaryName = $cropNames[0];

    /* 1. Log activity -> calendar quick-add. */
    $actCats = [
        'planting' => $t('Planting', 'Kupanda'),
        'irrigation' => $t('Irrigation', 'Umwagiliaji'),
        'fertilizing' => $t('Fertilizing', 'Kuweka mbolea'),
        'spraying' => $t('Spraying', 'Kunyunyizia dawa'),
        'harvesting' => $t('Harvesting', 'Kuvuna'),
        'scouting' => $t('Scouting', 'Ukaguzi'),
        'personal_reminder' => $t('Reminder', 'Kikumbusho'),
    ];
    $actCatOpts = '';
    foreach ($actCats as $slug => $label) $actCatOpts .= '<option value="' . $slug . '">' . $h($label) . '</option>';
    $activity = '<form method="post" action="calendar.php" class="vy-drawer__form">' . $csrf
        . '<input type="hidden" name="action" value="activity_add">'
        . '<input type="hidden" name="farm_id" value="' . $farmId . '">'
        . '<input type="hidden" name="return_to" value="farmer_dashboard.php">'
        . $chips('#vyActTitle', [$t('Weeding', 'Kupalilia'), $t('Spraying', 'Kunyunyiza'), $t('Planting', 'Kupanda'), $t('Top-dressing', 'Kupalilia mbolea'), $t('Irrigation', 'Kumwagilia'), $t('Harvesting', 'Kuvuna')], $t('Activity type *', 'Aina ya shughuli *'))
        . '<div class="vy-drawer__field"><label for="vyActTitle">' . $h($t('Task', 'Kazi')) . ' *</label>'
        . '<input id="vyActTitle" name="title" type="text" maxlength="180" list="vySugAct" required placeholder="' . $h($t('e.g. Top-dress Maize Block A', 'mf. Kupalilia Mahindi B15')) . '"></div>'
        . '<div class="vy-drawer__row"><div class="vy-drawer__field"><label for="vyActCat">' . $h($t('Type', 'Aina')) . '</label>'
        . '<select id="vyActCat" name="category">' . $actCatOpts . '</select></div>'
        . '<div class="vy-drawer__field"><label for="vyActDate">' . $h($t('Date', 'Tarehe')) . ' *</label>'
        . '<input id="vyActDate" name="date" type="date" value="' . $h($today) . '" required></div></div>'
        . ($cropOptions !== '' ? '<div class="vy-drawer__field"><label for="vyActCrop">' . $h($t('Crop (optional)', 'Zao (hiari)')) . '</label>'
            . '<select id="vyActCrop" name="crop_id"><option value="">' . $h($t('Whole farm', 'Shamba zima')) . '</option>' . $cropOptions . '</select></div>' : '')
        . '<div class="vy-drawer__field"><label for="vyActNote">' . $h($t('Short note (optional)', 'Maelezo mafupi (hiari)')) . '</label>'
        . '<input id="vyActNote" name="description" type="text" maxlength="255" placeholder="' . $h($t('Plot, rate, helper…', 'Kitalu, kipimo, mfanyakazi…')) . '"></div>'
        . $dl('vySugAct', [$t('Planting', 'Kupanda'), $t('Weeding', 'Kupalilia'), $t('Spraying', 'Kunyunyiza'), $t('Top-dressing', 'Kupalilia mbolea'), $t('Irrigation', 'Kumwagilia'), $t('Harvesting', 'Kuvuna'), $t('Mulching', 'Kufukia'), $t('Ridging', 'Kufanyia mifereji')])
        . $receipt()
        . '<button type="submit" class="va-btn va-btn--primary vy-drawer__save">' . $h($t('Save task', 'Hifadhi kazi')) . '</button></form>'
        . $fallback('calendar.php', $t('Open full calendar', 'Fungua kalenda kamili'));

    /* 2. Record expense / sale -> ledger. Without JS this posts an expense;
       the type toggle needs JS (the full ledger is one tap away). */
    $expCats = [
        'seed' => $t('Seed', 'Mbegu'), 'fertilizer' => $t('Fertiliser', 'Mbolea'),
        'pesticide' => $t('Pesticide', 'Dawa'), 'labor' => $t('Labour', 'Kazi'),
        'fuel' => $t('Fuel', 'Mafuta'), 'equipment' => $t('Equipment', 'Vifaa'),
        'irrigation' => $t('Irrigation', 'Umwagiliaji'), 'other' => $t('Other', 'Nyingine'),
    ];
    $saleCats = [
        'produce' => $t('Produce', 'Mazao'), 'livestock' => $t('Livestock', 'Mifugo'), 'other' => $t('Other income', 'Mapato mengine'),
    ];
    $expOpts = '';
    foreach ($expCats as $slug => $label) $expOpts .= '<option value="' . $slug . '">' . $h($label) . '</option>';
    $saleOpts = '';
    foreach ($saleCats as $slug => $label) $saleOpts .= '<option value="' . $slug . '">' . $h($label) . '</option>';
    $money = '<form method="post" action="expenses.php" class="vy-drawer__form" id="vyMoneyForm">' . $csrf
        . '<input type="hidden" id="vyMoneyAction" name="expense_action" value="add">'
        . '<input type="hidden" name="farm_id" value="' . $farmId . '">'
        . '<input type="hidden" name="return_to" value="farmer_dashboard.php">'
        . '<div class="vy-drawer__field"><span class="vy-drawer__label" role="presentation">' . $h($t('Type', 'Aina')) . '</span>'
        . '<div class="vy-drawer__radios" role="radiogroup" aria-label="' . $h($t('Type', 'Aina')) . '">'
        . '<label><input type="radio" name="entry_type" value="expense" checked> ' . $h($t('Expense', 'Gharama')) . '</label>'
        . '<label><input type="radio" name="entry_type" value="sale"> ' . $h($t('Sale', 'Mauzo')) . '</label></div></div>'
        . ($cropOptions !== '' ? '<div class="vy-drawer__field"><label for="vyMoneyCrop">' . $h($t('Crop or enterprise (optional)', 'Zao au mradi (hiari)')) . '</label>'
            . '<select id="vyMoneyCrop" name="crop_id"><option value="">' . $h($t('Whole farm', 'Shamba zima')) . '</option>' . $cropOptions . '</select></div>' : '')
        . $chips('#vyMoneyName', ['DAP fertiliser', 'CAN fertiliser', $t('Seed maize', 'Mbego ya mahindi'), $t('Labour', 'Mishahara'), $t('Pesticide', 'Dawa za wadudu'), $t('Transport', 'Usafiri')], $t('Common items *', 'Vitu vya kawaida *'))
        . '<div class="vy-drawer__field"><label for="vyMoneyName">' . $h($t('Name', 'Jina')) . ' *</label>'
        . '<input id="vyMoneyName" name="expense_name" type="text" maxlength="120" list="vySugMoney" required placeholder="' . $h($t('e.g. DAP fertiliser', 'mf. Mbolea ya DAP')) . '"></div>'
        . '<div class="vy-drawer__row"><div class="vy-drawer__field"><label for="vyMoneyCat">' . $h($t('Category', 'Kundi')) . ' *</label>'
        . '<select id="vyMoneyCatExp" name="expense_category">' . $expOpts . '</select>'
        . '<select id="vyMoneyCatSale" name="sale_category" hidden disabled>' . $saleOpts . '</select></div>'
        . '<div class="vy-drawer__field"><label for="vyMoneyAmount">' . $h($t('Amount (KES)', 'Kiasi (KES)')) . ' *</label>'
        . '<input id="vyMoneyAmount" name="amount" type="number" step="0.01" min="0" required placeholder="0.00"></div></div>'
        . '<div class="vy-drawer__row" id="vyMoneyQty" hidden><div class="vy-drawer__field"><label for="vyMoneyQ">' . $h($t('Quantity (optional)', 'Kiasi (hiari)')) . '</label>'
        . '<input id="vyMoneyQ" name="quantity" type="number" step="0.01" min="0" placeholder="0.00"></div>'
        . '<div class="vy-drawer__field"><label for="vyMoneyU">' . $h($t('Unit', 'Kipimo')) . '</label>'
        . '<select id="vyMoneyU" name="quantity_unit"><option value="">' . $h($t('None', 'Hakuna')) . '</option>'
        . '<option value="kg">kg</option><option value="bags">' . $h($t('bags', 'magunia')) . '</option><option value="crates">' . $h($t('crates', 'kreti')) . '</option>'
        . '<option value="litres">' . $h($t('litres', 'lita')) . '</option><option value="units">' . $h($t('units', 'vimoja')) . '</option></select></div></div>'
        . '<div class="vy-drawer__field"><label for="vyMoneyDate">' . $h($t('Date', 'Tarehe')) . ' *</label>'
        . '<input id="vyMoneyDate" name="expense_date" type="date" value="' . $h($today) . '" required></div>'
        . '<div class="vy-drawer__field"><label for="vyMoneyNotes">' . $h($t('Notes (optional)', 'Maelezo (hiari)')) . '</label>'
        . '<input id="vyMoneyNotes" name="notes" type="text" maxlength="500"></div>'
        . $dl('vySugMoney', ['DAP fertiliser', 'CAN fertiliser', $t('Seed maize', 'Mbego ya mahindi'), $t('Seed beans', 'Mbego ya maharagwe'), $t('Pesticide', 'Dawa za wadudu'), $t('Herbicide', 'Dawa za magugu'), $t('Labour', 'Mishahara'), $t('Transport', 'Usafiri'), $t('Fuel', 'Mafuta'), $t('Animal feed', 'Malisho ya mifugo'), $t('Farm tools', 'Vifaa vya shamba')])
        . $receipt($t('Mark it as a Sale when you earn from produce.', 'Weka kama Mauzo unapopata fedha kutoka kwenye mazao.'))
        . '<button type="submit" class="va-btn va-btn--primary vy-drawer__save">' . $h($t('Save', 'Hifadhi')) . '</button></form>'
        . $fallback('expenses.php', $t('Open full ledger', 'Fungua leja kamili'));

    /* 3. List produce -> marketplace listing. */
    $datalist = '';
    foreach (array_unique($cropNames) as $cn) $datalist .= '<option value="' . $h($cn) . '">';
    $unitOpts = '';
    foreach (['kg' => 'Kilograms (kg)', 'bags' => $t('Bags', 'Magunia'), 'crates' => $t('Crates', 'Kreti'),
        'pieces' => $t('Pieces', 'Vipande'), 'litres' => $t('Litres', 'Lita'), 'animals' => $t('Animals', 'Wanyama')] as $uv => $ul) {
        $unitOpts .= '<option value="' . $uv . '">' . $h($ul) . '</option>';
    }
    $produce = '<form method="post" action="auth/save_produce_listing.php" class="vy-drawer__form">' . $csrf
        . '<input type="hidden" name="return_to" value="farmer_dashboard.php">'
        . '<div class="vy-drawer__field"><label for="vyListName">' . $h($t('Produce', 'Zao')) . ' *</label>'
        . '<input id="vyListName" name="produce_name" type="text" maxlength="100" required list="vyCropNames" value="' . $h($primaryName) . '" placeholder="' . $h($t('e.g. Maize', 'mf. Mahindi')) . '">'
        . ($datalist !== '' ? '<datalist id="vyCropNames">' . $datalist . '</datalist>' : '') . '</div>'
        . '<div class="vy-drawer__field"><label for="vyListCat">' . $h($t('Category', 'Kundi')) . ' *</label><select id="vyListCat" name="category_id" required>'
        . '<option value="">' . $h($t('Select…', 'Chagua…')) . '</option>';
    foreach ($produceCats as $pc) {
        if (!is_array($pc) || (int)($pc['id'] ?? 0) < 1) continue;
        $produce .= '<option value="' . (int)$pc['id'] . '">' . $h((string)($pc['name'] ?? '')) . '</option>';
    }
    $produce .= '</select></div>'
        . '<div class="vy-drawer__row"><div class="vy-drawer__field"><label for="vyListQty">' . $h($t('Quantity', 'Kiasi')) . ' *</label>'
        . '<input id="vyListQty" name="quantity" type="number" step="0.01" min="0" required placeholder="0.00"></div>'
        . '<div class="vy-drawer__field"><label for="vyListUnit">' . $h($t('Unit', 'Kipimo')) . ' *</label>'
        . '<select id="vyListUnit" name="unit" required>' . $unitOpts . '</select></div></div>'
        . '<div class="vy-drawer__row"><div class="vy-drawer__field"><label for="vyListPrice">' . $h($t('Price (KES)', 'Bei (KES)')) . ' *</label>'
        . '<input id="vyListPrice" name="price_per_unit" type="number" step="0.01" min="0" required placeholder="0.00"></div>'
        . '<div class="vy-drawer__field"><label for="vyListLoc">' . $h($t('Location', 'Mahali')) . ' *</label>'
        . '<input id="vyListLoc" name="location" type="text" maxlength="120" required value="' . $h($county) . '"></div></div>'
        . $receipt($t('Buyers see this listing with the date it was published.', 'Wanunuzi wanaona tangazo hili pamoja na tarehe iliyochapishwa.'))
        . '<button type="submit" class="va-btn va-btn--primary vy-drawer__save">' . $h($t('Publish listing', 'Chapisha tangazo')) . '</button></form>'
        . $fallback('add_produce.php', $t('Full listing form (photo, dates)', 'Fomu kamili (picha, tarehe)'));

    /* 4. Log scouting -> crop health log. */
    $stages = [
        'emergence' => $t('Emergence', 'Kuchipua'), 'vegetative' => $t('Vegetative', 'Ukuaji wa majani'),
        'flowering' => $t('Flowering', 'Maua'), 'fruiting' => $t('Fruiting', 'Matunda'),
        'maturity' => $t('Maturity', 'Kukomaa'), 'harvest' => $t('Harvest', 'Mavuno'), 'na' => $t('Not applicable', 'Haitumiki'),
    ];
    $pressures = [
        'none' => $t('None seen', 'Hakuna'), 'low' => $t('Low', 'Chini'),
        'moderate' => $t('Moderate', 'Wastani'), 'severe' => $t('Severe', 'Kali'),
    ];
    $stageOpts = '';
    foreach ($stages as $slug => $label) $stageOpts .= '<option value="' . $slug . '">' . $h($label) . '</option>';
    $pressOpts = '';
    foreach ($pressures as $slug => $label) $pressOpts .= '<option value="' . $slug . '">' . $h($label) . '</option>';
    $scout = '<form method="post" action="crop_health.php" class="vy-drawer__form">' . $csrf
        . '<input type="hidden" name="ch_action" value="scout">'
        . '<input type="hidden" name="farm_id" value="' . $farmId . '">'
        . '<input type="hidden" name="return_to" value="farmer_dashboard.php">'
        . '<div class="vy-drawer__field"><label for="vyScoutDate">' . $h($t('Scouting date', 'Tarehe ya ukaguzi')) . ' *</label>'
        . '<input id="vyScoutDate" name="scout_date" type="date" value="' . $h($today) . '" max="' . $h($today) . '" required></div>'
        . '<div class="vy-drawer__row"><div class="vy-drawer__field"><label for="vyScoutStage">' . $h($t('Crop stage', 'Hatua ya zao')) . ' *</label>'
        . '<select id="vyScoutStage" name="crop_stage" required>' . $stageOpts . '</select></div>'
        . '<div class="vy-drawer__field"><label for="vyScoutPress">' . $h($t('Pest pressure', 'Wadudu')) . ' *</label>'
        . '<select id="vyScoutPress" name="pressure" required>' . $pressOpts . '</select></div></div>'
        . $chips('#vyScoutAct', [$t('Sprayed', 'Nimenyunyiza'), $t('Hand-picked pests', 'Nimekusanya wadudu kwa mkono'), $t('Weeded', 'Nimepalilia'), $t('Nothing yet', 'Bado sijafanya lolote')], $t('Quick actions *', 'Harakati za haraka *'))
        . '<div class="vy-drawer__field"><label for="vyScoutAct">' . $h($t('Action taken (optional)', 'Hatua (hiari)')) . '</label>'
        . '<input id="vyScoutAct" name="action_taken" type="text" maxlength="200" list="vySugScout"></div>'
        . '<div class="vy-drawer__field"><label for="vyScoutNotes">' . $h($t('Notes (optional)', 'Maelezo (hiari)')) . '</label>'
        . '<input id="vyScoutNotes" name="notes" type="text" maxlength="200"></div>'
        . $dl('vySugScout', [$t('Sprayed', 'Nimenyunyiza'), $t('Hand-picked pests', 'Nimekusanya wadudu kwa mkono'), $t('Weeded', 'Nimepalilia'), $t('Removed diseased plants', 'Nimeondoa mimea iliyoathirika'), $t('Applied mulch', 'Nimefukia'), $t('Nothing yet', 'Bado sijafanya lolote')])
        . $receipt()
        . '<button type="submit" class="va-btn va-btn--primary vy-drawer__save">' . $h($t('Save scouting log', 'Hifadhi ukaguzi')) . '</button></form>'
        . $fallback('crop_health.php#ch-scout', $t('Full scouting form (plots, photos)', 'Fomu kamili (vitalu, picha)'));

    /* 6. Log livestock output -> livestock_daily_logs (dashboard handler). */
    $livestockOptions = '';
    foreach ($crops as $c) {
        $cid = (int)($c['id'] ?? 0);
        $cname = trim((string)($c['crop_name'] ?? ''));
        $ccat = strtolower(trim((string)($c['crop_category'] ?? '')));
        if ($cid < 1 || $cname === '') continue;
        if (!preg_match('/livestock|poultry|dairy|cattle|goat|sheep|pig|rabbit/', $ccat)) continue;
        $livestockOptions .= '<option value="' . $cid . '">' . $h($cname) . '</option>';
    }
    $livestock = '<form data-field-action="log_livestock" method="post" action="farmer_dashboard.php" class="vy-drawer__form">'
        . $csrf
        . '<input type="hidden" name="fd_action" value="log_livestock">'
        . '<input type="hidden" name="farm_id" value="' . $farmId . '">'
        . '<div class="vy-drawer__field"><label for="vyLivestockDate">' . $h($t('Date', 'Tarehe')) . ' *</label>'
        . '<input id="vyLivestockDate" name="log_date" type="date" value="' . $h($today) . '" max="' . $h($today) . '" required></div>'
        . ($livestockOptions !== ''
            ? '<div class="vy-drawer__field"><label for="vyLivestockEnt">' . $h($t('Livestock enterprise (optional)', 'Kundi la mifugo (hiari)')) . '</label>'
              . '<select id="vyLivestockEnt" name="crop_id"><option value="">' . $h($t('Whole farm', 'Shamba zima')) . '</option>' . $livestockOptions . '</select></div>'
            : '')
        . '<div class="vy-drawer__row"><div class="vy-drawer__field"><label for="vyLivestockMilk">' . $h($t('Milk (litres)', 'Maziwa (lita)')) . '</label>'
        . '<input id="vyLivestockMilk" name="milk_litres" type="number" step="0.1" min="0" max="9999" placeholder="0.0"></div>'
        . '<div class="vy-drawer__field"><label for="vyLivestockEggs">' . $h($t('Eggs collected', 'Mayai yaliyokusanywa')) . '</label>'
        . '<input id="vyLivestockEggs" name="eggs_count" type="number" step="1" min="0" max="100000" placeholder="0"></div></div>'
        . '<div class="vy-drawer__field"><label for="vyLivestockFeed">' . $h($t('Feed stock remaining (days)', 'Malisho yaliyobaki (siku)')) . '</label>'
        . '<input id="vyLivestockFeed" name="feed_stock_days" type="number" step="1" min="0" max="365" placeholder="0"></div>'
        . $chips('#vyLivestockMilk', ['5', '10', '15', '20'])
        . $chips('#vyLivestockEggs', ['6', '12', '30', '60'])
        . $receipt($t('Daily output records build your production history.', 'Rekodi za kila siku zinajenga historia ya uzalishaji wako.'))
        . '<button type="submit" class="va-btn va-btn--primary vy-drawer__save">' . $h($t('Save output', 'Hifadhi rekodi')) . '</button></form>';

    /* 5. Set objective -> season objectives. */
    $objective = '<form method="post" action="auth/save_objective.php" class="vy-drawer__form">' . $csrf
        . '<input type="hidden" name="action" value="create">'
        . '<input type="hidden" name="return_to" value="farmer_dashboard.php">'
        . '<input type="hidden" name="farm_id" value="' . $farmId . '">'
        . '<div class="vy-drawer__field"><label for="vyObjTitle">' . $h($t('Objective', 'Lengo')) . ' *</label>'
        . '<input id="vyObjTitle" name="title" type="text" maxlength="160" required placeholder="' . $h($t('e.g. Harvest 25 bags of maize before February', 'mf. Vuna magunia 25 ya mahindi kabla ya Februari')) . '"></div>'
        . '<div class="vy-drawer__field"><label for="vyObjTarget">' . $h($t('Target / metric (optional)', 'Lengo / kipimo (hiari)')) . '</label>'
        . '<input id="vyObjTarget" name="target_note" type="text" maxlength="300"></div>'
        . '<div class="vy-drawer__field"><label for="vyObjDue">' . $h($t('Target date (optional)', 'Tarehe (hiari)')) . '</label>'
        . '<input id="vyObjDue" name="due_date" type="date"></div>'
        . $chips('#vyObjTitle', [$t('Harvest 25 bags of maize', 'Vuna magunia 25 ya mahindi'), $t('Increase milk to 20 litres a day', 'Ongeza maziwa lita 20 kwa siku'), $t('Plant 2 acres of beans', 'Panda ekari 2 za maharagwe')])
        . $receipt()
        . '<button type="submit" class="va-btn va-btn--primary vy-drawer__save">' . $h($t('Set objective', 'Weka lengo')) . '</button></form>';

    return '<link rel="stylesheet" href="assets/css/log-sheets.css?v=1">'
        . $shell('livestock', $t('Log milk / eggs / feed', 'Rekodi maziwa / mayai / malisho'), $livestock, $closeLabel, 'egg', 'purple')
        . $shell('activity', $t('Log activity', 'Rekodi shughuli'), $activity, $closeLabel, 'calendar-days', 'green')
        . $shell('money', $t('Record expense / sale', 'Rekodi gharama / mauzo'), $money, $closeLabel, 'wallet', 'amber')
        . $shell('produce', $t('List produce', 'Tangaza mazao'), $produce, $closeLabel, 'package', 'orange')
        . $shell('scout', $t('Log scouting', 'Rekodi ukaguzi'), $scout, $closeLabel, 'search', 'blue')
        . $shell('objective', $t('Set objective', 'Weka lengo'), $objective, $closeLabel, 'target', 'teal');
}
