
<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/functions.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$sellerId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$sellerId || $sellerId < 1) {
    http_response_code(404);
    exit('Profil UMKM tidak ditemukan.');
}

$sellerColumns = $pdo->query("SHOW COLUMNS FROM sellers")->fetchAll(PDO::FETCH_COLUMN, 0);
$sellerStmt = $pdo->prepare("SELECT * FROM sellers WHERE id = ? AND status = 'verified' LIMIT 1");
$sellerStmt->execute([$sellerId]);
$seller = $sellerStmt->fetch(PDO::FETCH_ASSOC);

if (!$seller) {
    http_response_code(404);
    exit('UMKM tidak ditemukan atau belum terverifikasi.');
}

// Catat satu kunjungan unik per sesi per toko per hari.
// Tabel seller_profile_visits dibuat melalui file migrasi SQL pendamping.
$visitorHash = hash('sha256', session_id());
$visitStmt = $pdo->prepare(
    "INSERT IGNORE INTO seller_profile_visits (seller_id, visitor_hash, visit_date)
     VALUES (?, ?, CURDATE())"
);
$visitStmt->execute([$sellerId, $visitorHash]);

$productsStmt = $pdo->prepare("
    SELECT id, name, category, description, price, old_price, image, rating, review_count, badge, created_at
    FROM products
    WHERE seller_id = ? AND status = 'active'
    ORDER BY is_featured DESC, created_at DESC
");
$productsStmt->execute([$sellerId]);
$products = $productsStmt->fetchAll(PDO::FETCH_ASSOC);

$reviewStmt = $pdo->prepare("
    SELECT r.rating, r.review_text, r.created_at, u.name AS reviewer_name,
           p.name AS product_name, p.id AS product_id
    FROM reviews r
    INNER JOIN products p ON p.id = r.product_id
    INNER JOIN users u ON u.id = r.user_id
    WHERE p.seller_id = ?
    ORDER BY r.created_at DESC
    LIMIT 12
");
$reviewStmt->execute([$sellerId]);
$reviews = $reviewStmt->fetchAll(PDO::FETCH_ASSOC);

$summaryStmt = $pdo->prepare("
    SELECT COUNT(*) AS total_reviews, AVG(r.rating) AS average_rating
    FROM reviews r
    INNER JOIN products p ON p.id = r.product_id
    WHERE p.seller_id = ?
");
$summaryStmt->execute([$sellerId]);
$reviewSummary = $summaryStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$totalReviews = (int)($reviewSummary['total_reviews'] ?? 0);
$averageRating = $totalReviews ? (float)$reviewSummary['average_rating'] : 0.0;

$ratingBreakdown = array_fill(1, 5, 0);
$breakdownStmt = $pdo->prepare("
    SELECT r.rating, COUNT(*) AS amount
    FROM reviews r
    INNER JOIN products p ON p.id = r.product_id
    WHERE p.seller_id = ?
    GROUP BY r.rating
");
$breakdownStmt->execute([$sellerId]);
foreach ($breakdownStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $score = (int)$row['rating'];
    if ($score >= 1 && $score <= 5) {
        $ratingBreakdown[$score] = (int)$row['amount'];
    }
}

$firstImage = '';
foreach ($products as $productRow) {
    if (!empty($productRow['image'])) {
        $firstImage = (string)$productRow['image'];
        break;
    }
}

$whatsapp = preg_replace('/\D/', '', (string)($seller['whatsapp'] ?? ''));
if (str_starts_with($whatsapp, '0')) {
    $whatsapp = '62' . substr($whatsapp, 1);
}
$whatsappMessage = 'Halo, saya ingin bertanya tentang toko ' . ($seller['business_name'] ?? 'UMKM') . '.';
$whatsappUrl = $whatsapp !== '' ? 'https://wa.me/' . $whatsapp . '?text=' . urlencode($whatsappMessage) : '';

$addressParts = array_filter([
    $seller['address'] ?? '',
    $seller['kelurahan'] ?? '',
    $seller['district'] ?? '',
    $seller['city'] ?? 'Medan'
]);
$fullAddress = implode(', ', $addressParts);

$latitude = $seller['latitude'] ?? $seller['lat'] ?? null;
$longitude = $seller['longitude'] ?? $seller['lng'] ?? $seller['lon'] ?? null;
$hasCoordinates = is_numeric($latitude) && is_numeric($longitude)
    && (float)$latitude >= -90 && (float)$latitude <= 90
    && (float)$longitude >= -180 && (float)$longitude <= 180;

$optionalValue = static function (array $row, array $keys): string {
    foreach ($keys as $key) {
        if (isset($row[$key]) && trim((string)$row[$key]) !== '') {
            return trim((string)$row[$key]);
        }
    }
    return '';
};

$businessDescription = $optionalValue($seller, ['business_description', 'description', 'about', 'story']);
$openingHours = $optionalValue($seller, ['opening_hours', 'business_hours', 'operating_hours']);
$certificate = $optionalValue($seller, ['business_license', 'nib', 'nib_number', 'certificate', 'certification']);
$businessCategory = $optionalValue($seller, ['category', 'business_category', 'type']);
$coverImage = $optionalValue($seller, ['cover_image', 'banner_image', 'business_image', 'photo']);
$profileImage = $optionalValue($seller, ['logo', 'logo_image', 'profile_image']);

$pageTitle = 'Profil UMKM - ' . ($seller['business_name'] ?? 'Toko');
require __DIR__ . '/includes/header.php';
?>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<style>
.umkm-profile{width:min(1060px,calc(100% - 28px));margin:18px auto 105px;color:#20372b}
.up-top{display:flex;align-items:center;justify-content:space-between;margin-bottom:12px}
.up-back{color:#426653;text-decoration:none;font-size:12px;font-weight:700}
.up-actions{display:flex;gap:8px}
.up-icon-btn{width:34px;height:34px;border:1px solid #e8eee9;border-radius:50%;display:grid;place-items:center;background:#fff;color:#315b46;text-decoration:none}
.up-hero{position:relative;overflow:hidden;border-radius:20px;background:#edf5ef;border:1px solid #e5eee7}
.up-cover{height:300px;background:#e9f2ec;position:relative}
.up-cover img{width:100%;height:100%;object-fit:cover;display:block}
.up-cover:after{content:"";position:absolute;inset:35% 0 0;background:linear-gradient(transparent,rgba(13,37,25,.56))}
.up-cover-placeholder{height:100%;display:grid;place-items:center;color:#087b58;font-size:60px;background:linear-gradient(130deg,#dcefe3,#f5f8f5)}
.up-verified{position:absolute;z-index:1;right:14px;top:14px;padding:7px 11px;border-radius:30px;background:#fff;color:#087b58;font-size:10px;font-weight:800}
.up-identity{position:relative;display:flex;align-items:center;gap:14px;padding:0 20px 18px;margin-top:-43px;z-index:2}
.up-logo{width:82px;height:82px;border:4px solid #fff;border-radius:17px;overflow:hidden;background:#087b58;color:#fff;display:grid;place-items:center;font-size:28px;font-weight:900;flex:none;box-shadow:0 4px 15px #173b2a20}
.up-logo img{width:100%;height:100%;object-fit:cover}
.up-title{min-width:0;flex:1;color:#fff;text-shadow:0 1px 4px #18352670;padding-top:15px}
.up-title h1{font-size:clamp(19px,3vw,25px);margin:0 0 5px;line-height:1.25}
.up-title p{font-size:11px;margin:0}
.up-quick{display:flex;gap:8px;flex-wrap:wrap;padding:0 18px 17px}
.up-pill{padding:7px 10px;border-radius:30px;background:#fff;color:#486253;font-size:10px;font-weight:700}
.up-rating{color:#a77716}
.up-cta{display:grid;grid-template-columns:1.2fr 1fr 1fr;gap:8px;padding:0 18px 18px}
.up-btn{min-height:40px;border-radius:11px;padding:10px 8px;display:flex;align-items:center;justify-content:center;gap:6px;text-decoration:none;font-size:11px;font-weight:800;border:1px solid #dce9df;background:#fff;color:#087b58}
.up-btn.primary{background:#087b58;color:#fff;border-color:#087b58}
.up-section{margin-top:22px}
.up-section-head{display:flex;justify-content:space-between;align-items:end;gap:10px;margin-bottom:12px}
.up-section-head h2{font-size:17px;margin:0}
.up-section-head small{font-size:10px;color:#7d8b82}
.up-card{background:#fff;border:1px solid #e8eee9;border-radius:17px;padding:16px;box-shadow:0 5px 18px #173b2a08}
.up-address{display:flex;align-items:flex-start;gap:10px;color:#50665a;font-size:12px;line-height:1.65}
.up-address b{color:#20372b}
#umkm-profile-map{height:250px;margin-top:12px;border-radius:13px;background:#edf3ef;z-index:1}
.up-map-note{font-size:10px;color:#7c8981;line-height:1.5;margin-top:9px}
.up-products{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}
.up-product{overflow:hidden;border:1px solid #e9eee9;border-radius:14px;background:#fff;text-decoration:none;color:inherit}
.up-product-image{aspect-ratio:1/1;background:#edf5ef}
.up-product-image img{width:100%;height:100%;object-fit:cover;display:block}
.up-product-placeholder{height:100%;display:grid;place-items:center;color:#087b58;font-size:38px}
.up-product-info{padding:10px}
.up-product-info small{display:block;color:#89948d;font-size:9px;margin-bottom:4px}
.up-product-info b{display:block;font-size:11px;line-height:1.4;min-height:31px}
.up-price{display:block;color:#087b58;font-size:12px;font-weight:900;margin-top:7px}
.up-story{font-size:12px;color:#64746a;line-height:1.8;white-space:pre-line;margin:0}
.up-legal{display:grid;gap:9px;margin-top:12px}
.up-legal-row{padding:10px;border-radius:10px;background:#f6faf7;font-size:11px;color:#4e6557}
.up-reviews-layout{display:grid;grid-template-columns:160px 1fr;gap:16px;align-items:center}
.up-score{text-align:center;padding:12px;border-radius:13px;background:#f4f9f5}
.up-score strong{display:block;font-size:32px;color:#183e2c}
.up-stars{color:#c58b20;letter-spacing:2px}
.up-score small{display:block;color:#849087;font-size:9px;margin-top:5px}
.up-bars{display:grid;gap:7px}
.up-bar-row{display:grid;grid-template-columns:18px 1fr 28px;gap:7px;align-items:center;font-size:10px;color:#718077}
.up-bar{height:6px;background:#edf1ed;border-radius:10px;overflow:hidden}
.up-bar i{height:100%;display:block;background:#087b58;border-radius:10px}
.up-review-list{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;margin-top:13px}
.up-review{padding:12px;border:1px solid #edf0ed;border-radius:12px}
.up-review-head{display:flex;justify-content:space-between;gap:8px;font-size:10px;font-weight:800}
.up-review p{font-size:11px;color:#66756b;line-height:1.6;margin:8px 0 0;white-space:pre-line}
.up-review small{display:block;font-size:9px;color:#9aa39d;margin-top:7px}
.up-empty{padding:20px;text-align:center;border:1px dashed #dce7df;border-radius:12px;color:#849087;font-size:11px;grid-column:1/-1}
.up-directions{display:inline-flex;margin-top:11px;padding:9px 12px;border-radius:9px;background:#edf7f0;color:#087b58;text-decoration:none;font-size:10px;font-weight:800}
@media(max-width:650px){
 .umkm-profile{width:calc(100% - 20px);margin:10px auto 95px}
 .up-cover{height:225px}
 .up-identity{padding:0 12px 14px;gap:10px}
 .up-logo{width:68px;height:68px;border-radius:14px}
 .up-title h1{font-size:18px}
 .up-quick{padding:0 12px 13px;gap:6px}
 .up-pill{font-size:9px;padding:6px 8px}
 .up-cta{padding:0 12px 14px;gap:6px}
 .up-btn{font-size:9px;min-height:38px}
 .up-products{grid-template-columns:repeat(2,minmax(0,1fr));gap:9px}
 .up-card{padding:13px}
 .up-reviews-layout{grid-template-columns:105px 1fr;gap:10px}
 .up-score strong{font-size:26px}
 .up-review-list{grid-template-columns:1fr}
 #umkm-profile-map{height:225px}
}
</style>

<main class="umkm-profile">
    <div class="up-top">
        <a class="up-back" href="/medan_umkm_connect/catalog.php">← Kembali ke Katalog</a>
        <div class="up-actions">
            <?php if ($whatsappUrl): ?><a class="up-icon-btn" href="<?= e($whatsappUrl) ?>" target="_blank" rel="noopener noreferrer" aria-label="Bagikan atau hubungi toko">↗</a><?php endif; ?>
        </div>
    </div>

    <section class="up-hero">
        <div class="up-cover">
            <?php if ($coverImage): ?>
                <img src="/medan_umkm_connect/uploads/<?= e($coverImage) ?>" alt="Sampul <?= e($seller['business_name']) ?>">
            <?php elseif ($firstImage): ?>
                <img src="/medan_umkm_connect/uploads/<?= e($firstImage) ?>" alt="Foto produk dari <?= e($seller['business_name']) ?>">
            <?php else: ?>
                <div class="up-cover-placeholder">♧</div>
            <?php endif; ?>
            <span class="up-verified">✓ Mitra UMKM Terverifikasi</span>
        </div>
        <div class="up-identity">
            <div class="up-logo">
                <?php if ($profileImage): ?><img src="/medan_umkm_connect/uploads/<?= e($profileImage) ?>" alt="Logo toko">
                <?php else: ?><?= e(strtoupper(substr((string)$seller['business_name'], 0, 1))) ?><?php endif; ?>
            </div>
            <div class="up-title">
                <h1><?= e($seller['business_name']) ?></h1>
                <p><?= e($businessCategory ?: 'UMKM Lokal') ?> · <?= e($seller['city'] ?: 'Kota Medan') ?></p>
            </div>
        </div>
        <div class="up-quick">
            <span class="up-pill up-rating">★ <?= number_format($averageRating, 1) ?> (<?= $totalReviews ?> ulasan)</span>
            <span class="up-pill">♧ <?= count($products) ?> produk aktif</span>
            <?php if ($openingHours): ?><span class="up-pill">◷ <?= e($openingHours) ?></span><?php endif; ?>
        </div>
        <div class="up-cta">
            <?php if ($whatsappUrl): ?><a class="up-btn primary" href="<?= e($whatsappUrl) ?>" target="_blank" rel="noopener noreferrer">● Hubungi Toko</a>
            <?php else: ?><span class="up-btn primary">● Profil UMKM</span><?php endif; ?>
            <a class="up-btn" href="#lokasi-toko">⌖ Lokasi</a>
            <a class="up-btn" href="#katalog-toko">▦ Produk</a>
        </div>
    </section>

    <section class="up-section" id="lokasi-toko">
        <div class="up-section-head"><h2>⌖ Lokasi &amp; Alamat Toko</h2><small><?= e($seller['city'] ?: 'Medan') ?></small></div>
        <div class="up-card">
            <div class="up-address"><span>📍</span><div><b><?= e($seller['business_name']) ?></b><br><?= e($fullAddress ?: 'Alamat usaha belum dilengkapi.') ?></div></div>
            <div id="umkm-profile-map" aria-label="Peta lokasi UMKM"></div>
            <div class="up-map-note"><?= $hasCoordinates ? 'Pin menunjukkan koordinat lokasi yang disimpan oleh pemilik UMKM.' : 'Koordinat toko belum tersedia. Peta hanya menampilkan wilayah Kota Medan tanpa pin lokasi perkiraan.' ?></div>
            <?php if ($fullAddress): ?><a class="up-directions" href="https://www.google.com/maps/search/?api=1&amp;query=<?= urlencode($fullAddress) ?>" target="_blank" rel="noopener noreferrer">Buka petunjuk arah ↗</a><?php endif; ?>
        </div>
    </section>

    <section class="up-section" id="katalog-toko">
        <div class="up-section-head"><h2>Katalog Produk &amp; Menu</h2><small><?= count($products) ?> Produk</small></div>
        <div class="up-products">
            <?php foreach ($products as $product): ?>
                <a class="up-product" href="/medan_umkm_connect/product-detail.php?id=<?= (int)$product['id'] ?>">
                    <div class="up-product-image">
                        <?php if (!empty($product['image'])): ?><img src="/medan_umkm_connect/uploads/<?= e($product['image']) ?>" alt="<?= e($product['name']) ?>" loading="lazy">
                        <?php else: ?><div class="up-product-placeholder">♧</div><?php endif; ?>
                    </div>
                    <div class="up-product-info">
                        <small><?= e($product['category'] ?: 'Produk UMKM') ?></small>
                        <b><?= e($product['name']) ?></b>
                        <span class="up-price"><?= rupiah($product['price']) ?></span>
                    </div>
                </a>
            <?php endforeach; ?>
            <?php if (!$products): ?><div class="up-empty">Toko ini belum memiliki produk aktif.</div><?php endif; ?>
        </div>
    </section>

    <section class="up-section">
        <div class="up-section-head"><h2>♧ Kisah &amp; Dedikasi UMKM</h2></div>
        <div class="up-card">
            <?php if ($businessDescription): ?>
                <p class="up-story"><?= e($businessDescription) ?></p>
            <?php else: ?>
                <p class="up-story">Informasi kisah dan deskripsi usaha belum ditambahkan oleh pemilik UMKM.</p>
            <?php endif; ?>
            <div class="up-legal">
                <strong style="font-size:11px">Legalitas &amp; Sertifikasi</strong>
                <?php if ($certificate): ?>
                    <div class="up-legal-row"><?= e($certificate) ?></div>
                <?php else: ?>
                    <div class="up-legal-row">Informasi legalitas atau sertifikasi belum tersedia pada profil toko.</div>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <section class="up-section" id="ulasan-toko">
        <div class="up-section-head"><h2>☆ Ulasan Warga &amp; Pelanggan</h2><small><?= $totalReviews ?> Ulasan</small></div>
        <div class="up-card">
            <div class="up-reviews-layout">
                <div class="up-score">
                    <strong><?= number_format($averageRating, 1) ?></strong>
                    <div class="up-stars">★★★★★</div>
                    <small><?= $totalReviews ?> ulasan produk toko</small>
                </div>
                <div class="up-bars">
                    <?php for ($score = 5; $score >= 1; $score--): $amount = $ratingBreakdown[$score]; $percent = $totalReviews ? ($amount / $totalReviews * 100) : 0; ?>
                        <div class="up-bar-row"><span><?= $score ?>★</span><div class="up-bar"><i style="width:<?= number_format($percent, 1, '.', '') ?>%"></i></div><span><?= $amount ?></span></div>
                    <?php endfor; ?>
                </div>
            </div>
            <div class="up-review-list">
                <?php foreach ($reviews as $review): ?>
                    <article class="up-review">
                        <div class="up-review-head"><span><?= e($review['reviewer_name']) ?></span><span class="up-stars"><?= str_repeat('★', max(0, min(5, (int)$review['rating']))) ?></span></div>
                        <p><?= e($review['review_text'] ?? '') ?></p>
                        <small>Produk: <?= e($review['product_name']) ?> · <?= date('d M Y', strtotime($review['created_at'])) ?></small>
                    </article>
                <?php endforeach; ?>
                <?php if (!$reviews): ?><div class="up-empty">Belum ada ulasan dari pelanggan.</div><?php endif; ?>
            </div>
        </div>
    </section>
</main>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
(function () {
    const element = document.getElementById('umkm-profile-map');
    if (!element) return;
    if (typeof L === 'undefined') {
        element.textContent = 'Peta tidak dapat dimuat. Periksa koneksi internet.';
        return;
    }
    const hasCoordinates = <?= $hasCoordinates ? 'true' : 'false' ?>;
    const point = hasCoordinates
        ? [<?= $hasCoordinates ? json_encode((float)$latitude) : '0' ?>, <?= $hasCoordinates ? json_encode((float)$longitude) : '0' ?>]
        : [3.5952, 98.6722];
    const map = L.map(element, {scrollWheelZoom:false}).setView(point, hasCoordinates ? 16 : 12);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom:19, attribution:'&copy; OpenStreetMap'
    }).addTo(map);
    if (hasCoordinates) {
        L.marker(point).addTo(map).bindPopup(<?= json_encode((string)$seller['business_name'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>).openPopup();
    }
})();
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>

