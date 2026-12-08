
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

if (empty($_SESSION['buyer_reviews_csrf'])) {
    $_SESSION['buyer_reviews_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['buyer_reviews_csrf'];
$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Token keamanan tidak valid. Muat ulang halaman.');
    }

    $orderItemId = filter_var($_POST['order_item_id'] ?? null, FILTER_VALIDATE_INT);
    $rating = filter_var($_POST['rating'] ?? null, FILTER_VALIDATE_INT);
    $reviewText = trim((string)($_POST['review_text'] ?? ''));

    if (!$orderItemId || $orderItemId < 1) {
        $error = 'Item pesanan tidak valid.';
    } elseif (!$rating || $rating < 1 || $rating > 5) {
        $error = 'Pilih rating antara 1 sampai 5 bintang.';
    } elseif (mb_strlen($reviewText) > 500) {
        $error = 'Ulasan maksimal 500 karakter.';
    } else {
        try {
            $pdo->beginTransaction();

            $check = $pdo->prepare(
                "SELECT oi.id, oi.product_id, oi.product_name, so.status AS seller_status,
                        o.order_number
                 FROM order_items oi
                 INNER JOIN seller_orders so ON so.id = oi.seller_order_id
                 INNER JOIN orders o ON o.id = so.order_id
                 WHERE oi.id = ? AND o.user_id = ?
                 FOR UPDATE"
            );
            $check->execute([$orderItemId, $userId]);
            $item = $check->fetch(PDO::FETCH_ASSOC);

            if (!$item) {
                throw new RuntimeException('Item pesanan tidak ditemukan atau bukan milik akun Anda.');
            }
            if ($item['seller_status'] !== 'completed') {
                throw new RuntimeException('Ulasan hanya dapat diberikan setelah pesanan selesai dikonfirmasi.');
            }
            if (empty($item['product_id'])) {
                throw new RuntimeException('Produk sudah tidak tersedia sehingga tidak dapat diberi ulasan.');
            }

            $existing = $pdo->prepare('SELECT id FROM reviews WHERE order_item_id = ? LIMIT 1');
            $existing->execute([$orderItemId]);
            if ($existing->fetchColumn()) {
                throw new RuntimeException('Item pesanan ini sudah pernah diberi ulasan.');
            }

            $insert = $pdo->prepare(
                'INSERT INTO reviews (user_id, product_id, order_item_id, rating, review_text)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $insert->execute([
                $userId,
                (int)$item['product_id'],
                $orderItemId,
                $rating,
                $reviewText !== '' ? $reviewText : null
            ]);

            $aggregate = $pdo->prepare(
                "UPDATE products
                 SET rating = COALESCE((SELECT AVG(r.rating) FROM reviews r WHERE r.product_id = products.id), 5.0),
                     review_count = (SELECT COUNT(*) FROM reviews r WHERE r.product_id = products.id)
                 WHERE id = ?"
            );
            $aggregate->execute([(int)$item['product_id']]);

            $pdo->commit();
            $message = 'Terima kasih! Ulasan untuk produk ' . $item['product_name'] . ' berhasil disimpan.';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = $e instanceof RuntimeException
                ? $e->getMessage()
                : 'Terjadi kesalahan saat menyimpan ulasan.';
        }
    }
}

$list = $pdo->prepare(
    "SELECT oi.id AS order_item_id, oi.product_id, oi.product_name, oi.product_image,
            oi.price, oi.quantity, oi.subtotal, so.seller_name, so.status AS seller_status,
            o.order_number, o.created_at AS order_date,
            r.id AS review_id, r.rating AS review_rating, r.review_text, r.created_at AS review_date
     FROM order_items oi
     INNER JOIN seller_orders so ON so.id = oi.seller_order_id
     INNER JOIN orders o ON o.id = so.order_id
     LEFT JOIN reviews r ON r.order_item_id = oi.id
     WHERE o.user_id = ? AND so.status = 'completed'
     ORDER BY o.created_at DESC, oi.id DESC"
);
$list->execute([$userId]);
$items = $list->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Beri Ulasan & Rating';
require __DIR__ . '/includes/header.php';
?>
<style>
.review-page{width:min(760px,calc(100% - 24px));margin:16px auto 34px;color:var(--ink,#17251e)}
.review-top{display:flex;align-items:center;gap:12px;margin:0 0 16px}
.review-top a{width:38px;height:38px;display:grid;place-items:center;border-radius:50%;background:#fff;color:#173c2d;text-decoration:none;font-size:23px}
.review-top h1{font-size:21px;margin:0;font-weight:800}
.review-card{background:#fff;border:1px solid #edf0f4;border-radius:18px;padding:17px;margin:14px 0;box-shadow:0 4px 15px #172b1b08}
.review-bonus{background:linear-gradient(110deg,#fff0d9,#ffe0bd);border-radius:15px;padding:16px;display:flex;gap:13px;align-items:center;color:#65441f}
.review-bonus-icon{width:42px;height:42px;display:grid;place-items:center;border-radius:50%;background:#f8dfb7;font-size:22px}
.review-bonus b{display:block;font-size:15px}
.review-bonus small{display:block;font-size:11px;line-height:1.5;margin-top:3px}
.review-product{display:flex;gap:13px;align-items:center}
.review-product img,.review-product-placeholder{width:82px;height:82px;flex:0 0 82px;object-fit:cover;border-radius:12px;background:#eff4f0}
.review-product-placeholder{display:grid;place-items:center;font-size:27px}
.review-product h2{font-size:14px;margin:5px 0}
.review-product p{font-size:11px;color:#748078;margin:4px 0;line-height:1.5}
.review-status{display:inline-flex;padding:5px 9px;border-radius:30px;background:#dff8ec;color:#08734f;font-size:10px;font-weight:800}
.review-caption{text-align:center;font-size:11px;letter-spacing:.04em;color:#6c786f;margin:2px 0 12px}
.rating-stars{display:flex;justify-content:center;gap:8px;margin:8px 0 13px}
.rating-stars label{font-size:34px;line-height:1;color:#e7b45c;cursor:pointer}
.rating-stars input{position:absolute;opacity:0;pointer-events:none}
.rating-stars label:has(input:checked)~label{color:#d6dce0}
.rating-summary{text-align:center;padding:10px 12px;background:#fff3df;border-radius:30px;color:#805523;font-size:12px;font-weight:700}
.review-section-title{display:flex;justify-content:space-between;align-items:center;gap:8px;margin:0 0 13px}
.review-section-title h2{font-size:16px;margin:0}
.review-section-title small{font-size:10px;color:#08734f}
.review-textarea{width:100%;min-height:130px;resize:vertical;border:1px solid #e6eaf0;border-radius:14px;background:#f7f7fd;padding:13px;font:inherit;font-size:12px;line-height:1.7;outline:none}
.review-textarea:focus{border-color:#0b805d}
.review-helper{font-size:11px;color:#08734f;margin-top:10px;line-height:1.5}
.review-submit,.review-secondary{display:flex;align-items:center;justify-content:center;width:100%;min-height:48px;border-radius:13px;text-decoration:none;font:inherit;font-size:13px;font-weight:800}
.review-submit{border:0;background:#087b58;color:#fff;cursor:pointer;margin-top:15px}
.review-secondary{background:#eef0ff;color:#253348;margin-top:9px}
.review-alert{padding:12px 14px;border-radius:12px;margin:12px 0;font-size:12px;line-height:1.5}
.review-alert.success{background:#e3f7eb;color:#176342}
.review-alert.error{background:#fff0ef;color:#a33}
.review-done{border-top:1px solid #edf0f4;margin-top:14px;padding-top:13px;font-size:12px;line-height:1.6}
.review-done .stars{color:#d89b22;font-size:18px}
.review-empty{text-align:center;padding:28px 18px;color:#748078}
.review-empty b{display:block;color:#20352a;margin-bottom:6px}
@media(max-width:480px){.review-page{width:calc(100% - 22px);margin-top:12px}.review-card{padding:15px}.review-top h1{font-size:19px}}
</style>

<main class="review-page">
    <div class="review-top">
        <a href="buyer-orders.php" aria-label="Kembali ke pesanan">‹</a>
        <h1>Beri Ulasan &amp; Rating</h1>
    </div>

    <div class="review-bonus">
        <div class="review-bonus-icon">ⓢ</div>
        <div>
            <b>Bagikan Pengalaman Belanja Anda</b>
            <small>Ulasan Anda membantu pelaku UMKM meningkatkan kualitas produk dan pelayanan.</small>
        </div>
    </div>

    <?php if ($message): ?><div class="review-alert success"><?= e($message) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="review-alert error"><?= e($error) ?></div><?php endif; ?>

    <?php if (!$items): ?>
        <section class="review-card review-empty">
            <b>Belum ada pesanan yang dapat diulas</b>
            Pesanan akan tersedia di sini setelah statusnya selesai.
            <a class="review-secondary" href="buyer-orders.php">Lihat Pesanan Saya</a>
        </section>
    <?php else: ?>
        <?php foreach ($items as $item): ?>
            <section class="review-card">
                <div class="review-product">
                    <?php if (!empty($item['product_image'])): ?>
                        <img src="/medan_umkm_connect/uploads/<?= e($item['product_image']) ?>" alt="<?= e($item['product_name']) ?>">
                    <?php else: ?>
                        <div class="review-product-placeholder">📦</div>
                    <?php endif; ?>
                    <div style="min-width:0;flex:1">
                        <span class="review-status">✓ Produk diterima · Pesanan selesai</span>
                        <h2><?= e($item['product_name']) ?></h2>
                        <p><?= e($item['seller_name']) ?> · #<?= e($item['order_number']) ?></p>
                        <p><?= (int)$item['quantity'] ?> item · <?= rupiah($item['price']) ?></p>
                    </div>
                </div>

                <?php if ($item['review_id']): ?>
                    <div class="review-done">
                        <b>Ulasan Anda sudah dikirim</b>
                        <div class="stars"><?= str_repeat('★',(int)$item['review_rating']) ?><?= str_repeat('☆',5-(int)$item['review_rating']) ?></div>
                        <?php if (!empty($item['review_text'])): ?><p><?= nl2br(e($item['review_text'])) ?></p><?php endif; ?>
                        <small>Diulas pada <?= e(date('d M Y H:i',strtotime($item['review_date']))) ?></small>
                    </div>
                <?php elseif (empty($item['product_id'])): ?>
                    <div class="review-done">Produk sudah tidak tersedia sehingga tidak dapat diberi ulasan.</div>
                <?php else: ?>
                    <form method="post" class="review-form">
                        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                        <input type="hidden" name="order_item_id" value="<?= (int)$item['order_item_id'] ?>">

                        <div class="review-card" style="margin:16px 0 0;background:#fbfbfe;box-shadow:none">
                            <div class="review-caption">PENILAIAN KESELURUHAN</div>
                            <div class="rating-stars" role="radiogroup" aria-label="Pilih rating">
                                <?php for ($star=5; $star>=1; $star--): ?>
                                    <label title="<?= $star ?> bintang">
                                        <input type="radio" name="rating" value="<?= $star ?>" required>
                                        ★
                                    </label>
                                <?php endfor; ?>
                            </div>
                            <div class="rating-summary" data-rating-summary>Pilih bintang sesuai pengalaman Anda</div>
                        </div>

                        <div class="review-card" style="margin:14px 0 0;background:#fbfbfe;box-shadow:none">
                            <div class="review-section-title">
                                <h2>Ulasan Tertulis Anda</h2>
                                <small><span data-char-count>0</span> / 500 karakter</small>
                            </div>
                            <textarea class="review-textarea" name="review_text" maxlength="500" placeholder="Ceritakan pengalaman Anda tentang produk dan pelayanan UMKM ini..."></textarea>
                            <div class="review-helper">♡ Ulasan yang jujur dan sopan membantu UMKM lokal berkembang.</div>
                        </div>

                        <button class="review-submit" type="submit">▧ &nbsp; Kirim Ulasan &amp; Rating Sekarang</button>
                    </form>
                <?php endif; ?>
            </section>
        <?php endforeach; ?>
    <?php endif; ?>

    <a class="review-secondary" href="buyer-orders.php">Kembali ke Pesanan Saya</a>
</main>

<script>
document.querySelectorAll('.review-form').forEach(function(form){
    const count=form.querySelector('[data-char-count]');
    const area=form.querySelector('textarea');
    const summary=form.querySelector('[data-rating-summary]');
    const labels={1:'Kurang memuaskan',2:'Cukup memuaskan',3:'Memuaskan',4:'Sangat memuaskan',5:'Luar biasa! Terima kasih atas penilaian Anda'};
    area.addEventListener('input',()=>count.textContent=area.value.length);
    form.querySelectorAll('input[name="rating"]').forEach(input=>{
        input.addEventListener('change',()=>summary.textContent=labels[input.value]+' · '+input.value+'/5 bintang');
    });
});
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>

