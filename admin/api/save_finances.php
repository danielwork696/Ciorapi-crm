<?php
require_once __DIR__ . '/../includes/admin_bootstrap.php';
admin_require_api_login();
admin_verify_csrf();
header('Content-Type: application/json');

$json = file_get_contents('php://input');
$data = json_decode($json, true);

if (!$data) {
    echo json_encode(['success' => false, 'message' => 'Lipsesc date']);
    exit;
}

try {
    if (isset($data['starting_capital_mdl'])) {
        $startingCapital = (float)$data['starting_capital_mdl'];
        $stmt = $pdo->prepare("UPDATE settings SET starting_capital_mdl = :cap WHERE id = 1");
        $stmt->execute([':cap' => $startingCapital]);
        echo json_encode(['success' => true]);
        exit;
    }

    if (isset($data['action']) && $data['action'] === 'add_expense') {
        $amount = (float)($data['amount_mdl'] ?? 0);
        $category = trim($data['category'] ?? 'Altele');
        $desc = trim($data['description'] ?? '');

        if ($amount <= 0) {
            echo json_encode(['success' => false, 'message' => 'Suma trebuie să fie mai mare de 0']);
            exit;
        }

        $stmt = $pdo->prepare("INSERT INTO expenses (amount_mdl, category, description) VALUES (:amt, :cat, :desc)");
        $stmt->execute([':amt' => $amount, ':cat' => $category, ':desc' => $desc]);
        echo json_encode(['success' => true]);
        exit;
    }

    if (isset($data['action']) && $data['action'] === 'delete_expense') {
        $id = (int)($data['expense_id'] ?? 0);
        if ($id <= 0) {
            echo json_encode(['success' => false, 'message' => 'ID incorect']);
            exit;
        }
        $stmt = $pdo->prepare("DELETE FROM expenses WHERE id = :id");
        $stmt->execute([':id' => $id]);
        echo json_encode(['success' => true]);
        exit;
    }

    echo json_encode(['success' => false, 'message' => 'Acțiune necunoscută']);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
