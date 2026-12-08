
<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/functions.php';
require_login();

$user = current_user();
$userId = (int)($user['id'] ?? 0);
$role = $user['role'] ?? 'guest';

if ($role !== 'buyer') {
    if ($role === 'seller') {
        header('Location: /medan_umkm_connect/seller/dashboard.php');
    } elseif ($role === 'admin') {
        header('Location: /medan_umkm_connect/admin/dashboard.php');
    } else {
        header('Location: /medan_umkm_connect/auth/login.php');
    }
    exit;
}

$orderId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$orderId || $orderId < 1) {
    header('Location: orders.php');
    exit;
}

// Pastikan pesanan benar-benar milik pembeli yang sedang login.
$orderStmt = $pdo->prepare(
    "SELECT id, order_number, total_amount, shipping_address,
            recipient_name, recipient_phone, status, payment_status,
            notes, created_at, updated_at
     FROM orders
     WHERE id = ? AND user_id = ?
     LIMIT 1"
);
$orderStmt->execute([$orderId, $userId]);
$order = $orderStmt->fetch(PDO::FETCH_ASSOC);

if (!$order) {
    http_response_code(404);
    $pageTitle = 'Pesanan Tidak Ditemukan';
    require __DIR__ . '/includes/header.php';
    ?>
    <main class="order-detail-page">
        <section class="detail-empty">
            <h1>Pesanan tidak ditemukan</h1>
            <p>Pesanan tidak tersedia atau bukan milik akun kamu.</p>
            <a class="detail-button" href="orders.php">Kembali ke Riwayat Pesanan</a>
        </section>
    </main>
    <?php
    require __DIR__ . '/includes/footer.php';
    exit;
}

$statusLabels = [
    'pending' => 'Menunggu konfirmasi',
    'confirmed' => 'Dikonfirmasi',
    'processing' => 'Diproses',
    'shipped' => 'Dikirim',
    'delivered' => 'Telah diterima',
    'completed' => 'Selesai',
    'cancelled' => 'Dibatalkan',
];
$paymentLabels = [
    'unpaid' => 'Belum dibayar',
    'pending' => 'Menunggu pembayaran',
    'paid' => 'Sudah dibayar',
    'failed' => 'Pembayaran gagal',
    'refunded' => 'Dana dikembalikan',
    'expired' => 'Pembayaran kedaluwarsa',
];

$sellerStmt = $pdo->prepare(
    "SELECT id, seller_name, subtotal, shipping_cost, status, tracking_number, notes
     FROM seller_orders
     WHERE order_id = ?
     ORDER BY id ASC"
);
$sellerStmt->execute([$orderId]);
$sellerOrders = $sellerStmt->fetchAll(PDO::FETCH_ASSOC);

$itemStmt = $pdo->prepare(
    "SELECT seller_order_id, product_name, product_image, price, quantity, subtotal
     FROM order_items
     WHERE seller_order_id IN (
         SELECT id FROM seller_orders WHERE order_id = ?
     )
     ORDER BY id ASC"
);
$itemStmt->execute([$orderId]);
$itemsBySeller = [];
foreach ($itemStmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
    $itemsBySeller[(int)$item['seller_order_id']][] = $item;
}

$transactionStmt = $pdo->prepare(
    "SELECT transaction_code, payment_method, amount, payment_status,
            provider_reference, paid_at, created_at
     FROM transactions
     WHERE order_id = ?
     ORDER BY id DESC
     LIMIT 1"
);
$transactionStmt->execute([$orderId]);
$transaction = $transactionStmt->fetch(PDO::FETCH_ASSOC) ?: null;

$pageTitle = 'Detail Pesanan';
require __DIR__ . '/includes/header.php';
?>

<style>
.order-detail-page{width:min(980px,calc(100% - 32px));margin:27px auto 55px;color:var(--ink,#20352c)}
.detail-heading{display:flex;justify-content:space-between;align-items:center;gap:14px;margin-bottom:20px}
.detail-heading h1{font:800 26px 'Plus Jakarta Sans',sans-serif;margin:0}
.detail-heading p{font-size:12px;color:var(--muted);margin:6px 0 0}
.detail-back{color:var(--green);font-size:12px;font-weight:800;text-decoration:none;white-space:nowrap}
.detail-card{background:#fff;border:1px solid var(--line);border-radius:16px;margin-bottom:15px;overflow:hidden}
.detail-card-title{padding:15px 18px;border-bottom:1px solid var(--line);font-size:14px;font-weight:800}
.detail-card-body{padding:17px 18px}
.detail-summary{display:flex;justify-content:space-between;gap:18px;align-items:flex-start}
.detail-order-number{font-size:15px;font-weight:800;overflow-wrap:anywhere}
.detail-date{font-size:11px;color:var(--muted);margin-top:5px}
.detail-badges{display:flex;flex-wrap:wrap;gap:7px;justify-content:flex-end}
.detail-badge{padding:7px 10px;border-radius:30px;background:#edf4ef;color:#315a43;font-size:10px;font-weight:800}
.detail-badge.payment{background:#fff4dd;color:#896016}
.detail-badge.paid{background:#e7f7ee;color:#167348}
.detail-badge.cancelled{background:#fff0ef;color:#a43e37}
.detail-grid{display:grid;grid-template-columns:1fr 1fr;gap:13px}
.detail-info{font-size:12px;line-height:1.7;overflow-wrap:anywhere}
.detail-info b{display:block;font-size:11px;margin-bottom:4px}
.detail-muted{color:var(--muted)}
.detail-seller{border:1px solid #e9efeb;border-radius:12px;overflow:hidden;margin-bottom:12px}
.detail-seller:last-child{margin-bottom:0}
.detail-seller-head{display:flex;justify-content:space-between;gap:12px;padding:12px 14px;background:#f6faf7;font-size:12px}
.detail-seller-head b{font-weight:800}
.detail-seller-head span{font-size:10px;color:var(--muted);text-align:right}
.detail-item{display:flex;align-items:center;gap:12px;padding:12px 14px;border-top:1px solid #edf1ee}
.detail-item img,.detail-placeholder{width:55px;height:55px;flex:0 0 55px;object-fit:cover;border-radius:9px;background:#edf3ef}
.detail-placeholder{display:grid;place-items:center;color:#87968d}
.detail-item-info{min-width:0;flex:1}
.detail-item-info b{display:block;font-size:12px;line-height:1.5}
.detail-item-info small{display:block;font-size:11px;color:var(--muted);margin-top:4px}
.detail-item-total{font-size:12px;font-weight:800;white-space:nowrap}
.detail-seller-foot{display:flex;justify-content:space-between;gap:12px;padding:11px 14px;background:#fbfcfb;border-top:1px solid #edf1ee;font-size:11px}
.detail-seller-foot span{color:var(--muted)}
.detail-total-row{display:flex;justify-content:space-between;align-items:center;gap:15px;padding:10px 0;font-size:12px}
.detail-total-row.grand{border-top:1px solid var(--line);margin-top:5px;padding-top:15px;font-weight:800;font-size:14px}
.detail-total-row.grand strong{font-size:19px;color:var(--green)}
.detail-empty{padding:40px 20px;text-align:center;background:#fff;border:1px solid var(--line);border-radius:16px}
.detail-button{display:inline-block;padding:11px 16px;background:var(--green);color:white;border-radius:10px;text-decoration:none;font-size:12px;font-weight:800}
@media(max-width:650px){.order-detail-page{width:calc(100% - 22px);margin:18px auto 35px}.detail-heading{align-items:flex-start}.detail-heading h1{font-size:22px}.detail-summary{flex-direction:column}.detail-badges{justify-content:flex-start}.detail-grid{grid-template-columns:1fr}.detail-seller-head{flex-direction:column}.detail-seller-head span{text-align:left}.detail-item{align-items:flex-start}.detail-item-total{font-size:11px}}
</style>

<main class="order-detail-page">
    <div class="detail-heading">
        <div>
            <h1>Detail Pesanan</h1>
            <p>Informasi lengkap pesanan dan produk dari setiap UMKM.</p>
        </div>
        <a class="detail-back" href="orders.php">← Riwayat Pesanan</a>
    </div>

    <section class="detail-card">
        <div class="detail-card-body detail-summary">
            <div>
                <div class="detail-order-number"><?= e($order['order_number']) ?></div>
                <div class="detail-date">Dibuat pada <?= date('d/m/Y · H:i', strtotime($order['created_at'])) ?></div>
            </div>
            <div class="detail-badges">
                <span class="detail-badge <?= $order['status'] === 'cancelled' ? 'cancelled' : '' ?>">
                    <?= e($statusLabels[$order['status']] ?? ucfirst($order['status'])) ?>
                </span>
                <span class="detail-badge <?= $order['payment_status'] === 'paid' ? 'paid' : 'payment' ?>">
                    <?= e($paymentLabels[$order['payment_status']] ?? ucfirst($order['payment_status'])) ?>
                </span>
            </div>
        </div>
    </section>

    <section class="detail-card">
        <div class="detail-card-title">Informasi Pengiriman</div>
        <div class="detail-card-body detail-grid">
            <div class="detail-info"><b>Penerima</b><?= e($order['recipient_name']) ?></div>
            <div class="detail-info"><b>Nomor Telepon</b><?= e($order['recipient_phone']) ?></div>
            <div class="detail-info" style="grid-column:1/-1"><b>Alamat Pengiriman</b><?= nl2br(e($order['shipping_address'])) ?></div>
            <?php if (!empty($order['notes'])): ?>
                <div class="detail-info" style="grid-column:1/-1"><b>Catatan Pembeli</b><?= nl2br(e($order['notes'])) ?></div>
            <?php endif; ?>
        </div>
    </section>

    <section class="detail-card">
        <div class="detail-card-title">Produk yang Dipesan</div>
        <div class="detail-card-body">
            <?php if (!$sellerOrders): ?>
                <p class="detail-muted">Belum ada rincian pesanan UMKM.</p>
            <?php else: ?>
                <?php foreach ($sellerOrders as $sellerOrder): ?>
                    <section class="detail-seller">
                        <div class="detail-seller-head">
                            <b>🏪 <?= e($sellerOrder['seller_name']) ?></b>
                            <span>Status: <?= e($statusLabels[$sellerOrder['status']] ?? ucfirst($sellerOrder['status'])) ?></span>
                        </div>
                        <?php $sellerItems = $itemsBySeller[(int)$sellerOrder['id']] ?? []; ?>
                        <?php if (!$sellerItems): ?>
                            <div class="detail-item"><span class="detail-muted">Rincian produk belum tersedia.</span></div>
                        <?php else: ?>
                            <?php foreach ($sellerItems as $item): ?>
                                <div class="detail-item">
                                    <?php if (!empty($item['product_image'])): ?>
                                        <img src="<?= e($item['product_image']) ?>" alt="<?= e($item['product_name']) ?>" loading="lazy">
                                    <?php else: ?>
                                        <span class="detail-placeholder">▦</span>
                                    <?php endif; ?>
                                    <div class="detail-item-info">
                                        <b><?= e($item['product_name']) ?></b>
                                        <small><?= rupiah($item['price']) ?> × <?= (int)$item['quantity'] ?></small>
                                    </div>
                                    <div class="detail-item-total"><?= rupiah($item['subtotal']) ?></div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        <div class="detail-seller-foot">
                            <span>Subtotal produk</span>
                            <b><?= rupiah($sellerOrder['subtotal']) ?></b>
                        </div>
                        <div class="detail-seller-foot">
                            <span>Ongkos kirim</span>
                            <b><?= rupiah($sellerOrder['shipping_cost']) ?></b>
                        </div>
                        <?php if (!empty($sellerOrder['tracking_number'])): ?>
                            <div class="detail-seller-foot">
                                <span>Nomor resi</span>
                                <b><?= e($sellerOrder['tracking_number']) ?></b>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($sellerOrder['notes'])): ?>
                            <div class="detail-seller-foot">
                                <span>Catatan UMKM</span>
                                <b><?= e($sellerOrder['notes']) ?></b>
                            </div>
                        <?php endif; ?>
                    </section>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </section>

    <section class="detail-card">
        <div class="detail-card-title">Ringkasan Pembayaran</div>
        <div class="detail-card-body">
            <?php foreach ($sellerOrders as $sellerOrder): ?>
                <div class="detail-total-row">
                    <span><?= e($sellerOrder['seller_name']) ?></span>
                    <b><?= rupiah((float)$sellerOrder['subtotal'] + (float)$sellerOrder['shipping_cost']) ?></b>
                </div>
            <?php endforeach; ?>
            <div class="detail-total-row grand">
                <span>Total Pesanan</span>
                <strong><?= rupiah($order['total_amount']) ?></strong>
            </div>
        </div>
    </section>

    <section class="detail-card">
        <div class="detail-card-title">Informasi Transaksi</div>
        <div class="detail-card-body detail-grid">
            <?php if ($transaction): ?>
                <div class="detail-info"><b>Kode Transaksi</b><?= e($transaction['transaction_code']) ?></div>
                <div class="detail-info"><b>Metode Pembayaran</b><?= e($transaction['payment_method'] ?: 'Belum dipilih') ?></div>
                <div class="detail-info"><b>Status Pembayaran</b><?= e($paymentLabels[$transaction['payment_status']] ?? ucfirst($transaction['payment_status'])) ?></div>
                <div class="detail-info"><b>Jumlah Transaksi</b><?= rupiah($transaction['amount']) ?></div>
                <?php if (!empty($transaction['provider_reference'])): ?>
                    <div class="detail-info"><b>Referensi Penyedia Pembayaran</b><?= e($transaction['provider_reference']) ?></div>
                <?php endif; ?>
                <?php if (!empty($transaction['paid_at'])): ?>
                    <div class="detail-info"><b>Waktu Pembayaran</b><?= date('d/m/Y · H:i', strtotime($transaction['paid_at'])) ?></div>
                <?php endif; ?>
            <?php else: ?>
                <div class="detail-info detail-muted" style="grid-column:1/-1">Catatan transaksi belum tersedia.</div>
            <?php endif; ?>
        </div>
    </section>

    <?php if ($order['payment_status'] !== 'paid' && $order['status'] !== 'cancelled'): ?>
        <a class="detail-button" href="payment.php?order=<?= urlencode($order['order_number']) ?>">Pilih / Ubah Metode Pembayaran</a>
    <?php endif; ?>
    <a class="detail-button" style="background:#eef3ef;color:#315342;margin-left:7px" href="orders.php">Kembali ke Riwayat Pesanan</a>
</main>

<?php require __DIR__ . '/includes/footer.php'; ?>

