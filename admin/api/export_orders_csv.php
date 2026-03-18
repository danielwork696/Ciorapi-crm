<?php
require_once __DIR__ . '/../includes/admin_bootstrap.php';
admin_require_api_login();
require_once __DIR__ . '/../includes/constants.php';

// CSRF check via GET parameter (file download can't use POST easily)
$csrf = $_GET['csrf'] ?? '';
if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $csrf)) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'CSRF token invalid']);
    exit;
}

// Optional filters (same as index.php)
$status = $_GET['status'] ?? '';
$source = $_GET['source'] ?? '';
$search = trim($_GET['search'] ?? '');

$where  = [];
$params = [];
if ($status !== '') { $where[] = 'status = ?'; $params[] = $status; }
if ($source !== '') { $where[] = 'source = ?'; $params[] = $source; }
if ($search !== '') { $where[] = '(name LIKE ? OR phone LIKE ? OR CAST(id AS CHAR) LIKE ?)'; $like = '%' . $search . '%'; $params[] = $like; $params[] = $like; $params[] = $like; }
$where_sql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$stmt = $pdo->prepare("SELECT id, created_at, name, phone, city, address, total_pairs, delivery_fee, delivery_cost_internal, total_due, status, source, payment_status, courier, tracking_number, admin_comment, cart_json FROM orders {$where_sql} ORDER BY created_at DESC");
$stmt->execute($params);
$orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

$filename = 'orders_' . date('Ymd_Hi') . '.csv';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
// UTF-8 BOM for Excel
echo "\xEF\xBB\xBF";

$out = fopen('php://output', 'w');
fputcsv($out, ['#', 'Data', 'Nume', 'Telefon', 'Oraș', 'Adresă', 'Per.', 'Livrare', 'Cost livrare intern', 'Total', 'Status', 'Sursă', 'Plată', 'Curier', 'AWB', 'Comentariu', 'Conținut comandă'], ';');

foreach ($orders as $o) {
    // Decode cart summary
    $cart_summary = '';
    if ($o['cart_json']) {
        $cart = json_decode($o['cart_json'], true);
        if (is_array($cart)) {
            $parts = [];
            foreach ($cart as $sku => $item) {
                $qty = (int)($item['qty'] ?? 0);
                if ($qty > 0) {
                    $name = SKU_NAMES[$sku] ?? ($item['name'] ?? $sku);
                    $parts[] = $name . ' x' . $qty;
                }
            }
            $cart_summary = implode('; ', $parts);
        }
    }
    fputcsv($out, [
        $o['id'],
        $o['created_at'] ? date('d.m.Y H:i', strtotime($o['created_at'])) : '',
        $o['name'],
        $o['phone'],
        $o['city'],
        $o['address'],
        $o['total_pairs'],
        $o['delivery_fee'],
        $o['delivery_cost_internal'],
        $o['total_due'],
        $o['status'],
        $o['source'],
        $o['payment_status'],
        $o['courier'],
        $o['tracking_number'],
        $o['admin_comment'],
        $cart_summary,
    ], ';');
}
fclose($out);
