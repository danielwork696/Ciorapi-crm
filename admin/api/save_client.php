<?php
header('Content-Type: application/json');

require_once __DIR__ . '/../includes/admin_bootstrap.php';

admin_require_api_login();
admin_verify_csrf();

$json = file_get_contents('php://input');
$data = json_decode($json, true);

if (!$data) {
    echo json_encode(['success' => false, 'message' => 'Lipsesc date']);
    exit;
}

try {
    $clientId = (int) ($data['id'] ?? 0);
    if ($clientId <= 0) {
        throw new Exception('Client incorect');
    }

    $notes = trim((string) ($data['notes'] ?? ''));

    $stmt = $pdo->prepare('UPDATE customers SET notes = :notes WHERE id = :id');
    $stmt->execute([
        ':notes' => $notes,
        ':id' => $clientId,
    ]);

    echo json_encode(['success' => true]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}