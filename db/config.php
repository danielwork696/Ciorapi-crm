<?php
date_default_timezone_set('Europe/Chisinau');

// Load .env file
$__envFile = __DIR__ . '/../.env';
if (file_exists($__envFile)) {
    foreach (file($__envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $__line) {
        if (str_starts_with(trim($__line), '#')) continue;
        if (strpos($__line, '=') === false) continue;
        [$__key, $__val] = explode('=', $__line, 2);
        $_ENV[trim($__key)] = trim($__val);
    }
    unset($__envFile, $__line, $__key, $__val);
}

$host = $_ENV['DB_HOST'] ?? 'localhost';
$db   = $_ENV['DB_NAME'] ?? '';
$user = $_ENV['DB_USER'] ?? '';
$pass = $_ENV['DB_PASS'] ?? '';
$charset = 'utf8mb4';

$dsn = "mysql:host=$host;dbname=$db;charset=$charset";
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, $user, $pass, $options);
    $tz_offset = (new DateTime('now', new DateTimeZone('Europe/Chisinau')))->format('P');
    $pdo->exec("SET time_zone = '$tz_offset'");

    // Run migrations (version-guarded — executes only when needed)
    require_once __DIR__ . '/migrations.php';

} catch (\PDOException $e) {
    require_once __DIR__ . '/../includes/logger.php';
    crm_log('ERROR', 'DB connection failed', ['error' => $e->getMessage()]);
    die("Database connection failed: " . $e->getMessage());
}
?>
