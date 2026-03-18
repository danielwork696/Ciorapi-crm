<?php
/**
 * Simple file-based logger for CRM.
 * Logs rotate daily: logs/crm_YYYY-MM-DD.log
 */

/**
 * Write a log entry.
 *
 * @param string $level   'ERROR', 'WARN', 'INFO'
 * @param string $message Human-readable description
 * @param array  $context Optional key-value pairs (exception class, endpoint, etc.)
 */
function crm_log(string $level, string $message, array $context = []): void {
    $dir = dirname(__DIR__) . '/logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }

    $file = $dir . '/crm_' . date('Y-m-d') . '.log';
    $ts   = date('Y-m-d H:i:s');
    $ctx  = $context ? ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';

    $line = "[{$ts}] [{$level}] {$message}{$ctx}" . PHP_EOL;

    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}
