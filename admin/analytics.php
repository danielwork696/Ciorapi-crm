<?php
if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header("Location: index.php");
    exit;
}

require_once __DIR__ . '/../db/config.php';
require_once __DIR__ . '/includes/constants.php';

// ─── Global settings ────────────────────────────────────────────────────────
try {
    $settings = $pdo->query('SELECT * FROM settings WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
    if (!$settings) $settings = ['usd_to_mdl' => 17.50, 'cost_ciorap' => 1.05];
} catch (Exception $e) {
    $settings = ['usd_to_mdl' => 17.50, 'cost_ciorap' => 1.05];
}
$USD_TO_MDL  = (float)$settings['usd_to_mdl'];
$COST_CIORAP = (float)$settings['cost_ciorap'];

// ─── Purchase cost per pair by month from restocks ──────────────────────────
// Builds: $monthly_cost_mdl['2025-03'] = 28.50 (weighted avg MDL/pair for that month)
$monthly_cost_mdl = [];
$has_restocks = false;
try {
    $rs = $pdo->query("SELECT DATE_FORMAT(created_at, '%Y-%m') as m, white_36_40, white_41_45, black_36_40, black_41_45, cost_per_pair_usd, usd_to_mdl, delivery_total_mdl FROM restocks ORDER BY created_at")->fetchAll(PDO::FETCH_ASSOC);
    $tmp = []; // m => [totalCost, totalPairs]
    foreach ($rs as $r) {
        $p = (int)$r['white_36_40'] + (int)$r['white_41_45'] + (int)$r['black_36_40'] + (int)$r['black_41_45'];
        if ($p > 0) {
            $cost = $p * (float)$r['cost_per_pair_usd'] * (float)$r['usd_to_mdl'] + $p * (float)$r['delivery_total_mdl'];
            if (!isset($tmp[$r['m']])) $tmp[$r['m']] = [0, 0];
            $tmp[$r['m']][0] += $cost;
            $tmp[$r['m']][1] += $p;
        }
    }
    foreach ($tmp as $m => $v) {
        $monthly_cost_mdl[$m] = round($v[0] / $v[1], 2);
    }
    $has_restocks = !empty($monthly_cost_mdl);
} catch (Exception $e) {}

// ─── Monthly settings overrides ─────────────────────────────────────────────
$monthly_settings = [];
try {
    foreach ($pdo->query('SELECT * FROM monthly_settings')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $monthly_settings[$r['month_id']] = $r;
    }
} catch (Exception $e) {}

// ─── Real orders by day (excluding returned) ────────────────────────────────
$real_orders_lookup = [];
try {
    $ph = implode(',', array_fill(0, count(STATUSES_RETURNED), '?'));
    $st = $pdo->prepare("SELECT DATE(created_at) as d, COUNT(id) as c, SUM(total_pairs) as p, SUM(total_due) as revenue, SUM(delivery_cost_internal) as dlvr FROM orders WHERE status NOT IN ({$ph}) GROUP BY DATE(created_at)");
    $st->execute(STATUSES_RETURNED);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $real_orders_lookup[$r['d']] = $r;
} catch (Exception $e) {}

// ─── Manual analytics data (ads, retur) ─────────────────────────────────────
$manual_lookup = [];
try {
    foreach ($pdo->query('SELECT * FROM analytics ORDER BY date_id DESC')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $manual_lookup[$r['date_id']] = $r;
    }
} catch (Exception $e) {}

// ─── Determine date range ───────────────────────────────────────────────────
try {
    $d1 = $pdo->query("SELECT MIN(date_id) as m FROM analytics")->fetch()['m'] ?? date('Y-m-d');
    $d2 = $pdo->query("SELECT MIN(DATE(created_at)) as m FROM orders")->fetch()['m'] ?? date('Y-m-d');
    $minDate = min($d1, $d2);
} catch (Exception $e) { $minDate = date('Y-m-d'); }

$startMonth = new DateTime(date('Y-m-01', strtotime($minDate)));
$endMonth   = new DateTime(date('Y-m-01'));

$ru_months = [1=>"Ianuarie",2=>"Februarie",3=>"Martie",4=>"Aprilie",5=>"Mai",6=>"Iunie",
              7=>"Iulie",8=>"August",9=>"Septembrie",10=>"Octombrie",11=>"Noiembrie",12=>"Decembrie"];

// ─── Build months array (newest first, max 12) ─────────────────────────────
$months_data = [];
$current = clone $endMonth;
while ($current >= $startMonth && count($months_data) < 12) {
    $year      = (int)$current->format('Y');
    $month_num = (int)$current->format('m');
    $month_key = $current->format('Y-m');

    $month_usd  = $USD_TO_MDL;
    $month_cost = $COST_CIORAP;
    $is_overridden = false;
    if (isset($monthly_settings[$month_key])) {
        $month_usd  = (float)$monthly_settings[$month_key]['usd_to_mdl'];
        $month_cost = (float)$monthly_settings[$month_key]['cost_ciorap'];
        $is_overridden = true;
    }

    // Auto cost: this month's avg, or last known, or 0 (fallback to manual)
    $auto_cost = 0;
    if (isset($monthly_cost_mdl[$month_key])) {
        $auto_cost = $monthly_cost_mdl[$month_key];
    } elseif ($has_restocks) {
        // Find latest month with restocks that is <= current month_key
        $fallback = 0;
        foreach ($monthly_cost_mdl as $mk => $v) {
            if ($mk <= $month_key) $fallback = $v;
        }
        $auto_cost = $fallback;
    }

    $days_in_month = cal_days_in_month(CAL_GREGORIAN, $month_num, $year);
    $days = [];

    for ($d = $days_in_month; $d >= 1; $d--) {
        $date_str = sprintf("%04d-%02d-%02d", $year, $month_num, $d);
        $has_orders = isset($real_orders_lookup[$date_str]);
        $has_manual = isset($manual_lookup[$date_str]);

        $days[] = [
            'raw_date'     => $date_str,
            'display_date' => sprintf("%02d.%02d", $d, $month_num),
            'comenzi'      => $has_orders ? (int)$real_orders_lookup[$date_str]['c'] : 0,
            'perechi'      => $has_orders ? (int)$real_orders_lookup[$date_str]['p'] : 0,
            'revenue'      => $has_orders ? (float)$real_orders_lookup[$date_str]['revenue'] : 0,
            'delivery_internal' => $has_orders ? (float)$real_orders_lookup[$date_str]['dlvr'] : 0,
            'ads_spend'    => $has_manual ? (float)$manual_lookup[$date_str]['ads_spend'] : 0.00,
            'retur'        => $has_manual ? (int)$manual_lookup[$date_str]['retur'] : 0,
        ];
    }

    $months_data[] = [
        'key'           => $month_key,
        'name'          => $ru_months[$month_num] . " " . $year,
        'days'          => $days,
        'month_usd'     => $month_usd,
        'month_cost'    => $month_cost,
        'is_overridden' => $is_overridden,
        'auto_cost_mdl' => $auto_cost,
    ];
    $current->modify('-1 month');
}

// ─── Build available months list for selector ───────────────────────────────
$available_months = [];
foreach ($months_data as $m) {
    $available_months[] = ['key' => $m['key'], 'name' => $m['name']];
}

$page_title      = 'Analitică — Socks CRM';
$page_extra_head = <<<'ADMINHEAD'
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js"></script>
    <style>
        /* ── Analitică: stiluri unice (comune — în admin.css) ── */

        /* ── Period selector ── */
        .period-bar { display: flex; align-items: center; gap: 8px; margin-bottom: 22px; flex-wrap: wrap; }
        .period-btn { padding: 7px 16px; border-radius: 6px; border: 1px solid var(--border); background: var(--card-bg); font-size: 13px; font-weight: 500; cursor: pointer; color: var(--text-muted); transition: all .15s; }
        .period-btn:hover { border-color: #bfdbfe; color: var(--text); }
        .period-btn.active { background: var(--primary); color: white; border-color: var(--primary); }
        .period-select { padding: 7px 12px; border: 1px solid var(--border); border-radius: 6px; font-size: 13px; background: var(--card-bg); color: var(--text); cursor: pointer; outline: none; }
        .period-select:focus { border-color: var(--primary); box-shadow: 0 0 0 3px rgba(59,130,246,.1); }
        .period-info { margin-left: auto; font-size: 12px; color: var(--text-muted); display: flex; align-items: center; gap: 6px; }
        .period-info .dot { width: 7px; height: 7px; background: var(--success); border-radius: 50%; }

        /* ── KPI grid (4-column) ── */
        .kpi-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 14px; margin-bottom: 22px; }
        .kpi-delta { font-size: 11px; font-weight: 600; margin-top: 6px; display: inline-flex; align-items: center; gap: 3px; padding: 2px 7px; border-radius: 4px; }
        .delta-up   { background: #dcfce7; color: #166534; }
        .delta-down { background: #fee2e2; color: #991b1b; }
        .delta-flat { background: #f3f4f6; color: var(--text-muted); }

        /* ── Charts row ── */
        .charts-row { display: grid; grid-template-columns: 2fr 1fr; gap: 16px; margin-bottom: 22px; }

        /* ── Table ── */
        .table-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 10px; }
        .table-header h3 { font-size: 15px; font-weight: 600; }

        .analytics-table { table-layout: fixed; width: 100%; border-collapse: collapse; font-size: 13px; }
        .analytics-table col.col-date   { width: 7%; }
        .analytics-table col.col-num    { width: 6%; }
        .analytics-table col.col-avg    { width: 8%; }
        .analytics-table col.col-money  { width: 10%; }
        .analytics-table col.col-retur  { width: 9%; }

        .analytics-table thead th { text-align: right; padding: 10px 12px; font-size: 11px; font-weight: 600; color: var(--text-muted); text-transform: uppercase; letter-spacing: .04em; border-bottom: 2px solid var(--border); background: #f9fafb; white-space: nowrap; }
        .analytics-table thead th:first-child { text-align: left; }

        .analytics-table tbody td { text-align: right; padding: 9px 12px; border-bottom: 1px solid var(--border); font-variant-numeric: tabular-nums; vertical-align: middle; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .analytics-table tbody td:first-child { text-align: left; font-weight: 600; color: #4b5563; }
        .analytics-table tbody tr:last-child td { border-bottom: none; }
        .analytics-table tbody tr:hover td { background: #fafbfc; }

        .analytics-table tfoot td { text-align: right; padding: 12px 12px; font-variant-numeric: tabular-nums; vertical-align: middle; background: #f0fdf4; font-weight: 700; border-top: 2px solid #d1d5db; font-size: 13px; white-space: nowrap; }
        .analytics-table tfoot td:first-child { text-align: left; color: #166534; }

        .cell-readonly { font-weight: 600; color: var(--text); }
        input.cell-edit { width: 100%; max-width: 80px; border: 1px solid transparent; background: transparent; text-align: right; font-family: inherit; font-size: 13px; padding: 4px 6px; border-radius: 4px; color: var(--text); font-weight: 500; transition: all .15s; box-sizing: border-box; }
        input.cell-edit:hover { border-color: #d1d5db; background: #fff; }
        input.cell-edit:focus { outline: none; background: #fff; border-color: var(--primary); box-shadow: 0 0 0 3px rgba(59,130,246,.1); }

        .val-profit { color: #166534; font-weight: 700; }
        .val-loss   { color: #991b1b; font-weight: 700; }

        /* ── Comparison ── */
        .compare-section { margin-bottom: 22px; }
        .compare-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 14px; }
        .compare-card { background: var(--card-bg); border: 1px solid var(--border); border-radius: 10px; padding: 16px 18px; }
        .cmp-label { font-size: 10px; font-weight: 600; text-transform: uppercase; letter-spacing: .05em; color: var(--text-muted); margin-bottom: 6px; }
        .cmp-row { display: flex; align-items: baseline; gap: 10px; }
        .cmp-val { font-size: 18px; font-weight: 700; }
        .cmp-vs  { font-size: 12px; color: var(--text-muted); }
        .cmp-arrow { font-size: 11px; font-weight: 600; margin-top: 4px; }
        .cmp-up   { color: #166534; }
        .cmp-down { color: #991b1b; }

        /* ── Help tooltip ── */
        .help-icon { width: 18px; height: 18px; display: inline-flex; align-items: center; justify-content: center; border-radius: 50%; background: #f3f4f6; color: var(--text-muted); font-size: 11px; font-weight: 700; cursor: help; border: 1px solid var(--border); position: relative; }
        .help-icon:hover::after { content: attr(data-tip); position: absolute; bottom: 130%; left: 50%; transform: translateX(-50%); background: #1f2937; color: white; font-size: 12px; font-weight: 400; padding: 8px 12px; border-radius: 6px; white-space: nowrap; z-index: 10; max-width: 300px; white-space: normal; line-height: 1.4; }
    </style>
ADMINHEAD;
include __DIR__ . '/includes/head.php';
?>

<?php $active_page = 'analytics'; include __DIR__ . '/includes/sidebar.php'; ?>

<div class="main-content">
    <div class="topbar">
        <div class="page-title">Analitică</div>
        <div class="topbar-right">
            <button class="btn-icon" id="btn-sync-fb" onclick="openFbSyncModal()" style="background:#1877f2;color:#fff;border-color:#1877f2;gap:6px;">
                <svg width="14" height="14" fill="currentColor" viewBox="0 0 24 24"><path d="M24 12.073c0-6.627-5.373-12-12-12s-12 5.373-12 12c0 5.99 4.388 10.954 10.125 11.854v-8.385H7.078v-3.47h3.047V9.43c0-3.007 1.792-4.669 4.533-4.669 1.312 0 2.686.235 2.686.235v2.953H15.83c-1.491 0-1.956.925-1.956 1.874v2.25h3.328l-.532 3.47h-2.796v8.385C19.612 23.027 24 18.062 24 12.073z"/></svg>
                Sync Ads
            </button>
            <button class="btn-icon" id="btn-month-settings" onclick="openMonthlySettings()" style="display:none;">
                <svg width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.6 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.6a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
                Șetări lună
            </button>
            <button class="btn-icon" onclick="openSettings()">
                <svg width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.6 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.6a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
                Setări
            </button>
        </div>
    </div>

    <div class="content-scroll">

        <!-- Period selector -->
        <div class="period-bar">
            <button class="period-btn active" data-period="month" onclick="setPeriod('month')">Luna curentă</button>
            <button class="period-btn" data-period="prev" onclick="setPeriod('prev')">Luna trecută</button>
            <button class="period-btn" data-period="quarter" onclick="setPeriod('quarter')">Trimestru</button>
            <select class="period-select" id="month-selector" onchange="setPeriod('custom')">
                <?php foreach ($available_months as $m): ?>
                    <option value="<?= $m['key'] ?>"><?= htmlspecialchars($m['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <span class="period-info">
                <span class="dot"></span>
                Comenzi din bază · Manual: publicitate și retururi
                <span class="help-icon" data-tip="Comenzile și perechile se încarcă automat din bază. Trebuie să introduceți doar cheltuielile de publicitate și sumele retururilor. CPL, ROAS și profitul se calculează automat.">?</span>
            </span>
        </div>

        <!-- KPI cards -->
        <div class="kpi-grid" id="kpi-grid">
            <div class="kpi-card">
                <div class="kpi-label">Comenzi</div>
                <div class="kpi-value" id="kpi-orders">—</div>
                <div class="kpi-delta delta-flat" id="kpi-orders-d">—</div>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">Perechi vândute</div>
                <div class="kpi-value" id="kpi-pairs">—</div>
                <div class="kpi-delta delta-flat" id="kpi-pairs-d">—</div>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">Cheltuieli publicitate</div>
                <div class="kpi-value" id="kpi-ads">—</div>
                <div class="kpi-delta delta-flat" id="kpi-ads-d">—</div>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">Cost/pereche</div>
                <div class="kpi-value" id="kpi-adpp">—</div>
                <div class="kpi-delta delta-flat" id="kpi-adpp-d">—</div>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">CPL (cost per lead)</div>
                <div class="kpi-value" id="kpi-cpl">—</div>
                <div class="kpi-delta delta-flat" id="kpi-cpl-d">—</div>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">ROAS</div>
                <div class="kpi-value" id="kpi-roas">—</div>
                <div class="kpi-delta delta-flat" id="kpi-roas-d">—</div>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">Profit/pereche</div>
                <div class="kpi-value" id="kpi-ppp">—</div>
                <div class="kpi-delta delta-flat" id="kpi-ppp-d">—</div>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">Profit net</div>
                <div class="kpi-value" id="kpi-profit">—</div>
                <div class="kpi-delta delta-flat" id="kpi-profit-d">—</div>
            </div>
        </div>

        <!-- Charts -->
        <div class="charts-row">
            <div class="chart-card">
                <div class="chart-title">Comenzi și perechi pe zile</div>
                <div class="chart-wrap"><canvas id="chart-orders"></canvas></div>
            </div>
            <div class="chart-card">
                <div class="chart-title">Publicitate vs Profit</div>
                <div class="chart-wrap"><canvas id="chart-profit"></canvas></div>
            </div>
        </div>

        <!-- Comparison with prev period -->
        <div class="compare-section" id="compare-section" style="display:none;">
            <div style="font-size:13px;font-weight:600;color:var(--text-muted);text-transform:uppercase;letter-spacing:.04em;margin-bottom:10px;" id="compare-title">Comparație cu perioada anterioară</div>
            <div class="compare-grid" id="compare-grid"></div>
        </div>

        <!-- Data table -->
        <div class="table-header">
            <h3>Date pe zile</h3>
        </div>
        <div class="table-card">
            <table class="analytics-table">
                <colgroup>
                    <col class="col-date">
                    <col class="col-num">
                    <col class="col-num">
                    <col class="col-avg">
                    <col class="col-money">
                    <col class="col-money">
                    <col class="col-money">
                    <col class="col-money">
                    <col class="col-money">
                    <col class="col-money">
                    <col class="col-retur">
                </colgroup>
                <thead>
                    <tr>
                        <th>Data</th>
                        <th>Comenzi</th>
                        <th>Perechi</th>
                        <th>Per./cmd</th>
                        <th>Publicitate</th>
                        <th>Cost/per.</th>
                        <th>CPL ($)</th>
                        <th>CPL (MDL)</th>
                        <th>Profit ($)</th>
                        <th>Profit (MDL)</th>
                        <th>Retururi</th>
                    </tr>
                </thead>
                <tbody id="table-body"></tbody>
                <tfoot>
                    <tr id="table-totals">
                        <td>Total</td>
                        <td id="t-orders">0</td>
                        <td id="t-pairs">0</td>
                        <td id="t-avg">0</td>
                        <td id="t-ads">0</td>
                        <td id="t-adpp">0</td>
                        <td id="t-cpl">0</td>
                        <td id="t-cpl-mdl">0</td>
                        <td id="t-profit-usd">0</td>
                        <td id="t-profit-mdl">0</td>
                        <td id="t-retur">0</td>
                    </tr>
                </tfoot>
            </table>
        </div>

    </div><!-- /content-scroll -->
</div><!-- /main-content -->

<!-- Settings Modal -->
<div class="modal-overlay" id="settings-modal">
    <div class="modal">
        <div class="modal-head">
            <h3 id="modal-title">Setări globale</h3>
            <button class="modal-close" onclick="closeSettings()">&#10005;</button>
        </div>
        <div class="modal-body">
            <div class="form-group">
                <label class="form-label">Curs USD → MDL</label>
                <div style="display:flex;gap:8px;align-items:center;">
                    <input type="number" step="0.01" class="form-input" id="set-usd" value="<?= $USD_TO_MDL ?>" style="flex:1;">
                    <button type="button" class="btn-save" onclick="fetchBnmRate()" id="btn-fetch-rate" style="white-space:nowrap;padding:8px 12px;" title="Preia cursul BNM">🔄 BNM</button>
                </div>
            </div>
            <div class="form-group">
                <label class="form-label">Marjă per pereche ($) <small style="color:var(--text-muted)">(fallback)</small></label>
                <input type="number" step="0.01" class="form-input" id="set-cost" value="<?= $COST_CIORAP ?>"<?php if ($has_restocks) echo ' disabled style="opacity:.5"'; ?>>
                <?php if ($has_restocks): ?>
                <div style="margin-top:6px;font-size:12px;color:var(--success);font-weight:500" id="auto-cost-info">
                    ✓ Calcul automat din achiziții (lunar)
                </div>
                <?php endif; ?>
            </div>
            <div class="form-hint" id="modal-hint">
                <?= $has_restocks ? 'Costul se preia din achizițiile fiecărei luni. Dacă luna nu are achiziții — se folosește ultimul preț cunoscut.' : 'Afectează toate lunile fără setări individuale.' ?>
            </div>
        </div>
        <div class="modal-foot">
            <button class="btn-cancel" onclick="closeSettings()">Anulare</button>
            <button class="btn-primary" onclick="saveSettings()">Salvează</button>
        </div>
    </div>
</div>

<!-- Toast -->
<div class="toast" id="toast">
    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
    Salvat
</div>

<!-- Facebook Ads Sync Modal -->
<div class="modal-overlay" id="fb-sync-modal">
    <div class="modal" style="max-width:480px;">
        <div class="modal-head">
            <h3 style="display:flex;align-items:center;gap:8px;">
                <svg width="18" height="18" fill="#1877f2" viewBox="0 0 24 24"><path d="M24 12.073c0-6.627-5.373-12-12-12s-12 5.373-12 12c0 5.99 4.388 10.954 10.125 11.854v-8.385H7.078v-3.47h3.047V9.43c0-3.007 1.792-4.669 4.533-4.669 1.312 0 2.686.235 2.686.235v2.953H15.83c-1.491 0-1.956.925-1.956 1.874v2.25h3.328l-.532 3.47h-2.796v8.385C19.612 23.027 24 18.062 24 12.073z"/></svg>
                Sincronizare Facebook Ads
            </h3>
            <button class="modal-close" onclick="closeFbSyncModal()">&#10005;</button>
        </div>
        <div class="modal-body">
            <div style="display:flex;gap:8px;margin-bottom:16px;">
                <button class="period-btn active" id="fb-mode-day" onclick="setFbMode('day')">O zi</button>
                <button class="period-btn" id="fb-mode-range" onclick="setFbMode('range')">Perioadă</button>
                <button class="period-btn" id="fb-mode-month" onclick="setFbMode('month')">Lună curentă</button>
            </div>

            <div id="fb-day-inputs">
                <div class="form-group">
                    <label class="form-label">Data</label>
                    <input type="date" class="form-input" id="fb-sync-date" value="<?= date('Y-m-d', strtotime('-1 day')) ?>" max="<?= date('Y-m-d') ?>">
                </div>
            </div>

            <div id="fb-range-inputs" style="display:none;">
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;">
                    <div class="form-group">
                        <label class="form-label">De la</label>
                        <input type="date" class="form-input" id="fb-sync-from" value="<?= date('Y-m-01') ?>" max="<?= date('Y-m-d') ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Până la</label>
                        <input type="date" class="form-input" id="fb-sync-to" value="<?= date('Y-m-d', strtotime('-1 day')) ?>" max="<?= date('Y-m-d') ?>">
                    </div>
                </div>
            </div>

            <div id="fb-sync-result" style="display:none;margin-top:14px;padding:12px 16px;border-radius:8px;font-size:13px;line-height:1.6;"></div>

            <div id="fb-sync-campaigns" style="display:none;margin-top:10px;padding:12px 16px;background:#f9fafb;border-radius:8px;font-size:12px;max-height:200px;overflow-y:auto;"></div>
        </div>
        <div class="modal-foot">
            <button class="btn-cancel" onclick="closeFbSyncModal()">Anulare</button>
            <button class="btn-primary" onclick="runFbSync()" id="btn-run-fb-sync" style="background:#1877f2;border-color:#1877f2;">
                🔄 Sincronizează
            </button>
        </div>
    </div>
</div>

<script>
// ─── Data from PHP ──────────────────────────────────────────────────────────
const ALL_MONTHS = <?= json_encode($months_data, JSON_UNESCAPED_UNICODE) ?>;
let GLOBAL_USD = <?= $USD_TO_MDL ?>;
let GLOBAL_COST = <?= $COST_CIORAP ?>;
const HAS_RESTOCKS = <?= $has_restocks ? 'true' : 'false' ?>;
let settingsEditMonth = null; // null = global

// ─── State ──────────────────────────────────────────────────────────────────
let currentPeriod = 'month'; // month | prev | quarter | custom
let chartOrders = null;
let chartProfit = null;

// ─── Helpers ────────────────────────────────────────────────────────────────
function fmt(n, dec = 0) { return new Intl.NumberFormat('ru-RU', {minimumFractionDigits: dec, maximumFractionDigits: dec}).format(n); }

function getMonthData(key) { return ALL_MONTHS.find(m => m.key === key); }

function getRate(monthKey) {
    const m = getMonthData(monthKey);
    return m ? m.month_usd : GLOBAL_USD;
}
function getCost(monthKey) {
    const m = getMonthData(monthKey);
    return m ? m.month_cost : GLOBAL_COST;
}

// Get currently-selected month keys based on period type
function getSelectedKeys() {
    if (currentPeriod === 'month') {
        return ALL_MONTHS.length ? [ALL_MONTHS[0].key] : [];
    }
    if (currentPeriod === 'prev') {
        return ALL_MONTHS.length >= 2 ? [ALL_MONTHS[1].key] : [];
    }
    if (currentPeriod === 'quarter') {
        return ALL_MONTHS.slice(0, Math.min(3, ALL_MONTHS.length)).map(m => m.key);
    }
    // custom
    const sel = document.getElementById('month-selector').value;
    return sel ? [sel] : [];
}

// Get comparison keys (the period right before)
function getComparisonKeys() {
    const keys = getSelectedKeys();
    if (!keys.length) return [];
    const allKeys = ALL_MONTHS.map(m => m.key);
    const lastIdx = allKeys.indexOf(keys[keys.length - 1]);
    const len = keys.length;
    const cmp = [];
    for (let i = 1; i <= len; i++) {
        if (lastIdx + i < allKeys.length) cmp.push(allKeys[lastIdx + i]);
    }
    return cmp;
}

// Aggregate days for given month keys
function aggregateDays(keys) {
    const days = [];
    keys.forEach(k => {
        const m = getMonthData(k);
        if (m) {
            m.days.forEach(d => {
                days.push({...d, _monthKey: k});
            });
        }
    });
    // Sort ascending by date
    days.sort((a, b) => a.raw_date.localeCompare(b.raw_date));
    return days;
}

function getAutoCost(monthKey) {
    const m = getMonthData(monthKey);
    return m ? m.auto_cost_mdl : 0;
}

function calcDayMetrics(day, monthKey) {
    const USD = getRate(monthKey);
    const COST = getCost(monthKey);
    const autoCost = getAutoCost(monthKey);
    const c = day.comenzi, p = day.perechi, ads = day.ads_spend, retur = day.retur;
    const dlvr = day.delivery_internal || 0;
    const avg = c > 0 ? p / c : 0;
    const cplUsd = c > 0 ? ads / c : 0;
    const cplMdl = cplUsd * USD;
    const revenue = day.revenue || 0;
    // Auto: profit = (revenue - pairs*costMdl) / USD - ads
    // Manual fallback: profit = pairs*COST - ads
    const profitUsd = autoCost > 0
        ? (revenue - p * autoCost - dlvr) / USD - ads
        : (p * COST) - ads - dlvr / USD;
    const profitMdl = Math.round(profitUsd * USD) - retur;
    const roas = ads > 0 ? (revenue / (ads * USD)) : 0;
    return { c, p, ads, retur, avg, cplUsd, cplMdl, profitUsd, profitMdl, revenue, roas, USD, COST, autoCost };
}

function aggregateMetrics(keys) {
    const days = aggregateDays(keys);
    let orders = 0, pairs = 0, adsTotal = 0, returTotal = 0, profitUsd = 0, profitMdl = 0, revenue = 0;
    days.forEach(d => {
        const m = calcDayMetrics(d, d._monthKey);
        orders += m.c;
        pairs += m.p;
        adsTotal += m.ads;
        returTotal += m.retur;
        profitUsd += m.profitUsd;
        profitMdl += m.profitMdl;
        revenue += m.revenue;
    });
    const USD = keys.length ? getRate(keys[0]) : GLOBAL_USD;
    const cplUsd = orders > 0 ? adsTotal / orders : 0;
    const cplMdl = cplUsd * USD;
    const roas = (adsTotal * USD) > 0 ? revenue / (adsTotal * USD) : 0;
    const profitPerPair = pairs > 0 ? profitUsd / pairs : 0;
    const adsPerPair = pairs > 0 ? adsTotal / pairs : 0;
    return { orders, pairs, adsTotal, returTotal, profitUsd, profitMdl, cplUsd, cplMdl, revenue, roas, profitPerPair, adsPerPair };
}

// ─── Render KPIs ────────────────────────────────────────────────────────────
function renderKPIs() {
    const keys = getSelectedKeys();
    const cur = aggregateMetrics(keys);
    const cmpKeys = getComparisonKeys();
    const prev = cmpKeys.length ? aggregateMetrics(cmpKeys) : null;

    setKPI('kpi-orders',  fmt(cur.orders),               'kpi-orders-d',  cur.orders,     prev?.orders);
    setKPI('kpi-pairs',   fmt(cur.pairs),                 'kpi-pairs-d',   cur.pairs,      prev?.pairs);
    setKPI('kpi-ads',     fmt(cur.adsTotal, 2) + ' $',    'kpi-ads-d',     cur.adsTotal,   prev?.adsTotal, true);
    setKPI('kpi-adpp',    fmt(cur.adsPerPair, 2) + ' $',  'kpi-adpp-d',    cur.adsPerPair, prev?.adsPerPair, true);
    setKPI('kpi-cpl',     fmt(cur.cplUsd, 2) + ' $',      'kpi-cpl-d',     cur.cplUsd,     prev?.cplUsd, true);
    setKPI('kpi-roas',    cur.roas > 0 ? cur.roas.toFixed(2) + 'x' : '\u2014', 'kpi-roas-d', cur.roas, prev?.roas);
    setKPI('kpi-ppp',     fmt(cur.profitPerPair, 2) + ' $', 'kpi-ppp-d', cur.profitPerPair, prev?.profitPerPair);
    setKPI('kpi-profit',  fmt(cur.profitMdl) + ' <span class="kpi-unit">MDL</span>', 'kpi-profit-d', cur.profitMdl, prev?.profitMdl);

    document.getElementById('kpi-profit').innerHTML = fmt(cur.profitMdl) + ' <span class="kpi-unit">MDL</span>';
    document.getElementById('kpi-profit').style.color = cur.profitMdl >= 0 ? '#166534' : '#991b1b';

    // Comparison section
    renderComparison(cur, prev, cmpKeys);

    // Month settings button
    const btn = document.getElementById('btn-month-settings');
    if (keys.length === 1) {
        btn.style.display = '';
        const md = getMonthData(keys[0]);
        btn.querySelector('svg').nextSibling && (btn.lastChild.textContent = ' ' + (md?.name || 'Set\u0103ri lun\u0103'));
    } else {
        btn.style.display = 'none';
    }
}

function setKPI(valId, valHtml, deltaId, curVal, prevVal, invertColor = false) {
    document.getElementById(valId).innerHTML = valHtml;
    const dEl = document.getElementById(deltaId);
    if (prevVal == null || prevVal === 0) {
        dEl.className = 'kpi-delta delta-flat';
        dEl.textContent = '\u2014';
        return;
    }
    const pct = ((curVal - prevVal) / Math.abs(prevVal) * 100).toFixed(1);
    const up = curVal > prevVal;
    const cls = invertColor ? (up ? 'delta-down' : 'delta-up') : (up ? 'delta-up' : 'delta-down');
    if (Math.abs(pct) < 0.1) {
        dEl.className = 'kpi-delta delta-flat';
        dEl.textContent = '0%';
    } else {
        dEl.className = 'kpi-delta ' + cls;
        dEl.textContent = (up ? '\u2191 ' : '\u2193 ') + Math.abs(pct) + '%';
    }
}

// ─── Comparison cards ───────────────────────────────────────────────────────
function renderComparison(cur, prev, cmpKeys) {
    const section = document.getElementById('compare-section');
    if (!prev || !cmpKeys.length) { section.style.display = 'none'; return; }
    section.style.display = '';

    const cmpMonth = getMonthData(cmpKeys[0]);
    document.getElementById('compare-title').textContent = 'Compara\u021bie: curent vs ' + (cmpMonth ? cmpMonth.name : 'anterior');

    const metrics = [
        { label: 'Comenzi',      cur: cur.orders,    prev: prev.orders,    fmt: v => fmt(v) },
        { label: 'Perechi',        cur: cur.pairs,     prev: prev.pairs,     fmt: v => fmt(v) },
        { label: 'Publicitate',     cur: cur.adsTotal,  prev: prev.adsTotal,  fmt: v => fmt(v,2)+'$', invert: true },
        { label: 'Cost/per.', cur: cur.adsPerPair, prev: prev.adsPerPair, fmt: v => fmt(v,2)+'$', invert: true },
        { label: 'CPL',         cur: cur.cplUsd,    prev: prev.cplUsd,    fmt: v => fmt(v,2)+'$', invert: true },
        { label: 'ROAS',        cur: cur.roas,      prev: prev.roas,      fmt: v => v.toFixed(2)+'x' },
        { label: 'Profit/per.',   cur: cur.profitPerPair, prev: prev.profitPerPair, fmt: v => fmt(v,2)+'$' },
        { label: 'Profit',     cur: cur.profitMdl, prev: prev.profitMdl, fmt: v => fmt(v)+' MDL' },
    ];

    document.getElementById('compare-grid').innerHTML = metrics.map(m => {
        const diff = m.prev !== 0 ? ((m.cur - m.prev) / Math.abs(m.prev) * 100) : 0;
        const up = m.cur > m.prev;
        const cls = m.invert ? (up ? 'cmp-down' : 'cmp-up') : (up ? 'cmp-up' : 'cmp-down');
        return `<div class="compare-card">
            <div class="cmp-label">${m.label}</div>
            <div class="cmp-row">
                <span class="cmp-val">${m.fmt(m.cur)}</span>
                <span class="cmp-vs">vs ${m.fmt(m.prev)}</span>
            </div>
            ${Math.abs(diff) > 0.1 ? `<div class="cmp-arrow ${cls}">${up ? '\u2191' : '\u2193'} ${Math.abs(diff).toFixed(1)}%</div>` : '<div class="cmp-arrow" style="color:var(--text-muted)">\u2192 0%</div>'}
        </div>`;
    }).join('');
}

// ─── Charts ─────────────────────────────────────────────────────────────────
function renderCharts() {
    const keys = getSelectedKeys();
    const days = aggregateDays(keys);

    const labels = days.map(d => d.display_date);
    const ordersData = days.map(d => d.comenzi);
    const pairsData  = days.map(d => d.perechi);
    const adsData    = days.map(d => {
        const USD = getRate(d._monthKey);
        return +(d.ads_spend * USD).toFixed(0);
    });
    const profitData = days.map(d => {
        const m = calcDayMetrics(d, d._monthKey);
        return m.profitMdl;
    });

    // Orders / pairs line chart
    if (chartOrders) chartOrders.destroy();
    chartOrders = new Chart(document.getElementById('chart-orders'), {
        type: 'line',
        data: {
            labels,
            datasets: [
                { label: 'Comenzi', data: ordersData, borderColor: '#3b82f6', backgroundColor: 'rgba(59,130,246,.08)', tension: .3, fill: true, pointRadius: 2, borderWidth: 2 },
                { label: 'Perechi',   data: pairsData,  borderColor: '#10b981', backgroundColor: 'rgba(16,185,129,.08)', tension: .3, fill: true, pointRadius: 2, borderWidth: 2 },
            ]
        },
        options: {
            responsive: true, maintainAspectRatio: false,
            plugins: { legend: { position: 'top', labels: { boxWidth: 12, font: { size: 12, family: 'Inter' } } } },
            scales: { x: { grid: { display: false }, ticks: { font: { size: 10 }, maxTicksLimit: 15 } }, y: { beginAtZero: true, grid: { color: '#f3f4f6' }, ticks: { font: { size: 11 } } } },
            interaction: { intersect: false, mode: 'index' }
        }
    });

    // Ads vs Profit bar chart
    if (chartProfit) chartProfit.destroy();
    chartProfit = new Chart(document.getElementById('chart-profit'), {
        type: 'bar',
        data: {
            labels,
            datasets: [
                { label: 'Publicitate (MDL)', data: adsData,    backgroundColor: '#fbbf24', borderRadius: 3 },
                { label: 'Profit (MDL)', data: profitData, backgroundColor: profitData.map(v => v >= 0 ? '#10b981' : '#ef4444'), borderRadius: 3 },
            ]
        },
        options: {
            responsive: true, maintainAspectRatio: false,
            plugins: { legend: { position: 'top', labels: { boxWidth: 12, font: { size: 12, family: 'Inter' } } } },
            scales: { x: { grid: { display: false }, ticks: { font: { size: 10 }, maxTicksLimit: 15 } }, y: { grid: { color: '#f3f4f6' }, ticks: { font: { size: 11 } } } },
            interaction: { intersect: false, mode: 'index' }
        }
    });
}

// ─── Table ──────────────────────────────────────────────────────────────────
function renderTable() {
    const keys = getSelectedKeys();
    const days = aggregateDays(keys);
    const tbody = document.getElementById('table-body');

    // Render newest first in table
    const sorted = [...days].reverse();

    let tOrders = 0, tPairs = 0, tAds = 0, tRetur = 0, tProfitUsd = 0, tProfitMdl = 0;

    tbody.innerHTML = sorted.map(d => {
        const m = calcDayMetrics(d, d._monthKey);
        tOrders += m.c;
        tPairs += m.p;
        tAds += m.ads;
        tRetur += m.retur;
        tProfitUsd += m.profitUsd;
        tProfitMdl += m.profitMdl;

        const profitCls = m.profitMdl >= 0 ? 'val-profit' : 'val-loss';
        const profitUsdCls = m.profitUsd >= 0 ? 'val-profit' : 'val-loss';

        return `<tr data-date="${d.raw_date}" data-month="${d._monthKey}">
            <td>${d.display_date}</td>
            <td class="cell-readonly">${m.c}</td>
            <td class="cell-readonly">${m.p}</td>
            <td>${m.avg.toFixed(1)}</td>
            <td><input type="number" step="0.01" class="cell-edit input-ads" value="${m.ads}" onchange="onCellEdit(this)"></td>
            <td>${m.p > 0 ? (m.ads / m.p).toFixed(2) : '0.00'} $</td>
            <td>${m.cplUsd.toFixed(2)} $</td>
            <td style="font-weight:600">${Math.round(m.cplMdl)} MDL</td>
            <td class="${profitUsdCls}">${m.profitUsd.toFixed(2)} $</td>
            <td class="${profitCls}">${fmt(m.profitMdl)} MDL</td>
            <td><input type="number" class="cell-edit input-retur" value="${m.retur}" onchange="onCellEdit(this)"></td>
        </tr>`;
    }).join('');

    // Totals
    const USD = keys.length ? getRate(keys[0]) : GLOBAL_USD;
    const cplAvg = tOrders > 0 ? tAds / tOrders : 0;
    const avgPairs = tOrders > 0 ? (tPairs / tOrders).toFixed(1) : '0';
    document.getElementById('t-orders').textContent = fmt(tOrders);
    document.getElementById('t-pairs').textContent  = fmt(tPairs);
    document.getElementById('t-avg').textContent    = avgPairs;
    document.getElementById('t-ads').textContent    = fmt(tAds, 2) + ' $';
    document.getElementById('t-adpp').textContent   = (tPairs > 0 ? (tAds / tPairs).toFixed(2) : '0.00') + ' $';
    document.getElementById('t-cpl').textContent    = cplAvg.toFixed(2) + ' $';
    document.getElementById('t-cpl-mdl').textContent = fmt(Math.round(cplAvg * USD)) + ' MDL';

    const profitUsdEl = document.getElementById('t-profit-usd');
    const profitMdlEl = document.getElementById('t-profit-mdl');
    profitUsdEl.textContent = fmt(tProfitUsd, 2) + ' $';
    profitMdlEl.textContent = fmt(tProfitMdl) + ' MDL';
    profitUsdEl.className = tProfitUsd >= 0 ? 'val-profit' : 'val-loss';
    profitMdlEl.className = tProfitMdl >= 0 ? 'val-profit' : 'val-loss';

    document.getElementById('t-retur').textContent  = fmt(tRetur) + ' MDL';
}

// ─── Cell edit handler ──────────────────────────────────────────────────────
function onCellEdit(input) {
    const tr = input.closest('tr');
    const date = tr.dataset.date;
    const monthKey = tr.dataset.month;
    const month = getMonthData(monthKey);
    if (!month) return;

    // Update the data in ALL_MONTHS
    const day = month.days.find(d => d.raw_date === date);
    if (!day) return;

    if (input.classList.contains('input-ads')) {
        day.ads_spend = parseFloat(input.value) || 0;
    } else if (input.classList.contains('input-retur')) {
        day.retur = parseInt(input.value) || 0;
    }

    // Save to DB
    saveRowToDB(date, day.comenzi, day.perechi, day.ads_spend, day.retur);

    // Re-render everything
    renderAll();
}

// ─── Period switching ───────────────────────────────────────────────────────
function setPeriod(type) {
    currentPeriod = type;
    document.querySelectorAll('.period-btn').forEach(b => {
        b.classList.toggle('active', b.dataset.period === type);
    });
    renderAll();
}

function renderAll() {
    renderKPIs();
    renderCharts();
    renderTable();
}

// ─── Save to DB ─────────────────────────────────────────────────────────────
let saveTimeout;
async function saveRowToDB(date_id, comenzi, perechi, ads, retur) {
    try {
        const res = await fetch('api/save_daily_stats.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ date_id, comenzi, perechi, ads_spend: ads, retur })
        });
        const data = await res.json();
        if (data.success) showToast();
    } catch (e) {
        console.error('Save failed:', date_id, e);
    }
}

function showToast() {
    clearTimeout(saveTimeout);
    const t = document.getElementById('toast');
    t.classList.add('show');
    saveTimeout = setTimeout(() => t.classList.remove('show'), 2000);
}

// ─── Settings modal ─────────────────────────────────────────────────────────
function openSettings() {
    settingsEditMonth = null;
    document.getElementById('modal-title').textContent = 'Set\u0103ri globale';
    document.getElementById('modal-hint').textContent = 'Afecteaz\u0103 toate lunile f\u0103r\u0103 set\u0103ri individuale.';
    document.getElementById('set-usd').value = GLOBAL_USD;
    document.getElementById('set-cost').value = GLOBAL_COST;
    document.getElementById('settings-modal').classList.add('active');
}

function openMonthlySettings() {
    const keys = getSelectedKeys();
    if (keys.length !== 1) return;
    const mk = keys[0];
    const md = getMonthData(mk);
    settingsEditMonth = mk;
    document.getElementById('modal-title').textContent = 'Set\u0103ri: ' + (md ? md.name : mk);
    document.getElementById('modal-hint').textContent = 'Parametri individuali pentru aceast\u0103 lun\u0103.';
    document.getElementById('set-usd').value = md ? md.month_usd : GLOBAL_USD;
    document.getElementById('set-cost').value = md ? md.month_cost : GLOBAL_COST;
    document.getElementById('settings-modal').classList.add('active');
}

function closeSettings() {
    document.getElementById('settings-modal').classList.remove('active');
}

async function saveSettings() {
    const usd = parseFloat(document.getElementById('set-usd').value);
    const costEl = document.getElementById('set-cost');
    const cost = costEl.disabled ? GLOBAL_COST : parseFloat(costEl.value);
    if (!usd || (!costEl.disabled && !cost)) { alert('Introduceți valori corecte'); return; }

    const payload = { usd_to_mdl: usd, cost_ciorap: cost };
    let url = 'api/save_settings.php';
    if (settingsEditMonth) {
        url = 'api/save_monthly_settings.php';
        payload.month_id = settingsEditMonth;
    }

    try {
        const res = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });
        const data = await res.json();
        if (data.success) {
            if (!settingsEditMonth) {
                GLOBAL_USD = usd;
                GLOBAL_COST = cost;
                ALL_MONTHS.forEach(m => {
                    if (!m.is_overridden) { m.month_usd = usd; m.month_cost = cost; }
                });
            } else {
                const md = getMonthData(settingsEditMonth);
                if (md) { md.month_usd = usd; md.month_cost = cost; md.is_overridden = true; }
            }
            closeSettings();
            showToast();
            renderAll();
        } else {
            alert('Eroare: ' + (data.message || ''));
        }
    } catch (e) { alert('Eroare de conexiune'); }
}

// ─── Fetch BNM rate ─────────────────────────────────────────────────────────
async function fetchBnmRate() {
    const btn = document.getElementById('btn-fetch-rate');
    btn.disabled = true; btn.textContent = '⏳';
    try {
        const res = await fetch('api/fetch_exchange_rate.php');
        const data = await res.json();
        if (data.success) {
            document.getElementById('set-usd').value = data.rate;
            showToast();
        } else {
            alert('Eroare: ' + (data.message || 'Necunoscută'));
        }
    } catch(e) { alert('Eroare de rețea'); }
    finally { btn.disabled = false; btn.textContent = '🔄 BNM'; }
}

// ─── Facebook Ads Sync ───────────────────────────────────────────────────────────
let fbSyncMode = 'day';

function openFbSyncModal() {
    document.getElementById('fb-sync-modal').classList.add('active');
    document.getElementById('fb-sync-result').style.display = 'none';
    document.getElementById('fb-sync-campaigns').style.display = 'none';
}
function closeFbSyncModal() {
    document.getElementById('fb-sync-modal').classList.remove('active');
}

function setFbMode(mode) {
    fbSyncMode = mode;
    document.getElementById('fb-mode-day').classList.toggle('active', mode === 'day');
    document.getElementById('fb-mode-range').classList.toggle('active', mode === 'range');
    document.getElementById('fb-mode-month').classList.toggle('active', mode === 'month');
    document.getElementById('fb-day-inputs').style.display = mode === 'day' ? '' : 'none';
    document.getElementById('fb-range-inputs').style.display = mode === 'range' ? '' : 'none';
    document.getElementById('fb-sync-result').style.display = 'none';
    document.getElementById('fb-sync-campaigns').style.display = 'none';
}

async function runFbSync() {
    const btn = document.getElementById('btn-run-fb-sync');
    const resultEl = document.getElementById('fb-sync-result');
    const campaignsEl = document.getElementById('fb-sync-campaigns');
    btn.disabled = true;
    btn.textContent = '⏳ Se sincronizează...';
    resultEl.style.display = 'none';
    campaignsEl.style.display = 'none';

    let payload = {};

    if (fbSyncMode === 'day') {
        payload = { action: 'sync_day', date: document.getElementById('fb-sync-date').value };
    } else if (fbSyncMode === 'range') {
        payload = { action: 'sync_range', date_from: document.getElementById('fb-sync-from').value, date_to: document.getElementById('fb-sync-to').value };
    } else {
        // Current month: 1st to yesterday
        const now = new Date();
        const y = now.getFullYear();
        const m = String(now.getMonth() + 1).padStart(2, '0');
        const yesterday = new Date(now); yesterday.setDate(now.getDate() - 1);
        const d = String(yesterday.getDate()).padStart(2, '0');
        payload = { action: 'sync_range', date_from: `${y}-${m}-01`, date_to: `${y}-${m}-${d}` };
    }

    try {
        const res = await fetch('api/sync_fb_ads.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });
        const data = await res.json();
        resultEl.style.display = 'block';

        if (data.success) {
            if (payload.action === 'sync_day') {
                resultEl.style.background = '#dcfce7';
                resultEl.style.color = '#166534';
                resultEl.innerHTML = `✅ <strong>${data.date}</strong>: $${data.spend.toFixed(2)} cheltuieli publicitate`;

                // Show campaigns
                if (data.campaigns && data.campaigns.length > 0) {
                    campaignsEl.style.display = 'block';
                    campaignsEl.innerHTML = '<div style="font-weight:600;margin-bottom:6px;">Campanii:</div>' +
                        data.campaigns.map(c => `<div style="display:flex;justify-content:space-between;padding:2px 0;"><span>${c.name}</span><span style="font-weight:600;">$${c.spend.toFixed(2)}</span></div>`).join('');
                }

                // Update the day in ALL_MONTHS
                updateDayAds(data.date, data.spend);
            } else {
                resultEl.style.background = '#dcfce7';
                resultEl.style.color = '#166534';
                resultEl.innerHTML = `✅ Sincronizate <strong>${data.days_synced} zile</strong>. Total: <strong>$${data.total_spend.toFixed(2)}</strong>`;

                // Update all days
                if (data.details) {
                    for (const [date, spend] of Object.entries(data.details)) {
                        updateDayAds(date, spend);
                    }
                }
            }
            renderAll();
            showToast();
        } else {
            resultEl.style.background = '#fee2e2';
            resultEl.style.color = '#991b1b';
            resultEl.innerHTML = `❌ ${data.message || 'Eroare necunoscută'}`;
        }
    } catch (e) {
        resultEl.style.display = 'block';
        resultEl.style.background = '#fee2e2';
        resultEl.style.color = '#991b1b';
        resultEl.innerHTML = '❌ Eroare de rețea';
    } finally {
        btn.disabled = false;
        btn.textContent = '🔄 Sincronizează';
    }
}

function updateDayAds(dateStr, spend) {
    // Find the day in ALL_MONTHS and update ads_spend
    for (const month of ALL_MONTHS) {
        const day = month.days.find(d => d.raw_date === dateStr);
        if (day) {
            day.ads_spend = spend;
            break;
        }
    }
}

// ─── Init ─────────────────────────────────────────────────────────────────
document.addEventListener('DOMContentLoaded', () => {
    renderAll();
});

document.addEventListener('keydown', e => {
    if (e.key === 'Escape') {
        closeSettings();
        closeFbSyncModal();
    }
});
</script>
</body>
</html>
