<?php
require_once __DIR__ . '/svg_glyphs.php';
/**
 * VAYUMA — Top Ledger Summary Strip.
 * Three clickable tiles near the top of the dashboard: Expenses (outflow),
 * Sales (inflow) and Net Profit/Loss (live = sales − expenses, with clear
 * signifiers and tabular numerals). Each tile drills into its ledger page.
 * Layout anatomy borrowed from finance-dashboard references; every surface
 * uses VAYUMA tokens and card classes.
 */
if (!isset($conn, $userId)) { return; }
$ldFarmId = (int)($farmId ?? 0);
$ldH = static function ($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
$ld = ['total_expenses' => 0.0, 'expense_count' => 0, 'total_revenue' => 0.0, 'sale_count' => 0, 'profit' => 0.0, 'available' => false];
try {
    require_once __DIR__ . '/../lib/farm_expenses.php';
    $ld = vayuma_expense_season_summary($conn, (int)$userId, $ldFarmId > 0 ? $ldFarmId : null) + $ld;
} catch (Throwable $e) {
    error_log('VAYUMA ledger strip skipped: ' . get_class($e));
}
$ldExp = (float)($ld['total_expenses'] ?? 0);
$ldSales = (float)($ld['total_revenue'] ?? 0);
$ldNet = (float)($ld['profit'] ?? ($ldSales - $ldExp));
$ldFarmQ = $ldFarmId > 0 ? ('?farm=' . $ldFarmId) : '';
?>
<section class="vy-bento-card fd-ledger" aria-label="Ledger summary">
  <a class="fd-ledger__tile fd-ledger__tile--out" href="farm_expenses.php<?= $ldH($ldFarmQ) ?>">
    <span class="fd-ledger__label">Expenses · KES</span>
    <span class="fd-ledger__value tnum"><?= $ldH(number_format($ldExp, 0)) ?></span>
    <span class="fd-ledger__sub tnum"><?= (int)($ld['expense_count'] ?? 0) ?> entries · outflow</span>
    <span class="fd-ledger__go" aria-hidden="true"><?= vayuma_svg_glyph('arrow-right', '14px') ?></span>
  </a>
  <a class="fd-ledger__tile fd-ledger__tile--in" href="farm_sales.php<?= $ldH($ldFarmQ) ?>">
    <span class="fd-ledger__label">Sales · KES</span>
    <span class="fd-ledger__value tnum"><?= $ldH(number_format($ldSales, 0)) ?></span>
    <span class="fd-ledger__sub tnum"><?= (int)($ld['sale_count'] ?? 0) ?> entries · inflow</span>
    <span class="fd-ledger__go" aria-hidden="true"><?= vayuma_svg_glyph('arrow-right', '14px') ?></span>
  </a>
  <a class="fd-ledger__tile fd-ledger__tile--net<?= $ldNet >= 0 ? ' is-positive' : ' is-negative' ?>" href="expenses.php<?= $ldH($ldFarmQ) ?>">
    <span class="fd-ledger__label">Net Profit / Loss · KES</span>
    <span class="fd-ledger__value tnum"><?= $ldNet >= 0 ? '+' : '−' ?><?= $ldH(number_format(abs($ldNet), 0)) ?></span>
    <span class="fd-ledger__sub"><?= $ldNet >= 0 ? 'Profit so far' : 'Loss so far' ?> · view full cashbook</span>
    <span class="fd-ledger__go" aria-hidden="true"><?= vayuma_svg_glyph('arrow-right', '14px') ?></span>
  </a>
</section>
