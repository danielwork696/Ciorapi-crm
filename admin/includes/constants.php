<?php
/**
 * Constante de business unificate pentru întregul CRM.
 * Toate statusurile, tarifele și regulile de filtrare — doar aici.
 */

// ─── Statusuri comandă ────────────────────────────────────────────────────────
define('ORDER_STATUSES', [
    'Nou',
    'Confirmat',
    'Împachetat',
    'Transmis curierului',
    'Livrat',
    'Nerecuperat',
    'Retur',
    'Retur depozit',
    'Anulat',
]);

// Statusuri la care marfa este considerată "vândută" (scăzută din stoc)
define('STATUSES_SOLD', ['Confirmat', 'Împachetat', 'Transmis curierului', 'Livrat']);

// Statusuri la care comanda este considerată "plătită" (inclusă în venituri)
define('STATUSES_PAID', ['Livrat']);

// Statusuri la care marfa se returnează în stoc
define('STATUSES_RETURNED', ['Nerecuperat', 'Retur', 'Retur depozit', 'Anulat']);

// Statusuri "finalizat" (nu necesită acțiuni)
define('STATUSES_CLOSED', ['Livrat', 'Nerecuperat', 'Retur', 'Retur depozit', 'Anulat']);

// ─── Culori badge-uri statusuri ───────────────────────────────────────────────
define('STATUS_BADGE_COLORS', [
    'Nou'                 => ['bg' => '#dbeafe', 'color' => '#1e40af'],
    'Confirmat'           => ['bg' => '#dcfce7', 'color' => '#166534'],
    'Împachetat'          => ['bg' => '#e0f2fe', 'color' => '#0369a1'],
    'Transmis curierului' => ['bg' => '#fef08a', 'color' => '#854d0e'],
    'Livrat'              => ['bg' => '#bbf7d0', 'color' => '#14532d'],
    'Nerecuperat'         => ['bg' => '#fed7aa', 'color' => '#9a3412'],
    'Retur'               => ['bg' => '#fce7f3', 'color' => '#9d174d'],
    'Retur depozit'       => ['bg' => '#e9d5ff', 'color' => '#6b21a8'],
    'Anulat'              => ['bg' => '#fee2e2', 'color' => '#991b1b'],
]);

// ─── Prețuri (grila tarifară) ─────────────────────────────────────────────────
// Se încarcă din BD dacă e disponibil, altfel — valori implicite
$_pricing_defaults = [
    'tiers' => [1 => 50, 2 => 100, 3 => 150, 4 => 190, 5 => 230, 6 => 280, 7 => 315, 8 => 350, 9 => 380, 10 => 400],
    'bulk_per_pair' => 40,
    'delivery_fee' => 40,
    'delivery_free_from' => 6,
    'min_order_pairs' => 3,
];
if (isset($pdo)) {
    try {
        $_pj = $pdo->query("SELECT pricing_json FROM settings WHERE id = 1")->fetchColumn();
        if ($_pj) {
            $_pd = json_decode($_pj, true);
            if (is_array($_pd)) $_pricing_defaults = array_merge($_pricing_defaults, $_pd);
        }
    } catch (Exception $e) {}
}
$_tiers_int = [];
foreach ($_pricing_defaults['tiers'] as $k => $v) $_tiers_int[(int)$k] = (int)$v;

define('PRICING_TIERS', $_tiers_int);
define('PRICING_BULK_PER_PAIR', (int)$_pricing_defaults['bulk_per_pair']);
define('DELIVERY_FEE', (int)$_pricing_defaults['delivery_fee']);
define('DELIVERY_FREE_FROM', (int)$_pricing_defaults['delivery_free_from']);
define('MIN_ORDER_PAIRS', (int)$_pricing_defaults['min_order_pairs']);

// Funcție de calcul sumă comandă (echivalent PHP al calculateBreakdown din app.js)
function calcOrderTotals(int $pairs): array {
    if ($pairs <= 0) return ['goods' => 0, 'delivery' => 0, 'total' => 0];

    if ($pairs >= 10) {
        $goods = $pairs * PRICING_BULK_PER_PAIR;
    } else {
        $tiers = PRICING_TIERS;
        $goods = $tiers[$pairs] ?? ($pairs * 50);
    }
    $delivery = ($pairs < DELIVERY_FREE_FROM) ? DELIVERY_FEE : 0;
    return ['goods' => $goods, 'delivery' => $delivery, 'total' => $goods + $delivery];
}

// ─── 4 SKU ────────────────────────────────────────────────────────────────────
define('SKU_LIST', ['white_36_40', 'white_41_45', 'black_36_40', 'black_41_45']);

define('SKU_NAMES', [
    'white_36_40' => 'Albe 36-40',
    'white_41_45' => 'Albe 41-45',
    'black_36_40' => 'Negre 36-40',
    'black_41_45' => 'Negre 41-45',
]);

// Mapping pentru cart_json
define('SKU_CART_MAPPING', [
    'white_36_40' => ['name' => 'Nike Albe', 'size' => '36-40'],
    'white_41_45' => ['name' => 'Nike Albe', 'size' => '41-45'],
    'black_36_40' => ['name' => 'Nike Negre', 'size' => '36-40'],
    'black_41_45' => ['name' => 'Nike Negre', 'size' => '41-45'],
]);

// ─── Surse comandă ────────────────────────────────────────────────────────────
define('ORDER_SOURCES', ['Instagram', 'Facebook', 'TikTok', 'Site', 'Telegram', 'Apel', 'Repetat', 'Altele']);

// ─── Statusuri plată ──────────────────────────────────────────────────────────
define('PAYMENT_STATUSES', ['Neplătit', 'Ramburs', 'Plătit', 'Plată parțială']);

// ─── Normalizare telefon (Moldova) ────────────────────────────────────────────
// Normalizează orice format la "069XXXXXX" (9 cifre, începe cu 0)
function normalizePhone(string $phone): string {
    $digits = preg_replace('/\D/', '', $phone);
    // +37369... sau 37369... → 069...
    if (strlen($digits) === 11 && str_starts_with($digits, '373')) {
        $digits = '0' . substr($digits, 3);
    }
    return $digits;
}
