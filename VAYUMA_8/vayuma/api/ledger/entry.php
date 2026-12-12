<?php
/**
 * VAYUMA — Ledger entry mutations (money UI spec §2.2, 2026-12-12).
 * POST = add (idempotent via client_uuid), POST ?restore=1 = undo delete,
 * PATCH = update, DELETE = soft delete. Every response carries the fresh
 * summary so the UI reconciles without a second request.
 */
session_start();
header('Content-Type: application/json');
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/api_response.php';

function ledger_fail(string $code, string $msg, int $http = 400): void
{
    http_response_code($http);
    echo json_encode(['ok' => false, 'status' => 'error', 'message' => $msg, 'retryable' => $code === 'network']);
    exit;
}

if ((int)($_SESSION['user_id'] ?? 0) < 1 || ($_SESSION['logged_in'] ?? false) !== true) ledger_fail('auth', 'auth', 401);
if (!vayuma_csrf_valid()) ledger_fail('csrf', 'forbidden', 403);

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../lib/ledger.php';
require_once __DIR__ . '/../../lib/farm_expenses.php';
require_once __DIR__ . '/../../lib/farm_sales.php';

$userId = (int)$_SESSION['user_id'];
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? ''));
$input = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($input)) $input = $_POST;

$farmId = (int)($input['farm_id'] ?? 0);
$type = (string)($input['type'] ?? '');
$id = (int)($input['id'] ?? 0);
$clientUuid = trim((string)($input['client_uuid'] ?? ''));

if ($method === 'DELETE' || ($method === 'POST' && $id > 0 && (int)($input['restore'] ?? 0) === 1)) {
    if ($id < 1 || !in_array($type, ['sale', 'expense'], true)) ledger_fail('bad', 'missing entry');
    $ok = $method === 'DELETE'
        ? vayuma_ledger_soft_delete($conn, $type, $id, $userId)
        : vayuma_ledger_restore($conn, $type, $id, $userId);
    if (!$ok) ledger_fail('gone', 'entry not found', 404);
    echo json_encode(['ok' => true, 'status' => 'success', 'summary' => vayuma_ledger_summary($conn, $userId, $farmId > 0 ? $farmId : null, 'all')]);
    exit;
}

if ($method === 'POST' && $id < 1) {
    // ---- add (spec §7) ----
    if (!in_array($type, ['sale', 'expense'], true)) ledger_fail('bad', 'type must be sale or expense');
    if ($clientUuid !== '') {
        // Idempotency: a duplicate (user_id, client_uuid) returns the original row with 200.
        $existing = vayuma_ledger_find_by_uuid($conn, $userId, $clientUuid);
        if ($existing !== null) {
            echo json_encode(['ok' => true, 'status' => 'success', 'duplicate' => true, 'entry' => $existing,
                'summary' => vayuma_ledger_summary($conn, $userId, $farmId > 0 ? $farmId : null, 'all')]);
            exit;
        }
    }
    $amount = $input['amount'] ?? null;
    if ($amount === null || !is_numeric($amount) || (float)$amount <= 0 || (float)$amount > 9999999.99) ledger_fail('bad', 'Enter an amount above 0.');
    $date = (string)($input['occurred_on'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('Y-m-d');
    $payment = (string)($input['payment_method'] ?? '');
    if (!in_array($payment, ['cash', 'mpesa', 'bank', 'other'], true)) $payment = '';
    $notes = mb_substr(trim((string)($input['note'] ?? '')), 0, 200);
    $cropId = (int)($input['crop_id'] ?? 0) > 0 ? (int)$input['crop_id'] : null;

    if ($type === 'expense') {
        $cat = (string)($input['category'] ?? 'other');
        if (!in_array($cat, ['seed', 'fertilizer', 'pesticide', 'labor', 'fuel', 'equipment', 'irrigation', 'transport', 'veterinary', 'other'], true)) $cat = 'other';
        $res = vayuma_expense_save($conn, $userId, [
            'farm_id' => $farmId,
            'expense_name' => mb_substr(trim((string)($input['name'] ?? '')), 0, 120) !== ''
                ? mb_substr(trim((string)$input['name']), 0, 120)
                : ($cat !== '' ? ucfirst($cat) : 'Expense'),
            'expense_category' => $cat,
            'amount' => $amount,
            'currency' => 'KES',
            'expense_date' => $date,
            'notes' => $notes . ($payment !== '' ? ' [' . $payment . ']' : ''),
            'crop_id' => $cropId,
            'plot_id' => null,
        ]);
    } else {
        $res = vayuma_sale_save($conn, $userId, [
            'farm_id' => $farmId,
            'sale_name' => mb_substr(trim((string)($input['name'] ?? '')), 0, 120) !== ''
                ? mb_substr(trim((string)$input['name']), 0, 120)
                : 'Sale',
            'sale_category' => 'produce',
            'amount' => $amount,
            'currency' => 'KES',
            'quantity' => isset($input['quantity']) && is_numeric($input['quantity']) ? $input['quantity'] : null,
            'quantity_unit' => mb_substr(trim((string)($input['unit'] ?? '')), 0, 12),
            'sale_date' => $date,
            'notes' => $notes . ($payment !== '' ? ' [' . $payment . ']' : '') . (!empty($input['buyer']) ? ' · ' . mb_substr(trim((string)$input['buyer']), 0, 80) : ''),
            'crop_id' => $cropId,
            'plot_id' => null,
        ]);
    }
    $entryId = (int)($res['expense_id'] ?? $res['sale_id'] ?? 0);
    if (empty($res['ok']) || $entryId < 1) ledger_fail('bad', (string)($res['error'] ?? 'Could not save.'));
    if ($clientUuid !== '') vayuma_ledger_set_client_uuid($conn, $type === 'sale' ? 'farm_sales' : 'farm_expenses', $entryId, $userId, $clientUuid);
    echo json_encode(['ok' => true, 'status' => 'success', 'entry' => ['type' => $type, 'id' => $entryId],
        'summary' => vayuma_ledger_summary($conn, $userId, $farmId > 0 ? $farmId : null, 'all')]);
    exit;
}

if ($method === 'PATCH') {
    if ($id < 1 || !in_array($type, ['sale', 'expense'], true)) ledger_fail('bad', 'missing entry');
    $amount = $input['amount'] ?? null;
    if ($amount !== null && (!is_numeric($amount) || (float)$amount <= 0)) ledger_fail('bad', 'Enter an amount above 0.');
    $date = (string)($input['occurred_on'] ?? '');
    if ($date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) ledger_fail('bad', 'Enter a valid date.');
    if ($type === 'expense') {
        $res = vayuma_expense_save($conn, $userId, ['expense_id' => $id, 'farm_id' => $farmId,
            'expense_name' => mb_substr(trim((string)($input['name'] ?? 'x')), 0, 120) ?: 'Expense',
            'expense_category' => (string)($input['category'] ?? 'other'),
            'amount' => $amount, 'currency' => 'KES', 'expense_date' => $date ?: date('Y-m-d'),
            'notes' => mb_substr(trim((string)($input['note'] ?? '')), 0, 200), 'crop_id' => (int)($input['crop_id'] ?? 0) ?: null, 'plot_id' => null]);
        $entryId = (int)($res['expense_id'] ?? 0);
    } else {
        $res = vayuma_sale_save($conn, $userId, ['sale_id' => $id, 'farm_id' => $farmId,
            'sale_name' => mb_substr(trim((string)($input['name'] ?? 'Sale')), 0, 120) ?: 'Sale',
            'sale_category' => 'produce',
            'amount' => $amount, 'currency' => 'KES',
            'quantity' => isset($input['quantity']) && is_numeric($input['quantity']) ? $input['quantity'] : null,
            'quantity_unit' => mb_substr(trim((string)($input['unit'] ?? '')), 0, 12),
            'sale_date' => $date ?: date('Y-m-d'),
            'notes' => mb_substr(trim((string)($input['note'] ?? '')), 0, 200), 'crop_id' => (int)($input['crop_id'] ?? 0) ?: null, 'plot_id' => null]);
        $entryId = (int)($res['sale_id'] ?? 0);
    }
    if (empty($res['ok'])) ledger_fail('bad', (string)($res['error'] ?? 'Could not update.'));
    echo json_encode(['ok' => true, 'status' => 'success', 'entry' => ['type' => $type, 'id' => $entryId],
        'summary' => vayuma_ledger_summary($conn, $userId, $farmId > 0 ? $farmId : null, 'all')]);
    exit;
}

ledger_fail('method', 'method', 405);
