

<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/campaigns.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (empty($_SESSION['cart_csrf'])) {
    $_SESSION['cart_csrf'] = bin2hex(random_bytes(32));
}
$cartCsrf = $_SESSION['cart_csrf'];

/*
|--------------------------------------------------------------------------
| AMBIL ID PRODUK
|--------------------------------------------------------------------------
*/

$productId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$productId || $productId < 1) {
    http_response_code(404);
    exit('Produk tidak ditemukan.');
}

/*
|--------------------------------------------------------------------------
| AMBIL DATA PRODUK DAN UMKM
|--------------------------------------------------------------------------
*/

$sellerColumns = $pdo->query("SHOW COLUMNS FROM sellers")->fetchAll(PDO::FETCH_COLUMN, 0);
$latColumn = null;
$lngColumn = null;

foreach (['latitude', 'lat'] as $candidate) {
    if (in_array($candidate, $sellerColumns, true)) {
        $latColumn = $candidate;
        break;
    }
}
foreach (['longitude', 'lng', 'lon', 'long'] as $candidate) {
    if (in_array($candidate, $sellerColumns, true)) {
        $lngColumn = $candidate;
        break;
    }
}

$latitudeSelect = $latColumn
    ? 's.`' . $latColumn . '` AS seller_latitude'
    : 'NULL AS seller_latitude';
$longitudeSelect = $lngColumn
    ? 's.`' . $lngColumn . '` AS seller_longitude'
    : 'NULL AS seller_longitude';

$stmt = $pdo->prepare("
    SELECT
        p.*,
        s.business_name,
        s.city,
        s.address,
        s.district,
        s.kelurahan,
        s.whatsapp,
        {$latitudeSelect},
        {$longitudeSelect}
    FROM products p
    JOIN sellers s ON s.id = p.seller_id
    WHERE p.id = ?
      AND p.status = 'active'
    LIMIT 1
");

$stmt->execute([$productId]);
$product = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$product) {
    http_response_code(404);
    exit('Produk tidak ditemukan atau sudah tidak tersedia.');
}

$offer = muc_campaign_offer($pdo, (int)$product['id'], (float)$product['price']);
$product['final_price'] = $offer['final_price'];
$product['campaign_title'] = $offer['title'];
$product['discount_amount'] = $offer['discount_amount'];

/*
|--------------------------------------------------------------------------
| AMBIL ULASAN PRODUK
|--------------------------------------------------------------------------
*/

$reviewStmt = $pdo->prepare("
    SELECT
        r.rating,
        r.review_text,
        r.created_at,
        u.name AS reviewer_name
    FROM reviews r
    JOIN users u ON u.id = r.user_id
    WHERE r.product_id = ?
    ORDER BY r.created_at DESC
    LIMIT 10
");

$reviewStmt->execute([$productId]);
$reviews = $reviewStmt->fetchAll(PDO::FETCH_ASSOC);

$reviewSummaryStmt = $pdo->prepare("
    SELECT COUNT(*) AS total_reviews, AVG(rating) AS average_rating
    FROM reviews
    WHERE product_id = ?
");
$reviewSummaryStmt->execute([$productId]);
$reviewSummary = $reviewSummaryStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$totalReviews = (int)($reviewSummary['total_reviews'] ?? 0);
$averageRating = $totalReviews > 0
    ? (float)$reviewSummary['average_rating']
    : 0.0;

$hasSellerCoordinates =
    $product['seller_latitude'] !== null &&
    $product['seller_longitude'] !== null &&
    is_numeric($product['seller_latitude']) &&
    is_numeric($product['seller_longitude']) &&
    (float)$product['seller_latitude'] >= -90 &&
    (float)$product['seller_latitude'] <= 90 &&
    (float)$product['seller_longitude'] >= -180 &&
    (float)$product['seller_longitude'] <= 180;

/*
|--------------------------------------------------------------------------
| PRODUK LAIN DARI UMKM YANG SAMA
|--------------------------------------------------------------------------
*/

$relatedStmt = $pdo->prepare("
    SELECT id, name, image, price, rating
    FROM products
    WHERE seller_id = ?
      AND id <> ?
      AND status = 'active'
    ORDER BY is_featured DESC, created_at DESC
    LIMIT 4
");

$relatedStmt->execute([
    $product['seller_id'],
    $productId
]);

$relatedProducts = $relatedStmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| FORMAT NOMOR WHATSAPP
|--------------------------------------------------------------------------
*/

$whatsapp = preg_replace(
    '/\D/',
    '',
    $product['whatsapp'] ?? ''
);

if (substr($whatsapp, 0, 1) === '0') {
    $whatsapp = '62' . substr($whatsapp, 1);
}

$whatsappMessage = 'Halo, saya tertarik dengan produk '
    . $product['name']
    . '. Apakah produk ini masih tersedia?';

$whatsappUrl = $whatsapp !== ''
    ? 'https://wa.me/' . $whatsapp . '?text=' . urlencode($whatsappMessage)
    : '';

$pageTitle = $product['name'];

require __DIR__ . '/includes/header.php';
?>

<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">

<style>
/* =====================================================
   PRODUCT DETAIL - MEDAN UMKM CONNECT
===================================================== */

.detail-page {
    width: min(1120px, calc(100% - 32px));
    margin: 28px auto 50px;
}

.detail-layout {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
    gap: 28px;
    align-items: start;
}

.detail-gallery {
    position: relative;
    overflow: hidden;
    border-radius: 20px;
    background: #f0f5f1;
    border: 1px solid #e5ece7;
    min-height: 360px;
}

.detail-gallery img {
    width: 100%;
    height: 420px;
    object-fit: cover;
    display: block;
}

.detail-placeholder {
    min-height: 420px;
    display: grid;
    place-items: center;
    font-size: 90px;
    font-weight: 800;
    color: #16815a;
    background: linear-gradient(135deg, #e1f3e9, #f3f7f3);
}

.detail-badge {
    position: absolute;
    top: 16px;
    left: 16px;
    padding: 8px 13px;
    border-radius: 30px;
    background: #e3f6e9;
    color: #16734c;
    font-size: 11px;
    font-weight: 800;
}

.detail-info {
    padding: 5px 0;
}

.detail-category {
    display: inline-block;
    padding: 7px 12px;
    background: #edf7f1;
    color: #16815a;
    border-radius: 30px;
    font-size: 11px;
    font-weight: 800;
    margin-bottom: 13px;
}

.detail-info h1 {
    font-size: clamp(25px, 4vw, 34px);
    line-height: 1.25;
    margin: 0 0 12px;
    color: var(--ink, #24372d);
}

.detail-rating {
    display: flex;
    align-items: center;
    gap: 7px;
    color: #d89b22;
    font-size: 13px;
    margin-bottom: 20px;
}

.detail-rating span {
    color: #89938d;
}

.detail-price {
    padding: 18px;
    background: #f1f8f3;
    border: 1px solid #e1eee5;
    border-radius: 15px;
    margin-bottom: 20px;
}

.detail-price strong {
    display: block;
    color: #14794f;
    font-size: 28px;
    font-weight: 850;
}

.detail-price del {
    display: block;
    margin-top: 5px;
    color: #929b95;
    font-size: 13px;
}

.detail-description {
    margin-bottom: 22px;
}

.detail-description h3,
.detail-seller h3,
.detail-reviews h2,
.related-section h2 {
    font-size: 16px;
    margin: 0 0 10px;
    color: var(--ink, #24372d);
}

.detail-description p {
    color: #6f7d74;
    font-size: 13px;
    line-height: 1.8;
    white-space: pre-line;
}

.detail-seller {
    padding: 17px;
    border: 1px solid #e5ece7;
    border-radius: 15px;
    margin-bottom: 20px;
}

.detail-seller-name {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-bottom: 12px;
}

.detail-seller-icon {
    width: 43px;
    height: 43px;
    display: grid;
    place-items: center;
    border-radius: 13px;
    background: #e5f5eb;
    color: #14794f;
    font-weight: 800;
    font-size: 18px;
}

.detail-seller-name strong {
    display: block;
    font-size: 13px;
}

.detail-seller-name small {
    color: #829087;
    font-size: 11px;
}

.detail-seller p {
    margin: 5px 0;
    color: #758279;
    font-size: 12px;
    line-height: 1.6;
}

.detail-actions {
    display: grid;
    grid-template-columns: 1fr;
    gap: 10px;
}

.detail-actions a {
    display: flex;
    justify-content: center;
    align-items: center;
    min-height: 47px;
    padding: 12px 16px;
    border-radius: 12px;
    text-decoration: none;
    font-size: 13px;
    font-weight: 800;
}

.detail-wa {
    background: #168653;
    color: white;
}

.detail-back {
    background: #edf4ef;
    color: #26734f;
}

.detail-reviews,
.related-section {
    margin-top: 38px;
}

.detail-review-list {
    display: grid;
    gap: 12px;
}

.detail-review {
    padding: 16px;
    border: 1px solid #e6ece8;
    border-radius: 14px;
    background: #fff;
}

.detail-review-top {
    display: flex;
    justify-content: space-between;
    gap: 10px;
    margin-bottom: 8px;
}

.detail-review-top strong {
    font-size: 13px;
}

.detail-review-top span {
    color: #d89b22;
    font-size: 12px;
}

.detail-review p {
    color: #738078;
    font-size: 12px;
    line-height: 1.7;
    margin: 0;
    white-space: pre-line;
}

.detail-review small {
    display: block;
    margin-top: 10px;
    color: #9aa39d;
    font-size: 10px;
}

.detail-empty {
    padding: 20px;
    background: #f7faf8;
    border-radius: 13px;
    color: #829087;
    font-size: 12px;
    text-align: center;
}

.related-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 14px;
}

.related-card {
    overflow: hidden;
    border: 1px solid #e7ece8;
    border-radius: 14px;
    text-decoration: none;
    color: inherit;
    background: #fff;
}

.related-card img,
.related-placeholder {
    display: block;
    width: 100%;
    height: 145px;
    object-fit: cover;
    background: #edf5ef;
}

.related-placeholder {
    display: grid;
    place-items: center;
    color: #16815a;
    font-size: 35px;
    font-weight: 800;
}

.related-card-info {
    padding: 12px;
}

.related-card-info strong {
    display: block;
    font-size: 12px;
    margin-bottom: 7px;
}

.related-card-info span {
    color: #16815a;
    font-size: 12px;
    font-weight: 800;
}


/* =====================================================
   DETAIL PAGE ENHANCEMENTS
===================================================== */
.detail-page { max-width: 1180px; }
.detail-layout {
    gap: 34px;
    padding: 22px;
    background: #fff;
    border: 1px solid #e8eee9;
    border-radius: 24px;
    box-shadow: 0 12px 34px rgba(24,59,46,.06);
}
.detail-gallery { min-height: 400px; border-radius: 18px; }
.detail-gallery img { height: 480px; object-fit: contain; background: #f4f8f5; }
.detail-placeholder { min-height: 480px; }
.detail-info h1 { letter-spacing: -.5px; }
.detail-price { padding: 20px; }
.detail-description p { font-size: 14px; color: #596b60; }
.detail-seller { background: #fbfdfb; }
.detail-actions {
    grid-template-columns: 1fr 1fr;
    gap: 12px;
    margin-top: 16px;
}
.detail-actions form { margin: 0; min-width: 0; }
.detail-action-button {
    width: 100%;
    min-height: 50px;
    display: flex;
    justify-content: center;
    align-items: center;
    gap: 8px;
    padding: 12px 14px;
    border: 0;
    border-radius: 13px;
    cursor: pointer;
    font: inherit;
    font-size: 13px;
    font-weight: 800;
    transition: transform .18s ease, box-shadow .18s ease;
}
.detail-action-button:hover { transform: translateY(-2px); box-shadow: 0 8px 18px #087b5824; }
.detail-action-cart { background: #eaf5ef; color: #087b58; border: 1px solid #cfe7d8; }
.detail-action-buy { background: linear-gradient(110deg,#087b58,#07966b); color: #fff; }
.detail-map-section, .detail-reviews, .related-section {
    padding: 22px;
    border: 1px solid #e8eee9;
    border-radius: 20px;
    background: #fff;
    box-shadow: 0 8px 24px rgba(24,59,46,.04);
}
.detail-map-section { margin-top: 28px; }
.detail-section-heading { display:flex; justify-content:space-between; align-items:flex-end; gap:12px; margin-bottom:14px; }
.detail-section-heading h2 { margin:0; font-size:19px; }
.detail-section-heading p { margin:5px 0 0; color:#829087; font-size:12px; }
.detail-map-meta { display:flex; flex-wrap:wrap; gap:8px; margin:12px 0; }
.detail-map-meta span { padding:8px 11px; border-radius:10px; background:#f1f7f3; color:#426052; font-size:11px; }
#product-seller-map { width:100%; height:340px; border-radius:15px; background:#eaf1ed; z-index:1; }
.detail-map-note { margin-top:10px; color:#7c8a81; font-size:11px; line-height:1.6; }
.detail-directions { display:inline-flex; margin-top:12px; padding:10px 13px; border-radius:10px; background:#087b58; color:#fff; text-decoration:none; font-size:11px; font-weight:800; }
.detail-review-summary { display:flex; align-items:center; gap:18px; padding:16px; margin-bottom:16px; border-radius:14px; background:#f5faf6; }
.detail-review-score { font-size:34px; font-weight:900; color:#087b58; line-height:1; }
.detail-review-summary small { color:#829087; font-size:11px; }
.detail-review-stars { color:#d89b22; letter-spacing:2px; font-size:14px; }
.detail-review-list { grid-template-columns:repeat(2,minmax(0,1fr)); }
.detail-review { background:#fcfdfc; }
.detail-empty { border:1px dashed #dce8df; }
@media(max-width:760px) {
    .detail-page { width:calc(100% - 22px); }
    .detail-layout { padding:13px; gap:17px; border-radius:17px; }
    .detail-gallery, .detail-gallery img, .detail-placeholder { min-height:280px; height:280px; }
    .detail-actions { grid-template-columns:1fr 1fr; gap:8px; }
    .detail-action-button { min-height:46px; padding:10px 6px; font-size:11px; }
    .detail-map-section, .detail-reviews, .related-section { padding:14px; border-radius:16px; }
    #product-seller-map { height:290px; }
    .detail-review-list { grid-template-columns:1fr; }
    .detail-section-heading h2 { font-size:16px; }
}

@media (max-width: 760px) {
    .detail-page {
        width: calc(100% - 24px);
        margin-top: 18px;
    }

    .detail-layout {
        grid-template-columns: 1fr;
        gap: 20px;
    }

    .detail-gallery img,
    .detail-placeholder {
        height: 300px;
        min-height: 300px;
    }

    .related-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}
</style>

<main class="detail-page">

    <section class="detail-layout">

        <div class="detail-gallery">

            <?php if (!empty($product['badge'])): ?>
                <span class="detail-badge">
                    <?= e($product['badge']) ?>
                </span>
            <?php endif; ?>

            <?php if (!empty($product['image'])): ?>

                <img
                    src="/medan_umkm_connect/uploads/<?= e($product['image']) ?>"
                    alt="<?= e($product['name']) ?>"
                >

            <?php else: ?>

                <div class="detail-placeholder">
                    <?= e(strtoupper(substr($product['name'], 0, 1))) ?>
                </div>

            <?php endif; ?>

        </div>

        <div class="detail-info">

            <span class="detail-category">
                <?= e($product['category'] ?? 'Produk UMKM') ?>
            </span>

            <h1><?= e($product['name']) ?></h1>

            <div class="detail-rating">
                ★ <?= number_format($averageRating, 1) ?>
                <span>(<?= $totalReviews ?> ulasan pembeli)</span>
            </div>

            <div class="detail-price">

                <strong>
                    <?= rupiah($product['final_price']) ?>
                </strong>

                <?php if ($product['discount_amount'] > 0): ?><del><?= rupiah($product['price']) ?></del><small> Promo kampanye: <?= e($product['campaign_title']) ?></small><?php elseif (!empty($product['old_price'])): ?><del><?= rupiah($product['old_price']) ?></del><?php endif; ?>

            </div>

            <div class="detail-description">

                <h3>Deskripsi Produk</h3>

                <p><?=
                    !empty($product['description'])
                        ? e($product['description'])
                        : 'Belum ada deskripsi untuk produk ini.'
                ?></p>

            </div>

            <div class="detail-seller">

                <h3>Informasi Pelaku UMKM</h3>

                <div class="detail-seller-name">

                    <div class="detail-seller-icon">
                        <?= e(strtoupper(substr($product['business_name'], 0, 1))) ?>
                    </div>

                    <div>
                        <a href="/medan_umkm_connect/seller-profile.php?id=<?= (int)$product['seller_id'] ?>" style="color:inherit;text-decoration:none"><strong><?= e($product['business_name']) ?> ↗</strong></a>
                        <small>Pelaku UMKM Medan</small>
                    </div>

                </div>

                <p>
                    📍 <?= e($product['city'] ?: 'Kota Medan') ?>
                </p>

                <?php if (!empty($product['address'])): ?>
                    <p>Alamat: <?= e($product['address']) ?></p>
                <?php endif; ?>

                <?php if (!empty($product['district'])): ?>
                    <p>Kecamatan: <?= e($product['district']) ?></p>
                <?php endif; ?>

                <?php if (!empty($product['kelurahan'])): ?>
                    <p>Kelurahan: <?= e($product['kelurahan']) ?></p>
                <?php endif; ?>

            </div>

            <div class="detail-actions">
                <form method="post" action="/medan_umkm_connect/cart.php">
                    <input type="hidden" name="csrf_token" value="<?= e($cartCsrf) ?>">
                    <input type="hidden" name="action" value="add">
                    <input type="hidden" name="product_id" value="<?= (int)$product['id'] ?>">
                    <button type="submit" class="detail-action-button detail-action-cart">
                        🛒 Tambah ke Keranjang
                    </button>
                </form>

                <form method="post" action="/medan_umkm_connect/checkout.php">
                    <input type="hidden" name="csrf_token" value="<?= e($cartCsrf) ?>">
                    <input type="hidden" name="product_id" value="<?= (int)$product['id'] ?>">
                    <button type="submit" class="detail-action-button detail-action-buy">
                        ⚡ Beli Sekarang
                    </button>
                </form>
            </div>

        </div>

    </section>


    <section class="detail-map-section">
        <div class="detail-section-heading">
            <div>
                <h2>Lokasi UMKM</h2>
                <p>Lokasi usaha penjual produk ini di Kota Medan</p>
            </div>
        </div>

        <div class="detail-map-meta">
            <span>🏪 <?= e($product['business_name']) ?></span>
            <span>📍 <?= e($product['city'] ?: 'Kota Medan') ?></span>
            <?php if (!empty($product['district'])): ?>
                <span>Kecamatan <?= e($product['district']) ?></span>
            <?php endif; ?>
            <?php if (!empty($product['kelurahan'])): ?>
                <span>Kelurahan <?= e($product['kelurahan']) ?></span>
            <?php endif; ?>
        </div>

        <?php if (!empty($product['address'])): ?>
            <p style="font-size:12px;color:#68776e;line-height:1.7;margin:0 0 12px">
                <strong>Alamat:</strong> <?= e($product['address']) ?>
            </p>
        <?php endif; ?>

        <div id="product-seller-map" role="application" aria-label="Peta lokasi UMKM"></div>

        <?php if ($hasSellerCoordinates): ?>
            <div class="detail-map-note">Pin menunjukkan koordinat lokasi yang tersimpan pada profil UMKM.</div>
        <?php else: ?>
            <div class="detail-map-note">Koordinat lokasi toko belum tersedia. Peta menampilkan wilayah Kota Medan sebagai referensi dan tidak membuat pin toko perkiraan.</div>
        <?php endif; ?>

        <?php
        $directionsQuery = trim(
            ($product['address'] ?? '') . ' ' .
            ($product['district'] ?? '') . ' ' .
            ($product['kelurahan'] ?? '') . ' ' .
            ($product['city'] ?? 'Medan')
        );
        ?>
        <?php if ($directionsQuery !== ''): ?>
            <a class="detail-directions"
               href="https://www.google.com/maps/search/?api=1&amp;query=<?= urlencode($directionsQuery) ?>"
               target="_blank" rel="noopener noreferrer">Buka petunjuk arah ↗</a>
        <?php endif; ?>
    </section>

    <section class="detail-reviews">

        <div class="detail-section-heading">
            <div>
                <h2>Ulasan Pembeli</h2>
                <p>Penilaian dan komentar dari pembeli produk ini</p>
            </div>
        </div>

        <div class="detail-review-summary">
            <div class="detail-review-score"><?= number_format($averageRating, 1) ?></div>
            <div>
                <div class="detail-review-stars"><?= str_repeat('★', max(0, min(5, (int)round($averageRating)))) ?></div>
                <small><?= $totalReviews ?> ulasan tercatat di sistem</small>
            </div>
        </div>

        <?php if (!$reviews): ?>

            <div class="detail-empty">
                Belum ada ulasan untuk produk ini.
            </div>

        <?php else: ?>

            <div class="detail-review-list">

                <?php foreach ($reviews as $review): ?>

                    <article class="detail-review">

                        <div class="detail-review-top">

                            <strong>
                                <?= e($review['reviewer_name']) ?>
                            </strong>

                            <span>
                                <?= str_repeat('★', max(0, min(5, (int)$review['rating']))) ?>
                            </span>

                        </div>

                        <p>
                            <?= e($review['review_text'] ?? '') ?>
                        </p>

                        <small>
                            <?= date('d M Y', strtotime($review['created_at'])) ?>
                        </small>

                    </article>

                <?php endforeach; ?>

            </div>

        <?php endif; ?>

    </section>

    <?php if ($relatedProducts): ?>

        <section class="related-section">

            <h2>Produk Lain dari UMKM Ini</h2>

            <div class="related-grid">

                <?php foreach ($relatedProducts as $related): ?>

                    <a
                        class="related-card"
                        href="product-detail.php?id=<?= (int)$related['id'] ?>"
                    >

                        <?php if (!empty($related['image'])): ?>

                            <img
                                src="/medan_umkm_connect/uploads/<?= e($related['image']) ?>"
                                alt="<?= e($related['name']) ?>"
                            >

                        <?php else: ?>

                            <div class="related-placeholder">
                                <?= e(strtoupper(substr($related['name'], 0, 1))) ?>
                            </div>

                        <?php endif; ?>

                        <div class="related-card-info">

                            <strong><?= e($related['name']) ?></strong>

                            <span><?= rupiah($related['price']) ?></span>

                        </div>

                    </a>

                <?php endforeach; ?>

            </div>

        </section>

    <?php endif; ?>

</main>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
(function () {
    const mapElement = document.getElementById('product-seller-map');
    if (!mapElement) return;

    if (typeof L === 'undefined') {
        mapElement.textContent = 'Peta tidak dapat dimuat. Periksa koneksi internet.';
        return;
    }

    const hasCoordinates = <?= $hasSellerCoordinates ? 'true' : 'false' ?>;
    const sellerPoint = hasCoordinates
        ? [<?= $hasSellerCoordinates ? json_encode((float)$product['seller_latitude']) : '0' ?>,
           <?= $hasSellerCoordinates ? json_encode((float)$product['seller_longitude']) : '0' ?>]
        : [3.5952, 98.6722];

    const map = L.map(mapElement, {scrollWheelZoom: false}).setView(
        sellerPoint,
        hasCoordinates ? 16 : 12
    );

    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; OpenStreetMap'
    }).addTo(map);

    if (hasCoordinates) {
        L.marker(sellerPoint).addTo(map).bindPopup(
            '<strong><?= e(addslashes($product['business_name'])) ?></strong><br>' +
            '<?= e(addslashes($product['address'] ?: ($product['city'] ?: 'Kota Medan'))) ?>'
        ).openPopup();
    }
})();
</script>

<?php require __DIR__ . '/includes/footer.php'; ?>


