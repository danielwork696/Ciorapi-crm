<?php
/**
 * Bot Order Submission API
 *
 * Accepts orders from the Facebook/Instagram extractor bot.
 * Auth: X-Bot-Key header must match settings.bot_api_key
 *
 * POST /api/bot_submit_order.php
 * Body (JSON):
 * {
 *   "name": "Ion Popescu",
 *   "phone": "069123456",
 *   "city": "Chișinău",
 *   "address": "str. Ștefan cel Mare 1",
 *   "items": [
 *     {"brand": "Nike", "color": "alb", "size": "41-45", "pairs": 3},
 *     {"brand": "Nike", "color": "negru", "size": "41-45", "pairs": 3}
 *   ],
 *   "total_pairs": 6,
 *   "total_price": 280,
 *   "source": "Facebook Messenger",
 *   "notes": "AUTO-EXTRACT | ..."
 * }
 */
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/rate_limiter.php';
require_once __DIR__ . '/../db/config.php';
require_once __DIR__ . '/../admin/includes/constants.php';
require_once __DIR__ . '/../includes/logger.php';

// Rate limit: 30 requests per minute per IP (bot sends in batches)
checkRateLimit('bot_ip_' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 30, 60);

// ── Auth via API key ──────────────────────────────────────────────────────────
$apiKey = $_SERVER['HTTP_X_BOT_KEY'] ?? '';
if (empty($apiKey) || strlen($apiKey) < 10) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Missing API key']);
    exit;
}

$storedKey = $pdo->query("SELECT bot_api_key FROM settings WHERE id = 1")->fetchColumn();
if (empty($storedKey) || !hash_equals($storedKey, $apiKey)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Invalid API key']);
    exit;
}

// ── Parse JSON body ───────────────────────────────────────────────────────────
$json = file_get_contents('php://input');
$data = json_decode($json, true);
if (!$data) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid JSON']);
    exit;
}

try {
    $name    = trim($data['name'] ?? '');
    $phone   = trim($data['phone'] ?? '');
    $city    = trim($data['city'] ?? '');
    $address = trim($data['address'] ?? '');
    $items   = $data['items'] ?? [];
    $source  = trim($data['source'] ?? '');
    $notes   = trim($data['notes'] ?? '');
    $convId  = trim($data['conversation_id'] ?? '');

    // ── Map source to ORDER_SOURCES values ────────────────────────────────────
    $sourceLower = strtolower($source);
    if (str_contains($sourceLower, 'instagram')) {
        $source = 'Instagram';
    } elseif (str_contains($sourceLower, 'facebook') || str_contains($sourceLower, 'messenger')) {
        $source = 'Facebook';
    } elseif (str_contains($sourceLower, 'telegram')) {
        $source = 'Telegram';
    } elseif (str_contains($sourceLower, 'tiktok')) {
        $source = 'TikTok';
    }

    // ── Auto-set delivery_cost_internal based on city ─────────────────────────
    $city45 = ['Chisinau oras (mun. Chisinau)', 'Durlesti oras (mun. Chisinau)'];
    $deliveryCostInternal = in_array($city, $city45) ? 45.0 : 60.0;

    if (empty($name) || empty($phone)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'name and phone are required']);
        exit;
    }

    $normPhone = normalizePhone($phone);

    // ── Begin transaction for atomic dedup + insert ──────────────────────────
    $pdo->beginTransaction();

    // ── DEDUP Level 1: check conversation_id ──────────────────────────────────
    if (!empty($convId)) {
        $existStmt = $pdo->prepare("SELECT id FROM orders WHERE bot_conversation_id = ? FOR UPDATE");
        $existStmt->execute([$convId]);
        $existingId = $existStmt->fetchColumn();
        if ($existingId) {
            $pdo->rollBack();
            echo json_encode(['success' => false, 'duplicate' => true, 'existing_order_id' => (int)$existingId,
                              'message' => 'Order with this conversation_id already exists']);
            exit;
        }
    }

    // ── Map AI items → CRM cart_json (4 SKU buckets) ──────────────────────────
    $cart = [
        'white_36_40' => ['name' => 'Nike Albe',  'size' => '36-40', 'qty' => 0],
        'white_41_45' => ['name' => 'Nike Albe',  'size' => '41-45', 'qty' => 0],
        'black_36_40' => ['name' => 'Nike Negre', 'size' => '36-40', 'qty' => 0],
        'black_41_45' => ['name' => 'Nike Negre', 'size' => '41-45', 'qty' => 0],
    ];

    foreach ($items as $item) {
        $color = strtolower(trim($item['color'] ?? ''));
        $size  = trim($item['size'] ?? '');
        $pairs = max(0, (int)($item['pairs'] ?? 0));

        // Map color
        if (in_array($color, ['alb', 'albe', 'white', 'albi'])) {
            $colorKey = 'white';
        } elseif (in_array($color, ['negru', 'negre', 'black', 'negri'])) {
            $colorKey = 'black';
        } elseif (in_array($color, ['sur', 'gri', 'grey', 'gray'])) {
            // Adidas grey → map to black bucket (closest)
            $colorKey = 'black';
        } else {
            $colorKey = 'white'; // default
        }

        // Map size
        if (preg_match('/3[6-9]|40/', $size)) {
            $sizeKey = '36_40';
        } elseif (preg_match('/4[1-5]/', $size)) {
            $sizeKey = '41_45';
        } else {
            $sizeKey = '41_45'; // default
        }

        $sku = $colorKey . '_' . $sizeKey;
        if (isset($cart[$sku])) {
            $cart[$sku]['qty'] += $pairs;
        }
    }

    // ── Calculate totals server-side ──────────────────────────────────────────
    $totalPairs = 0;
    foreach ($cart as $item) {
        $totalPairs += $item['qty'];
    }

    if ($totalPairs <= 0) {
        // If AI didn't parse items but gave total_pairs/total_price, use raw values
        $totalPairs = max(0, (int)($data['total_pairs'] ?? 0));
    }

    if ($totalPairs <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'No items in order']);
        exit;
    }

    $totals      = calcOrderTotals($totalPairs);
    $deliveryFee = $totals['delivery'];
    $totalDue    = $totals['total'];

    // If bot sent a different price (operator quoted custom), keep it if reasonable
    $botPrice = (int)($data['total_price'] ?? 0);
    if ($botPrice > 0 && abs($botPrice - $totalDue) > 5) {
        // Operator quoted a custom price — use it, but still use our delivery logic
        $totalDue = $botPrice;
    }

    $cartJson   = json_encode($cart, JSON_UNESCAPED_UNICODE);

    // ── DEDUP Level 2: same phone + same cart_json within 6 hours ─────────────
    $dupStmt = $pdo->prepare("
        SELECT id FROM orders
        WHERE phone = ? AND cart_json = ? AND created_at > DATE_SUB(NOW(), INTERVAL 6 HOUR)
        LIMIT 1
        FOR UPDATE
    ");
    $dupStmt->execute([$normPhone, $cartJson]);
    $dupId = $dupStmt->fetchColumn();
    if ($dupId) {
        $pdo->rollBack();
        echo json_encode(['success' => false, 'duplicate' => true, 'existing_order_id' => (int)$dupId,
                          'message' => 'Duplicate: same phone + cart within 6h']);
        exit;
    }

    // ── Insert order ──────────────────────────────────────────────────────────
    $stmt = $pdo->prepare("
        INSERT INTO orders (name, phone, city, address, cart_json, total_pairs, total_due, delivery_fee, delivery_cost_internal, source, admin_comment, status, bot_conversation_id)
        VALUES (:name, :phone, :city, :address, :cart, :pairs, :due, :delivery, :delivery_internal, :source, :comment, 'Nou', :conv_id)
    ");
    $stmt->execute([
        ':name'              => $name,
        ':phone'             => $normPhone,
        ':city'              => $city,
        ':address'           => $address,
        ':cart'              => $cartJson,
        ':pairs'             => $totalPairs,
        ':due'               => $totalDue,
        ':delivery'          => $deliveryFee,
        ':delivery_internal' => $deliveryCostInternal,
        ':source'            => $source,
        ':comment'           => $notes,
        ':conv_id'           => $convId ?: null,
    ]);
    $orderId = $pdo->lastInsertId();

    // ── Upsert customer ───────────────────────────────────────────────────────
    $pdo->prepare("INSERT IGNORE INTO customers (phone, name, city, total_orders, total_pairs, total_spent, last_order_at, created_at) VALUES (?, ?, ?, 0, 0, 0, NULL, NOW())")
        ->execute([$normPhone, $name, $city]);
    $pdo->prepare("
        UPDATE customers SET
            name = IF(LENGTH(?) > 0, ?, name),
            city = IF(LENGTH(?) > 0, ?, city),
            total_orders = (SELECT COUNT(*) FROM orders WHERE phone = ?),
            total_pairs  = (SELECT COALESCE(SUM(total_pairs), 0) FROM orders WHERE phone = ?),
            total_spent  = (SELECT COALESCE(SUM(total_due), 0) FROM orders WHERE phone = ?),
            last_order_at = (SELECT MAX(created_at) FROM orders WHERE phone = ?)
        WHERE phone = ?
    ")->execute([$name, $name, $city, $city, $normPhone, $normPhone, $normPhone, $normPhone, $normPhone]);

    $pdo->commit();

    // ── Telegram notification (after commit — don't notify about rolled-back orders) ──
    $tg = $pdo->query("SELECT telegram_token, telegram_chat_id FROM settings WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    if (!empty($tg['telegram_token']) && !empty($tg['telegram_chat_id'])) {
        $cartText = "";
        foreach ($cart as $sku => $item) {
            if ($item['qty'] > 0) {
                $cartText .= "   ▪️ {$item['name']} ({$item['size']}) x{$item['qty']}\n";
            }
        }
        $message = "🤖 <b>Comandă nouă #{$orderId}</b> (auto-extract)\n\n"
                 . "👤 <b>Nume:</b> {$name}\n"
                 . "📞 <b>Telefon:</b> {$phone}\n"
                 . "🏙 <b>Oraș:</b> " . ($city ?: '—') . "\n"
                 . "📍 <b>Adresa:</b> " . ($address ?: '—') . "\n\n"
                 . "📦 <b>Coș ({$totalPairs} per.):</b>\n{$cartText}\n"
                 . "🚚 <b>Livrare:</b> " . ($deliveryFee > 0 ? "{$deliveryFee} Lei" : "Gratuit") . "\n"
                 . "💰 <b>De plată:</b> {$totalDue} Lei\n"
                 . "📱 <b>Sursa:</b> {$source}";

        $tgUrl = "https://api.telegram.org/bot{$tg['telegram_token']}/sendMessage";
        $opts  = ['http' => [
            'method'  => 'POST',
            'header'  => "Content-Type:application/x-www-form-urlencoded\r\n",
            'content' => http_build_query(['chat_id' => $tg['telegram_chat_id'], 'text' => $message, 'parse_mode' => 'HTML']),
        ]];
        @file_get_contents($tgUrl, false, stream_context_create($opts));
    }

    echo json_encode(['success' => true, 'order_id' => (int)$orderId]);

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    crm_log('ERROR', 'bot_submit_order failed', ['error' => $e->getMessage(), 'ip' => $_SERVER['REMOTE_ADDR'] ?? '']);
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
