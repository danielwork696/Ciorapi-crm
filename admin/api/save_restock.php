<?php
session_start();
header('Content-Type: application/json');

if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    echo json_encode(['success' => false, 'message' => 'Neautorizat']);
    exit;
}

require_once __DIR__ . '/../../db/config.php';
require_once __DIR__ . '/../../includes/logger.php';
require_once __DIR__ . '/../includes/admin_bootstrap.php';
admin_verify_csrf();

$json = file_get_contents('php://input');
$data = json_decode($json, true);

if (!$data) {
    echo json_encode(['success' => false, 'message' => 'Lipsesc date']);
    exit;
}

try {
    $action = $data['action'] ?? 'create';

    // ── DELETE ──────────────────────────────────────────────────────────
    if ($action === 'delete') {
        $id = (int)($data['restock_id'] ?? 0);
        if (!$id) { echo json_encode(['success' => false, 'message' => 'Lipsește ID']); exit; }
        $pdo->beginTransaction();
        $pdo->prepare("DELETE FROM stock_movements WHERE restock_id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM restocks WHERE id = ?")->execute([$id]);
        $pdo->commit();
        echo json_encode(['success' => true]);
        exit;
    }

    $w36 = (int)($data['white_36_40'] ?? 0);
    $w41 = (int)($data['white_41_45'] ?? 0);
    $b36 = (int)($data['black_36_40'] ?? 0);
    $b41 = (int)($data['black_41_45'] ?? 0);
    $comment = trim($data['comment'] ?? '');
    
    $usd_to_mdl = (float)($data['usd_to_mdl'] ?? 0);
    $cost_usd = (float)($data['cost_per_pair_usd'] ?? 0);
    $delivery_mdl = (float)($data['delivery_total_mdl'] ?? 0);

    // ── UPDATE ──────────────────────────────────────────────────────────
    if ($action === 'update' && !empty($data['restock_id'])) {
        $id = (int)$data['restock_id'];
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("UPDATE restocks SET white_36_40=:w36, white_41_45=:w41, black_36_40=:b36, black_41_45=:b41, comment=:comment, usd_to_mdl=:usd_mdl, cost_per_pair_usd=:cost_usd, delivery_total_mdl=:dev_mdl WHERE id=:id");
        $stmt->execute([':w36'=>$w36, ':w41'=>$w41, ':b36'=>$b36, ':b41'=>$b41, ':comment'=>$comment, ':usd_mdl'=>$usd_to_mdl, ':cost_usd'=>$cost_usd, ':dev_mdl'=>$delivery_mdl, ':id'=>$id]);

        // Rebuild stock_movements for this restock
        $pdo->prepare("DELETE FROM stock_movements WHERE restock_id = ?")->execute([$id]);
        $skus = ['white_36_40'=>$w36, 'white_41_45'=>$w41, 'black_36_40'=>$b36, 'black_41_45'=>$b41];
        foreach ($skus as $sku => $qty) {
            if ($qty > 0) {
                $pdo->prepare("INSERT INTO stock_movements (sku, qty, type, restock_id, comment) VALUES (?, ?, 'intrare', ?, ?)")
                    ->execute([$sku, $qty, $id, $comment]);
            }
        }
        $pdo->commit();
        echo json_encode(['success' => true]);
        exit;
    }

    // ── CREATE (default) ────────────────────────────────────────────────

    $stmt = $pdo->prepare("
        INSERT INTO restocks (white_36_40, white_41_45, black_36_40, black_41_45, comment, usd_to_mdl, cost_per_pair_usd, delivery_total_mdl) 
        VALUES (:w36, :w41, :b36, :b41, :comment, :usd_mdl, :cost_usd, :dev_mdl)
    ");
    
    $stmt->execute([
        ':w36' => $w36,
        ':w41' => $w41,
        ':b36' => $b36,
        ':b41' => $b41,
        ':comment' => $comment,
        ':usd_mdl' => $usd_to_mdl,
        ':cost_usd' => $cost_usd,
        ':dev_mdl' => $delivery_mdl
    ]);

    $restock_id = $pdo->lastInsertId();

    // Log stock movements for each SKU
    $skus = ['white_36_40' => $w36, 'white_41_45' => $w41, 'black_36_40' => $b36, 'black_41_45' => $b41];
    foreach ($skus as $sku => $qty) {
        if ($qty > 0) {
            $pdo->prepare("INSERT INTO stock_movements (sku, qty, type, restock_id, comment) VALUES (?, ?, 'intrare', ?, ?)")
                ->execute([$sku, $qty, $restock_id, $comment]);
        }
    }

    echo json_encode(['success' => true]);

} catch (Exception $e) {
    crm_log('ERROR', 'save_restock failed', ['error' => $e->getMessage()]);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
