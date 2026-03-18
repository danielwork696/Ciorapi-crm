<?php
/**
 * API: Sincronizează statusurile comenzilor cu AWB din MUVI API.
 *
 * POST JSON: { "mode": "recent" }   — comenzi din ultimele 20 zile (implicit)
 * POST JSON: { "mode": "full" }     — toate comenzile cu AWB
 * Răspuns:   { "success": true, "processed": N, "updated": N, "results": [...] }
 */
session_start();
header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Neautorizat']);
    exit;
}

require_once __DIR__ . '/../../db/config.php';
require_once __DIR__ . '/../../includes/logger.php';
require_once __DIR__ . '/../includes/constants.php';
require_once __DIR__ . '/../includes/admin_bootstrap.php';
require_once __DIR__ . '/../includes/MuviService.php';
admin_verify_csrf();

try {

$input = json_decode(file_get_contents('php://input'), true);
$mode = $input['mode'] ?? 'recent';

// ─── DIAGNOSTIC: Arată TOATE comenzile cu AWB și statusul lor actual ───
$diagSql = "SELECT id, tracking_number, status, shipped_at 
            FROM orders 
            WHERE tracking_number != ''
            ORDER BY id DESC";
$diagOrders = $pdo->query($diagSql)->fetchAll(PDO::FETCH_ASSOC);
$diagInfo = [];
$statusCounts = [];
foreach ($diagOrders as $d) {
    $st = $d['status'];
    $statusCounts[$st] = ($statusCounts[$st] ?? 0) + 1;
    $diagInfo[] = '#' . $d['id'] . ' [' . $d['tracking_number'] . '] status=' . $st . ' shipped=' . ($d['shipped_at'] ?? 'NULL');
}

// Statusuri finale — le excludem din sincronizare
$finalStatuses = ['Livrat', 'Retur depozit', 'Anulat'];
$placeholders = implode(',', array_fill(0, count($finalStatuses), '?'));

// Construim query-ul
$sql = "SELECT id, tracking_number, status, courier_note, cart_json
        FROM orders
        WHERE tracking_number != '' AND status NOT IN ($placeholders)";
$params = $finalStatuses;

if ($mode === 'recent') {
    $sql .= " AND shipped_at >= DATE_SUB(NOW(), INTERVAL 20 DAY)";
}

$sql .= " ORDER BY shipped_at DESC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (empty($orders)) {
    echo json_encode([
        'success' => true, 'processed' => 0, 'updated' => 0, 'results' => [],
        'message' => 'Nicio comandă de sincronizat',
        'diagnostic' => [
            'all_awb_orders' => $diagInfo,
            'status_counts' => $statusCounts,
            'mode' => $mode,
            'note' => 'Comenzile cu status Livrat/Retur depozit/Anulat sunt excluse din sincronizare (sunt finalizate)',
        ],
    ]);
    exit;
}

crm_log('INFO', 'sync_awb_status: început sincronizare', ['mode' => $mode, 'orders_count' => count($orders)]);

// Inițializează MUVI Service
$settings = $pdo->query("SELECT muvi_username, muvi_password, muvi_branch_code, muvi_contact_code, muvi_awb_prefix FROM settings WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
$muvi = new MuviService($settings ?: []);

// Colectăm toate AWB-urile
$awbMap = []; // awb => order data
foreach ($orders as $order) {
    $awb = trim($order['tracking_number']);
    if (strlen($awb) > 5) {
        $awbMap[$awb] = $order;
    }
}

$allAwbs = array_keys($awbMap);
$results = [];
$updatedCount = 0;
$debugMessages = [];

// Procesăm fiecare AWB individual (MUVI API returnează date incomplete la batch-uri mari)
foreach ($allAwbs as $awbIdx => $singleAwb) {
    $order = $awbMap[$singleAwb];
    $debugMessages[] = '── AWB ' . ($awbIdx + 1) . '/' . count($allAwbs) . ': ' . $singleAwb . ' (comanda #' . $order['id'] . ')';

    $apiData = $muvi->getAwbActions([$singleAwb]);

    if (empty($apiData)) {
        $errMsg = 'AWB ' . $singleAwb . ': MUVI nu a returnat date — ' . ($muvi->lastError ?: 'răspuns gol');
        $debugMessages[] = $errMsg;
        $debugMessages[] = 'Raw response: ' . ($muvi->lastRawResponse ?: '(gol)');
        crm_log('WARN', 'sync_awb_status: răspuns gol de la MUVI pentru AWB individual', ['awb' => $singleAwb, 'lastError' => $muvi->lastError]);
        $results[] = [
            'order_id' => $order['id'],
            'awb'      => $singleAwb,
            'action'   => 'error',
            'status'   => $order['status'],
            'note'     => $muvi->lastError ?: 'API gol',
        ];
        continue;
    }

    // Căutăm AWB-ul nostru în răspunsul API
    $found = false;
    foreach ($apiData as $item) {
        $awbNumber = str_replace(' ', '', $item['AWBNumber'] ?? '');
        if ($awbNumber !== $singleAwb) {
            $debugMessages[] = 'AWB din MUVI "' . $awbNumber . '" ≠ "' . $singleAwb . '" — skip';
            continue;
        }

        $found = true;
        $actions = $item['Actions'] ?? [];
        $mapped = MuviService::mapMuviStatus($actions);

        // Log detaliat
        $allActionStatuses = array_map(fn($a) => $a['AWBStatus'] ?? '?', $actions);
        $debugMessages[] = '#' . $order['id'] . ': ' . count($actions) . ' actions [' . implode(', ', $allActionStatuses) . '] → ' . $mapped['status'] . ' (changed=' . ($mapped['changed'] ? 'DA' : 'NU') . ')';

        if (!$mapped['changed']) {
            $results[] = [
                'order_id' => $order['id'],
                'awb'      => $singleAwb,
                'action'   => 'skip',
                'status'   => $order['status'],
            ];
            continue;
        }

        $newStatus = $mapped['status'];
        $newNote = $mapped['note'];
        $oldStatus = $order['status'];

        $statusChanged = ($newStatus !== $oldStatus);
        $noteChanged = (!empty($newNote) && $newNote !== ($order['courier_note'] ?? ''));

        if (!$statusChanged && !$noteChanged) {
            $results[] = [
                'order_id' => $order['id'],
                'awb'      => $singleAwb,
                'action'   => 'skip',
                'status'   => $oldStatus,
            ];
            continue;
        }

        // Construim UPDATE
        $updates = [];
        $params = [];

        if ($statusChanged) {
            $updates[] = 'status = ?';
            $params[] = $newStatus;
        }

        if ($newNote !== '') {
            $updates[] = 'courier_note = ?';
            $params[] = $newNote;
        }

        if ($newStatus === 'Livrat') {
            $updates[] = 'delivered_at = NOW()';
            $updates[] = "payment_status = 'Plătit'";
        }

        $params[] = $order['id'];
        $pdo->prepare("UPDATE orders SET " . implode(', ', $updates) . " WHERE id = ?")->execute($params);

        if ($statusChanged) {
            $pdo->prepare("INSERT INTO order_history (order_id, old_status, new_status, comment) VALUES (?, ?, ?, ?)")
                ->execute([$order['id'], $oldStatus, $newStatus, 'Sincronizare MUVI: ' . ($newNote ?: $newStatus)]);

            // Auto-return stock on Retur / Retur depozit
            if (in_array($newStatus, ['Retur', 'Retur depozit'])) {
                $existingRetur = $pdo->prepare("SELECT COUNT(*) FROM stock_movements WHERE order_id = ? AND type = 'retur'");
                $existingRetur->execute([$order['id']]);
                if ((int)$existingRetur->fetchColumn() === 0) {
                    $cart = json_decode($order['cart_json'] ?? '{}', true) ?: [];
                    foreach (SKU_LIST as $sku) {
                        $qty = (int)($cart[$sku]['qty'] ?? 0);
                        if ($qty > 0) {
                            $pdo->prepare("INSERT INTO stock_movements (sku, qty, type, order_id, comment) VALUES (?, ?, 'retur', ?, 'MUVI sync retur')")
                                ->execute([$sku, $qty, $order['id']]);
                        }
                    }
                }
            }

            $updatedCount++;
        }

        $results[] = [
            'order_id'   => $order['id'],
            'awb'        => $singleAwb,
            'action'     => $statusChanged ? 'updated' : 'note',
            'old_status' => $oldStatus,
            'new_status' => $newStatus,
            'note'       => $newNote,
        ];
    }

    if (!$found) {
        $debugMessages[] = 'AWB ' . $singleAwb . ': MUVI a returnat date dar AWB nu a fost găsit în răspuns';
        $debugMessages[] = 'Raw: ' . mb_substr($muvi->lastRawResponse, 0, 500);
        $results[] = [
            'order_id' => $order['id'],
            'awb'      => $singleAwb,
            'action'   => 'not_found',
            'status'   => $order['status'],
            'note'     => 'AWB necunoscut de MUVI',
        ];
    }
}

echo json_encode([
    'success'   => true,
    'processed' => count($allAwbs),
    'updated'   => $updatedCount,
    'results'   => $results,
    'debug'     => $debugMessages,
    'diagnostic' => [
        'all_awb_orders' => $diagInfo,
        'status_counts' => $statusCounts,
        'mode' => $mode,
        'query_found' => count($orders),
        'note' => 'Comenzile cu status Livrat/Retur depozit/Anulat sunt excluse din sincronizare',
    ],
]);

crm_log('INFO', 'sync_awb_status: finalizat', ['processed' => count($allAwbs), 'updated' => $updatedCount]);

// Salvează timestamp ultima sincronizare
try {
    $pdo->exec("UPDATE settings SET muvi_last_sync_at = NOW() WHERE id = 1");
} catch(PDOException $e) {
    crm_log('ERROR', 'sync_awb_status: failed to save last sync timestamp', ['error' => $e->getMessage()]);
}

} catch (Throwable $e) {
    crm_log('ERROR', 'sync_awb_status: excepție necatch-uită', ['error' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()]);
    echo json_encode(['success' => false, 'message' => 'Eroare server: ' . $e->getMessage()]);
}
