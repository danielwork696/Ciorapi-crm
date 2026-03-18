<?php
session_start();
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

// Load pricing from DB
require_once __DIR__ . '/db/config.php';
$_server_pricing = [
    'tiers' => [1=>50,2=>100,3=>150,4=>190,5=>230,6=>280,7=>315,8=>350,9=>380,10=>400],
    'bulk_per_pair' => 40,
    'delivery_fee' => 40,
    'delivery_free_from' => 6,
    'min_order_pairs' => 3,
];
try {
    $_pj = $pdo->query("SELECT pricing_json FROM settings WHERE id = 1")->fetchColumn();
    if ($_pj) {
        $_pd = json_decode($_pj, true);
        if (is_array($_pd)) $_server_pricing = array_merge($_server_pricing, $_pd);
    }
} catch (Exception $e) {}
?>
<!DOCTYPE html>
<html lang="ro">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Șosete Nike Originale | Moldova</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/style.css">
</head>
<body>

    <header class="header">
        <div class="logo">NIKE</div>
        <div class="price-badge">De la 40 Lei / per.</div>
    </header>

    <div class="hero-image">
        <div class="hero-overlay"></div>
    </div>

    <div class="page-title">
        <h1>Șosetele<br>Tale<br>Perfecte</h1>
        <p>Calitate superioară. Stil clasic. Alege orice mix, minimum 3 perechi.</p>
    </div>

    <div class="container">
        
        <h2 class="section-title">Alege setul</h2>

        <!-- WHITE SOCKS -->
        <div class="variant-card">
            <div class="variant-header">
                <div class="color-dot white"></div>
                <div class="variant-info">
                    <h3>Nike Albe (White)</h3>
                    <p>Clasic pentru fiecare zi</p>
                </div>
            </div>

            <div class="option-row">
                <div class="size-label">Mărime 36-40</div>
                <div class="qty-controls">
                    <button class="qty-btn" onclick="updateQty('white_36_40', -1)">−</button>
                    <div class="qty-val zero" id="qty_white_36_40">0</div>
                    <button class="qty-btn" onclick="updateQty('white_36_40', 1)">+</button>
                </div>
            </div>

            <div class="option-row">
                <div class="size-label">Mărime 41-45</div>
                <div class="qty-controls">
                    <button class="qty-btn" onclick="updateQty('white_41_45', -1)">−</button>
                    <div class="qty-val zero" id="qty_white_41_45">0</div>
                    <button class="qty-btn" onclick="updateQty('white_41_45', 1)">+</button>
                </div>
            </div>
        </div>

        <!-- BLACK SOCKS -->
        <div class="variant-card">
            <div class="variant-header">
                <div class="color-dot black"></div>
                <div class="variant-info">
                    <h3>Nike Negre (Black)</h3>
                    <p>Practic și cu stil</p>
                </div>
            </div>

            <div class="option-row">
                <div class="size-label">Mărime 36-40</div>
                <div class="qty-controls">
                    <button class="qty-btn" onclick="updateQty('black_36_40', -1)">−</button>
                    <div class="qty-val zero" id="qty_black_36_40">0</div>
                    <button class="qty-btn" onclick="updateQty('black_36_40', 1)">+</button>
                </div>
            </div>

            <div class="option-row">
                <div class="size-label">Mărime 41-45</div>
                <div class="qty-controls">
                    <button class="qty-btn" onclick="updateQty('black_41_45', -1)">−</button>
                    <div class="qty-val zero" id="qty_black_41_45">0</div>
                    <button class="qty-btn" onclick="updateQty('black_41_45', 1)">+</button>
                </div>
            </div>
        </div>

    </div>

    <!-- Fixed Bottom Action Bar -->
    <div class="bottom-bar" id="bottom-bar">
        <div class="summary-row">
            <div class="summary-info">
                <span class="summary-label">Sumă totală</span>
                <span class="summary-price"><span id="total-price">0</span> Lei</span>
            </div>
            <div class="pair-count" id="total-pairs">0 per.</div>
        </div>
        
        <div>
            <button class="btn-checkout disabled" id="btn-checkout" onclick="openCheckout()">
                Plasează comanda
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"></line><polyline points="12 5 19 12 12 19"></polyline></svg>
            </button>
            <div class="progress-text" id="progress-text">Mai trebuie 3 perechi (Minimum)</div>
        </div>
    </div>

    <!-- Checkout Modal -->
    <div class="modal" id="checkout-modal">
        <div class="modal-header">
            <div class="modal-title">Unde livrăm?</div>
            <button class="btn-close" onclick="closeCheckout()">✕</button>
        </div>
        <div class="modal-body">
            
            <div class="order-review" id="order-review">
                <!-- Dynamically populated -->
            </div>

            <form id="delivery-form" onsubmit="submitOrder(event)">
                <input type="hidden" id="csrf-token" value="<?= htmlspecialchars($csrf_token) ?>">
                <div class="form-group">
                    <label class="form-label">Cum vă numiți?</label>
                    <input type="text" id="form-name" class="form-input" placeholder="Nume și Prenume" required>
                </div>

                <div class="form-group">
                    <label class="form-label">Număr de telefon</label>
                    <input type="tel" id="form-phone" class="form-input" placeholder="Telefon mobil (069...)" required>
                </div>

                <div class="form-group">
                    <label class="form-label">Localitate</label>
                    <div class="ac-wrap">
                        <input type="text" id="form-city" class="form-input" placeholder="Începeți să scrieți..." required autocomplete="off">
                        <div class="ac-list" id="ac-form-city"></div>
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label">Strada, casa, apartamentul</label>
                    <textarea id="form-address" class="form-input" placeholder="Strada, Casa, Apartamentul" required></textarea>
                    <span class="form-hint">Trimitem comenzile prin curier. Indicați adresa cât mai exactă pentru ca coletul să ajungă la timp.</span>
                </div>

                <button type="submit" class="btn-checkout" id="btn-submit-order" style="margin-top: 20px;">
                    Confirmă comanda
                </button>
            </form>
        </div>
    </div>

    <!-- Success Screen -->
    <div class="success-screen" id="success-screen">
        <div class="check-icon">✔</div>
        <h2>Excelent!</h2>
        <p>Comanda ta a fost preluată.<br>Managerul te va contacta cât mai curând pentru confirmarea expedierii.</p>
        <button class="btn-outline" onclick="resetApp()">Înapoi la pagina principală</button>
    </div>

    <script src="js/localities.js"></script>
    <script>const SERVER_PRICING = <?= json_encode($_server_pricing, JSON_UNESCAPED_UNICODE) ?>;</script>
    <script src="js/app.js"></script>
</body>
</html>
