<?php
/**
 * API: Descarcă PDF cu etichete AWB de la MUVI.
 *
 * POST JSON: { "awbs": ["EXN1234567", "EXN2345678"] }
 * Returnează: application/pdf direct (sau JSON cu eroare).
 */
require_once __DIR__ . '/../includes/admin_bootstrap.php';
require_once __DIR__ . '/../../includes/logger.php';
admin_require_api_login();
admin_verify_csrf();

require_once __DIR__ . '/../includes/MuviService.php';

$input = json_decode(file_get_contents('php://input'), true);
$awbList = $input['awbs'] ?? [];

if (!is_array($awbList) || empty($awbList)) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Lipsesc AWB-uri']);
    exit;
}

// Limit: max 50 AWBs per request
if (count($awbList) > 50) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Maximum 50 AWB-uri per cerere']);
    exit;
}

// Validate AWB format: 2-5 letters + 5-15 digits
foreach ($awbList as $awb) {
    if (!is_string($awb) || !preg_match('/^[A-Za-z]{2,5}\d{5,15}$/', $awb)) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Format AWB invalid: ' . substr((string)$awb, 0, 30)]);
        exit;
    }
}

try {
    $settings = $pdo->query("SELECT * FROM settings WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    $muvi = new MuviService($settings);
    $pdf = $muvi->generatePdf($awbList);

    if ($pdf === null) {
        header('Content-Type: application/json');
        $errorMsg = $muvi->lastError ?: 'Nu s-a putut genera PDF-ul';
        echo json_encode(['success' => false, 'message' => $errorMsg, 'awbs' => $awbList]);
        exit;
    }

    // Marcăm AWB-urile ca printate
    $placeholders = implode(',', array_fill(0, count($awbList), '?'));
    $stmt = $pdo->prepare("UPDATE orders SET awb_printed_at = NOW() WHERE tracking_number IN ($placeholders) AND awb_printed_at IS NULL");
    $stmt->execute($awbList);

    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="AWB_' . date('Y-m-d_His') . '.pdf"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;

} catch (Exception $e) {
    crm_log('ERROR', 'get_awb_pdf failed', ['error' => $e->getMessage()]);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
