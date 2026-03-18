<?php
require_once __DIR__ . '/../includes/admin_bootstrap.php';
admin_require_api_login();
header('Content-Type: application/json');

try {
    $url = 'https://www.bnm.md/ro/official_exchange_rates?get_xml=1&date=' . date('d.m.Y');
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $response = curl_exec($ch);
    $err = curl_error($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($err) {
        echo json_encode(['success' => false, 'message' => 'Eroare conexiune: ' . $err]);
        exit;
    }
    if ($httpCode !== 200) {
        echo json_encode(['success' => false, 'message' => 'BNM a returnat cod ' . $httpCode]);
        exit;
    }

    $xml = @simplexml_load_string($response);
    if (!$xml) {
        echo json_encode(['success' => false, 'message' => 'Eroare parsare XML']);
        exit;
    }

    $rate = null;
    foreach ($xml->Valute as $valute) {
        if ((string)$valute->CharCode === 'USD') {
            $nominal = (float)$valute->Nominal ?: 1;
            $rate = round((float)$valute->Value / $nominal, 4);
            break;
        }
    }

    if (!$rate) {
        echo json_encode(['success' => false, 'message' => 'Cursul USD nu a fost găsit']);
        exit;
    }

    $date = (string)$xml['Date'];
    echo json_encode(['success' => true, 'rate' => $rate, 'date' => $date]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
