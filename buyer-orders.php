
<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/functions.php';

if (session_status() === PHP_SESSION_NONE) session_start();
require_login();

$user = current_user();
if (($user['role'] ?? '') !== 'buyer') {
    http_response_code(403);
    exit('Halaman ini khusus pembeli.');
}
$userId = (int)$user['id'];

if (empty($_SESSION['buyer_orders_csrf'])) {
    $_SESSION['buyer_orders_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['buyer_orders_csrf'];
$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Token keamanan tidak valid. Muat ulang halaman.');
    }

    $sellerOrderId = filter_var($_POST['seller_order_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$sellerOrderId || $sellerOrderId < 1) {
        $error = 'Pesanan tidak valid.';
    } else {
        try {
            $pdo->beginTransaction();
            $lock = $pdo->prepare(
                "SELECT so.id, so.order_id, so.status, o.order_number
                 FROM seller_orders so
                 INNER JOIN orders o ON o.id = so.order_id
                 WHERE so.id = ? AND o.user_id = ?
                 FOR UPDATE"
            );
            $lock->execute([$sellerOrderId, $userId]);
            $sellerOrder = $lock->fetch(PDO::FETCH_ASSOC);

            if (!$sellerOrder) {
                throw new RuntimeException('Pesanan tidak ditemukan atau bukan milik akun Anda.');
            }
            if ($sellerOrder['status'] !== 'delivered') {
                throw new RuntimeException('Pesanan hanya dapat dikonfirmasi setelah UMKM mengubah status menjadi Terkirim.');
            }

            $update = $pdo->prepare(
                "UPDATE seller_orders SET status = 'completed'
                 WHERE id = ? AND status = 'delivered'"
            );
            $update->execute([$sellerOrderId]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('Status pesanan tidak berubah. Silakan muat ulang halaman.');
            }

            $remaining = $pdo->prepare(
                "SELECT COUNT(*) FROM seller_orders
                 WHERE order_id = ? AND status NOT IN ('completed','cancelled')"
            );
            $remaining->execute([(int)$sellerOrder['order_id']]);
            if ((int)$remaining->fetchColumn() === 0) {
                $parent = $pdo->prepare(
                    "UPDATE orders SET status = 'completed'
                     WHERE id = ? AND user_id = ? AND status <> 'cancelled'"
                );
                $parent->execute([(int)$sellerOrder['order_id'], $userId]);
            }

            $pdo->commit();
            $message = 'Pesanan ' . $sellerOrder['order_number'] . ' berhasil dikonfirmasi selesai.';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = $e instanceof RuntimeException
                ? $e->getMessage()
                : 'Terjadi kesalahan saat memperbarui pesanan.';
        }
    }
}

$list = $pdo->prepare(
    "SELECT
        o.id AS order_id, o.order_number, o.total_amount, o.created_at AS order_date,
        so.id AS seller_order_id, so.seller_name, so.subtotal, so.shipping_cost,
        so.status AS seller_status, so.tracking_number, so.notes,
        oi.id AS order_item_id, oi.product_id, oi.product_name, oi.product_image,
        oi.price, oi.quantity, oi.subtotal AS item_subtotal,
        r.id AS review_id
     FROM orders o
     INNER JOIN seller_orders so ON so.order_id = o.id
     LEFT JOIN order_items oi ON oi.seller_order_id = so.id
     LEFT JOIN reviews r ON r.order_item_id = oi.id
     WHERE o.user_id = ?
     ORDER BY o.created_at DESC, so.id ASC, oi.id ASC"
);
$list->execute([$userId]);
$rows = $list->fetchAll(PDO::FETCH_ASSOC);
$orders = [];
foreach ($rows as $row) {
    $id = (int)$row['order_id'];
    $soId = (int)$row['seller_order_id'];
    if (!isset($orders[$id])) {
        $orders[$id] = [
            'order_number' => $row['order_number'],
            'total_amount' => $row['total_amount'],
            'order_date' => $row['order_date'],
            'seller_orders' => []
        ];
    }
    if (!isset($orders[$id]['seller_orders'][$soId])) {
        $orders[$id]['seller_orders'][$soId] = [
            'seller_order_id'=>$soId,
            'seller_name'=>$row['seller_name'],
            'subtotal'=>$row['subtotal'],
            'shipping_cost'=>$row['shipping_cost'],
            'seller_status'=>$row['seller_status'],
            'tracking_number'=>$row['tracking_number'],
            'notes'=>$row['notes'],
            'items'=>[]
        ];
    }
    if (!empty($row['order_item_id'])) {
        $orders[$id]['seller_orders'][$soId]['items'][] = $row;
    }
}

$statusLabels = [
    'pending' => 'Menunggu konfirmasi',
    'confirmed' => 'Dikonfirmasi',
    'processing' => 'Sedang diproses',
    'shipped' => 'Dalam pengiriman',
    'delivered' => 'Terkirim · menunggu konfirmasi Anda',
    'completed' => 'Selesai',
    'cancelled' => 'Dibatalkan'
];
$statusClasses = [
    'pending'=>'pending','confirmed'=>'confirmed','processing'=>'processing',
    'shipped'=>'shipping','delivered'=>'delivered','completed'=>'completed','cancelled'=>'cancelled'
];
$pageTitle = 'Pesanan Saya';
require __DIR__ . '/includes/header.php';
?>
<style>
.orders-page{width:min(850px,calc(100% - 24px));margin:16px auto 36px;color:var(--ink,#17251e)}
.orders-heading{display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:16px}
.orders-heading h1{font-size:23px;margin:0;font-weight:800}
.orders-heading p{font-size:12px;color:#78847c;margin:5px 0 0;line-height:1.5}
.orders-link{padding:10px 13px;border-radius:12px;background:#eaf5ef;color:#087b58;text-decoration:none;font-size:11px;font-weight:800;white-space:nowrap}
.order-card{background:#fff;border:1px solid #edf0f4;border-radius:18px;padding:17px;margin:14px 0;box-shadow:0 4px 15px #172b1b08}
.order-top{display:flex;justify-content:space-between;align-items:flex-start;gap:10px;padding-bottom:13px;border-bottom:1px solid #edf0f4}
.order-top strong{display:block;font-size:14px}
.order-top small{display:block;color:#879188;font-size:10px;margin-top:5px}
.order-total{text-align:right;font-weight:800;color:#087b58;font-size:14px;white-space:nowrap}
.order-seller{padding-top:14px;margin-top:2px}
.order-seller-head{display:flex;justify-content:space-between;align-items:center;gap:10px}
.order-seller-head h3{font-size:13px;margin:0}
.order-status{display:inline-flex;padding:6px 10px;border-radius:30px;font-size:10px;font-weight:800;background:#f1f3f5;color:#58655d}
.order-status.pending{background:#fff3d9;color:#936315}
.order-status.confirmed,.order-status.processing{background:#e9f1ff;color:#365f9a}
.order-status.shipping,.order-status.delivered{background:#e6f4ff;color:#17648e}
.order-status.completed{background:#ddf7e9;color:#08734f}
.order-status.cancelled{background:#ffeded;color:#a33}
.order-item{display:flex;align-items:center;gap:12px;padding:12px 0;border-bottom:1px solid #f0f2f4}
.order-item:last-child{border-bottom:0}
.order-item img,.order-item-placeholder{width:66px;height:66px;flex:0 0 66px;object-fit:cover;border-radius:11px;background:#f0f4f1}
.order-item-placeholder{display:grid;place-items:center;font-size:24px}
.order-item-info{min-width:0;flex:1}
.order-item-info b{display:block;font-size:12px;line-height:1.4}
.order-item-info small{display:block;color:#849087;font-size:10px;margin-top:5px}
.order-item-price{font-size:11px;font-weight:800;color:#087b58;white-space:nowrap}
.order-meta{padding:11px 12px;background:#f7f8fc;border-radius:12px;margin-top:11px;font-size:11px;line-height:1.7;color:#66736b}
.order-meta b{color:#25372d}
.order-actions{display:flex;gap:9px;flex-wrap:wrap;margin-top:13px}
.order-button{display:inline-flex;justify-content:center;align-items:center;min-height:43px;padding:10px 14px;border-radius:12px;border:0;background:#087b58;color:#fff;text-decoration:none;font-size:11px;font-weight:800;cursor:pointer}
.order-button.secondary{background:#edf0ff;color:#27364b}
.order-alert{padding:12px 14px;border-radius:12px;margin:12px 0;font-size:12px}
.order-alert.success{background:#e3f7eb;color:#176342}
.order-alert.error{background:#fff0ef;color:#a33}
.order-empty{text-align:center;padding:30px 18px;color:#78847c}
.order-empty b{display:block;color:#24372d;margin-bottom:7px}
@media(max-width:520px){.orders-page{width:calc(100% - 22px);margin-top:12px}.orders-heading{align-items:flex-start;flex-direction:column}.orders-heading h1{font-size:21px}.order-card{padding:14px}.order-top{flex-direction:column}.order-total{text-align:left}.order-seller-head{align-items:flex-start;flex-direction:column}.order-item-price{font-size:10px}}
</style>

<main class="orders-page">
    <div class="orders-heading">
        <div>
            <h1>Pesanan Saya</h1>
            <p>Pantau status pesanan, pengiriman, dan konfirmasi barang yang sudah diterima.</p>
        </div>
        <a class="orders-link" href="buyer-reviews.php">★ Ulasan &amp; Rating</a>
    </div>

    <?php if ($message): ?><div class="order-alert success"><?= e($message) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="order-alert error"><?= e($error) ?></div><?php endif; ?>

    <?php if (!$orders): ?>
        <section class="order-card order-empty">
            <b>Belum ada pesanan</b>
            Pesanan yang Anda buat akan muncul di halaman ini.
            <div class="order-actions" style="justify-content:center">
                <a class="order-button" href="/medan_umkm_connect/catalog.php">Jelajahi Katalog</a>
            </div>
        </section>
    <?php else: ?>
        <?php foreach ($orders as $order): ?>
            <section class="order-card">
                <div class="order-top">
                    <div>
                        <strong>Pesanan #<?= e($order['order_number']) ?></strong>
                        <small><?= e(date('d M Y · H:i', strtotime($order['order_date']))) ?></small>
                    </div>
                    <div class="order-total"><?= rupiah($order['total_amount']) ?></div>
                </div>

                <?php foreach ($order['seller_orders'] as $so): ?>
                    <div class="order-seller">
                        <div class="order-seller-head">
                            <h3>▣ <?= e($so['seller_name']) ?></h3>
                            <span class="order-status <?= e($statusClasses[$so['seller_status']] ?? '') ?>">
                                <?= e($statusLabels[$so['seller_status']] ?? $so['seller_status']) ?>
                            </span>
                        </div>

                        <?php foreach ($so['items'] as $item): ?>
                            <div class="order-item">
                                <?php if (!empty($item['product_image'])): ?>
                                    <img src="/medan_umkm_connect/uploads/<?= e($item['product_image']) ?>" alt="<?= e($item['product_name']) ?>">
                                <?php else: ?>
                                    <div class="order-item-placeholder">📦</div>
                                <?php endif; ?>
                                <div class="order-item-info">
                                    <b><?= e($item['product_name']) ?></b>
                                    <small><?= (int)$item['quantity'] ?> item × <?= rupiah($item['price']) ?></small>
                                </div>
                                <div class="order-item-price"><?= rupiah($item['item_subtotal']) ?></div>
                            </div>
                        <?php endforeach; ?>

                        <div class="order-meta">
                            Subtotal UMKM: <b><?= rupiah($so['subtotal']) ?></b><br>
                            Ongkos kirim: <b><?= rupiah($so['shipping_cost']) ?></b>
                            <?php if (!empty($so['tracking_number'])): ?>
                                <br>Nomor resi: <b><?= e($so['tracking_number']) ?></b>
                            <?php endif; ?>
                            <?php if (!empty($so['notes'])): ?>
                                <br>Catatan UMKM: <?= e($so['notes']) ?>
                            <?php endif; ?>
                        </div>

                        <div class="order-actions">
                            <?php if ($so['seller_status'] === 'delivered'): ?>
                                <form method="post" onsubmit="return confirm('Pastikan barang dari UMKM ini sudah diterima. Konfirmasi tidak dapat dibatalkan. Lanjutkan?')">
                                    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="seller_order_id" value="<?= (int)$so['seller_order_id'] ?>">
                                    <button class="order-button" type="submit">✓ Konfirmasi Pesanan Diterima</button>
                                </form>
                            <?php elseif ($so['seller_status'] === 'completed'): ?>
                                <a class="order-button secondary" href="buyer-reviews.php">★ Beri Ulasan Produk</a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </section>
        <?php endforeach; ?>
    <?php endif; ?>
</main>
<?php require __DIR__ . '/includes/footer.php'; ?>

