<?php
/**
 * VAYUMA — Ledger dialogs (money UI spec §5 breakdown + §7 entry sheet).
 * Rendered once per page (dashboard, ledger page). Pure template: pass
 * prepared values; no DB access here.
 */
if (!function_exists('vayuma_ledger_sheets_html')) {
    function vayuma_ledger_sheets_html(array $sum, array $opts = []): string
    {
        $h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $lang = (string)($opts['lang'] ?? 'en');
        $tr = static fn(string $key, string $fallback): string => (string)($opts['strings'][$key] ?? $fallback);
        $ledgerHref = (string)($opts['ledger_href'] ?? 'expenses.php');
        $analysisHref = (string)($opts['analysis_href'] ?? 'farm_analysis.php');
        $csrf = (string)($opts['csrf'] ?? '');
        $farms = (array)($opts['farms'] ?? []);
        $crops = (array)($opts['crops'] ?? []);
        $gauge = vayuma_ledger_gauge_markup($sum, 160, false, $lang);

        // ---- §5 breakdown rows + where-expenses-went ----
        $rows = '';
        $rows .= '<a class="ledger-row" href="' . $h($ledgerHref . (strpos($ledgerHref, '?') === false ? '?' : '&') . 'type=sale') . '" data-ledger-filter="sale">'
            . '<span class="ledger-row__label">' . $h($tr('fd_zone_sales', 'Sales')) . '</span>'
            . '<span class="tnum ledger-row__val">' . $h(vayuma_ledger_kes((int)$sum['sales']['cents'])) . '</span>'
            . '<span class="ledger-row__meta tnum">' . $h(sprintf($tr('fd_zone_sale_records', '%d records'), (int)$sum['sales']['count'])) . '</span></a>';
        $rows .= '<a class="ledger-row" href="' . $h($ledgerHref . (strpos($ledgerHref, '?') === false ? '?' : '&') . 'type=expense') . '" data-ledger-filter="expense">'
            . '<span class="ledger-row__label">' . $h($tr('fd_zone_expenses', 'Expenses')) . '</span>'
            . '<span class="tnum ledger-row__val">' . $h(vayuma_ledger_kes((int)$sum['expenses']['cents'])) . '</span>'
            . '<span class="ledger-row__meta tnum">' . $h(sprintf($tr('fd_zone_expense_records', '%d records'), (int)$sum['expenses']['count'])) . '</span></a>';
        $rows .= '<div class="ledger-row is-static">'
            . '<span class="ledger-row__label">' . $h($tr('fd_zone_net', 'Net')) . '</span>'
            . '<span class="tnum ledger-row__val">' . $h(vayuma_ledger_kes((int)$sum['net_cents'], true)) . '</span></div>';

        $bar = '';
        $list = '';
        $cats = (array)($sum['by_category'] ?? []);
        if (!$cats) {
            $list = '<p class="ledger-empty">' . $h($tr('fd_money_no_expenses', 'No expenses yet')) . '</p>';
        } else {
            $palette = ['#F59E0B', '#FBBF24', '#D97706', '#92400E'];
            $top = array_slice($cats, 0, 4);
            $otherPct = 100;
            foreach ($top as $c) $otherPct -= (int)$c['pct'];
            $otherPct = max(0, $otherPct);
            $i = 0;
            foreach ($top as $c) {
                $bar .= '<i style="width:' . (int)$c['pct'] . '%;background:' . $palette[$i % 4] . '"></i>';
                $list .= '<a class="ledger-cat" href="' . $h($ledgerHref . (strpos($ledgerHref, '?') === false ? '?' : '&') . 'type=expense&category=' . rawurlencode((string)$c['category'])) . '">'
                    . '<span class="ledger-cat__dot" style="background:' . $palette[$i % 4] . '"></span>'
                    . '<span class="ledger-cat__name">' . $h((string)$c['category']) . '</span>'
                    . '<span class="tnum">' . $h(vayuma_ledger_kes((int)$c['cents'])) . '</span>'
                    . '<span class="tnum ledger-cat__pct">' . (int)$c['pct'] . '%</span></a>';
                $i++;
            }
            if ($otherPct > 0 && count($cats) > 4) {
                $bar .= '<i style="width:' . (int)$otherPct . '%;background:#78350F"></i>';
                $list .= '<div class="ledger-cat is-static"><span class="ledger-cat__dot" style="background:#78350F"></span>'
                    . '<span class="ledger-cat__name">' . $h($tr('fd_money_other', 'Other')) . '</span><span class="tnum ledger-cat__pct">' . (int)$otherPct . '%</span></div>';
            }
            $bar = '<div class="ledger-bar" aria-hidden="true">' . $bar . '</div>';
        }

        $farmOpts = '';
        foreach ($farms as $f) {
            $farmOpts .= '<option value="' . (int)($f['id'] ?? 0) . '">' . $h((string)($f['farm_name'] ?? '')) . '</option>';
        }
        $cropOpts = '<option value="">' . $h($tr('fd_money_crop_none', 'No crop')) . '</option>';
        foreach ($crops as $c) {
            $cropOpts .= '<option value="' . (int)($c['id'] ?? 0) . '">' . $h((string)($c['crop_name'] ?? '')) . '</option>';
        }
        $today = (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('Y-m-d');

        $html = '<dialog class="sheet" id="money-breakdown" aria-labelledby="money-breakdown-title">'
            . '<div class="sheet__handle" aria-hidden="true"></div>'
            . '<div class="sheet__head"><h2 id="money-breakdown-title" class="card__title">' . $h($tr('fd_money_breakdown', 'Money breakdown')) . '</h2>'
            . '<button type="button" class="btn btn--icon btn--tonal" data-sheet-close aria-label="' . $h($tr('fd_money_close', 'Close')) . '">'
            . '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg></button></div>'
            . '<div class="ledger-gauge-wrap">' . $gauge . '</div>'
            . $rows
            . '<h3 class="ledger-subtitle">' . $h($tr('fd_money_where', 'Where expenses went')) . '</h3>'
            . $bar . $list
            . '<div class="ledger-sheet-actions">'
            . '<a class="btn btn--primary btn--block" href="' . $h($ledgerHref) . '">' . $h($tr('fd_zone_cashflow_view', 'Open full ledger')) . '</a>'
            . '<a class="btn btn--tonal btn--block" href="' . $h($analysisHref) . '">' . $h($tr('fd_money_open_analysis', 'Financial analysis')) . '</a>'
            . '</div></dialog>';

        // ---- §7 entry sheet ----
        $html .= '<dialog class="sheet" id="ledger-entry" aria-labelledby="ledger-entry-title">'
            . '<div class="sheet__handle" aria-hidden="true"></div>'
            . '<div class="sheet__head"><h2 id="ledger-entry-title" class="card__title">' . $h($tr('fd_money_new_entry', 'New entry')) . '</h2>'
            . '<button type="button" class="btn btn--icon btn--tonal" data-sheet-close aria-label="' . $h($tr('fd_money_close', 'Close')) . '">'
            . '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg></button></div>'
            . '<form class="ledger-entry-form" data-ledger-entry-form data-csrf="' . $h($csrf) . '">'
            . '<div class="seg-control" role="group" aria-label="' . $h($tr('fd_money_type', 'Type')) . '">'
            . '<button type="button" class="seg-control__btn is-on" data-entry-type="expense" aria-pressed="true">' . $h($tr('fd_money_expense', 'Expense')) . '</button>'
            . '<button type="button" class="seg-control__btn" data-entry-type="sale" aria-pressed="false">' . $h($tr('fd_money_sale', 'Sale')) . '</button></div>'
            . '<input type="hidden" name="type" value="expense" data-entry-type-input>'
            . '<input type="hidden" name="entry_id" data-entry-id value="">'
            . '<label class="field"><span class="field__label">' . $h($tr('fd_money_farm', 'Farm')) . '</span>'
            . '<select name="farm_id" data-entry-farm>' . $farmOpts . '</select></label>'
            . '<input type="hidden" name="client_uuid" value="" data-entry-uuid>'
            . '<label class="field"><span class="field__label">' . $h($tr('fd_money_amount', 'Amount')) . ' (KES)</span>'
            . '<input name="amount" inputmode="decimal" enterkeyhint="next" autocomplete="off" data-entry-amount aria-describedby="ledger-amount-err">'
            . '<span class="field__err" id="ledger-amount-err" data-entry-amount-err></span></label>'
            . '<fieldset class="field"><legend class="field__label">' . $h($tr('fd_money_category', 'Category')) . '</legend>'
            . '<div class="chip-row" data-entry-cats-expense>'
            . '<button type="button" class="chip is-on" data-cat="seed">' . $h($tr('fd_money_cat_seed', 'Seeds')) . '</button>'
            . '<button type="button" class="chip" data-cat="fertilizer">' . $h($tr('fd_money_cat_fertilizer', 'Fertiliser')) . '</button>'
            . '<button type="button" class="chip" data-cat="labor">' . $h($tr('fd_money_cat_labor', 'Labour')) . '</button>'
            . '<button type="button" class="chip" data-cat="pesticide">' . $h($tr('fd_money_cat_chemicals', 'Chemicals')) . '</button>'
            . '<button type="button" class="chip" data-cat="transport">' . $h($tr('fd_money_cat_transport', 'Transport')) . '</button>'
            . '<button type="button" class="chip" data-cat="other">' . $h($tr('fd_money_other', 'Other')) . '</button></div>'
            . '<input type="hidden" name="category" value="seed" data-entry-cat-input></fieldset>'
            . '<label class="field"><span class="field__label">' . $h($tr('fd_money_crop', 'Crop')) . ' (' . $h($tr('fd_money_optional', 'optional')) . ')</span>'
            . '<select name="crop_id" data-entry-crop>' . $cropOpts . '</select></label>'
            . '<div class="field field--row" data-entry-sale-only hidden>'
            . '<label class="field field--half"><span class="field__label">' . $h($tr('fd_money_quantity', 'Quantity')) . '</span><input name="quantity" inputmode="decimal"></label>'
            . '<label class="field field--half"><span class="field__label">' . $h($tr('fd_money_unit', 'Unit')) . '</span><input name="unit" maxlength="12" placeholder="kg"></label></div>'
            . '<label class="field"><span class="field__label">' . $h($tr('fd_money_date', 'Date')) . '</span>'
            . '<input type="date" name="occurred_on" value="' . $h($today) . '" max="' . $h($today) . '"></label>'
            . '<fieldset class="field"><legend class="field__label">' . $h($tr('fd_money_payment', 'Payment')) . ' (' . $h($tr('fd_money_optional', 'optional')) . ')</legend>'
            . '<div class="chip-row" data-entry-pay>'
            . '<button type="button" class="chip is-on" data-pay="">' . $h($tr('fd_money_none', 'None')) . '</button>'
            . '<button type="button" class="chip" data-pay="cash">' . $h($tr('fd_money_pay_cash', 'Cash')) . '</button>'
            . '<button type="button" class="chip" data-pay="mpesa">' . $h($tr('fd_money_pay_mpesa', 'M-Pesa')) . '</button>'
            . '<button type="button" class="chip" data-pay="bank">' . $h($tr('fd_money_pay_bank', 'Bank')) . '</button></div>'
            . '<input type="hidden" name="payment_method" value="" data-entry-pay-input></fieldset>'
            . '<label class="field"><span class="field__label">' . $h($tr('fd_money_note', 'Note')) . ' (' . $h($tr('fd_money_optional', 'optional')) . ')</span>'
            . '<textarea name="note" maxlength="200" rows="2" data-entry-note></textarea></label>'
            . '<button type="submit" class="btn btn--primary btn--block" data-entry-save>' . $h($tr('fd_money_save_expense', 'Save expense')) . '</button>'
            . '</form></dialog>';

        return $html;
    }
}
