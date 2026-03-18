<?php
header('Content-Type: application/json');
session_start();

require_once __DIR__ . '/../includes/rate_limiter.php';
require_once __DIR__ . '/../db/config.php';
require_once __DIR__ . '/../admin/includes/constants.php';
require_once __DIR__ . '/../includes/logger.php';

// Rate limit: 5 orders per minute per IP
checkRateLimit('submit_ip_' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 5, 60);

try {

    // Read incoming JSON payload
    $json = file_get_contents('php://input');
    $data = json_decode($json, true);

    if (!$data) {
        throw new Exception("Date de comandă incorecte");
    }

    // CSRF validation
    $token = $data['csrf_token'] ?? '';
    if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
        throw new Exception("Cerere invalidă");
    }

    // Basic Validation
    if (empty($data['name']) || empty($data['phone']) || empty($data['address']) || empty($data['cart'])) {
        throw new Exception("Completați toate câmpurile obligatorii");
    }

    // Rate limit: 3 orders per hour per phone number
    checkRateLimit('submit_phone_' . preg_replace('/\D/', '', $data['phone']), 3, 3600);

    // ─── Server-side price recalculation (ignore client totals) ───────────────
    $total_pairs_server = 0;
    if (is_array($data['cart'])) {
        foreach ($data['cart'] as $item) {
            $total_pairs_server += max(0, (int)($item['qty'] ?? 0));
        }
    }
    if ($total_pairs_server < MIN_ORDER_PAIRS) {
        throw new Exception("Comanda minimă — " . MIN_ORDER_PAIRS . " perechi");
    }
    $totals       = calcOrderTotals($total_pairs_server);
    $delivery_fee = $totals['delivery'];
    $total_due    = $totals['total'];

    // Insert into DB
    $stmt = $pdo->prepare('INSERT INTO orders (name, phone, city, address, cart_json, total_pairs, total_due, delivery_fee, source) VALUES (:name, :phone, :city, :address, :cart_json, :total_pairs, :total_due, :delivery_fee, :source)');
    
    // Normalize phone before storage so it always matches customers.phone
    $stored_phone = normalizePhone($data['phone']);

    $stmt->execute([
        ':name'        => $data['name'],
        ':phone'       => $stored_phone,
        ':city'        => trim($data['city'] ?? ''),
        ':address'     => $data['address'],
        ':cart_json'   => json_encode($data['cart'], JSON_UNESCAPED_UNICODE),
        ':total_pairs' => $total_pairs_server,
        ':total_due'   => $total_due,
        ':delivery_fee'=> $delivery_fee,
        ':source'      => 'Site',
    ]);

    $orderId = $pdo->lastInsertId();

    // Upsert customer record (phone already normalized above as $stored_phone)
    $name = $data['name'];
    $city = trim($data['city'] ?? '');
    $pdo->prepare("INSERT IGNORE INTO customers (phone, name, city, total_orders, total_pairs, total_spent, last_order_at, created_at) VALUES (?, ?, ?, 0, 0, 0, NULL, NOW())")
        ->execute([$stored_phone, $name, $city]);
    $pdo->prepare("UPDATE customers SET name = IF(LENGTH(?) > 0, ?, name), city = IF(LENGTH(?) > 0, ?, city), total_orders = total_orders + 1, total_pairs = total_pairs + ?, total_spent = total_spent + ?, last_order_at = NOW() WHERE phone = ?")
        ->execute([$name, $name, $city, $city, $total_pairs_server, $total_due, $stored_phone]);

    // -- TELEGRAM INTEGRATION --
    $tg_settings = $pdo->query("SELECT telegram_token, telegram_chat_id FROM settings WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    $TELEGRAM_TOKEN   = $tg_settings['telegram_token'] ?? '';
    $TELEGRAM_CHAT_ID = $tg_settings['telegram_chat_id'] ?? '';

    if (!empty($TELEGRAM_TOKEN) && !empty($TELEGRAM_CHAT_ID)) {
        
        $cartText = "";
        foreach ($data['cart'] as $item) {
            if ($item['qty'] > 0) {
                $cartText .= "   ▪️ {$item['name']} ({$item['size']}) x{$item['qty']} buc.\n";
            }
        }

        $message = "🔔 <b>Comandă nouă #{$orderId}</b>\n\n"
                 . "👤 <b>Nume:</b> {$data['name']}\n"
                 . "📞 <b>Telefon:</b> {$data['phone']}\n"
                 . "🏙 <b>Oraș:</b> " . (!empty($data['city']) ? $data['city'] : '—') . "\n"
                 . "📍 <b>Adresa:</b> {$data['address']}\n\n"
                 . "📦 <b>Coș ({$total_pairs_server} per.):</b>\n{$cartText}\n"
                 . "🚚 <b>Livrare:</b> " . ($delivery_fee > 0 ? "{$delivery_fee} Lei" : "Gratuit") . "\n"
                 . "💰 <b>De plată:</b> {$total_due} Lei";

        $telegramUrl = "https://api.telegram.org/bot{$TELEGRAM_TOKEN}/sendMessage";
        
        $telegramData = [
            'chat_id' => $TELEGRAM_CHAT_ID,
            'text' => $message,
            'parse_mode' => 'HTML'
        ];
        
        $options = [
            'http' => [
                'method'  => 'POST',
                'header'  => "Content-Type:application/x-www-form-urlencoded\r\n",
                'content' => http_build_query($telegramData)
            ]
        ];
        
        $context  = stream_context_create($options);
        // Suppress errors during file_get_contents so frontend still succeeds if TG fails
        @file_get_contents($telegramUrl, false, $context);
    }

    // Rotate CSRF token after successful submission
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    echo json_encode(['success' => true, 'order_id' => $orderId, 'new_csrf' => $_SESSION['csrf_token']]);

} catch (Exception $e) {
    crm_log('ERROR', 'submit_order failed', ['error' => $e->getMessage(), 'ip' => $_SERVER['REMOTE_ADDR'] ?? '']);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
