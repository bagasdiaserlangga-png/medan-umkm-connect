
<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/functions.php';
require_login();

if (session_status() === PHP_SESSION_NONE) session_start();
$user = current_user();
$userId = (int)($user['id'] ?? 0);
if (($user['role'] ?? '') !== 'buyer') {
    http_response_code(403);
    exit('Halaman ini khusus pembeli.');
}

if (empty($_SESSION['payment_proof_csrf'])) {
    $_SESSION['payment_proof_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['payment_proof_csrf'];
$orderNumber = trim((string)($_GET['order'] ?? $_POST['order_number'] ?? ''));
if ($orderNumber === '' || mb_strlen($orderNumber) > 50) {
    header('Location: orders.php'); exit;
}

$stmt = $pdo->prepare(
    "SELECT o.id, o.order_number, o.total_amount, o.status AS order_status,
            o.payment_status AS order_payment_status,
            t.id AS transaction_id, t.transaction_code, t.payment_method,
            t.payment_status AS transaction_status, t.proof_file, t.proof_uploaded_at
     FROM orders o
     INNER JOIN transactions t ON t.order_id = o.id
     WHERE o.order_number = ? AND o.user_id = ?
     ORDER BY t.id DESC LIMIT 1"
);
$stmt->execute([$orderNumber, $userId]);
$payment = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$payment) { http_response_code(404); exit('Pesanan atau transaksi tidak ditemukan.'); }

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf_token'] ?? ''))) {
        $error = 'Sesi tidak valid. Muat ulang halaman.';
    } elseif ($payment['payment_method'] !== 'bank_transfer_manual') {
        $error = 'Unggah bukti hanya tersedia untuk metode Transfer Bank.';
    } elseif ($payment['transaction_status'] !== 'pending' || $payment['order_status'] === 'cancelled') {
        $error = 'Transaksi ini tidak dapat menerima bukti pembayaran baru.';
    } elseif (!isset($_FILES['proof']) || $_FILES['proof']['error'] !== UPLOAD_ERR_OK) {
        $error = 'Pilih file bukti pembayaran yang valid.';
    } elseif ((int)$_FILES['proof']['size'] > 3 * 1024 * 1024) {
        $error = 'Ukuran file maksimal 3 MB.';
    } else {
        $tmp = $_FILES['proof']['tmp_name'];
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($tmp);
        $allowed = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'application/pdf' => 'pdf',
        ];
        if (!is_uploaded_file($tmp) || !isset($allowed[$mime])) {
            $error = 'Format file harus JPG, PNG, WEBP, atau PDF.';
        } else {
            $directory = __DIR__ . '/uploads/payment-proofs';
            if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
                $error = 'Folder penyimpanan bukti pembayaran tidak dapat dibuat.';
            } else {
                $fileName = bin2hex(random_bytes(20)) . '.' . $allowed[$mime];
                $destination = $directory . '/' . $fileName;
                if (!move_uploaded_file($tmp, $destination)) {
                    $error = 'File gagal disimpan. Coba kembali.';
                } else {
                    try {
                        $pdo->beginTransaction();
                        $lock = $pdo->prepare(
                            "SELECT t.proof_file, t.payment_status, o.status AS order_status
                             FROM transactions t INNER JOIN orders o ON o.id=t.order_id
                             WHERE t.id=? AND o.user_id=? FOR UPDATE"
                        );
                        $lock->execute([(int)$payment['transaction_id'], $userId]);
                        $current = $lock->fetch(PDO::FETCH_ASSOC);
                        if (!$current || $current['payment_status'] !== 'pending' || $current['order_status'] === 'cancelled') {
                            throw new RuntimeException('Status transaksi telah berubah. Bukti tidak dapat diperbarui.');
                        }
                        $update = $pdo->prepare(
                            'UPDATE transactions SET proof_file=?, proof_uploaded_at=NOW() WHERE id=?'
                        );
                        $update->execute([$fileName, (int)$payment['transaction_id']]);
                        $pdo->commit();
                        if (!empty($current['proof_file'])) {
                            $oldPath = $directory . '/' . basename($current['proof_file']);
                            if (is_file($oldPath)) @unlink($oldPath);
                        }
                        set_flash('Bukti pembayaran berhasil diunggah. Admin akan memeriksanya.');
                        header('Location: order-detail.php?id=' . (int)$payment['id']); exit;
                    } catch (Throwable $e) {
                        if ($pdo->inTransaction()) $pdo->rollBack();
                        if (is_file($destination)) @unlink($destination);
                        $error = $e instanceof PDOException ? 'Terjadi kesalahan database saat menyimpan bukti.' : $e->getMessage();
                    }
                }
            }
        }
    }
}

$pageTitle = 'Unggah Bukti Pembayaran';
require __DIR__ . '/includes/header.php';
?>
<style>
.proof-page{width:min(680px,calc(100% - 30px));margin:28px auto 50px;color:var(--ink,#20352c)}
.proof-card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:20px;margin-bottom:14px}
.proof-card h1{font:800 23px 'Plus Jakarta Sans',sans-serif;margin:0 0 7px}.proof-muted{font-size:12px;color:var(--muted);line-height:1.7}
.proof-row{display:flex;justify-content:space-between;gap:12px;padding:9px 0;border-bottom:1px solid var(--line);font-size:12px}.proof-row:last-child{border:0}.proof-row strong{text-align:right;overflow-wrap:anywhere}
.proof-alert{padding:12px;border-radius:10px;background:#fff0ef;color:#a33;font-size:12px;margin-bottom:12px}
.proof-input{display:block;width:100%;padding:12px;border:1px solid var(--line);border-radius:10px;margin:12px 0;font-size:12px}
.proof-button{display:inline-block;border:0;border-radius:10px;background:var(--green,#087b58);color:#fff;padding:12px 16px;font-size:12px;font-weight:800;text-decoration:none;cursor:pointer}
.proof-link{font-size:12px;font-weight:800;color:var(--green)}
</style>
<main class="proof-page">
    <section class="proof-card">
        <h1>Unggah Bukti Pembayaran</h1>
        <p class="proof-muted">Unggah bukti transfer untuk pesanan berikut. Admin akan memeriksa bukti dan mencocokkannya dengan pembayaran yang diterima.</p>
        <div class="proof-row"><span>Nomor Pesanan</span><strong><?= e($payment['order_number']) ?></strong></div>
        <div class="proof-row"><span>Kode Transaksi</span><strong><?= e($payment['transaction_code']) ?></strong></div>
        <div class="proof-row"><span>Total Pembayaran</span><strong><?= rupiah($payment['total_amount']) ?></strong></div>
        <div class="proof-row"><span>Status Pembayaran</span><strong><?= e($payment['transaction_status']) ?></strong></div>
    </section>
    <?php if ($error): ?><div class="proof-alert"><?= e($error) ?></div><?php endif; ?>
    <section class="proof-card">
        <?php if ($payment['payment_method'] !== 'bank_transfer_manual'): ?>
            <p class="proof-muted">Pesanan ini tidak menggunakan metode Transfer Bank manual.</p>
        <?php elseif ($payment['transaction_status'] !== 'pending' || $payment['order_status'] === 'cancelled'): ?>
            <p class="proof-muted">Transaksi sudah tidak dapat menerima unggahan bukti baru.</p>
        <?php else: ?>
            <?php if (!empty($payment['proof_file'])): ?>
                <p class="proof-muted">Bukti sebelumnya sudah diunggah pada <?= e(date('d/m/Y H:i', strtotime($payment['proof_uploaded_at']))) ?>. Mengunggah file baru akan menggantikan bukti sebelumnya.</p>
            <?php endif; ?>
            <form method="post" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="order_number" value="<?= e($orderNumber) ?>">
                <label for="proof"><b>File bukti pembayaran</b></label>
                <input class="proof-input" type="file" id="proof" name="proof" accept=".jpg,.jpeg,.png,.webp,.pdf" required>
                <p class="proof-muted">Format JPG, PNG, WEBP, atau PDF. Maksimal 3 MB.</p>
                <button class="proof-button" type="submit">Kirim Bukti Pembayaran</button>
            </form>
        <?php endif; ?>
        <p style="margin-top:16px"><a class="proof-link" href="order-detail.php?id=<?= (int)$payment['id'] ?>">← Kembali ke Detail Pesanan</a></p>
    </section>
</main>
<?php require __DIR__ . '/includes/footer.php'; ?>

