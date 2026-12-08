
<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/functions.php';
require_login();

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$user = current_user();
$userId = (int)($user['id'] ?? 0);
if (($user['role'] ?? '') !== 'buyer') {
    header('Location: /medan_umkm_connect/');
    exit;
}

if (empty($_SESSION['payment_csrf'])) {
    $_SESSION['payment_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['payment_csrf'];
$allowedMethods = [
    'bank_transfer_manual' => 'Transfer Bank (konfirmasi manual)',
    'cod' => 'Bayar di Tempat (COD)',
];

$orderNumber = trim((string)($_GET['order'] ?? $_POST['order_number'] ?? ''));
if ($orderNumber === '' || mb_strlen($orderNumber) > 50) {
    header('Location: orders.php');
    exit;
}

$orderStmt = $pdo->prepare(
    "SELECT id, order_number, total_amount, status, payment_status
     FROM orders WHERE order_number = ? AND user_id = ? LIMIT 1"
);
$orderStmt->execute([$orderNumber, $userId]);
$order = $orderStmt->fetch(PDO::FETCH_ASSOC);
if (!$order) {
    http_response_code(404);
    exit('Pesanan tidak ditemukan.');
}

$transactionStmt = $pdo->prepare(
    "SELECT id, transaction_code, payment_method, amount, payment_status
     FROM transactions WHERE order_id = ? ORDER BY id DESC LIMIT 1"
);
$transactionStmt->execute([(int)$order['id']]);
$transaction = $transactionStmt->fetch(PDO::FETCH_ASSOC);
if (!$transaction) {
    exit('Data transaksi untuk pesanan ini belum tersedia.');
}

$error = '';
$success = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = (string)($_POST['csrf_token'] ?? '');
    $method = (string)($_POST['payment_method'] ?? '');

    if (!hash_equals($csrf, $token)) {
        $error = 'Sesi tidak valid. Muat ulang halaman dan coba kembali.';
    } elseif (!isset($allowedMethods[$method])) {
        $error = 'Pilih metode pembayaran yang tersedia.';
    } elseif ($order['payment_status'] === 'paid' || $transaction['payment_status'] === 'paid') {
        $error = 'Pesanan ini sudah tercatat lunas.';
    } elseif ($order['status'] === 'cancelled') {
        $error = 'Pesanan yang dibatalkan tidak dapat diproses pembayarannya.';
    } else {
        try {
            $pdo->beginTransaction();
            $lockStmt = $pdo->prepare(
                "SELECT id, payment_status, status FROM orders
                 WHERE id = ? AND user_id = ? FOR UPDATE"
            );
            $lockStmt->execute([(int)$order['id'], $userId]);
            $lockedOrder = $lockStmt->fetch(PDO::FETCH_ASSOC);
            if (!$lockedOrder || $lockedOrder['payment_status'] === 'paid' || $lockedOrder['status'] === 'cancelled') {
                throw new RuntimeException('Status pesanan sudah berubah dan tidak dapat diperbarui.');
            }

            $updateTransaction = $pdo->prepare(
                "UPDATE transactions
                 SET payment_method = ?, payment_status = 'pending'
                 WHERE id = ? AND order_id = ?"
            );
            $updateTransaction->execute([$method, (int)$transaction['id'], (int)$order['id']]);

            $updateOrder = $pdo->prepare(
                "UPDATE orders SET payment_status = 'pending'
                 WHERE id = ? AND user_id = ? AND payment_status <> 'paid'"
            );
            $updateOrder->execute([(int)$order['id'], $userId]);
            $pdo->commit();

            header('Location: payment.php?order=' . urlencode($orderNumber) . '&saved=1');
            exit;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e instanceof PDOException
                ? 'Metode pembayaran belum dapat disimpan. Periksa koneksi database.'
                : $e->getMessage();
        }
    }
}

// Muat ulang status setelah proses POST/redirect.
$transactionStmt->execute([(int)$order['id']]);
$transaction = $transactionStmt->fetch(PDO::FETCH_ASSOC) ?: $transaction;
$orderStmt->execute([$orderNumber, $userId]);
$order = $orderStmt->fetch(PDO::FETCH_ASSOC) ?: $order;
if (isset($_GET['saved'])) {
    $success = 'Metode pembayaran berhasil disimpan. Status tetap menunggu konfirmasi pembayaran.';
}

$pageTitle = 'Pembayaran Pesanan';
require __DIR__ . '/includes/header.php';
?>
<style>
.payment-page{width:min(760px,calc(100% - 32px));margin:28px auto 55px;color:var(--ink,#20352c)}
.payment-heading{margin-bottom:20px}.payment-heading h1{font:800 26px 'Plus Jakarta Sans',sans-serif;margin:0}.payment-heading p{font-size:12px;color:var(--muted);margin:7px 0 0}
.payment-card{background:#fff;border:1px solid var(--line);border-radius:16px;margin-bottom:15px;padding:19px}
.payment-order{display:flex;justify-content:space-between;gap:15px;align-items:center}.payment-order small{display:block;color:var(--muted);font-size:11px;margin-bottom:5px}.payment-order b{font-size:13px;overflow-wrap:anywhere}.payment-total{text-align:right;color:var(--green);font-size:20px;font-weight:900;white-space:nowrap}
.payment-option{display:flex;gap:12px;align-items:flex-start;border:1px solid var(--line);border-radius:12px;padding:14px;margin-top:11px;cursor:pointer}.payment-option:has(input:checked){border-color:var(--green);background:#f1faf5}.payment-option input{margin-top:3px;accent-color:var(--green)}.payment-option b{display:block;font-size:12px}.payment-option small{display:block;color:var(--muted);font-size:11px;line-height:1.6;margin-top:4px}
.payment-alert{padding:12px 14px;border-radius:10px;font-size:12px;margin-bottom:13px;background:#fff2df;color:#805b18}.payment-alert.success{background:#eaf8ef;color:#176342}.payment-actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:17px}.payment-button{border:0;border-radius:10px;padding:12px 17px;background:var(--green);color:white;font-size:12px;font-weight:800;text-decoration:none;cursor:pointer}.payment-secondary{background:#eef3ef;color:#315342}.payment-note{font-size:11px;line-height:1.7;color:var(--muted);margin-top:14px}
@media(max-width:560px){.payment-page{width:calc(100% - 22px);margin:20px auto 35px}.payment-heading h1{font-size:22px}.payment-order{align-items:flex-start;flex-direction:column}.payment-total{text-align:left}}
</style>
<main class="payment-page">
    <div class="payment-heading"><h1>Pembayaran Pesanan</h1><p>Pilih metode pembayaran untuk pesanan Medan UMKM Connect.</p></div>
    <?php if ($error): ?><div class="payment-alert"><?= e($error) ?></div><?php endif; ?>
    <?php if ($success): ?><div class="payment-alert success"><?= e($success) ?></div><?php endif; ?>
    <section class="payment-card">
        <div class="payment-order">
            <div><small>Nomor Pesanan</small><b><?= e($order['order_number']) ?></b></div>
            <div class="payment-total"><?= rupiah($order['total_amount']) ?></div>
        </div>
    </section>
    <section class="payment-card">
        <h2 style="font-size:15px;margin:0 0 5px">Pilih Metode Pembayaran</h2>
        <p style="font-size:11px;color:var(--muted);margin:0">Metode yang dipilih akan disimpan pada catatan transaksi.</p>
        <?php if ($order['payment_status'] === 'paid' || $transaction['payment_status'] === 'paid'): ?>
            <div class="payment-alert success" style="margin-top:15px">Pesanan ini sudah tercatat lunas.</div>
        <?php elseif ($order['status'] === 'cancelled'): ?>
            <div class="payment-alert" style="margin-top:15px">Pesanan ini telah dibatalkan.</div>
        <?php else: ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="order_number" value="<?= e($order['order_number']) ?>">
                <?php foreach ($allowedMethods as $value => $label): ?>
                    <label class="payment-option">
                        <input type="radio" name="payment_method" value="<?= e($value) ?>" required <?= $transaction['payment_method'] === $value ? 'checked' : '' ?>>
                        <span><b><?= e($label) ?></b>
                            <small><?= $value === 'bank_transfer_manual'
                                ? 'Pembayaran belum terhubung ke rekening atau payment gateway. Ikuti instruksi resmi admin sebelum melakukan transfer.'
                                : 'Pembayaran dilakukan kepada kurir/penjual saat pesanan diterima, sesuai konfirmasi penjual.' ?></small>
                        </span>
                    </label>
                <?php endforeach; ?>
                <div class="payment-actions"><button class="payment-button" type="submit">Simpan Metode Pembayaran</button><a class="payment-button payment-secondary" href="order-detail.php?id=<?= (int)$order['id'] ?>">Kembali ke Detail Pesanan</a></div>
            </form>
            <?php if ($transaction['payment_method'] === 'bank_transfer_manual' && $transaction['payment_status'] === 'pending'): ?>
                <div class="payment-alert success" style="margin-top:14px">
                    Setelah melakukan transfer melalui instruksi resmi admin, unggah bukti pembayaran agar dapat diperiksa.
                    <div style="margin-top:10px"><a class="payment-button" href="payment-proof.php?order=<?= urlencode($order['order_number']) ?>">Unggah Bukti Pembayaran</a></div>
                </div>
            <?php endif; ?>
        <?php endif; ?>
        <p class="payment-note"><b>Catatan:</b> Halaman ini baru menyimpan pilihan metode pembayaran. Sistem belum menerima uang, memverifikasi bukti transfer, atau terhubung ke payment gateway. Status pembayaran tidak akan berubah menjadi lunas secara otomatis.</p>
    </section>
</main>
<?php require __DIR__ . '/includes/footer.php'; ?>

