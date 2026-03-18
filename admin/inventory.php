<?php
if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: index.php');
    exit;
}

require_once '../db/config.php';
require_once __DIR__ . '/includes/constants.php';

// Fetch global settings for cost logic
$stmt = $pdo->query('SELECT * FROM settings WHERE id = 1');
$settings = $stmt->fetch(PDO::FETCH_ASSOC);
$COST_CIORAP = $settings ? (float)$settings['cost_ciorap'] : 1.05;
$USD_TO_MDL = $settings ? (float)$settings['usd_to_mdl'] : 17.50;

// ─── Stoc din stock_movements (calculul principal) ───────────────────────────────
$avail_raw = [];
try {
    $rows = $pdo->query("
        SELECT sku,
            SUM(CASE WHEN type IN ('intrare','retur') THEN qty
                     WHEN type IN ('vânzare','defect')   THEN -qty
                     ELSE 0 END) as net
        FROM stock_movements GROUP BY sku
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) { $avail_raw[$r['sku']] = (int)$r['net']; }
} catch (Exception $e) {}

$available = [
    'white_36_40' => max(0, $avail_raw['white_36_40'] ?? 0),
    'white_41_45' => max(0, $avail_raw['white_41_45'] ?? 0),
    'black_36_40' => max(0, $avail_raw['black_36_40'] ?? 0),
    'black_41_45' => max(0, $avail_raw['black_41_45'] ?? 0),
];

// ─── Total achiziționat (din restocks) ────────────────────────────────────────────
$purchased = ['white_36_40' => 0, 'white_41_45' => 0, 'black_36_40' => 0, 'black_41_45' => 0];
try {
    $res = $pdo->query('SELECT SUM(white_36_40) w36, SUM(white_41_45) w41, SUM(black_36_40) b36, SUM(black_41_45) b41 FROM restocks')->fetch();
    if ($res) {
        $purchased['white_36_40'] = (int)$res['w36'];
        $purchased['white_41_45'] = (int)$res['w41'];
        $purchased['black_36_40'] = (int)$res['b36'];
        $purchased['black_41_45'] = (int)$res['b41'];
    }
} catch (Exception $e) {}

// Sold = purchased - available (for display)
$sold = [
    'white_36_40' => max(0, $purchased['white_36_40'] - $available['white_36_40']),
    'white_41_45' => max(0, $purchased['white_41_45'] - $available['white_41_45']),
    'black_36_40' => max(0, $purchased['black_36_40'] - $available['black_36_40']),
    'black_41_45' => max(0, $purchased['black_41_45'] - $available['black_41_45']),
];

// Fetch restocks history
$restocks_history = [];
try {
    $restocks_history = $pdo->query("SELECT * FROM restocks ORDER BY created_at DESC")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

// Fetch recent stock movements for history table
$movements_history = [];
try {
    $movements_history = $pdo->query("
        SELECT sm.*, o.name AS order_name, r.comment AS restock_comment
        FROM stock_movements sm
        LEFT JOIN orders o ON sm.order_id = o.id
        LEFT JOIN restocks r ON sm.restock_id = r.id
        WHERE (sm.comment IS NULL OR sm.comment != 'migrare')
        ORDER BY sm.created_at DESC
        LIMIT 50
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

$total_purchased_pairs = array_sum($purchased);
$total_sold_pairs      = array_sum($sold);
$total_available_pairs = array_sum($available);

// Approximate stock value — cost mediu per pereche din achiziții
$avg_cost_mdl_per_pair = 0;
try {
    $cost_data = $pdo->query("SELECT SUM((white_36_40 + white_41_45 + black_36_40 + black_41_45) * cost_per_pair_usd * usd_to_mdl + delivery_total_mdl) as total_cost, SUM(white_36_40 + white_41_45 + black_36_40 + black_41_45) as total_qty FROM restocks WHERE cost_per_pair_usd > 0")->fetch(PDO::FETCH_ASSOC);
    if ($cost_data && $cost_data['total_qty'] > 0) {
        $avg_cost_mdl_per_pair = $cost_data['total_cost'] / $cost_data['total_qty'];
    }
} catch (Exception $e) {}
$total_value_mdl = $total_available_pairs * $avg_cost_mdl_per_pair;
$total_value_usd = $USD_TO_MDL > 0 ? $total_value_mdl / $USD_TO_MDL : 0;

$page_title      = 'Depozit și Achiziții';
$page_extra_head = <<<'ADMINHEAD'
    <style>
        /* ── Depozit: stiluri unice (comune — în admin.css) ── */

        /* Variable aliases (inventory uses different names) */
        :root { --text-main: #111827; --accent: #2563eb; --accent-hover: #1d4ed8; }

        /* ── Summary Stats ── */
        .summary-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 20px; margin-bottom: 30px; }
        .summary-card { background: white; border: 1px solid var(--border); padding: 20px; border-radius: 12px; box-shadow: 0 1px 3px rgba(0,0,0,0.05); }
        .summary-label { color: var(--text-muted); font-size: 13px; font-weight: 500; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 8px; }
        .summary-val { font-size: 28px; font-weight: 700; color: var(--text-main); }
        
        /* ── Product Cards ── */
        .products-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: 20px; margin-bottom: 40px;}
        .product-card { background: white; border: 1px solid var(--border); border-radius: 12px; padding: 20px; box-shadow: 0 2px 4px rgba(0,0,0,0.03); display: flex; flex-direction: column;}
        .product-header { display: flex; align-items: center; gap: 15px; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 1px solid var(--border); }
        .product-icon { width: 50px; height: 50px; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 24px; background: #f3f4f6;}
        .icon-white { background: #fff; border: 2px solid #e5e7eb; color: #111; }
        .icon-black { background: #111; border: 2px solid #111; color: #fff;}
        .product-info h3 { margin: 0 0 4px 0; font-size: 18px; color: var(--text-main); }
        .product-info p { margin: 0; color: var(--text-muted); font-size: 14px; font-weight: 500; }
        
        .stock-stats { display: flex; justify-content: space-between; margin-bottom: 15px;}
        .stock-stat { text-align: center; flex: 1; }
        .stock-stat:not(:last-child) { border-right: 1px solid var(--border); }
        .ss-label { font-size: 12px; color: var(--text-muted); margin-bottom: 5px; }
        .ss-val { font-size: 16px; font-weight: 600; color: var(--text-main); }
        
        .stock-progress { background: #f3f4f6; height: 8px; border-radius: 4px; overflow: hidden; margin-bottom: 10px;}
        .stock-bar { height: 100%; border-radius: 4px; transition: 0.3s; }
        
        /* ── Section title ── */
        h2.section-title { font-size: 18px; margin: 0 0 15px 0; font-weight: 600;}
    </style>
ADMINHEAD;
include __DIR__ . '/includes/head.php';
?>

    <!-- Sidebar -->
    <?php $active_page = 'inventory'; include __DIR__ . '/includes/sidebar.php'; ?>

    <!-- Main Content -->
    <div class="main-content">
        <div class="topbar">
            <h1 class="page-title">Gestionare Depozit</h1>
            <button class="btn-primary" onclick="openRestockModal()">
                <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
                Adaugă recepție
            </button>
        </div>

        <div class="content-scroll">
            
            <!-- Summaries -->
            <div class="summary-grid">
                <div class="summary-card">
                    <div class="summary-label">Stoc curent (perechi)</div>
                    <div class="summary-val" style="color:var(--primary);"><?= number_format($total_available_pairs, 0, ',', ' ') ?></div>
                </div>
                <div class="summary-card">
                    <div class="summary-label">Achiziționat total</div>
                    <div class="summary-val"><?= number_format($total_purchased_pairs, 0, ',', ' ') ?></div>
                </div>
                <div class="summary-card">
                    <div class="summary-label">Vândut total</div>
                    <div class="summary-val"><?= number_format($total_sold_pairs, 0, ',', ' ') ?></div>
                </div>
                <div class="summary-card">
                    <div class="summary-label">Valoare stoc (MDL)</div>
                    <div class="summary-val" style="color:var(--success);"><?= number_format($total_value_mdl, 0, ',', ' ') ?></div>
                </div>
            </div>

            <h2 class="section-title">Stoc pe produse</h2>
            <div class="products-grid">
                
                <!-- White 36-40 -->
                <?php
                function getBarColor($avail, $total) {
                    if ($total == 0) return '#e5e7eb';
                    $pct = ($avail / $total) * 100;
                    if ($pct < 10 || $avail < 50) return '#ef4444'; // Red if very low
                    if ($pct < 30) return '#f59e0b'; // Yellow if low
                    return '#10b981'; // Green otherwise
                }
                function renderProductCard($title, $size, $iconClass, $avail, $purch, $sold, $color) {
                    $barWidth = $purch > 0 ? max(0, min(100, ($avail / $purch) * 100)) : 0;
                    $barColor = getBarColor($avail, $purch);
                    $badgeClass = $avail < 50 ? 'bg-error' : ($avail < 150 ? 'bg-warning' : 'bg-success');
                    $status = $avail < 50 ? 'Critic' : ($avail < 150 ? 'Puțin' : 'Disponibil');
                    
                    echo "
                    <div class='product-card'>
                        <div class='product-header'>
                            <div class='product-icon $iconClass'>🧦</div>
                            <div class='product-info'>
                                <h3>$title</h3>
                                <p>Mărime: $size <span style='float:right;' class='badge $badgeClass'>$status</span></p>
                            </div>
                        </div>
                        <div class='stock-progress'>
                            <div class='stock-bar' style='width: {$barWidth}%; background-color: {$barColor};'></div>
                        </div>
                        <div class='stock-stats'>
                            <div class='stock-stat'>
                                <div class='ss-label'>Stoc</div>
                                <div class='ss-val' style='font-size: 20px; color: {$barColor};'>$avail</div>
                            </div>
                            <div class='stock-stat'>
                                <div class='ss-label'>Vândut</div>
                                <div class='ss-val'>$sold</div>
                            </div>
                            <div class='stock-stat'>
                                <div class='ss-label'>Achiziționat</div>
                                <div class='ss-val'>$purch</div>
                            </div>
                        </div>
                    </div>";
                }

                renderProductCard('Nike Albe', '36-40', 'icon-white', $available['white_36_40'], $purchased['white_36_40'], $sold['white_36_40'], '#fff');
                renderProductCard('Nike Albe', '41-45', 'icon-white', $available['white_41_45'], $purchased['white_41_45'], $sold['white_41_45'], '#fff');
                renderProductCard('Nike Negre', '36-40', 'icon-black', $available['black_36_40'], $purchased['black_36_40'], $sold['black_36_40'], '#111');
                renderProductCard('Nike Negre', '41-45', 'icon-black', $available['black_41_45'], $purchased['black_41_45'], $sold['black_41_45'], '#111');
                ?>

            </div>

            <h2 class="section-title">Istoric recepții (Documente)</h2>
            <div class="table-container">
                <table>
                    <thead>
                        <tr>
                            <th>ID / Data</th>
                            <th style="text-align:center;">Albe 36-40</th>
                            <th style="text-align:center;">Albe 41-45</th>
                            <th style="text-align:center;">Negre 36-40</th>
                            <th style="text-align:center;">Negre 41-45</th>
                            <th>Total per.</th>
                            <th>Cost total</th>
                            <th>Comentariu</th>
                            <th style="width:80px"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($restocks_history)): ?>
                            <tr><td colspan="8" style="text-align:center; padding: 40px; color: #9ca3af;">Nicio recepție înregistrată</td></tr>
                        <?php else: ?>
                            <?php foreach ($restocks_history as $row): 
                                $rowTotal = $row['white_36_40'] + $row['white_41_45'] + $row['black_36_40'] + $row['black_41_45'];
                                $formattedDate = date('d.m.Y H:i', strtotime($row['created_at']));
                                $costUsd = (float)$row['cost_per_pair_usd'];
                                $rateMdl = (float)$row['usd_to_mdl'];
                                $deliveryMdl = (float)$row['delivery_total_mdl'];
                                
                                $totalMdl = ($rowTotal * $costUsd * $rateMdl) + ($rowTotal * $deliveryMdl);
                            ?>
                                <tr>
                                    <td>
                                        <div style="font-weight:600;">#<?= $row['id'] ?></div>
                                        <div style="font-size:12px; color:var(--text-muted);"><?= $formattedDate ?></div>
                                    </td>
                                    <td style="text-align:center; color:<?= $row['white_36_40'] > 0 ? 'var(--success)' : 'var(--text-muted)' ?>"><?= $row['white_36_40'] > 0 ? '+'.$row['white_36_40'] : '-' ?></td>
                                    <td style="text-align:center; color:<?= $row['white_41_45'] > 0 ? 'var(--success)' : 'var(--text-muted)' ?>"><?= $row['white_41_45'] > 0 ? '+'.$row['white_41_45'] : '-' ?></td>
                                    <td style="text-align:center; color:<?= $row['black_36_40'] > 0 ? 'var(--success)' : 'var(--text-muted)' ?>"><?= $row['black_36_40'] > 0 ? '+'.$row['black_36_40'] : '-' ?></td>
                                    <td style="text-align:center; color:<?= $row['black_41_45'] > 0 ? 'var(--success)' : 'var(--text-muted)' ?>"><?= $row['black_41_45'] > 0 ? '+'.$row['black_41_45'] : '-' ?></td>
                                    <td><strong><?= $rowTotal ?></strong> per.</td>
                                    <td>
                                        <?php if($totalMdl > 0): ?>
                                            <div style="font-weight:600; color:var(--error);">-<?= number_format($totalMdl, 0, '.', ' ') ?> MDL</div>
                                            <div style="font-size:11px; color:var(--text-muted);">la $<?= $costUsd ?> / per.</div>
                                        <?php else: ?>
                                            <span style="color:var(--text-muted);">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= htmlspecialchars($row['comment'] ?: '—') ?></td>
                                    <td style="white-space:nowrap">
                                        <button class="tbl-btn" onclick='editRestock(<?= json_encode($row) ?>)'>Edit.</button>
                                        <button class="tbl-btn" style="color:var(--error)" onclick="deleteRestock(<?= (int)$row['id'] ?>)">✕</button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Stock movements history -->
            <div class="card" style="margin-top:24px;">
                <div class="card-header" style="display:flex;align-items:center;justify-content:space-between;">
                    <h2 class="section-title" style="margin:0;">Mișcări stoc</h2>
                    <span style="font-size:12px;color:var(--text-muted);">Ultimele 50 înregistrări (fără migrări)</span>
                </div>
                <div style="overflow-x:auto;">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Data</th>
                                <th>SKU</th>
                                <th>Cant.</th>
                                <th>Tip</th>
                                <th>Legat de</th>
                                <th>Comentariu</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($movements_history)): ?>
                                <tr><td colspan="6" style="text-align:center;color:var(--text-muted);">Nicio înregistrare</td></tr>
                            <?php else: foreach ($movements_history as $mv):
                                $type_colors = ['intrare'=>'#16a34a','vânzare'=>'#2563eb','retur'=>'#d97706','defect'=>'#dc2626','ajustare'=>'#7c3aed'];
                                $tc = $type_colors[$mv['type']] ?? '#6b7280';
                                $sku_label = SKU_NAMES[$mv['sku']] ?? $mv['sku'];
                                $related = $mv['order_name'] ? 'Comandă: '.htmlspecialchars($mv['order_name']) : ($mv['restock_id'] ? 'Recepție #'.$mv['restock_id'] : '—');
                            ?>
                                <tr>
                                    <td style="white-space:nowrap;font-size:13px;"><?= date('d.m.y H:i', strtotime($mv['created_at'])) ?></td>
                                    <td style="font-size:12px;"><?= htmlspecialchars($sku_label) ?></td>
                                    <td style="font-weight:600;"><?= (int)$mv['qty'] ?></td>
                                    <td><span style="background:<?= $tc ?>22;color:<?= $tc ?>;border-radius:4px;padding:2px 8px;font-size:12px;font-weight:600;"><?= htmlspecialchars($mv['type']) ?></span></td>
                                    <td style="font-size:12px;"><?= $related ?></td>
                                    <td style="font-size:12px;color:var(--text-muted);"><?= htmlspecialchars($mv['comment'] ?: '—') ?></td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

        </div>
    </div>

    <!-- Restock Modal -->
    <div class="modal-overlay" id="restock-modal">
        <div class="modal-container">
            <div class="modal-header">
                <h3 class="modal-title" id="restock-modal-title">Înregistrare recepție marfă</h3>
                <button class="modal-close" onclick="closeRestockModal()">✕</button>
            </div>
            <form id="restock-form" onsubmit="submitRestock(event)">
                <div class="modal-body">
                    <p style="font-size:13px; color:var(--text-muted); margin-top:0; margin-bottom:20px;">
                        Introduceți cantitatea de perechi care a sosit efectiv la depozit de la furnizor.
                    </p>
                    
                    <div style="margin-bottom: 20px; padding:15px; background:#f9fafb; border: 1px solid var(--border); border-radius:8px;">
                        <h4 style="margin:0 0 10px 0; font-size:14px; display:flex; gap:8px; align-items:center;">⭕ Șosete albe</h4>
                        <div class="form-row">
                            <div class="form-group">
                                <label class="form-label">Mărime 36-40 (per.)</label>
                                <input type="number" min="0" class="form-input" id="r_w36" value="0" required>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Mărime 41-45 (per.)</label>
                                <input type="number" min="0" class="form-input" id="r_w41" value="0" required>
                            </div>
                        </div>
                    </div>

                    <div style="margin-bottom: 20px; padding:15px; background:#f9fafb; border: 1px solid var(--border); border-radius:8px;">
                        <h4 style="margin:0 0 10px 0; font-size:14px; display:flex; gap:8px; align-items:center;">⚫ Șosete negre</h4>
                        <div class="form-row" style="margin-bottom:0;">
                            <div class="form-group">
                                <label class="form-label">Mărime 36-40 (per.)</label>
                                <input type="number" min="0" class="form-input" id="r_b36" value="0" required>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Mărime 41-45 (per.)</label>
                                <input type="number" min="0" class="form-input" id="r_b41" value="0" required>
                            </div>
                        </div>
                    </div>

                    <div style="margin-bottom: 20px; padding:15px; background:#f9fafb; border: 1px solid var(--border); border-radius:8px;">
                        <h4 style="margin:0 0 10px 0; font-size:14px; display:flex; gap:8px; align-items:center;">💵 Parametri financiari achiziție</h4>
                        <div class="form-row">
                            <div class="form-group">
                                <label class="form-label">Preț pereche (USD $)</label>
                                <input type="number" step="0.001" min="0" class="form-input" id="r_cost_usd" value="0" required>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Curs USD la MDL</label>
                                <input type="number" step="0.01" min="0" class="form-input" id="r_usd_rate" value="18.50" required>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Livrare 1 pereche (MDL)</label>
                                <input type="number" step="0.01" min="0" class="form-input" id="r_delivery_mdl" value="0" required>
                            </div>
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Comentariu / Factură (opțional)</label>
                        <input type="text" class="form-input" id="r_comment" placeholder="De exemplu: Achiziție din 25.10, factură #149">
                    </div>
                </div>
                <input type="hidden" id="r_edit_id" value="">
                <div class="modal-footer">
                    <button type="button" class="btn-cancel" onclick="closeRestockModal()">Anulare</button>
                    <button type="submit" class="btn-primary" id="btn-submit-restock">Înregistrează recepția</button>
                </div>
            </form>
        </div>
    </div>

<!-- CRM Modal -->
<div class="crm-overlay" id="crm-overlay" onclick="crmModalClose(false)"></div>
<div class="crm-modal" id="crm-modal">
    <div class="crm-modal-icon confirm" id="crm-modal-icon">🗑️</div>
    <div class="crm-modal-title" id="crm-modal-title">Confirmare</div>
    <div class="crm-modal-text" id="crm-modal-text">Sigur doriți să continuați?</div>
    <div class="crm-modal-btns">
        <button class="crm-modal-btn cancel" onclick="crmModalClose(false)">Anulează</button>
        <button class="crm-modal-btn primary" id="crm-modal-confirm" onclick="crmModalClose(true)">Confirmă</button>
    </div>
</div>

    <script>
        // ═══ CRM Confirm Modal ══════════════════════════════════════════════
        let crmModalResolve = null;
        function crmConfirm(title, text, { icon = '❔', confirmText = 'Confirmă', confirmClass = 'primary' } = {}) {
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

        function openRestockModal() {
            document.getElementById('restock-form').reset();
            document.getElementById('r_edit_id').value = '';
            document.getElementById('restock-modal-title').textContent = 'Înregistrare recepție marfă';
            document.getElementById('btn-submit-restock').textContent = 'Înregistrează recepția';
            document.getElementById('restock-modal').classList.add('active');
        }

        function editRestock(row) {
            document.getElementById('r_edit_id').value = row.id;
            document.getElementById('r_w36').value = row.white_36_40;
            document.getElementById('r_w41').value = row.white_41_45;
            document.getElementById('r_b36').value = row.black_36_40;
            document.getElementById('r_b41').value = row.black_41_45;
            document.getElementById('r_cost_usd').value = row.cost_per_pair_usd;
            document.getElementById('r_usd_rate').value = row.usd_to_mdl;
            document.getElementById('r_delivery_mdl').value = row.delivery_total_mdl;
            document.getElementById('r_comment').value = row.comment || '';
            document.getElementById('restock-modal-title').textContent = 'Editare recepție #' + row.id;
            document.getElementById('btn-submit-restock').textContent = 'Salvează modificările';
            document.getElementById('restock-modal').classList.add('active');
        }

        async function deleteRestock(id) {
            const ok = await crmConfirm('Ștergere recepție', `Ștergeți recepția <b>#${id}</b>?<br>Stocul va fi recalculat.`, { icon: '🗑️', confirmText: 'Șterge', confirmClass: 'danger' });
            if (!ok) return;
            try {
                const res = await fetch('api/save_restock.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ action: 'delete', restock_id: id })
                });
                const data = await res.json();
                if (data.success) location.reload();
                else alert('Eroare: ' + (data.message || 'Necunoscută'));
            } catch(e) { alert('Eroare de rețea'); }
        }

        function closeRestockModal() {
            document.getElementById('restock-modal').classList.remove('active');
        }

        async function submitRestock(e) {
            e.preventDefault();
            
            const w36 = parseInt(document.getElementById('r_w36').value) || 0;
            const w41 = parseInt(document.getElementById('r_w41').value) || 0;
            const b36 = parseInt(document.getElementById('r_b36').value) || 0;
            const b41 = parseInt(document.getElementById('r_b41').value) || 0;
            
            const cost_usd = parseFloat(document.getElementById('r_cost_usd').value) || 0;
            const usd_rate = parseFloat(document.getElementById('r_usd_rate').value) || 0;
            const delivery_mdl = parseFloat(document.getElementById('r_delivery_mdl').value) || 0;
            
            const comment = document.getElementById('r_comment').value.trim();

            if (w36 === 0 && w41 === 0 && b36 === 0 && b41 === 0) {
                alert('Indicați cantitatea de marfă primită pentru cel puțin o poziție.');
                return;
            }

            const btn = document.getElementById('btn-submit-restock');
            const originalText = btn.innerHTML;
            btn.innerHTML = 'Se salvează...';
            btn.disabled = true;

            try {
                const response = await fetch('api/save_restock.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        action: document.getElementById('r_edit_id').value ? 'update' : 'create',
                        restock_id: document.getElementById('r_edit_id').value || null,
                        white_36_40: w36,
                        white_41_45: w41,
                        black_36_40: b36,
                        black_41_45: b41,
                        cost_per_pair_usd: cost_usd,
                        usd_to_mdl: usd_rate,
                        delivery_total_mdl: delivery_mdl,
                        comment: comment
                    })
                });

                const result = await response.json();
                if (result.success) {
                    location.reload(); // Quickest way to refresh all stats
                } else {
                    alert('Eroare: ' + (result.message || 'Eroare necunoscută'));
                    btn.innerHTML = originalText;
                    btn.disabled = false;
                }
            } catch (error) {
                console.error(error);
                alert('Nu s-a putut conecta la server.');
                btn.innerHTML = originalText;
                btn.disabled = false;
            }
        }
    </script>
</body>
</html>
