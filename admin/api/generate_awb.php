<?php
/**
 * API: Generează AWB-uri MUVI pentru una sau mai multe comenzi.
 *
 * POST JSON: { "order_ids": [2, 5, 8] }
 * Răspuns:   { "success": true, "results": [ { "order_id": 2, "awb": "EXN...", ... }, ... ] }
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

$input = json_decode(file_get_contents('php://input'), true);
$orderIds = $input['order_ids'] ?? [];

if (empty($orderIds) || !is_array($orderIds)) {
    echo json_encode(['success' => false, 'message' => 'Lipsesc ID-uri comenzi']);
    exit;
}

// Sanitize: doar int-uri
$orderIds = array_map('intval', $orderIds);
$orderIds = array_filter($orderIds, fn($id) => $id > 0);

if (empty($orderIds)) {
    echo json_encode(['success' => false, 'message' => 'ID-uri invalide']);
    exit;
}

try {
    // Încarcă setări MUVI din DB
    $settings = $pdo->query("SELECT * FROM settings WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    $muvi = new MuviService($settings);

    // Încarcă comenzile
    $ph = implode(',', array_fill(0, count($orderIds), '?'));
    $stmt = $pdo->prepare("SELECT id, name, phone, city, address, total_due, cart_json, tracking_number, status FROM orders WHERE id IN ($ph)");
    $stmt->execute($orderIds);
    $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $results = [];

    foreach ($orders as $order) {
        $orderId = (int)$order['id'];

        // Skip dacă are deja AWB
        if (!empty($order['tracking_number'])) {
            $results[] = [
                'order_id' => $orderId,
                'skipped'  => true,
                'awb'      => $order['tracking_number'],
                'message'  => 'AWB deja existent',
            ];
            continue;
        }

        // Construiește comentariul din cart
        $cart = json_decode($order['cart_json'], true) ?: [];
        $comment = MuviService::buildComment($cart);

        // Apelează MUVI API
        $result = $muvi->createAwb([
            'id'        => $orderId,
            'name'      => $order['name'],
            'phone'     => $order['phone'],
            'city'      => $order['city'],
            'address'   => $order['address'],
            'total_due' => $order['total_due'],
            'comment'   => $comment,
        ]);

        if (isset($result['awb'])) {
            $awb = $result['awb'];

            // Salvează AWB + schimbă status → Transmis curierului + courier → MUVI
            $pdo->prepare("
                UPDATE orders SET
                    tracking_number = ?,
                    courier = 'MUVI',
                    status = 'Transmis curierului',
                    shipped_at = NOW()
                WHERE id = ?
            ")->execute([$awb, $orderId]);

            // Înregistrează în order_history
            $pdo->prepare("
                INSERT INTO order_history (order_id, old_status, new_status, comment)
                VALUES (?, ?, 'Transmis curierului', ?)
            ")->execute([$orderId, $order['status'], 'AWB generat: ' . $awb]);

            $results[] = [
                'order_id' => $orderId,
                'awb'      => $awb,
                'success'  => true,
            ];
        } else {
            $results[] = [
                'order_id' => $orderId,
                'error'    => $result['error'] ?? 'Eroare necunoscută',
                'success'  => false,
            ];
        }
    }

    $successCount = count(array_filter($results, fn($r) => !empty($r['success']) || !empty($r['skipped'])));
    echo json_encode([
        'success' => true,
        'results' => $results,
        'summary' => "{$successCount}/" . count($results) . " AWB-uri procesate",
    ]);

} catch (Exception $e) {
    crm_log('ERROR', 'generate_awb failed', ['error' => $e->getMessage()]);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
