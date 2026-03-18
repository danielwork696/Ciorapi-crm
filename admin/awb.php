<?php
if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: index.php');
    exit;
}

require_once __DIR__ . '/../db/config.php';
require_once __DIR__ . '/includes/constants.php';

// ─── Comenzi pregătite pentru AWB (Confirmat / Împachetat, fără AWB) ──────────
$ready = $pdo->query("
    SELECT id, name, phone, city, address, total_pairs, total_due, cart_json, status, created_at
    FROM orders
    WHERE tracking_number = '' AND status IN ('Confirmat','Împachetat')
    ORDER BY created_at ASC
")->fetchAll(PDO::FETCH_ASSOC);

// ─── Comenzi cu AWB generat (Transmis curierului) ─────────────────────────────
$showPrinted = isset($_GET['printed']) && $_GET['printed'] === '1';
$sentQuery = "
    SELECT id, name, phone, city, address, total_pairs, total_due, cart_json, status, tracking_number, shipped_at, awb_printed_at
    FROM orders
    WHERE tracking_number != '' AND status = 'Transmis curierului'
" . ($showPrinted ? '' : ' AND awb_printed_at IS NULL') . "
    ORDER BY shipped_at DESC
    LIMIT 50
";
$sent = $pdo->query($sentQuery)->fetchAll(PDO::FETCH_ASSOC);

// Contor AWB-uri printate (pentru badge)
$printedCount = (int)$pdo->query("SELECT COUNT(*) FROM orders WHERE tracking_number != '' AND status = 'Transmis curierului' AND awb_printed_at IS NOT NULL")->fetchColumn();

// Contor comenzi sincronizabile (pentru badge sincronizare)
$syncableCount = (int)$pdo->query("SELECT COUNT(*) FROM orders WHERE tracking_number != '' AND status NOT IN ('Livrat','Retur depozit','Anulat')")->fetchColumn();

// Ultima sincronizare și cheie cron
$syncInfo = $pdo->query("SELECT muvi_last_sync_at, muvi_cron_key FROM settings WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
$lastSyncAt = $syncInfo['muvi_last_sync_at'] ?? null;
$cronKey = $syncInfo['muvi_cron_key'] ?? '';
$hoursSinceSync = $lastSyncAt ? (time() - strtotime($lastSyncAt)) / 3600 : 999;
$autoSync = ($hoursSinceSync > 6 && $syncableCount > 0);

// ─── Comenzi livrate cu ramburs neîncasat ─────────────────────────────────────
$rambursOrders = $pdo->query("
    SELECT id, name, phone, city, total_pairs, total_due, tracking_number, delivered_at
    FROM orders
    WHERE status = 'Livrat' AND ramburs_collected_at IS NULL AND total_due > 0
    ORDER BY delivered_at ASC
")->fetchAll(PDO::FETCH_ASSOC);
$rambursTotal = array_sum(array_column($rambursOrders, 'total_due'));

$page_title = 'AWB MUVI — Socks CRM';
$page_extra_head = <<<'CSS'
<style>
    .awb-section { margin-bottom: 32px; }
    .awb-section h2 { font-size: 18px; font-weight: 600; margin-bottom: 16px; display: flex; align-items: center; gap: 10px; }
    .awb-section h2 .count { font-size: 13px; font-weight: 500; background: var(--primary); color: white; padding: 2px 10px; border-radius: 20px; }

    .awb-table { width: 100%; border-collapse: collapse; font-size: 13px; background: var(--card-bg); border-radius: 12px; overflow: hidden; border: 1px solid var(--border); }
    .awb-table th { text-align: left; padding: 10px 14px; font-size: 12px; color: var(--text-muted); font-weight: 600; border-bottom: 2px solid var(--border); background: #f9fafb; }
    .awb-table td { padding: 10px 14px; border-bottom: 1px solid var(--border); vertical-align: middle; }
    .awb-table tr:last-child td { border-bottom: none; }
    .awb-table tr:hover { background: #f0f5ff; }

    .awb-code { font-family: monospace; font-weight: 600; font-size: 13px; color: var(--primary); }
    .awb-comment { font-size: 12px; color: var(--text-muted); max-width: 200px; }

    .awb-actions-bar { display: flex; gap: 12px; align-items: center; margin-bottom: 16px; flex-wrap: wrap; }
    .awb-actions-bar .btn { padding: 10px 20px; border: none; border-radius: 8px; font-size: 14px; font-weight: 600; cursor: pointer; display: inline-flex; align-items: center; gap: 8px; }
    .btn-generate { background: var(--primary); color: white; }
    .btn-generate:hover { background: #2563eb; }
    .btn-generate:disabled { opacity: .5; cursor: not-allowed; }
    .btn-print { background: #059669; color: white; }
    .btn-print:hover { background: #047857; }
    .btn-sync { background: #7c3aed; color: white; }
    .btn-sync:hover { background: #6d28d9; }
    .btn-sync:disabled { opacity: .5; cursor: not-allowed; }
    .btn-select-all { background: var(--card-bg); color: var(--text); border: 1px solid var(--border) !important; }

    .sync-log { max-height: 300px; overflow-y: auto; font-size: 12px; background: #f9fafb; border: 1px solid var(--border); border-radius: 8px; padding: 12px; display: none; }
    .sync-log .log-row { padding: 4px 0; border-bottom: 1px solid #f0f0f0; display: flex; gap: 8px; align-items: center; }
    .sync-log .log-row:last-child { border-bottom: none; }
    .sync-log .log-awb { font-family: monospace; font-weight: 600; color: var(--primary); min-width: 160px; }
    .sync-log .log-badge { padding: 2px 8px; border-radius: 4px; font-size: 11px; font-weight: 600; }
    .sync-log .log-badge.updated { background: #dcfce7; color: #166534; }
    .sync-log .log-badge.skip { background: #f3f4f6; color: #6b7280; }
    .sync-log .log-badge.retur { background: #fce7f3; color: #9d174d; }
    .sync-log .log-badge.depozit { background: #e9d5ff; color: #6b21a8; }

    .cb-awb { width: 18px; height: 18px; cursor: pointer; accent-color: var(--primary); }

    .awb-empty { text-align: center; padding: 40px; color: var(--text-muted); font-size: 14px; }

    .awb-result { padding: 4px 10px; border-radius: 6px; font-size: 12px; font-weight: 500; }
    .awb-result.ok { background: #dcfce7; color: #166534; }
    .awb-result.err { background: #fee2e2; color: #991b1b; }
    .awb-result.skip { background: #fef3c7; color: #92400e; }

    @media (max-width: 768px) {
        .awb-table { font-size: 12px; }
        .awb-table th, .awb-table td { padding: 8px 10px; }
    }
</style>
CSS;

require_once __DIR__ . '/includes/head.php';
?>

<?php $active_page = 'awb'; require_once __DIR__ . '/includes/sidebar.php'; ?>
<main class="main-content">
    <div class="topbar">
        <h1 class="page-title">🚚 AWB-uri MUVI</h1>
    </div>
    <div class="content-scroll">

        <!-- ═══ SECȚIUNE 1: Comenzi gata de expediere ═══ -->
        <div class="awb-section">
            <h2>Pregătite pentru expediere <span class="count"><?= count($ready) ?></span></h2>

            <?php if (empty($ready)): ?>
                <div class="awb-empty">Nicio comandă pregătită. Comenzile cu status „Confirmat" sau „Împachetat" fără AWB vor apărea aici.</div>
            <?php else: ?>
                <div class="awb-actions-bar">
                    <button class="btn btn-select-all" onclick="toggleSelectAll()">☑ Selectează tot</button>
                    <button class="btn btn-generate" id="btn-gen" onclick="generateSelectedAwbs()">
                        📦 Generează AWB-uri (<span id="sel-count">0</span>)
                    </button>
                </div>

                <table class="awb-table" id="tbl-ready">
                    <thead>
                        <tr>
                            <th style="width:40px"></th>
                            <th>#</th>
                            <th>Client</th>
                            <th>Telefon</th>
                            <th>Localitate</th>
                            <th>Adresă</th>
                            <th>Coș</th>
                            <th>Sumă</th>
                            <th>Status</th>
                            <th>Rezultat</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($ready as $row):
                            $cart = json_decode($row['cart_json'], true) ?: [];
                            $cartParts = [];
                            $skuLabels = ['white_36_40' => 'Albe 36-40', 'white_41_45' => 'Albe 41-45', 'black_36_40' => 'Negre 36-40', 'black_41_45' => 'Negre 41-45'];
                            foreach ($skuLabels as $sku => $lbl) {
                                $q = (int)($cart[$sku]['qty'] ?? 0);
                                if ($q > 0) $cartParts[] = "$lbl ×$q";
                            }
                        ?>
                        <tr id="row-<?= $row['id'] ?>">
                            <td><input type="checkbox" class="cb-awb" value="<?= $row['id'] ?>" onchange="updateSelCount()"></td>
                            <td><strong>#<?= $row['id'] ?></strong></td>
                            <td><?= htmlspecialchars($row['name']) ?></td>
                            <td><?= htmlspecialchars($row['phone']) ?></td>
                            <td><?= htmlspecialchars($row['city']) ?></td>
                            <td style="max-width:180px;font-size:12px;color:var(--text-muted);"><?= htmlspecialchars($row['address']) ?></td>
                            <td class="awb-comment"><?= htmlspecialchars(implode(', ', $cartParts)) ?></td>
                            <td><strong><?= number_format((int)$row['total_due'], 0, '.', ' ') ?> Lei</strong></td>
                            <td><span class="status-badge status-<?= str_replace(' ', '', $row['status']) ?>"><?= htmlspecialchars($row['status']) ?></span></td>
                            <td id="res-<?= $row['id'] ?>">—</td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <!-- ═══ SECȚIUNE 2: AWB-uri generate (Transmise) ═══ -->
        <div class="awb-section">
            <h2>Transmise la curier <span class="count"><?= count($sent) ?></span></h2>

            <?php if (empty($sent) && !$showPrinted): ?>
                <div class="awb-empty">
                    Nicio comandă neprintată.
                    <?php if ($printedCount > 0): ?>
                        <br><a href="?printed=1" style="color:var(--primary);font-weight:500;">Arată <?= $printedCount ?> AWB-uri deja printate</a>
                    <?php endif; ?>
                </div>
            <?php elseif (empty($sent)): ?>
                <div class="awb-empty">Nicio comandă transmisă.</div>
            <?php else: ?>
                <div class="awb-actions-bar">
                    <button class="btn btn-select-all" onclick="toggleSelectAllSent()">☑ Selectează tot</button>
                    <button class="btn btn-print" id="btn-print" onclick="printSelectedAwbs()">
                        🖨️ Printează AWB-uri (<span id="print-count">0</span>)
                    </button>
                    <?php if ($showPrinted): ?>
                        <a href="?" class="btn btn-select-all" style="text-decoration:none;">🔙 Doar neprintate</a>
                    <?php elseif ($printedCount > 0): ?>
                        <a href="?printed=1" class="btn btn-select-all" style="text-decoration:none;">📋 Arată printate (<?= $printedCount ?>)</a>
                    <?php endif; ?>
                </div>
                <table class="awb-table" id="tbl-sent">
                    <thead>
                        <tr>
                            <th style="width:40px"></th>
                            <th>#</th>
                            <th>Client</th>
                            <th>Localitate</th>
                            <th>Sumă COD</th>
                            <th>AWB</th>
                            <th>Transmis la</th>
                            <th>Printat</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($sent as $row): ?>
                        <tr>
                            <td><input type="checkbox" class="cb-print" value="<?= htmlspecialchars($row['tracking_number']) ?>" onchange="updatePrintCount()"></td>
                            <td><strong>#<?= $row['id'] ?></strong></td>
                            <td><?= htmlspecialchars($row['name']) ?></td>
                            <td><?= htmlspecialchars($row['city']) ?></td>
                            <td><strong><?= number_format((int)$row['total_due'], 0, '.', ' ') ?> Lei</strong></td>
                            <td><span class="awb-code"><?= htmlspecialchars($row['tracking_number']) ?></span></td>
                            <td style="font-size:12px;color:var(--text-muted);"><?= $row['shipped_at'] ? date('d.m.Y \l\a H:i', strtotime($row['shipped_at'])) : '—' ?></td>
                            <td><?php if ($row['awb_printed_at']): ?><span style="font-size:11px;color:#059669;">✓ <?= date('d.m H:i', strtotime($row['awb_printed_at'])) ?></span><?php else: ?><span style="font-size:11px;color:var(--text-muted);">—</span><?php endif; ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <!-- ═══ SECȚIUNE 3: Sincronizare MUVI ═══ -->
        <div class="awb-section">
            <h2>🔄 Sincronizare statusuri MUVI <span class="count"><?= $syncableCount ?></span></h2>

            <div class="awb-actions-bar">
                <button class="btn btn-sync" id="btn-sync" onclick="syncMuviStatuses('recent')">
                    🔄 Sincronizează (ultimele 20 zile)
                </button>
                <button class="btn btn-select-all" onclick="syncMuviStatuses('full')">
                    📄 Sincronizare completă
                </button>
            </div>

            <div class="sync-log" id="sync-log"></div>

            <div style="font-size:13px;color:var(--text-muted);margin-top:12px;">
                <?php if ($syncableCount > 0): ?>
                    <?= $syncableCount ?> comenzi cu AWB în așteptare.
                <?php else: ?>
                    Nicio comandă de sincronizat. Toate sunt în status final.
                <?php endif; ?>
                <br>
                <strong>Ultima sincronizare:</strong>
                <?= $lastSyncAt ? date('d.m.Y H:i', strtotime($lastSyncAt)) : 'niciodată' ?>
                <?php if ($autoSync): ?>
                    <span style="color:#7c3aed;font-weight:600;"> — auto-sync se lansează...</span>
                <?php endif; ?>
            </div>

            <details style="margin-top:12px;font-size:12px;color:var(--text-muted);">
                <summary style="cursor:pointer;font-weight:500;">Cron URL (pentru sincronizare automată)</summary>
                <div style="margin-top:8px;background:#f9fafb;border:1px solid var(--border);border-radius:8px;padding:10px;word-break:break-all;font-family:monospace;font-size:11px;">
                    <?= htmlspecialchars((isset($_SERVER['HTTPS']) ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . dirname($_SERVER['SCRIPT_NAME']) . '/api/cron_sync_awb.php?key=' . $cronKey) ?>
                </div>
                <div style="margin-top:6px;">Adaugă acest URL în Windows Task Scheduler (cu curl) pentru sincronizare automată de 3 ori pe zi.</div>
            </details>
        </div>

        <!-- ─── Secțiune 4: Ramburs de la MUVI ─── -->
        <div class="awb-section">
            <h2>💰 Ramburs de încasat <span class="count" style="background:#b45309;"><?= count($rambursOrders) ?></span></h2>

            <?php if (empty($rambursOrders)): ?>
                <div class="awb-empty">✓ Toate rambursurile au fost încasate.</div>
            <?php else: ?>
                <div class="awb-actions-bar">
                    <button class="btn btn-select-all" onclick="toggleSelectAllRamburs(this)">☐ Selectează tot</button>
                    <button class="btn" style="background:#b45309;color:white;" onclick="markRambursCollected()" id="btn-ramburs">
                        💰 Marchează încasat (<span id="ramburs-sel-count">0</span>)
                    </button>
                    <span style="font-size:14px;font-weight:600;color:#b45309;margin-left:auto;">
                        Total: <?= number_format($rambursTotal, 0, ',', ' ') ?> MDL
                    </span>
                </div>

                <table class="awb-table">
                    <thead>
                        <tr>
                            <th style="width:35px;"></th>
                            <th>ID</th>
                            <th>Client</th>
                            <th>Oraș</th>
                            <th>AWB</th>
                            <th>Perechi</th>
                            <th>Sumă</th>
                            <th>Livrat la</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rambursOrders as $o): ?>
                        <tr>
                            <td><input type="checkbox" class="cb-awb cb-ramburs" value="<?= $o['id'] ?>" onchange="updateRambursCount()"></td>
                            <td>#<?= $o['id'] ?></td>
                            <td style="font-weight:600;"><?= htmlspecialchars($o['name']) ?></td>
                            <td><?= htmlspecialchars($o['city']) ?></td>
                            <td class="awb-code"><?= htmlspecialchars($o['tracking_number']) ?></td>
                            <td><?= $o['total_pairs'] ?></td>
                            <td style="font-weight:700;color:#166534;"><?= number_format($o['total_due'], 0, ',', ' ') ?> MDL</td>
                            <td><?= $o['delivered_at'] ? date('d.m.Y', strtotime($o['delivered_at'])) : '—' ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

    </div>
</main>

<!-- Toast container -->
<div class="crm-toast-container" id="toast-container"></div>

<!-- Modal template -->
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
// ═══ CRM Toast System ═══════════════════════════════════════════════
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
        setTimeout(() => {
            toast.classList.remove('show');
            setTimeout(() => toast.remove(), 300);
        }, duration);
    }
}

// ═══ CRM Confirm Modal ══════════════════════════════════════════════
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
    if (crmModalResolve) {
        crmModalResolve(result);
        crmModalResolve = null;
    }
}

// ESC key closes modal
document.addEventListener('keydown', e => {
    if (e.key === 'Escape' && document.getElementById('crm-modal').classList.contains('show')) {
        crmModalClose(false);
    }
});

// ─── Select helpers ──────────────────────────────────────────────
function updateSelCount() {
    const n = document.querySelectorAll('.cb-awb:checked').length;
    document.getElementById('sel-count').textContent = n;
    document.getElementById('btn-gen').disabled = n === 0;
}

function toggleSelectAll() {
    const boxes = document.querySelectorAll('.cb-awb');
    const allChecked = [...boxes].every(b => b.checked);
    boxes.forEach(b => b.checked = !allChecked);
    updateSelCount();
}

function updatePrintCount() {
    const printCountEl = document.getElementById('print-count');
    if (printCountEl) {
        printCountEl.textContent = document.querySelectorAll('.cb-print:checked').length;
    }
}

function toggleSelectAllSent() {
    const boxes = document.querySelectorAll('.cb-print');
    const allChecked = [...boxes].every(b => b.checked);
    boxes.forEach(b => b.checked = !allChecked);
    updatePrintCount();
}

// ─── Generare AWB-uri ────────────────────────────────────────────
async function generateSelectedAwbs() {
    const ids = [...document.querySelectorAll('.cb-awb:checked')].map(cb => parseInt(cb.value));
    if (ids.length === 0) return;

    const confirmed = await crmConfirm(
        'Generare AWB-uri',
        `Se vor genera <strong>${ids.length}</strong> AWB-uri MUVI.<br>Comenzile vor trece în status „Transmis curierului".`,
        { icon: '📦', confirmText: 'Generează', confirmClass: 'primary' }
    );
    if (!confirmed) return;

    const btn = document.getElementById('btn-gen');
    btn.disabled = true;
    btn.innerHTML = '⏳ Se generează...';

    try {
        const res = await fetch('api/generate_awb.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ order_ids: ids })
        });
        const data = await res.json();

        if (data.results) {
            let successCount = 0, errorCount = 0;
            data.results.forEach(r => {
                const cell = document.getElementById('res-' + r.order_id);
                if (!cell) return;
                if (r.success) {
                    successCount++;
                    cell.innerHTML = '<span class="awb-result ok">✓ ' + r.awb + '</span>';
                } else if (r.skipped) {
                    cell.innerHTML = '<span class="awb-result skip">↩ ' + r.awb + '</span>';
                } else {
                    errorCount++;
                    cell.innerHTML = '<span class="awb-result err">✗ ' + (r.error || 'Eroare') + '</span>';
                }
            });
            
            // Toast cu rezultat
            if (errorCount === 0) {
                crmToast('AWB-uri generate cu succes!', `${successCount} AWB-uri create. Pagina se va reîncărca...`, 'success');
            } else {
                crmToast('Generare parțială', `${successCount} reușite, ${errorCount} erori`, 'warning');
            }
            
            setTimeout(() => location.reload(), 1500);
        } else {
            crmToast('Eroare', data.message || 'A apărut o eroare necunoscută', 'error');
        }
    } catch (e) {
        crmToast('Eroare de rețea', e.message, 'error');
    } finally {
        btn.disabled = false;
        btn.innerHTML = '📦 Generează AWB-uri (<span id="sel-count">0</span>)';
        updateSelCount();
    }
}

// ─── Printare PDF ────────────────────────────────────────────────
async function printSelectedAwbs() {
    const awbs = [...document.querySelectorAll('.cb-print:checked')].map(cb => cb.value);
    if (awbs.length === 0) { 
        crmToast('Selectează AWB-uri', 'Bifează cel puțin un AWB pentru printare', 'warning'); 
        return; 
    }
    
    // Verifică mai întâi dacă PDF-ul se poate genera
    const url = 'api/get_awb_pdf.php';
    
    try {
        const res = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ awbs: awbs })
        });
        const contentType = res.headers.get('content-type') || '';
        
        if (contentType.includes('application/json')) {
            // E o eroare JSON
            const data = await res.json();
            crmToast('Eroare PDF', data.message || 'Nu s-a putut genera PDF-ul', 'error', 6000);
        } else if (contentType.includes('application/pdf')) {
            // E PDF valid - deschide într-o fereastră nouă
            const blob = await res.blob();
            const pdfUrl = URL.createObjectURL(blob);
            window.open(pdfUrl, '_blank');
            crmToast('PDF deschis', `${awbs.length} AWB-uri marcate ca printate`, 'success', 3000);
            // Reîncarcă pagina după 1.5s pentru a ascunde AWB-urile printate
            setTimeout(() => location.reload(), 1500);
        } else {
            crmToast('Eroare', 'Răspuns neașteptat de la server', 'error');
        }
    } catch (e) {
        crmToast('Eroare de rețea', e.message, 'error');
    }
}

// ─── Sincronizare MUVI statusuri ──────────────────────────────────────
async function syncMuviStatuses(mode = 'recent') {
    const label = mode === 'full' ? 'COMPLETĂ (toată foaia)' : 'ultimele 20 zile';
    const confirmed = await crmConfirm(
        'Sincronizare MUVI',
        `Se vor verifica statusurile la MUVI pentru <strong>${label}</strong>.<br>Comenzile livrate/returnate se vor actualiza automat.`,
        { icon: '🔄', confirmText: 'Sincronizează', confirmClass: 'primary' }
    );
    if (!confirmed) return;

    const btn = document.getElementById('btn-sync');
    btn.disabled = true;
    btn.innerHTML = '⏳ Se sincronizează...';

    const logDiv = document.getElementById('sync-log');
    logDiv.style.display = 'block';
    logDiv.innerHTML = '<div style="padding:8px;color:var(--text-muted);">Se interoghează MUVI API...</div>';

    try {
        const res = await fetch('api/sync_awb_status.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ mode: mode })
        });

        // Verifică dacă răspunsul e valid înainte de parsare
        const text = await res.text();
        let data;
        try {
            data = JSON.parse(text);
        } catch (parseErr) {
            console.error('Sync response invalid:', res.status, text.substring(0, 500));
            crmToast('Eroare server', `Răspuns invalid (HTTP ${res.status}). Verifică logurile serverului.`, 'error', 8000);
            logDiv.innerHTML = `<div style="padding:8px;color:#991b1b;">Eroare server (HTTP ${res.status}): răspuns invalid.<br><pre style="font-size:11px;max-height:100px;overflow:auto;">${text.substring(0, 300) || '(gol)'}</pre></div>`;
            return;
        }

        if (data.success) {
            let html = '';
            if (data.results && data.results.length > 0) {
                data.results.forEach(r => {
                    let badge = '';
                    if (r.action === 'updated') {
                        const cls = r.new_status === 'Retur' ? 'retur' : r.new_status === 'Retur depozit' ? 'depozit' : 'updated';
                        badge = `<span class="log-badge ${cls}">${r.old_status} → ${r.new_status}</span>`;
                        if (r.note) badge += `<span style="font-size:11px;color:var(--text-muted);">${r.note}</span>`;
                    } else if (r.action === 'note') {
                        badge = `<span class="log-badge skip">notă actualizată</span>`;
                    } else if (r.action === 'error') {
                        badge = `<span class="log-badge" style="background:#fee2e2;color:#991b1b;">❌ ${r.note || 'eroare API'}</span>`;
                    } else {
                        badge = `<span class="log-badge skip">fără schimbări</span>`;
                    }
                    html += `<div class="log-row">
                        <span style="font-weight:600;min-width:40px;">#${r.order_id}</span>
                        <span class="log-awb">${r.awb}</span>
                        ${badge}
                    </div>`;
                });
            } else {
                html = '<div style="padding:8px;color:var(--text-muted);">Nicio comandă de procesat.</div>';
            }

            // Afișează debug info dacă există
            if (data.debug && data.debug.length > 0) {
                html += '<details style="margin-top:12px;"><summary style="cursor:pointer;font-weight:600;font-size:12px;color:#7c3aed;">\uD83D\uDD0D Debug MUVI API (' + data.debug.length + ' mesaje)</summary>';
                html += '<div style="margin-top:8px;font-size:11px;font-family:monospace;background:#f3f0ff;border:1px solid #e9d5ff;border-radius:6px;padding:10px;max-height:300px;overflow-y:auto;">';
                data.debug.forEach(msg => {
                    const isErr = msg.toLowerCase().includes('error') || msg.toLowerCase().includes('gol') || msg.toLowerCase().includes('eroare');
                    html += `<div style="padding:3px 0;border-bottom:1px solid #e9d5ff;color:${isErr ? '#991b1b' : '#374151'};">${msg}</div>`;
                });
                html += '</div></details>';
            }

            // Afișează diagnostic (toate comenzile cu AWB + statusuri)
            if (data.diagnostic) {
                const diag = data.diagnostic;
                let diagHtml = '<details style="margin-top:8px;"><summary style="cursor:pointer;font-weight:600;font-size:12px;color:#b45309;">📊 Diagnostic BD — toate comenzile cu AWB</summary>';
                diagHtml += '<div style="margin-top:8px;font-size:11px;background:#fffbeb;border:1px solid #fde68a;border-radius:6px;padding:10px;">';
                
                // Status counts
                if (diag.status_counts) {
                    diagHtml += '<div style="margin-bottom:8px;font-weight:600;">Comenzi cu AWB per status:</div>';
                    for (const [status, count] of Object.entries(diag.status_counts)) {
                        const isExcluded = ['Livrat', 'Retur depozit', 'Anulat'].includes(status);
                        diagHtml += `<div style="padding:2px 0;${isExcluded ? 'color:#991b1b;' : 'color:#166534;font-weight:600;'}">${status}: ${count}${isExcluded ? ' (excluse din sync - status final)' : ' ← sincronizabile'}</div>`;
                    }
                }
                
                diagHtml += `<div style="margin-top:8px;font-weight:600;">Mode: ${diag.mode || '?'} | Query a găsit: ${diag.query_found ?? '0'} comenzi de sincronizat</div>`;
                
                // All AWB orders
                if (diag.all_awb_orders && diag.all_awb_orders.length > 0) {
                    diagHtml += '<div style="margin-top:8px;font-weight:600;">Lista completă comenzi cu AWB:</div>';
                    diagHtml += '<div style="max-height:200px;overflow-y:auto;font-family:monospace;font-size:10px;margin-top:4px;">';
                    diag.all_awb_orders.forEach(info => {
                        const isLivrat = info.includes('status=Livrat');
                        const isRetur = info.includes('status=Retur');
                        diagHtml += `<div style="padding:2px 0;border-bottom:1px solid #fde68a;color:${isLivrat ? '#166534' : isRetur ? '#991b1b' : '#374151'};">${info}</div>`;
                    });
                    diagHtml += '</div>';
                }
                
                diagHtml += `<div style="margin-top:8px;color:#92400e;font-size:11px;">ℹ️ ${diag.note || ''}</div>`;
                diagHtml += '</div></details>';
                html += diagHtml;
            }

            logDiv.innerHTML = html;

            if (data.updated > 0) {
                crmToast('Sincronizare finalizată', `${data.updated} comenzi actualizate din ${data.processed} procesate`, 'success', 5000);
                setTimeout(() => location.reload(), 3000);
            } else {
                crmToast('Sincronizare finalizată', `${data.processed} comenzi verificate, nicio schimbare`, 'info', 4000);
            }
        } else {
            crmToast('Eroare sincronizare', data.message || 'Eroare necunoscută', 'error');
            logDiv.innerHTML = '<div style="padding:8px;color:#991b1b;">' + (data.message || 'Eroare') + '</div>';
        }
    } catch (e) {
        crmToast('Eroare de rețea', e.message, 'error');
        logDiv.innerHTML = '<div style="padding:8px;color:#991b1b;">Eroare: ' + e.message + '</div>';
    } finally {
        btn.disabled = false;
        btn.innerHTML = '🔄 Sincronizează (ultimele 20 zile)';
    }
}

// ─── Auto-sync la încărcarea paginii (dacă >6 ore) ─────────────
<?php if ($autoSync): ?>
document.addEventListener('DOMContentLoaded', () => {
    setTimeout(async () => {
        const btn = document.getElementById('btn-sync');
        if (btn) btn.disabled = true;
        const logDiv = document.getElementById('sync-log');
        if (logDiv) {
            logDiv.style.display = 'block';
            logDiv.innerHTML = '<div style="padding:8px;color:#7c3aed;">\u23f3 Auto-sincronizare MUVI (>6h de la ultima)...</div>';
        }

        try {
            const res = await fetch('api/sync_awb_status.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ mode: 'recent' })
            });
            const text = await res.text();
            let data;
            try { data = JSON.parse(text); } catch(e) { console.error('Auto-sync response invalid:', res.status, text.substring(0, 500)); return; }
            if (data.success && data.updated > 0) {
                crmToast('Auto-sync MUVI', `${data.updated} comenzi actualizate`, 'success', 5000);
                setTimeout(() => location.reload(), 3000);
            } else if (data.success) {
                crmToast('Auto-sync MUVI', `${data.processed} verificate, f\u0103r\u0103 schimb\u0103ri`, 'info', 3000);
                if (logDiv) logDiv.style.display = 'none';
            }
        } catch (e) {
            console.error('Auto-sync error:', e);
        } finally {
            if (btn) btn.disabled = false;
        }
    }, 1000);
});
<?php endif; ?>

// ─── Ramburs helpers ────────────────────────────────────────────────
function updateRambursCount() {
    const checked = document.querySelectorAll('.cb-ramburs:checked');
    document.getElementById('ramburs-sel-count').textContent = checked.length;
}

function toggleSelectAllRamburs(btn) {
    const cbs = document.querySelectorAll('.cb-ramburs');
    const allChecked = [...cbs].every(c => c.checked);
    cbs.forEach(c => c.checked = !allChecked);
    btn.textContent = allChecked ? '☐ Selectează tot' : '☑ Deselectează';
    updateRambursCount();
}

async function markRambursCollected() {
    const ids = [...document.querySelectorAll('.cb-ramburs:checked')].map(c => parseInt(c.value));
    if (!ids.length) { crmToast('Atenție', 'Selectează cel puțin o comandă', 'warning'); return; }

    const ok = await crmConfirm('Confirmare ramburs', `Marchezi <b>${ids.length}</b> comenzi ca ramburs încasat?`, { icon: '💰', confirmText: 'Marchează', confirmClass: 'primary' });
    if (!ok) return;

    try {
        const res = await fetch('api/mark_ramburs.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ order_ids: ids, action: 'collect' })
        });
        const data = await res.json();
        if (data.success) {
            crmToast('Ramburs', `${data.affected} comenzi marcate ca încasat`, 'success');
            setTimeout(() => location.reload(), 1500);
        } else {
            crmToast('Eroare', data.message || 'Eroare necunoscută', 'error');
        }
    } catch(e) { crmToast('Eroare', 'Eroare de rețea', 'error'); }
}
</script>
