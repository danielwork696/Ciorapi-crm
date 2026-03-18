<?php
/**
 * Simple file-based rate limiter for shared hosting (no Redis/memcached).
 * Uses system temp directory for storage.
 *
 * Usage:
 *   require_once __DIR__ . '/rate_limiter.php';
 *   checkRateLimit('submit_ip_' . $_SERVER['REMOTE_ADDR'], 5, 60); // 5 per 60s
 */

/**
 * Check rate limit. Sends 429 and exits if exceeded.
 *
 * @param string $key    Unique key (e.g. "submit_ip_1.2.3.4")
 * @param int    $max    Max allowed hits in the window
 * @param int    $window Time window in seconds
 */
function checkRateLimit(string $key, int $max, int $window): void {
    $dir = sys_get_temp_dir() . '/crm_rate_limits';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }

    // Sanitize key for filename
    $safeKey = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $key);
    $file = $dir . '/' . $safeKey . '.json';

    $now = time();
    $hits = [];

    if (file_exists($file)) {
        $raw = @file_get_contents($file);
        $hits = $raw ? (json_decode($raw, true) ?: []) : [];
    }

    // Prune expired hits
    $hits = array_values(array_filter($hits, fn($t) => ($now - $t) < $window));

    if (count($hits) >= $max) {
        require_once __DIR__ . '/logger.php';
        crm_log('WARN', 'Rate limit hit', ['key' => $key, 'max' => $max, 'window' => $window]);
        http_response_code(429);
        header('Content-Type: application/json');
        header('Retry-After: ' . $window);
        echo json_encode(['success' => false, 'message' => 'Prea multe cereri. Încercați din nou mai târziu.']);
        exit;
    }

    $hits[] = $now;
    @file_put_contents($file, json_encode($hits), LOCK_EX);
}
