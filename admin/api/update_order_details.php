<?php
session_start();
header('Content-Type: application/json');

if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    http_response_code(403);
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

if (!$data || !isset($data['id'])) {
    echo json_encode(['success' => false, 'message' => 'Parametri incorecți']);
    exit;
}

try {
    // Build cart_json from individual SKU quantities if provided
    $cart_json = null;
    $total_pairs_from_cart = null;

    if (isset($data['cart'])) {
        $mapping = [
            'white_36_40' => ['Nike Albe', '36-40'],
            'white_41_45' => ['Nike Albe', '41-45'],
            'black_36_40' => ['Nike Negre', '36-40'],
            'black_41_45' => ['Nike Negre', '41-45']
        ];
        $cart_elements = [];
        $total_pairs_from_cart = 0;
        foreach ($mapping as $key => $details) {
            $qty = (int)($data['cart'][$key] ?? 0);
            $cart_elements[$key] = ['name' => $details[0], 'size' => $details[1], 'qty' => $qty];
            $total_pairs_from_cart += $qty;
        }
        $cart_json = json_encode($cart_elements, JSON_UNESCAPED_UNICODE);
    }

    // Use server-side recalculated pairs if cart was provided
    $total_pairs = ($total_pairs_from_cart !== null) ? $total_pairs_from_cart : (int)$data['total_pairs'];

    // Fetch old status for history
    $old = $pdo->prepare("SELECT status FROM orders WHERE id = :id");
    $old->execute([':id' => (int)$data['id']]);
    $old_status = $old->fetchColumn() ?: '';

    $new_status = $data['status'];

    // Stock check: warn if not enough stock when confirming
    $stock_warning = '';
    $was_sold = in_array($old_status, STATUSES_SOLD);
    if (!$was_sold && in_array($new_status, STATUSES_SOLD) && isset($data['cart'])) {
        $stock_rows = $pdo->query("SELECT sku, SUM(CASE WHEN type IN ('intrare','retur') THEN qty WHEN type IN ('vânzare','defect') THEN -qty ELSE 0 END) as net FROM stock_movements GROUP BY sku")->fetchAll(PDO::FETCH_ASSOC);
        $stock = [];
        foreach ($stock_rows as $sr) { $stock[$sr['sku']] = (int)$sr['net']; }
        foreach (SKU_LIST as $sku) {
            $need = (int)($data['cart'][$sku] ?? 0);
            $have = $stock[$sku] ?? 0;
            if ($need > 0 && $need > $have) {
                $stock_warning .= (SKU_NAMES[$sku] ?? $sku) . ": necesar $need, în stoc $have. ";
            }
        }
    }

    $sql = "UPDATE orders SET 
        name = :name, 
        phone = :phone, 
        city = :city, 
        address = :address, 
        total_pairs = :total_pairs, 
        total_due = :total_due, 
        delivery_fee = :delivery_fee, 
        status = :status,
        admin_comment = :admin_comment,
        source = :source,
        payment_status = :payment_status,
        courier = :courier,
        tracking_number = :tracking_number,
        delivery_cost_internal = :delivery_cost_internal";

    if ($cart_json !== null) {
        $sql .= ", cart_json = :cart_json";
    }

    // Track shipped_at / delivered_at timestamps automatically
    if ($new_status === 'Transmis curierului' && $old_status !== 'Transmis curierului') {
        $sql .= ", shipped_at = NOW()";
    }
    if ($new_status === 'Livrat' && $old_status !== 'Livrat') {
        $sql .= ", delivered_at = NOW(), payment_status = 'Plătit'";
    }

    $sql .= " WHERE id = :id";

    $stmt = $pdo->prepare($sql);

    $params = [
        ':name' => $data['name'],
        ':phone' => normalizePhone($data['phone']),
        ':city' => $data['city'] ?? '',
        ':address' => $data['address'],
        ':total_pairs' => $total_pairs,
        ':total_due' => (int)$data['total_due'],
        ':delivery_fee' => (int)$data['delivery_fee'],
        ':status' => $new_status,
        ':admin_comment' => $data['admin_comment'],
        ':source' => $data['source'] ?? '',
        ':payment_status' => $data['payment_status'] ?? 'Neplătit',
        ':courier' => $data['courier'] ?? '',
        ':tracking_number' => $data['tracking_number'] ?? '',
        ':delivery_cost_internal' => (float)($data['delivery_cost_internal'] ?? 0),
        ':id' => (int)$data['id']
    ];
    if ($cart_json !== null) {
        $params[':cart_json'] = $cart_json;
    }

    $stmt->execute($params);

    // Write order_history entry on status change
    if ($old_status !== $new_status) {
        $hist = $pdo->prepare("INSERT INTO order_history (order_id, old_status, new_status, comment) VALUES (:oid, :old, :new, :comment)");
        $hist->execute([
            ':oid'     => (int)$data['id'],
            ':old'     => $old_status,
            ':new'     => $new_status,
            ':comment' => $data['admin_comment'] ?? ''
        ]);

    }

    // ─── Reconcile stock movements for this order ─────────────────────────
    // On every save: delete old sale/return movements and recreate based on
    // current status + cart. Prevents duplicates when status flips
    // (e.g. Confirmat→Nou→Confirmat) and stays correct when cart changes.
    $order_id = (int)$data['id'];

    $cart_for_stock = [];
    if (isset($cart_elements)) {
        $cart_for_stock = $cart_elements;
    } else {
        $raw = $pdo->prepare("SELECT cart_json FROM orders WHERE id = ?");
        $raw->execute([$order_id]);
        $cart_for_stock = json_decode($raw->fetchColumn(), true) ?: [];
    }

    // Wipe old movements for this order, then recreate only what's needed
    $pdo->prepare("DELETE FROM stock_movements WHERE order_id = ? AND type IN ('vânzare', 'retur')")->execute([$order_id]);

    if (in_array($new_status, STATUSES_SOLD)) {
        // Order is sold — record stock decrease
        foreach (SKU_LIST as $sku) {
            $qty = (int)($cart_for_stock[$sku]['qty'] ?? 0);
            if ($qty > 0) {
                $pdo->prepare("INSERT INTO stock_movements (sku, qty, type, order_id) VALUES (?, ?, 'vânzare', ?)")->execute([$sku, $qty, $order_id]);
            }
        }
    }
    // If status is Nou, Anulat, Retur, Nerecuperat — no vânzare movements → stock restored

    // ─── Recalculate customer aggregates from orders ──────────────────────
    $normPhone = normalizePhone($data['phone']);
    $pdo->prepare("
        UPDATE customers SET
            total_orders = (SELECT COUNT(*) FROM orders WHERE phone = ?),
            total_pairs  = (SELECT COALESCE(SUM(total_pairs), 0) FROM orders WHERE phone = ?),
            total_spent  = (SELECT COALESCE(SUM(total_due), 0) FROM orders WHERE phone = ?),
            last_order_at = (SELECT MAX(created_at) FROM orders WHERE phone = ?)
        WHERE phone = ?
    ")->execute([$normPhone, $normPhone, $normPhone, $normPhone, $normPhone]);

    echo json_encode(['success' => true, 'total_pairs' => $total_pairs, 'stock_warning' => $stock_warning]);

} catch (Exception $e) {
    crm_log('ERROR', 'update_order_details failed', ['error' => $e->getMessage()]);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
