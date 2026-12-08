

<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/campaigns.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$user = current_user();
$role = $user['role'] ?? 'guest';
$userId = (int)($user['id'] ?? 0);

if ($role !== 'buyer' || $userId < 1) {
    header('Location: /medan_umkm_connect/auth/login.php');
    exit;
}

if (empty($_SESSION['cart_csrf'])) {
    $_SESSION['cart_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['cart_csrf'];

/*
 * Langkah awal dari tombol "Beli Sekarang":
 * validasi produk, masukkan ke keranjang tanpa menggandakan kuantitas,
 * lalu simpan ID item yang akan langsung di-checkout.
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrf, $token)) {
        set_flash('Sesi tidak valid. Silakan ulangi dari halaman produk.', 'error');
        header('Location: /medan_umkm_connect/catalog.php');
        exit;
    }

    $productId = (int)($_POST['product_id'] ?? 0);
    if ($productId < 1) {
        http_response_code(400);
        exit('Produk tidak valid.');
    }

    $productCheck = $pdo->prepare(
        "SELECT id FROM products WHERE id = ? AND status = 'active' LIMIT 1"
    );
    $productCheck->execute([$productId]);
    if (!$productCheck->fetchColumn()) {
        set_flash('Produk tidak tersedia atau sudah tidak aktif.', 'error');
        header('Location: /medan_umkm_connect/catalog.php');
        exit;
    }

    // Jika produk sudah ada di keranjang, pertahankan jumlahnya.
    $insert = $pdo->prepare(
        "INSERT INTO cart_items (user_id, product_id, quantity)
         VALUES (?, ?, 1)
         ON DUPLICATE KEY UPDATE quantity = quantity"
    );
    $insert->execute([$userId, $productId]);

    $findCartItem = $pdo->prepare(
        "SELECT id FROM cart_items WHERE user_id = ? AND product_id = ? LIMIT 1"
    );
    $findCartItem->execute([$userId, $productId]);
    $cartItemId = (int)$findCartItem->fetchColumn();

    if ($cartItemId < 1) {
        throw new RuntimeException('Produk gagal disiapkan untuk checkout.');
    }

    $_SESSION['direct_checkout_cart_id'] = $cartItemId;
    header('Location: /medan_umkm_connect/checkout.php');
    exit;
}

$cartItemId = (int)($_SESSION['direct_checkout_cart_id'] ?? 0);
if ($cartItemId < 1) {
    header('Location: /medan_umkm_connect/catalog.php');
    exit;
}

$stmt = $pdo->prepare(
    "SELECT
        ci.id AS cart_item_id,
        ci.quantity,
        p.id AS product_id,
        p.name,
        p.image,
        p.price,
        p.description,
        s.business_name,
        s.city,
        s.address
     FROM cart_items ci
     INNER JOIN products p ON p.id = ci.product_id
     INNER JOIN sellers s ON s.id = p.seller_id
     WHERE ci.id = ?
       AND ci.user_id = ?
       AND p.status = 'active'
     LIMIT 1"
);
$stmt->execute([$cartItemId, $userId]);
$item = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$item) {
    unset($_SESSION['direct_checkout_cart_id']);
    set_flash('Produk tidak ditemukan di keranjang. Silakan coba kembali.', 'error');
    header('Location: /medan_umkm_connect/catalog.php');
    exit;
}

$quantity = max(1, (int)$item['quantity']);
$offer = muc_campaign_offer($pdo, (int)$item['product_id'], (float)$item['price']);
$item['final_price'] = $offer['final_price'];
$item['discount_amount'] = $offer['discount_amount'];
$item['campaign_title'] = $offer['title'];
$subtotal = (float)$item['final_price'] * $quantity;
$pageTitle = 'Checkout';
require __DIR__ . '/includes/header.php';
?>
<style>
.checkout-page{width:min(920px,calc(100% - 28px));margin:28px auto 110px;color:var(--ink,#20352c)}
.checkout-title{margin-bottom:18px}
.checkout-title h1{font:800 25px 'Plus Jakarta Sans',sans-serif;margin:0}
.checkout-title p{font-size:12px;color:var(--muted);margin:6px 0 0}
.checkout-grid{display:grid;grid-template-columns:minmax(0,1.15fr) minmax(280px,.85fr);gap:18px;align-items:start}
.checkout-card{background:#fff;border:1px solid var(--line,#e5ebe7);border-radius:16px;padding:20px;box-shadow:0 4px 16px rgba(25,55,40,.045)}
.checkout-card h2{font:700 16px 'Plus Jakarta Sans',sans-serif;margin:0 0 15px}
.checkout-field{display:block;font-size:12px;font-weight:700;margin:13px 0 6px}
.checkout-input{width:100%;padding:12px;border:1px solid var(--line,#dfe7e1);border-radius:10px;font:inherit;font-size:13px;background:#fff}
.checkout-product{display:flex;gap:13px;align-items:center}
.checkout-product img,.checkout-placeholder{width:88px;height:88px;object-fit:cover;border-radius:11px;background:#edf5f0;flex:none}
.checkout-placeholder{display:grid;place-items:center;color:#087b58;font-size:25px}
.checkout-product b{display:block;font-size:13px}
.checkout-product small{display:block;color:var(--muted);font-size:11px;margin-top:5px}
.checkout-price{color:#087b58;font-weight:800;margin-top:8px}
.checkout-total{display:flex;justify-content:space-between;gap:10px;padding-top:14px;margin-top:14px;border-top:1px solid #e8eeea;font-size:13px}
.checkout-total strong{color:#087b58;font-size:20px}
.checkout-note{background:#edf7f1;color:#496458;border-radius:10px;padding:12px;font-size:11px;line-height:1.6;margin-top:14px}
.checkout-submit{display:block;width:100%;border:0;border-radius:11px;padding:14px;background:linear-gradient(110deg,#087b58,#07936a);color:white;font-size:13px;font-weight:800;cursor:pointer;margin-top:16px}
.checkout-back{display:inline-block;margin-top:14px;color:#087b58;font-size:12px;text-decoration:none;font-weight:700}
@media(max-width:680px){.checkout-page{margin:17px auto 100px}.checkout-grid{grid-template-columns:1fr}.checkout-card{padding:15px}.checkout-title h1{font-size:22px}}
</style>

<main class="checkout-page">
    <div class="checkout-title">
        <h1>Checkout Belanja</h1>
        <p>Periksa produk dan lengkapi alamat pengiriman sebelum membuat pesanan.</p>
    </div>

    <div class="checkout-grid">
        <section class="checkout-card">
            <h2>Alamat Pengiriman</h2>
            <form method="post" action="/medan_umkm_connect/cart.php" id="direct-checkout-form">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="checkout">
                <input type="hidden" name="selected_cart_ids[]" value="<?= (int)$item['cart_item_id'] ?>">

                <label class="checkout-field" for="recipient_name">Nama penerima</label>
                <input class="checkout-input" id="recipient_name" name="recipient_name" type="text"
                       maxlength="120" required value="<?= e($user['name'] ?? '') ?>">

                <label class="checkout-field" for="recipient_phone">Nomor telepon penerima</label>
                <input class="checkout-input" id="recipient_phone" name="recipient_phone" type="tel"
                       maxlength="30" required value="<?= e($user['phone'] ?? '') ?>">

                <label class="checkout-field" for="shipping_address">Alamat lengkap pengiriman</label>
                <textarea class="checkout-input" id="shipping_address" name="shipping_address"
                          rows="4" required placeholder="Jalan, nomor rumah, kelurahan, kecamatan, kota, kode pos"></textarea>

                <label class="checkout-field" for="notes">Catatan pesanan (opsional)</label>
                <textarea class="checkout-input" id="notes" name="notes" rows="2"
                          placeholder="Catatan tambahan untuk pesanan"></textarea>

                <div class="checkout-note">
                    Setelah menekan tombol di bawah, pesanan akan dibuat dan kamu akan diarahkan ke halaman pembayaran untuk memilih metode pembayaran. Pembayaran online otomatis belum diaktifkan.
                </div>
                <button class="checkout-submit" type="submit">Lanjut ke Pembayaran →</button>
            </form>
            <a class="checkout-back" href="/medan_umkm_connect/product-detail.php?id=<?= (int)$item['product_id'] ?>">← Kembali ke produk</a>
        </section>

        <aside class="checkout-card">
            <h2>Ringkasan Pesanan</h2>
            <div class="checkout-product">
                <?php if (!empty($item['image'])): ?>
                    <img src="<?= e($item['image']) ?>" alt="<?= e($item['name']) ?>">
                <?php else: ?>
                    <div class="checkout-placeholder">♧</div>
                <?php endif; ?>
                <div>
                    <b><?= e($item['name']) ?></b>
                    <small><?= e($item['business_name']) ?></small>
                    <small><?= e($item['city'] ?: 'Medan') ?></small>
                    <div class="checkout-price"><?= rupiah($item['final_price']) ?> × <?= $quantity ?><?php if ($item['discount_amount'] > 0): ?> <small>(harga promo kampanye)</small><?php endif; ?></div>
                </div>
            </div>
            <div class="checkout-total">
                <span>Total sementara</span>
                <strong><?= rupiah($subtotal) ?></strong>
            </div>
            <div class="checkout-note">
                Ongkos kirim dan biaya tambahan, jika ada, perlu dikonfirmasi sesuai alamat dan kebijakan pengiriman UMKM.
            </div>
        </aside>
    </div>
</main>
<?php
// Hapus penanda checkout langsung setelah halaman selesai dirender.
unset($_SESSION['direct_checkout_cart_id']);
require __DIR__ . '/includes/footer.php';
?>


