<?php
if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: index.php');
    exit;
}

require_once __DIR__ . '/../db/config.php';
require_once __DIR__ . '/includes/constants.php';

// ─── Statusuri „vândut” pentru șabloane depozit/finanțe ─────────────────────────
$statuses_sold_sql     = implode(',', array_map(fn($s) => $pdo->quote($s), STATUSES_SOLD));
$statuses_returned_sql = implode(',', array_map(fn($s) => $pdo->quote($s), STATUSES_RETURNED));

// ─── Statistică generală comenzi ────────────────────────────────────────────────
$stats = $pdo->query("
    SELECT
        COUNT(*) AS total,
        SUM(CASE WHEN DATE(created_at) = CURDATE() THEN 1 ELSE 0 END) AS today,
        SUM(CASE WHEN YEARWEEK(created_at,1) = YEARWEEK(NOW(),1) THEN 1 ELSE 0 END) AS this_week,
        SUM(CASE WHEN YEAR(created_at) = YEAR(NOW()) AND MONTH(created_at) = MONTH(NOW()) THEN 1 ELSE 0 END) AS this_month,
        SUM(CASE WHEN status = 'Nou' THEN 1 ELSE 0 END) AS new_orders,
        SUM(CASE WHEN status IN ($statuses_sold_sql) THEN total_due ELSE 0 END) AS pending_revenue,
        SUM(CASE WHEN status = 'Livrat' THEN total_due ELSE 0 END) AS paid_revenue,
        SUM(CASE WHEN status = 'Livrat' AND DATE(delivered_at) = CURDATE() THEN total_due ELSE 0 END) AS paid_today,
        SUM(CASE WHEN status = 'Livrat' AND YEARWEEK(delivered_at,1) = YEARWEEK(NOW(),1) THEN total_due ELSE 0 END) AS paid_week,
        SUM(CASE WHEN status = 'Livrat' AND YEAR(delivered_at) = YEAR(NOW()) AND MONTH(delivered_at) = MONTH(NOW()) THEN total_due ELSE 0 END) AS paid_month,
        SUM(CASE WHEN status = 'Transmis curierului' THEN total_due - COALESCE(delivery_cost_internal, 0) ELSE 0 END) AS in_transit
    FROM orders
")->fetch(PDO::FETCH_ASSOC);

// ─── Distribuție pe statusuri ────────────────────────────────────────────────────
$status_counts_raw = $pdo->query("SELECT status, COUNT(*) as cnt FROM orders GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
$status_counts = [];
foreach (ORDER_STATUSES as $s) {
    $status_counts[$s] = (int)($status_counts_raw[$s] ?? 0);
}

// ─── Depozit (achiziții minus vândute) ─────────────────────────────────────────
$purchased = ['white_36_40' => 0, 'white_41_45' => 0, 'black_36_40' => 0, 'black_41_45' => 0];
$result = $pdo->query("SELECT SUM(white_36_40) w36, SUM(white_41_45) w41, SUM(black_36_40) b36, SUM(black_41_45) b41 FROM restocks")->fetch();
if ($result) {
    $purchased['white_36_40'] = (int)$result['w36'];
    $purchased['white_41_45'] = (int)$result['w41'];
    $purchased['black_36_40'] = (int)$result['b36'];
    $purchased['black_41_45'] = (int)$result['b41'];
}

$sold = ['white_36_40' => 0, 'white_41_45' => 0, 'black_36_40' => 0, 'black_41_45' => 0];
$sold_orders = $pdo->query("SELECT cart_json FROM orders WHERE status IN ($statuses_sold_sql)")->fetchAll(PDO::FETCH_COLUMN);
foreach ($sold_orders as $cj) {
    $cart = json_decode($cj, true) ?: [];
    foreach (array_keys($sold) as $sku) {
        $sold[$sku] += (int)($cart[$sku]['qty'] ?? 0);
    }
}

$stock = [];
$LOW_STOCK_THRESHOLD = 10;
foreach (array_keys($purchased) as $sku) {
    $avail = max(0, $purchased[$sku] - $sold[$sku]);
    $stock[$sku] = ['available' => $avail, 'purchased' => $purchased[$sku], 'sold' => $sold[$sku]];
}
$stock_names = SKU_NAMES;

// ─── Ultimele 5 comenzi ─────────────────────────────────────────────────────
$recent_orders = $pdo->query("SELECT id, name, phone, city, status, total_pairs, total_due, created_at FROM orders ORDER BY id DESC LIMIT 7")->fetchAll(PDO::FETCH_ASSOC);

// ─── Setări pentru marjă ─────────────────────────────────────────────────────
$settings = $pdo->query("SELECT usd_to_mdl, cost_ciorap FROM settings WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
$cost_per_pair = $settings ? round((float)$settings['cost_ciorap'] * (float)$settings['usd_to_mdl'], 2) : 22;

// New orders count for title
$new_count = (int)($stats['new_orders'] ?? 0);
$title_prefix = $new_count > 0 ? "($new_count) " : '';

$page_title      = $title_prefix . 'Dashboard | Socks CRM';
$page_extra_head = <<<'ADMINHEAD'
    <style>
        /* ── Dashboard: stiluri unice (comune — în admin.css) ── */
        .metrics-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 18px; margin-bottom: 24px; }

        .dash-row { display: grid; grid-template-columns: 1fr 1fr; gap: 18px; margin-bottom: 24px; }
        .dash-col3 { display: grid; grid-template-columns: 2fr 1fr; gap: 18px; margin-bottom: 24px; }

        /* ── Status list ── */
        .status-list { list-style: none; margin: 0; padding: 0; }
        .status-item { display: flex; align-items: center; justify-content: space-between; padding: 9px 0; border-bottom: 1px solid var(--border); font-size: 13px; }
        .status-item:last-child { border-bottom: none; }
        .status-dot { width: 10px; height: 10px; border-radius: 50%; display: inline-block; margin-right: 8px; flex-shrink: 0; }
        .status-item-left { display: flex; align-items: center; }
        .status-count { font-weight: 700; }

        /* ── Stock bars ── */
        .stock-list { list-style: none; margin: 0; padding: 0; }
        .stock-item { padding: 10px 0; border-bottom: 1px solid var(--border); font-size: 13px; }
        .stock-item:last-child { border-bottom: none; }
        .stock-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px; }
        .stock-bar-bg { background: #e5e7eb; border-radius: 4px; height: 6px; }
        .stock-bar-fill { height: 6px; border-radius: 4px; transition: width 0.4s; }
        .stock-ok { background: #10b981; }
        .stock-warn { background: #f59e0b; }
        .stock-critical { background: #ef4444; }

        /* ── Recent orders ── */
        .orders-table { width: 100%; border-collapse: collapse; font-size: 13px; }
        .orders-table th { text-align: left; padding: 8px 12px; color: var(--text-muted); font-weight: 600; font-size: 11px; text-transform: uppercase; letter-spacing: 0.05em; border-bottom: 1px solid var(--border); }
        .orders-table td { padding: 10px 12px; border-bottom: 1px solid var(--border); vertical-align: middle; }
        .orders-table tr:last-child td { border-bottom: none; }

        /* ── Șir finanțe ── */
        .fin-row { display: flex; justify-content: space-between; align-items: center; padding: 9px 0; border-bottom: 1px solid var(--border); font-size: 13px; }
        .fin-row:last-child { border-bottom: none; }
        .fin-val { font-weight: 700; }
    </style>
ADMINHEAD;
include __DIR__ . '/includes/head.php';
?>

<?php $active_page = 'dashboard'; include __DIR__ . '/includes/sidebar.php'; ?>

<main class="main-content">
    <header class="topbar">
        <h1 class="page-title">Dashboard</h1>
        <span class="topbar-date"><?= date('d F Y') ?></span>
    </header>

    <div class="content-scroll">

        <?php if ((int)($stats['new_orders'] ?? 0) > 0): ?>
        <div class="attention-bar">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#f59e0b" stroke-width="2"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
            <span><strong><?= $stats['new_orders'] ?> comenzi noi</strong> așteaptă procesarea. &nbsp;<a href="index.php?status=Nou">Vezi →</a></span>
        </div>
        <?php endif; ?>

        <?php
        $low_stock_items = array_filter($stock, fn($s) => $s['available'] < $LOW_STOCK_THRESHOLD);
        if (!empty($low_stock_items)):
        ?>
        <div class="attention-bar" style="background:#fff1f2;border-color:#fecdd3;">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#ef4444" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path><line x1="12" y1="9" x2="12" y2="13"></line><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>
            <span>
                <strong>Stoc scăzut:</strong>
                <?= implode(', ', array_map(fn($sku) => $stock_names[$sku] . ' (' . $stock[$sku]['available'] . ' per.)', array_keys($low_stock_items))) ?>
                &nbsp;<a href="index.php?action=inventory">Reaprovizionare →</a>
            </span>
        </div>
        <?php endif; ?>

        <!-- Metrici sus -->
        <div class="metrics-grid">
            <div class="metric-card">
                <div class="metric-label">Comenzi astăzi</div>
                <div class="metric-value metric-accent-blue"><?= (int)$stats['today'] ?></div>
                <div class="metric-sub">Săptămâna: <?= (int)$stats['this_week'] ?> &nbsp;|&nbsp; Luna: <?= (int)$stats['this_month'] ?></div>
            </div>
            <div class="metric-card">
                <div class="metric-label">Venituri (livrat)</div>
                <div class="metric-value metric-accent"><?= number_format((float)$stats['paid_revenue'], 0, '.', ' ') ?> L</div>
                <div class="metric-sub">Luna: <?= number_format((float)$stats['paid_month'], 0, '.', ' ') ?> L</div>
            </div>
            <div class="metric-card">
                <div class="metric-label">Bani în tranzit</div>
                <div class="metric-value metric-accent-orange"><?= number_format((float)$stats['in_transit'], 0, '.', ' ') ?> L</div>
                <div class="metric-sub">Transmis curierului (net, fără cost livrare)</div>
            </div>
            <div class="metric-card">
                <div class="metric-label">Total comenzi</div>
                <div class="metric-value metric-accent-purple"><?= (int)$stats['total'] ?></div>
                <div class="metric-sub">Noi în așteptare: <?= (int)$stats['new_orders'] ?></div>
            </div>
        </div>

        <!-- Statusuri + Stoc -->
        <div class="dash-row">
            <!-- Statusuri -->
            <div class="card">
                <div class="card-head">
                    Comenzi pe statusuri
                    <a href="index.php">Toate comenzile →</a>
                </div>
                <div class="card-body-inner">
                    <?php
                    $badge_colors = STATUS_BADGE_COLORS;
                    $total_for_pct = max(1, array_sum($status_counts));
                    ?>
                    <ul class="status-list">
                    <?php foreach ($status_counts as $status => $cnt):
                        $color = $badge_colors[$status] ?? ['bg' => '#e5e7eb', 'color' => '#374151'];
                        $pct = round($cnt / $total_for_pct * 100);
                    ?>
                        <li class="status-item">
                            <span class="status-item-left">
                                <span class="status-dot" style="background:<?= $color['color'] ?>"></span>
                                <?= htmlspecialchars($status) ?>
                            </span>
                            <span class="status-count" style="color:<?= $color['color'] ?>"><?= $cnt ?> <span style="color:var(--text-muted);font-weight:400;font-size:11px;">(<?= $pct ?>%)</span></span>
                        </li>
                    <?php endforeach; ?>
                    </ul>
                </div>
            </div>

            <!-- Stoc -->
            <div class="card">
                <div class="card-head">
                    Stoc disponibil
                    <a href="index.php?action=inventory">Gestionare →</a>
                </div>
                <div class="card-body-inner">
                    <ul class="stock-list">
                    <?php foreach ($stock as $sku => $s):
                        $avail = $s['available'];
                        $total_p = max(1, $s['purchased']);
                        $pct_bar = min(100, round($avail / $total_p * 100));
                        $bar_class = $avail >= 20 ? 'stock-ok' : ($avail >= 10 ? 'stock-warn' : 'stock-critical');
                        $badge = $avail < 5 ? "<span class='badge-critical'>CRITIC</span>" : ($avail < $LOW_STOCK_THRESHOLD ? "<span class='badge-warn'>Puțin</span>" : '');
                    ?>
                        <li class="stock-item">
                            <div class="stock-header">
                                <span><?= $stock_names[$sku] ?> <?= $badge ?></span>
                                <span style="font-weight:700"><?= $avail ?> <span style="font-weight:400;color:var(--text-muted);">per.</span></span>
                            </div>
                            <div class="stock-bar-bg">
                                <div class="stock-bar-fill <?= $bar_class ?>" style="width:<?= $pct_bar ?>%"></div>
                            </div>
                        </li>
                    <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        </div>

        <!-- Snapshot financiar + Ultimele comenzi -->
        <div class="dash-col3">
            <!-- Ultimele comenzi -->
            <div class="card">
                <div class="card-head">
                    Ultimele comenzi
                    <a href="index.php">Toate →</a>
                </div>
                <div style="overflow-x:auto;">
                    <table class="orders-table">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Client</th>
                                <th>Oraș</th>
                                <th>Per.</th>
                                <th>Sumă</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($recent_orders as $o):
                            $col = STATUS_BADGE_COLORS[$o['status']] ?? ['bg' => '#e5e7eb', 'color' => '#374151'];
                        ?>
                            <tr>
                                <td style="color:var(--text-muted);font-size:12px;">#<?= $o['id'] ?></td>
                                <td>
                                    <div style="font-weight:500"><?= htmlspecialchars($o['name']) ?></div>
                                    <div style="font-size:11px;color:var(--text-muted)"><?= htmlspecialchars($o['phone']) ?></div>
                                </td>
                                <td style="color:var(--text-muted)"><?= htmlspecialchars($o['city'] ?: '—') ?></td>
                                <td><?= $o['total_pairs'] ?></td>
                                <td style="font-weight:600"><?= number_format((int)$o['total_due'], 0, '.', ' ') ?> L</td>
                                <td><span class="status-badge" style="background:<?= $col['bg'] ?>;color:<?= $col['color'] ?>"><?= htmlspecialchars($o['status']) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Snapshot financiar -->
            <div class="card">
                <div class="card-head">
                    Finanțe
                    <a href="index.php?action=finances">Detalii →</a>
                </div>
                <div class="card-body-inner">
                    <?php
                    // Estimate profit from delivered orders this month
                    $pairs_sold_month = 0;
                    $rev_month = 0;
                    $delivery_cost_month = 0;
                    $month_orders = $pdo->query("SELECT total_pairs, total_due, delivery_cost_internal FROM orders WHERE status='Livrat' AND YEAR(delivered_at)=YEAR(NOW()) AND MONTH(delivered_at)=MONTH(NOW())")->fetchAll();
                    foreach ($month_orders as $mo) {
                        $pairs_sold_month += (int)$mo['total_pairs'];
                        $rev_month += (int)$mo['total_due'];
                        $delivery_cost_month += (float)$mo['delivery_cost_internal'];
                    }
                    $cost_month = round($pairs_sold_month * $cost_per_pair, 0);
                    $profit_month = $rev_month - $cost_month - $delivery_cost_month;
                    ?>
                    <ul style="list-style:none;margin:0;padding:0;">
                        <div class="fin-row">
                            <span>Venituri (astăzi)</span>
                            <span class="fin-val"><?= number_format((float)$stats['paid_today'], 0, '.', ' ') ?> L</span>
                        </div>
                        <div class="fin-row">
                            <span>Venituri (săpt.)</span>
                            <span class="fin-val"><?= number_format((float)$stats['paid_week'], 0, '.', ' ') ?> L</span>
                        </div>
                        <div class="fin-row">
                            <span>Venituri (lună)</span>
                            <span class="fin-val" style="color:#10b981"><?= number_format((float)$stats['paid_month'], 0, '.', ' ') ?> L</span>
                        </div>
                        <div class="fin-row">
                            <span>Perechi livrate (lună)</span>
                            <span class="fin-val"><?= $pairs_sold_month ?></span>
                        </div>
                        <div class="fin-row">
                            <span>Cost achiziție (lună)</span>
                            <span class="fin-val" style="color:#ef4444">–<?= number_format($cost_month, 0, '.', ' ') ?> L</span>
                        </div>
                        <div class="fin-row">
                            <span>Livrare comenzi (lună)</span>
                            <span class="fin-val" style="color:#ef4444">–<?= number_format($delivery_cost_month, 0, '.', ' ') ?> L</span>
                        </div>
                        <div class="fin-row" style="border-top:2px solid var(--border);margin-top:4px;padding-top:12px;">
                            <span style="font-weight:600">Profit (lună est.)</span>
                            <span class="fin-val" style="font-size:16px;color:<?= $profit_month >= 0 ? '#10b981' : '#ef4444' ?>"><?= number_format($profit_month, 0, '.', ' ') ?> L</span>
                        </div>
                    </ul>
                </div>
            </div>
        </div>

    </div><!-- /content-scroll -->
</main>
</body>
</html>
