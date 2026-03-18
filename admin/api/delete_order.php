<?php
session_start();
header('Content-Type: application/json');

if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Neautorizat']);
    exit;
}

require_once __DIR__ . '/../../db/config.php';
require_once __DIR__ . '/../../includes/logger.php';
require_once __DIR__ . '/../includes/constants.php';
require_once __DIR__ . '/../includes/admin_bootstrap.php';
admin_verify_csrf();

$json = file_get_contents('php://input');
$data = json_decode($json, true);

if (!$data || !isset($data['id'])) {
    echo json_encode(['success' => false, 'message' => 'ID comandă nespecificat']);
    exit;
}

$order_id = (int)$data['id'];

try {
    $pdo->beginTransaction();

    // 1. Get order data
    $stmt = $pdo->prepare("SELECT * FROM orders WHERE id = ?");
    $stmt->execute([$order_id]);
    $order = $stmt->fetch();

    if (!$order) {
        $pdo->rollBack();
        echo json_encode(['success' => false, 'message' => 'Comandă negăsită']);
        exit;
    }

    // 2. Rollback stock_movements for this order
    $pdo->prepare("DELETE FROM stock_movements WHERE order_id = ?")->execute([$order_id]);

    // 3. Update customer stats
    $phone = normalizePhone($order['phone']);
    $cart = json_decode($order['cart_json'], true) ?: [];
    $pairs = 0;
    foreach (SKU_LIST as $sku) {
        $pairs += (int)($cart[$sku]['qty'] ?? 0);
    }

    $stmt = $pdo->prepare("UPDATE customers SET 
        total_orders = GREATEST(0, total_orders - 1),
        total_pairs = GREATEST(0, total_pairs - :pairs),
        total_spent = GREATEST(0, total_spent - :spent)
        WHERE phone = :phone");
    $stmt->execute([
        ':pairs' => $pairs,
        ':spent' => (int)$order['total_due'],
        ':phone' => $phone
    ]);

    // 4. Delete order history
    $pdo->prepare("DELETE FROM order_history WHERE order_id = ?")->execute([$order_id]);

    // 5. Delete the order
    $pdo->prepare("DELETE FROM orders WHERE id = ?")->execute([$order_id]);

    $pdo->commit();

    echo json_encode(['success' => true]);

} catch (Exception $e) {
    $pdo->rollBack();
    crm_log('ERROR', 'delete_order failed', ['error' => $e->getMessage()]);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
