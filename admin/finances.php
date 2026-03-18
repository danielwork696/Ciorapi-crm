<?php
if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: index.php');
    exit;
}

require_once '../db/config.php';
require_once __DIR__ . '/includes/constants.php';

// ─── Settings ─────────────────────────────────────────────────────────────────
$stmt = $pdo->query('SELECT * FROM settings WHERE id = 1');
$settings = $stmt->fetch(PDO::FETCH_ASSOC);
$starting_capital = $settings ? (float)($settings['starting_capital_mdl'] ?? 0) : 0;
$current_usd_rate = $settings ? (float)($settings['usd_to_mdl'] ?? 17.50) : 17.50;

// ─── Monthly settings overrides ───────────────────────────────────────────────
$monthly_settings = [];
try {
    foreach ($pdo->query('SELECT * FROM monthly_settings')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $monthly_settings[$r['month_id']] = $r;
    }
} catch (Exception $e) {}

// ─── Revenue by status ────────────────────────────────────────────────────────
function sumOrders($pdo, $condition) {
    $st = $pdo->query("SELECT COALESCE(SUM(total_due),0) as s, COUNT(id) as c FROM orders WHERE {$condition}");
    return $st->fetch(PDO::FETCH_ASSOC);
}
$rev_delivered  = sumOrders($pdo, "status = 'Livrat'");
$rev_pending    = sumOrders($pdo, "status IN ('Confirmat','Împachetat')");

// Bani în tranzit = total_due minus costul intern de livrare (ce plătim curierului)
$transit_row = $pdo->query("
    SELECT
        COALESCE(SUM(total_due), 0) as s_gross,
        COALESCE(SUM(delivery_cost_internal), 0) as s_delivery,
        COALESCE(SUM(total_due - COALESCE(delivery_cost_internal, 0)), 0) as s_net,
        COUNT(id) as c
    FROM orders WHERE status = 'Transmis curierului'
")->fetch(PDO::FETCH_ASSOC);

$total_revenue_mdl        = (float)$rev_delivered['s'];
$revenue_in_transit       = (float)$transit_row['s_net'];    // net (fără cost livrare)
$revenue_in_transit_gross = (float)$transit_row['s_gross'];  // brut (pentru referință)
$revenue_in_transit_delivery = (float)$transit_row['s_delivery']; // cost livrare tranzit
$revenue_pending          = (float)$rev_pending['s'];
$delivered_count          = (int)$rev_delivered['c'];

// ─── Ramburs (cash collected vs still at courier) ─────────────────────────────
$ramburs_collected_mdl = 0;
$ramburs_pending_mdl = 0;
try {
    $rc = $pdo->query("SELECT COALESCE(SUM(total_due),0) as s FROM orders WHERE status = 'Livrat' AND ramburs_collected_at IS NOT NULL")->fetch(PDO::FETCH_ASSOC);
    $ramburs_collected_mdl = (float)$rc['s'];
    $ramburs_pending_mdl = $total_revenue_mdl - $ramburs_collected_mdl;
} catch (Exception $e) {
    $ramburs_pending_mdl = $total_revenue_mdl;
}

// ─── Ads & Returns ────────────────────────────────────────────────────────────
$total_ads_usd = 0; $total_returns_mdl = 0;
try {
    $d = $pdo->query('SELECT SUM(ads_spend) as a, SUM(retur) as r FROM analytics')->fetch(PDO::FETCH_ASSOC);
    if ($d) { $total_ads_usd = (float)$d['a']; $total_returns_mdl = (float)$d['r']; }
} catch (Exception $e) {}
$total_ads_mdl = $total_ads_usd * $current_usd_rate;

// ─── Inventory costs ──────────────────────────────────────────────────────────
$total_inventory_cost_mdl = 0;
try {
    $restocks = $pdo->query('SELECT * FROM restocks')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($restocks as $r) {
        $pairs = (int)$r['white_36_40'] + (int)$r['white_41_45'] + (int)$r['black_36_40'] + (int)$r['black_41_45'];
        $total_inventory_cost_mdl += ($pairs * (float)$r['cost_per_pair_usd'] * (float)$r['usd_to_mdl']) + ($pairs * (float)$r['delivery_total_mdl']);
    }
} catch (Exception $e) {}

// ─── Custom expenses ──────────────────────────────────────────────────────────
$total_custom_expenses_mdl = 0;
$expenses_list = [];
try {
    $stmt = $pdo->query('SELECT * FROM expenses ORDER BY created_at DESC');
    $expenses_list = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($expenses_list as $exp) { $total_custom_expenses_mdl += (float)$exp['amount_mdl']; }
} catch (Exception $e) {}

// ─── Internal delivery costs (what owner pays courier) ────────────────────────────────────────
$total_delivery_cost_mdl = 0;
try {
    $st = $pdo->query("SELECT COALESCE(SUM(delivery_cost_internal),0) as s FROM orders WHERE status = 'Livrat'");
    $total_delivery_cost_mdl = (float)$st->fetch(PDO::FETCH_ASSOC)['s'];
} catch (Exception $e) {}

// ─── P&L math ─────────────────────────────────────────────────────────────────────────────────────
$total_expenses = $total_inventory_cost_mdl + $total_ads_mdl + $total_returns_mdl + $total_custom_expenses_mdl + $total_delivery_cost_mdl;
$net_profit = $total_revenue_mdl - $total_expenses;
$current_business_balance = $starting_capital + $net_profit;
$roi = $total_expenses > 0 ? ($net_profit / $total_expenses) * 100 : 0;
$avg_check = $delivered_count > 0 ? $total_revenue_mdl / $delivered_count : 0;
$margin_pct = $total_revenue_mdl > 0 ? ($net_profit / $total_revenue_mdl) * 100 : 0;

// ─── Monthly P&L data for charts and table ────────────────────────────────────
$ru_months = [1=>"Ian",2=>"Feb",3=>"Mar",4=>"Apr",5=>"Mai",6=>"Iun",7=>"Iul",8=>"Aug",9=>"Sep",10=>"Oct",11=>"Noi",12=>"Dec"];
$ru_months_full = [1=>"Ianuarie",2=>"Februarie",3=>"Martie",4=>"Aprilie",5=>"Mai",6=>"Iunie",7=>"Iulie",8=>"August",9=>"Septembrie",10=>"Octombrie",11=>"Noiembrie",12=>"Decembrie"];

// Revenue by month (delivered only)
$monthly_revenue = [];
try {
    $st = $pdo->query("SELECT DATE_FORMAT(created_at, '%Y-%m') as m, SUM(total_due) as s, COUNT(id) as c FROM orders WHERE status = 'Livrat' GROUP BY m ORDER BY m");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $monthly_revenue[$r['m']] = $r;
} catch (Exception $e) {}

// Ads + returns by month
$monthly_ads = [];
try {
    $st = $pdo->query("SELECT DATE_FORMAT(date_id, '%Y-%m') as m, SUM(ads_spend) as ads, SUM(retur) as ret FROM analytics GROUP BY m ORDER BY m");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $monthly_ads[$r['m']] = $r;
} catch (Exception $e) {}

// Custom expenses by month
$monthly_custom = [];
try {
    $st = $pdo->query("SELECT DATE_FORMAT(created_at, '%Y-%m') as m, SUM(amount_mdl) as s FROM expenses GROUP BY m ORDER BY m");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $monthly_custom[$r['m']] = $r;
} catch (Exception $e) {}

// Inventory by month
$monthly_inventory = [];
try {
    $st = $pdo->query("SELECT DATE_FORMAT(created_at, '%Y-%m') as m, white_36_40, white_41_45, black_36_40, black_41_45, cost_per_pair_usd, usd_to_mdl, delivery_total_mdl FROM restocks ORDER BY created_at");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $mk = $r['m'];
        $pairs = (int)$r['white_36_40'] + (int)$r['white_41_45'] + (int)$r['black_36_40'] + (int)$r['black_41_45'];
        $cost = ($pairs * (float)$r['cost_per_pair_usd'] * (float)$r['usd_to_mdl']) + ($pairs * (float)$r['delivery_total_mdl']);
        $monthly_inventory[$mk] = ($monthly_inventory[$mk] ?? 0) + $cost;
    }
} catch (Exception $e) {}

// Internal delivery costs by month (what owner pays courier)
$monthly_delivery = [];
try {
    $st = $pdo->query("SELECT DATE_FORMAT(created_at, '%Y-%m') as m, SUM(delivery_cost_internal) as s FROM orders WHERE status = 'Livrat' GROUP BY m ORDER BY m");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $monthly_delivery[$r['m']] = (float)$r['s'];
} catch (Exception $e) {}

// Collect all distinct months
$all_month_keys = array_unique(array_merge(
    array_keys($monthly_revenue), array_keys($monthly_ads),
    array_keys($monthly_custom), array_keys($monthly_inventory),
    array_keys($monthly_delivery)
));
sort($all_month_keys);

// Build full monthly P&L array
$monthly_pnl = [];
foreach ($all_month_keys as $mk) {
    $usd_rate = isset($monthly_settings[$mk]) ? (float)$monthly_settings[$mk]['usd_to_mdl'] : $current_usd_rate;
    $rev  = isset($monthly_revenue[$mk]) ? (float)$monthly_revenue[$mk]['s'] : 0;
    $cnt  = isset($monthly_revenue[$mk]) ? (int)$monthly_revenue[$mk]['c'] : 0;
    $ads  = isset($monthly_ads[$mk]) ? (float)$monthly_ads[$mk]['ads'] * $usd_rate : 0;
    $ret  = isset($monthly_ads[$mk]) ? (float)$monthly_ads[$mk]['ret'] : 0;
    $inv  = $monthly_inventory[$mk] ?? 0;
    $cust = isset($monthly_custom[$mk]) ? (float)$monthly_custom[$mk]['s'] : 0;
    $dlvr = $monthly_delivery[$mk] ?? 0;
    $exp  = $inv + $ads + $ret + $cust + $dlvr;
    $profit = $rev - $exp;
    
    $parts = explode('-', $mk);
    $label = $ru_months[(int)$parts[1]] . ' ' . $parts[0];
    
    $monthly_pnl[] = [
        'key' => $mk, 'label' => $label,
        'revenue' => round($rev), 'orders' => $cnt,
        'inventory' => round($inv), 'ads' => round($ads),
        'returns' => round($ret), 'custom' => round($cust),
        'delivery' => round($dlvr),
        'expenses' => round($exp), 'profit' => round($profit),
    ];
}

// Expense breakdown for donut chart
$expense_breakdown = [
    'Marfă și logistică' => round($total_inventory_cost_mdl),
    'Marketing (Ads)' => round($total_ads_mdl),
    'Retururi' => round($total_returns_mdl),
    'Livrare comenzi' => round($total_delivery_cost_mdl),
    'Alte cheltuieli' => round($total_custom_expenses_mdl),
];

$page_title      = 'Finanțe — Socks CRM';
$page_extra_head = <<<'ADMINHEAD'
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js"></script>
    <style>
        /* ── Finanțe: stiluri unice (comune — în admin.css) ── */

        /* ── KPI grid (6-column) ── */
        .kpi-grid { display: grid; grid-template-columns: repeat(6, 1fr); gap: 14px; margin-bottom: 22px; }

        /* ── Charts row (3-column) ── */
        .charts-row { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 16px; margin-bottom: 22px; }

        /* ── Panels ── */
        .panels-row { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-bottom: 22px; }
        .panel { background: var(--card-bg); border: 1px solid var(--border); border-radius: 12px; overflow: hidden; display: flex; flex-direction: column; }
        .panel-head { padding: 16px 20px; border-bottom: 1px solid var(--border); display: flex; justify-content: space-between; align-items: center; }
        .panel-head h3 { font-size: 15px; font-weight: 600; }
        .panel-body { padding: 16px 20px; flex: 1; }

        /* ── P&L breakdown ── */
        .pl-section-label { font-size: 10px; font-weight: 600; text-transform: uppercase; letter-spacing: .06em; color: var(--text-muted); margin: 12px 0 6px; }
        .pl-row { display: flex; justify-content: space-between; align-items: center; padding: 10px 0; border-bottom: 1px solid #f3f4f6; }
        .pl-row:last-child { border-bottom: none; }
        .pl-label { font-size: 14px; font-weight: 500; display: flex; align-items: center; gap: 8px; }
        .pl-val { font-size: 14px; font-weight: 600; }
        .pl-total { border-top: 2px solid var(--border); padding-top: 14px; margin-top: 8px; }
        .pl-total .pl-label { font-size: 15px; font-weight: 700; }
        .pl-total .pl-val { font-size: 16px; }

        /* ── Expenses table ── */
        .exp-table-wrap { max-height: 380px; overflow-y: auto; }

        /* ── Monthly P&L table ── */
        .pnl-table-wrap { overflow-x: auto; margin-bottom: 22px; }
        .pnl-table { background: var(--card-bg); border: 1px solid var(--border); border-radius: 12px; overflow: hidden; }
        .pnl-table table { font-size: 13px; }
        .pnl-table thead th { text-align: right; }
        .pnl-table thead th:first-child { text-align: left; }
        .pnl-table tbody td { text-align: right; font-variant-numeric: tabular-nums; }
        .pnl-table tbody td:first-child { text-align: left; font-weight: 600; }
        .pnl-table .row-label { background: #f9fafb; font-weight: 600; color: var(--text-muted); font-size: 11px; text-transform: uppercase; }
        .pnl-table .row-total td { background: #f0fdf4; font-weight: 700; border-top: 2px solid var(--border); }

        /* ── Confirm dialog ── */
        .confirm-overlay { position: fixed; inset: 0; background: rgba(0,0,0,.45); display: flex; align-items: center; justify-content: center; z-index: 1100; opacity: 0; pointer-events: none; transition: opacity .2s; }
        .confirm-overlay.active { opacity: 1; pointer-events: auto; }
        .confirm-box { background: white; width: 360px; border-radius: 12px; padding: 24px; box-shadow: 0 20px 25px -5px rgba(0,0,0,.1); text-align: center; }
        .confirm-box p { font-size: 15px; margin: 0 0 20px; line-height: 1.5; }
        .confirm-btns { display: flex; gap: 10px; justify-content: center; }
    </style>
ADMINHEAD;
include __DIR__ . '/includes/head.php';
?>

<?php $active_page = 'finances'; include __DIR__ . '/includes/sidebar.php'; ?>

<div class="main-content">
    <div class="topbar">
        <div class="page-title">Gestionare Finanțe</div>
        <div class="topbar-right">
            <button class="btn-icon" onclick="openCapitalModal()">
                <svg width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.6 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.6a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
                Capital
            </button>
        </div>
    </div>

    <div class="content-scroll">

        <!-- ── KPI Cards ───────────────────────────────────────────── -->
        <div class="kpi-grid">
            <div class="kpi-card">
                <div class="kpi-label">Balanța afacerii</div>
                <div class="kpi-value" style="color:var(--primary)"><?= number_format($current_business_balance, 0, ',', ' ') ?> <span class="kpi-unit">MDL</span></div>
                <div class="kpi-sub">Capital <?= number_format($starting_capital, 0, ',', ' ') ?> + profit</div>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">Venituri (livrate)</div>
                <div class="kpi-value text-green"><?= number_format($total_revenue_mdl, 0, ',', ' ') ?> <span class="kpi-unit">MDL</span></div>
                <div class="kpi-sub"><?= $delivered_count ?> comenzi livrate</div>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">Total cheltuieli</div>
                <div class="kpi-value text-red"><?= number_format($total_expenses, 0, ',', ' ') ?> <span class="kpi-unit">MDL</span></div>
                <div class="kpi-sub">Marfă + publicitate + retururi + altele</div>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">Profit net</div>
                <div class="kpi-value" style="color:<?= $net_profit >= 0 ? '#166534' : '#991b1b' ?>"><?= $net_profit > 0 ? '+' : '' ?><?= number_format($net_profit, 0, ',', ' ') ?> <span class="kpi-unit">MDL</span></div>
                <div class="kpi-sub">Marjă: <?= number_format($margin_pct, 1) ?>%</div>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">Cec mediu</div>
                <div class="kpi-value"><?= number_format($avg_check, 0, ',', ' ') ?> <span class="kpi-unit">MDL</span></div>
                <div class="kpi-sub">Per comandă livrată</div>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">ROI</div>
                <div class="kpi-value" style="color:<?= $roi >= 0 ? '#166534' : '#991b1b' ?>"><?= number_format($roi, 1) ?>%</div>
                <div class="kpi-sub">Randamentul investiției</div>
            </div>
        </div>

        <!-- ── Charts ──────────────────────────────────────────────── -->
        <div class="charts-row">
            <div class="chart-card">
                <div class="chart-title">Venituri vs Cheltuieli pe luni</div>
                <div class="chart-wrap"><canvas id="chart-rev-exp"></canvas></div>
            </div>
            <div class="chart-card">
                <div class="chart-title">Profit pe luni</div>
                <div class="chart-wrap"><canvas id="chart-profit"></canvas></div>
            </div>
            <div class="chart-card">
                <div class="chart-title">Structura cheltuielilor</div>
                <div class="chart-wrap"><canvas id="chart-donut"></canvas></div>
            </div>
        </div>

        <!-- ── P&L panel + Expenses registry ── -->
        <div class="panels-row">
            <!-- P&L Breakdown -->
            <div class="panel">
                <div class="panel-head">
                    <h3>P&L (Profit și pierderi)</h3>
                </div>
                <div class="panel-body">
                    <div class="pl-section-label">Venituri (Inflow)</div>
                    <div class="pl-row">
                        <span class="pl-label">✅ Livrat</span>
                        <span class="pl-val text-green">+<?= number_format($total_revenue_mdl, 0, ',', ' ') ?> MDL</span>
                    </div>
                    <div class="pl-row" style="padding-left:24px;font-size:12px;">
                        <span class="pl-label" style="color:var(--text-muted);">💰 Ramburs încasat</span>
                        <span class="pl-val" style="color:#166534;font-size:12px;"><?= number_format($ramburs_collected_mdl, 0, ',', ' ') ?> MDL</span>
                    </div>
                    <div class="pl-row" style="padding-left:24px;font-size:12px;">
                        <span class="pl-label" style="color:var(--text-muted);">⏳ La curier (MUVI)</span>
                        <span class="pl-val" style="color:#b45309;font-size:12px;"><?= number_format($ramburs_pending_mdl, 0, ',', ' ') ?> MDL</span>
                    </div>
                    <div class="pl-row">
                        <span class="pl-label">🚚 În tranzit (curier)</span>
                        <span class="pl-val text-orange"><?= number_format($revenue_in_transit, 0, ',', ' ') ?> MDL</span>
                    </div>
                    <?php if ($revenue_in_transit_delivery > 0): ?>
                    <div class="pl-row" style="padding-left:24px;font-size:12px;">
                        <span class="pl-label" style="color:var(--text-muted);">📦 Brut (total_due)</span>
                        <span class="pl-val" style="color:#b45309;font-size:12px;"><?= number_format($revenue_in_transit_gross, 0, ',', ' ') ?> MDL</span>
                    </div>
                    <div class="pl-row" style="padding-left:24px;font-size:12px;">
                        <span class="pl-label" style="color:var(--text-muted);">🚛 Cost intern livrare</span>
                        <span class="pl-val" style="color:#ef4444;font-size:12px;">-<?= number_format($revenue_in_transit_delivery, 0, ',', ' ') ?> MDL</span>
                    </div>
                    <?php endif; ?>
                    <div class="pl-row">
                        <span class="pl-label">📋 Așteaptă expedierea</span>
                        <span class="pl-val text-muted"><?= number_format($revenue_pending, 0, ',', ' ') ?> MDL</span>
                    </div>

                    <div class="pl-section-label" style="margin-top:16px;">Cheltuieli (Outflow)</div>
                    <div class="pl-row">
                        <span class="pl-label">📦 Marfă și logistică</span>
                        <span class="pl-val text-red">-<?= number_format($total_inventory_cost_mdl, 0, ',', ' ') ?> MDL</span>
                    </div>
                    <div class="pl-row">
                        <span class="pl-label">📢 Marketing (Ads)</span>
                        <span class="pl-val text-red">-<?= number_format($total_ads_mdl, 0, ',', ' ') ?> MDL</span>
                    </div>
                    <div class="pl-row">
                        <span class="pl-label">↩️ Retururi</span>
                        <span class="pl-val text-red">-<?= number_format($total_returns_mdl, 0, ',', ' ') ?> MDL</span>
                    </div>
                    <div class="pl-row">
                        <span class="pl-label">🚚 Livrare comenzi</span>
                        <span class="pl-val text-red">-<?= number_format($total_delivery_cost_mdl, 0, ',', ' ') ?> MDL</span>
                    </div>
                    <div class="pl-row">
                        <span class="pl-label">🏢 Alte cheltuieli</span>
                        <span class="pl-val text-red">-<?= number_format($total_custom_expenses_mdl, 0, ',', ' ') ?> MDL</span>
                    </div>

                    <div class="pl-row pl-total">
                        <span class="pl-label">Total cheltuieli</span>
                        <span class="pl-val text-red" style="font-size:17px;">-<?= number_format($total_expenses, 0, ',', ' ') ?> MDL</span>
                    </div>
                    <div class="pl-row pl-total" style="border-top:none; padding-top:6px;">
                        <span class="pl-label" style="font-size:16px;">NET PROFIT</span>
                        <span class="pl-val" style="font-size:18px; color:<?= $net_profit >= 0 ? '#166534' : '#991b1b' ?>;"><?= $net_profit > 0 ? '+' : '' ?><?= number_format($net_profit, 0, ',', ' ') ?> MDL</span>
                    </div>
                </div>
            </div>

            <!-- Expenses Registry -->
            <div class="panel">
                <div class="panel-head">
                    <h3>Registru cheltuieli</h3>
                    <button class="btn-primary btn-sm" onclick="openExpenseModal()">+ Adaugă</button>
                </div>
                <div class="exp-table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Data / Descriere</th>
                                <th>Sumă</th>
                                <th>Categorie</th>
                                <th style="width:40px;"></th>
                            </tr>
                        </thead>
                        <tbody id="expenses-tbody">
                            <?php if (empty($expenses_list)): ?>
                                <tr id="no-expenses"><td colspan="4" style="text-align:center; padding:30px; color:var(--text-muted);">Nu sunt cheltuieli înregistrate</td></tr>
                            <?php else: ?>
                                <?php foreach ($expenses_list as $exp): ?>
                                <tr data-id="<?= (int)$exp['id'] ?>">
                                    <td>
                                        <div style="font-weight:500; font-size:13px;"><?= date('d.m.Y', strtotime($exp['created_at'])) ?></div>
                                        <div style="font-size:11px; color:var(--text-muted);"><?= htmlspecialchars($exp['description']) ?></div>
                                    </td>
                                    <td style="color:#991b1b; font-weight:600; white-space:nowrap;">-<?= number_format($exp['amount_mdl'], 0, ',', ' ') ?> MDL</td>
                                    <td><span class="badge"><?= htmlspecialchars($exp['category']) ?></span></td>
                                    <td><button class="btn-del" onclick="confirmDeleteExpense(<?= (int)$exp['id'] ?>)" title="Șterge">✕</button></td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- ── Monthly P&L Table ──────────────────────────────────── -->
        <?php if (count($monthly_pnl) > 1): ?>
        <div class="pnl-table-wrap">
            <div class="pnl-table">
                <table>
                    <thead>
                        <tr>
                            <th>Articol</th>
                            <?php foreach ($monthly_pnl as $mp): ?>
                                <th><?= $mp['label'] ?></th>
                            <?php endforeach; ?>
                            <th style="background:#eef2ff;">Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="row-label"><td colspan="<?= count($monthly_pnl) + 2 ?>">Venituri</td></tr>
                        <tr>
                            <td>Venituri</td>
                            <?php $sum = 0; foreach ($monthly_pnl as $mp): $sum += $mp['revenue']; ?>
                                <td class="text-green"><?= number_format($mp['revenue'], 0, ',', ' ') ?></td>
                            <?php endforeach; ?>
                            <td style="background:#eef2ff; font-weight:700;" class="text-green"><?= number_format($sum, 0, ',', ' ') ?></td>
                        </tr>
                        <tr class="row-label"><td colspan="<?= count($monthly_pnl) + 2 ?>">Cheltuieli</td></tr>
                        <tr>
                            <td>Marfă și logistică</td>
                            <?php $sum = 0; foreach ($monthly_pnl as $mp): $sum += $mp['inventory']; ?>
                                <td class="text-red"><?= $mp['inventory'] ? number_format($mp['inventory'], 0, ',', ' ') : '—' ?></td>
                            <?php endforeach; ?>
                            <td style="background:#eef2ff; font-weight:700;" class="text-red"><?= number_format($sum, 0, ',', ' ') ?></td>
                        </tr>
                        <tr>
                            <td>Marketing (Ads)</td>
                            <?php $sum = 0; foreach ($monthly_pnl as $mp): $sum += $mp['ads']; ?>
                                <td class="text-red"><?= $mp['ads'] ? number_format($mp['ads'], 0, ',', ' ') : '—' ?></td>
                            <?php endforeach; ?>
                            <td style="background:#eef2ff; font-weight:700;" class="text-red"><?= number_format($sum, 0, ',', ' ') ?></td>
                        </tr>
                        <tr>
                            <td>Retururi</td>
                            <?php $sum = 0; foreach ($monthly_pnl as $mp): $sum += $mp['returns']; ?>
                                <td class="text-red"><?= $mp['returns'] ? number_format($mp['returns'], 0, ',', ' ') : '—' ?></td>
                            <?php endforeach; ?>
                            <td style="background:#eef2ff; font-weight:700;" class="text-red"><?= number_format($sum, 0, ',', ' ') ?></td>
                        </tr>
                        <tr>
                            <td>Alte cheltuieli</td>
                            <?php $sum = 0; foreach ($monthly_pnl as $mp): $sum += $mp['custom']; ?>
                                <td class="text-red"><?= $mp['custom'] ? number_format($mp['custom'], 0, ',', ' ') : '—' ?></td>
                            <?php endforeach; ?>
                            <td style="background:#eef2ff; font-weight:700;" class="text-red"><?= number_format($sum, 0, ',', ' ') ?></td>
                        </tr>
                        <tr>
                            <td>Livrare comenzi</td>
                            <?php $sum = 0; foreach ($monthly_pnl as $mp): $sum += $mp['delivery']; ?>
                                <td class="text-red"><?= $mp['delivery'] ? number_format($mp['delivery'], 0, ',', ' ') : '—' ?></td>
                            <?php endforeach; ?>
                            <td style="background:#eef2ff; font-weight:700;" class="text-red"><?= number_format($sum, 0, ',', ' ') ?></td>
                        </tr>
                        <tr class="row-total">
                            <td>Profit net</td>
                            <?php $sum = 0; foreach ($monthly_pnl as $mp): $sum += $mp['profit']; ?>
                                <td style="color:<?= $mp['profit'] >= 0 ? '#166534' : '#991b1b' ?>;"><?= ($mp['profit'] > 0 ? '+' : '') . number_format($mp['profit'], 0, ',', ' ') ?></td>
                            <?php endforeach; ?>
                            <td style="background:#eef2ff; color:<?= $sum >= 0 ? '#166534' : '#991b1b' ?>;"><?= ($sum > 0 ? '+' : '') . number_format($sum, 0, ',', ' ') ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>

    </div>
</div>

<!-- ── Capital Modal ── -->
<div class="modal-overlay" id="capital-modal">
    <div class="modal">
        <div class="modal-head">
            <h3>Setări Capital</h3>
            <button class="modal-close" onclick="closeModal('capital-modal')">✕</button>
        </div>
        <form onsubmit="submitCapital(event)">
            <div class="modal-body">
                <div class="form-hint" style="margin-top:0; margin-bottom:16px;">Capitalul inițial — banii cu care a început afacerea. Necesar pentru calculul balanței și ROI.</div>
                <div class="form-group">
                    <label class="form-label">Capital inițial (MDL)</label>
                    <input type="number" step="1" class="form-input" id="c_capital" value="<?= $starting_capital ?>" required>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn-cancel" onclick="closeModal('capital-modal')">Anulare</button>
                <button type="submit" class="btn-primary" id="btn-submit-capital">Salvează</button>
            </div>
        </form>
    </div>
</div>

<!-- ── Expense Modal ── -->
<div class="modal-overlay" id="expense-modal">
    <div class="modal">
        <div class="modal-head">
            <h3>Adaugă cheltuială</h3>
            <button class="modal-close" onclick="closeModal('expense-modal')">✕</button>
        </div>
        <form id="expense-form" onsubmit="submitExpense(event)">
            <div class="modal-body">
                <div class="form-group">
                    <label class="form-label">Sumă (MDL)</label>
                    <input type="number" step="0.01" min="1" class="form-input" id="e_amount" required>
                </div>
                <div class="form-group">
                    <label class="form-label">Categorie</label>
                    <select class="form-input" id="e_category">
                        <option value="Salarii">Salarii</option>
                        <option value="Ambalaje">Ambalaje</option>
                        <option value="Software/Abonamente">Software / Abonamente</option>
                        <option value="Hosting/Domeniu">Hosting / Domeniu</option>
                        <option value="Transport">Transport</option>
                        <option value="Altele" selected>Altele</option>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label">Descriere</label>
                    <input type="text" class="form-input" id="e_desc" placeholder="De exemplu: Plata sistem CRM">
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn-cancel" onclick="closeModal('expense-modal')">Anulare</button>
                <button type="submit" class="btn-primary" id="btn-submit-expense">Adaugă</button>
            </div>
        </form>
    </div>
</div>

<!-- ── Confirm delete ── -->
<div class="confirm-overlay" id="confirm-delete">
    <div class="confirm-box">
        <p>Ștergeți această cheltuială?</p>
        <div class="confirm-btns">
            <button class="btn-cancel" onclick="closeConfirm()">Anulare</button>
            <button class="btn-danger" id="btn-confirm-del" onclick="executeDeleteExpense()">Șterge</button>
        </div>
    </div>
</div>

<!-- ── Toast ── -->
<div class="toast" id="toast">
    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
    <span id="toast-text">Salvat</span>
</div>

<script>
// ─── Chart.js Data ────────────────────────────────────────────────────────
const MONTHLY_PNL = <?= json_encode(array_values($monthly_pnl), JSON_UNESCAPED_UNICODE) ?>;
const EXPENSE_BREAKDOWN = <?= json_encode($expense_breakdown, JSON_UNESCAPED_UNICODE) ?>;

// ─── Charts ──────────────────────────────────────────────────────────────
document.addEventListener('DOMContentLoaded', () => {
    initCharts();
});

function initCharts() {
    const labels = MONTHLY_PNL.map(m => m.label);

    // Revenue vs Expenses bar chart
    new Chart(document.getElementById('chart-rev-exp'), {
        type: 'bar',
        data: {
            labels,
            datasets: [
                { label: 'Venituri', data: MONTHLY_PNL.map(m => m.revenue), backgroundColor: '#10b981', borderRadius: 3 },
                { label: 'Cheltuieli', data: MONTHLY_PNL.map(m => m.expenses), backgroundColor: '#ef4444', borderRadius: 3 },
            ]
        },
        options: {
            responsive: true, maintainAspectRatio: false,
            plugins: { legend: { position: 'top', labels: { boxWidth: 12, font: { size: 11, family: 'Inter' } } } },
            scales: { x: { grid: { display: false }, ticks: { font: { size: 10 } } }, y: { beginAtZero: true, grid: { color: '#f3f4f6' }, ticks: { font: { size: 10 } } } },
            interaction: { intersect: false, mode: 'index' }
        }
    });

    // Profit line chart
    new Chart(document.getElementById('chart-profit'), {
        type: 'line',
        data: {
            labels,
            datasets: [{
                label: 'Profit (MDL)',
                data: MONTHLY_PNL.map(m => m.profit),
                borderColor: '#3b82f6',
                backgroundColor: 'rgba(59,130,246,.08)',
                tension: .3,
                fill: true,
                pointRadius: 4,
                pointBackgroundColor: MONTHLY_PNL.map(m => m.profit >= 0 ? '#10b981' : '#ef4444'),
                borderWidth: 2,
            }]
        },
        options: {
            responsive: true, maintainAspectRatio: false,
            plugins: { legend: { display: false } },
            scales: { x: { grid: { display: false }, ticks: { font: { size: 10 } } }, y: { grid: { color: '#f3f4f6' }, ticks: { font: { size: 10 } } } },
            interaction: { intersect: false, mode: 'index' }
        }
    });

    // Donut chart
    const donutLabels = Object.keys(EXPENSE_BREAKDOWN);
    const donutData = Object.values(EXPENSE_BREAKDOWN);
    const donutColors = ['#f59e0b', '#ef4444', '#8b5cf6', '#6b7280'];

    new Chart(document.getElementById('chart-donut'), {
        type: 'doughnut',
        data: {
            labels: donutLabels,
            datasets: [{ data: donutData, backgroundColor: donutColors, borderWidth: 0, hoverOffset: 6 }]
        },
        options: {
            responsive: true, maintainAspectRatio: false,
            cutout: '65%',
            plugins: {
                legend: { position: 'bottom', labels: { boxWidth: 10, font: { size: 11, family: 'Inter' }, padding: 12 } },
            }
        }
    });
}

// ─── Modals ──────────────────────────────────────────────────────────────
function openCapitalModal() { document.getElementById('capital-modal').classList.add('active'); }
function openExpenseModal() {
    document.getElementById('expense-form').reset();
    document.getElementById('expense-modal').classList.add('active');
}
function closeModal(id) { document.getElementById(id).classList.remove('active'); }

// ─── Submit Capital ──────────────────────────────────────────────────────
async function submitCapital(e) {
    e.preventDefault();
    const val = parseFloat(document.getElementById('c_capital').value) || 0;
    const btn = document.getElementById('btn-submit-capital');
    btn.textContent = '...'; btn.disabled = true;
    try {
        const res = await fetch('api/save_finances.php', {
            method: 'POST', headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({ starting_capital_mdl: val })
        });
        const data = await res.json();
        if (data.success) location.reload();
        else alert(data.message || 'Eroare');
    } catch(err) { alert('Eroare de conexiune'); }
    finally { btn.textContent = 'Salvează'; btn.disabled = false; }
}

// ─── Submit Expense ──────────────────────────────────────────────────────
async function submitExpense(e) {
    e.preventDefault();
    const amt = parseFloat(document.getElementById('e_amount').value) || 0;
    const cat = document.getElementById('e_category').value;
    const desc = document.getElementById('e_desc').value.trim();
    const btn = document.getElementById('btn-submit-expense');
    btn.textContent = '...'; btn.disabled = true;
    try {
        const res = await fetch('api/save_finances.php', {
            method: 'POST', headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({ action: 'add_expense', amount_mdl: amt, category: cat, description: desc })
        });
        const data = await res.json();
        if (data.success) location.reload();
        else alert(data.message || 'Eroare');
    } catch(err) { alert('Eroare de conexiune'); }
    finally { btn.textContent = 'Adaugă'; btn.disabled = false; }
}

// ─── Delete Expense ──────────────────────────────────────────────────────
let deleteExpenseId = null;
function confirmDeleteExpense(id) {
    deleteExpenseId = id;
    document.getElementById('confirm-delete').classList.add('active');
}
function closeConfirm() {
    deleteExpenseId = null;
    document.getElementById('confirm-delete').classList.remove('active');
}
async function executeDeleteExpense() {
    if (!deleteExpenseId) return;
    const btn = document.getElementById('btn-confirm-del');
    btn.textContent = '...'; btn.disabled = true;
    try {
        const res = await fetch('api/save_finances.php', {
            method: 'POST', headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({ action: 'delete_expense', expense_id: deleteExpenseId })
        });
        const data = await res.json();
        if (data.success) location.reload();
        else alert(data.message || 'Eroare');
    } catch(err) { alert('Eroare de conexiune'); }
    finally { btn.textContent = 'Șterge'; btn.disabled = false; closeConfirm(); }
}

// ─── Toast ──────────────────────────────────────────────────────────────
let toastTimeout;
function showToast(text = 'Salvat') {
    clearTimeout(toastTimeout);
    document.getElementById('toast-text').textContent = text;
    document.getElementById('toast').classList.add('show');
    toastTimeout = setTimeout(() => document.getElementById('toast').classList.remove('show'), 2000);
}

// ─── Keyboard ────────────────────────────────────────────────────────────
document.addEventListener('keydown', e => {
    if (e.key === 'Escape') {
        closeModal('capital-modal');
        closeModal('expense-modal');
        closeConfirm();
    }
});
</script>
</body>
</html>
