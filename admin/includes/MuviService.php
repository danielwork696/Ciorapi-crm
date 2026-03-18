<?php
/**
 * MUVI Courier API Service
 * Creează AWB-uri și generează PDF-uri cu etichete via MUVI API.
 */

class MuviService {
    private string $username;
    private string $password;
    private string $branchCode;
    private string $contactCode;
    private string $awbPrefix;
    private array $localityCache = [];
    private array $regionCache = [];
    public string $lastError = '';
    public string $lastRawResponse = '';

    private const API_BASE       = 'https://api.muvi.dev/Shipments/Local';
    private const CREATE_URL     = self::API_BASE . '/CreateShipment';
    private const NOMENCLATURE   = self::API_BASE . '/GetNomenclatures';
    private const DOC_URL        = self::API_BASE . '/GetDoc';
    private const ACTIONS_URL    = self::API_BASE . '/GetGroupAWBActions';
    private const API_VERSION    = '3.2';
    private const TIMEOUT        = 30;
    private const PDF_TIMEOUT    = 60;

    public function __construct(array $settings) {
        $this->username    = $settings['muvi_username']    ?? '';
        $this->password    = $settings['muvi_password']    ?? '';
        $this->branchCode  = $settings['muvi_branch_code'] ?? '';
        $this->contactCode = $settings['muvi_contact_code'] ?? '';
        $this->awbPrefix   = $settings['muvi_awb_prefix']  ?? 'EXN';

        if (empty($this->username) || empty($this->password)) {
            throw new \RuntimeException('MUVI credentials nu sunt configurate. Mergi la Setări → MUVI.');
        }
    }

    /**
     * Încarcă nomenclatorul de localități MUVI (cache per request).
     */
    public function getLocalities(): array {
        if (!empty($this->localityCache)) {
            return $this->localityCache;
        }

        $url = self::NOMENCLATURE . '?' . http_build_query([
            'username' => $this->username,
            'password' => $this->password,
            'type'     => 'localities',
            'api'      => self::API_VERSION,
        ]);

        $body = $this->httpGet($url, self::TIMEOUT);
        if ($body === null) return [];

        $data = json_decode($body, true);
        if (is_array($data)) {
            $this->localityCache = $data;
        }
        return $this->localityCache;
    }

    /**
     * Încarcă nomenclatorul de regiuni MUVI.
     */
    public function getRegions(): array {
        if (!empty($this->regionCache)) {
            return $this->regionCache;
        }

        $url = self::NOMENCLATURE . '?' . http_build_query([
            'username' => $this->username,
            'password' => $this->password,
            'type'     => 'regions',
            'api'      => self::API_VERSION,
        ]);

        $body = $this->httpGet($url, self::TIMEOUT);
        if ($body === null) return [];

        $data = json_decode($body, true);
        if (is_array($data)) {
            $this->regionCache = $data;
        }
        return $this->regionCache;
    }

    /**
     * Găsește numele regiunii după cod.
     */
    public function getRegionName(string $regionCode): string {
        $regions = $this->getRegions();
        foreach ($regions as $region) {
            if (($region['Code'] ?? '') === $regionCode) {
                return $region['Name'] ?? '';
            }
        }
        return '';
    }

    /**
     * Potrivește o localitate din CRM cu nomenclatorul MUVI.
     * Formatul CRM: "Costesti sat (r. Ialoveni)" → extrage "Costesti".
     *
     * @return array{code: string, name: string, regionCode: string, regionName: string, score: float}|null
     */
    public function matchLocality(string $crmCity): ?array {
        $localities = $this->getLocalities();
        if (empty($localities)) return null;

        // Extrage numele principal din formatul CRM
        $clean = $this->extractCityName($crmCity);
        if (empty($clean)) return null;

        $cleanLower = mb_strtolower($clean, 'UTF-8');
        $best = null;
        $bestScore = 0;

        foreach ($localities as $loc) {
            $name = $loc['Name'] ?? '';
            $nameLower = mb_strtolower($name, 'UTF-8');

            // Exact match
            if ($cleanLower === $nameLower) {
                $regionCode = $loc['RegionCode'] ?? '';
                $regionName = $this->getRegionName($regionCode);
                return ['code' => $loc['Code'], 'name' => $name, 'regionCode' => $regionCode, 'regionName' => $regionName, 'score' => 1.0];
            }

            // Starts with
            if (str_starts_with($nameLower, $cleanLower)) {
                $score = 0.9;
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $best = $loc;
                }
                continue;
            }

            // Contains
            if (str_contains($nameLower, $cleanLower)) {
                $score = 0.7;
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $best = $loc;
                }
                continue;
            }

            // Levenshtein (doar dacă lungimile sunt comparabile)
            if (abs(mb_strlen($cleanLower) - mb_strlen($nameLower)) < 5) {
                $dist = levenshtein($cleanLower, $nameLower);
                $maxLen = max(strlen($cleanLower), strlen($nameLower));
                $score = $maxLen > 0 ? 1 - ($dist / $maxLen) : 0;
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $best = $loc;
                }
            }
        }

        if ($best && $bestScore >= 0.5) {
            $regionCode = $best['RegionCode'] ?? '';
            $regionName = $this->getRegionName($regionCode);
            return ['code' => $best['Code'], 'name' => $best['Name'], 'regionCode' => $regionCode, 'regionName' => $regionName, 'score' => $bestScore];
        }
        return null;
    }

    /**
     * Creează un AWB prin MUVI API.
     *
     * @return array{awb: string}|array{error: string}
     */
    public function createAwb(array $order): array {
        $localityMatch = $this->matchLocality($order['city'] ?? '');
        if (!$localityMatch) {
            return ['error' => 'Localitate „' . ($order['city'] ?? '') . '" nu a fost găsită în nomenclatorul MUVI'];
        }

        $phone = $this->formatPhone($order['phone'] ?? '');
        $comment = $order['comment'] ?? '';
        $codAmount = (float)($order['total_due'] ?? 0);
        
        // Construim Line_1 conform documentației MUVI: "street, locality, region"
        // IMPORTANT: virgulele din adresa stradală se elimină, 
        // ca MUVI să parseze corect cele 3 segmente
        $cityName = $localityMatch['name'];        // Numele oficial din MUVI
        $regionName = $localityMatch['regionName']; // Regiunea din MUVI
        $street = trim($order['address'] ?? '');
        
        // Eliminăm virgulele din adresă pentru a nu confunda parserul MUVI
        $streetClean = str_replace(',', ' ', $street);
        $streetClean = preg_replace('/\s+/', ' ', trim($streetClean));
        
        // Line_1 = "strada, localitate, regiune" (exact 3 segmente separate prin virgulă)
        $line1 = $streetClean . ', ' . $cityName . ', ' . $regionName;
        
        // ZIP = ultimele 4 caractere din codul localității MUVI
        $localityCode = $localityMatch['code'] ?? '000000001';
        $zip = substr($localityCode, -4);

        // Generează AWB local (format MUVI: PREFIX + 7 cifre + MMYY)
        $awb = $this->generateAwbCode();

        $payload = [
            'Shipper' => [
                'Type' => 'Branch',
                'Branch' => [
                    'Code' => $this->branchCode,
                    'ContactPersonCode' => $this->contactCode,
                ],
            ],
            'Receiver' => [
                'Type' => 'Custom',
                'Custom' => [
                    'Name' => $order['name'] ?? '',
                    'ContactPersonName' => '',
                    'InternalID' => '',
                    'Phones' => [$phone],
                    'Emails' => [],
                    'AddressType' => 'Standard',
                    'AddressStandard' => [
                        'Line_1' => $line1,
                        'Line_2' => '',
                        'ZIP' => $zip,
                        'Comment' => $comment,
                    ],
                ],
            ],
            'AWB' => $awb,
            'InternalID_1' => '',
            'InternalID_2' => '',
            'Service' => 1,
            'COD' => [
                'Type' => 'Fixed',
                'Amount' => $codAmount,
            ],
            'DeclaredValue' => $codAmount,
            'PayServiceAtDelivery' => [
                'Type' => 'Full',
                'Amount' => 0,
            ],
            'Labels' => [[
                'Code' => $awb . '-1/1',
                'Weight' => 1.0,
                'InternalCode' => '',
            ]],
            'Weight' => 1.0,
            'AllowOpenParcel' => false,
            'Comment' => $comment,
        ];

        $params = http_build_query([
            'username' => $this->username,
            'password' => $this->password,
            'api'      => self::API_VERSION,
            'type'     => 'record',
            'method'   => 'standard',
            'pickup'   => '1',
        ]);

        $body = $this->httpPost(
            self::CREATE_URL . '?' . $params,
            json_encode([$payload]),
            self::TIMEOUT
        );

        if ($body === null) {
            return ['error' => 'MUVI API nu răspunde'];
        }

        $result = json_decode($body, true);
        if (!is_array($result)) {
            return ['error' => 'Răspuns MUVI invalid'];
        }

        $code = $result['Code'] ?? 0;
        if ($code === 2000 && !empty($result['RegisteredObjects'])) {
            $registered = $result['RegisteredObjects'][0] ?? [];
            $awbId = $registered['AWB'] ?? $awb;
            return ['awb' => $awbId];
        }

        $desc = $result['Description'] ?? 'Eroare necunoscută';
        return ['error' => "MUVI #{$code}: {$desc}"];
    }

    /**
     * Generează PDF A5 pentru una sau mai multe AWB-uri.
     *
     * @return string|null Conținut PDF binar
     */
    public function generatePdf(array $awbList): ?string {
        if (empty($awbList)) return null;

        $params = http_build_query([
            'username'   => $this->username,
            'password'   => $this->password,
            'type'       => 'AWB',
            'format'     => 'PDF',
            'api'        => self::API_VERSION,
            'awb_size'   => 'A5',
            'paper_size' => 'A4',
        ]);

        $url = self::DOC_URL . '?' . $params;
        $body = json_encode($awbList);
        
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => self::PDF_TIMEOUT,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        ]);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($err) {
            $this->lastError = "CURL error: $err";
            return null;
        }
        
        if ($httpCode !== 200) {
            $this->lastError = "HTTP $httpCode";
            return null;
        }

        // Verifică dacă e JSON (eroare) sau PDF binar
        if (str_starts_with($response, '{') || str_starts_with($response, '[')) {
            $decoded = json_decode($response, true);
            $this->lastError = $decoded['Description'] ?? $decoded['Message'] ?? $response;
            return null;
        }

        // Elimină paginile goale (MUVI alternează: AWB, blank, AWB, blank...)
        return $this->removeBlankPages($response);
    }

    /**
     * Elimină paginile goale din PDF-ul MUVI.
     * MUVI generează pattern: AWB (pag 1), blank (pag 2), AWB (pag 3), blank (pag 4)...
     * Păstrăm doar paginile impare (index 0, 2, 4...).
     */
    private function removeBlankPages(string $pdf): string {
        // Găsim /Kids array din obiectul Pages
        if (!preg_match('/\/Kids\s*\[([^\]]+)\]/', $pdf, $kidsMatch)) {
            return $pdf;
        }

        // Extragem referințele paginilor: "5 0 R 6 0 R 7 0 R 8 0 R"
        preg_match_all('/(\d+\s+0\s+R)/', $kidsMatch[1], $refs);
        $allRefs = $refs[1];

        // Dacă avem <= 1 pagină, nu e nevoie
        if (count($allRefs) <= 1) return $pdf;

        // Păstrăm doar paginile impare (index 0, 2, 4...) = paginile cu AWB
        $keptRefs = [];
        for ($i = 0; $i < count($allRefs); $i += 2) {
            $keptRefs[] = $allRefs[$i];
        }

        // Dacă nu am eliminat nimic, returnăm originalul
        if (count($keptRefs) === count($allRefs)) return $pdf;

        // Înlocuim Kids array cu noul set
        $newKids = '/Kids [' . implode(' ', $keptRefs) . ']';
        $pdf = preg_replace('/\/Kids\s*\[[^\]]+\]/', $newKids, $pdf);

        // Actualizăm /Count
        $newCount = count($keptRefs);
        $pdf = preg_replace('/\/Count\s+\d+/', '/Count ' . $newCount, $pdf);

        return $pdf;
    }

    /**
     * Extrage numele localității din formatul CRM "Costesti sat (r. Ialoveni)".
     */
    private function extractCityName(string $crmCity): string {
        // Elimină conținutul din paranteză: "Costesti sat (r. Ialoveni)" → "Costesti sat"
        $clean = preg_replace('/\s*\(.*\)/', '', $crmCity);
        // Elimină tipul localității: "sat", "oras", "com.", etc.
        $clean = preg_replace('/\b(sat|oras|oraș|com\.|comuna|or\.|mun\.|municipiu|s\.)\b/iu', '', $clean);
        return trim($clean);
    }

    /**
     * Format telefon: 069394736 → +(373)69394736
     */
    private function formatPhone(string $phone): string {
        $digits = preg_replace('/\D/', '', $phone);
        if (str_starts_with($digits, '373')) {
            $digits = '0' . substr($digits, 3);
        }
        if (str_starts_with($digits, '0')) {
            return '+(373)' . substr($digits, 1);
        }
        return '+(373)' . $digits;
    }

    /**
     * Generează cod AWB: PREFIX + 7 cifre random + MMYY
     */
    private function generateAwbCode(): string {
        $random = '';
        for ($i = 0; $i < 7; $i++) {
            $random .= random_int(0, 9);
        }
        return $this->awbPrefix . $random . date('my');
    }

    /**
     * Construiește comentariul AWB din cart_json.
     * Ex: "N.Albe 36-40 ×7, N.Negre 36-40 ×3"
     */
    public static function buildComment(array $cart): string {
        $labels = [
            'white_36_40' => 'N.Albe 36-40',
            'white_41_45' => 'N.Albe 41-45',
            'black_36_40' => 'N.Negre 36-40',
            'black_41_45' => 'N.Negre 41-45',
        ];

        $parts = [];
        foreach ($labels as $sku => $label) {
            $qty = (int)($cart[$sku]['qty'] ?? 0);
            if ($qty > 0) {
                $parts[] = "{$label} ×{$qty}";
            }
        }
        return implode(', ', $parts);
    }

    // ─── MUVI Status Sync ──────────────────────────────────────────────

    /**
     * Interogă MUVI API pentru acțiunile (statusurile) unui grup de AWB-uri.
     *
     * @param string[] $awbNumbers Lista de AWB-uri
     * @return array Răspuns API (array de obiecte cu AWBNumber + Actions)
     */
    public function getAwbActions(array $awbNumbers): array {
        if (empty($awbNumbers)) return [];

        $url = self::ACTIONS_URL . '?' . http_build_query([
            'username' => $this->username,
            'password' => $this->password,
            'api'      => self::API_VERSION,
        ]);

        $payload = array_map(fn($awb) => ['AWB' => $awb], $awbNumbers);
        $body = $this->httpPost($url, json_encode($payload), self::TIMEOUT);

        if ($body === null) {
            $this->lastError = 'MUVI API nu răspunde (GetGroupAWBActions): ' . $this->lastError;
            $this->lastRawResponse = '';
            if (function_exists('crm_log')) {
                crm_log('ERROR', 'MUVI GetGroupAWBActions: API nu răspunde', ['awbs_count' => count($awbNumbers), 'lastError' => $this->lastError]);
            }
            return [];
        }

        // Log raw response pentru debugging
        $this->lastRawResponse = mb_substr($body, 0, 2000);
        if (function_exists('crm_log')) {
            crm_log('DEBUG', 'MUVI GetGroupAWBActions raw response', ['body_length' => strlen($body), 'body_preview' => mb_substr($body, 0, 1500)]);
        }

        // Strip BOM dacă există
        $body = ltrim($body, "\xEF\xBB\xBF");

        $data = json_decode($body, true);
        if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
            $this->lastError = 'JSON decode failed: ' . json_last_error_msg() . ' | Body: ' . mb_substr($body, 0, 200);
            if (function_exists('crm_log')) {
                crm_log('ERROR', 'MUVI GetGroupAWBActions: JSON invalid', ['json_error' => json_last_error_msg(), 'body' => mb_substr($body, 0, 500)]);
            }
            return [];
        }

        if (!is_array($data)) {
            $this->lastError = 'Răspuns MUVI nu e array: ' . gettype($data);
            if (function_exists('crm_log')) {
                crm_log('ERROR', 'MUVI GetGroupAWBActions: răspuns invalid', ['type' => gettype($data)]);
            }
            return [];
        }

        // Dacă e un obiect MUVI cu Code (ex: {"Code": 4001, "Description": "..."})
        // Dar DOAR dacă NU e un array indexat numeric (adică e associative)
        if (isset($data['Code']) && !isset($data[0])) {
            $code = (int)($data['Code'] ?? 0);
            if ($code !== 2000) {
                $this->lastError = 'MUVI error Code ' . $code . ': ' . ($data['Description'] ?? '?');
                if (function_exists('crm_log')) {
                    crm_log('ERROR', 'MUVI GetGroupAWBActions: eroare API', ['code' => $code, 'desc' => $data['Description'] ?? null]);
                }
                return [];
            }
            // Code 2000 = success - încearcă să extragem datele din wrapper
            // Căutăm în chei cunoscute: Data, Items, AWBActions, Results, etc.
            foreach (['Data', 'Items', 'AWBActions', 'Results', 'Shipments'] as $key) {
                if (isset($data[$key]) && is_array($data[$key])) {
                    $data = $data[$key];
                    break;
                }
            }
            // Dacă încă e associative, nu avem ce face
            if (isset($data['Code'])) {
                $this->lastError = 'MUVI success dar format necunoscut: ' . mb_substr($body, 0, 300);
                if (function_exists('crm_log')) {
                    crm_log('WARN', 'MUVI GetGroupAWBActions: format necunoscut', ['keys' => array_keys($data)]);
                }
                return [];
            }
        }

        // API poate returna [[...]] sau [...]
        if (!empty($data) && isset($data[0]) && is_array($data[0]) && isset($data[0][0])) {
            $data = $data[0];
        }

        // Log răspunsul parsat
        if (function_exists('crm_log')) {
            $awbStatuses = [];
            foreach ($data as $item) {
                if (is_array($item) && isset($item['AWBNumber'])) {
                    $actionsArr = $item['Actions'] ?? [];
                    $allStatuses = array_map(fn($a) => $a['AWBStatus'] ?? '?', $actionsArr);
                    $awbStatuses[] = ($item['AWBNumber'] ?? '?') . ' [' . count($actionsArr) . ' actions: ' . implode(', ', $allStatuses) . ']';
                } else {
                    $awbStatuses[] = 'item-invalid: ' . mb_substr(json_encode($item), 0, 100);
                }
            }
            crm_log('INFO', 'MUVI GetGroupAWBActions parsat', ['items_count' => count($data), 'details' => implode('; ', $awbStatuses)]);
        }

        return $data;
    }

    /**
     * Mapează acțiunile MUVI la statusul CRM.
     * Logica de business identică cu scriptul Google Apps Script.
     *
     * @param array $actions Lista de acțiuni MUVI (din Actions[])
     * @return array{status: string, note: string, changed: bool}
     */
    public static function mapMuviStatus(array $actions): array {
        if (empty($actions)) {
            return ['status' => '', 'note' => '', 'changed' => false];
        }

        // 1. Caută "Delivered" (case-insensitive)
        $isDelivered = false;
        foreach ($actions as $act) {
            if (isset($act['AWBStatus']) && stripos($act['AWBStatus'], 'Delivered') !== false) {
                $isDelivered = true;
                break;
            }
        }

        // 2. Caută tipuri de retur (case-insensitive)
        $returnToShipper = null;
        $returnAction = null;
        foreach ($actions as $act) {
            $s = $act['AWBStatus'] ?? '';
            $sLower = mb_strtolower($s, 'UTF-8');
            if (str_contains($sLower, 'returned to shipper')) {
                $returnToShipper = $act;
            } elseif (str_contains($sLower, 'discontinued') || str_contains($sLower, 'refused')) {
                $returnAction = $act;
            } elseif (str_contains($sLower, 'returned') && !str_contains($sLower, 'returned to shipper')) {
                $returnAction = $act;
            }
        }

        // 3. Prioritate: Livrat > Retur depozit > Retur > tranzit
        if ($isDelivered) {
            return ['status' => 'Livrat', 'note' => 'Livrat cu succes', 'changed' => true];
        }
        if ($returnToShipper) {
            return ['status' => 'Retur depozit', 'note' => $returnToShipper['ActionDetails'] ?? 'Returned to shipper', 'changed' => true];
        }
        if ($returnAction) {
            return ['status' => 'Retur', 'note' => $returnAction['ActionDetails'] ?? 'Retur', 'changed' => true];
        }

        // 4. Ultimul status din acțiuni (case-insensitive)
        $lastAct = !empty($actions) ? $actions[array_key_last($actions)] : null;
        $st = $lastAct['AWBStatus'] ?? '';
        $stLower = mb_strtolower($st, 'UTF-8');
        $details = $lastAct['ActionDetails'] ?? '';

        // Amânat → rămâne Transmis curierului + notă
        if (str_contains($stLower, 'postponed delivery') || str_contains($stLower, 'postpone delivery')) {
            $note = (!empty(trim($details))) ? $details : $st;
            return ['status' => 'Transmis curierului', 'note' => $note, 'changed' => true];
        }

        // În tranzit → rămâne Transmis curierului (fără schimbare semnificativă)
        if (str_contains($stLower, 'transit') || str_contains($stLower, 'courier') ||
            str_contains($stLower, 'driver') || str_contains($stLower, 'received information') ||
            str_contains($stLower, 'receive information') || str_contains($stLower, 'postponed pick up')) {
            return ['status' => 'Transmis curierului', 'note' => '', 'changed' => false];
        }

        // Orice altceva → rămâne Transmis curierului + notă
        $note = (!empty(trim($details))) ? $details : $st;
        return ['status' => 'Transmis curierului', 'note' => $note, 'changed' => true];
    }

    // ─── HTTP helpers ─────────────────────────────────────────────────

    private function httpGet(string $url, int $timeout): ?string {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $response = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        return $err ? null : $response;
    }

    private function httpPost(string $url, string $body, int $timeout): ?string {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        ]);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($response === false || $err) {
            $this->lastError = 'CURL error: ' . ($err ?: 'curl_exec returned false');
            if (function_exists('crm_log')) {
                crm_log('ERROR', 'MUVI httpPost CURL error', ['url' => preg_replace('/password=[^&]+/', 'password=***', $url), 'error' => $err, 'http_code' => $httpCode]);
            }
            return null;
        }
        if ($httpCode >= 400) {
            $this->lastError = "HTTP $httpCode: " . mb_substr($response, 0, 200);
            if (function_exists('crm_log')) {
                crm_log('ERROR', 'MUVI httpPost HTTP error', ['url' => preg_replace('/password=[^&]+/', 'password=***', $url), 'http_code' => $httpCode, 'body' => mb_substr($response, 0, 300)]);
            }
            return null;
        }
        return $response;
    }
}
