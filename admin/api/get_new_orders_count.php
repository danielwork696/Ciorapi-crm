<?php
header('Content-Type: application/json');

require_once __DIR__ . '/../includes/admin_bootstrap.php';
admin_require_api_login();

try {
    $stmt = $pdo->query("SELECT COUNT(*) FROM orders WHERE status = 'Nou'");
    $count = (int)$stmt->fetchColumn();
    echo json_encode(['success' => true, 'count' => $count]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'count' => 0]);
}
