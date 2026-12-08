
<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

require_login();
$user = current_user();
if (($user['role'] ?? '') !== 'admin') {
    http_response_code(403);
    exit('Akses ditolak. Halaman ini khusus administrator.');
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (empty($_SESSION['admin_payment_csrf'])) {
    $_SESSION['admin_payment_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['admin_payment_csrf'];
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = (string)($_POST['csrf_token'] ?? '');
    $transactionId = filter_var($_POST['transaction_id'] ?? null, FILTER_VALIDATE_INT);
    $action = (string)($_POST['action'] ?? '');

    if (!hash_equals($csrf, $token)) {
        $error = 'Token keamanan tidak valid. Muat ulang halaman.';
    } elseif (!$transactionId || !in_array($action, ['mark_paid', 'mark_failed'], true)) {
        $error = 'Permintaan tidak valid.';
    } else {
        try {
            $pdo->beginTransaction();

            $lock = $pdo->prepare(
                "SELECT t.id, t.order_id, t.payment_method, t.payment_status, t.proof_file,
                        o.payment_status AS order_payment_status, o.status AS order_status
                 FROM transactions t
                 INNER JOIN orders o ON o.id = t.order_id
                 WHERE t.id = ?
                 FOR UPDATE"
            );
            $lock->execute([$transactionId]);
            $transaction = $lock->fetch(PDO::FETCH_ASSOC);

            if (!$transaction) {
                throw new RuntimeException('Transaksi tidak ditemukan.');
            }
            if ($transaction['payment_status'] !== 'pending' || $transaction['order_payment_status'] === 'paid') {
                throw new RuntimeException('Transaksi ini tidak lagi berstatus menunggu pembayaran.');
            }
            if ($transaction['order_status'] === 'cancelled') {
                throw new RuntimeException('Pesanan dibatalkan dan tidak dapat dikonfirmasi.');
            }

            if ($action === 'mark_paid') {
                if ($transaction['payment_method'] === 'bank_transfer_manual') {
                    if (empty($transaction['proof_file'])) {
                        throw new RuntimeException('Pembeli belum mengunggah bukti transfer.');
                    }
                    // Admin tetap wajib mencocokkan bukti dengan dana yang benar-benar diterima melalui kanal resmi.
                } elseif ($transaction['payment_method'] === 'cod') {
                    $delivery = $pdo->prepare(
                        "SELECT COUNT(*) AS total,
                                SUM(CASE WHEN status IN ('delivered','completed') THEN 1 ELSE 0 END) AS finished
                         FROM seller_orders WHERE order_id = ?"
                    );
                    $delivery->execute([(int)$transaction['order_id']]);
                    $deliveryState = $delivery->fetch(PDO::FETCH_ASSOC);
                    if (!$deliveryState || (int)$deliveryState['total'] === 0 || (int)$deliveryState['finished'] !== (int)$deliveryState['total']) {
                        throw new RuntimeException('Pembayaran COD hanya dapat dinyatakan lunas setelah seluruh pesanan UMKM berstatus terkirim atau selesai.');
                    }
                } else {
                    throw new RuntimeException('Metode pembayaran belum dikenali. Periksa transaksi terlebih dahulu.');
                }

                $updateTransaction = $pdo->prepare(
                    "UPDATE transactions SET payment_status = 'paid', paid_at = NOW()
                     WHERE id = ? AND payment_status = 'pending'"
                );
                $updateTransaction->execute([$transactionId]);
                if ($updateTransaction->rowCount() !== 1) {
                    throw new RuntimeException('Status transaksi berubah. Muat ulang halaman.');
                }
                $updateOrder = $pdo->prepare(
                    "UPDATE orders SET payment_status = 'paid'
                     WHERE id = ? AND payment_status <> 'paid'"
                );
                $updateOrder->execute([(int)$transaction['order_id']]);
                set_flash('Pembayaran berhasil dikonfirmasi sebagai lunas.');
            } else {
                $updateTransaction = $pdo->prepare(
                    "UPDATE transactions SET payment_status = 'failed'
                     WHERE id = ? AND payment_status = 'pending'"
                );
                $updateTransaction->execute([$transactionId]);
                if ($updateTransaction->rowCount() !== 1) {
                    throw new RuntimeException('Status transaksi berubah. Muat ulang halaman.');
                }
                $updateOrder = $pdo->prepare(
                    "UPDATE orders SET payment_status = 'failed'
                     WHERE id = ? AND payment_status <> 'paid'"
                );
                $updateOrder->execute([(int)$transaction['order_id']]);
                set_flash('Transaksi ditandai gagal.');
            }

            $pdo->commit();
            header('Location: payments.php');
            exit;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e instanceof PDOException
                ? 'Terjadi kesalahan database saat memperbarui pembayaran.'
                : $e->getMessage();
        }
    }
}

$filter = (string)($_GET['status'] ?? 'pending');
$validFilters = ['pending', 'paid', 'failed', 'all'];
if (!in_array($filter, $validFilters, true)) {
    $filter = 'pending';
}
$where = $filter === 'all' ? '' : 'WHERE t.payment_status = ?';
$sql = "SELECT t.id AS transaction_id, t.transaction_code, t.payment_method,
               t.amount, t.proof_file, t.payment_status AS transaction_status, t.created_at AS transaction_date,
               o.id AS order_id, o.order_number, o.status AS order_status,
               o.payment_status AS order_payment_status, u.name AS buyer_name,
               u.phone AS buyer_phone
        FROM transactions t
        INNER JOIN orders o ON o.id = t.order_id
        INNER JOIN users u ON u.id = o.user_id
        $where
        ORDER BY t.created_at DESC, t.id DESC";
$stmt = $pdo->prepare($sql);
$stmt->execute($filter === 'all' ? [] : [$filter]);
$transactions = $stmt->fetchAll(PDO::FETCH_ASSOC);

$counts = $pdo->query(
    "SELECT
        SUM(payment_status = 'pending') AS pending_count,
        SUM(payment_status = 'paid') AS paid_count,
        SUM(payment_status = 'failed') AS failed_count
     FROM transactions"
)->fetch(PDO::FETCH_ASSOC) ?: [];

$pageTitle = 'Konfirmasi Pembayaran';
require __DIR__ . '/../includes/header.php';
?>
<style>
.admin-payments{width:min(1120px,calc(100% - 32px));margin:28px auto 55px;color:var(--ink,#20352c)}
.ap-head{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;margin-bottom:20px}.ap-head h1{font:800 25px 'Plus Jakarta Sans',sans-serif;margin:0}.ap-head p{font-size:12px;color:var(--muted);margin:7px 0 0}
.ap-stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;margin-bottom:18px}.ap-stat,.ap-panel{background:#fff;border:1px solid var(--line);border-radius:15px;padding:16px}.ap-stat small{display:block;color:var(--muted);font-size:11px}.ap-stat strong{display:block;font-size:24px;margin-top:5px}
.ap-alert{padding:12px 14px;border-radius:10px;margin-bottom:14px;font-size:12px;background:#fff1ef;color:#a33}.ap-alert.success{background:#eaf8ef;color:#176342}.ap-note{background:#fff8e8;border:1px solid #f0dfb4;color:#73551d;border-radius:12px;padding:13px 15px;font-size:11px;line-height:1.7;margin-bottom:16px}
.ap-tabs{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px}.ap-tabs a{padding:9px 13px;border-radius:25px;background:#eef2ef;color:#385345;text-decoration:none;font-size:11px;font-weight:800}.ap-tabs a.active{background:var(--green,#087b58);color:#fff}
.ap-table-wrap{overflow-x:auto}.ap-table{width:100%;border-collapse:collapse;min-width:780px}.ap-table th,.ap-table td{text-align:left;padding:13px 10px;border-bottom:1px solid var(--line);vertical-align:top;font-size:11px}.ap-table th{color:var(--muted);font-size:10px;text-transform:uppercase;letter-spacing:.04em}.ap-table td strong{display:block;font-size:12px;margin-bottom:4px}.ap-muted{color:var(--muted)}.ap-status{display:inline-block;padding:5px 8px;border-radius:20px;background:#fff2d9;color:#805b18;font-size:10px;font-weight:800}.ap-status.paid{background:#e5f5eb;color:#176342}.ap-status.failed{background:#fff0ef;color:#a33}.ap-actions{display:flex;gap:6px;flex-wrap:wrap}.ap-actions form{margin:0}.ap-btn{border:0;border-radius:8px;padding:8px 10px;font-size:10px;font-weight:800;cursor:pointer}.ap-btn-paid{background:#087b58;color:#fff}.ap-btn-failed{background:#fff0ef;color:#a33}.ap-empty{text-align:center;padding:30px;color:var(--muted);font-size:12px}
@media(max-width:650px){.ap-head{display:block}.ap-head h1{font-size:21px}.ap-stats{gap:7px}.ap-stat{padding:12px}.ap-stat strong{font-size:20px}.ap-stat small{font-size:10px}}
</style>
<main class="admin-payments">
    <div class="ap-head"><div><h1>Konfirmasi Pembayaran</h1><p>Periksa transaksi pesanan dan perbarui status setelah verifikasi.</p></div><a class="btn white" href="dashboard.php">← Dashboard Admin</a></div>

    <?php if ($error): ?><div class="ap-alert"><?= e($error) ?></div><?php endif; ?>

    <section class="ap-stats">
        <div class="ap-stat"><small>Menunggu Pembayaran</small><strong><?= (int)($counts['pending_count'] ?? 0) ?></strong></div>
        <div class="ap-stat"><small>Pembayaran Lunas</small><strong><?= (int)($counts['paid_count'] ?? 0) ?></strong></div>
        <div class="ap-stat"><small>Transaksi Gagal</small><strong><?= (int)($counts['failed_count'] ?? 0) ?></strong></div>
    </section>

    <div class="ap-note"><b>Penting:</b> Untuk Transfer Bank, pembeli harus mengunggah bukti terlebih dahulu. Admin tetap wajib mencocokkan bukti dengan mutasi/rekening bank melalui kanal resmi sebelum menandai lunas. Untuk COD, sistem hanya mengizinkan pelunasan setelah seluruh pesanan UMKM berstatus terkirim atau selesai. Halaman ini tidak memproses uang secara otomatis.</div>

    <nav class="ap-tabs" aria-label="Filter transaksi">
        <?php foreach (['pending' => 'Menunggu', 'paid' => 'Lunas', 'failed' => 'Gagal', 'all' => 'Semua'] as $key => $label): ?>
            <a class="<?= $filter === $key ? 'active' : '' ?>" href="?status=<?= e($key) ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>

    <section class="ap-panel">
        <?php if (!$transactions): ?>
            <div class="ap-empty">Belum ada transaksi pada kategori ini.</div>
        <?php else: ?>
            <div class="ap-table-wrap"><table class="ap-table">
                <thead><tr><th>Pesanan / Pembeli</th><th>Metode</th><th>Jumlah</th><th>Bukti</th><th>Status</th><th>Tanggal</th><th>Tindakan</th></tr></thead>
                <tbody>
                <?php foreach ($transactions as $row): ?>
                    <?php
                    $methodLabels = [
                        'bank_transfer_manual' => 'Transfer Bank (manual)',
                        'cod' => 'Cash on Delivery (COD)',
                    ];
                    $statusClass = $row['transaction_status'] === 'paid' ? 'paid' : ($row['transaction_status'] === 'failed' ? 'failed' : '');
                    ?>
                    <tr>
                        <td><strong><?= e($row['order_number']) ?></strong><span class="ap-muted"><?= e($row['buyer_name']) ?><?= $row['buyer_phone'] ? ' · ' . e($row['buyer_phone']) : '' ?></span><br><span class="ap-muted">Kode: <?= e($row['transaction_code']) ?></span></td>
                        <td><?= e($methodLabels[$row['payment_method']] ?? ($row['payment_method'] ?: 'Belum dipilih')) ?></td>
                        <td><strong><?= rupiah($row['amount']) ?></strong></td>
                        <td><?php if (!empty($row['proof_file'])): ?><a href="payment-proof-file.php?id=<?= (int)$row['transaction_id'] ?>" target="_blank" rel="noopener">Lihat bukti</a><?php else: ?><span class="ap-muted">Belum ada</span><?php endif; ?></td>
                        <td><span class="ap-status <?= e($statusClass) ?>"><?= e(ucfirst($row['transaction_status'])) ?></span></td>
                        <td><?= e(date('d/m/Y H:i', strtotime($row['transaction_date']))) ?></td>
                        <td>
                            <?php if ($row['transaction_status'] === 'pending'): ?>
                                <div class="ap-actions">
                                    <form method="post" onsubmit="return confirm('Pastikan pembayaran benar-benar telah diterima atau COD telah selesai. Tandai transaksi ini lunas?')">
                                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                        <input type="hidden" name="transaction_id" value="<?= (int)$row['transaction_id'] ?>">
                                        <input type="hidden" name="action" value="mark_paid">
                                        <button class="ap-btn ap-btn-paid" type="submit">Konfirmasi Lunas</button>
                                    </form>
                                    <form method="post" onsubmit="return confirm('Tandai transaksi ini gagal?')">
                                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                        <input type="hidden" name="transaction_id" value="<?= (int)$row['transaction_id'] ?>">
                                        <input type="hidden" name="action" value="mark_failed">
                                        <button class="ap-btn ap-btn-failed" type="submit">Tandai Gagal</button>
                                    </form>
                                </div>
                            <?php else: ?>
                                <span class="ap-muted">Tidak ada tindakan</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </section>
</main>
<?php require __DIR__ . '/../includes/footer.php'; ?>

