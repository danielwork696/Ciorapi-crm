<?php
/**
 * db/migrations.php
 * 
 * All CREATE TABLE and ALTER TABLE migrations.
 * Called from config.php. Runs only when migrations_version < CURRENT_VERSION.
 * 
 * Requires $pdo to be available (passed from config.php).
 */

if (!isset($pdo)) {
    return;
}

define('MIGRATIONS_CURRENT_VERSION', 3);

// Check current version — skip if up to date
try {
    $__migVer = (int)$pdo->query("SELECT migrations_version FROM settings WHERE id = 1")->fetchColumn();
    if ($__migVer >= MIGRATIONS_CURRENT_VERSION) {
        return; // Already up to date
    }
} catch (PDOException $e) {
    // settings table might not exist yet — continue with migrations
    $__migVer = 0;
}

// ══════════════════════════════════════════════════════════════════
// CREATE TABLES
// ══════════════════════════════════════════════════════════════════

$pdo->exec("CREATE TABLE IF NOT EXISTS orders (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    phone VARCHAR(255) NOT NULL,
    address TEXT NOT NULL,
    cart_json TEXT NOT NULL,
    total_pairs INT NOT NULL,
    total_due INT NOT NULL,
    delivery_fee INT NOT NULL,
    status VARCHAR(50) DEFAULT 'Nou',
    admin_comment TEXT DEFAULT '',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) DEFAULT CHARSET=utf8mb4");

$pdo->exec("CREATE TABLE IF NOT EXISTS analytics (
    date_id DATE PRIMARY KEY,
    ads_spend DECIMAL(10, 2) DEFAULT 0.00,
    retur INT DEFAULT 0
) DEFAULT CHARSET=utf8mb4");

$pdo->exec("CREATE TABLE IF NOT EXISTS settings (
    id INT PRIMARY KEY DEFAULT 1,
    usd_to_mdl DECIMAL(10,2) DEFAULT 17.50,
    cost_ciorap DECIMAL(10,2) DEFAULT 1.05
) DEFAULT CHARSET=utf8mb4");

$stmt = $pdo->query("SELECT count(*) FROM settings");
if ($stmt->fetchColumn() == 0) {
    $pdo->exec("INSERT INTO settings (id, usd_to_mdl, cost_ciorap) VALUES (1, 17.50, 1.05)");
}

$pdo->exec("CREATE TABLE IF NOT EXISTS monthly_settings (
    month_id VARCHAR(7) PRIMARY KEY,
    usd_to_mdl DECIMAL(10,2) DEFAULT NULL,
    cost_ciorap DECIMAL(10,2) DEFAULT NULL
) DEFAULT CHARSET=utf8mb4");

$pdo->exec("CREATE TABLE IF NOT EXISTS restocks (
    id INT AUTO_INCREMENT PRIMARY KEY,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    white_36_40 INT DEFAULT 0,
    white_41_45 INT DEFAULT 0,
    black_36_40 INT DEFAULT 0,
    black_41_45 INT DEFAULT 0,
    comment TEXT DEFAULT '',
    usd_to_mdl DECIMAL(10,2) DEFAULT 0,
    cost_per_pair_usd DECIMAL(10,3) DEFAULT 0,
    delivery_total_mdl DECIMAL(10,2) DEFAULT 0
) DEFAULT CHARSET=utf8mb4");

$pdo->exec("CREATE TABLE IF NOT EXISTS expenses (
    id INT AUTO_INCREMENT PRIMARY KEY,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    amount_mdl DECIMAL(10,2) NOT NULL,
    category VARCHAR(255) DEFAULT 'Altele',
    description TEXT DEFAULT ''
) DEFAULT CHARSET=utf8mb4");

$pdo->exec("CREATE TABLE IF NOT EXISTS order_history (
    id INT AUTO_INCREMENT PRIMARY KEY,
    order_id INT NOT NULL,
    old_status VARCHAR(50) DEFAULT '',
    new_status VARCHAR(50) NOT NULL,
    changed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    comment TEXT DEFAULT '',
    INDEX idx_order_id (order_id)
) DEFAULT CHARSET=utf8mb4");

$pdo->exec("CREATE TABLE IF NOT EXISTS customers (
    id INT AUTO_INCREMENT PRIMARY KEY,
    phone VARCHAR(20) NOT NULL UNIQUE,
    name VARCHAR(255) DEFAULT '',
    city VARCHAR(100) DEFAULT '',
    total_orders INT DEFAULT 0,
    total_pairs INT DEFAULT 0,
    total_spent DECIMAL(12,2) DEFAULT 0,
    last_order_at DATETIME DEFAULT NULL,
    notes TEXT DEFAULT '',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) DEFAULT CHARSET=utf8mb4");

$pdo->exec("CREATE TABLE IF NOT EXISTS stock_movements (
    id INT AUTO_INCREMENT PRIMARY KEY,
    sku VARCHAR(50) NOT NULL,
    qty INT NOT NULL,
    type ENUM('intrare','vânzare','retur','defect','ajustare','migrare') NOT NULL,
    order_id INT DEFAULT NULL,
    restock_id INT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    comment TEXT DEFAULT '',
    INDEX idx_sku (sku),
    INDEX idx_order_id (order_id)
) DEFAULT CHARSET=utf8mb4");

// ══════════════════════════════════════════════════════════════════
// ALTER TABLE MIGRATIONS
// ══════════════════════════════════════════════════════════════════

// restocks: financial columns
try { $pdo->exec("ALTER TABLE restocks ADD COLUMN usd_to_mdl DECIMAL(10,2) DEFAULT 0"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE restocks ADD COLUMN cost_per_pair_usd DECIMAL(10,2) DEFAULT 0"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE restocks ADD COLUMN delivery_total_mdl DECIMAL(10,2) DEFAULT 0"); } catch(PDOException $e) {}

// settings: extra columns
try { $pdo->exec("ALTER TABLE settings ADD COLUMN starting_capital_mdl DECIMAL(12,2) DEFAULT 0"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE settings ADD COLUMN admin_password VARCHAR(255) DEFAULT NULL"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE settings ADD COLUMN telegram_token VARCHAR(255) DEFAULT ''"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE settings ADD COLUMN telegram_chat_id VARCHAR(64) DEFAULT ''"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE settings ADD COLUMN pricing_json TEXT DEFAULT NULL"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE settings ADD COLUMN stock_movements_seeded TINYINT DEFAULT 0"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE settings ADD COLUMN muvi_username VARCHAR(100) DEFAULT ''"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE settings ADD COLUMN muvi_password VARCHAR(100) DEFAULT ''"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE settings ADD COLUMN muvi_branch_code VARCHAR(20) DEFAULT ''"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE settings ADD COLUMN muvi_contact_code VARCHAR(20) DEFAULT ''"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE settings ADD COLUMN muvi_awb_prefix VARCHAR(5) DEFAULT 'EXN'"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE settings ADD COLUMN muvi_last_sync_at DATETIME DEFAULT NULL"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE settings ADD COLUMN muvi_cron_key VARCHAR(64) DEFAULT ''"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE settings ADD COLUMN bot_api_key VARCHAR(64) DEFAULT ''"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE settings ADD COLUMN password_changed TINYINT DEFAULT 0"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE settings ADD COLUMN migrations_version INT DEFAULT 0"); } catch(PDOException $e) {}

// orders: extra columns
try { $pdo->exec("ALTER TABLE orders ADD COLUMN city VARCHAR(100) DEFAULT ''"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE orders ADD COLUMN source VARCHAR(50) DEFAULT ''"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE orders ADD COLUMN payment_status VARCHAR(50) DEFAULT 'Neplătit'"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE orders ADD COLUMN courier VARCHAR(100) DEFAULT ''"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE orders ADD COLUMN tracking_number VARCHAR(100) DEFAULT ''"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE orders ADD COLUMN shipped_at DATETIME DEFAULT NULL"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE orders ADD COLUMN delivered_at DATETIME DEFAULT NULL"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE orders ADD COLUMN delivery_cost_internal DECIMAL(10,2) DEFAULT 0"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE orders ADD COLUMN awb_printed_at DATETIME DEFAULT NULL"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE orders ADD COLUMN courier_note VARCHAR(500) DEFAULT ''"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE orders ADD COLUMN ramburs_collected_at DATETIME DEFAULT NULL"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE orders ADD COLUMN bot_conversation_id VARCHAR(100) DEFAULT NULL"); } catch(PDOException $e) {}
try { $pdo->exec("CREATE INDEX idx_orders_bot_conv_id ON orders (bot_conversation_id)"); } catch(PDOException $e) {}

// restocks: precision fix
try { $pdo->exec("ALTER TABLE restocks MODIFY COLUMN cost_per_pair_usd DECIMAL(10,3) DEFAULT 0"); } catch(PDOException $e) {}

// Column renames (eur → usd)
try { $pdo->exec("ALTER TABLE settings CHANGE COLUMN eur_to_mdl usd_to_mdl DECIMAL(10,2) DEFAULT 17.50"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE monthly_settings CHANGE COLUMN eur_to_mdl usd_to_mdl DECIMAL(10,2) DEFAULT NULL"); } catch(PDOException $e) {}

// ══════════════════════════════════════════════════════════════════
// DATA SEEDS (one-time)
// ══════════════════════════════════════════════════════════════════

// Default password if not set
$chk = $pdo->query("SELECT admin_password FROM settings WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
if ($chk && empty($chk['admin_password'])) {
    $hash = password_hash('admin123', PASSWORD_BCRYPT);
    $pdo->prepare("UPDATE settings SET admin_password = ? WHERE id = 1")->execute([$hash]);
}

// Generate cron key if empty
try {
    $ck = $pdo->query("SELECT muvi_cron_key FROM settings WHERE id = 1")->fetchColumn();
    if (empty($ck)) {
        $pdo->prepare("UPDATE settings SET muvi_cron_key = ? WHERE id = 1")->execute([bin2hex(random_bytes(20))]);
    }
} catch(PDOException $e) {}

// One-time stock_movements seed from restocks + orders
$seeded = (int)$pdo->query("SELECT stock_movements_seeded FROM settings WHERE id = 1")->fetchColumn();
if (!$seeded) {
    try {
        $restocks_all = $pdo->query("SELECT id, white_36_40, white_41_45, black_36_40, black_41_45 FROM restocks")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($restocks_all as $r) {
            $skus = ['white_36_40' => $r['white_36_40'], 'white_41_45' => $r['white_41_45'], 'black_36_40' => $r['black_36_40'], 'black_41_45' => $r['black_41_45']];
            foreach ($skus as $sku => $qty) {
                if ($qty > 0) {
                    $pdo->prepare("INSERT INTO stock_movements (sku, qty, type, restock_id, comment) VALUES (?, ?, 'intrare', ?, 'migrare')")->execute([$sku, $qty, $r['id']]);
                }
            }
        }
        $sold_statuses_q = implode(',', array_fill(0, 4, '?'));
        $sold_ord = $pdo->prepare("SELECT id, cart_json FROM orders WHERE status IN ($sold_statuses_q)");
        $sold_ord->execute(['Confirmat','Împachetat','Transmis curierului','Livrat']);
        foreach ($sold_ord->fetchAll(PDO::FETCH_ASSOC) as $o) {
            $cart = json_decode($o['cart_json'], true) ?: [];
            foreach (['white_36_40','white_41_45','black_36_40','black_41_45'] as $sku) {
                $qty = (int)($cart[$sku]['qty'] ?? 0);
                if ($qty > 0) {
                    $pdo->prepare("INSERT INTO stock_movements (sku, qty, type, order_id, comment) VALUES (?, ?, 'vânzare', ?, 'migrare')")->execute([$sku, $qty, $o['id']]);
                }
            }
        }
        $pdo->exec("UPDATE settings SET stock_movements_seeded = 1 WHERE id = 1");
    } catch (PDOException $e) {}
}

// ══════════════════════════════════════════════════════════════════
// MIGRATION v2: Drop dead columns from analytics
// ══════════════════════════════════════════════════════════════════
try { $pdo->exec("ALTER TABLE analytics DROP COLUMN comenzi"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE analytics DROP COLUMN perechi"); } catch(PDOException $e) {}

// ══════════════════════════════════════════════════════════════════
// MIGRATION v3: Facebook Ads API columns
// ══════════════════════════════════════════════════════════════════
try { $pdo->exec("ALTER TABLE settings ADD COLUMN fb_access_token TEXT DEFAULT ''"); } catch(PDOException $e) {}
try { $pdo->exec("ALTER TABLE settings ADD COLUMN fb_ad_account_id VARCHAR(50) DEFAULT ''"); } catch(PDOException $e) {}

// ══════════════════════════════════════════════════════════════════
// Mark migrations as complete
// ══════════════════════════════════════════════════════════════════
try {
    $pdo->prepare("UPDATE settings SET migrations_version = ? WHERE id = 1")->execute([MIGRATIONS_CURRENT_VERSION]);
} catch(PDOException $e) {}
