# Ledger + money gauge — Phase 0 recon (2026-12-12)

| Thing | File/line | What it does |
|---|---|---|
| "Open full ledger" link | `vayuma/farmer_dashboard.php:1107` + `includes/lang_dashboard.php:205/758` | Money-card header link → `farm_analysis.php?farm_id=` (Task-11 analysis page) |
| **Ledger route (reused)** | `vayuma/expenses.php` | "Farm Expenses" page = the money ledger: add/delete handlers for BOTH expenses (`expense_action` :38/:72) and sales (`sale_action` :96/:132), list + totals UI ("Farm ledger totals" :271). Nav "Cashbook" → `expenses.php`. **§6 rebuild goes here** (spec says reuse the existing ledger route; `farm_analysis.php` stays the analysis/exports page) |
| Expense table | `lib/farm_expenses.php` `vayuma_expense_ensure_tables` (runtime CREATE) | `farm_expenses(id, farm_id, user_id, crop_id, plot_id, expense_category ENUM(10), expense_name, amount DECIMAL(12,2), currency, expense_date DATE, notes TEXT, created_at, updated_at)` |
| Sale table | `lib/farm_sales.php:25` (runtime CREATE) | `farm_sales(id, farm_id, user_id, crop_id, plot_id, sale_category ENUM(produce,livestock,other), sale_name, amount DECIMAL(12,2), currency, quantity DECIMAL(12,2), quantity_unit, sale_date DATE, notes TEXT, …)` |
| Money summary source | `lib/farm_expenses.php:160` `vayuma_expense_season_summary` | SUM/COUNT over `farm_expenses` + `farm_sales` → `{total_expenses, total_revenue, profit, expense_count, sale_count, by_category, available}` (all-time; floats) |
| Dashboard money card | `farmer_dashboard.php:355-374, :732+` (fd-zone-cash card :1095+) | Renders rows card from `$cashSummary`; header link `fd_zone_cashflow_view` |
| Analysis page | `farm_analysis.php` | Task-11 report (money report + PDF/CSV exports) — unchanged by this task |
| Save libs | `lib/farm_expenses.php:79` `vayuma_expense_save` (supports update via `expense_id`), `lib/farm_sales.php:89` `vayuma_sale_save`, hard deletes `:137/:155` | POST handlers reused by the entry sheet |
| Idempotency | `includes/api_response.php:47` `vayuma_idempotency_begin($conn,$uuid,$endpoint,$userId)` | Operation-scoped idempotency (`client_request_uuid`) — pattern copied by `api/ledger/entry.php` |
| API convention | `api/fd_activity_quick.php` | session+CSRF (`vayuma_csrf_valid`), JSON envelope `{ok,status,message,retryable}` |
| Field-log money | `farm_log_entries` (Task 10 journal) | Separate surface (spending insights); NOT part of the ledger sums |

## Gaps (fixed by Phase 1 migration + lib)
1. **No `client_uuid`** on either money table → add `client_uuid CHAR(36) NULL` (+ plain index; lookup before insert for idempotency).
2. **No soft delete** (hard `DELETE FROM`) → add `deleted_at DATETIME NULL`; deletes become soft; all sums filter `deleted_at IS NULL`; restore endpoint.
3. **No `payment_method`** → add `VARCHAR(12) NULL` to both; **no `buyer`** on sales → add `VARCHAR(80) NULL`.
4. **No summary endpoint** → `api/ledger/summary.php` (ETag/304) built on new single source `vayuma_ledger_summary()` (cents ints, `CAST(ROUND(SUM(amount)*100) AS SIGNED)`; DECIMAL(12,2) storage already float-free).
5. **No cursor pagination** → `api/ledger/entries.php` keyed `(occurred_on, type, id)`, no OFFSET.
6. **Season periods** not modelled → `season` resolves to the earliest active-crop `planting_date` on the farm; when none, season is not offered (card badge stays `All time`, per spec §4).
7. **Money computed as PHP floats** in the old summary → new summary returns **string amounts + integer cents**; `kes()`/`gaugeArcs()` operate on cents only.

TiDB: all new queries are plain `SELECT/JOIN/GROUP BY/SUM/COUNT/BETWEEN` with `LIMIT`; `ALTER TABLE … ADD COLUMN` only; no vendor features; no `FLOAT` anywhere in money paths.
