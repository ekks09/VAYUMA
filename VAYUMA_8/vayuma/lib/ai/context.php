<?php
/**
 * VAYUMA — Role-aware context engine (Phase 7, Milestone 7.1).
 *
 * Builds the minimal, permission-aware context a task needs — never the whole
 * database, never another member's data. Rules carried over from the verified
 * Step 4 core:
 *   - every query is scoped to the member (user_id) or is an aggregate;
 *   - member contact details are never included (they must not reach any
 *     external model through context packs);
 *   - hard character/count caps per section;
 *   - query failure degrades to an honest "unavailable" section, never to a
 *     fabricated value.
 *
 * Farmer context reuses the verified Step 4 pack when a farm is selected
 * (lib/ai_advisor.php vayuma_ai_farm_context) and adds a user-level summary
 * otherwise, so chat and recommendations share one source of truth.
 */

require_once __DIR__ . '/../ai_advisor.php';

const VAYUMA_AI_CONTEXT_MAX_CHARS = 9000;

function vayuma_ai_context_section(string $title, string $body): string
{
    return "## {$title}\n{$body}";
}

/** Farmer: user-level summary (no farm selection required). */
function vayuma_ai_farmer_user_context(mysqli $conn, int $userId): string
{
    $parts = [];
    try {
        $stmt = $conn->prepare('SELECT COUNT(*) AS n FROM farms WHERE user_id = ? AND status = \'active\'');
        if ($stmt) {
            $stmt->bind_param('i', $userId); $stmt->execute();
            $parts[] = vayuma_ai_context_section('Farms', 'Active farms: ' . (int)($stmt->get_result()->fetch_assoc()['n'] ?? 0));
            $stmt->close();
        }
        $stmt = $conn->prepare('SELECT COUNT(*) AS n FROM farm_crops fc INNER JOIN farms f ON f.id = fc.farm_id WHERE f.user_id = ?');
        if ($stmt) {
            $stmt->bind_param('i', $userId); $stmt->execute();
            $parts[] = vayuma_ai_context_section('Crops', 'Registered crops (all farms): ' . (int)($stmt->get_result()->fetch_assoc()['n'] ?? 0));
            $stmt->close();
        }
        $stmt = $conn->prepare('SELECT fc.crop_name, fc.planting_date, f.farm_name FROM farm_crops fc INNER JOIN farms f ON f.id = fc.farm_id WHERE f.user_id = ? ORDER BY fc.id DESC LIMIT 5');
        if ($stmt) {
            $stmt->bind_param('i', $userId); $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
            $lines = [];
            foreach ($rows as $row) {
                $lines[] = '- ' . $row['crop_name'] . ' @ ' . $row['farm_name'] . ($row['planting_date'] ? ' (planted ' . $row['planting_date'] . ')' : '');
            }
            $parts[] = vayuma_ai_context_section('Recent crops', $lines === [] ? 'No crops registered yet.' : implode("\n", $lines));
        }
        $stmt = $conn->prepare('SELECT title, activity_category, scheduled_date, priority FROM farm_calendar_activities ca INNER JOIN farms f ON f.id = ca.farm_id WHERE f.user_id = ? AND ca.status IN (\'scheduled\',\'due_soon\',\'due_today\',\'overdue\') ORDER BY ca.scheduled_date ASC LIMIT 6');
        if ($stmt) {
            $stmt->bind_param('i', $userId); $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
            $lines = [];
            foreach ($rows as $row) {
                $lines[] = '- [' . $row['priority'] . '] ' . $row['title'] . ' (' . $row['scheduled_date'] . ')';
            }
            $parts[] = vayuma_ai_context_section('Upcoming and overdue activities', $lines === [] ? 'Nothing scheduled ahead.' : implode("\n", $lines));
        }
        $stmt = $conn->prepare('SELECT COUNT(*) AS n FROM produce_listings WHERE farmer_id = ? AND status = \'available\'');
        if ($stmt) {
            $stmt->bind_param('i', $userId); $stmt->execute();
            $parts[] = vayuma_ai_context_section('Marketplace', 'Active listings: ' . (int)($stmt->get_result()->fetch_assoc()['n'] ?? 0));
            $stmt->close();
        }
    } catch (Throwable $e) {
        error_log('Farmer context unavailable: ' . $e->getMessage());
        $parts[] = vayuma_ai_context_section('Farm records', 'Farm record summary is temporarily unavailable.');
    }
    return implode("\n\n", $parts);
}

/** Buyer-type roles: sourcing context from real saved items and own orders. */
function vayuma_ai_buyer_context(mysqli $conn, int $userId): string
{
    $parts = [];
    try {
        $stmt = $conn->prepare('SELECT COUNT(*) AS n FROM saved_items WHERE user_id = ?');
        if ($stmt) {
            $stmt->bind_param('i', $userId); $stmt->execute();
            $parts[] = vayuma_ai_context_section('Saved produce', 'Saved items: ' . (int)($stmt->get_result()->fetch_assoc()['n'] ?? 0));
            $stmt->close();
        }
        $stmt = $conn->prepare('SELECT o.status, COUNT(*) AS n FROM orders o WHERE o.buyer_id = ? GROUP BY o.status');
        if ($stmt) {
            $stmt->bind_param('i', $userId); $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
            $lines = [];
            foreach ($rows as $row) $lines[] = '- ' . $row['status'] . ': ' . (int)$row['n'];
            $parts[] = vayuma_ai_context_section('Your produce requests', $lines === [] ? 'No requests yet.' : implode("\n", $lines));
        }
        $stmt = $conn->prepare('SELECT produce_name, category, quantity, unit, price_per_unit, location FROM produce_listings WHERE status = \'available\' ORDER BY created_at DESC LIMIT 6');
        if ($stmt) {
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
            $lines = [];
            foreach ($rows as $row) {
                $lines[] = '- ' . $row['produce_name'] . ' (' . $row['category'] . '), ' . $row['quantity'] . ' ' . $row['unit'] . ' @ KSh ' . $row['price_per_unit'] . '/' . $row['unit'] . ' — ' . $row['location'];
            }
            $parts[] = vayuma_ai_context_section('Currently listed on the marketplace (public data)', $lines === [] ? 'No produce is listed right now.' : implode("\n", $lines));
        }
    } catch (Throwable $e) {
        error_log('Buyer context unavailable: ' . $e->getMessage());
        $parts[] = vayuma_ai_context_section('Marketplace', 'Marketplace summary is temporarily unavailable.');
    }
    return implode("\n\n", $parts);
}

/** Transport provider: real delivery-request context. */
function vayuma_ai_transport_context(mysqli $conn, int $userId): string
{
    $parts = [];
    try {
        $stmt = $conn->prepare('SELECT status, COUNT(*) AS n FROM delivery_requests WHERE user_id = ? GROUP BY status');
        if ($stmt) {
            $stmt->bind_param('i', $userId); $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
            $lines = [];
            foreach ($rows as $row) $lines[] = '- ' . $row['status'] . ': ' . (int)$row['n'];
            $parts[] = vayuma_ai_context_section('Your delivery requests', $lines === [] ? 'No delivery requests yet.' : implode("\n", $lines));
        }
    } catch (Throwable $e) {
        error_log('Transport context unavailable: ' . $e->getMessage());
        $parts[] = vayuma_ai_context_section('Deliveries', 'Delivery summary is temporarily unavailable.');
    }
    return implode("\n\n", $parts);
}

/** Aggregate-only context for officers/administrators — never per-member data. */
function vayuma_ai_aggregate_context(mysqli $conn, int $userId): string
{
    $parts = [];
    try {
        $queries = [
            'Active marketplace listings' => 'SELECT COUNT(*) AS n FROM produce_listings WHERE status = \'available\'',
            'Pending produce requests' => 'SELECT COUNT(*) AS n FROM orders WHERE status = \'pending\'',
            'Members trialing' => 'SELECT COUNT(*) AS n FROM user_subscriptions WHERE status = \'trialing\'',
        ];
        foreach ($queries as $label => $sql) {
            $result = $conn->query($sql);
            $parts[] = vayuma_ai_context_section($label, $result ? ('Count: ' . (int)($result->fetch_assoc()['n'] ?? 0)) : 'Unavailable.');
        }
    } catch (Throwable $e) {
        error_log('Aggregate context unavailable: ' . $e->getMessage());
        $parts[] = vayuma_ai_context_section('Platform statistics', 'Platform statistics are temporarily unavailable.');
    }
    return implode("\n\n", $parts);
}

/**
 * Main entry: minimal, role-aware context for a task.
 * $opts (all optional): ['farm_id' => int, 'farm_context' => array (already
 * assembled Step 4 pack), 'extra' => string].
 */
function vayuma_ai_context_for(mysqli $conn, int $userId, string $role, array $opts = []): array
{
    $role = strtolower(trim($role));
    $text = '';
    if ($role === 'farmer') {
        if (isset($opts['farm_context']) && is_array($opts['farm_context'])) {
            $weather = $opts['weather'] ?? null;
            $text = vayuma_ai_context_pack($opts['farm_context'], $weather);
        } elseif (isset($opts['farm_id']) && (int)$opts['farm_id'] > 0) {
            $farmContext = vayuma_ai_farm_context($conn, $userId, (int)$opts['farm_id'], $opts['crop_id'] ?? null);
            if ($farmContext !== null) {
                $text = vayuma_ai_context_pack($farmContext, $opts['weather'] ?? null);
            } else {
                $text = vayuma_ai_farmer_user_context($conn, $userId);
            }
        } else {
            $text = vayuma_ai_farmer_user_context($conn, $userId);
        }
    } elseif (in_array($role, ['buyer', 'consumer', 'retailer', 'agribusiness', 'input_supplier', 'manufacturer', 'warehouse_provider'], true)) {
        $text = vayuma_ai_buyer_context($conn, $userId);
    } elseif ($role === 'transport_provider') {
        $text = vayuma_ai_transport_context($conn, $userId);
    } else {
        // Extension officers, cooperatives, researchers, admins, staff roles:
        // aggregates only. No per-member records through the assistant.
        $text = vayuma_ai_aggregate_context($conn, $userId);
    }
    if (isset($opts['extra']) && is_string($opts['extra']) && $opts['extra'] !== '') {
        $text .= "\n\n" . $opts['extra'];
    }
    if (strlen($text) > VAYUMA_AI_CONTEXT_MAX_CHARS) {
        $text = substr($text, 0, VAYUMA_AI_CONTEXT_MAX_CHARS);
    }
    return ['ok' => $text !== '', 'text' => $text];
}
