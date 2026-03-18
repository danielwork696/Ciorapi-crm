<?php
session_start();

// Handle Login
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['password'])) {
    require_once __DIR__ . '/../db/config.php';
    $row = $pdo->query("SELECT admin_password FROM settings WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    if ($row && !empty($row['admin_password']) && password_verify($_POST['password'], $row['admin_password'])) {
        $_SESSION['admin_logged_in'] = true;
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        header("Location: index.php?action=dashboard");
        exit;
    } else {
        $login_error = "Parolă incorectă";
    }
}

// Handle Logout
if (isset($_GET['logout'])) {
    session_destroy();
    header("Location: index.php");
    exit;
}

// Check Authentication
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
?>
<!DOCTYPE html>
<html lang="ro">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Autentificare CRM</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Inter', sans-serif; background: #111827; display: flex; align-items: center; justify-content: center; height: 100vh; margin: 0; color: #fff; }
        .login-box { background: #1f2937; padding: 40px; border-radius: 12px; box-shadow: 0 10px 25px rgba(0,0,0,0.5); width: 320px; text-align: center; }
        h2 { margin-top: 0; font-weight: 700; font-size: 24px; }
        input[type="password"] { width: 100%; padding: 12px; margin: 20px 0; border: 1px solid #374151; background: #111827; color: white; border-radius: 8px; box-sizing: border-box; outline: none; transition: border-color 0.2s; }
        input[type="password"]:focus { border-color: #3b82f6; }
        button { background: #3b82f6; color: white; border: none; padding: 12px 20px; width: 100%; border-radius: 8px; font-weight: 600; cursor: pointer; transition: background 0.2s; }
        button:hover { background: #2563eb; }
        .error { color: #ef4444; margin-bottom: 15px; font-size: 14px; background: rgba(239, 68, 68, 0.1); padding: 10px; border-radius: 6px; }
    </style>
</head>
<body>
    <div class="login-box">
        <h2>Socks CRM</h2>
        <?php if(isset($login_error)) echo "<div class='error'>" . htmlspecialchars($login_error) . "</div>"; ?>
        <form method="POST">
            <input type="password" name="password" placeholder="Introduceți parola..." required autofocus>
            <button type="submit">Autentificare</button>
        </form>
    </div>
</body>
</html>
<?php
    exit;
}

// ─── Force password change if still default ─────────────────────────────────
require_once __DIR__ . '/../db/config.php';
$__pwFlag = $pdo->query("SELECT password_changed FROM settings WHERE id = 1")->fetchColumn();
if (!(int)$__pwFlag) {
?>
<!DOCTYPE html>
<html lang="ro">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Schimbă parola</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <meta name="csrf-token" content="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
    <style>
        body { font-family: 'Inter', sans-serif; background: #111827; display: flex; align-items: center; justify-content: center; height: 100vh; margin: 0; color: #fff; }
        .pw-box { background: #1f2937; padding: 40px; border-radius: 12px; box-shadow: 0 10px 25px rgba(0,0,0,0.5); width: 380px; text-align: center; }
        h2 { margin-top: 0; font-weight: 700; font-size: 22px; }
        p.hint { font-size: 13px; color: #9ca3af; margin-bottom: 20px; }
        input[type="password"] { width: 100%; padding: 12px; margin: 8px 0; border: 1px solid #374151; background: #111827; color: white; border-radius: 8px; box-sizing: border-box; outline: none; }
        input[type="password"]:focus { border-color: #3b82f6; }
        button { background: #3b82f6; color: white; border: none; padding: 12px 20px; width: 100%; border-radius: 8px; font-weight: 600; cursor: pointer; margin-top: 12px; }
        button:hover { background: #2563eb; }
        .msg { margin-top: 12px; font-size: 13px; padding: 8px; border-radius: 6px; display: none; }
        .msg.err { display: block; color: #ef4444; background: rgba(239,68,68,.1); }
        .msg.ok { display: block; color: #10b981; background: rgba(16,185,129,.1); }
    </style>
</head>
<body>
    <div class="pw-box">
        <h2>🔑 Schimbă parola</h2>
        <p class="hint">Parola implicită trebuie schimbată înainte de a continua.</p>
        <input type="password" id="pw-current" placeholder="Parola curentă" required>
        <input type="password" id="pw-new" placeholder="Parola nouă (min. 6 caractere)" required>
        <input type="password" id="pw-confirm" placeholder="Confirmă parola nouă" required>
        <button onclick="changePw()">Salvează parola nouă</button>
        <div class="msg" id="pw-msg"></div>
    </div>
    <script>
    async function changePw() {
        const msg = document.getElementById('pw-msg');
        const cur = document.getElementById('pw-current').value;
        const nw = document.getElementById('pw-new').value;
        const cf = document.getElementById('pw-confirm').value;
        msg.className = 'msg'; msg.style.display = 'none';
        if (nw.length < 6) { msg.textContent = 'Parola nouă: minim 6 caractere'; msg.className = 'msg err'; return; }
        if (nw !== cf) { msg.textContent = 'Parolele nu coincid'; msg.className = 'msg err'; return; }
        const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
        const res = await fetch('api/save_settings.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
            body: JSON.stringify({ action: 'change_password', current_password: cur, new_password: nw })
        });
        const data = await res.json();
        if (data.success) {
            msg.textContent = 'Parola schimbată! Redirecționare...';
            msg.className = 'msg ok';
            setTimeout(() => location.reload(), 1000);
        } else {
            msg.textContent = data.message || 'Eroare';
            msg.className = 'msg err';
        }
    }
    </script>
</body>
</html>
<?php
    exit;
}
unset($__pwFlag);

// ─── Single-page router ──────────────────────────────────────────────────────
$action = $_GET['action'] ?? 'orders';
$routed_actions = ['dashboard', 'analytics', 'finances', 'inventory', 'clients', 'settings', 'awb'];
if (in_array($action, $routed_actions, true)) {
    require __DIR__ . '/' . $action . '.php';
    exit;
}

require_once __DIR__ . '/../db/config.php';
require_once __DIR__ . '/includes/constants.php';

// ─── Filtrare ────────────────────────────────────────────────────────────────
$filter_status    = $_GET['status']    ?? '';
$filter_source    = $_GET['source']    ?? '';
$filter_city      = $_GET['city']      ?? '';
$filter_search    = trim($_GET['search']    ?? '');
$filter_date_from = $_GET['date_from'] ?? '';
$filter_date_to   = $_GET['date_to']   ?? '';

$where = [];
$params = [];

if ($filter_status !== '') {
    $where[] = 'status = :status';
    $params[':status'] = $filter_status;
}
if ($filter_source !== '') {
    $where[] = 'source = :source';
    $params[':source'] = $filter_source;
}
if ($filter_city !== '') {
    $where[] = 'city LIKE :city';
    $params[':city'] = '%' . $filter_city . '%';
}
if ($filter_search !== '') {
    $where[] = '(name LIKE :search OR phone LIKE :search2 OR CAST(id AS CHAR) = :search_id OR city LIKE :search3 OR address LIKE :search4)';
    $params[':search']    = '%' . $filter_search . '%';
    $params[':search2']   = '%' . $filter_search . '%';
    $params[':search_id'] = $filter_search;
    $params[':search3']   = '%' . $filter_search . '%';
    $params[':search4']   = '%' . $filter_search . '%';
}
if ($filter_date_from !== '') {
    $where[] = 'DATE(created_at) >= :date_from';
    $params[':date_from'] = $filter_date_from;
}
if ($filter_date_to !== '') {
    $where[] = 'DATE(created_at) <= :date_to';
    $params[':date_to'] = $filter_date_to;
}

$sql = 'SELECT * FROM orders';
if (!empty($where)) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}

// Pagination (#11)
$per_page = 50;
$page = max(1, (int)($_GET['page'] ?? 1));
$count_sql = 'SELECT COUNT(*) FROM orders';
if (!empty($where)) {
    $count_sql .= ' WHERE ' . implode(' AND ', $where);
}
$total_orders_count = 0;
try {
    $cnt_stmt = $pdo->prepare($count_sql);
    $cnt_stmt->execute($params);
    $total_orders_count = (int)$cnt_stmt->fetchColumn();
} catch (Exception $e) {}
$total_pages = max(1, (int)ceil($total_orders_count / $per_page));
if ($page > $total_pages) $page = $total_pages;
$offset = ($page - 1) * $per_page;

$sql .= ' ORDER BY id DESC LIMIT ' . $per_page . ' OFFSET ' . $offset;

$orders = [];
try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $db_error = $e->getMessage();
}

// Contor comenzi noi pentru titlul paginii
$new_orders_count = 0;
try {
    $new_orders_count = (int)$pdo->query("SELECT COUNT(*) FROM orders WHERE status='Nou'")->fetchColumn();
} catch (Exception $e) {}
$title_prefix = $new_orders_count > 0 ? "($new_orders_count) " : '';


$page_title      = $title_prefix . 'Socks CRM | Comenzi';
$page_extra_head = <<<'ADMINHEAD'
    <style>
        /* ── Comenzi: stiluri unice (comune — în admin.css) ── */

        /* ── Leads Grid ── */
        .leads-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(320px, 1fr)); gap: 20px; }
        
        /* ── Lead card ── */
        .lead-card { background: var(--card-bg); border-radius: 12px; border: 1px solid var(--border); box-shadow: 0 1px 3px rgba(0,0,0,0.05); display: flex; flex-direction: column; overflow: hidden; transition: box-shadow 0.2s; }
        .lead-card:hover { box-shadow: 0 4px 15px rgba(0,0,0,0.05); }
        
        .card-header { padding: 16px 20px; border-bottom: 1px solid var(--border); display: flex; justify-content: space-between; align-items: center; background: #f9fafb; }
        .lead-id { font-weight: 700; color: var(--text-muted); font-size: 14px; }

        .card-body { padding: 20px; flex: 1; }
        .client-info { margin-bottom: 16px; }
        .client-name { font-weight: 600; font-size: 16px; margin-bottom: 4px; display: flex; align-items: center; gap: 8px; }
        .client-phone { font-size: 14px; color: var(--primary); text-decoration: none; font-weight: 500; }
        .client-address { font-size: 13px; color: var(--text-muted); margin-top: 8px; line-height: 1.4; display: flex; align-items: flex-start; gap: 6px; }

        .order-summary { background: #f9fafb; padding: 12px; border-radius: 8px; margin-bottom: 16px; font-size: 13px; }
        .order-summary-row { display: flex; justify-content: space-between; margin-bottom: 6px; }
        .order-summary-row:last-child { margin-bottom: 0; padding-top: 6px; border-top: 1px solid var(--border); font-weight: 700; font-size: 15px; }
        
        .admin-comment { font-size: 12px; color: #854d0e; background: #fef9c3; padding: 8px; border-radius: 6px; border-left: 3px solid #eab308; margin-bottom: 16px; }

        .card-footer { padding: 12px 20px; border-top: 1px solid var(--border); display: flex; justify-content: space-between; align-items: center; }
        .lead-date { font-size: 12px; color: var(--text-muted); }
        .btn-edit { background: white; border: 1px solid var(--border); padding: 6px 14px; border-radius: 6px; font-size: 13px; font-weight: 500; cursor: pointer; transition: all 0.2s; color: var(--text); }
        .btn-edit:hover { background: #f3f4f6; border-color: #d1d5db; }

        /* ── Orders table ── */
        .orders-table-wrap { background: var(--card-bg); border: 1px solid var(--border); border-radius: 12px; overflow: hidden; }
        .orders-table { width: 100%; border-collapse: collapse; font-size: 13px; }
        .orders-table th { text-align: left; padding: 10px 14px; color: var(--text-muted); font-weight: 600; font-size: 11px; text-transform: uppercase; letter-spacing: 0.05em; border-bottom: 1px solid var(--border); white-space: nowrap; background: #f9fafb; }
        .orders-table td { padding: 10px 14px; border-bottom: 1px solid var(--border); vertical-align: middle; }
        .orders-table tr:last-child td { border-bottom: none; }
        .orders-table tr:hover td { background: #f9fafb; }

        /* ── Autocomplete ── */
        .ac-wrap { position: relative; }
        .ac-list { position: absolute; left: 0; right: 0; top: 100%; max-height: 220px; overflow-y: auto; background: var(--card-bg); border: 1px solid var(--border); border-top: none; border-radius: 0 0 8px 8px; box-shadow: 0 8px 24px rgba(0,0,0,.12); z-index: 9999; display: none; }
        .ac-list.open { display: block; }
        .ac-item { padding: 9px 14px; font-size: 13px; cursor: pointer; border-bottom: 1px solid #f3f4f6; }
        .ac-item:last-child { border-bottom: none; }
        .ac-item:hover, .ac-item.active { background: #eff6ff; color: var(--primary); }
        .ac-item mark { background: #fef08a; border-radius: 2px; padding: 0 1px; }
        .ac-empty { padding: 12px 14px; font-size: 13px; color: var(--text-muted); text-align: center; }
    </style>
    <script src="../js/localities.js"></script>
ADMINHEAD;
include __DIR__ . '/includes/head.php';
?>

    <!-- Sidebar -->
    <?php $active_page = 'orders'; include __DIR__ . '/includes/sidebar.php'; ?>

    <!-- Main Content -->
    <main class="main-content">
        <header class="topbar">
            <h1 class="page-title">Comenzi <?php if($new_orders_count > 0): ?><span style="font-size:14px;font-weight:600;background:#dbeafe;color:#1e40af;padding:2px 10px;border-radius:12px;margin-left:8px;"><?= $new_orders_count ?> noi</span><?php endif; ?></h1>
            <button class="btn-save" onclick="openCreateModal()" style="display: flex; align-items: center; gap: 8px;">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
                Comandă nouă
            </button>
            <a href="api/export_orders_csv.php?<?= htmlspecialchars(http_build_query(array_filter(['search'=>$filter_search,'status'=>$filter_status,'csrf'=>$_SESSION['csrf_token'] ?? '']))) ?>" class="btn-save" style="display:flex;align-items:center;gap:6px;text-decoration:none;background:#f3f4f6;color:#374151;border:1px solid #d1d5db;" title="Export CSV">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                CSV
            </a>
        </header>

        <!-- Filter bar -->
        <form method="GET" class="filter-bar" id="filter-form">
            <input type="text" name="search" class="filter-search" placeholder="🔍 Căutare (nume, tel, nr.)" value="<?= htmlspecialchars($filter_search) ?>">
            <select name="status" onchange="document.getElementById('filter-form').submit()">
                <option value="">Toate statusurile</option>
                <?php foreach (ORDER_STATUSES as $s): ?>
                    <option value="<?= $s ?>" <?= $filter_status === $s ? 'selected' : '' ?>><?= $s ?></option>
                <?php endforeach; ?>
            </select>
            <select name="source" onchange="document.getElementById('filter-form').submit()">
                <option value="">Toate sursele</option>
                <?php foreach (ORDER_SOURCES as $src): ?>
                    <option value="<?= $src ?>" <?= $filter_source === $src ? 'selected' : '' ?>><?= $src ?></option>
                <?php endforeach; ?>
            </select>
            <input type="text" name="city" placeholder="Oraș" value="<?= htmlspecialchars($filter_city) ?>" style="max-width:130px;">
            <input type="date" name="date_from" value="<?= htmlspecialchars($filter_date_from) ?>" title="De la data">
            <input type="date" name="date_to" value="<?= htmlspecialchars($filter_date_to) ?>" title="Până la data">
            <button type="submit" class="filter-btn">Caută</button>
            <?php if ($filter_status || $filter_source || $filter_city || $filter_search || $filter_date_from || $filter_date_to): ?>
                <a href="index.php" class="filter-btn filter-btn-reset" style="text-decoration:none;">✕ Resetează</a>
            <?php endif; ?>
            <span class="orders-count-badge"><?= count($orders) ?> comandă(e)</span>
            <div class="view-toggle">
                <button type="button" class="view-btn active" id="btn-view-cards" onclick="setView('cards')">▦ Carduri</button>
                <button type="button" class="view-btn" id="btn-view-table" onclick="setView('table')">☰ Tabel</button>
            </div>
        </form>

        <div class="content-scroll">
            <?php if(isset($db_error)): ?>
                <div style="color:red; background:#fee; padding: 15px; border-radius: 8px; margin-bottom: 20px;">Eroare BD: <?= $db_error ?></div>
            <?php endif; ?>

            <?php if(empty($orders)): ?>
                <div style="text-align: center; padding: 60px 20px; background: white; border-radius: 12px; border: 1px dashed var(--border);">
                    <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="#9ca3af" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" style="margin-bottom: 16px;"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line><polyline points="10 9 9 9 8 9"></polyline></svg>
                    <h3 style="margin: 0 0 8px 0; color: var(--text-main);">Nu există comenzi</h3>
                    <p style="color: var(--text-muted); margin: 0;">Comenzile de pe site vor apărea aici automat.</p>
                </div>
            <?php else: ?>
                <!-- Carduri -->
                <div id="view-cards">
                <div class="leads-grid">
                    <?php foreach($orders as $row): 
                        $cart = json_decode($row['cart_json'], true); 
                        $date = date('d.m.Y \l\a H:i', strtotime($row['created_at']));
                        $card_norm = normalizePhone($row['phone']);
                        $card_tel = '+373' . substr($card_norm, 1);
                        // Store the full row data in JSON to pass to JS
                        $rowDataJson = htmlspecialchars(json_encode($row), ENT_QUOTES, 'UTF-8');
                    ?>
                        <div class="lead-card" id="card-<?= $row['id'] ?>">
                            <div class="card-header">
                                <span class="lead-id">Comandă #<?= $row['id'] ?></span>
                                <span class="status-badge status-<?= str_replace(' ', '', $row['status']) ?>" id="badge-<?= $row['id'] ?>">
                                    <?= htmlspecialchars($row['status']) ?>
                                </span>
                            </div>
                            <div class="card-body">
                                <div class="client-info">
                                    <div class="client-name">
                                        👤 <span id="name-<?= $row['id'] ?>"><?= htmlspecialchars($row['name']) ?></span>
                                    </div>
                                    <a href="tel:<?= htmlspecialchars($card_tel) ?>" class="client-phone" id="phone-<?= $row['id'] ?>"><?= htmlspecialchars($row['phone']) ?></a>
                                    <?php if(!empty($row['city'])): ?>
                                    <div class="client-address" style="font-weight:500; color: var(--text)">
                                        🏙️ <span id="city-<?= $row['id'] ?>"><?= htmlspecialchars($row['city']) ?></span>
                                    </div>
                                    <?php endif; ?>
                                    <div class="client-address">
                                        📍 <span id="address-<?= $row['id'] ?>"><?= nl2br(htmlspecialchars($row['address'])) ?></span>
                                    </div>
                                </div>

                                <div class="order-summary">
                                    <div class="order-summary-row" style="color: var(--text-muted); margin-bottom: 8px;">
                                        <span id="pairs-<?= $row['id'] ?>"><?= $row['total_pairs'] ?> per.</span>
                                        <span>Coș</span>
                                    </div>
                                    <?php foreach($cart as $item): ?>
                                        <?php if($item['qty'] > 0): ?>
                                            <div class="order-summary-row" style="color: #4b5563;">
                                                <span><?= htmlspecialchars($item['name']) ?> (<?= htmlspecialchars($item['size']) ?>)</span>
                                                <span>x<?= $item['qty'] ?></span>
                                            </div>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                    <div class="order-summary-row" style="margin-top: 8px; color: var(--text-muted);">
                                        <span>Livrare</span>
                                        <span id="delivery-<?= $row['id'] ?>"><?= $row['delivery_fee'] > 0 ? $row['delivery_fee'] . ' Lei' : 'Fără livrare' ?></span>
                                    </div>
                                    <div class="order-summary-row">
                                        <span>Total</span>
                                        <span style="color: var(--primary);" id="due-<?= $row['id'] ?>"><?= $row['total_due'] ?> Lei</span>
                                    </div>
                                </div>

                                <?php if(!empty($row['admin_comment'])): ?>
                                    <div class="admin-comment" id="comment-display-<?= $row['id'] ?>">
                                        <b>Comentariu:</b> <span id="comment-text-<?= $row['id'] ?>"><?= nl2br(htmlspecialchars($row['admin_comment'])) ?></span>
                                    </div>
                                <?php else: ?>
                                    <div class="admin-comment" id="comment-display-<?= $row['id'] ?>" style="display:none;">
                                        <b>Comentariu:</b> <span id="comment-text-<?= $row['id'] ?>"></span>
                                    </div>
                                <?php endif; ?>

                            </div>
                            <div class="card-footer">
                                <span class="lead-date"><?= $date ?></span>
                                <div style="display:flex;gap:6px;align-items:center;">
                                    <?php if (!empty($row['tracking_number'])): ?>
                                        <span style="font-family:monospace;font-size:12px;font-weight:600;color:var(--primary);background:#eff6ff;padding:3px 8px;border-radius:6px;"><?= htmlspecialchars($row['tracking_number']) ?></span>
                                    <?php elseif (in_array($row['status'], ['Confirmat','Împachetat'])): ?>
                                        <button class="btn-edit" style="font-size:11px;padding:4px 10px;background:#059669;color:white;border:none;border-radius:6px;cursor:pointer;" onclick="quickAwb(<?= $row['id'] ?>)">📦 AWB</button>
                                    <?php endif; ?>
                                    <button class="btn-edit" onclick="openEditModal(<?= $rowDataJson ?>)">Editează</button>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div><!-- /leads-grid -->
                </div><!-- /view-cards -->

                <!-- Tabel -->
                <div id="view-table" style="display:none">
                <div class="orders-table-wrap">
                    <table class="orders-table">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Data</th>
                                <th>Client</th>
                                <th>Tel.</th>
                                <th>Oraș</th>
                                <th>Per.</th>
                                <th>Sumă</th>
                                <th>Sursa</th>
                                <th>Status</th>
                                <th>Plată</th>
                                <th>Acțiuni</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach($orders as $row):
                            $rowDataJson = htmlspecialchars(json_encode($row), ENT_QUOTES, 'UTF-8');
                            $col = STATUS_BADGE_COLORS[$row['status']] ?? ['bg'=>'#e5e7eb','color'=>'#374151'];
                            $norm = normalizePhone($row['phone']);
                            $wa_phone = '373' . substr($norm, 1);
                        ?>
                            <tr>
                                <td style="color:var(--text-muted);font-weight:600;">#<?= $row['id'] ?></td>
                                <td style="white-space:nowrap;color:var(--text-muted);font-size:12px;"><?= date('d.m.y', strtotime($row['created_at'])) ?></td>
                                <td style="font-weight:500"><?= htmlspecialchars($row['name']) ?></td>
                                <td><a href="tel:+<?= htmlspecialchars($wa_phone) ?>" style="color:var(--primary);text-decoration:none;font-size:12px"><?= htmlspecialchars($row['phone']) ?></a></td>
                                <td style="font-size:12px;color:var(--text-muted)"><?= htmlspecialchars($row['city'] ?: '—') ?></td>
                                <td style="text-align:center"><?= $row['total_pairs'] ?></td>
                                <td style="font-weight:600"><?= number_format((int)$row['total_due'], 0, '.', ' ') ?> L</td>
                                <td style="font-size:12px;color:var(--text-muted)"><?= htmlspecialchars($row['source'] ?: '—') ?></td>
                                <td><span class="status-badge status-<?= str_replace([' ','ț'], ['','t'], $row['status']) ?>" style="background:<?= $col['bg'] ?>;color:<?= $col['color'] ?>"><?= htmlspecialchars($row['status']) ?></span></td>
                                <td style="font-size:12px"><?= htmlspecialchars($row['payment_status'] ?: '—') ?></td>
                                <td style="white-space:nowrap">
                                    <button class="tbl-btn" onclick="openEditModal(<?= $rowDataJson ?>)">Edit.</button>
                                    <a class="wa-btn" href="https://wa.me/<?= $wa_phone ?>" target="_blank">WA</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                </div><!-- /view-table -->
            <?php endif; ?>

            <!-- Pagination -->
            <?php if ($total_pages > 1): ?>
            <div style="display:flex;align-items:center;justify-content:center;gap:12px;margin-top:20px;padding:12px 0;">
                <?php
                    $base_params = $_GET;
                    unset($base_params['page']);
                    $base_qs = http_build_query($base_params);
                ?>
                <?php if ($page > 1): ?>
                    <a href="?<?= $base_qs ?>&page=<?= $page - 1 ?>" style="padding:6px 14px;border-radius:6px;background:var(--card-bg);border:1px solid var(--border);color:var(--text-main);text-decoration:none;">← Înapoi</a>
                <?php endif; ?>
                <span style="color:var(--text-muted);font-size:14px;">Pag. <?= $page ?> din <?= $total_pages ?> (<?= $total_orders_count ?> comenzi)</span>
                <?php if ($page < $total_pages): ?>
                    <a href="?<?= $base_qs ?>&page=<?= $page + 1 ?>" style="padding:6px 14px;border-radius:6px;background:var(--card-bg);border:1px solid var(--border);color:var(--text-main);text-decoration:none;">Înainte →</a>
                <?php endif; ?>
            </div>
            <?php endif; ?>

        </div>
    </main>

    <!-- Edit Modal -->
    <div class="modal-overlay" id="edit-modal">
        <div class="modal-container">
            <div class="modal-header">
                <h3 class="modal-title">Comandă #<span id="edit-id-display"></span></h3>
                <button class="modal-close" onclick="closeEditModal()">✕</button>
            </div>
            <div class="modal-body">
                <form id="edit-form" onsubmit="saveLeadEdit(event)">
                    <input type="hidden" id="edit-id">
                    
                    <div class="form-group">
                        <label class="form-label">Status comandă</label>
                        <select class="form-input" id="edit-status">
                            <?php foreach (ORDER_STATUSES as $s): ?>
                                <option value="<?= $s ?>"><?= $s ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">Nume client</label>
                            <input type="text" class="form-input" id="edit-name" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Telefon</label>
                            <input type="text" class="form-input" id="edit-phone" required placeholder="06XXXXXXX" maxlength="9">
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Localitate</label>
                        <div class="ac-wrap">
                            <input type="text" class="form-input" id="edit-city" placeholder="Începeți să scrieți..." autocomplete="off">
                            <div class="ac-list" id="ac-edit-city"></div>
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Adresa de livrare</label>
                        <textarea class="form-input" id="edit-address" required></textarea>
                    </div>

                    <h4 style="margin: 20px 0 10px 0; font-size: 14px; border-bottom: 1px solid var(--border); padding-bottom: 8px;">Coș</h4>
                    <div class="form-row" style="margin-bottom: 10px;">
                        <div class="form-group">
                            <label class="form-label">Albe 36-40 (per.)</label>
                            <input type="number" min="0" class="form-input" id="edit-w36" value="0" oninput="recalcEditCart()">
                        </div>
                        <div class="form-group">
                            <label class="form-label">Albe 41-45 (per.)</label>
                            <input type="number" min="0" class="form-input" id="edit-w41" value="0" oninput="recalcEditCart()">
                        </div>
                    </div>
                    <div class="form-row" style="margin-bottom: 16px;">
                        <div class="form-group">
                            <label class="form-label">Negre 36-40 (per.)</label>
                            <input type="number" min="0" class="form-input" id="edit-b36" value="0" oninput="recalcEditCart()">
                        </div>
                        <div class="form-group">
                            <label class="form-label">Negre 41-45 (per.)</label>
                            <input type="number" min="0" class="form-input" id="edit-b41" value="0" oninput="recalcEditCart()">
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">Total perechi</label>
                            <input type="number" class="form-input" id="edit-pairs" required readonly style="background:#f9fafb;">
                        </div>
                        <div class="form-group">
                            <label class="form-label">Cost livrare (Lei)</label>
                            <input type="number" class="form-input" id="edit-delivery" required oninput="recalcEditDue()">
                        </div>
                        <div class="form-group">
                            <label class="form-label">Total de plată (Lei)</label>
                            <input type="number" class="form-input" id="edit-due" required>
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Cost intern livrare (MDL)</label>
                        <div style="display:flex;gap:8px;align-items:center;">
                            <input type="number" step="0.01" class="form-input" id="edit-delivery-internal" value="0" style="flex:1;">
                            <button type="button" style="padding:6px 14px;border:1px solid var(--border);border-radius:6px;background:var(--card-bg);cursor:pointer;font-size:13px;" onclick="document.getElementById('edit-delivery-internal').value=0">0</button>
                            <button type="button" style="padding:6px 14px;border:1px solid var(--border);border-radius:6px;background:var(--card-bg);cursor:pointer;font-size:13px;" onclick="document.getElementById('edit-delivery-internal').value=45">45</button>
                            <button type="button" style="padding:6px 14px;border:1px solid var(--border);border-radius:6px;background:var(--card-bg);cursor:pointer;font-size:13px;" onclick="document.getElementById('edit-delivery-internal').value=60">60</button>
                        </div>
                        <span style="font-size:11px;color:var(--text-muted);margin-top:4px;display:block;">Ce plătiți curierului (45 = oraș, 60 = sat)</span>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Comentariu intern (vizibil doar pentru dvs.)</label>
                        <textarea class="form-input" id="edit-comment"></textarea>
                    </div>

                    <h4 style="margin: 20px 0 10px 0; font-size: 14px; border-bottom: 1px solid var(--border); padding-bottom: 8px;">Informații suplimentare</h4>
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">Sursa comenzii</label>
                            <select class="form-input" id="edit-source">
                                <option value="">— nespecificat —</option>
                                <?php foreach (ORDER_SOURCES as $src): ?>
                                    <option value="<?= $src ?>"><?= $src ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Status plată</label>
                            <select class="form-input" id="edit-payment-status">
                                <?php foreach (PAYMENT_STATUSES as $ps): ?>
                                    <option value="<?= $ps ?>"><?= $ps ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">Serviciu curier</label>
                            <input type="text" class="form-input" id="edit-courier" placeholder="Posta Moldovei, Curier...">
                        </div>
                        <div class="form-group">
                            <label class="form-label">Număr AWB</label>
                            <input type="text" class="form-input" id="edit-tracking" placeholder="CV0000000000">
                        </div>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button class="btn-cancel" onclick="closeEditModal()">Anulare</button>
                <button class="btn-delete" id="btn-delete-order" onclick="deleteOrder()" style="background:#ef4444;color:#fff;border:none;padding:8px 16px;border-radius:6px;cursor:pointer;margin-right:auto;">Șterge</button>
                <button class="btn-save" id="btn-save-edit" onclick="document.getElementById('edit-form').requestSubmit()">Salvează modificările</button>
            </div>
        </div>
    </div>

    <!-- Create Lead Modal -->
    <div class="modal-overlay" id="create-modal">
        <div class="modal-container">
            <div class="modal-header">
                <h3 class="modal-title">Creare comandă nouă</h3>
                <button class="modal-close" onclick="closeCreateModal()">✕</button>
            </div>
            <div class="modal-body">
                <form id="create-form" onsubmit="submitNewLead(event)">

                    <div class="form-group">
                        <label class="form-label">Status comandă</label>
                        <select class="form-input" id="create-status">
                            <?php foreach (ORDER_STATUSES as $st): ?>
                                <option value="<?= $st ?>" <?= $st === 'Nou' ? 'selected' : '' ?>><?= $st ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">Nume client</label>
                            <input type="text" class="form-input" id="create-name" required placeholder="Ex: Ion Popescu">
                        </div>
                        <div class="form-group">
                            <label class="form-label">Telefon</label>
                            <input type="text" class="form-input" id="create-phone" required placeholder="06XXXXXXX" maxlength="9">
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Localitate</label>
                        <div class="ac-wrap">
                            <input type="text" class="form-input" id="create-city" placeholder="Începeți să scrieți..." autocomplete="off">
                            <div class="ac-list" id="ac-create-city"></div>
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Adresa de livrare</label>
                        <textarea class="form-input" id="create-address" required placeholder="Strada, Casa, Apartamentul"></textarea>
                    </div>
                    
                    <h4 style="margin: 20px 0 10px 0; font-size: 14px; border-bottom: 1px solid var(--border); padding-bottom: 8px;">Coșul clientului</h4>
                    
                    <div class="form-row" style="margin-bottom: 10px;">
                        <div class="form-group">
                            <label class="form-label">Albe 36-40 (per.)</label>
                            <input type="number" min="0" class="form-input create-cart-input" id="create-w36" value="0" oninput="recalcCreateCart()">
                        </div>
                        <div class="form-group">
                            <label class="form-label">Albe 41-45 (per.)</label>
                            <input type="number" min="0" class="form-input create-cart-input" id="create-w41" value="0" oninput="recalcCreateCart()">
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">Negre 36-40 (per.)</label>
                            <input type="number" min="0" class="form-input create-cart-input" id="create-b36" value="0" oninput="recalcCreateCart()">
                        </div>
                        <div class="form-group">
                            <label class="form-label">Negre 41-45 (per.)</label>
                            <input type="number" min="0" class="form-input create-cart-input" id="create-b41" value="0" oninput="recalcCreateCart()">
                        </div>
                    </div>

                    <h4 style="margin: 20px 0 10px 0; font-size: 14px; border-bottom: 1px solid var(--border); padding-bottom: 8px;">Calcul final (editabil)</h4>

                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">Total perechi</label>
                            <input type="number" class="form-input" id="create-pairs" value="0" required oninput="recalculateTotals('create')">
                        </div>
                        <div class="form-group">
                            <label class="form-label">Cost livrare (Lei)</label>
                            <input type="number" class="form-input" id="create-delivery" value="0" required oninput="recalcCreateDue()">
                        </div>
                        <div class="form-group">
                            <label class="form-label">De plată (Lei)</label>
                            <input type="number" class="form-input" id="create-due" value="0" required>
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Cost intern livrare (MDL)</label>
                        <div style="display:flex;gap:8px;align-items:center;">
                            <input type="number" step="0.01" class="form-input" id="create-delivery-internal" value="0" style="flex:1;">
                            <button type="button" style="padding:6px 14px;border:1px solid var(--border);border-radius:6px;background:var(--card-bg);cursor:pointer;font-size:13px;" onclick="document.getElementById('create-delivery-internal').value=0">0</button>
                            <button type="button" style="padding:6px 14px;border:1px solid var(--border);border-radius:6px;background:var(--card-bg);cursor:pointer;font-size:13px;" onclick="document.getElementById('create-delivery-internal').value=45">45</button>
                            <button type="button" style="padding:6px 14px;border:1px solid var(--border);border-radius:6px;background:var(--card-bg);cursor:pointer;font-size:13px;" onclick="document.getElementById('create-delivery-internal').value=60">60</button>
                        </div>
                        <span style="font-size:11px;color:var(--text-muted);margin-top:4px;display:block;">Ce plătiți curierului (45 = oraș, 60 = sat)</span>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Comentariu intern (vizibil doar pentru dvs.)</label>
                        <textarea class="form-input" id="create-comment"></textarea>
                    </div>

                    <h4 style="margin: 20px 0 10px 0; font-size: 14px; border-bottom: 1px solid var(--border); padding-bottom: 8px;">Informații suplimentare</h4>
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">Sursa comenzii</label>
                            <select class="form-input" id="create-source">
                                <option value="">— nespecificat —</option>
                                <?php foreach (ORDER_SOURCES as $src): ?>
                                    <option value="<?= $src ?>"><?= $src ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Status plată</label>
                            <select class="form-input" id="create-payment-status">
                                <?php foreach (PAYMENT_STATUSES as $ps): ?>
                                    <option value="<?= $ps ?>"><?= $ps ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">Serviciu curier</label>
                            <input type="text" class="form-input" id="create-courier" placeholder="Posta Moldovei, Curier...">
                        </div>
                        <div class="form-group">
                            <label class="form-label">Număr AWB</label>
                            <input type="text" class="form-input" id="create-tracking" placeholder="CV0000000000">
                        </div>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button class="btn-cancel" onclick="closeCreateModal()">Anulare</button>
                <button class="btn-save" id="btn-save-create" onclick="document.getElementById('create-form').requestSubmit()">✅ Salvează comanda</button>
            </div>
        </div>
    </div>

    <!-- CRM Toast & Modal -->
    <div class="crm-toast-container" id="toast-container"></div>
    <div class="crm-overlay" id="crm-overlay" onclick="crmModalClose(false)"></div>
    <div class="crm-modal" id="crm-modal">
        <div class="crm-modal-icon confirm" id="crm-modal-icon">📦</div>
        <div class="crm-modal-title" id="crm-modal-title">Confirmare</div>
        <div class="crm-modal-text" id="crm-modal-text">Sigur doriți să continuați?</div>
        <div class="crm-modal-btns">
            <button class="crm-modal-btn cancel" onclick="crmModalClose(false)">Anulează</button>
            <button class="crm-modal-btn primary" id="crm-modal-confirm" onclick="crmModalClose(true)">Confirmă</button>
        </div>
    </div>

    <script>
        // ═══ CRM Toast & Modal System ═══════════════════════════════════
        function crmToast(title, text, type = 'success', duration = 4000) {
            const icons = { success: '✅', error: '❌', warning: '⚠️', info: 'ℹ️' };
            const container = document.getElementById('toast-container');
            const toast = document.createElement('div');
            toast.className = 'crm-toast ' + type;
            toast.innerHTML = `
                <span class="crm-toast-icon">${icons[type] || icons.info}</span>
                <div class="crm-toast-content">
                    <div class="crm-toast-title">${title}</div>
                    ${text ? `<div class="crm-toast-text">${text}</div>` : ''}
                </div>
                <button class="crm-toast-close" onclick="this.parentElement.remove()">×</button>
            `;
            container.appendChild(toast);
            requestAnimationFrame(() => toast.classList.add('show'));
            if (duration > 0) {
                setTimeout(() => { toast.classList.remove('show'); setTimeout(() => toast.remove(), 300); }, duration);
            }
        }
        
        let crmModalResolve = null;
        function crmConfirm(title, text, { icon = '📦', confirmText = 'Confirmă', confirmClass = 'primary' } = {}) {
            return new Promise(resolve => {
                crmModalResolve = resolve;
                document.getElementById('crm-modal-icon').textContent = icon;
                document.getElementById('crm-modal-title').textContent = title;
                document.getElementById('crm-modal-text').innerHTML = text;
                const confirmBtn = document.getElementById('crm-modal-confirm');
                confirmBtn.textContent = confirmText;
                confirmBtn.className = 'crm-modal-btn ' + confirmClass;
                document.getElementById('crm-overlay').classList.add('show');
                document.getElementById('crm-modal').classList.add('show');
            });
        }
        function crmModalClose(result) {
            document.getElementById('crm-overlay').classList.remove('show');
            document.getElementById('crm-modal').classList.remove('show');
            if (crmModalResolve) { crmModalResolve(result); crmModalResolve = null; }
        }
        document.addEventListener('keydown', e => {
            if (e.key === 'Escape' && document.getElementById('crm-modal').classList.contains('show')) crmModalClose(false);
        });

        // Modal Logic
        const editModal = document.getElementById('edit-modal');
        const createModal = document.getElementById('create-modal');
        
        // Custom Pricing Tiers matching frontend logic
        const PRICING = {
            1: 50,  2: 100, 3: 150, 4: 190, 5: 230,
            6: 280, 7: 315, 8: 350, 9: 380, 10: 400
        };

        function calculateMoneyByPairs(pairs) {
            if (isNaN(pairs) || pairs < 0) return { goods: 0, delivery: 0 };
            let delivery = pairs < 6 && pairs > 0 ? 40 : 0;
            let goodsTotal = 0;
            if (pairs >= 10) goodsTotal = pairs * 40;
            else if (pairs > 0) goodsTotal = PRICING[pairs] || (pairs * 50);
            return { goods: goodsTotal, delivery: delivery };
        }

        function recalculateTotals(prefix) {
            const pairsStr = document.getElementById(`${prefix}-pairs`).value;
            const pairs = parseInt(pairsStr);
            const calc = calculateMoneyByPairs(pairs);
            
            document.getElementById(`${prefix}-delivery`).value = calc.delivery;
            document.getElementById(`${prefix}-due`).value = calc.goods + calc.delivery;
        }

        function recalcCreateCart() {
            const w36 = parseInt(document.getElementById('create-w36').value) || 0;
            const w41 = parseInt(document.getElementById('create-w41').value) || 0;
            const b36 = parseInt(document.getElementById('create-b36').value) || 0;
            const b41 = parseInt(document.getElementById('create-b41').value) || 0;
            
            const totalPairs = w36 + w41 + b36 + b41;
            document.getElementById('create-pairs').value = totalPairs;
            recalculateTotals('create');
        }

        function recalcEditCart() {
            const w36 = parseInt(document.getElementById('edit-w36').value) || 0;
            const w41 = parseInt(document.getElementById('edit-w41').value) || 0;
            const b36 = parseInt(document.getElementById('edit-b36').value) || 0;
            const b41 = parseInt(document.getElementById('edit-b41').value) || 0;

            const totalPairs = w36 + w41 + b36 + b41;
            document.getElementById('edit-pairs').value = totalPairs;
            const calc = calculateMoneyByPairs(totalPairs);
            document.getElementById('edit-delivery').value = calc.delivery;
            document.getElementById('edit-due').value = calc.goods + calc.delivery;
        }

        function recalcEditDue() {
            const pairs = parseInt(document.getElementById('edit-pairs').value) || 0;
            const delivery = parseInt(document.getElementById('edit-delivery').value) || 0;
            const calc = calculateMoneyByPairs(pairs);
            document.getElementById('edit-due').value = calc.goods + delivery;
        }

        function recalcCreateDue() {
            const pairs = parseInt(document.getElementById('create-pairs').value) || 0;
            const delivery = parseInt(document.getElementById('create-delivery').value) || 0;
            const calc = calculateMoneyByPairs(pairs);
            document.getElementById('create-due').value = calc.goods + delivery;
        }

        // --- Quick AWB generation from card ---
        async function quickAwb(orderId) {
            const confirmed = await crmConfirm(
                'Generare AWB',
                `Se va genera AWB pentru comanda <strong>#${orderId}</strong>.<br>Statusul va deveni „Transmis curierului".`,
                { icon: '📦', confirmText: 'Generează AWB', confirmClass: 'primary' }
            );
            if (!confirmed) return;
            
            try {
                const res = await fetch('api/generate_awb.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ order_ids: [orderId] })
                });
                const data = await res.json();
                if (data.results && data.results[0]) {
                    const r = data.results[0];
                    if (r.success) {
                        crmToast('AWB generat cu succes!', `Cod: ${r.awb}`, 'success');
                        setTimeout(() => location.reload(), 1200);
                    } else {
                        crmToast('Eroare la generare', r.error || 'Eroare necunoscută', 'error');
                    }
                } else {
                    crmToast('Eroare', data.message || 'Eroare necunoscută', 'error');
                }
            } catch (e) {
                crmToast('Eroare de rețea', e.message, 'error');
            }
        }
        
        // --- Edit Modal Functions ---
        function openEditModal(lead) {
            document.getElementById('edit-id-display').innerText = lead.id;
            document.getElementById('edit-id').value = lead.id;
            document.getElementById('edit-status').value = lead.status;
            document.getElementById('edit-name').value = lead.name;
            document.getElementById('edit-phone').value = lead.phone;
            document.getElementById('edit-city').value = lead.city || '';
            document.getElementById('edit-address').value = lead.address;

            // Populate new fields
            document.getElementById('edit-source').value = lead.source || '';
            document.getElementById('edit-payment-status').value = lead.payment_status || 'Neplătit';
            document.getElementById('edit-courier').value = lead.courier || '';
            document.getElementById('edit-tracking').value = lead.tracking_number || '';

            // Populate cart SKU fields from cart_json
            let cart = {};
            try { cart = JSON.parse(lead.cart_json) || {}; } catch(e) {}
            document.getElementById('edit-w36').value = cart.white_36_40 ? (cart.white_36_40.qty || 0) : 0;
            document.getElementById('edit-w41').value = cart.white_41_45 ? (cart.white_41_45.qty || 0) : 0;
            document.getElementById('edit-b36').value = cart.black_36_40 ? (cart.black_36_40.qty || 0) : 0;
            document.getElementById('edit-b41').value = cart.black_41_45 ? (cart.black_41_45.qty || 0) : 0;

            document.getElementById('edit-pairs').value = lead.total_pairs;
            document.getElementById('edit-delivery').value = lead.delivery_fee;
            document.getElementById('edit-due').value = lead.total_due;
            document.getElementById('edit-delivery-internal').value = lead.delivery_cost_internal || 0;
            
            document.getElementById('edit-comment').value = lead.admin_comment || '';

            editModal.classList.add('active');
        }

        function closeEditModal() {
            editModal.classList.remove('active');
        }

        async function deleteOrder() {
            const id = document.getElementById('edit-id').value;
            const confirmed = await crmConfirm(
                'Șterge comanda',
                `Sigur doriți să ștergeți comanda <strong>#${id}</strong>?<br>Această acțiune este ireversibilă.`,
                { icon: '🗑️', confirmText: 'Șterge', confirmClass: 'danger' }
            );
            if (!confirmed) return;
            const btn = document.getElementById('btn-delete-order');
            btn.innerText = 'Ștergere...';
            btn.disabled = true;
            try {
                const response = await fetch('api/delete_order.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ id: parseInt(id) })
                });
                const result = await response.json();
                if (result.success) {
                    closeEditModal();
                    location.reload();
                } else {
                    alert('Eroare: ' + result.message);
                }
            } catch (e) {
                alert('Eroare de conexiune');
            } finally {
                btn.innerText = 'Șterge';
                btn.disabled = false;
            }
        }

        // --- Phone Validation ---
        function isValidMDPhone(v) {
            return /^0[67]\d{7}$/.test(v.replace(/\s+/g, ''));
        }
        function validatePhoneInput(input) {
            const v = input.value.replace(/\s+/g, '');
            if (!v) { input.classList.remove('invalid','valid'); return; }
            if (isValidMDPhone(v)) {
                input.classList.remove('invalid'); input.classList.add('valid');
            } else {
                input.classList.remove('valid'); input.classList.add('invalid');
            }
        }
        document.getElementById('create-phone').addEventListener('input', function() { validatePhoneInput(this); });
        document.getElementById('edit-phone').addEventListener('input', function() { validatePhoneInput(this); });

        // --- Create Modal Functions ---
        function openCreateModal() {
            document.getElementById('create-form').reset();
            document.getElementById('create-pairs').value = 0;
            document.getElementById('create-delivery').value = 0;
            document.getElementById('create-due').value = 0;
            createModal.classList.add('active');
        }

        function closeCreateModal() {
            createModal.classList.remove('active');
        }

        async function submitNewLead(e) {
            e.preventDefault();
            const phoneInput = document.getElementById('create-phone');
            if (!isValidMDPhone(phoneInput.value)) {
                validatePhoneInput(phoneInput);
                phoneInput.focus();
                return;
            }
            const btn = document.getElementById('btn-save-create');
            btn.innerText = 'Se salvează...';
            btn.disabled = true;

            const payload = {
                name: document.getElementById('create-name').value,
                phone: document.getElementById('create-phone').value,
                city: document.getElementById('create-city').value,
                address: document.getElementById('create-address').value,
                total_pairs: document.getElementById('create-pairs').value,
                delivery_fee: document.getElementById('create-delivery').value,
                total_due: document.getElementById('create-due').value,
                delivery_cost_internal: parseFloat(document.getElementById('create-delivery-internal').value) || 0,
                admin_comment: document.getElementById('create-comment').value,
                source: document.getElementById('create-source').value,
                status: document.getElementById('create-status').value,
                payment_status: document.getElementById('create-payment-status').value,
                courier: document.getElementById('create-courier').value,
                tracking_number: document.getElementById('create-tracking').value,
                cart: {
                    white_36_40: parseInt(document.getElementById('create-w36').value) || 0,
                    white_41_45: parseInt(document.getElementById('create-w41').value) || 0,
                    black_36_40: parseInt(document.getElementById('create-b36').value) || 0,
                    black_41_45: parseInt(document.getElementById('create-b41').value) || 0,
                }
            };

            try {
                const response = await fetch('api/create_order_manual.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload)
                });
                
                const result = await response.json();
                
                if (result.success) {
                    // Quickest way to show the new lead is to reload
                    location.reload();
                } else {
                    alert('Eroare la creare: ' + result.message);
                    btn.innerText = '✅ Salvează comanda';
                    btn.disabled = false;
                }
            } catch (error) {
                console.error("Error:", error);
                alert('Eroare de conexiune');
                btn.innerText = '✅ Salvează comanda';
                btn.disabled = false;
            }
        }

        async function saveLeadEdit(e) {
            e.preventDefault();
            const phoneInput = document.getElementById('edit-phone');
            if (!isValidMDPhone(phoneInput.value)) {
                validatePhoneInput(phoneInput);
                phoneInput.focus();
                return;
            }
            const btn = document.getElementById('btn-save-edit');

            const newStatus = document.getElementById('edit-status').value;
            if (newStatus === 'Anulat' || newStatus === 'Retur') {
                const confirmed = await crmConfirm(
                    'Atenție',
                    `Statusul <strong>«${newStatus}»</strong> poate returna marfa în depozit.<br>Continuați?`,
                    { icon: '⚠️', confirmText: 'Da, continuă', confirmClass: 'danger' }
                );
                if (!confirmed) return;
            }

            btn.innerText = 'Se salvează...';
            btn.disabled = true;

            const payload = {
                id: document.getElementById('edit-id').value,
                status: document.getElementById('edit-status').value,
                name: document.getElementById('edit-name').value,
                phone: document.getElementById('edit-phone').value,
                city: document.getElementById('edit-city').value,
                address: document.getElementById('edit-address').value,
                total_pairs: document.getElementById('edit-pairs').value,
                delivery_fee: document.getElementById('edit-delivery').value,
                total_due: document.getElementById('edit-due').value,
                delivery_cost_internal: parseFloat(document.getElementById('edit-delivery-internal').value) || 0,
                admin_comment: document.getElementById('edit-comment').value,
                source: document.getElementById('edit-source').value,
                payment_status: document.getElementById('edit-payment-status').value,
                courier: document.getElementById('edit-courier').value,
                tracking_number: document.getElementById('edit-tracking').value,
                cart: {
                    white_36_40: parseInt(document.getElementById('edit-w36').value) || 0,
                    white_41_45: parseInt(document.getElementById('edit-w41').value) || 0,
                    black_36_40: parseInt(document.getElementById('edit-b36').value) || 0,
                    black_41_45: parseInt(document.getElementById('edit-b41').value) || 0
                }
            };

            try {
                const response = await fetch('api/update_order_details.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload)
                });
                
                const result = await response.json();
                
                if (result.success) {
                    if (result.stock_warning) {
                        alert('⚠️ Atenție: ' + result.stock_warning);
                    }
                    closeEditModal();
                    location.reload();
                } else {
                }
            } catch (error) {
                console.error("Error:", error);
                alert('Eroare de conexiune');
            } finally {
                btn.innerText = 'Salvează modificările';
                btn.disabled = false;
            }
        }
        // ─── View toggle (cards / table) ─────────────────────────────────────
        function setView(mode) {
            const cardsEl  = document.getElementById('view-cards');
            const tableEl  = document.getElementById('view-table');
            const btnCards = document.getElementById('btn-view-cards');
            const btnTable = document.getElementById('btn-view-table');
            if (!cardsEl || !tableEl) return;
            if (mode === 'table') {
                cardsEl.style.display = 'none';
                tableEl.style.display = 'block';
                btnCards.classList.remove('active');
                btnTable.classList.add('active');
            } else {
                cardsEl.style.display = 'block';
                tableEl.style.display = 'none';
                btnCards.classList.add('active');
                btnTable.classList.remove('active');
            }
            localStorage.setItem('orders_view', mode);
        }
        // Restore saved view preference
        (function() {
            const saved = localStorage.getItem('orders_view');
            if (saved === 'table') setView('table');
        })();

        // ─── Browser title badge: poll new orders count every 60s ────────────
        const BASE_TITLE = document.title.replace(/^\(\d+\)\s*/, '');
        async function pollNewOrders() {
            try {
                const res  = await fetch('api/get_new_orders_count.php');
                const data = await res.json();
                if (data.count > 0) {
                    document.title = '(' + data.count + ') ' + BASE_TITLE;
                } else {
                    document.title = BASE_TITLE;
                }
            } catch(e) {}
        }
        pollNewOrders();
        setInterval(pollNewOrders, 60000);

        // ─── Locality autocomplete ──────────────────────────────────────────
        const CITY_45 = ['Chisinau oras (mun. Chisinau)', 'Durlesti oras (mun. Chisinau)'];

        function initAutocomplete(inputId, listId, onSelect) {
            const input = document.getElementById(inputId);
            const list = document.getElementById(listId);
            if (!input || !list) return;
            let activeIdx = -1;
            let filtered = [];

            function render(items, query) {
                filtered = items;
                activeIdx = -1;
                if (!items.length) {
                    list.innerHTML = '<div class="ac-empty">Nu s-a găsit</div>';
                    list.classList.add('open');
                    return;
                }
                const re = new RegExp('(' + query.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + ')', 'gi');
                list.innerHTML = items.slice(0, 40).map((item, i) =>
                    '<div class="ac-item" data-i="' + i + '">' + item.replace(re, '<mark>$1</mark>') + '</div>'
                ).join('');
                list.classList.add('open');
            }

            function select(val) {
                input.value = val;
                list.classList.remove('open');
                list.innerHTML = '';
                if (onSelect) onSelect(val);
            }

            input.addEventListener('input', function() {
                const q = this.value.trim().toLowerCase();
                if (q.length < 2) { list.classList.remove('open'); list.innerHTML = ''; return; }
                const matches = (typeof LOCALITIES !== 'undefined' ? LOCALITIES : []).filter(l => l.toLowerCase().startsWith(q));
                render(matches, q);
            });

            input.addEventListener('keydown', function(e) {
                if (!list.classList.contains('open') || !filtered.length) return;
                const items = list.querySelectorAll('.ac-item');
                if (e.key === 'ArrowDown') { e.preventDefault(); activeIdx = Math.min(activeIdx + 1, items.length - 1); }
                else if (e.key === 'ArrowUp') { e.preventDefault(); activeIdx = Math.max(activeIdx - 1, 0); }
                else if (e.key === 'Enter' && activeIdx >= 0) { e.preventDefault(); select(filtered[activeIdx]); return; }
                else if (e.key === 'Escape') { list.classList.remove('open'); return; }
                else return;
                items.forEach((el, i) => el.classList.toggle('active', i === activeIdx));
                if (items[activeIdx]) items[activeIdx].scrollIntoView({ block: 'nearest' });
            });

            list.addEventListener('click', function(e) {
                const item = e.target.closest('.ac-item');
                if (!item) return;
                const i = parseInt(item.dataset.i);
                if (filtered[i]) select(filtered[i]);
            });

            document.addEventListener('click', function(e) {
                if (!input.contains(e.target) && !list.contains(e.target)) list.classList.remove('open');
            });
        }

        function autoSetDeliveryCost(val, fieldId) {
            const el = document.getElementById(fieldId);
            if (!el) return;
            el.value = CITY_45.includes(val) ? 45 : 60;
        }

        initAutocomplete('edit-city', 'ac-edit-city', function(val) {
            autoSetDeliveryCost(val, 'edit-delivery-internal');
        });
        initAutocomplete('create-city', 'ac-create-city', function(val) {
            autoSetDeliveryCost(val, 'create-delivery-internal');
        });
    </script>
</body>
</html>
