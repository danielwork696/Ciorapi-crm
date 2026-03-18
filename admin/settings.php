<?php
if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: index.php');
    exit;
}

require_once __DIR__ . '/../db/config.php';
require_once __DIR__ . '/includes/constants.php';

// Load current settings
$settings = [];
try {
    $settings = $pdo->query("SELECT * FROM settings WHERE id = 1")->fetch(PDO::FETCH_ASSOC) ?: [];
} catch (Exception $e) {
    $settings = [];
}

// Monthly settings
$monthly_rows = $pdo->query("SELECT * FROM monthly_settings ORDER BY month_id DESC")->fetchAll(PDO::FETCH_ASSOC);

// Stats for "About" card
$stat_orders    = (int)$pdo->query("SELECT COUNT(*) FROM orders")->fetchColumn();
$stat_clients   = (int)$pdo->query("SELECT COUNT(*) FROM customers")->fetchColumn();
$stat_stock_raw = $pdo->query("SELECT sku, SUM(CASE WHEN type='intrare' THEN qty WHEN type IN ('vânzare','defect') THEN -qty WHEN type='retur' THEN qty ELSE 0 END) as bal FROM stock_movements GROUP BY sku")->fetchAll(PDO::FETCH_KEY_PAIR);
$stat_stock     = array_sum($stat_stock_raw ?: []);

// Pricing from settings (or fallback to constants)
$pricing_json = $settings['pricing_json'] ?? null;
$pricing = $pricing_json ? json_decode($pricing_json, true) : null;
if (!$pricing) {
    $pricing = [
        'tiers' => PRICING_TIERS,
        'bulk_per_pair' => PRICING_BULK_PER_PAIR,
        'delivery_fee' => DELIVERY_FEE,
        'delivery_free_from' => DELIVERY_FREE_FROM,
        'min_order_pairs' => MIN_ORDER_PAIRS,
    ];
}

$page_title      = 'Setări — Socks CRM';
$page_extra_head = <<<'ADMINHEAD'
    <style>
        .settings-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 24px; max-width: 960px; }
        .settings-card { background: var(--card-bg); border: 1px solid var(--border); border-radius: 12px; padding: 24px; }
        .settings-card h3 { font-size: 15px; font-weight: 600; margin-bottom: 20px; display: flex; align-items: center; gap: 8px; }
        .settings-card .form-hint { font-size: 12px; color: var(--text-muted); margin-top: 4px; }
        .settings-actions { margin-top: 28px; max-width: 960px; }
        .settings-full { grid-column: 1 / -1; }
        .pricing-grid { display: grid; grid-template-columns: repeat(5, 1fr); gap: 8px; }
        .pricing-grid label { font-size: 12px; color: var(--text-muted); text-align: center; }
        .pricing-grid input { text-align: center; }
        .pricing-params { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; margin-top: 16px; }
        .monthly-table { width: 100%; border-collapse: collapse; font-size: 13px; }
        .monthly-table th { text-align: left; padding: 8px 10px; border-bottom: 2px solid var(--border); font-weight: 600; font-size: 12px; color: var(--text-muted); }
        .monthly-table td { padding: 6px 10px; border-bottom: 1px solid var(--border); }
        .monthly-table input { width: 80px; text-align: center; padding: 4px 6px; border: 1px solid var(--border); border-radius: 6px; font-size: 13px; }
        .monthly-add { display: flex; gap: 8px; margin-top: 12px; align-items: center; }
        .monthly-add input, .monthly-add select { padding: 6px 10px; border: 1px solid var(--border); border-radius: 6px; font-size: 13px; }
        .info-stats { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; margin-bottom: 16px; }
        .info-stat { text-align: center; padding: 12px; background: var(--bg); border-radius: 8px; }
        .info-stat .val { font-size: 22px; font-weight: 700; color: var(--primary); }
        .info-stat .lbl { font-size: 11px; color: var(--text-muted); margin-top: 2px; }
        .tg-test-row { display: flex; gap: 8px; align-items: center; margin-top: 12px; }
        .tg-test-row .result { font-size: 12px; font-weight: 600; }
    </style>
ADMINHEAD;
include __DIR__ . '/includes/head.php';
?>

<?php $active_page = 'settings'; include __DIR__ . '/includes/sidebar.php'; ?>

<main class="main-content">
    <header class="topbar">
        <h1 class="page-title">⚙️ Setări</h1>
    </header>

    <div class="content-scroll">
        <div class="settings-grid">

            <!-- ═══ 1. Parametri financiari ═══ -->
            <div class="settings-card">
                <h3>💰 Parametri financiari</h3>
                <div class="form-group">
                    <label class="form-label">Curs USD → MDL</label>
                    <div style="display:flex;gap:8px;align-items:center;">
                        <input type="number" step="0.01" class="form-input" id="set-usd" value="<?= htmlspecialchars($settings['usd_to_mdl'] ?? '17.50') ?>" style="flex:1;">
                        <button type="button" class="btn-save" onclick="fetchBnmRate('set-usd')" id="btn-fetch-rate" style="white-space:nowrap;padding:8px 12px;" title="Preia cursul BNM">🔄 BNM</button>
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label">Cost pereche (USD)</label>
                    <input type="number" step="0.01" class="form-input" id="set-cost" value="<?= htmlspecialchars($settings['cost_ciorap'] ?? '1.05') ?>">
                </div>
                <div class="form-group">
                    <label class="form-label">Capital inițial (MDL)</label>
                    <input type="number" step="0.01" class="form-input" id="set-capital" value="<?= htmlspecialchars($settings['starting_capital_mdl'] ?? '0') ?>">
                </div>
            </div>

            <!-- ═══ 2. Telegram ═══ -->
            <div class="settings-card">
                <h3>📨 Notificări Telegram</h3>
                <div class="form-group">
                    <label class="form-label">Bot Token</label>
                    <input type="text" class="form-input" id="set-tg-token" placeholder="123456:ABC-DEF..." value="<?= htmlspecialchars($settings['telegram_token'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label class="form-label">Chat ID</label>
                    <input type="text" class="form-input" id="set-tg-chat" placeholder="-1001234567890" value="<?= htmlspecialchars($settings['telegram_chat_id'] ?? '') ?>">
                </div>
                <p class="form-hint">La o comandă nouă de pe site, botul va trimite o notificare în chatul indicat. Lăsați gol pentru a dezactiva.</p>
                <div class="tg-test-row">
                    <button class="btn-save" onclick="testTelegram()" id="btn-tg-test">📤 Test</button>
                    <span class="result" id="tg-test-result"></span>
                </div>
            </div>

            <!-- ═══ 3. Prețuri ═══ -->
            <div class="settings-card settings-full">
                <h3>💲 Prețuri (grilă tarifară)</h3>
                <p class="form-hint" style="margin-top:-12px;margin-bottom:14px;">Preț per N perechi de șosete (MDL). Modificările se aplică comenzilor noi din admin.</p>
                <div class="pricing-grid">
                    <?php for ($i = 1; $i <= 10; $i++): ?>
                    <div style="text-align:center;">
                        <label><?= $i ?> <?= $i === 1 ? 'per.' : ($i < 5 ? 'per.' : 'per.') ?></label>
                        <input type="number" class="form-input" id="tier-<?= $i ?>" value="<?= (int)($pricing['tiers'][$i] ?? 0) ?>" min="0" style="margin-top:4px;">
                    </div>
                    <?php endfor; ?>
                </div>
                <div class="pricing-params">
                    <div class="form-group">
                        <label class="form-label">Angro (10+ per.), MDL/per.</label>
                        <input type="number" class="form-input" id="set-bulk" value="<?= (int)($pricing['bulk_per_pair'] ?? 40) ?>" min="0">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Livrare, MDL</label>
                        <input type="number" class="form-input" id="set-delivery" value="<?= (int)($pricing['delivery_fee'] ?? 40) ?>" min="0">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Gratuit de la (per.)</label>
                        <input type="number" class="form-input" id="set-free-from" value="<?= (int)($pricing['delivery_free_from'] ?? 6) ?>" min="1">
                    </div>
                </div>
                <div class="form-group" style="margin-top:12px; max-width:200px;">
                    <label class="form-label">Comandă min. (per.)</label>
                    <input type="number" class="form-input" id="set-min-order" value="<?= (int)($pricing['min_order_pairs'] ?? 3) ?>" min="1">
                </div>
            </div>

            <!-- ═══ 4. Setări pe luni ═══ -->
            <div class="settings-card settings-full">
                <h3>📅 Setări pe luni</h3>
                <p class="form-hint" style="margin-top:-12px;margin-bottom:14px;">Curs și cost individual pentru fiecare lună. Dacă nu este setat — se folosesc parametrii de mai sus.</p>
                <table class="monthly-table" id="monthly-table">
                    <thead>
                        <tr>
                            <th>Luna</th>
                            <th>Curs USD→MDL</th>
                            <th>Cost (USD)</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($monthly_rows)): ?>
                            <tr id="monthly-empty"><td colspan="4" style="text-align:center; padding:20px; color:var(--text-muted);">Nicio setare pe luni</td></tr>
                        <?php else: ?>
                            <?php foreach ($monthly_rows as $mr): ?>
                            <tr data-month="<?= htmlspecialchars($mr['month_id']) ?>">
                                <td style="font-weight:600;"><?= htmlspecialchars($mr['month_id']) ?></td>
                                <td><input type="number" step="0.01" class="ms-usd" value="<?= htmlspecialchars($mr['usd_to_mdl']) ?>"></td>
                                <td><input type="number" step="0.01" class="ms-cost" value="<?= htmlspecialchars($mr['cost_ciorap']) ?>"></td>
                                <td><button class="tbl-btn" style="color:var(--error)" onclick="deleteMonthly('<?= htmlspecialchars($mr['month_id']) ?>', this)">✕</button></td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
                <div class="monthly-add">
                    <input type="month" id="new-month" style="width:160px;">
                    <input type="number" step="0.01" id="new-ms-usd" placeholder="Curs" style="width:100px;">
                    <input type="number" step="0.01" id="new-ms-cost" placeholder="Cost" style="width:120px;">
                    <button class="btn-save" onclick="addMonthly()">+ Adaugă</button>
                </div>
            </div>

            <!-- ═══ 5. MUVI Courier ═══ -->
            <div class="settings-card settings-full">
                <h3>🚚 MUVI Courier (AWB)</h3>
                <p class="form-hint" style="margin-top:-12px;margin-bottom:14px;">Credențiale API pentru generarea AWB-urilor prin serviciul MUVI. <a href="index.php?action=awb" style="color:var(--primary);">Deschide pagina AWB →</a></p>
                <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:12px;">
                    <div class="form-group">
                        <label class="form-label">Username API</label>
                        <input type="text" class="form-input" id="set-muvi-user" value="<?= htmlspecialchars($settings['muvi_username'] ?: 'exclusiv') ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Parola API</label>
                        <input type="password" class="form-input" id="set-muvi-pass" value="<?= htmlspecialchars($settings['muvi_password'] ?: '85oYPLAcV1') ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Prefix AWB</label>
                        <input type="text" class="form-input" id="set-muvi-prefix" value="<?= htmlspecialchars($settings['muvi_awb_prefix'] ?: 'EXN') ?>" maxlength="5">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Cod filială (Branch)</label>
                        <input type="text" class="form-input" id="set-muvi-branch" value="<?= htmlspecialchars($settings['muvi_branch_code'] ?: '000174127') ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Cod contact</label>
                        <input type="text" class="form-input" id="set-muvi-contact" value="<?= htmlspecialchars($settings['muvi_contact_code'] ?: '000168790') ?>">
                    </div>
                </div>
            </div>

            <!-- ═══ 6. Bot Facebook/Instagram ═══ -->
            <div class="settings-card">
                <h3>🤖 Bot Extractor (Facebook / Instagram)</h3>
                <p class="form-hint" style="margin-top:-12px;margin-bottom:14px;">Cheie API pentru scriptul care extrage automat comenzi din mesajele Facebook/Instagram.</p>
                <div class="form-group">
                    <label class="form-label">API Key</label>
                    <input type="text" class="form-input" id="set-bot-key" value="<?= htmlspecialchars($settings['bot_api_key'] ?? '') ?>" placeholder="Generează o cheie secretă...">
                </div>
                <button class="btn-save" type="button" onclick="document.getElementById('set-bot-key').value = crypto.randomUUID().replace(/-/g,'')" style="margin-top:4px;">🔑 Generează cheie</button>
            </div>

            <!-- ═══ 7. Facebook Ads (Meta) ═══ -->
            <div class="settings-card">
                <h3>📊 Facebook Ads (Meta)</h3>
                <p class="form-hint" style="margin-top:-12px;margin-bottom:14px;">Conectare la Facebook Ads API pentru sincronizare automată a bugetelor de publicitate pe zi.</p>
                <div class="form-group">
                    <label class="form-label">Ad Account ID</label>
                    <input type="text" class="form-input" id="set-fb-account" placeholder="act_8627970253961003" value="<?= htmlspecialchars($settings['fb_ad_account_id'] ?? '') ?>">
                    <div class="form-hint">Formatul: act_XXXXXXXXXXXX</div>
                </div>
                <div class="form-group">
                    <label class="form-label">Access Token</label>
                    <textarea class="form-input" id="set-fb-token" rows="3" placeholder="EAAWZABaMZA7FEB..." style="font-size:12px;font-family:monospace;resize:vertical;"><?= htmlspecialchars($settings['fb_access_token'] ?? '') ?></textarea>
                    <div class="form-hint">Long-lived token (~60 zile). Se reînnoiește automat la fiecare sincronizare.</div>
                </div>
                <div class="tg-test-row">
                    <button class="btn-save" onclick="testFbAds()" id="btn-fb-test">🔍 Verifică conexiunea</button>
                    <span class="result" id="fb-test-result"></span>
                </div>
            </div>

            <!-- ═══ 8. Schimbare parolă ═══ -->
            <div class="settings-card">
                <h3>🔐 Securitate</h3>
                <div class="form-group">
                    <label class="form-label">Parola curentă</label>
                    <input type="password" class="form-input" id="pw-current" autocomplete="current-password">
                </div>
                <div class="form-group">
                    <label class="form-label">Parola nouă</label>
                    <input type="password" class="form-input" id="pw-new" autocomplete="new-password">
                </div>
                <div class="form-group">
                    <label class="form-label">Confirmare</label>
                    <input type="password" class="form-input" id="pw-confirm" autocomplete="new-password">
                </div>
                <button class="btn-save" onclick="changePassword()" style="margin-top:8px;">Schimbă parola</button>
                <span id="pw-result" style="margin-left:10px;font-size:13px;font-weight:600;"></span>
            </div>

            <!-- ═══ 6. Despre sistem ═══ -->
            <div class="settings-card">
                <h3>📋 Despre sistem</h3>
                <div class="info-stats">
                    <div class="info-stat">
                        <div class="val"><?= $stat_orders ?></div>
                        <div class="lbl">Comenzi</div>
                    </div>
                    <div class="info-stat">
                        <div class="val"><?= $stat_clients ?></div>
                        <div class="lbl">Clienți</div>
                    </div>
                    <div class="info-stat">
                        <div class="val"><?= $stat_stock ?></div>
                        <div class="lbl">Per. în stoc</div>
                    </div>
                </div>
                <div style="font-size:13px; color:var(--text-muted); line-height:1.8;">
                    <div><strong>Versiune:</strong> Socks CRM v1.0</div>
                    <div><strong>Server:</strong> PHP <?= phpversion() ?></div>
                    <div><strong>Fus orar:</strong> <?= date_default_timezone_get() ?></div>
                    <div><strong>BD:</strong> <?= $pdo->query("SELECT DATABASE()")->fetchColumn() ?></div>
                </div>
            </div>

        </div>

        <!-- ═══ Buton salvare ═══ -->
        <div class="settings-actions">
            <button class="btn-primary" onclick="saveAllSettings()">💾 Salvează toate setările</button>
        </div>
    </div>
</main>

<div class="toast" id="toast"><span id="toast-text">✓ Salvat</span></div>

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

function showToast(text = 'Salvat') {
    const t = document.getElementById('toast');
    document.getElementById('toast-text').textContent = text;
    t.classList.add('show');
    setTimeout(() => t.classList.remove('show'), 2200);
}

// ── Save all settings (finances + telegram + pricing) ───────────────────
async function saveAllSettings() {
    // Collect pricing tiers
    const tiers = {};
    for (let i = 1; i <= 10; i++) {
        tiers[i] = parseInt(document.getElementById('tier-' + i).value) || 0;
    }

    const payload = {
        action: 'save_general',
        usd_to_mdl: parseFloat(document.getElementById('set-usd').value) || 0,
        cost_ciorap: parseFloat(document.getElementById('set-cost').value) || 0,
        starting_capital_mdl: parseFloat(document.getElementById('set-capital').value) || 0,
        telegram_token: document.getElementById('set-tg-token').value.trim(),
        telegram_chat_id: document.getElementById('set-tg-chat').value.trim(),
        pricing: {
            tiers: tiers,
            bulk_per_pair: parseInt(document.getElementById('set-bulk').value) || 0,
            delivery_fee: parseInt(document.getElementById('set-delivery').value) || 0,
            delivery_free_from: parseInt(document.getElementById('set-free-from').value) || 1,
            min_order_pairs: parseInt(document.getElementById('set-min-order').value) || 1
        },
        muvi_username: document.getElementById('set-muvi-user').value.trim(),
        muvi_password: document.getElementById('set-muvi-pass').value.trim(),
        muvi_awb_prefix: document.getElementById('set-muvi-prefix').value.trim(),
        muvi_branch_code: document.getElementById('set-muvi-branch').value.trim(),
        muvi_contact_code: document.getElementById('set-muvi-contact').value.trim(),
        bot_api_key: document.getElementById('set-bot-key').value.trim(),
        fb_access_token: document.getElementById('set-fb-token').value.trim(),
        fb_ad_account_id: document.getElementById('set-fb-account').value.trim()
    };

    // Also collect monthly settings from table
    const monthlyRows = document.querySelectorAll('#monthly-table tbody tr[data-month]');
    const monthly = [];
    monthlyRows.forEach(tr => {
        monthly.push({
            month_id: tr.dataset.month,
            usd_to_mdl: parseFloat(tr.querySelector('.ms-usd').value) || 0,
            cost_ciorap: parseFloat(tr.querySelector('.ms-cost').value) || 0
        });
    });
    payload.monthly = monthly;

    try {
        const res = await fetch('api/save_settings.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });
        const data = await res.json();
        if (data.success) showToast('✓ Toate setările au fost salvate');
        else alert('Eroare: ' + (data.message || 'Necunoscută'));
    } catch (e) {
        alert('Eroare de rețea');
    }
}

// ── Monthly: add row ────────────────────────────────────────────────────
function addMonthly() {
    const monthEl = document.getElementById('new-month');
    const month = monthEl.value;
    if (!month) { alert('Selectați luna'); return; }
    const usd = document.getElementById('new-ms-usd').value || document.getElementById('set-usd').value;
    const cost = document.getElementById('new-ms-cost').value || document.getElementById('set-cost').value;

    // Check if already exists
    if (document.querySelector(`tr[data-month="${month}"]`)) {
        alert('Această lună este deja adăugată');
        return;
    }

    const empty = document.getElementById('monthly-empty');
    if (empty) empty.remove();

    const tbody = document.querySelector('#monthly-table tbody');
    const tr = document.createElement('tr');
    tr.dataset.month = month;
    tr.innerHTML = `
        <td style="font-weight:600;">${month}</td>
        <td><input type="number" step="0.01" class="ms-usd" value="${parseFloat(usd)}"></td></td></td>
        <td><input type="number" step="0.01" class="ms-cost" value="${parseFloat(cost)}"></td>
        <td><button class="tbl-btn" style="color:var(--error)" onclick="deleteMonthly('${month}', this)">✕</button></td>
    `;
    tbody.prepend(tr);
    monthEl.value = '';
    document.getElementById('new-ms-usd').value = '';
    document.getElementById('new-ms-cost').value = '';
}

// ── Monthly: delete row ─────────────────────────────────────────────────
async function deleteMonthly(monthId, btn) {
    const ok = await crmConfirm('Ștergere', `Ștergeți setările pentru <b>${monthId}</b>?`, { icon: '🗑️', confirmText: 'Șterge', confirmClass: 'danger' });
    if (!ok) return;
    try {
        await fetch('api/save_settings.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'delete_monthly', month_id: monthId })
        });
    } catch(e) {}
    btn.closest('tr').remove();
    showToast('Șters');
}

// ── Change password ─────────────────────────────────────────────────────
async function changePassword() {
    const current = document.getElementById('pw-current').value;
    const newPw = document.getElementById('pw-new').value;
    const confirm = document.getElementById('pw-confirm').value;
    const resultEl = document.getElementById('pw-result');

    if (!current || !newPw) { resultEl.textContent = 'Completați toate câmpurile'; resultEl.style.color = 'var(--error)'; return; }
    if (newPw.length < 4) { resultEl.textContent = 'Min. 4 caractere'; resultEl.style.color = 'var(--error)'; return; }
    if (newPw !== confirm) { resultEl.textContent = 'Parolele nu coincid'; resultEl.style.color = 'var(--error)'; return; }

    try {
        const res = await fetch('api/save_settings.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'change_password', current_password: current, new_password: newPw })
        });
        const data = await res.json();
        resultEl.textContent = data.success ? '✓ Parola a fost schimbată' : (data.message || 'Eroare');
        resultEl.style.color = data.success ? 'var(--success)' : 'var(--error)';
        if (data.success) {
            document.getElementById('pw-current').value = '';
            document.getElementById('pw-new').value = '';
            document.getElementById('pw-confirm').value = '';
        }
    } catch(e) { resultEl.textContent = 'Eroare de rețea'; resultEl.style.color = 'var(--error)'; }
}

// ── Test Telegram ───────────────────────────────────────────────────────
async function testTelegram() {
    const btn = document.getElementById('btn-tg-test');
    const resultEl = document.getElementById('tg-test-result');
    const token = document.getElementById('set-tg-token').value.trim();
    const chatId = document.getElementById('set-tg-chat').value.trim();

    if (!token || !chatId) { resultEl.textContent = 'Completați Token și Chat ID'; resultEl.style.color = 'var(--error)'; return; }

    btn.disabled = true; btn.textContent = '...';
    resultEl.textContent = '';

    try {
        const res = await fetch('api/save_settings.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'test_telegram', telegram_token: token, telegram_chat_id: chatId })
        });
        const data = await res.json();
        resultEl.textContent = data.success ? '✓ Trimis!' : ('✕ ' + (data.message || 'Eroare'));
        resultEl.style.color = data.success ? 'var(--success)' : 'var(--error)';
    } catch(e) { resultEl.textContent = 'Eroare de rețea'; resultEl.style.color = 'var(--error)'; }
    finally { btn.disabled = false; btn.textContent = '📤 Test'; }
}

// ── Test Facebook Ads connection ─────────────────────────────────────────
async function testFbAds() {
    const btn = document.getElementById('btn-fb-test');
    const resultEl = document.getElementById('fb-test-result');
    const token = document.getElementById('set-fb-token').value.trim();
    const account = document.getElementById('set-fb-account').value.trim();

    if (!token || !account) { resultEl.textContent = 'Completați Token și Account ID'; resultEl.style.color = 'var(--error)'; return; }

    btn.disabled = true; btn.textContent = '⏳';
    resultEl.textContent = '';

    try {
        const res = await fetch('api/sync_fb_ads.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'test', fb_token: token, fb_account: account })
        });
        const data = await res.json();
        if (data.success) {
            resultEl.textContent = '✓ Conectat! Cabinet: ' + (data.account_name || account);
            resultEl.style.color = 'var(--success)';
        } else {
            resultEl.textContent = '✕ ' + (data.message || 'Eroare');
            resultEl.style.color = 'var(--error)';
        }
    } catch(e) { resultEl.textContent = 'Eroare de rețea'; resultEl.style.color = 'var(--error)'; }
    finally { btn.disabled = false; btn.textContent = '🔍 Verifică conexiunea'; }
}

// ── Fetch BNM rate ──────────────────────────────────────────────────────
async function fetchBnmRate(inputId) {
    const btn = document.getElementById('btn-fetch-rate');
    btn.disabled = true; btn.textContent = '⏳';
    try {
        const res = await fetch('api/fetch_exchange_rate.php');
        const data = await res.json();
        if (data.success) {
            document.getElementById(inputId).value = data.rate;
            showToast('Curs BNM: ' + data.rate + ' MDL (' + data.date + ')');
        } else {
            alert('Eroare: ' + (data.message || 'Necunoscută'));
        }
    } catch(e) { alert('Eroare de rețea'); }
    finally { btn.disabled = false; btn.textContent = '🔄 BNM'; }
}
</script>
