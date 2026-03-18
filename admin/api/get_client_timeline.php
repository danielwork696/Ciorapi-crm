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
    $stmt = $pdo->prepare('SELECT phone FROM customers WHERE id = ?');
    $stmt->execute([$client_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        echo json_encode(['success' => true, 'events' => []]);
        exit;
    }
    $phone = $row['phone'];

    // Get order IDs for this client
    $stmt2 = $pdo->prepare("SELECT id, city, total_due, created_at FROM orders WHERE phone = ?");
    $stmt2->execute([$phone]);
    $orders = $stmt2->fetchAll(PDO::FETCH_ASSOC);

    if (empty($orders)) {
        echo json_encode(['success' => true, 'events' => []]);
        exit;
    }

    $orderIds = array_column($orders, 'id');
    $orderMap = [];
    foreach ($orders as $o) {
        $orderMap[$o['id']] = $o;
    }

    // Build events from order_history
    $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
    $stmt3 = $pdo->prepare("
        SELECT oh.order_id, oh.old_status, oh.new_status, oh.changed_at, oh.comment
        FROM order_history oh
        WHERE oh.order_id IN ($placeholders)
        ORDER BY oh.changed_at DESC
        LIMIT 100
    ");
    $stmt3->execute($orderIds);
    $history = $stmt3->fetchAll(PDO::FETCH_ASSOC);

    $events = [];

    // Add order creation events
    foreach ($orders as $o) {
        $events[] = [
            'type'     => 'created',
            'order_id' => (int)$o['id'],
            'city'     => $o['city'],
            'amount'   => $o['total_due'],
            'date'     => $o['created_at'],
            'label'    => 'Comandă nouă',
        ];
    }

    // Add status change events from history
    foreach ($history as $h) {
        $o = $orderMap[$h['order_id']] ?? null;
        $events[] = [
            'type'       => 'status',
            'order_id'   => (int)$h['order_id'],
            'city'       => $o['city'] ?? '',
            'old_status' => $h['old_status'],
            'new_status' => $h['new_status'],
            'date'       => $h['changed_at'],
            'comment'    => $h['comment'],
        ];
    }

    // Sort by date descending
    usort($events, function ($a, $b) {
        return strcmp($b['date'] ?? '', $a['date'] ?? '');
    });

    // Limit to 50 most recent
    $events = array_slice($events, 0, 50);

    echo json_encode(['success' => true, 'events' => $events]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
