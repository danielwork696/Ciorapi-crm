<?php
if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: index.php');
    exit;
}

require_once __DIR__ . '/../db/config.php';
require_once __DIR__ . '/includes/constants.php';

// ─── Filters ──────────────────────────────────────────────────────────────────
$search = trim($_GET['search'] ?? '');
$city   = trim($_GET['city'] ?? '');
$order_by_opts = [
    'last_order_at' => 'Ultima comandă',
    'total_spent'   => 'Suma cumpărăturilor',
    'total_orders'  => 'Nr. comenzi',
    'created_at'    => 'Data înregistrării',
];
$order_by = (isset($_GET['order_by']) && array_key_exists($_GET['order_by'], $order_by_opts))
    ? $_GET['order_by'] : 'last_order_at';

$where  = [];
$params = [];
if ($search !== '') {
    $where[]  = '(phone LIKE ? OR name LIKE ?)';
    $params[] = "%{$search}%";
    $params[] = "%{$search}%";
}
if ($city !== '') {
    $where[]  = 'city LIKE ?';
    $params[] = "%{$city}%";
}
$where_sql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$clients = [];
try {
    $stmt = $pdo->prepare("SELECT * FROM customers {$where_sql} ORDER BY {$order_by} DESC");
    $stmt->execute($params);
    $clients = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

$total_clients = count($clients);

// ─── Summary stats ────────────────────────────────────────────────────────────
$summary = ['total' => 0, 'total_spent' => 0, 'total_pairs' => 0];
try {
    $row = $pdo->query("SELECT COUNT(*) as total, COALESCE(SUM(total_spent),0) as total_spent, COALESCE(SUM(total_pairs),0) as total_pairs FROM customers")->fetch();
    if ($row) $summary = $row;
} catch (Exception $e) {}

$page_title      = 'Clienți — Socks CRM';
$page_extra_head = <<<'ADMINHEAD'
    <style>
        /* ── Clienți: stiluri unice (comune — în admin.css) ── */

        /* ── Summary cards ── */
        .summary-grid { display: grid; grid-template-columns: repeat(3,1fr); gap: 16px; margin-bottom: 24px; }
        .summary-card { background: var(--card-bg); border: 1px solid var(--border); border-radius: 12px; padding: 20px 22px; }
        .sc-label { font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: .05em; color: var(--text-muted); margin-bottom: 8px; }
        .sc-value { font-size: 28px; font-weight: 700; line-height: 1; }
        .sc-unit { font-size: 15px; font-weight: 500; color: var(--text-muted); }

        /* ── Filter bar overrides ── */
        .filter-bar { background: transparent; border-bottom: none; padding: 0; margin-bottom: 18px; flex-shrink: initial; }
        .filter-bar input,
        .filter-bar select { height: 36px; }
        .filter-bar input[name="search"] { width: 220px; }
        .filter-bar input[name="city"]   { width: 160px; }
        .btn-ghost { background: none; border: 1px solid var(--border); padding: 0 14px; border-radius: 6px; font-size: 13px; cursor: pointer; color: var(--text-muted); height: 36px; text-decoration: none; display: inline-flex; align-items: center; transition: background .15s; }
        .btn-ghost:hover { background: #f3f4f6; color: var(--text); }
        .count-label { margin-left: auto; font-size: 13px; color: var(--text-muted); white-space: nowrap; }

        /* ── Table overrides ── */
        tbody tr { cursor: pointer; transition: background .1s; }
        tbody tr:hover td { background: #eff6ff; }

        .client-cell { display: flex; align-items: center; gap: 10px; }
        .avatar { width: 34px; height: 34px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; font-weight: 700; font-size: 13px; flex-shrink: 0; }
        .client-name { font-weight: 600; }
        .client-since { font-size: 11px; color: var(--text-muted); margin-top: 1px; }

        .empty-row td { text-align: center; padding: 60px 20px; color: var(--text-muted); font-size: 14px; }

        /* ── Drawer ── */
        .drawer-overlay { position: fixed; inset: 0; background: rgba(0,0,0,.4); z-index: 200; opacity: 0; pointer-events: none; transition: opacity .2s; }
        .drawer-overlay.open { opacity: 1; pointer-events: all; }
        .drawer { position: fixed; right: 0; top: 0; bottom: 0; width: 500px; background: var(--card-bg); box-shadow: -6px 0 32px rgba(0,0,0,.12); z-index: 201; display: flex; flex-direction: column; transform: translateX(100%); transition: transform .25s cubic-bezier(.4,0,.2,1); }
        .drawer.open { transform: none; }

        .drawer-head { padding: 20px 24px; border-bottom: 1px solid var(--border); display: flex; align-items: center; gap: 14px; flex-shrink: 0; }
        .drawer-avatar { width: 44px; height: 44px; border-radius: 50%; font-size: 16px; font-weight: 700; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
        .drawer-head-info { flex: 1; min-width: 0; }
        .drawer-head-info h2 { font-size: 17px; font-weight: 700; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .drawer-head-info .dh-sub { font-size: 12px; color: var(--text-muted); margin-top: 2px; }
        .drawer-head-actions { display: flex; gap: 8px; align-items: center; flex-shrink: 0; }
        .btn-wa { display: inline-flex; align-items: center; gap: 6px; padding: 7px 13px; background: #25d366; color: white; border-radius: 7px; font-size: 12px; font-weight: 600; text-decoration: none; transition: background .15s; }
        .btn-wa:hover { background: #20ba5c; }
        .btn-close { background: none; border: none; font-size: 20px; cursor: pointer; color: var(--text-muted); line-height: 1; padding: 4px 6px; border-radius: 4px; transition: background .15s; }
        .btn-close:hover { background: #f3f4f6; }

        .drawer-body { flex: 1; overflow-y: auto; }

        /* ── Drawer stats ── */
        .drawer-stats { display: grid; grid-template-columns: repeat(3,1fr); gap: 1px; background: var(--border); border-bottom: 1px solid var(--border); }
        .ds-cell { background: #fafafa; padding: 16px; text-align: center; }
        .ds-val { font-size: 22px; font-weight: 700; line-height: 1; }
        .ds-lbl { font-size: 10px; font-weight: 600; color: var(--text-muted); text-transform: uppercase; letter-spacing: .05em; margin-top: 4px; }

        /* ── Drawer sections ── */
        .drawer-section { padding: 20px 24px; border-bottom: 1px solid var(--border); }
        .drawer-section:last-child { border-bottom: none; }
        .section-title { font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: .06em; color: var(--text-muted); margin-bottom: 12px; }

        /* ── Notes ── */
        .notes-area { width: 100%; padding: 10px 12px; border: 1px solid var(--border); border-radius: 8px; font-size: 13px; resize: vertical; min-height: 72px; font-family: inherit; outline: none; color: var(--text); line-height: 1.5; transition: border .15s; }
        .notes-area:focus { border-color: var(--primary); box-shadow: 0 0 0 3px rgba(59,130,246,.1); }
        .notes-row { display: flex; align-items: center; gap: 10px; margin-top: 8px; }
        .save-ok { font-size: 12px; color: var(--success); display: none; }

        /* ── Order history ── */
        .order-item { display: flex; align-items: flex-start; gap: 12px; padding: 11px 0; border-bottom: 1px solid #f3f4f6; }
        .order-item:last-child { border-bottom: none; }
        .oi-date { font-size: 11px; color: var(--text-muted); min-width: 56px; padding-top: 1px; }
        .oi-body { flex: 1; min-width: 0; }
        .oi-top { display: flex; align-items: center; gap: 8px; }
        .oi-city { font-size: 13px; font-weight: 600; }
        .oi-amount { font-size: 13px; font-weight: 700; }
        .oi-items { font-size: 12px; color: var(--text-muted); margin-top: 2px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .oi-status { font-size: 11px; font-weight: 600; padding: 3px 8px; border-radius: 5px; white-space: nowrap; flex-shrink: 0; margin-top: 1px; }
        .list-empty { color: var(--text-muted); font-size: 13px; padding: 8px 0; }

        /* ── Activity Timeline ── */
        .timeline { position: relative; padding-left: 28px; }
        .timeline::before { content: ''; position: absolute; left: 10px; top: 8px; bottom: 8px; width: 2px; background: #e5e7eb; border-radius: 1px; }
        .tl-item { position: relative; padding-bottom: 18px; }
        .tl-item:last-child { padding-bottom: 0; }
        .tl-dot { position: absolute; left: -28px; top: 1px; width: 22px; height: 22px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 11px; font-weight: 700; border: 2px solid #fff; z-index: 1; line-height: 1; }
        .tl-created  { background: #dbeafe; color: #2563eb; }
        .tl-nou      { background: #f3f4f6; color: #6b7280; }
        .tl-confirmat { background: #dbeafe; color: #2563eb; }
        .tl-trimis   { background: #fef3c7; color: #92400e; }
        .tl-livrat   { background: #dcfce7; color: #16a34a; }
        .tl-platit   { background: #dcfce7; color: #16a34a; }
        .tl-retur    { background: #fee2e2; color: #dc2626; }
        .tl-anulat   { background: #fee2e2; color: #dc2626; }
        .tl-default  { background: #f3f4f6; color: #6b7280; }
        .tl-content { padding-left: 6px; }
        .tl-title { font-size: 13px; font-weight: 600; color: var(--text); line-height: 1.3; }
        .tl-meta { font-size: 11px; color: var(--text-muted); margin-top: 2px; }
        .tl-comment { font-size: 11px; color: #6b7280; margin-top: 3px; font-style: italic; max-width: 360px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .tl-time { font-size: 10px; color: #9ca3af; margin-top: 3px; }
    </style>
ADMINHEAD;
include __DIR__ . '/includes/head.php';
?>

<?php $active_page = 'clients'; include __DIR__ . '/includes/sidebar.php'; ?>

<div class="main-content">
    <div class="topbar">
        <div class="page-title">Clienți</div>
    </div>

    <div class="content-scroll">

        <!-- Summary -->
        <div class="summary-grid">
            <div class="summary-card">
                <div class="sc-label">Total clienți</div>
                <div class="sc-value"><?= number_format((int)$summary['total'], 0, ',', '&nbsp;') ?></div>
            </div>
            <div class="summary-card">
                <div class="sc-label">Venituri totale</div>
                <div class="sc-value" style="color:var(--success);">
                    <?= number_format((float)$summary['total_spent'], 0, ',', '&nbsp;') ?>
                    <span class="sc-unit">MDL</span>
                </div>
            </div>
            <div class="summary-card">
                <div class="sc-label">Total perechi vândute</div>
                <div class="sc-value"><?= number_format((int)$summary['total_pairs'], 0, ',', '&nbsp;') ?></div>
            </div>
        </div>

        <!-- Filters -->
        <form method="get" action="index.php" class="filter-bar">
            <input type="hidden" name="action" value="clients">
            <input type="text" name="search" placeholder="🔍 Nume sau telefon…" value="<?= htmlspecialchars($search) ?>">
            <input type="text" name="city"   placeholder="Oraș…"              value="<?= htmlspecialchars($city) ?>">
            <select name="order_by">
                <?php foreach ($order_by_opts as $val => $lbl): ?>
                    <option value="<?= $val ?>" <?= $order_by === $val ? 'selected' : '' ?>><?= htmlspecialchars($lbl) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn-primary">Caută</button>
            <?php if ($search || $city): ?>
                <a href="index.php?action=clients" class="btn-ghost">✕ Resetează</a>
            <?php endif; ?>
            <span class="count-label">Găsit: <strong><?= $total_clients ?></strong></span>
        </form>

        <!-- Table -->
        <div class="table-card">
            <table>
                <thead>
                    <tr>
                        <th>Client</th>
                        <th>Telefon</th>
                        <th>Oraș</th>
                        <th>Comenzi</th>
                        <th>Per.</th>
                        <th>Cheltuit</th>
                        <th>Ultima comandă</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($clients)): ?>
                    <tr class="empty-row"><td colspan="7">Niciun client găsit</td></tr>
                <?php else: foreach ($clients as $cl):
                    $initials = mb_strtoupper(mb_substr(trim($cl['name'] ?: '?'), 0, 1));
                    $palette  = [
                        ['#dbeafe','#2563eb'], ['#dcfce7','#16a34a'], ['#fef9c3','#854d0e'],
                        ['#fce7f3','#9d174d'], ['#ede9fe','#7c3aed'], ['#ffedd5','#c2410c'],
                    ];
                    $ci = abs(crc32($cl['phone'])) % count($palette);
                    [$av_bg, $av_fg] = $palette[$ci];
                ?>
                    <tr onclick="openDrawer(<?= (int)$cl['id'] ?>, <?= htmlspecialchars(json_encode($cl, JSON_HEX_QUOT | JSON_HEX_APOS), ENT_QUOTES) ?>)">
                        <td>
                            <div class="client-cell">
                                <div class="avatar" style="background:<?= $av_bg ?>;color:<?= $av_fg ?>;"><?= $initials ?></div>
                                <div>
                                    <div class="client-name"><?= htmlspecialchars($cl['name'] ?: '—') ?></div>
                                    <div class="client-since">din <?= $cl['created_at'] ? date('d.m.Y', strtotime($cl['created_at'])) : '—' ?></div>
                                </div>
                            </div>
                        </td>
                        <td style="color:var(--text-muted);font-size:12px;"><?= htmlspecialchars($cl['phone']) ?></td>
                        <td style="font-size:13px;"><?= htmlspecialchars($cl['city'] ?: '—') ?></td>
                        <td><span class="badge badge-blue"><?= (int)$cl['total_orders'] ?></span></td>
                        <td style="font-weight:500;"><?= (int)$cl['total_pairs'] ?></td>
                        <td><span class="badge badge-green"><?= number_format((float)$cl['total_spent'], 0, ',', ' ') ?> MDL</span></td>
                        <td style="font-size:12px;color:var(--text-muted);"><?= $cl['last_order_at'] ? date('d.m.Y', strtotime($cl['last_order_at'])) : '—' ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>

    </div><!-- /content-scroll -->
</div><!-- /main-content -->

<!-- ── Drawer ─────────────────────────────────────────────────────────────── -->
<div class="drawer-overlay" id="drawer-overlay" onclick="closeDrawer()"></div>
<div class="drawer" id="drawer">

    <div class="drawer-head">
        <div class="drawer-avatar" id="dr-avatar"></div>
        <div class="drawer-head-info">
            <h2 id="dr-name">—</h2>
            <div class="dh-sub" id="dr-phone"></div>
        </div>
        <div class="drawer-head-actions">
            <a id="dr-wa" href="#" target="_blank" class="btn-wa" style="display:none;">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="white"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347Z"/><path d="M12 0C5.373 0 0 5.373 0 12c0 2.136.564 4.139 1.544 5.874L.057 23.438a.75.75 0 0 0 .916.932l5.74-1.501A11.942 11.942 0 0 0 12 24c6.627 0 12-5.373 12-12S18.627 0 12 0Zm0 21.75a9.73 9.73 0 0 1-4.985-1.37l-.358-.213-3.713.973.988-3.61-.234-.372A9.718 9.718 0 0 1 2.25 12C2.25 6.615 6.615 2.25 12 2.25S21.75 6.615 21.75 12 17.385 21.75 12 21.75Z"/></svg>
                WhatsApp
            </a>
            <button class="btn-close" onclick="closeDrawer()">✕</button>
        </div>
    </div>

    <!-- Stats strip -->
    <div class="drawer-stats">
        <div class="ds-cell">
            <div class="ds-val" id="dr-stat-orders">—</div>
            <div class="ds-lbl">Comenzi</div>
        </div>
        <div class="ds-cell">
            <div class="ds-val" id="dr-stat-pairs">—</div>
            <div class="ds-lbl">Perechi</div>
        </div>
        <div class="ds-cell">
            <div class="ds-val" id="dr-stat-spent">—</div>
            <div class="ds-lbl">Cheltuit</div>
        </div>
    </div>

    <div class="drawer-body">

        <!-- Notes -->
        <div class="drawer-section">
            <div class="section-title">Notițe</div>
            <textarea class="notes-area" id="dr-notes" placeholder="Adăugați o notiță despre client…"></textarea>
            <div class="notes-row">
                <button class="btn-save" onclick="saveNotes()">Salvează</button>
                <span class="save-ok" id="save-ok">✓ Salvat</span>
            </div>
        </div>

        <!-- Orders -->
        <div class="drawer-section">
            <div class="section-title">Istoric comenzi</div>
            <div id="dr-orders-list"><div class="list-empty">Se încarcă…</div></div>
        </div>

        <!-- Activity Timeline -->
        <div class="drawer-section">
            <div class="section-title">Jurnal activitate</div>
            <div id="dr-timeline"><div class="list-empty">Se încarcă…</div></div>
        </div>

    </div>
</div>

<script>
    let currentClientId = null;
    const badgeColors = <?= json_encode(STATUS_BADGE_COLORS, JSON_UNESCAPED_UNICODE) ?>;
    const skuNames    = <?= json_encode(SKU_NAMES,          JSON_UNESCAPED_UNICODE) ?>;

    const PALETTE = [
        ['#dbeafe','#2563eb'],['#dcfce7','#16a34a'],['#fef9c3','#854d0e'],
        ['#fce7f3','#9d174d'],['#ede9fe','#7c3aed'],['#ffedd5','#c2410c'],
    ];
    function avatarColor(phone) {
        let h = 0;
        for (let i = 0; i < phone.length; i++) h = ((h << 5) - h + phone.charCodeAt(i)) | 0;
        return PALETTE[Math.abs(h) % PALETTE.length];
    }
    function fmt(n) { return new Intl.NumberFormat('ro-RO').format(Math.round(+n || 0)); }
    function esc(s) {
        return String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
    }

    function openDrawer(id, client) {
        currentClientId = id;

        const [bg, fg] = avatarColor(client.phone || '');
        const av = document.getElementById('dr-avatar');
        av.style.background = bg;
        av.style.color = fg;
        av.textContent = (client.name || '?').trim().charAt(0).toUpperCase();

        document.getElementById('dr-name').textContent        = client.name  || '—';
        document.getElementById('dr-phone').textContent       = client.phone || '';
        document.getElementById('dr-stat-orders').textContent = client.total_orders;
        document.getElementById('dr-stat-pairs').textContent  = client.total_pairs;
        document.getElementById('dr-stat-spent').textContent  = fmt(client.total_spent) + ' MDL';
        document.getElementById('dr-notes').value             = client.notes || '';
        document.getElementById('save-ok').style.display      = 'none';

        const wa = document.getElementById('dr-wa');
        if (client.phone) {
            const d = client.phone.replace(/\D/g, '');
            wa.href = 'https://wa.me/373' + d.slice(-8);
            wa.style.display = '';
        } else {
            wa.style.display = 'none';
        }

        document.getElementById('drawer-overlay').classList.add('open');
        document.getElementById('drawer').classList.add('open');
        document.body.style.overflow = 'hidden';

        loadOrders(id);
        loadTimeline(id);
    }

    function closeDrawer() {
        document.getElementById('drawer-overlay').classList.remove('open');
        document.getElementById('drawer').classList.remove('open');
        document.body.style.overflow = '';
        currentClientId = null;
    }

    async function loadOrders(clientId) {
        const el = document.getElementById('dr-orders-list');
        el.innerHTML = '<div class="list-empty">Se încarcă…</div>';
        try {
            const res  = await fetch('api/get_client_orders.php?client_id=' + encodeURIComponent(clientId));
            const data = await res.json();
            if (!data.success || !data.orders.length) {
                el.innerHTML = '<div class="list-empty">Nicio comandă</div>';
                return;
            }
            el.innerHTML = data.orders.map(o => {
                const colors = badgeColors[o.status] || { bg: '#f3f4f6', color: '#374151' };
                let items = '';
                try {
                    const cart = o.cart_json ? JSON.parse(o.cart_json) : {};
                    items = Object.entries(cart)
                        .filter(([, v]) => v.qty > 0)
                        .map(([k, v]) => (skuNames[k] || v.name) + ' ×' + v.qty)
                        .join(', ');
                } catch (e) {}
                const dateStr = o.created_at
                    ? o.created_at.slice(0, 10).split('-').reverse().join('.')
                    : '—';
                return `<div class="order-item">
                    <div class="oi-date">${dateStr}</div>
                    <div class="oi-body">
                        <div class="oi-top">
                            <span class="oi-city">${esc(o.city || '—')}</span>
                            <span class="oi-amount">${fmt(o.total_due)} MDL</span>
                        </div>
                        ${items ? `<div class="oi-items">${esc(items)}</div>` : ''}
                    </div>
                    <div class="oi-status" style="background:${colors.bg};color:${colors.color};">${esc(o.status)}</div>
                </div>`;
            }).join('');
        } catch (e) {
            el.innerHTML = '<div class="list-empty" style="color:#ef4444;">Eroare la încărcare</div>';
        }
    }

    async function loadTimeline(clientId) {
        const el = document.getElementById('dr-timeline');
        el.innerHTML = '<div class="list-empty">Se încarcă…</div>';
        try {
            const res  = await fetch('api/get_client_timeline.php?client_id=' + encodeURIComponent(clientId));
            const data = await res.json();
            if (!data.success || !data.events.length) {
                el.innerHTML = '<div class="list-empty">Niciun eveniment</div>';
                return;
            }

            const iconMap = {
                'created':  { icon: '＋', cls: 'tl-created' },
                'Nou':      { icon: '📋', cls: 'tl-nou' },
                'Confirmat':{ icon: '✓',  cls: 'tl-confirmat' },
                'Trimis':   { icon: '📦', cls: 'tl-trimis' },
                'Livrat':   { icon: '✅', cls: 'tl-livrat' },
                'Plătit':   { icon: '💰', cls: 'tl-platit' },
                'Retur':    { icon: '↩',  cls: 'tl-retur' },
                'Retur depozit': { icon: '🏬', cls: 'tl-retur' },
                'Anulat':   { icon: '✕',  cls: 'tl-anulat' },
            };

            el.innerHTML = '<div class="timeline">' + data.events.map(ev => {
                const d = ev.date ? ev.date.slice(0, 16).replace('T', ' ') : '—';
                const dateStr = ev.date
                    ? ev.date.slice(8, 10) + '.' + ev.date.slice(5, 7) + '.' + ev.date.slice(0, 4) + ' ' + ev.date.slice(11, 16)
                    : '—';

                if (ev.type === 'created') {
                    const amt = ev.amount ? ' — ' + fmt(ev.amount) + ' MDL' : '';
                    return `<div class="tl-item">
                        <div class="tl-dot tl-created"></div>
                        <div class="tl-content">
                            <div class="tl-title">Comandă nouă${amt}</div>
                            <div class="tl-meta">${esc(ev.city || '')} · #${ev.order_id}</div>
                            <div class="tl-time">${dateStr}</div>
                        </div>
                    </div>`;
                }

                const info = iconMap[ev.new_status] || { icon: '•', cls: 'tl-default' };
                const arrow = ev.old_status ? esc(ev.old_status) + ' → ' + esc(ev.new_status) : esc(ev.new_status);
                const comment = ev.comment ? `<div class="tl-comment">${esc(ev.comment)}</div>` : '';

                return `<div class="tl-item">
                    <div class="tl-dot ${info.cls}">${info.icon}</div>
                    <div class="tl-content">
                        <div class="tl-title">${arrow}</div>
                        <div class="tl-meta">${esc(ev.city || '')} · #${ev.order_id}</div>
                        ${comment}
                        <div class="tl-time">${dateStr}</div>
                    </div>
                </div>`;
            }).join('') + '</div>';
        } catch (e) {
            el.innerHTML = '<div class="list-empty" style="color:#ef4444;">Eroare la încărcare</div>';
        }
    }

    async function saveNotes() {
        if (!currentClientId) return;
        const notes = document.getElementById('dr-notes').value;
        const okEl  = document.getElementById('save-ok');
        try {
            const res  = await fetch('api/save_client.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id: currentClientId, notes })
            });
            const data = await res.json();
            if (data.success) {
                okEl.style.display = 'inline';
                setTimeout(() => { okEl.style.display = 'none'; }, 2500);
            } else {
                alert(data.message || 'Eroare');
            }
        } catch (e) { alert('Eroare de conexiune'); }
    }

    document.addEventListener('keydown', e => { if (e.key === 'Escape') closeDrawer(); });
</script>
</body>
</html>
