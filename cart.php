

<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/functions.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/* =====================================================
   1. IDENTITAS PENGGUNA DAN HAK AKSES
===================================================== */

$user = current_user();
$role = $user['role'] ?? 'guest';
$userId = (int)($user['id'] ?? 0);

if ($role === 'admin') {
    header('Location: /medan_umkm_connect/admin/dashboard.php');
    exit;
}

if ($role === 'seller') {
    header('Location: /medan_umkm_connect/seller/dashboard.php');
    exit;
}

$isBuyer = $role === 'buyer' && $userId > 0;

/* =====================================================
   2. KEAMANAN FORMULIR
===================================================== */

if (empty($_SESSION['cart_csrf'])) {
    $_SESSION['cart_csrf'] = bin2hex(random_bytes(32));
}

$csrf = $_SESSION['cart_csrf'];

/* =====================================================
   3. PROSES KERANJANG
===================================================== */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';

    if (!hash_equals($csrf, $token)) {
        set_flash('Sesi tidak valid. Silakan muat ulang halaman.', 'error');
        header('Location: cart.php');
        exit;
    }

    if (!$isBuyer) {
        set_flash('Silakan masuk ke akun pembeli terlebih dahulu.', 'error');
        header('Location: /medan_umkm_connect/auth/login.php');
        exit;
    }

    $action = $_POST['action'] ?? '';

    try {

        // CHECKOUT MULTI-UMKM
        if ($action === 'checkout') {

            $selectedIds = array_values(array_unique(array_filter(
                array_map('intval', $_POST['selected_cart_ids'] ?? []),
                static fn($id) => $id > 0
            )));

            $recipientName = trim((string)($_POST['recipient_name'] ?? ''));
            $recipientPhone = trim((string)($_POST['recipient_phone'] ?? ''));
            $shippingAddress = trim((string)($_POST['shipping_address'] ?? ''));
            $orderNotes = trim((string)($_POST['notes'] ?? ''));

            if (!$selectedIds) {
                throw new RuntimeException('Pilih minimal satu produk untuk checkout.');
            }
            if ($recipientName === '' || mb_strlen($recipientName) > 120) {
                throw new RuntimeException('Nama penerima wajib diisi (maksimal 120 karakter).');
            }
            if ($recipientPhone === '' || mb_strlen($recipientPhone) > 30) {
                throw new RuntimeException('Nomor telepon penerima wajib diisi (maksimal 30 karakter).');
            }
            if ($shippingAddress === '') {
                throw new RuntimeException('Alamat pengiriman wajib diisi.');
            }

            $placeholders = implode(',', array_fill(0, count($selectedIds), '?'));

            $pdo->beginTransaction();

            // Ambil ulang harga dan pemilik produk dari database, bukan dari browser.
            $cartStmt = $pdo->prepare(
                "SELECT
                    ci.id AS cart_item_id,
                    ci.quantity,
                    p.id AS product_id,
                    p.name AS product_name,
                    p.image AS product_image,
                    p.price,
                    p.seller_id,
                    s.business_name
                 FROM cart_items ci
                 INNER JOIN products p ON p.id = ci.product_id
                 INNER JOIN sellers s ON s.id = p.seller_id
                 WHERE ci.user_id = ?
                   AND ci.id IN ($placeholders)
                   AND p.status = 'active'
                 FOR UPDATE"
            );
            $cartStmt->execute(array_merge([$userId], $selectedIds));
            $checkoutItems = $cartStmt->fetchAll(PDO::FETCH_ASSOC);

            if (count($checkoutItems) !== count($selectedIds)) {
                throw new RuntimeException('Sebagian produk tidak tersedia lagi. Muat ulang keranjang dan coba kembali.');
            }

            $grandTotal = 0;
            $itemsBySeller = [];

            foreach ($checkoutItems as $row) {
                $qty = (int)$row['quantity'];
                $price = (float)$row['price'];

                if ($qty < 1 || $qty > 99 || $price < 0) {
                    throw new RuntimeException('Data jumlah atau harga produk tidak valid.');
                }

                $lineTotal = $price * $qty;
                $grandTotal += $lineTotal;
                $sellerKey = (int)$row['seller_id'];

                if (!isset($itemsBySeller[$sellerKey])) {
                    $itemsBySeller[$sellerKey] = [
                        'seller_id' => $sellerKey,
                        'seller_name' => $row['business_name'],
                        'subtotal' => 0,
                        'items' => []
                    ];
                }

                $itemsBySeller[$sellerKey]['subtotal'] += $lineTotal;
                $itemsBySeller[$sellerKey]['items'][] = $row;
            }

            // Satu order utama untuk pembeli.
            $orderNumber = 'MUC-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));

            $orderStmt = $pdo->prepare(
                "INSERT INTO orders
                    (user_id, order_number, total_amount, shipping_address,
                     recipient_name, recipient_phone, status, payment_status, notes)
                 VALUES (?, ?, ?, ?, ?, ?, 'pending', 'unpaid', ?)"
            );
            $orderStmt->execute([
                $userId,
                $orderNumber,
                $grandTotal,
                $shippingAddress,
                $recipientName,
                $recipientPhone,
                $orderNotes !== '' ? $orderNotes : null
            ]);

            $orderId = (int)$pdo->lastInsertId();

            // Pisahkan detail pesanan berdasarkan masing-masing UMKM.
            $sellerOrderStmt = $pdo->prepare(
                "INSERT INTO seller_orders
                    (order_id, seller_id, seller_name, subtotal, shipping_cost, status)
                 VALUES (?, ?, ?, ?, 0, 'pending')"
            );
            $orderItemStmt = $pdo->prepare(
                "INSERT INTO order_items
                    (seller_order_id, product_id, product_name, product_image, price, quantity, subtotal)
                 VALUES (?, ?, ?, ?, ?, ?, ?)"
            );

            foreach ($itemsBySeller as $sellerGroup) {
                $sellerOrderStmt->execute([
                    $orderId,
                    $sellerGroup['seller_id'],
                    $sellerGroup['seller_name'],
                    $sellerGroup['subtotal']
                ]);

                $sellerOrderId = (int)$pdo->lastInsertId();

                foreach ($sellerGroup['items'] as $row) {
                    $qty = (int)$row['quantity'];
                    $price = (float)$row['price'];

                    $orderItemStmt->execute([
                        $sellerOrderId,
                        (int)$row['product_id'],
                        $row['product_name'],
                        $row['product_image'],
                        $price,
                        $qty,
                        $price * $qty
                    ]);
                }
            }

            // Catat transaksi sebagai menunggu pembayaran; belum ada pembayaran otomatis.
            $transactionCode = 'TRX-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $transactionStmt = $pdo->prepare(
                "INSERT INTO transactions
                    (order_id, transaction_code, payment_method, amount, payment_status)
                 VALUES (?, ?, NULL, ?, 'pending')"
            );
            $transactionStmt->execute([$orderId, $transactionCode, $grandTotal]);

            // Hapus hanya barang yang dipilih dan berhasil dibuatkan pesanan.
            $deleteStmt = $pdo->prepare(
                "DELETE FROM cart_items
                 WHERE user_id = ? AND id IN ($placeholders)"
            );
            $deleteStmt->execute(array_merge([$userId], $selectedIds));

            $pdo->commit();

            header('Location: /medan_umkm_connect/payment.php?order=' . urlencode($orderNumber));
            exit;
        }

        // TAMBAH PRODUK
        if ($action === 'add') {

            $productId = (int)($_POST['product_id'] ?? 0);

            $check = $pdo->prepare(
                "SELECT id FROM products
                 WHERE id = ? AND status = 'active'"
            );

            $check->execute([$productId]);

            if (!$check->fetch()) {
                throw new RuntimeException('Produk tidak tersedia.');
            }

            $stmt = $pdo->prepare(
                "INSERT INTO cart_items (user_id, product_id, quantity)
                 VALUES (?, ?, 1)
                 ON DUPLICATE KEY UPDATE quantity = quantity + 1"
            );

            $stmt->execute([$userId, $productId]);

            set_flash('Produk berhasil ditambahkan ke keranjang.', 'success');
        }

        // PERBARUI JUMLAH PRODUK
        elseif ($action === 'update') {

            $cartId = (int)($_POST['cart_id'] ?? 0);
            $quantity = max(1, min(99, (int)($_POST['quantity'] ?? 1)));

            $stmt = $pdo->prepare(
                "UPDATE cart_items
                 SET quantity = ?
                 WHERE id = ? AND user_id = ?"
            );

            $stmt->execute([$quantity, $cartId, $userId]);

            set_flash('Jumlah produk berhasil diperbarui.', 'success');
        }

        // HAPUS PRODUK
        elseif ($action === 'remove') {

            $cartId = (int)($_POST['cart_id'] ?? 0);

            $stmt = $pdo->prepare(
                "DELETE FROM cart_items
                 WHERE id = ? AND user_id = ?"
            );

            $stmt->execute([$cartId, $userId]);

            set_flash('Produk berhasil dihapus dari keranjang.', 'success');
        }

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        set_flash(
            $e instanceof PDOException
                ? 'Terjadi kesalahan saat memperbarui keranjang.'
                : $e->getMessage(),
            'error'
        );
    }

    header('Location: cart.php');
    exit;
}

/* =====================================================
   4. AMBIL PRODUK KERANJANG DARI DATABASE
===================================================== */

$items = [];

if ($isBuyer) {

    $stmt = $pdo->prepare(
        "SELECT
            ci.id AS cart_item_id,
            ci.quantity,
            p.id AS product_id,
            p.name,
            p.category,
            p.price,
            p.image,
            p.description,
            p.badge,
            s.business_name,
            s.city,
            s.status AS seller_status
        FROM cart_items ci
        INNER JOIN products p ON p.id = ci.product_id
        INNER JOIN sellers s ON s.id = p.seller_id
        WHERE ci.user_id = ?
          AND p.status = 'active'
        ORDER BY s.business_name ASC, ci.created_at DESC"
    );

    $stmt->execute([$userId]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

} else {

    // Tampilan demo untuk pengunjung yang belum login.
    $items = $pdo->query(
        "SELECT
            p.id AS product_id,
            p.name,
            p.category,
            p.price,
            p.image,
            p.description,
            p.badge,
            s.business_name,
            s.city,
            s.status AS seller_status,
            1 AS quantity
        FROM products p
        INNER JOIN sellers s ON s.id = p.seller_id
        WHERE p.status = 'active'
        ORDER BY p.is_featured DESC, p.created_at DESC
        LIMIT 2"
    )->fetchAll(PDO::FETCH_ASSOC);
}

/* =====================================================
   5. HITUNG TOTAL KERANJANG
===================================================== */

$subtotal = 0;
$totalQuantity = 0;

foreach ($items as $item) {

    $subtotal += (float)$item['price'] * (int)$item['quantity'];

    $totalQuantity += (int)$item['quantity'];
}

/* =====================================================
   6. REKOMENDASI PRODUK
===================================================== */

if ($isBuyer) {

    $recommendStmt = $pdo->prepare(
        "SELECT p.id, p.name, p.price, p.image, p.badge,
                s.business_name
         FROM products p
         INNER JOIN sellers s ON s.id = p.seller_id
         WHERE p.status = 'active'
         AND p.id NOT IN (
             SELECT product_id
             FROM cart_items
             WHERE user_id = ?
         )
         ORDER BY p.is_featured DESC, p.created_at DESC
         LIMIT 2"
    );

    $recommendStmt->execute([$userId]);

} else {

    $recommendStmt = $pdo->prepare(
        "SELECT p.id, p.name, p.price, p.image, p.badge,
                s.business_name
         FROM products p
         INNER JOIN sellers s ON s.id = p.seller_id
         WHERE p.status = 'active'
         ORDER BY p.is_featured DESC
         LIMIT 2"
    );

    $recommendStmt->execute();
}

$recommendations = $recommendStmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Keranjang Belanja';

require __DIR__ . '/includes/header.php';
?>

<style>

/* =====================================================
   TEMA KERANJANG MEDAN UMKM CONNECT
===================================================== */

.cart-page {
    max-width: 1050px;
    margin: 25px auto 100px;
    padding: 0 18px;
    color: var(--ink, #20352c);
}

.cart-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 20px;
}

.cart-heading h1 {
    font: 800 25px 'Plus Jakarta Sans', sans-serif;
    margin: 0;
}

.cart-heading p {
    color: var(--muted);
    font-size: 12px;
    margin: 6px 0 0;
}

/* PILIH SEMUA */

.cart-select-all {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    background: white;
    border: 1px solid var(--line);
    border-radius: 14px;
    padding: 15px;
    margin-bottom: 15px;
}

.cart-check {
    display: flex;
    align-items: center;
    gap: 9px;
    font-size: 13px;
    font-weight: 700;
}

.cart-check input {
    width: 18px;
    height: 18px;
    accent-color: #087b58;
}

.cart-delete {
    border: 0;
    background: #fff1f0;
    color: #b4423b;
    padding: 9px 12px;
    border-radius: 9px;
    font-size: 11px;
    font-weight: 700;
    cursor: pointer;
}

/* BANNER */

.cart-banner {
    display: flex;
    align-items: center;
    gap: 12px;
    background: linear-gradient(110deg,#e5f5ed,#e9eefb);
    border-radius: 14px;
    padding: 15px;
    margin-bottom: 20px;
}

.cart-banner-icon {
    width: 42px;
    height: 42px;
    flex-shrink: 0;
    display: grid;
    place-items: center;
    background: #087b58;
    color: white;
    border-radius: 50%;
    font-size: 19px;
}

.cart-banner b {
    display: block;
    font-size: 12px;
    color: #087b58;
}

.cart-banner p {
    font-size: 11px;
    color: #64736a;
    margin: 4px 0 0;
    line-height: 1.5;
}

/* PRODUK */

.cart-list {
    display: grid;
    gap: 14px;
}

.cart-item {
    background: white;
    border: 1px solid var(--line);
    border-radius: 15px;
    padding: 17px;
}

.cart-seller {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 16px;
}

.cart-seller-check {
    width: 18px;
    height: 18px;
    accent-color: #087b58;
}

.cart-seller-logo {
    width: 36px;
    height: 36px;
    display: grid;
    place-items: center;
    border-radius: 10px;
    background: #e8f3ee;
    color: #087b58;
    font-size: 12px;
    font-weight: 800;
}

.cart-seller-info {
    flex: 1;
    min-width: 0;
}

.cart-seller-info b {
    display: block;
    font-size: 13px;
}

.cart-seller-info small {
    color: var(--muted);
    font-size: 10px;
}

.cart-product {
    display: grid;
    grid-template-columns: 20px 85px minmax(0,1fr);
    gap: 11px;
    align-items: center;
}

.cart-product-check {
    width: 18px;
    height: 18px;
    accent-color: #087b58;
}

.cart-product-image {
    width: 85px;
    height: 85px;
    object-fit: cover;
    border-radius: 11px;
    background: #f0f2f1;
}

.cart-product-placeholder {
    width: 85px;
    height: 85px;
    border-radius: 11px;
    background: #edf5f0;
    display: grid;
    place-items: center;
    color: #087b58;
    font-size: 24px;
}

.cart-product-info {
    min-width: 0;
}

.cart-product-info h3 {
    font-size: 13px;
    margin: 0 0 5px;
}

.cart-product-info small {
    display: block;
    color: var(--muted);
    font-size: 10px;
    margin: 4px 0;
}

.cart-product-price {
    color: #087b58;
    font-weight: 800;
    font-size: 13px;
}

.cart-subtotal {
    display: flex;
    justify-content: flex-end;
    align-items: center;
    gap: 12px;
    margin-top: 15px;
    padding-top: 12px;
    border-top: 1px solid #edf0ee;
    font-size: 11px;
}

.cart-quantity {
    display: flex;
    align-items: center;
    gap: 7px;
}

.cart-quantity button {
    width: 29px;
    height: 29px;
    border: 1px solid #e0e7e2;
    border-radius: 8px;
    background: white;
    color: #087b58;
    font-size: 17px;
    font-weight: 700;
    cursor: pointer;
}

.cart-quantity button.plus {
    background: #087b58;
    color: white;
    border-color: #087b58;
}

.cart-quantity input {
    width: 28px;
    border: 0;
    background: transparent;
    text-align: center;
    font-weight: 700;
    font-size: 12px;
}

/* REKOMENDASI */

.cart-recommend {
    background: linear-gradient(120deg,#fff1eb,#f3f0fb);
    border-radius: 15px;
    padding: 17px;
    margin-top: 20px;
}

.cart-section-title {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 14px;
}

.cart-section-title h2 {
    font: 700 16px 'Plus Jakarta Sans',sans-serif;
    margin: 0;
}

.cart-recommend-item {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 11px;
    background: white;
    border-radius: 12px;
    margin-top: 9px;
}

.cart-recommend-item img,
.cart-recommend-placeholder {
    width: 62px;
    height: 62px;
    object-fit: cover;
    border-radius: 9px;
    background: #edf5f0;
}

.cart-recommend-placeholder {
    display: grid;
    place-items: center;
    color: #087b58;
}

.cart-recommend-info {
    flex: 1;
    min-width: 0;
}

.cart-recommend-info b {
    display: block;
    font-size: 12px;
}

.cart-recommend-info small {
    color: #087b58;
    font-size: 11px;
    font-weight: 700;
}

.cart-add {
    border: 0;
    background: #087b58;
    color: white;
    border-radius: 9px;
    padding: 10px 12px;
    font-size: 10px;
    font-weight: 700;
    cursor: pointer;
}

/* VOUCHER DAN PENGIRIMAN */

.cart-info-card {
    background: white;
    border: 1px solid var(--line);
    border-radius: 14px;
    padding: 16px;
    margin-top: 16px;
}

.cart-info-card h2 {
    font: 700 15px 'Plus Jakarta Sans',sans-serif;
    margin: 0 0 12px;
}

.cart-info-content {
    padding: 12px;
    background: #edf7f1;
    border-radius: 10px;
    color: #087b58;
    font-size: 11px;
    line-height: 1.5;
}

/* RINGKASAN */

.cart-summary {
    background: white;
    border: 1px solid var(--line);
    border-radius: 15px;
    padding: 19px;
    margin-top: 17px;
}

.cart-summary h2 {
    font: 700 16px 'Plus Jakarta Sans',sans-serif;
    margin: 0 0 16px;
}

.cart-summary-row {
    display: flex;
    justify-content: space-between;
    gap: 10px;
    font-size: 12px;
    margin: 12px 0;
    color: #68766e;
}

.cart-summary-row strong {
    color: #263b32;
}

.cart-total {
    border-top: 1px solid #e8eeea;
    padding-top: 15px;
    margin-top: 15px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
}

.cart-total b {
    font-size: 14px;
}

.cart-total strong {
    color: #087b58;
    font: 800 25px 'Plus Jakarta Sans',sans-serif;
}

/* CHECKOUT */

.cart-checkout-bar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    padding: 13px max(18px, calc((100vw - 1050px)/2));
    position: fixed;
    z-index: 90;
    bottom: 0;
    left: 0;
    right: 0;
    background: white;
    border-top: 1px solid #e6ebe7;
    box-shadow: 0 -5px 20px #183b2e0c;
}

.cart-checkout-total small {
    display: block;
    font-size: 10px;
    color: var(--muted);
}

.cart-checkout-total strong {
    color: #087b58;
    font: 800 20px 'Plus Jakarta Sans',sans-serif;
}

.cart-checkout-button {
    border: 0;
    background: linear-gradient(110deg,#087b58,#07936a);
    color: white;
    border-radius: 11px;
    padding: 14px 20px;
    font-weight: 800;
    font-size: 12px;
    cursor: pointer;
}

.cart-empty {
    background: white;
    padding: 45px 20px;
    text-align: center;
    border-radius: 16px;
    border: 1px solid var(--line);
}

.cart-empty h2 {
    font: 700 18px 'Plus Jakarta Sans',sans-serif;
}

.cart-empty p {
    color: var(--muted);
    font-size: 12px;
    margin-bottom: 20px;
}

.cart-empty-icon {
    font-size: 45px;
    margin-bottom: 10px;
}

.cart-demo-notice {
    background: #fff5e8;
    color: #96601d;
    border-radius: 10px;
    padding: 11px;
    font-size: 11px;
    margin-bottom: 14px;
}

@media(max-width:600px) {

    .cart-page {
        margin: 15px auto 100px;
        padding: 0 13px;
    }

    .cart-heading h1 {
        font-size: 21px;
    }

    .cart-item {
        padding: 13px;
    }

    .cart-product {
        grid-template-columns: 18px 70px minmax(0,1fr);
        gap: 8px;
    }

    .cart-product-image,
    .cart-product-placeholder {
        width: 70px;
        height: 75px;
    }

    .cart-product-info h3 {
        font-size: 12px;
    }

    .cart-subtotal {
        font-size: 10px;
        gap: 8px;
    }

    .cart-recommend-item {
        gap: 8px;
    }

    .cart-recommend-item img,
    .cart-recommend-placeholder {
        width: 52px;
        height: 52px;
    }

    .cart-add {
        padding: 9px;
    }

    .cart-checkout-bar {
        padding: 11px 13px;
    }

    .cart-checkout-total strong {
        font-size: 17px;
    }

    .cart-checkout-button {
        padding: 13px;
        font-size: 11px;
    }

    .cart-total strong {
        font-size: 21px;
    }
}


/* =====================================================
   RESPONSIVE MOBILE CART — PENYESUAIAN DARI FILE ASLI
   Struktur PHP, proses checkout, dan query database tetap.
===================================================== */
.cart-page{
    width:min(1050px,calc(100% - 28px));
    margin:20px auto 120px;
    padding:0 8px;
}
.cart-heading{margin-bottom:15px}
.cart-select-all,.cart-item,.cart-info-card,.cart-summary{
    border-radius:16px;
    box-shadow:0 3px 13px rgba(25,55,40,.055);
}
.cart-select-all{padding:13px 14px;margin-bottom:13px}
.cart-banner{border-radius:15px;padding:14px;margin-bottom:14px}
.cart-list{gap:12px}
.cart-item{padding:14px}
.cart-seller{margin-bottom:12px}
.cart-product-image,.cart-product-placeholder{border-radius:10px}
.cart-recommend{border-radius:16px;padding:15px;margin-top:14px}
.cart-recommend-item{border-radius:12px}
.cart-info-card{padding:15px;margin-top:13px}
.cart-summary{padding:16px;margin-top:13px}
.cart-checkout-button:disabled{opacity:.45;cursor:not-allowed}
@media(max-width:600px){
    .cart-page{width:100%;margin:13px auto 132px;padding:0 13px}
    .cart-heading{margin-bottom:13px}
    .cart-heading h1{font-size:21px}
    .cart-heading p{font-size:11px}
    .cart-select-all{padding:12px 11px;margin-bottom:12px}
    .cart-check{font-size:12px}
    .cart-delete{padding:8px 10px;font-size:10px}
    .cart-banner{padding:12px;gap:10px}
    .cart-banner-icon{width:37px;height:37px;font-size:17px}
    .cart-item{padding:12px;border-radius:15px}
    .cart-seller{gap:8px;margin-bottom:11px}
    .cart-seller-logo{width:32px;height:32px}
    .cart-product{grid-template-columns:18px 64px minmax(0,1fr);gap:8px}
    .cart-product-image,.cart-product-placeholder{width:64px;height:68px}
    .cart-product-info h3{font-size:12px;line-height:1.4}
    .cart-product-info small{font-size:9px}
    .cart-product-price{font-size:12px}
    .cart-subtotal{margin-top:11px;padding-top:10px;gap:7px;flex-wrap:wrap;font-size:10px}
    .cart-quantity{gap:5px}
    .cart-quantity button{width:27px;height:27px}
    .cart-quantity input{width:23px}
    .cart-recommend{padding:12px;margin-top:13px}
    .cart-section-title h2{font-size:14px}
    .cart-recommend-item{padding:9px;gap:8px}
    .cart-recommend-item img,.cart-recommend-placeholder{width:50px;height:50px}
    .cart-recommend-info b{font-size:11px}
    .cart-add{padding:9px 10px;font-size:9px}
    .cart-info-card{padding:13px;margin-top:12px}
    .cart-info-card h2{font-size:14px}
    .cart-summary{padding:14px;margin-top:12px}
    .cart-summary h2{font-size:14px}
    .cart-summary-row{font-size:11px;margin:10px 0}
    .cart-total strong{font-size:22px}
    /* Bar checkout tampil di atas navigasi bawah dari footer. */
    .cart-checkout-bar{
        bottom:58px;
        padding:9px 12px;
        gap:9px;
    }
    .cart-checkout-total small{font-size:9px}
    .cart-checkout-total strong{font-size:17px}
    .cart-checkout-button{padding:13px 14px;font-size:11px;white-space:nowrap}
    .cart-empty{margin:0 1px;padding:38px 16px}
}


/* Checkout action stays in normal document flow, above the site footer. */
.cart-checkout-action-card {
    display:flex; align-items:center; justify-content:space-between; gap:18px;
    margin:16px 0 28px; padding:18px 20px;
    border:1px solid #dcebe1; border-radius:16px;
    background:linear-gradient(110deg,#eff9f3 0%,#fff 78%);
    box-shadow:0 8px 22px rgba(8,123,88,.07);
}
.cart-checkout-action-copy { display:flex; flex-direction:column; gap:5px; }
.cart-checkout-action-copy strong { color:#183b2e; font-size:14px; }
.cart-checkout-action-copy span { color:#718078; font-size:11px; line-height:1.5; }
.cart-checkout-action-button { display:inline-flex; align-items:center; justify-content:center; gap:12px; min-width:205px; }
#checkout-details { scroll-margin-top:105px; }
#checkout-details[hidden] { display:none !important; }
@media(max-width:600px) {
    .cart-checkout-action-card { align-items:stretch; flex-direction:column; padding:15px; margin-bottom:24px; }
    .cart-checkout-action-button { width:100%; min-height:48px; }
}
</style>

<main class="cart-page">

    <!-- JUDUL -->

    <div class="cart-heading">
        <div>
            <h1>Keranjang Belanja</h1>
            <p>Produk pilihan UMKM lokal Kota Medan.</p>
        </div>
    </div>

    <?php if (!$isBuyer): ?>
        <div class="cart-demo-notice">
            Tampilan pratinjau keranjang. Masuk sebagai pembeli untuk
            menyimpan dan mengelola produk pilihanmu.
        </div>
    <?php endif; ?>

    <?php if (($_GET['checkout'] ?? '') === 'success' && !empty($_GET['order'])): ?>
        <div class="cart-info-card" style="border-color:#b7e2c9;background:#f0faf4">
            <b style="color:#087b58">Pesanan berhasil dibuat.</b>
            <p style="margin:6px 0 0;font-size:12px">
                Nomor pesanan: <strong><?= e($_GET['order']) ?></strong>.
                Status pembayaran masih menunggu pembayaran.
            </p>
            <a href="payment.php?order=<?= urlencode((string)$_GET['order']) ?>"
               class="cart-checkout-button" style="display:inline-block;margin-top:12px;text-decoration:none">
                Pilih Metode Pembayaran →
            </a>
        </div>
    <?php endif; ?>

    <?php if (!$items): ?>

        <section class="cart-empty">
            <div class="cart-empty-icon">🛒</div>
            <h2>Keranjang Belanja Masih Kosong</h2>
            <p>
                Yuk, temukan produk kuliner dan kerajinan
                khas Medan dari pelaku UMKM lokal.
            </p>
            <a href="/medan_umkm_connect/catalog.php"
               class="btn green">
                Jelajahi Katalog
            </a>
        </section>

    <?php else: ?>

        <!-- PILIH SEMUA -->

        <div class="cart-select-all">

            <label class="cart-check">
                <input type="checkbox"
                       id="select-all"
                       checked>
                <span>
                    Pilih Semua Belanjaan
                    (<span id="selected-product-count"><?= $totalQuantity ?></span>)
                </span>
            </label>

            <button type="button"
                    class="cart-delete"
                    id="clear-selection">
                Hapus Pilihan
            </button>

        </div>

        <!-- BANNER -->

        <div class="cart-banner">
            <div class="cart-banner-icon">✦</div>
            <div>
                <b>Dukung UMKM Medan Juara!</b>
                <p>
                    Produk langsung dari perajin dan dapur lokal
                    tanpa perantara.
                </p>
            </div>
        </div>

        <!-- DAFTAR PRODUK -->

        <div class="cart-list">

            <?php foreach ($items as $product): ?>

                <article class="cart-item">

                    <!-- IDENTITAS UMKM -->

                    <div class="cart-seller">

                        <input type="checkbox"
                               class="cart-seller-check"
                               checked>

                        <div class="cart-seller-logo">
                            <?= e(mb_substr(
                                $product['business_name'],
                                0,
                                1,
                                'UTF-8'
                            )) ?>
                        </div>

                        <div class="cart-seller-info">
                            <b>
                                <?= e($product['business_name']) ?>
                            </b>
                            <small>
                                <?= e($product['city'] ?? 'Medan') ?>
                                · <?= $product['seller_status'] === 'verified'
                                    ? 'Mitra Terverifikasi'
                                    : 'Mitra UMKM' ?>
                            </small>
                        </div>

                    </div>

                    <!-- PRODUK -->

                    <div class="cart-product">

                        <input type="checkbox"
                               class="cart-product-check"
                               checked
                               data-cart-id="<?= (int)($product['cart_item_id'] ?? 0) ?>"
                               data-price="<?= (float)$product['price'] ?>"
                               data-quantity="<?= (int)$product['quantity'] ?>"
                               <?= !$isBuyer ? 'disabled' : '' ?>>

                        <?php if (!empty($product['image'])): ?>

                            <img
                                class="cart-product-image"
                                src="<?= e($product['image']) ?>"
                                alt="<?= e($product['name']) ?>">

                        <?php else: ?>

                            <div class="cart-product-placeholder">
                                ♧
                            </div>

                        <?php endif; ?>

                        <div class="cart-product-info">

                            <h3><?= e($product['name']) ?></h3>

                            <?php if (!empty($product['badge'])): ?>
                                <small><?= e($product['badge']) ?></small>
                            <?php endif; ?>

                            <div class="cart-product-price">
                                <?= rupiah($product['price']) ?>
                            </div>

                            <small>
                                <?= e($product['category']) ?>
                            </small>

                        </div>

                    </div>

                    <!-- SUBTOTAL DAN JUMLAH -->

                    <div class="cart-subtotal">

                        <span>
                            Subtotal:
                            <b class="item-subtotal">
                                <?= rupiah(
                                    (float)$product['price'] *
                                    (int)$product['quantity']
                                ) ?>
                            </b>
                        </span>

                        <?php if ($isBuyer): ?>

                            <form method="post"
                                  class="cart-quantity"
                                  data-quantity-form>

                                <input type="hidden"
                                       name="csrf_token"
                                       value="<?= e($csrf) ?>">

                                <input type="hidden"
                                       name="action"
                                       value="update">

                                <input type="hidden"
                                       name="cart_id"
                                       value="<?= (int)$product['cart_item_id'] ?>">

                                <button type="button"
                                        data-delta="-1"
                                        aria-label="Kurangi jumlah">
                                    −
                                </button>

                                <input type="number"
                                       name="quantity"
                                       value="<?= (int)$product['quantity'] ?>"
                                       min="1"
                                       max="99"
                                       readonly>

                                <button type="button"
                                        class="plus"
                                        data-delta="1"
                                        aria-label="Tambah jumlah">
                                    +
                                </button>

                            </form>

                            <form method="post">
                                <input type="hidden"
                                       name="csrf_token"
                                       value="<?= e($csrf) ?>">

                                <input type="hidden"
                                       name="action"
                                       value="remove">

                                <input type="hidden"
                                       name="cart_id"
                                       value="<?= (int)$product['cart_item_id'] ?>">

                                <button type="submit"
                                        class="cart-delete"
                                        aria-label="Hapus produk">
                                    Hapus
                                </button>
                            </form>

                        <?php else: ?>

                            <span>
                                Jumlah: <?= (int)$product['quantity'] ?>
                            </span>

                        <?php endif; ?>

                    </div>

                </article>

            <?php endforeach; ?>

        </div>

        <!-- REKOMENDASI PRODUK -->

        <?php if ($recommendations): ?>

            <section class="cart-recommend">

                <div class="cart-section-title">
                    <h2>♧ Beli Juga Oleh-Oleh Favorit</h2>
                    <small>REKOMENDASI</small>
                </div>

                <?php foreach ($recommendations as $rec): ?>

                    <div class="cart-recommend-item">

                        <?php if (!empty($rec['image'])): ?>

                            <img src="<?= e($rec['image']) ?>"
                                 alt="<?= e($rec['name']) ?>">

                        <?php else: ?>

                            <div class="cart-recommend-placeholder">
                                ♧
                            </div>

                        <?php endif; ?>

                        <div class="cart-recommend-info">
                            <b><?= e($rec['name']) ?></b>
                            <small><?= rupiah($rec['price']) ?></small>
                            <small><?= e($rec['business_name']) ?></small>
                        </div>

                        <?php if ($isBuyer): ?>

                            <form method="post">
                                <input type="hidden"
                                       name="csrf_token"
                                       value="<?= e($csrf) ?>">

                                <input type="hidden"
                                       name="action"
                                       value="add">

                                <input type="hidden"
                                       name="product_id"
                                       value="<?= (int)$rec['id'] ?>">

                                <button class="cart-add" type="submit">
                                    + Keranjang
                                </button>
                            </form>

                        <?php endif; ?>

                    </div>

                <?php endforeach; ?>

            </section>

        <?php endif; ?>

        <!-- VOUCHER -->

        <section class="cart-info-card">

            <h2>♧ Voucher & Promo Hemat</h2>

            <div class="cart-info-content">
                ✦ Promo produk UMKM Medan
                <br>
                Pilihan voucher akan ditampilkan saat fitur
                promo terhubung ke database.
            </div>

        </section>

        <!-- PENGIRIMAN -->

        <section class="cart-info-card">

            <h2>♧ Metode Pengiriman Cepat</h2>

            <div class="cart-info-content">
                Pengiriman dan biaya ongkir akan dikonfirmasi
                berdasarkan alamat pembeli dan lokasi UMKM
                pada tahap checkout.
            </div>

        </section>

        <!-- RINGKASAN -->

        <section class="cart-summary">

            <h2>Rincian Pembayaran</h2>

            <div class="cart-summary-row">
                <span>Total Harga Barang</span>
                <strong id="summary-subtotal">
                    <?= rupiah($subtotal) ?>
                </strong>
            </div>

            <div class="cart-summary-row">
                <span>Diskon Voucher</span>
                <strong>Rp 0</strong>
            </div>

            <div class="cart-summary-row">
                <span>Ongkos Kirim</span>
                <strong>Dikonfirmasi</strong>
            </div>

            <div class="cart-total">
                <b>Total Sementara</b>
                <strong id="summary-total">
                    <?= rupiah($subtotal) ?>
                </strong>
            </div>

            <small style="color:var(--muted);font-size:10px">
                Biaya pengiriman dan promo belum diperhitungkan.
            </small>

        </section>

        <!-- TOMBOL CHECKOUT DI DALAM ALUR HALAMAN AGAR TIDAK TERTUTUP NAVIGASI -->
        <section class="cart-checkout-action-card" aria-label="Lanjutkan checkout">
            <div class="cart-checkout-action-copy">
                <strong>Siap melanjutkan pesanan?</strong>
                <span>Periksa alamat pengiriman, lalu pilih metode pembayaran pada langkah berikutnya.</span>
            </div>
            <?php if ($isBuyer): ?>
                <button type="button" class="cart-checkout-button cart-checkout-action-button" id="open-checkout">
                    Lanjut ke Checkout <span aria-hidden="true">→</span>
                </button>
            <?php else: ?>
                <a href="/medan_umkm_connect/auth/login.php" class="cart-checkout-button cart-checkout-action-button" style="text-decoration:none">
                    Masuk untuk Checkout <span aria-hidden="true">→</span>
                </a>
            <?php endif; ?>
        </section>

        <!-- FORM DETAIL CHECKOUT -->
        <?php if ($isBuyer): ?>
            <section class="cart-info-card" id="checkout-details" hidden>
                <h2>Detail Pengiriman</h2>
                <p style="font-size:11px;color:var(--muted);margin-top:-5px">
                    Produk yang dicentang akan dibuat menjadi satu pesanan utama dan dipisah menurut UMKM.
                </p>
                <form method="post" id="checkout-form">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="checkout">
                    <div id="checkout-selected-ids"></div>

                    <label style="display:block;font-size:12px;font-weight:700;margin:12px 0 6px" for="recipient_name">Nama penerima</label>
                    <input id="recipient_name" name="recipient_name" type="text" maxlength="120"
                           required value="<?= e($user['name'] ?? '') ?>"
                           style="width:100%;padding:12px;border:1px solid var(--line);border-radius:10px">

                    <label style="display:block;font-size:12px;font-weight:700;margin:12px 0 6px" for="recipient_phone">Nomor telepon penerima</label>
                    <input id="recipient_phone" name="recipient_phone" type="tel" maxlength="30"
                           required value="<?= e($user['phone'] ?? '') ?>"
                           style="width:100%;padding:12px;border:1px solid var(--line);border-radius:10px">

                    <label style="display:block;font-size:12px;font-weight:700;margin:12px 0 6px" for="shipping_address">Alamat lengkap pengiriman</label>
                    <textarea id="shipping_address" name="shipping_address" rows="3" required
                              style="width:100%;padding:12px;border:1px solid var(--line);border-radius:10px;resize:vertical"
                              placeholder="Jalan, nomor rumah, kelurahan, kecamatan, kota, kode pos"></textarea>

                    <label style="display:block;font-size:12px;font-weight:700;margin:12px 0 6px" for="order_notes">Catatan pesanan (opsional)</label>
                    <textarea id="order_notes" name="notes" rows="2"
                              style="width:100%;padding:12px;border:1px solid var(--line);border-radius:10px;resize:vertical"
                              placeholder="Catatan tambahan untuk pesanan"></textarea>

                    <div class="cart-info-content" style="margin-top:12px">
                        Checkout ini membuat pesanan dan mencatat transaksi berstatus menunggu pembayaran.
                        Pembayaran online belum diaktifkan.
                    </div>

                    <button type="submit" class="cart-checkout-button" style="margin-top:14px;width:100%">
                        Buat Pesanan Sekarang →
                    </button>
                </form>
            </section>
        <?php endif; ?>

        <!-- CHECKOUT -->

        <div class="cart-checkout-bar">

            <div class="cart-checkout-total">
                <small>Total Pilihan</small>
                <strong id="bottom-total">
                    <?= rupiah($subtotal) ?>
                </strong>
            </div>

            <?php if ($isBuyer): ?>

                <button type="button"
                        class="cart-checkout-button"
                        id="open-checkout-sticky"
                        <?= !$items ? 'disabled' : '' ?>>
                    Checkout Belanja →
                </button>

            <?php else: ?>

                <a href="/medan_umkm_connect/auth/login.php"
                   class="cart-checkout-button"
                   style="text-decoration:none">
                    Masuk untuk Belanja →
                </a>

            <?php endif; ?>

        </div>

    <?php endif; ?>

</main>

<script>

/* =====================================================
   PILIH PRODUK DAN HITUNG TOTAL
===================================================== */

const selectAll = document.getElementById('select-all');

const productChecks = document.querySelectorAll(
    '.cart-product-check'
);

const sellerChecks = document.querySelectorAll(
    '.cart-seller-check'
);

function formatRupiah(number) {
    return 'Rp ' + Math.round(number).toLocaleString('id-ID');
}

function calculateCart() {

    let total = 0;
    let selectedCount = 0;
    let selectedUnits = 0;

    productChecks.forEach(check => {

        if (check.checked) {

            const price = Number(check.dataset.price);
            const quantity = Number(check.dataset.quantity);

            total += price * quantity;
            selectedCount++;
            selectedUnits += quantity;
        }

    });

    const selectedCountElement = document.getElementById('selected-product-count');
    if (selectedCountElement) {
        selectedCountElement.textContent = selectedUnits;
    }

    const totalText = formatRupiah(total);

    const checkoutButton = document.getElementById('open-checkout');
    if (checkoutButton) {
        checkoutButton.disabled = selectedCount === 0;
        checkoutButton.title = selectedCount === 0
            ? 'Pilih minimal satu produk untuk checkout'
            : '';
    }

    const subtotalElement = document.getElementById(
        'summary-subtotal'
    );

    const totalElement = document.getElementById(
        'summary-total'
    );

    const bottomElement = document.getElementById(
        'bottom-total'
    );

    if (subtotalElement) subtotalElement.textContent = totalText;
    if (totalElement) totalElement.textContent = totalText;
    if (bottomElement) bottomElement.textContent = totalText;

    if (selectAll) {
        selectAll.checked =
            productChecks.length > 0 &&
            selectedCount === productChecks.length;

        selectAll.indeterminate =
            selectedCount > 0 &&
            selectedCount < productChecks.length;
    }
}

if (selectAll) {

    selectAll.addEventListener('change', () => {

        productChecks.forEach(check => {
            check.checked = selectAll.checked;
        });

        sellerChecks.forEach(check => {
            check.checked = selectAll.checked;
        });

        calculateCart();
    });

}

productChecks.forEach(check => {

    check.addEventListener('change', calculateCart);

});

sellerChecks.forEach((sellerCheck, index) => {

    sellerCheck.addEventListener('change', () => {

        const item = sellerCheck.closest('.cart-item');

        if (item) {
            item.querySelector('.cart-product-check').checked =
                sellerCheck.checked;
        }

        calculateCart();
    });

});

/* =====================================================
   HAPUS PILIHAN
===================================================== */

const clearSelection = document.getElementById('clear-selection');

if (clearSelection) {

    clearSelection.addEventListener('click', () => {

        productChecks.forEach(check => {
            check.checked = false;
        });

        sellerChecks.forEach(check => {
            check.checked = false;
        });

        calculateCart();
    });

}

/* =====================================================
   TAMBAH DAN KURANGI JUMLAH PRODUK
===================================================== */

document.querySelectorAll('[data-delta]').forEach(button => {

    button.addEventListener('click', () => {

        const form = button.closest('form');
        const input = form.querySelector('[name="quantity"]');

        let quantity = Number(input.value);

        quantity += Number(button.dataset.delta);

        quantity = Math.max(1, Math.min(99, quantity));

        input.value = quantity;

        form.submit();

    });

});

const checkoutButtons = [
    document.getElementById('open-checkout'),
    document.getElementById('open-checkout-sticky')
].filter(Boolean);
const checkoutDetails = document.getElementById('checkout-details');
const checkoutForm = document.getElementById('checkout-form');

checkoutButtons.forEach(button => {
    button.addEventListener('click', () => {
        const selected = Array.from(productChecks).filter(check => check.checked);

        if (!selected.length) {
            alert('Pilih minimal satu produk untuk checkout.');
            return;
        }

        if (checkoutDetails) {
            checkoutDetails.hidden = false;
            checkoutDetails.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    });
});

if (checkoutForm) {
    checkoutForm.addEventListener('submit', event => {
        const selectedContainer = document.getElementById('checkout-selected-ids');
        selectedContainer.innerHTML = '';

        const selected = Array.from(productChecks).filter(check => check.checked);
        if (!selected.length) {
            event.preventDefault();
            alert('Pilih minimal satu produk untuk checkout.');
            return;
        }

        selected.forEach(check => {
            const cartId = Number(check.dataset.cartId || 0);
            if (cartId > 0) {
                const hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = 'selected_cart_ids[]';
                hidden.value = String(cartId);
                selectedContainer.appendChild(hidden);
            }
        });

        if (!selectedContainer.querySelector('input')) {
            event.preventDefault();
            alert('Tidak ada produk keranjang yang valid untuk checkout.');
        }
    });
}

calculateCart();

</script>

<?php require __DIR__ . '/includes/footer.php'; ?>



