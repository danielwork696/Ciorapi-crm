<?php
header('Content-Type: application/json');

require_once __DIR__ . '/../includes/admin_bootstrap.php';
admin_require_api_login();

$client_id = (int)($_GET['client_id'] ?? 0);
if ($client_id <= 0) {
    echo json_encode(['success' => false, 'message' => 'Client incorect']);
    exit;
}

try {
    // Get phone from customers table
    $stmt = $pdo->prepare('SELECT phone FROM customers WHERE id = ?');
    $stmt->execute([$client_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        echo json_encode(['success' => true, 'orders' => []]);
        exit;
    }
    // Fetch all orders for this phone
    $stmt2 = $pdo->prepare("SELECT id, name, phone, city, status, total_due, cart_json, created_at FROM orders WHERE phone = ? ORDER BY created_at DESC");
    $stmt2->execute([$row['phone']]);
    $orders = $stmt2->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode(['success' => true, 'orders' => $orders]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
