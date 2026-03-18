<?php
/**
 * api/sync_fb_ads.php
 * 
 * Sincronizare cheltuieli Facebook Ads (Meta Ads API v20.0).
 * 
 * Acțiuni:
 *   - test:      Verifică conexiunea la Facebook API
 *   - sync_day:  Sincronizează cheltuielile pentru o zi specifică
 *   - sync_range: Sincronizează o perioadă (max 31 zile)
 */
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

$action = $data['action'] ?? '';

// ─── Load FB credentials (from request or DB) ─────────────────────────────
function getFbCredentials($pdo, $data) {
    // Prefer request data (for test from settings page)
    $token   = trim($data['fb_token'] ?? '');
    $account = trim($data['fb_account'] ?? '');
    
    // Fallback to DB
    if (!$token || !$account) {
        try {
            $row = $pdo->query("SELECT fb_access_token, fb_ad_account_id FROM settings WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                if (!$token)   $token   = trim($row['fb_access_token'] ?? '');
                if (!$account) $account = trim($row['fb_ad_account_id'] ?? '');
            }
        } catch (PDOException $e) {}
    }
    
    // Ensure account has act_ prefix
    if ($account && !str_starts_with($account, 'act_')) {
        $account = 'act_' . $account;
    }
    
    return ['token' => $token, 'account' => $account];
}

// ─── Facebook API helper ───────────────────────────────────────────────────
function fbApiGet($url, $token, $timeout = 15) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER     => ["Authorization: Bearer {$token}"],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    
    if ($err) {
        return ['error' => "cURL: {$err}"];
    }
    
    $json = json_decode($resp, true);
    if ($code !== 200) {
        $msg = $json['error']['message'] ?? "HTTP {$code}";
        return ['error' => $msg];
    }
    
    return $json;
}

define('FB_API_VERSION', 'v20.0');

try {
    // ═══ TEST CONNECTION ═══════════════════════════════════════════════
    if ($action === 'test') {
        $creds = getFbCredentials($pdo, $data);
        if (!$creds['token'] || !$creds['account']) {
            echo json_encode(['success' => false, 'message' => 'Token sau Account ID lipsesc']);
            exit;
        }
        
        // Fetch account name
        $url = "https://graph.facebook.com/" . FB_API_VERSION . "/{$creds['account']}?fields=name,account_status,currency";
        $result = fbApiGet($url, $creds['token']);
        
        if (isset($result['error'])) {
            echo json_encode(['success' => false, 'message' => $result['error']]);
            exit;
        }
        
        echo json_encode([
            'success' => true,
            'account_name' => $result['name'] ?? $creds['account'],
            'currency' => $result['currency'] ?? 'USD',
            'account_status' => $result['account_status'] ?? null,
        ]);
        exit;
    }
    
    // ═══ SYNC ONE DAY ══════════════════════════════════════════════════
    if ($action === 'sync_day') {
        $dateStr = $data['date'] ?? '';
        if (!$dateStr || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStr)) {
            echo json_encode(['success' => false, 'message' => 'Format dată invalid (YYYY-MM-DD)']);
            exit;
        }
        
        // Don't allow future dates
        if ($dateStr > date('Y-m-d')) {
            echo json_encode(['success' => false, 'message' => 'Nu se poate sincroniza pentru date viitoare']);
            exit;
        }
        
        $creds = getFbCredentials($pdo, $data);
        if (!$creds['token'] || !$creds['account']) {
            echo json_encode(['success' => false, 'message' => 'Configurați Token și Account ID în Setări']);
            exit;
        }
        
        $spend = fetchDaySpend($creds['token'], $creds['account'], $dateStr);
        
        if (isset($spend['error'])) {
            echo json_encode(['success' => false, 'message' => $spend['error']]);
            exit;
        }
        
        $amount = $spend['total'];
        
        // Save to analytics table
        saveAdsSpend($pdo, $dateStr, $amount);
        
        echo json_encode([
            'success' => true,
            'date' => $dateStr,
            'spend' => round($amount, 2),
            'campaigns' => $spend['campaigns'] ?? [],
        ]);
        exit;
    }
    
    // ═══ SYNC DATE RANGE ═══════════════════════════════════════════════
    if ($action === 'sync_range') {
        $dateFrom = $data['date_from'] ?? '';
        $dateTo   = $data['date_to'] ?? '';
        
        if (!$dateFrom || !$dateTo) {
            echo json_encode(['success' => false, 'message' => 'Specificați intervalul de date']);
            exit;
        }
        if ($dateFrom > $dateTo) {
            echo json_encode(['success' => false, 'message' => 'Data de start trebuie să fie înainte de data de sfârșit']);
            exit;
        }
        
        // Limit to 31 days
        $d1 = new DateTime($dateFrom);
        $d2 = new DateTime($dateTo);
        if ($d2->diff($d1)->days > 31) {
            echo json_encode(['success' => false, 'message' => 'Maxim 31 zile per sincronizare']);
            exit;
        }
        
        // Cap to today
        $today = date('Y-m-d');
        if ($dateTo > $today) $dateTo = $today;
        
        $creds = getFbCredentials($pdo, $data);
        if (!$creds['token'] || !$creds['account']) {
            echo json_encode(['success' => false, 'message' => 'Configurați Token și Account ID în Setări']);
            exit;
        }
        
        // Fetch spend for entire range with daily breakdown
        $spendData = fetchRangeSpend($creds['token'], $creds['account'], $dateFrom, $dateTo);
        
        if (isset($spendData['error'])) {
            echo json_encode(['success' => false, 'message' => $spendData['error']]);
            exit;
        }
        
        // Save each day
        $results = [];
        $totalSpend = 0;
        foreach ($spendData as $dateStr => $amount) {
            saveAdsSpend($pdo, $dateStr, $amount);
            $results[$dateStr] = round($amount, 2);
            $totalSpend += $amount;
        }
        
        echo json_encode([
            'success' => true,
            'days_synced' => count($results),
            'total_spend' => round($totalSpend, 2),
            'details' => $results,
        ]);
        exit;
    }
    
    echo json_encode(['success' => false, 'message' => 'Acțiune necunoscută: ' . $action]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}


// ═══════════════════════════════════════════════════════════════════
// HELPER FUNCTIONS
// ═══════════════════════════════════════════════════════════════════

/**
 * Fetch total ad spend for a single day
 */
function fetchDaySpend($token, $account, $dateStr) {
    $timeRange = json_encode(['since' => $dateStr, 'until' => $dateStr]);
    $url = "https://graph.facebook.com/" . FB_API_VERSION . "/{$account}/insights"
         . "?fields=campaign_name,spend"
         . "&level=campaign"
         . "&time_increment=1"
         . "&time_range=" . urlencode($timeRange)
         . "&limit=500";
    
    $total = 0;
    $campaigns = [];
    
    while ($url) {
        $result = fbApiGet($url, $token, 30);
        
        if (isset($result['error'])) {
            return ['error' => $result['error']];
        }
        
        foreach ($result['data'] ?? [] as $row) {
            $spend = (float)($row['spend'] ?? 0);
            $name  = $row['campaign_name'] ?? 'Unknown';
            // Doar campaniile cu "ciorapi" în nume
            if (stripos($name, 'ciorapi') === false) continue;
            $total += $spend;
            if ($spend > 0) {
                $campaigns[] = ['name' => $name, 'spend' => round($spend, 2)];
            }
        }
        
        $url = $result['paging']['next'] ?? null;
    }
    
    return ['total' => $total, 'campaigns' => $campaigns];
}

/**
 * Fetch daily ad spend for a date range
 * Returns: ['2026-03-15' => 45.23, '2026-03-16' => 12.50, ...]
 */
function fetchRangeSpend($token, $account, $dateFrom, $dateTo) {
    $timeRange = json_encode(['since' => $dateFrom, 'until' => $dateTo]);
    $url = "https://graph.facebook.com/" . FB_API_VERSION . "/{$account}/insights"
         . "?fields=campaign_name,spend"
         . "&level=campaign"
         . "&time_increment=1"
         . "&time_range=" . urlencode($timeRange)
         . "&limit=500";
    
    $daily = [];
    
    while ($url) {
        $result = fbApiGet($url, $token, 30);
        
        if (isset($result['error'])) {
            return ['error' => $result['error']];
        }
        
        foreach ($result['data'] ?? [] as $row) {
            $name  = $row['campaign_name'] ?? '';
            // Doar campaniile cu "ciorapi" în nume
            if (stripos($name, 'ciorapi') === false) continue;
            $spend = (float)($row['spend'] ?? 0);
            $date  = $row['date_start'] ?? '';
            if ($date && $spend > 0) {
                $daily[$date] = ($daily[$date] ?? 0) + $spend;
            }
        }
        
        $url = $result['paging']['next'] ?? null;
    }
    
    return $daily;
}

/**
 * Save ads_spend to analytics table (upsert)
 */
function saveAdsSpend($pdo, $dateStr, $amount) {
    $amount = round($amount, 2);
    
    // UPSERT — update only ads_spend, preserve retur
    $stmt = $pdo->prepare("
        INSERT INTO analytics (date_id, ads_spend, retur) 
        VALUES (:date_id, :ads_spend, 0)
        ON DUPLICATE KEY UPDATE ads_spend = :ads_spend_u
    ");
    $stmt->execute([
        ':date_id'     => $dateStr,
        ':ads_spend'   => $amount,
        ':ads_spend_u' => $amount,
    ]);
}
