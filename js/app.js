// State — use server pricing if available, otherwise fallback defaults
const _SP = typeof SERVER_PRICING !== "undefined" ? SERVER_PRICING : {};
const MIN_ORDER = _SP.min_order_pairs || 3;
const PRICING = _SP.tiers || {
  1: 50,
  2: 100,
  3: 150,
  4: 190,
  5: 230,
  6: 280,
  7: 315,
  8: 350,
  9: 380,
  10: 400,
};
const DELIVERY_FEE = _SP.delivery_fee ?? 40;
const BULK_PER_PAIR = _SP.bulk_per_pair || 40;
const FREE_DELIVERY_FROM = _SP.delivery_free_from || 6;

function calculateBreakdown(totalPairs) {
  let goodsTotal = 0;
  let deliveryCost = 0;

  if (totalPairs === 0) return { goods: 0, delivery: 0, total: 0 };

  if (totalPairs >= 10) {
    goodsTotal = totalPairs * BULK_PER_PAIR;
    deliveryCost = 0;
  } else {
    goodsTotal = PRICING[totalPairs] || totalPairs * 50;
    deliveryCost = totalPairs < FREE_DELIVERY_FROM ? DELIVERY_FEE : 0;
  }

  return {
    goods: goodsTotal,
    delivery: deliveryCost,
    total: goodsTotal + deliveryCost,
  };
}

const cart = {
  white_36_40: { name: "Nike Albe", size: "36-40", qty: 0 },
  white_41_45: { name: "Nike Albe", size: "41-45", qty: 0 },
  black_36_40: { name: "Nike Negre", size: "36-40", qty: 0 },
  black_41_45: { name: "Nike Negre", size: "41-45", qty: 0 },
};

function updateQty(id, delta) {
  const newQty = cart[id].qty + delta;
  if (newQty < 0) return;

  cart[id].qty = newQty;

  const qtyEl = document.getElementById("qty_" + id);
  qtyEl.innerText = newQty;

  if (newQty > 0) {
    qtyEl.classList.remove("zero");
  } else {
    qtyEl.classList.add("zero");
  }

  try {
    navigator.vibrate(50);
  } catch (e) {}

  updateGlobalState();
}

function updateGlobalState() {
  let totalPairs = 0;
  for (const key in cart) {
    totalPairs += cart[key].qty;
  }

  const breakdown = calculateBreakdown(totalPairs);

  document.getElementById("total-pairs").innerText = totalPairs + " per.";
  document.getElementById("total-price").innerText = breakdown.total;

  const bottomBar = document.getElementById("bottom-bar");
  const btnCheckout = document.getElementById("btn-checkout");
  const progressText = document.getElementById("progress-text");

  if (totalPairs > 0) {
    bottomBar.classList.add("visible");
  } else {
    bottomBar.classList.remove("visible");
  }

  if (totalPairs < MIN_ORDER) {
    const diff = MIN_ORDER - totalPairs;
    btnCheckout.classList.add("disabled");
    progressText.style.display = "block";
    progressText.innerText = `Mai trebuie ${diff} ${diff === 1 ? "pereche" : "perechi"} (Minimum)`;
  } else {
    btnCheckout.classList.remove("disabled");
    progressText.style.display = "none";
  }
}

function openCheckout() {
  const reviewBox = document.getElementById("order-review");
  let reviewHTML = "";
  let totalPairs = 0;

  for (const key in cart) {
    if (cart[key].qty > 0) {
      const item = cart[key];
      totalPairs += item.qty;
      reviewHTML += `
                        <div class="review-item">
                            <span>${item.name} (${item.size}) <span style="color:white; margin-left: 10px;">x${item.qty}</span></span>
                        </div>
                    `;
    }
  }

  const pricing = calculateBreakdown(totalPairs);

  reviewHTML += `
                <div class="review-item" style="border-top: 1px solid rgba(255, 255, 255, 0.1); padding-top: 12px; margin-top: 12px; font-weight: normal; font-size: 14px;">
                    <span>Cost produse (${totalPairs} buc.):</span>
                    <span>${pricing.goods} Lei</span>
                </div>
            `;

  if (pricing.delivery > 0) {
    reviewHTML += `
                    <div class="review-item" style="font-weight: normal; font-size: 14px; color: var(--error);">
                        <span>Livrare prin curier:</span>
                        <span>+${pricing.delivery} Lei</span>
                    </div>
                `;
  } else {
    reviewHTML += `
                    <div class="review-item" style="font-weight: normal; font-size: 14px; color: var(--success);">
                        <span>Livrare prin curier (de la 6 per.):</span>
                        <span>Gratuit</span>
                    </div>
                `;
  }

  reviewHTML += `
                <div class="review-item">
                    <span>Total de plată:</span>
                    <span style="color:var(--success); font-weight: 800; font-size: 22px;">${pricing.total} Lei</span>
                </div>
            `;

  reviewBox.innerHTML = reviewHTML;
  document.getElementById("checkout-modal").classList.add("active");
}

function closeCheckout() {
  document.getElementById("checkout-modal").classList.remove("active");
}

async function submitOrder(e) {
  e.preventDefault();

  const btnSubmit = document.getElementById("btn-submit-order");
  const originalText = btnSubmit.innerText;
  btnSubmit.innerText = "Se trimite...";
  btnSubmit.classList.add("disabled");

  let totalPairs = 0;
  for (let key in cart) totalPairs += cart[key].qty;

  const pricing = calculateBreakdown(totalPairs);

  const orderData = {
    name: document.getElementById("form-name").value,
    phone: document.getElementById("form-phone").value,
    city: document.getElementById("form-city").value,
    address: document.getElementById("form-address").value,
    cart: cart,
    total_pairs: totalPairs,
    total_due: pricing.total,
    delivery_fee: pricing.delivery,
    csrf_token: (document.getElementById("csrf-token") || {}).value || "",
  };

  try {
    const response = await fetch("api/submit_order.php", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify(orderData),
    });

    const result = await response.json();

    if (result.success) {
      // Refresh CSRF token for next order
      const csrfEl = document.getElementById("csrf-token");
      if (csrfEl && result.new_csrf) csrfEl.value = result.new_csrf;
      closeCheckout();
      document.getElementById("success-screen").classList.add("active");
    } else {
      alert("Eroare la trimitere: " + (result.message || "Eroare necunoscută"));
    }
  } catch (error) {
    console.error("Error:", error);
    alert("Eroare de conexiune. Încercați din nou.");
  } finally {
    btnSubmit.innerText = originalText;
    btnSubmit.classList.remove("disabled");
  }
}

function resetApp() {
  for (const key in cart) {
    cart[key].qty = 0;
    const qtyEl = document.getElementById("qty_" + key);
    if (qtyEl) {
      qtyEl.innerText = 0;
      qtyEl.classList.add("zero");
    }
  }

  const form = document.getElementById("delivery-form");
  if (form) form.reset();

  document.getElementById("success-screen").classList.remove("active");
  updateGlobalState();
  window.scrollTo({ top: 0, behavior: "smooth" });
}

// ─── Locality autocomplete for public form ───────────────────────────────────
(function () {
  const input = document.getElementById("form-city");
  const list = document.getElementById("ac-form-city");
  if (!input || !list || typeof LOCALITIES === "undefined") return;
  let activeIdx = -1;
  let filtered = [];

  function render(items, query) {
    filtered = items;
    activeIdx = -1;
    if (!items.length) {
      list.innerHTML = '<div class="ac-empty">Nu s-a găsit</div>';
      list.classList.add("open");
      return;
    }
    const re = new RegExp(
      "(" + query.replace(/[.*+?^${}()|[\]\\]/g, "\\$&") + ")",
      "gi",
    );
    list.innerHTML = items
      .slice(0, 40)
      .map(
        (item, i) =>
          '<div class="ac-item" data-i="' +
          i +
          '">' +
          item.replace(re, "<mark>$1</mark>") +
          "</div>",
      )
      .join("");
    list.classList.add("open");
  }

  input.addEventListener("input", function () {
    const q = this.value.trim().toLowerCase();
    if (q.length < 2) {
      list.classList.remove("open");
      list.innerHTML = "";
      return;
    }
    const matches = LOCALITIES.filter((l) => l.toLowerCase().startsWith(q));
    render(matches, q);
  });

  input.addEventListener("keydown", function (e) {
    if (!list.classList.contains("open") || !filtered.length) return;
    const items = list.querySelectorAll(".ac-item");
    if (e.key === "ArrowDown") {
      e.preventDefault();
      activeIdx = Math.min(activeIdx + 1, items.length - 1);
    } else if (e.key === "ArrowUp") {
      e.preventDefault();
      activeIdx = Math.max(activeIdx - 1, 0);
    } else if (e.key === "Enter" && activeIdx >= 0) {
      e.preventDefault();
      input.value = filtered[activeIdx];
      list.classList.remove("open");
      return;
    } else if (e.key === "Escape") {
      list.classList.remove("open");
      return;
    } else return;
    items.forEach((el, i) => el.classList.toggle("active", i === activeIdx));
    if (items[activeIdx]) items[activeIdx].scrollIntoView({ block: "nearest" });
  });

  list.addEventListener("click", function (e) {
    const item = e.target.closest(".ac-item");
    if (!item) return;
    const i = parseInt(item.dataset.i);
    if (filtered[i]) {
      input.value = filtered[i];
      list.classList.remove("open");
    }
  });

  document.addEventListener("click", function (e) {
    if (!input.contains(e.target) && !list.contains(e.target))
      list.classList.remove("open");
  });
})();
