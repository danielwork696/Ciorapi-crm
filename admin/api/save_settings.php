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

if (!$data) {
    echo json_encode(['success' => false, 'message' => 'Lipsesc date']);
    exit;
}

try {
    $action = $data['action'] ?? 'save_general';

    // ═══ Change password ═══════════════════════════════════════════════
    if ($action === 'change_password') {
        $current = $data['current_password'] ?? '';
        $new     = $data['new_password'] ?? '';
        if (strlen($new) < 4) {
            echo json_encode(['success' => false, 'message' => 'Lungime min. 4 caractere']);
            exit;
        }
        $row = $pdo->query("SELECT admin_password FROM settings WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
        if (!$row || !password_verify($current, $row['admin_password'])) {
            echo json_encode(['success' => false, 'message' => 'Parola curentă incorectă']);
            exit;
        }
        $hash = password_hash($new, PASSWORD_BCRYPT);
        $pdo->prepare("UPDATE settings SET admin_password = ?, password_changed = 1 WHERE id = 1")->execute([$hash]);
        echo json_encode(['success' => true]);
        exit;
    }

    // ═══ Test Telegram ═════════════════════════════════════════════════
    if ($action === 'test_telegram') {
        $token  = trim((string)($data['telegram_token'] ?? ''));
        $chatId = trim((string)($data['telegram_chat_id'] ?? ''));
        if (!$token || !$chatId) {
            echo json_encode(['success' => false, 'message' => 'Token sau Chat ID gol']);
            exit;
        }
        $text = "✅ Mesaj de test de la Socks CRM\n🕐 " . date('d.m.Y H:i:s');
        $url  = "https://api.telegram.org/bot{$token}/sendMessage";
        $ch   = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query(['chat_id' => $chatId, 'text' => $text, 'parse_mode' => 'HTML']),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
        ]);
        $resp = curl_exec($ch);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($err) {
            echo json_encode(['success' => false, 'message' => 'Curl: ' . $err]);
            exit;
        }
        $result = json_decode($resp, true);
        if (!empty($result['ok'])) {
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false, 'message' => $result['description'] ?? 'Eroare Telegram']);
        }
        exit;
    }

    // ═══ Delete monthly setting ════════════════════════════════════════
    if ($action === 'delete_monthly') {
        $monthId = $data['month_id'] ?? '';
        if ($monthId) {
            $pdo->prepare("DELETE FROM monthly_settings WHERE month_id = ?")->execute([$monthId]);
        }
        echo json_encode(['success' => true]);
        exit;
    }

    // ═══ Save general settings ═════════════════════════════════════════
    $usd_to_mdl          = (float)($data['usd_to_mdl'] ?? 17.50);
    $cost_ciorap         = (float)($data['cost_ciorap'] ?? 1.05);
    $starting_capital    = (float)($data['starting_capital_mdl'] ?? 0);
    $telegram_token      = trim((string)($data['telegram_token'] ?? ''));
    $telegram_chat_id    = trim((string)($data['telegram_chat_id'] ?? ''));

    // MUVI Courier
    $muvi_username    = trim((string)($data['muvi_username'] ?? ''));
    $muvi_password    = trim((string)($data['muvi_password'] ?? ''));
    $muvi_branch_code = trim((string)($data['muvi_branch_code'] ?? ''));
    $muvi_contact_code= trim((string)($data['muvi_contact_code'] ?? ''));
    $muvi_awb_prefix  = trim((string)($data['muvi_awb_prefix'] ?? ''));

    // Bot extractor API key
    $bot_api_key      = trim((string)($data['bot_api_key'] ?? ''));

    // Facebook Ads
    $fb_access_token  = trim((string)($data['fb_access_token'] ?? ''));
    $fb_ad_account_id = trim((string)($data['fb_ad_account_id'] ?? ''));

    // Pricing JSON
    $pricing_json = null;
    if (isset($data['pricing'])) {
        $pricing_json = json_encode($data['pricing'], JSON_UNESCAPED_UNICODE);
    }

    $sql = "UPDATE settings SET usd_to_mdl = :usd, cost_ciorap = :cost, starting_capital_mdl = :cap, telegram_token = :tg_token, telegram_chat_id = :tg_chat, muvi_username = :mu, muvi_password = :mp, muvi_branch_code = :mb, muvi_contact_code = :mc, muvi_awb_prefix = :mx";
    $params = [
        ':usd'      => $usd_to_mdl,
        ':cost'     => $cost_ciorap,
        ':cap'      => $starting_capital,
        ':tg_token' => $telegram_token,
        ':tg_chat'  => $telegram_chat_id,
        ':mu'       => $muvi_username,
        ':mp'       => $muvi_password,
        ':mb'       => $muvi_branch_code,
        ':mc'       => $muvi_contact_code,
        ':mx'       => $muvi_awb_prefix
    ];
    // bot_api_key — only if column exists (migration may not have run yet)
    try {
        $pdo->query("SELECT bot_api_key FROM settings WHERE id = 1");
        $sql .= ", bot_api_key = :botkey";
        $params[':botkey'] = $bot_api_key;
    } catch (PDOException $e) {}

    // Facebook Ads columns
    try {
        $pdo->query("SELECT fb_access_token FROM settings WHERE id = 1");
        $sql .= ", fb_access_token = :fb_token, fb_ad_account_id = :fb_account";
        $params[':fb_token'] = $fb_access_token;
        $params[':fb_account'] = $fb_ad_account_id;
    } catch (PDOException $e) {}
    if ($pricing_json !== null) {
        $sql .= ", pricing_json = :pricing";
        $params[':pricing'] = $pricing_json;
    }
    $sql .= " WHERE id = 1";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    // Save monthly settings (batch upsert)
    if (isset($data['monthly']) && is_array($data['monthly'])) {
        foreach ($data['monthly'] as $m) {
            $pdo->prepare("INSERT INTO monthly_settings (month_id, usd_to_mdl, cost_ciorap) VALUES (:mid, :usd, :cost) ON DUPLICATE KEY UPDATE usd_to_mdl = VALUES(usd_to_mdl), cost_ciorap = VALUES(cost_ciorap)")
                ->execute([':mid' => $m['month_id'], ':usd' => (float)$m['usd_to_mdl'], ':cost' => (float)$m['cost_ciorap']]);
        }
    }

    echo json_encode(['success' => true]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
