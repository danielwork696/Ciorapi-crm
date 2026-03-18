<?php
require_once __DIR__ . '/../includes/admin_bootstrap.php';
admin_require_api_login();
admin_verify_csrf();
header('Content-Type: application/json');

$json = file_get_contents('php://input');
$data = json_decode($json, true);

if (!$data || !isset($data['month_id'])) {
    echo json_encode(['success' => false, 'message' => 'Lipsesc date sau luna nespecificată']);
    exit;
}

try {
    $month_id = $data['month_id'];
    $usd_to_mdl = (float)($data['usd_to_mdl']);
    $cost_ciorap = (float)($data['cost_ciorap']);

    // Check if month exists or create it using UPSERT
    $stmt = $pdo->prepare("
        INSERT INTO monthly_settings (month_id, usd_to_mdl, cost_ciorap) 
        VALUES (:month_id, :usd, :cost)
        ON DUPLICATE KEY UPDATE 
            usd_to_mdl = VALUES(usd_to_mdl), 
            cost_ciorap = VALUES(cost_ciorap)
    ");
    
    $stmt->execute([
        ':month_id' => $month_id,
        ':usd' => $usd_to_mdl,
        ':cost' => $cost_ciorap
    ]);

    echo json_encode(['success' => true]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
