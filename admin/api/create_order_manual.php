<?php
header('Content-Type: application/json');
session_start();

if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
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

if (!$data) {
    echo json_encode(['success' => false, 'message' => 'Lipsesc date']);
    exit;
}

try {
    // 1. Prepare formatting for cart
    $cart_elements = [];
    $cart_data = $data['cart'] ?? [];
    
    // We map frontend IDs to the exact JSON struct used by the main website
    $mapping = [
        'white_36_40' => ['Nike Albe', '36-40'],
        'white_41_45' => ['Nike Albe', '41-45'],
        'black_36_40' => ['Nike Negre', '36-40'],
        'black_41_45' => ['Nike Negre', '41-45']
    ];

    foreach ($mapping as $key => $details) {
        $qty = (int)($cart_data[$key] ?? 0);
        $cart_elements[$key] = [
            'name' => $details[0],
            'size' => $details[1],
            'qty'  => $qty
        ];
    }
    
    $cart_json = json_encode($cart_elements, JSON_UNESCAPED_UNICODE);

    // 2. Fetch standard inputs
    $name = trim($data['name'] ?? '');
    $phone = trim($data['phone'] ?? '');
    $city = trim($data['city'] ?? '');
    $address = trim($data['address'] ?? '');
    $total_pairs = (int)($data['total_pairs'] ?? 0);
    $delivery_fee = (int)($data['delivery_fee'] ?? 0);
    $total_due = (int)($data['total_due'] ?? 0);
    $source = trim($data['source'] ?? '');
    $admin_comment = trim($data['admin_comment'] ?? '');
    $delivery_cost_internal = (float)($data['delivery_cost_internal'] ?? 0);
    $status = trim($data['status'] ?? 'Nou');
    $payment_status = trim($data['payment_status'] ?? 'Neplătit');
    $courier = trim($data['courier'] ?? '');
    $tracking_number = trim($data['tracking_number'] ?? '');

    // 3. Simple validation
    if (empty($name) || empty($phone) || empty($address)) {
        echo json_encode(['success' => false, 'message' => 'Câmpurile obligatorii nu sunt completate']);
        exit;
    }

    if ($total_pairs <= 0) {
        echo json_encode(['success' => false, 'message' => 'Numărul de perechi trebuie să fie mai mare de 0']);
        exit;
    }

    // 4. Insert order (transactional: order + stock + customer)
    $normPhone = normalizePhone($phone);
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("
        INSERT INTO orders (name, phone, city, address, cart_json, total_pairs, total_due, delivery_fee, delivery_cost_internal, status, admin_comment, source, payment_status, courier, tracking_number) 
        VALUES (:name, :phone, :city, :address, :cart, :pairs, :due, :delivery, :delivery_internal, :status, :comment, :source, :payment_status, :courier, :tracking_number)
    ");
    
    $stmt->execute([
        ':name' => $name,
        ':phone' => $normPhone,
        ':city' => $city,
        ':address' => $address,
        ':cart' => $cart_json,
        ':pairs' => $total_pairs,
        ':due' => $total_due,
        ':delivery' => $delivery_fee,
        ':delivery_internal' => $delivery_cost_internal,
        ':status' => $status,
        ':comment' => $admin_comment,
        ':source' => $source,
        ':payment_status' => $payment_status,
        ':courier' => $courier,
        ':tracking_number' => $tracking_number
    ]);

    $order_id = $pdo->lastInsertId();

    // Create stock movements if order status is sold
    if (in_array($status, STATUSES_SOLD)) {
        foreach (SKU_LIST as $sku) {
            $qty = (int)($cart_elements[$sku]['qty'] ?? 0);
            if ($qty > 0) {
                $pdo->prepare("INSERT INTO stock_movements (sku, qty, type, order_id) VALUES (?, ?, 'vânzare', ?)")->execute([$sku, $qty, $order_id]);
            }
        }
    }

    // NOTE: Analytics(comenzi/perechi) are NOT updated here intentionally.
    // analytics.php reads orders directly from the orders table to avoid double-counting.

    // Upsert customer record
    $pdo->prepare("INSERT IGNORE INTO customers (phone, name, city, total_orders, total_pairs, total_spent, last_order_at, created_at) VALUES (?, ?, ?, 0, 0, 0, NULL, NOW())")
        ->execute([$normPhone, $name, $city]);
    $pdo->prepare("
        UPDATE customers SET
            name = IF(LENGTH(?) > 0, ?, name),
            city = IF(LENGTH(?) > 0, ?, city),
            total_orders = (SELECT COUNT(*) FROM orders WHERE phone = ?),
            total_pairs  = (SELECT COALESCE(SUM(total_pairs), 0) FROM orders WHERE phone = ?),
            total_spent  = (SELECT COALESCE(SUM(total_due), 0) FROM orders WHERE phone = ?),
            last_order_at = (SELECT MAX(created_at) FROM orders WHERE phone = ?)
        WHERE phone = ?
    ")->execute([$name, $name, $city, $city, $normPhone, $normPhone, $normPhone, $normPhone, $normPhone]);

    $pdo->commit();

    echo json_encode(['success' => true]);

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    crm_log('ERROR', 'create_order_manual failed', ['error' => $e->getMessage()]);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
