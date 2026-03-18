<?php
require_once __DIR__ . '/../includes/admin_bootstrap.php';
admin_require_api_login();
admin_verify_csrf();
header('Content-Type: application/json');

$json = file_get_contents('php://input');
$data = json_decode($json, true);

if (!$data || !isset($data['order_ids']) || !is_array($data['order_ids'])) {
    echo json_encode(['success' => false, 'message' => 'Lipsesc date']);
    exit;
}

$action = $data['action'] ?? 'collect';

try {
    $ids = array_map('intval', $data['order_ids']);
    $ids = array_filter($ids, fn($id) => $id > 0);
    if (empty($ids)) {
        echo json_encode(['success' => false, 'message' => 'Nicio comandă selectată']);
        exit;
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));

    if ($action === 'collect') {
        $stmt = $pdo->prepare("UPDATE orders SET ramburs_collected_at = NOW() WHERE id IN ({$placeholders}) AND status = 'Livrat' AND ramburs_collected_at IS NULL");
        $stmt->execute($ids);
        $affected = $stmt->rowCount();
    } elseif ($action === 'uncollect') {
        $stmt = $pdo->prepare("UPDATE orders SET ramburs_collected_at = NULL WHERE id IN ({$placeholders})");
        $stmt->execute($ids);
        $affected = $stmt->rowCount();
    } else {
        echo json_encode(['success' => false, 'message' => 'Acțiune necunoscută']);
        exit;
    }

    echo json_encode(['success' => true, 'affected' => $affected]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
