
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
];

$ordersStmt = $pdo->prepare(
    "SELECT id, order_number, total_amount, shipping_address,
            recipient_name, recipient_phone, status, payment_status,
            created_at, updated_at
     FROM orders
     WHERE user_id = ?
     ORDER BY created_at DESC, id DESC"
);
$ordersStmt->execute([$userId]);
$orders = $ordersStmt->fetchAll(PDO::FETCH_ASSOC);

$sellerOrdersByOrder = [];
if ($orders) {
    $orderIds = array_map(static fn($order) => (int)$order['id'], $orders);
    $placeholders = implode(',', array_fill(0, count($orderIds), '?'));

    $sellerStmt = $pdo->prepare(
        "SELECT so.id, so.order_id, so.seller_name, so.subtotal,
                so.shipping_cost, so.status, so.tracking_number
         FROM seller_orders so
         WHERE so.order_id IN ($placeholders)
         ORDER BY so.id ASC"
    );
    $sellerStmt->execute($orderIds);
    $sellerOrders = $sellerStmt->fetchAll(PDO::FETCH_ASSOC);

    $sellerOrderIds = array_map(static fn($row) => (int)$row['id'], $sellerOrders);
    $itemsBySellerOrder = [];

    if ($sellerOrderIds) {
        $itemPlaceholders = implode(',', array_fill(0, count($sellerOrderIds), '?'));
        $itemStmt = $pdo->prepare(
            "SELECT seller_order_id, product_name, product_image,
                    price, quantity, subtotal
             FROM order_items
             WHERE seller_order_id IN ($itemPlaceholders)
             ORDER BY id ASC"
        );
        $itemStmt->execute($sellerOrderIds);

        foreach ($itemStmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
            $itemsBySellerOrder[(int)$item['seller_order_id']][] = $item;
        }
    }

    foreach ($sellerOrders as $sellerOrder) {
        $sellerOrder['items'] = $itemsBySellerOrder[(int)$sellerOrder['id']] ?? [];
        $sellerOrdersByOrder[(int)$sellerOrder['order_id']][] = $sellerOrder;
    }
}

$pageTitle = 'Riwayat Pesanan';
require __DIR__ . '/includes/header.php';
?>

<style>
.orders-page{width:min(1050px,calc(100% - 28px));margin:22px auto 48px;color:var(--ink,#20352c)}
.orders-heading{display:flex;justify-content:space-between;align-items:center;gap:14px;margin-bottom:20px}
.orders-heading h1{font:800 26px 'Plus Jakarta Sans',sans-serif;margin:0}
.orders-heading p{margin:7px 0 0;color:var(--muted,#7a887f);font-size:13px;line-height:1.6}
.orders-heading-actions{display:flex;align-items:center;gap:9px;flex-wrap:wrap}
.orders-back,.orders-review{display:inline-flex;align-items:center;justify-content:center;min-height:40px;padding:9px 14px;border-radius:12px;text-decoration:none;font-size:11px;font-weight:800}
.orders-back{color:#087b58;background:#eaf5ef}
.orders-review{color:#fff;background:#087b58}
.orders-empty{background:#fff;border:1px solid var(--line,#e8eee9);border-radius:20px;padding:52px 20px;text-align:center;box-shadow:0 5px 18px #172b1b08}
.orders-empty-icon{width:70px;height:70px;margin:0 auto 15px;border-radius:22px;background:#eaf6ef;display:grid;place-items:center;font-size:34px}
.orders-empty h2{font-size:19px;margin:0 0 8px}
.orders-empty p{font-size:13px;color:var(--muted,#7a887f);margin:0 0 18px}
.order-card{background:#fff;border:1px solid var(--line,#e8eee9);border-radius:19px;margin-bottom:17px;overflow:hidden;box-shadow:0 4px 16px #172b1b08}
.order-card-head{display:flex;justify-content:space-between;align-items:flex-start;gap:15px;padding:17px 19px;border-bottom:1px solid var(--line,#edf1ee);background:#fbfdfb}
.order-number{font-size:14px;font-weight:800;overflow-wrap:anywhere}
.order-date{font-size:11px;color:var(--muted,#7a887f);margin-top:5px}
.order-badges{display:flex;flex-wrap:wrap;justify-content:flex-end;gap:7px}
.order-badge{display:inline-flex;align-items:center;padding:7px 11px;border-radius:30px;background:#eef3f0;color:#456054;font-size:10px;font-weight:800}
.order-badge.payment{background:#fff5df;color:#8b6417}
.order-badge.paid{background:#e7f7ee;color:#167348}
.order-badge.cancelled{background:#fff0ef;color:#a43e37}
.order-content{padding:17px 19px}
.order-seller{border:1px solid #edf1ee;border-radius:14px;margin-bottom:12px;overflow:hidden}
.order-seller:last-child{margin-bottom:0}
.order-seller-head{display:flex;justify-content:space-between;gap:12px;padding:12px 14px;background:#f5faf7;font-size:12px}
.order-seller-head b{font-weight:800}
.order-seller-head span{color:var(--muted,#7a887f);font-size:11px}
.order-product{display:flex;align-items:center;gap:12px;padding:13px 14px;border-top:1px solid #edf1ee}
.order-product img,.order-product-placeholder{width:62px;height:62px;flex:0 0 62px;border-radius:11px;object-fit:cover;background:#edf3ef}
.order-product-placeholder{display:grid;place-items:center;color:#8b9a91;font-size:22px}
.order-product-info{min-width:0;flex:1}
.order-product-info b{display:block;font-size:12px;line-height:1.45}
.order-product-info small{display:block;color:var(--muted,#7a887f);font-size:11px;margin-top:4px}
.order-product-total{font-size:12px;font-weight:800;white-space:nowrap;color:#087b58}
.order-bottom{display:flex;justify-content:space-between;align-items:center;gap:15px;border-top:1px solid var(--line,#edf1ee);padding:15px 19px;background:#fcfdfc}
.order-address{min-width:0;font-size:11px;color:var(--muted,#7a887f);line-height:1.7}
.order-address b{display:block;color:var(--ink,#20352c);font-size:11px;margin-bottom:3px}
.order-total{text-align:right;white-space:nowrap}
.order-total small{display:block;color:var(--muted,#7a887f);font-size:10px}
.order-total strong{display:block;color:#087b58;font-size:18px;margin-top:3px}
.order-detail-link{display:inline-block;margin-top:9px;color:#087b58;font-size:11px;font-weight:800;text-decoration:none}
.order-detail-link:hover{text-decoration:underline}
.order-no-items{padding:13px;color:var(--muted,#7a887f);font-size:11px}
@media(max-width:650px){
 .orders-page{width:calc(100% - 22px);margin:15px auto 34px}
 .orders-heading{align-items:flex-start;flex-direction:column}
 .orders-heading h1{font-size:22px}
 .orders-heading-actions{width:100%}
 .orders-back,.orders-review{flex:1}
 .order-card-head{flex-direction:column}
 .order-badges{justify-content:flex-start}
 .order-bottom{align-items:flex-start;flex-direction:column}
 .order-total{text-align:left}
 .order-product{align-items:flex-start}
 .order-product-total{font-size:11px}
 .order-content{padding:13px}
 .order-card-head,.order-bottom{padding:14px}
}
</style>

<main class="orders-page">
    <div class="orders-heading">
        <div>
            <h1>Riwayat Pesanan</h1>
            <p>Pantau pesanan dan produk yang telah kamu checkout dari UMKM Medan.</p>
        </div>
        <div class="orders-heading-actions"><a class="orders-review" href="buyer-reviews.php">★ Ulasan &amp; Rating</a><a class="orders-back" href="catalog.php">← Lanjut Belanja</a></div>
    </div>

    <?php if (!$orders): ?>
        <section class="orders-empty">
            <div class="orders-empty-icon">🛍️</div>
            <h2>Belum Ada Pesanan</h2>
            <p>Pesanan yang berhasil kamu checkout akan muncul di halaman ini.</p>
            <a class="btn green" href="catalog.php">Jelajahi Produk</a>
        </section>
    <?php else: ?>
        <?php foreach ($orders as $order): ?>
            <?php
                $orderId = (int)$order['id'];
                $status = (string)$order['status'];
                $paymentStatus = (string)$order['payment_status'];
                $statusClass = $status === 'cancelled' ? 'cancelled' : '';
                $paymentClass = $paymentStatus === 'paid' ? 'paid' : 'payment';
                $sellerGroups = $sellerOrdersByOrder[$orderId] ?? [];
            ?>
            <article class="order-card">
                <header class="order-card-head">
                    <div>
                        <div class="order-number"><?= e($order['order_number']) ?></div>
                        <div class="order-date">Dipesan pada <?= date('d/m/Y · H:i', strtotime($order['created_at'])) ?></div>
                    </div>
                    <div class="order-badges">
                        <span class="order-badge <?= e($statusClass) ?>">
                            <?= e($statusLabels[$status] ?? ucfirst($status)) ?>
                        </span>
                        <span class="order-badge <?= e($paymentClass) ?>">
                            <?= e($paymentLabels[$paymentStatus] ?? ucfirst($paymentStatus)) ?>
                        </span>
                    </div>
                </header>

                <div class="order-content">
                    <?php if (!$sellerGroups): ?>
                        <div class="order-no-items">Detail produk untuk pesanan ini belum tersedia.</div>
                    <?php else: ?>
                        <?php foreach ($sellerGroups as $sellerGroup): ?>
                            <section class="order-seller">
                                <div class="order-seller-head">
                                    <b>🏪 <?= e($sellerGroup['seller_name']) ?></b>
                                    <span>
                                        Status: <?= e($statusLabels[$sellerGroup['status']] ?? ucfirst($sellerGroup['status'])) ?>
                                        <?php if ($sellerGroup['status'] === 'completed'): ?>
                                            · <a href="buyer-reviews.php" style="color:#087b58;font-weight:800;text-decoration:none">Beri ulasan</a>
                                        <?php endif; ?>
                                    </span>
                                </div>

                                <?php if (empty($sellerGroup['items'])): ?>
                                    <div class="order-no-items">Belum ada detail produk.</div>
                                <?php else: ?>
                                    <?php foreach ($sellerGroup['items'] as $item): ?>
                                        <div class="order-product">
                                            <?php if (!empty($item['product_image'])): ?>
                                                <img src="<?= e($item['product_image']) ?>" alt="<?= e($item['product_name']) ?>" loading="lazy">
                                            <?php else: ?>
                                                <span class="order-product-placeholder">▦</span>
                                            <?php endif; ?>
                                            <div class="order-product-info">
                                                <b><?= e($item['product_name']) ?></b>
                                                <small><?= rupiah($item['price']) ?> × <?= (int)$item['quantity'] ?></small>
                                            </div>
                                            <div class="order-product-total"><?= rupiah($item['subtotal']) ?></div>
                                        </div>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </section>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>

                <footer class="order-bottom">
                    <div class="order-address">
                        <b>Alamat Pengiriman · <?= e($order['recipient_name']) ?> (<?= e($order['recipient_phone']) ?>)</b>
                        <?= nl2br(e($order['shipping_address'])) ?>
                    </div>
                    <div class="order-total">
                        <small>Total pesanan</small>
                        <strong><?= rupiah($order['total_amount']) ?></strong>
                        <a class="order-detail-link" href="order-detail.php?id=<?= $orderId ?>">Lihat Detail Pesanan →</a>
                    </div>
                </footer>
            </article>
        <?php endforeach; ?>
    <?php endif; ?>
</main>

<?php require __DIR__ . '/includes/footer.php'; ?>

