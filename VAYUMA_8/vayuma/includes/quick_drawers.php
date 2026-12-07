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

    $shell = static function (string $id, string $title, string $body, string $closeLabel) use ($h): string {
        return '<div class="vy-drawer" id="vy-drawer-' . $id . '" role="dialog" aria-modal="true" aria-labelledby="vy-drawer-' . $id . '-t" hidden>'
            . '<div class="vy-drawer__backdrop" data-drawer-close></div>'
            . '<div class="vy-drawer__panel"><div class="vy-drawer__head">'
            . '<h2 id="vy-drawer-' . $id . '-t">' . $h($title) . '</h2>'
            . '<button type="button" class="vy-drawer__close" data-drawer-close aria-label="' . $h($closeLabel) . '">×</button>'
            . '</div><div class="vy-drawer__body">' . $body . '</div></div></div>';
    };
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
        . '<div class="vy-drawer__field"><label for="vyActTitle">' . $h($t('Task', 'Kazi')) . ' *</label>'
        . '<input id="vyActTitle" name="title" type="text" maxlength="180" required placeholder="' . $h($t('e.g. Top-dress Maize Block A', 'mf. Kupalilia Mahindi B15')) . '"></div>'
        . '<div class="vy-drawer__row"><div class="vy-drawer__field"><label for="vyActCat">' . $h($t('Type', 'Aina')) . '</label>'
        . '<select id="vyActCat" name="category">' . $actCatOpts . '</select></div>'
        . '<div class="vy-drawer__field"><label for="vyActDate">' . $h($t('Date', 'Tarehe')) . ' *</label>'
        . '<input id="vyActDate" name="date" type="date" value="' . $h($today) . '" required></div></div>'
        . ($cropOptions !== '' ? '<div class="vy-drawer__field"><label for="vyActCrop">' . $h($t('Crop (optional)', 'Zao (hiari)')) . '</label>'
            . '<select id="vyActCrop" name="crop_id"><option value="">' . $h($t('Whole farm', 'Shamba zima')) . '</option>' . $cropOptions . '</select></div>' : '')
        . '<div class="vy-drawer__field"><label for="vyActNote">' . $h($t('Short note (optional)', 'Maelezo mafupi (hiari)')) . '</label>'
        . '<input id="vyActNote" name="description" type="text" maxlength="255" placeholder="' . $h($t('Plot, rate, helper…', 'Kitalu, kipimo, mfanyakazi…')) . '"></div>'
        . '<button type="submit" class="va-btn va-btn--primary">' . $h($t('Save task', 'Hifadhi kazi')) . '</button></form>'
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
        . '<div class="vy-drawer__field"><label for="vyMoneyName">' . $h($t('Name', 'Jina')) . ' *</label>'
        . '<input id="vyMoneyName" name="expense_name" type="text" maxlength="120" required placeholder="' . $h($t('e.g. DAP fertiliser', 'mf. Mbolea ya DAP')) . '"></div>'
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
        . '<button type="submit" class="va-btn va-btn--primary">' . $h($t('Save', 'Hifadhi')) . '</button></form>'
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
        . '<button type="submit" class="va-btn va-btn--primary">' . $h($t('Publish listing', 'Chapisha tangazo')) . '</button></form>'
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
        . '<div class="vy-drawer__field"><label for="vyScoutAct">' . $h($t('Action taken (optional)', 'Hatua (hiari)')) . '</label>'
        . '<input id="vyScoutAct" name="action_taken" type="text" maxlength="200"></div>'
        . '<div class="vy-drawer__field"><label for="vyScoutNotes">' . $h($t('Notes (optional)', 'Maelezo (hiari)')) . '</label>'
        . '<input id="vyScoutNotes" name="notes" type="text" maxlength="200"></div>'
        . '<button type="submit" class="va-btn va-btn--primary">' . $h($t('Save scouting log', 'Hifadhi ukaguzi')) . '</button></form>'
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
        . '<button type="submit" class="va-btn va-btn--primary">' . $h($t('Save output', 'Hifadhi rekodi')) . '</button></form>';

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
        . '<button type="submit" class="va-btn va-btn--primary">' . $h($t('Set objective', 'Weka lengo')) . '</button></form>';

    return $shell('livestock', $t('Log milk / eggs / feed', 'Rekodi maziwa / mayai / malisho'), $livestock, $closeLabel)
        . $shell('activity', $t('Log activity', 'Rekodi shughuli'), $activity, $closeLabel)
        . $shell('money', $t('Record expense / sale', 'Rekodi gharama / mauzo'), $money, $closeLabel)
        . $shell('produce', $t('List produce', 'Tangaza mazao'), $produce, $closeLabel)
        . $shell('scout', $t('Log scouting', 'Rekodi ukaguzi'), $scout, $closeLabel)
        . $shell('objective', $t('Set objective', 'Weka lengo'), $objective, $closeLabel);
}
