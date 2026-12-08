
<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/functions.php';


if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Token ini menggunakan nama sesi yang sama dengan proses tambah produk di cart.php.
if (empty($_SESSION['cart_csrf'])) {
    $_SESSION['cart_csrf'] = bin2hex(random_bytes(32));
}
$cartCsrf = $_SESSION['cart_csrf'];

$q = trim($_GET['q'] ?? '');
$cat = trim($_GET['category'] ?? '');
$sort = trim($_GET['sort'] ?? 'featured');

$allowedSorts = [
    'featured' => 'p.is_featured DESC, p.created_at DESC',
    'popular'  => 'p.review_count DESC, p.rating DESC, p.created_at DESC',
    'newest'   => 'p.created_at DESC',
    'price_low'=> 'p.price ASC, p.created_at DESC',
    'price_high'=> 'p.price DESC, p.created_at DESC'
];
$orderBy = $allowedSorts[$sort] ?? $allowedSorts['featured'];
$sort = isset($allowedSorts[$sort]) ? $sort : 'featured';
$sortLabels = [
    'featured' => 'Pilihan UMKM',
    'popular' => 'Terlaris / Rating',
    'newest' => 'Terbaru',
    'price_low' => 'Harga terendah',
    'price_high' => 'Harga tertinggi'
];
$currentSortLabel = $sortLabels[$sort];

$sql = "
    SELECT
        p.*,
        s.business_name,
        s.city,
        s.whatsapp
    FROM products p
    JOIN sellers s ON s.id = p.seller_id
    WHERE p.status = 'active'
";

$args = [];

if ($q !== '') {
    $sql .= "
        AND (
            p.name LIKE ?
            OR s.business_name LIKE ?
        )
    ";

    $v = "%{$q}%";
    $args[] = $v;
    $args[] = $v;
}

if ($cat !== '') {
    $sql .= " AND p.category = ?";
    $args[] = $cat;
}

$sql .= " ORDER BY " . $orderBy;

$st = $pdo->prepare($sql);
$st->execute($args);
$items = $st->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Katalog';
require __DIR__ . '/includes/header.php';
?>

<style>
/* =====================================================
   KATALOG MEDAN UMKM CONNECT
   Desktop grid + mobile storefront sesuai referensi.
===================================================== */
.catalog-page{width:min(1180px,calc(100% - 32px));margin:22px auto 42px;color:var(--ink,#20352c)}
.catalog-heading{display:flex;align-items:end;justify-content:space-between;gap:12px;margin-bottom:16px}
.catalog-heading h1{font:800 25px 'Plus Jakarta Sans',sans-serif;margin:0}
.catalog-heading p{font-size:12px;color:#7b8981;margin:6px 0 0}
.catalog-count{padding:8px 12px;border-radius:30px;background:#e8f5ed;color:#087b58;font-size:11px;font-weight:800;white-space:nowrap}
.catalog-search-row{display:grid;grid-template-columns:minmax(0,1fr) 48px;gap:9px;margin-bottom:12px}
.catalog-search{height:48px;display:flex;align-items:center;gap:10px;padding:0 14px;background:#fff;border:1px solid #e8eee9;border-radius:14px}
.catalog-search span{font-size:20px;color:#6e7e74}
.catalog-search input{width:100%;border:0;outline:0;background:transparent;font:inherit;font-size:13px;color:inherit}
.catalog-filter-button{height:48px;width:48px;border:0;border-radius:13px;background:#087b58;color:#fff;font-size:20px;cursor:pointer}
.catalog-toolbar{display:flex;justify-content:space-between;align-items:center;gap:12px;margin:4px 0 14px}
.catalog-sort{display:flex;align-items:center;gap:8px;font-size:11px;color:#68776e;position:relative;z-index:20}
.catalog-sort-label{display:inline-flex;align-items:center;gap:5px;color:#718078;font-weight:700;white-space:nowrap}
.catalog-sort-menu{position:relative}
.catalog-sort-trigger{display:inline-flex;align-items:center;gap:9px;min-height:36px;padding:0 13px;border:1px solid #e4eee7;border-radius:11px;background:#fff;color:#087b58;font:700 11px inherit;cursor:pointer;box-shadow:0 2px 8px #163c2808;transition:.18s ease}
.catalog-sort-trigger:hover,.catalog-sort-menu[open] .catalog-sort-trigger{border-color:#9bcbb0;background:#f7fcf8}
.catalog-sort-trigger .sort-chevron{font-size:10px;transition:transform .18s ease}
.catalog-sort-menu[open] .sort-chevron{transform:rotate(180deg)}
.catalog-sort-options{position:absolute;top:calc(100% + 8px);left:0;min-width:190px;padding:6px;background:#fff;border:1px solid #e8eee9;border-radius:14px;box-shadow:0 14px 35px #173b2920;z-index:100;animation:sortDrop .16s ease}
@keyframes sortDrop{from{opacity:0;transform:translateY(-5px)}to{opacity:1;transform:translateY(0)}}
.catalog-sort-option{width:100%;display:flex;align-items:center;justify-content:space-between;gap:12px;padding:10px 11px;border:0;border-radius:9px;background:transparent;color:#536158;text-align:left;font:500 11px inherit;cursor:pointer}
.catalog-sort-option:hover{background:#f2f8f4;color:#087b58}
.catalog-sort-option.active{background:#eaf6ee;color:#087b58;font-weight:800}
.catalog-sort-option .sort-check{font-size:13px;opacity:0}
.catalog-sort-option.active .sort-check{opacity:1}
.catalog-sort input[type=hidden]{display:none}
.catalog-count-mini{padding:6px 10px;border-radius:30px;background:#eef0ff;color:#45527a;font-size:10px;white-space:nowrap}
.catalog-categories{display:flex;gap:8px;overflow-x:auto;padding:2px 0 12px;scrollbar-width:none}
.catalog-categories::-webkit-scrollbar{display:none}
.catalog-chip{flex:0 0 auto;padding:10px 15px;border-radius:30px;background:#fff;border:1px solid #edf0f4;color:#43534a;text-decoration:none;font-size:11px;font-weight:700;white-space:nowrap}
.catalog-chip.active{background:#087b58;border-color:#087b58;color:#fff}
.catalog-promo{position:relative;overflow:hidden;border-radius:17px;padding:18px 19px;margin:3px 0 13px;background:linear-gradient(110deg,#b83b0c,#f36a19);color:#fff;box-shadow:0 6px 14px #a9401720}
.catalog-promo:after{content:"";position:absolute;width:170px;height:170px;border-radius:50%;right:15px;top:-90px;background:#ffffff18;box-shadow:-60px 110px 0 8px #ffffff0c}
.catalog-promo-top{display:flex;align-items:center;gap:10px;position:relative;z-index:1}
.catalog-promo-icon{width:36px;height:36px;border-radius:11px;background:#ffffff25;display:grid;place-items:center;font-size:19px}
.catalog-promo-label{display:inline-block;padding:4px 8px;border-radius:5px;background:#ffffff2c;font-size:9px;font-weight:800;letter-spacing:.04em}
.catalog-promo h2{font-size:18px;margin:7px 0 4px;position:relative;z-index:1}
.catalog-promo p{font-size:11px;line-height:1.5;margin:0;max-width:470px;color:#fff4eb;position:relative;z-index:1}
.catalog-promo-foot{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-top:12px;padding-top:10px;border-top:1px solid #ffffff45;position:relative;z-index:1;font-size:10px}
.catalog-promo-foot strong{letter-spacing:.12em;background:#ffffff2b;padding:6px 9px;border-radius:6px}
.catalog-highlights{display:flex;justify-content:space-around;gap:9px;padding:7px 0 15px;color:#41564a;font-size:10px;font-weight:700}
.catalog-highlights span{white-space:nowrap}
.catalog-highlights b{color:#087b58;margin-right:4px}
.catalog-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px}
.catalog-card{min-width:0;overflow:hidden;background:#fff;border:1px solid #edf0f4;border-radius:16px;box-shadow:0 4px 14px #172b1b08}
.catalog-card-link{display:block;color:inherit;text-decoration:none}
.catalog-card-image{height:210px;position:relative;background:#edf4ef;overflow:hidden}
.catalog-card-image img{width:100%;height:100%;display:block;object-fit:cover;transition:transform .25s ease}
.catalog-card:hover .catalog-card-image img{transform:scale(1.035)}
.catalog-image-placeholder{height:100%;display:grid;place-items:center;background:linear-gradient(135deg,#e5f2e9,#f6f2e9);font-size:55px;font-weight:800;color:#a4b8aa}
.catalog-badge{position:absolute;top:10px;left:10px;padding:5px 7px;border-radius:6px;background:#b94620;color:#fff;font-size:9px;font-weight:800}
.catalog-kind{position:absolute;bottom:9px;left:9px;padding:5px 8px;border-radius:20px;background:#ffffffed;color:#24523d;font-size:9px;font-weight:800}
.catalog-card-info{padding:12px}
.catalog-city{font-size:10px;color:#78867d;margin-bottom:4px}
.catalog-card-info h3{font-size:14px;line-height:1.35;margin:0 0 6px;font-weight:800;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;min-height:38px}
.catalog-rating{font-size:10px;color:#9a741e;margin-bottom:6px}
.catalog-rating span{color:#8a958e}
.catalog-price-row{display:flex;align-items:baseline;gap:7px;flex-wrap:wrap;margin-bottom:10px}
.catalog-price{font-size:17px;color:#087b58;font-weight:850}
.catalog-old-price{font-size:10px;color:#9aa39d}
.catalog-detail-link{display:flex;align-items:center;justify-content:center;min-height:39px;border-radius:10px;background:#087b58;color:#fff;text-decoration:none;font-size:11px;font-weight:800}
.catalog-detail-link:hover{background:#066746}
.catalog-card-actions{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:8px;margin-top:10px}
.catalog-add-form{margin:0;min-width:0}
.catalog-add-button,.catalog-view-button{width:100%;min-height:39px;display:flex;align-items:center;justify-content:center;gap:5px;padding:8px 7px;border:0;border-radius:10px;font-family:inherit;font-size:11px;font-weight:800;text-align:center;text-decoration:none;cursor:pointer;white-space:nowrap}
.catalog-add-button{background:#087b58;color:#fff;box-shadow:0 3px 8px #087b581c}
.catalog-add-button:hover{background:#066746}
.catalog-view-button{background:#edf6f0;color:#087b58;border:1px solid #dcece1}
.catalog-view-button:hover{background:#e2f1e7}
.catalog-empty{grid-column:1/-1;padding:35px 18px;text-align:center;background:#fff;border:1px solid #edf0f4;border-radius:16px;color:#829087;font-size:13px}
.catalog-bottom-space{height:8px}
@media(max-width:900px){.catalog-grid{grid-template-columns:repeat(3,minmax(0,1fr));gap:13px}.catalog-card-image{height:185px}}
@media(max-width:600px){
 .catalog-page{width:100%;margin:12px auto 90px;padding:0 14px}
 .catalog-heading{display:none}
 .catalog-search-row{grid-template-columns:minmax(0,1fr) 44px;gap:8px;margin-bottom:8px}
 .catalog-search{height:44px;border-radius:13px;padding:0 12px}
 .catalog-search input{font-size:12px}
 .catalog-filter-button{width:44px;height:44px;border-radius:12px}
 .catalog-toolbar{margin:0 2px 7px}
 .catalog-sort{font-size:10px;gap:6px}
 .catalog-sort-trigger{min-height:34px;padding:0 10px;font-size:10px}
 .catalog-sort-options{min-width:178px}
 .catalog-sort-option{padding:10px;font-size:10px}
 .catalog-count-mini{font-size:9px;padding:5px 8px}
 .catalog-categories{gap:7px;padding:3px 0 11px}
 .catalog-chip{padding:9px 13px;font-size:10px}
 .catalog-promo{padding:15px 14px;border-radius:15px;margin-bottom:10px}
 .catalog-promo h2{font-size:16px}
 .catalog-promo p{font-size:10px}
 .catalog-promo-foot{font-size:9px}
 .catalog-highlights{justify-content:space-between;gap:6px;padding:5px 0 13px;font-size:9px}
 .catalog-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:11px}
 .catalog-card{border-radius:14px}
 .catalog-card-image{height:auto;aspect-ratio:1/1}
 .catalog-card-info{padding:10px}
 .catalog-card-info h3{font-size:12px;min-height:33px;margin-bottom:5px}
 .catalog-city,.catalog-rating{font-size:9px}
 .catalog-price{font-size:15px}
 .catalog-detail-link{min-height:36px;font-size:10px;border-radius:9px}
  .catalog-card-actions{gap:6px;margin-top:9px}
  .catalog-add-button,.catalog-view-button{min-height:35px;padding:7px 4px;font-size:9px;border-radius:9px}
 .catalog-bottom-space{height:15px}
}
</style>

<main class="catalog-page">
    <div class="catalog-heading">
        <div>
            <h1>Katalog Produk UMKM</h1>
            <p>Belanja produk lokal dari usaha terverifikasi Kota Medan.</p>
        </div>
        <span class="catalog-count"><?= count($items) ?> Produk UMKM</span>
    </div>

    <form class="catalog-search-row" method="get">
        <label class="catalog-search">
            <span>⌕</span>
            <input type="search" name="q" value="<?= e($q) ?>" placeholder="Cari bika ambon, ulos, kopi Medan...">
        </label>
        <?php if ($cat !== ''): ?>
            <input type="hidden" name="category" value="<?= e($cat) ?>">
        <?php endif; ?>
        <button class="catalog-filter-button" type="submit" aria-label="Cari produk">☷</button>
    </form>

    <div class="catalog-toolbar">
        <form class="catalog-sort" method="get" id="catalog-sort-form">
            <?php if ($q !== ''): ?><input type="hidden" name="q" value="<?= e($q) ?>"><?php endif; ?>
            <?php if ($cat !== ''): ?><input type="hidden" name="category" value="<?= e($cat) ?>"><?php endif; ?>
            <input type="hidden" name="sort" id="catalog-sort-value" value="<?= e($sort) ?>">
            <span class="catalog-sort-label">↕ <span>Urutkan:</span></span>
            <details class="catalog-sort-menu" id="catalog-sort-menu">
                <summary class="catalog-sort-trigger">
                    <span><?= e($currentSortLabel) ?></span>
                    <span class="sort-chevron">▾</span>
                </summary>
                <div class="catalog-sort-options">
                    <?php foreach ($sortLabels as $sortKey => $sortLabel): ?>
                        <button
                            class="catalog-sort-option <?= $sort === $sortKey ? 'active' : '' ?>"
                            type="button"
                            data-sort-value="<?= e($sortKey) ?>"
                        >
                            <span><?= e($sortLabel) ?></span>
                            <span class="sort-check">✓</span>
                        </button>
                    <?php endforeach; ?>
                </div>
            </details>
        </form>
        <span class="catalog-count-mini"><?= count($items) ?> Produk UMKM</span>
    </div>

    <nav class="catalog-categories" aria-label="Kategori produk">
        <a class="catalog-chip <?= $cat === '' ? 'active' : '' ?>" href="catalog.php<?= $q !== '' ? '?q=' . urlencode($q) : '' ?>">Semua Kategori</a>
        <?php foreach (['Kuliner Khas', 'Tenun Ulos & Kriya', 'Kopi & Minuman'] as $c): ?>
            <a class="catalog-chip <?= $cat === $c ? 'active' : '' ?>"
               href="?<?= http_build_query(array_filter(['q'=>$q,'category'=>$c,'sort'=>$sort], static fn($v) => $v !== '')) ?>">
                <?php if ($c === 'Kuliner Khas'): ?>🍲 <?php elseif ($c === 'Tenun Ulos & Kriya'): ?>🧵 <?php else: ?>☕ <?php endif; ?>
                <?= e($c === 'Kuliner Khas' ? 'Kuliner Medan' : ($c === 'Tenun Ulos & Kriya' ? 'Kriya & Tenun' : 'Kopi & Minuman')) ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <section class="catalog-promo">
        <div class="catalog-promo-top">
            <div class="catalog-promo-icon">♧</div>
            <div><span class="catalog-promo-label">DUKUNG USAHA LOKAL</span></div>
        </div>
        <h2>Belanja Produk Asli Kota Medan</h2>
        <p>Temukan kuliner khas, kopi lokal, dan kerajinan UMKM langsung dari pelaku usaha di Kota Medan.</p>
        <div class="catalog-promo-foot">
            <span>Produk lokal • Mitra UMKM</span>
            <strong>MEDAN BERKAH</strong>
        </div>
    </section>

    <div class="catalog-highlights">
        <span><b>♧</b> Mitra UMKM</span>
        <span><b>♧</b> Produk Lokal</span>
        <span><b>☆</b> Rating Pembeli</span>
    </div>

    <section class="catalog-grid">
        <?php if (!$items): ?>
            <div class="catalog-empty">Produk belum ditemukan. Coba kata kunci atau kategori lain.</div>
        <?php endif; ?>

        <?php foreach ($items as $p): ?>
            <article class="catalog-card">
                <a class="catalog-card-link" href="product-detail.php?id=<?= (int)$p['id'] ?>">
                    <div class="catalog-card-image">
                        <?php if (!empty($p['image'])): ?>
                            <img src="/medan_umkm_connect/uploads/<?= e($p['image']) ?>" alt="<?= e($p['name']) ?>" loading="lazy">
                        <?php else: ?>
                            <div class="catalog-image-placeholder"><?= e(strtoupper(substr($p['name'], 0, 1))) ?></div>
                        <?php endif; ?>
                        <?php if (!empty($p['badge'])): ?>
                            <span class="catalog-badge"><?= e($p['badge']) ?></span>
                        <?php endif; ?>
                        <span class="catalog-kind"><?= e($p['category'] ?? 'Produk UMKM') ?></span>
                    </div>
                    <div class="catalog-card-info">
                        <div class="catalog-city">⌖ <?= e($p['city'] ?: 'Medan') ?></div>
                        <div class="catalog-city"><a href="seller-profile.php?id=<?= (int)$p['seller_id'] ?>" style="color:#087b58;text-decoration:none;font-weight:800">Lihat Profil UMKM →</a></div>
                        <h3><?= e($p['name']) ?></h3>
                        <div class="catalog-rating">★ <?= number_format((float)$p['rating'], 1) ?> <span>· <?= (int)$p['review_count'] ?> ulasan</span></div>
                        <div class="catalog-price-row">
                            <strong class="catalog-price"><?= rupiah($p['price']) ?></strong>
                            <?php if (!empty($p['old_price'])): ?><del class="catalog-old-price"><?= rupiah($p['old_price']) ?></del><?php endif; ?>
                        </div>
                    </div>
                </a>
                <div class="catalog-card-actions">
                    <form class="catalog-add-form" method="post" action="cart.php">
                        <input type="hidden" name="csrf_token" value="<?= e($cartCsrf) ?>">
                        <input type="hidden" name="action" value="add">
                        <input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>">
                        <button class="catalog-add-button" type="submit">＋ Keranjang</button>
                    </form>
                    <a class="catalog-view-button" href="product-detail.php?id=<?= (int)$p['id'] ?>">Lihat Produk →</a>
                </div>
            </article>
        <?php endforeach; ?>
    </section>
    <div class="catalog-bottom-space"></div>
</main>

<script>
(function () {
    const form = document.getElementById('catalog-sort-form');
    const menu = document.getElementById('catalog-sort-menu');
    const value = document.getElementById('catalog-sort-value');
    if (!form || !menu || !value) return;

    menu.querySelectorAll('[data-sort-value]').forEach(function (option) {
        option.addEventListener('click', function () {
            value.value = this.dataset.sortValue;
            form.submit();
        });
    });

    document.addEventListener('click', function (event) {
        if (!menu.contains(event.target)) menu.open = false;
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') menu.open = false;
    });
})();
</script>

<?php require __DIR__ . '/includes/footer.php'; ?>

