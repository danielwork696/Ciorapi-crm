<?php
session_start();
header('Content-Type: application/json');

if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    echo json_encode(['success' => false, 'message' => 'Neautorizat']);
    exit;
}

require_once __DIR__ . '/../../db/config.php';
require_once __DIR__ . '/../includes/admin_bootstrap.php';
admin_verify_csrf();

$json = file_get_contents('php://input');
$data = json_decode($json, true);

if (!$data || !isset($data['date_id'])) {
    echo json_encode(['success' => false, 'message' => 'Data nespecificată']);
    exit;
}

try {
    $date_id = $data['date_id']; // YYYY-MM-DD
    $ads_spend = (float)($data['ads_spend'] ?? 0);
    $retur = (int)($data['retur'] ?? 0);

    // UPSERT (Insert or Update if exists)
    $stmt = $pdo->prepare("INSERT INTO analytics (date_id, ads_spend, retur) 
                           VALUES (:date_id, :ads_spend, :retur)
                           ON DUPLICATE KEY UPDATE 
                           ads_spend = VALUES(ads_spend), retur = VALUES(retur)");
    
    $stmt->execute([
        ':date_id' => $date_id,
        ':ads_spend' => $ads_spend,
        ':retur' => $retur
    ]);

    echo json_encode(['success' => true]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
