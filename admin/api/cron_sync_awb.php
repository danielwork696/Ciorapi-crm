<?php
/**
 * Cron endpoint: Sincronizare automată MUVI statusuri.
 * 
 * Apelat via Windows Task Scheduler sau web cron.
 * URL: /admin/api/cron_sync_awb.php?key=CHEIA_DIN_SETTINGS
 * 
 * Nu necesită sesiune admin — folosește muvi_cron_key din settings.
 */
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../db/config.php';
require_once __DIR__ . '/../../includes/logger.php';
require_once __DIR__ . '/../includes/constants.php';
require_once __DIR__ . '/../includes/MuviService.php';

// Verificare cheie cron
$key = $_GET['key'] ?? '';
if (empty($key) || strlen($key) < 10) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Cheie lipsă']);
    exit;
}

$storedKey = $pdo->query("SELECT muvi_cron_key FROM settings WHERE id = 1")->fetchColumn();
if (!hash_equals($storedKey ?: '', $key)) {
    crm_log('WARN', 'Invalid cron key attempt', ['ip' => $_SERVER['REMOTE_ADDR'] ?? '']);
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Cheie invalidă']);
    exit;
}

try {

// Statusuri finale — le excludem din sincronizare
$finalStatuses = ['Livrat', 'Retur depozit', 'Anulat'];
$placeholders = implode(',', array_fill(0, count($finalStatuses), '?'));

$stmt = $pdo->prepare("SELECT id, tracking_number, status, courier_note, cart_json
        FROM orders
        WHERE tracking_number != '' AND status NOT IN ($placeholders)
        AND shipped_at >= DATE_SUB(NOW(), INTERVAL 20 DAY)
        ORDER BY shipped_at DESC");
$stmt->execute($finalStatuses);
$orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (empty($orders)) {
    $pdo->exec("UPDATE settings SET muvi_last_sync_at = NOW() WHERE id = 1");
    echo json_encode(['success' => true, 'processed' => 0, 'updated' => 0, 'message' => 'Nicio comandă de sincronizat']);
    exit;
}

crm_log('INFO', 'cron_sync_awb: început sincronizare', ['orders_count' => count($orders)]);

// Inițializează MUVI Service
$settings = $pdo->query("SELECT muvi_username, muvi_password, muvi_branch_code, muvi_contact_code, muvi_awb_prefix FROM settings WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
$muvi = new MuviService($settings ?: []);

$awbMap = [];
foreach ($orders as $order) {
    $awb = trim($order['tracking_number']);
    if (strlen($awb) > 5) {
        $awbMap[$awb] = $order;
    }
}

$allAwbs = array_keys($awbMap);
$updatedCount = 0;

// Procesăm fiecare AWB individual (MUVI API returnează date incomplete la batch-uri)
foreach ($allAwbs as $singleAwb) {
    $order = $awbMap[$singleAwb];
    $apiData = $muvi->getAwbActions([$singleAwb]);

    if (empty($apiData)) {
        crm_log('WARN', 'cron_sync_awb: răspuns gol de la MUVI pentru AWB', ['awb' => $singleAwb, 'lastError' => $muvi->lastError]);
        continue;
    }

    foreach ($apiData as $item) {
        $awbNumber = str_replace(' ', '', $item['AWBNumber'] ?? '');
        if ($awbNumber !== $singleAwb) continue;
        $actions = $item['Actions'] ?? [];
        $mapped = MuviService::mapMuviStatus($actions);

        if (!$mapped['changed']) continue;

        $newStatus = $mapped['status'];
        $newNote = $mapped['note'];
        $oldStatus = $order['status'];

        $statusChanged = ($newStatus !== $oldStatus);
        $noteChanged = (!empty($newNote) && $newNote !== ($order['courier_note'] ?? ''));

        if (!$statusChanged && !$noteChanged) continue;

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
                ->execute([$order['id'], $oldStatus, $newStatus, 'Cron MUVI: ' . ($newNote ?: $newStatus)]);

            // Auto-return stock on Retur / Retur depozit
            if (in_array($newStatus, ['Retur', 'Retur depozit'])) {
                $existingRetur = $pdo->prepare("SELECT COUNT(*) FROM stock_movements WHERE order_id = ? AND type = 'retur'");
                $existingRetur->execute([$order['id']]);
                if ((int)$existingRetur->fetchColumn() === 0) {
                    $cart = json_decode($order['cart_json'] ?? '{}', true) ?: [];
                    foreach (SKU_LIST as $sku) {
                        $qty = (int)($cart[$sku]['qty'] ?? 0);
                        if ($qty > 0) {
                            $pdo->prepare("INSERT INTO stock_movements (sku, qty, type, order_id, comment) VALUES (?, ?, 'retur', ?, 'Cron MUVI retur')")
                                ->execute([$sku, $qty, $order['id']]);
                        }
                    }
                }
            }

            $updatedCount++;
        }
    }
}

$pdo->exec("UPDATE settings SET muvi_last_sync_at = NOW() WHERE id = 1");

crm_log('INFO', 'cron_sync_awb: finalizat', ['processed' => count($allAwbs), 'updated' => $updatedCount]);

echo json_encode([
    'success'   => true,
    'processed' => count($allAwbs),
    'updated'   => $updatedCount,
]);

} catch (Throwable $e) {
    crm_log('ERROR', 'cron_sync_awb: excepție necatch-uită', ['error' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()]);
    echo json_encode(['success' => false, 'message' => 'Eroare server: ' . $e->getMessage()]);
}
