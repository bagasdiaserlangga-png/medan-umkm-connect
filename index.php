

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
| PENGATURAN BERANDA BERDASARKAN ROLE
|--------------------------------------------------------------------------
*/
$user = current_user();
$role = $user['role'] ?? 'guest';

if ($role === 'admin') {
    header('Location: /medan_umkm_connect/admin/index.php');
    exit;
}
// Penjual juga dapat membuka beranda publik; dashboard diakses melalui navigasi bawah.

/*
|--------------------------------------------------------------------------
| DATA BERANDA PUBLIK / PEMBELI
|--------------------------------------------------------------------------
*/
$search = trim($_GET['q'] ?? '');
$category = trim($_GET['category'] ?? '');

$sql = "SELECT p.*, s.business_name, s.city, s.whatsapp
        FROM products p
        JOIN sellers s ON p.seller_id = s.id
        WHERE p.status = 'active' AND s.status = 'verified'";
$params = [];

if ($search !== '') {
    $sql .= " AND (p.name LIKE ? OR s.business_name LIKE ? OR p.description LIKE ?)";
    $like = "%{$search}%";
    array_push($params, $like, $like, $like);
}
if ($category !== '' && $category !== 'Semua') {
    $sql .= " AND p.category = ?";
    $params[] = $category;
}
$sql .= " ORDER BY p.is_featured DESC, p.created_at DESC LIMIT 8";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$products = $stmt->fetchAll(PDO::FETCH_ASSOC);
muc_apply_campaign_offers($pdo, $products);

$activeCampaigns = $pdo->query("SELECT id, title, description, banner_image, starts_at, ends_at FROM campaigns WHERE status='active' AND starts_at <= NOW() AND ends_at >= NOW() ORDER BY starts_at DESC LIMIT 3")->fetchAll(PDO::FETCH_ASSOC);

$shops = $pdo->query("
    SELECT s.*, COUNT(p.id) AS product_count
    FROM sellers s
    LEFT JOIN products p ON p.seller_id = s.id AND p.status = 'active'
    WHERE s.status = 'verified'
    GROUP BY s.id
    ORDER BY s.is_featured DESC, s.business_name ASC
    LIMIT 6
")->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| DETEKSI KOLOM KOORDINAT (TANPA MENGASUMSIKAN SKEMA)
|--------------------------------------------------------------------------
| Skema awal yang pernah digunakan belum memiliki latitude/longitude.
| Jika kolom koordinat sudah ditambahkan, marker toko akan ditampilkan.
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

$mapShops = [];
$hasShopCoordinates = ($latColumn !== null && $lngColumn !== null);

if ($hasShopCoordinates) {
    // Nama kolom hanya berasal dari daftar kolom tabel yang telah diperiksa.
    $latSql = '`' . $latColumn . '`';
    $lngSql = '`' . $lngColumn . '`';
    $mapSql = "
        SELECT id, business_name, city, address,
               {$latSql} AS map_lat, {$lngSql} AS map_lng
        FROM sellers
        WHERE status = 'verified'
          AND {$latSql} IS NOT NULL
          AND {$lngSql} IS NOT NULL
          AND {$latSql} BETWEEN -90 AND 90
          AND {$lngSql} BETWEEN -180 AND 180
        ORDER BY is_featured DESC, business_name ASC
        LIMIT 50
    ";
    $mapShops = $pdo->query($mapSql)->fetchAll(PDO::FETCH_ASSOC);
}


/*
|--------------------------------------------------------------------------
| ANALITIK BERANDA KHUSUS PENJUAL
|--------------------------------------------------------------------------
| Statistik dihitung dari pesanan seller yang sudah delivered/completed.
*/
$sellerAnalytics = null;

if ($role === 'seller') {
    $sellerStmt = $pdo->prepare("SELECT id, business_name FROM sellers WHERE user_id = ? LIMIT 1");
    $sellerStmt->execute([(int)($user['id'] ?? 0)]);
    $sellerAccount = $sellerStmt->fetch(PDO::FETCH_ASSOC);

    if ($sellerAccount) {
        $sellerId = (int)$sellerAccount['id'];
        $range = (string)($_GET['analytics_range'] ?? '30d');
        $allowedRanges = ['7d', '30d'];
        for ($monthOption = 1; $monthOption <= 12; $monthOption++) {
            $allowedRanges[] = $monthOption . 'm';
        }
        if (!in_array($range, $allowedRanges, true)) {
            $range = '30d';
        }

        $today = new DateTimeImmutable('today');
        if ($range === '7d') {
            $startDate = $today->modify('-6 days');
            $groupMode = 'day';
            $periodLabel = '7 hari terakhir';
        } elseif ($range === '30d') {
            $startDate = $today->modify('-29 days');
            $groupMode = 'day';
            $periodLabel = '30 hari terakhir';
        } else {
            $months = (int)substr($range, 0, -1);
            $startDate = $today->modify('first day of this month')->modify('-' . ($months - 1) . ' months');
            $groupMode = 'month';
            $periodLabel = $months . ' bulan terakhir';
        }
        $startSql = $startDate->format('Y-m-d 00:00:00');
        $endSql = $today->modify('+1 day')->format('Y-m-d 00:00:00');

        // Buat label periode lengkap agar hari/bulan tanpa transaksi tetap terlihat nol.
        $chartLabels = [];
        $chartKeys = [];
        if ($groupMode === 'day') {
            $cursor = $startDate;
            while ($cursor <= $today) {
                $key = $cursor->format('Y-m-d');
                $chartKeys[] = $key;
                $chartLabels[] = $cursor->format('d M');
                $cursor = $cursor->modify('+1 day');
            }
            $groupExpression = "DATE(so.created_at)";
        } else {
            $months = (int)substr($range, 0, -1);
            $cursor = $startDate;
            for ($i = 0; $i < $months; $i++) {
                $chartKeys[] = $cursor->format('Y-m');
                $chartLabels[] = $cursor->format('M Y');
                $cursor = $cursor->modify('+1 month');
            }
            $groupExpression = "DATE_FORMAT(so.created_at, '%Y-%m')";
        }

        $salesByPeriod = array_fill_keys($chartKeys, 0.0);
        $ordersByPeriod = array_fill_keys($chartKeys, 0);
        $salesSql = "
            SELECT {$groupExpression} AS period_key,
                   COALESCE(SUM(so.subtotal), 0) AS sales_total,
                   COUNT(so.id) AS order_total
            FROM seller_orders so
            WHERE so.seller_id = ?
              AND so.status IN ('delivered', 'completed')
              AND so.created_at >= ? AND so.created_at < ?
            GROUP BY period_key
            ORDER BY period_key
        ";
        $salesStmt = $pdo->prepare($salesSql);
        $salesStmt->execute([$sellerId, $startSql, $endSql]);
        foreach ($salesStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = (string)$row['period_key'];
            if (array_key_exists($key, $salesByPeriod)) {
                $salesByPeriod[$key] = (float)$row['sales_total'];
                $ordersByPeriod[$key] = (int)$row['order_total'];
            }
        }

        $summaryStmt = $pdo->prepare("
            SELECT
                COALESCE(SUM(so.subtotal), 0) AS revenue,
                COUNT(so.id) AS order_count
            FROM seller_orders so
            WHERE so.seller_id = ?
              AND so.status IN ('delivered', 'completed')
              AND so.created_at >= ? AND so.created_at < ?
        ");
        $summaryStmt->execute([$sellerId, $startSql, $endSql]);
        $summary = $summaryStmt->fetch(PDO::FETCH_ASSOC) ?: ['revenue' => 0, 'order_count' => 0];

        $activeProductStmt = $pdo->prepare("SELECT COUNT(*) FROM products WHERE seller_id = ? AND status = 'active'");
        $activeProductStmt->execute([$sellerId]);
        $activeProductCount = (int)$activeProductStmt->fetchColumn();

        $reviewStmt = $pdo->prepare("
            SELECT r.rating, COUNT(*) AS total
            FROM reviews r
            INNER JOIN products p ON p.id = r.product_id
            WHERE p.seller_id = ? AND r.created_at >= ? AND r.created_at < ?
            GROUP BY r.rating
        ");
        $reviewStmt->execute([$sellerId, $startSql, $endSql]);
        $ratingCounts = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
        $reviewTotal = 0;
        $ratingSum = 0;
        foreach ($reviewStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rating = (int)$row['rating'];
            if (isset($ratingCounts[$rating])) {
                $ratingCounts[$rating] = (int)$row['total'];
                $reviewTotal += (int)$row['total'];
                $ratingSum += $rating * (int)$row['total'];
            }
        }
        $averageRating = $reviewTotal > 0 ? $ratingSum / $reviewTotal : 0;

        $topProductStmt = $pdo->prepare("
            SELECT oi.product_name, SUM(oi.quantity) AS units_sold,
                   SUM(oi.subtotal) AS sales_total
            FROM order_items oi
            INNER JOIN seller_orders so ON so.id = oi.seller_order_id
            WHERE so.seller_id = ?
              AND so.status IN ('delivered', 'completed')
              AND so.created_at >= ? AND so.created_at < ?
            GROUP BY oi.product_id, oi.product_name
            ORDER BY units_sold DESC, sales_total DESC
            LIMIT 5
        ");
        $topProductStmt->execute([$sellerId, $startSql, $endSql]);
        $topProducts = $topProductStmt->fetchAll(PDO::FETCH_ASSOC);

        $sellerAnalytics = [
            'seller' => $sellerAccount,
            'range' => $range,
            'period_label' => $periodLabel,
            'labels' => $chartLabels,
            'sales' => array_values($salesByPeriod),
            'orders' => array_values($ordersByPeriod),
            'revenue' => (float)$summary['revenue'],
            'order_count' => (int)$summary['order_count'],
            'active_products' => $activeProductCount,
            'review_total' => $reviewTotal,
            'average_rating' => $averageRating,
            'rating_counts' => array_values($ratingCounts),
            'top_products' => $topProducts,
        ];
    }
}

$pageTitle = 'Beranda';
require __DIR__ . '/includes/header.php';
?>

<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">

<style>
/* =========================================================
   BERANDA MEDAN UMKM CONNECT — DASHBOARD + PETA UMKM
   CSS dibatasi pada .home-v2 agar tidak mengganggu halaman lain.
========================================================= */
.home-v2{width:min(1180px,calc(100% - 32px));margin:20px auto 46px;color:var(--ink,#20352c)}
.home-v2 a{text-decoration:none}
.home-v2 .home-shortcuts{display:flex;gap:9px;overflow-x:auto;padding:2px 0 13px;scrollbar-width:none}
.home-v2 .home-shortcuts::-webkit-scrollbar{display:none}
.home-v2 .home-shortcuts a{flex:0 0 auto;padding:10px 14px;border-radius:12px;background:#eaf5ef;color:#087b58;font-size:11px;font-weight:800}
.home-v2 .home-search{display:grid;grid-template-columns:minmax(0,1fr) 48px;gap:9px;margin-bottom:12px}
.home-v2 .home-search-field{height:48px;display:flex;align-items:center;gap:10px;padding:0 14px;border:1px solid #e7eee9;border-radius:14px;background:#fff}
.home-v2 .home-search-field span{font-size:19px;color:#718078}
.home-v2 .home-search-field input{width:100%;border:0;outline:0;background:transparent;font:inherit;font-size:13px}
.home-v2 .home-search button{border:0;border-radius:13px;background:#087b58;color:#fff;font-size:20px;cursor:pointer}
.home-v2 .home-categories{display:flex;gap:8px;overflow-x:auto;padding:2px 0 15px;scrollbar-width:none}
.home-v2 .home-categories::-webkit-scrollbar{display:none}
.home-v2 .home-chip{flex:0 0 auto;padding:10px 15px;border-radius:30px;background:#fff;border:1px solid #e8eee9;color:#415349;font-size:11px;font-weight:700;white-space:nowrap}
.home-v2 .home-chip.active{background:#087b58;border-color:#087b58;color:#fff}
.home-v2 .home-promo{position:relative;overflow:hidden;border-radius:20px;padding:25px;background:linear-gradient(115deg,#087b58,#07966b);color:#fff;box-shadow:0 8px 20px #087b5820}
.home-v2 .home-promo:after{content:"♡";position:absolute;right:30px;top:25px;color:#ffffff20;font-size:90px;line-height:1}
.home-v2 .home-promo-tag{display:inline-block;padding:6px 10px;border-radius:30px;background:#ffcc63;color:#69430b;font-size:10px;font-weight:800}
.home-v2 .home-promo h1{position:relative;z-index:1;margin:12px 0 7px;font-size:clamp(22px,3vw,31px);line-height:1.2}
.home-v2 .home-promo p{position:relative;z-index:1;max-width:560px;margin:0;color:#e4fff1;font-size:13px;line-height:1.6}
.home-v2 .home-promo-bottom{display:flex;align-items:center;gap:13px;margin-top:17px;position:relative;z-index:1}
.home-v2 .home-promo-bottom a{display:inline-flex;padding:11px 15px;border-radius:11px;background:#fff;color:#087b58;font-size:11px;font-weight:800}
.home-v2 .home-promo-bottom small{font-size:10px;color:#e1f8eb}
.home-v2 .home-section{margin-top:27px}
.home-v2 .home-section-head{display:flex;align-items:end;justify-content:space-between;gap:12px;margin-bottom:13px}
.home-v2 .home-section-head h2{font-size:19px;margin:0}
.home-v2 .home-section-head p{font-size:11px;color:#829087;margin:5px 0 0}
.home-v2 .home-section-head>a{font-size:11px;font-weight:800;color:#087b58;white-space:nowrap}

.home-v2 .home-campaigns{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:13px}
.home-v2 .home-campaign{position:relative;display:flex;flex-direction:column;justify-content:space-between;min-height:176px;overflow:hidden;padding:17px;border-radius:17px;color:#fff;box-shadow:0 5px 16px #173b2a12}
.home-v2 .home-campaign:after{content:"";position:absolute;width:135px;height:135px;border:20px solid #ffffff18;border-radius:50%;right:-35px;bottom:-58px}
.home-v2 .home-campaign.discount{background:linear-gradient(130deg,#b83d25,#ed8050)}
.home-v2 .home-campaign.festival{background:linear-gradient(130deg,#087b58,#12a47b)}
.home-v2 .home-campaign.double-date{background:linear-gradient(130deg,#344c9a,#687bd0)}
.home-v2 .home-campaign-tag{position:relative;z-index:1;align-self:flex-start;padding:5px 8px;border-radius:20px;background:#ffffff24;font-size:9px;font-weight:850;letter-spacing:.2px}
.home-v2 .home-campaign h3{position:relative;z-index:1;margin:13px 0 5px;font-size:18px;line-height:1.2}
.home-v2 .home-campaign p{position:relative;z-index:1;max-width:95%;margin:0;color:#ffffffdf;font-size:10px;line-height:1.5}
.home-v2 .home-campaign a{position:relative;z-index:1;align-self:flex-start;margin-top:15px;padding:8px 11px;border-radius:9px;background:#fff;color:#176448;font-size:9px;font-weight:850}
.home-v2 .home-recommend-note{display:inline-flex;align-items:center;gap:6px;margin-bottom:10px;padding:6px 9px;border-radius:20px;background:#eaf6ef;color:#087b58;font-size:9px;font-weight:800}
.home-v2 .home-category-admin{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px}
.home-v2 .home-category-card{display:flex;align-items:center;gap:11px;min-width:0;padding:13px;background:#fff;border:1px solid #eaf0eb;border-radius:15px;box-shadow:0 3px 12px #163a2408;color:inherit}
.home-v2 .home-category-card .cat-icon{width:43px;height:43px;flex:0 0 43px;display:grid;place-items:center;border-radius:12px;background:#edf7f1;font-size:21px}
.home-v2 .home-category-card b{display:block;font-size:11px;line-height:1.35}
.home-v2 .home-category-card small{display:block;color:#849087;font-size:9px;margin-top:4px}
.home-v2 .home-map-wrap{overflow:hidden;border:1px solid #e7eee9;border-radius:19px;background:#fff;box-shadow:0 5px 18px #183b2e0b}
.home-v2 .home-map-top{display:flex;justify-content:space-between;align-items:center;gap:10px;padding:14px 16px}
.home-v2 .home-map-top b{font-size:13px}
.home-v2 .home-map-top small{display:block;color:#839087;font-size:10px;margin-top:4px}
.home-v2 .home-map-top a{font-size:10px;font-weight:800;color:#087b58}
.home-v2 #home-umkm-map{height:340px;width:100%;background:#e8f0ed;z-index:1}
.home-v2 .home-map-note{padding:10px 14px;background:#f7faf8;color:#718078;font-size:10px;line-height:1.5}
.home-v2 .home-map-list{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;padding:12px}
.home-v2 .home-map-shop{padding:11px;border:1px solid #edf1ee;border-radius:12px;min-width:0}
.home-v2 .home-map-shop b{display:block;font-size:11px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.home-v2 .home-map-shop small{display:block;color:#87938b;font-size:9px;margin-top:4px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.home-v2 .home-map-shop a{display:inline-block;color:#087b58;font-size:9px;font-weight:800;margin-top:7px}
.home-v2 .home-products{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px}
.home-v2 .home-product{overflow:hidden;min-width:0;border:1px solid #edf0f4;border-radius:16px;background:#fff;box-shadow:0 4px 14px #172b1b08}
.home-v2 .home-product-link{display:block;color:inherit}
.home-v2 .home-product-image{position:relative;aspect-ratio:1/1;background:#edf4ef;overflow:hidden}
.home-v2 .home-product-image img{width:100%;height:100%;object-fit:cover;display:block}
.home-v2 .home-product-placeholder{height:100%;display:grid;place-items:center;color:#a4b8aa;font-size:46px;font-weight:800;background:linear-gradient(135deg,#e5f2e9,#f6f2e9)}
.home-v2 .home-product-badge{position:absolute;top:9px;left:9px;padding:5px 7px;border-radius:6px;background:#b94a21;color:#fff;font-size:9px;font-weight:800}
.home-v2 .home-product-info{padding:11px}
.home-v2 .home-product-info small{display:block;color:#7d8b82;font-size:9px}
.home-v2 .home-product-info h3{min-height:34px;margin:5px 0;font-size:12px;line-height:1.4}
.home-v2 .home-product-rating{color:#a47a19;font-size:10px}
.home-v2 .home-product-rating span{color:#8a958e}
.home-v2 .home-product-price{display:block;margin-top:6px;color:#087b58;font-size:15px;font-weight:850}
.home-v2 .home-product-actions{display:grid;grid-template-columns:1fr 1fr;gap:7px;padding:0 10px 11px}
.home-v2 .home-product-actions a{display:flex;justify-content:center;align-items:center;min-height:34px;padding:7px 5px;border-radius:9px;font-size:9px;font-weight:800}
.home-v2 .home-product-actions .view{background:#edf6f0;color:#087b58}
.home-v2 .home-product-actions .contact{background:#087b58;color:#fff}
.home-v2 .home-add-cart-form{min-width:0;margin:0}
.home-v2 .home-product-actions .add-cart-button{
    width:100%;height:100%;min-height:34px;padding:7px 5px;
    display:flex;justify-content:center;align-items:center;
    border:0;border-radius:9px;background:#087b58;color:#fff;
    font:inherit;font-size:9px;font-weight:800;cursor:pointer
}

.home-v2 .home-sellers{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px}
.home-v2 .home-seller{display:flex;align-items:center;gap:10px;padding:13px;background:#fff;border:1px solid #eaf0eb;border-radius:14px;color:inherit}
.home-v2 .home-seller-icon{width:38px;height:38px;flex:0 0 38px;display:grid;place-items:center;background:#eaf5ef;color:#087b58;border-radius:12px;font-weight:800}
.home-v2 .home-seller b{display:block;font-size:11px}
.home-v2 .home-seller small{display:block;color:#839087;font-size:9px;margin-top:4px}
.home-v2 .home-join{margin-top:25px;padding:21px;border-radius:18px;background:linear-gradient(110deg,#e8f6ef,#f0f5ff);border:1px solid #dcebe3}
.home-v2 .home-join h2{margin:0 0 7px;font-size:18px}
.home-v2 .home-join p{margin:0;color:#718078;font-size:11px;line-height:1.6}
.home-v2 .home-join-actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:14px}
.home-v2 .home-join-actions a{padding:10px 13px;border-radius:10px;background:#087b58;color:#fff;font-size:10px;font-weight:800}
.home-v2 .home-join-actions a.secondary{background:#fff;color:#087b58}
.home-v2 .home-empty{grid-column:1/-1;padding:25px;text-align:center;background:#f7faf8;border-radius:14px;color:#829087;font-size:12px}
.home-v2 .leaflet-popup-content{font-family:inherit}
.home-v2 .leaflet-popup-content b{font-size:12px}
@media(max-width:900px){.home-v2 .home-products{grid-template-columns:repeat(3,minmax(0,1fr))}.home-v2 .home-category-admin{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:600px){
 .home-v2{width:100%;margin:12px auto 36px;padding:0 14px}
 .home-v2 .home-shortcuts{padding-bottom:11px}
 .home-v2 .home-shortcuts a{padding:9px 12px;font-size:10px}
 .home-v2 .home-search{grid-template-columns:minmax(0,1fr) 44px;gap:8px;margin-bottom:8px}
 .home-v2 .home-search-field{height:44px;padding:0 11px;border-radius:13px}
 .home-v2 .home-search-field input{font-size:11px}
 .home-v2 .home-search button{border-radius:12px}
 .home-v2 .home-categories{gap:7px;padding-bottom:12px}
 .home-v2 .home-chip{padding:9px 12px;font-size:10px}
 .home-v2 .home-promo{padding:18px 16px;border-radius:16px}
 .home-v2 .home-promo:after{right:10px;top:35px;font-size:65px}
 .home-v2 .home-promo h1{font-size:21px;max-width:85%}
 .home-v2 .home-promo p{font-size:11px;max-width:90%}
 .home-v2 .home-section{margin-top:22px}
 .home-v2 .home-section-head h2{font-size:16px}
 .home-v2 .home-section-head p{font-size:10px}
 .home-v2 .home-campaigns{grid-template-columns:1fr;gap:9px}
 .home-v2 .home-campaign{min-height:145px;padding:15px}
 .home-v2 .home-campaign h3{font-size:17px}
 .home-v2 .home-category-admin{grid-template-columns:1fr 1fr;gap:8px}
 .home-v2 .home-category-card{padding:10px;gap:8px}
 .home-v2 .home-category-card .cat-icon{width:35px;height:35px;flex-basis:35px;font-size:17px}
 .home-v2 .home-category-card b{font-size:10px}
 .home-v2 #home-umkm-map{height:300px}
 .home-v2 .home-map-top{padding:12px}
 .home-v2 .home-map-list{grid-template-columns:1fr 1fr;padding:9px;gap:7px}
 .home-v2 .home-map-shop{padding:9px}
 .home-v2 .home-products{grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}
 .home-v2 .home-product{border-radius:14px}
 .home-v2 .home-product-info{padding:9px}
 .home-v2 .home-product-info h3{font-size:11px;min-height:31px}
 .home-v2 .home-product-price{font-size:14px}
 .home-v2 .home-product-actions{gap:5px;padding:0 8px 9px}
 .home-v2 .home-product-actions a{font-size:8px;min-height:32px}
 .home-v2 .home-sellers{grid-template-columns:1fr;gap:8px}
 .home-v2 .home-join{padding:17px}
}

/* Dashboard analitik khusus akun penjual */
.home-v2 .seller-analytics{display:grid;gap:18px;margin:8px 0 34px}
.home-v2 .seller-welcome{padding:23px;border-radius:20px;background:linear-gradient(115deg,#087b58,#10a078);color:#fff;box-shadow:0 9px 24px #087b5820}
.home-v2 .seller-welcome .eyebrow{font-size:10px;font-weight:800;letter-spacing:.5px;color:#d8fff0}
.home-v2 .seller-welcome h1{margin:8px 0 5px;font-size:clamp(22px,3vw,30px)}
.home-v2 .seller-welcome p{margin:0;color:#e5fff3;font-size:12px}
.home-v2 .seller-filter{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:15px 17px;background:#fff;border:1px solid #e8efea;border-radius:16px}
.home-v2 .seller-filter label{font-size:12px;font-weight:800;color:#30463a}
.home-v2 .seller-filter select{min-width:190px;padding:10px 12px;border:1px solid #dce8df;border-radius:10px;background:#f9fcfa;color:#176448;font:inherit;font-size:12px;font-weight:700}
.home-v2 .seller-kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px}
.home-v2 .seller-kpi{padding:16px;background:#fff;border:1px solid #e8efea;border-radius:16px;box-shadow:0 4px 14px #183b2e07}
.home-v2 .seller-kpi .kpi-icon{width:35px;height:35px;display:grid;place-items:center;border-radius:11px;background:#eaf6ef;color:#087b58;font-size:17px}
.home-v2 .seller-kpi strong{display:block;margin-top:12px;color:#173e2e;font-size:clamp(18px,2vw,24px);overflow-wrap:anywhere}
.home-v2 .seller-kpi small{display:block;margin-top:4px;color:#819087;font-size:10px}
.home-v2 .seller-chart-grid{display:grid;grid-template-columns:minmax(0,1.55fr) minmax(260px,.85fr);gap:14px}
.home-v2 .seller-panel{min-width:0;padding:17px;background:#fff;border:1px solid #e8efea;border-radius:17px;box-shadow:0 4px 14px #183b2e07}
.home-v2 .seller-panel h2{margin:0;color:#20382d;font-size:15px}
.home-v2 .seller-panel>p{margin:5px 0 15px;color:#849087;font-size:10px;line-height:1.5}
.home-v2 .seller-chart-canvas{position:relative;height:280px;width:100%}
.home-v2 .seller-rating-list{display:grid;gap:13px;padding-top:9px}
.home-v2 .seller-rating-row{display:grid;grid-template-columns:54px minmax(0,1fr) 25px;align-items:center;gap:8px;font-size:10px;color:#66776d}
.home-v2 .seller-rating-track{height:9px;overflow:hidden;border-radius:20px;background:#edf2ee}
.home-v2 .seller-rating-fill{height:100%;border-radius:20px;background:linear-gradient(90deg,#f5bd48,#e59a27)}
.home-v2 .seller-top-list{display:grid;gap:0;margin-top:12px}
.home-v2 .seller-top-item{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:11px 0;border-top:1px solid #edf1ee}
.home-v2 .seller-top-item b{display:block;font-size:11px;color:#2d4035}
.home-v2 .seller-top-item small{display:block;margin-top:4px;color:#87938b;font-size:9px}
.home-v2 .seller-top-item strong{white-space:nowrap;color:#087b58;font-size:11px}
.home-v2 .seller-empty{padding:20px;text-align:center;border-radius:12px;background:#f7faf8;color:#859188;font-size:11px}
@media(max-width:800px){.home-v2 .seller-kpis{grid-template-columns:repeat(2,minmax(0,1fr))}.home-v2 .seller-chart-grid{grid-template-columns:1fr}}
@media(max-width:480px){.home-v2 .seller-welcome{padding:18px}.home-v2 .seller-filter{align-items:stretch}.home-v2 .seller-filter select{width:100%}.home-v2 .seller-panel{padding:13px}.home-v2 .seller-chart-canvas{height:240px}}

</style>

<main class="home-v2">

    <?php if ($role === 'seller' && $sellerAnalytics !== null): ?>
        <section class="seller-analytics">
            <header class="seller-welcome">
                <div class="eyebrow">DASHBOARD MITRA UMKM · KOTA MEDAN</div>
                <h1>Halo, <?= e($sellerAnalytics['seller']['business_name']) ?> 👋</h1>
                <p>Pantau penjualan, performa produk, dan ulasan pembeli dari satu halaman.</p>
            </header>

            <form class="seller-filter" method="get" action="index.php" id="sellerAnalyticsFilter">
                <label for="analytics_range">Periode analisis</label>
                <select name="analytics_range" id="analytics_range" onchange="this.form.submit()">
                    <option value="7d" <?= $sellerAnalytics['range'] === '7d' ? 'selected' : '' ?>>7 hari terakhir</option>
                    <option value="30d" <?= $sellerAnalytics['range'] === '30d' ? 'selected' : '' ?>>30 hari terakhir</option>
                    <optgroup label="Rentang 1–12 bulan">
                        <?php for ($m = 1; $m <= 12; $m++): ?>
                            <option value="<?= $m ?>m" <?= $sellerAnalytics['range'] === $m . 'm' ? 'selected' : '' ?>>
                                <?= $m ?> bulan terakhir
                            </option>
                        <?php endfor; ?>
                    </optgroup>
                </select>
            </form>

            <div class="seller-kpis">
                <article class="seller-kpi"><span class="kpi-icon">↗</span><strong><?= rupiah($sellerAnalytics['revenue']) ?></strong><small>Penjualan selesai · <?= e($sellerAnalytics['period_label']) ?></small></article>
                <article class="seller-kpi"><span class="kpi-icon">▣</span><strong><?= number_format($sellerAnalytics['order_count']) ?></strong><small>Pesanan selesai</small></article>
                <article class="seller-kpi"><span class="kpi-icon">▦</span><strong><?= number_format($sellerAnalytics['active_products']) ?></strong><small>Produk aktif</small></article>
                <article class="seller-kpi"><span class="kpi-icon">★</span><strong><?= $sellerAnalytics['review_total'] ? number_format($sellerAnalytics['average_rating'], 1) . ' / 5' : '—' ?></strong><small><?= number_format($sellerAnalytics['review_total']) ?> ulasan pada periode ini</small></article>
            </div>

            <div class="seller-chart-grid">
                <section class="seller-panel">
                    <h2>Grafik Penjualan</h2>
                    <p>Total nilai pesanan yang berstatus terkirim/selesai selama <?= e($sellerAnalytics['period_label']) ?>.</p>
                    <div class="seller-chart-canvas"><canvas id="sellerSalesChart" aria-label="Grafik batang penjualan"></canvas></div>
                </section>
                <section class="seller-panel">
                    <h2>Ringkasan Ulasan Produk</h2>
                    <p>Jumlah ulasan berdasarkan rating bintang selama <?= e($sellerAnalytics['period_label']) ?>.</p>
                    <div class="seller-rating-list">
                        <?php for ($star = 5; $star >= 1; $star--):
                            $count = $sellerAnalytics['rating_counts'][$star - 1];
                            $percent = $sellerAnalytics['review_total'] > 0 ? ($count / $sellerAnalytics['review_total']) * 100 : 0;
                        ?>
                            <div class="seller-rating-row">
                                <span><?= $star ?> ★</span>
                                <div class="seller-rating-track"><div class="seller-rating-fill" style="width:<?= number_format($percent, 2, '.', '') ?>%"></div></div>
                                <b><?= $count ?></b>
                            </div>
                        <?php endfor; ?>
                    </div>
                    <div style="margin-top:20px;padding:13px;border-radius:12px;background:#f5faf6">
                        <strong style="font-size:22px;color:#176448"><?= $sellerAnalytics['review_total'] ? number_format($sellerAnalytics['average_rating'], 1) : '—' ?></strong>
                        <span style="font-size:10px;color:#7b8b81"> rata-rata rating</span>
                    </div>
                </section>
            </div>

            <section class="seller-panel">
                <h2>Produk Terlaris</h2>
                <p>Diurutkan berdasarkan jumlah unit dari pesanan yang telah selesai.</p>
                <?php if ($sellerAnalytics['top_products']): ?>
                    <div class="seller-top-list">
                        <?php foreach ($sellerAnalytics['top_products'] as $index => $product): ?>
                            <div class="seller-top-item">
                                <div><b><?= ($index + 1) ?>. <?= e($product['product_name']) ?></b><small><?= number_format((int)$product['units_sold']) ?> unit terjual</small></div>
                                <strong><?= rupiah($product['sales_total']) ?></strong>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="seller-empty">Belum ada penjualan selesai pada periode ini. Data akan muncul setelah pesanan berstatus terkirim atau selesai.</div>
                <?php endif; ?>
            </section>
        </section>

        <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
        <script>
        (function () {
            const canvas = document.getElementById('sellerSalesChart');
            if (!canvas || typeof Chart === 'undefined') return;
            const labels = <?= json_encode($sellerAnalytics['labels'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
            const sales = <?= json_encode($sellerAnalytics['sales'], JSON_NUMERIC_CHECK) ?>;
            const orderCounts = <?= json_encode($sellerAnalytics['orders'], JSON_NUMERIC_CHECK) ?>;
            new Chart(canvas, {
                type: 'bar',
                data: {
                    labels: labels,
                    datasets: [{
                        label: 'Penjualan (Rp)',
                        data: sales,
                        backgroundColor: '#0b8b65',
                        borderRadius: 6,
                        maxBarThickness: 34
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            callbacks: {
                                label: function (context) {
                                    return 'Rp ' + new Intl.NumberFormat('id-ID').format(context.raw);
                                },
                                afterLabel: function (context) {
                                    return (orderCounts[context.dataIndex] || 0) + ' pesanan selesai';
                                }
                            }
                        }
                    },
                    scales: {
                        x: { grid: { display: false }, ticks: { maxRotation: 45, autoSkip: true, maxTicksLimit: 12 } },
                        y: {
                            beginAtZero: true,
                            ticks: { callback: function (value) { return 'Rp ' + new Intl.NumberFormat('id-ID', { notation: 'compact' }).format(value); } },
                            grid: { color: '#edf2ee' }
                        }
                    }
                }
            });
        })();
        </script>
    <?php elseif ($role === 'seller'): ?>
        <section class="seller-panel"><h2>Dashboard Mitra UMKM</h2><p>Profil toko belum ditemukan. Lengkapi pendaftaran UMKM terlebih dahulu.</p><a href="/medan_umkm_connect/seller/dashboard.php">Buka Dashboard UMKM →</a></section>
    <?php else: ?>

    <form class="home-search" method="get" action="index.php">
        <label class="home-search-field">
            <span>⌕</span>
            <input type="search" name="q" value="<?= e($search) ?>"
                   placeholder="Cari bika ambon, kopi Medan, ulos...">
        </label>
        <button type="submit" aria-label="Cari produk">☷</button>
        <?php if ($category !== ''): ?>
            <input type="hidden" name="category" value="<?= e($category) ?>">
        <?php endif; ?>
    </form>

    <nav class="home-categories" aria-label="Kategori produk">
        <a class="home-chip <?= $category === '' ? 'active' : '' ?>" href="index.php">✦ Semua</a>
        <a class="home-chip <?= $category === 'Kuliner Khas' ? 'active' : '' ?>" href="?category=<?= urlencode('Kuliner Khas') ?>">♨ Kuliner Khas</a>
        <a class="home-chip <?= $category === 'Tenun Ulos & Kriya' ? 'active' : '' ?>" href="?category=<?= urlencode('Tenun Ulos & Kriya') ?>">♧ Tenun Ulos &amp; Kriya</a>
        <a class="home-chip <?= $category === 'Kopi & Minuman' ? 'active' : '' ?>" href="?category=<?= urlencode('Kopi & Minuman') ?>">☕ Kopi &amp; Minuman</a>
    </nav>

    <section class="home-promo">
        <span class="home-promo-tag">✦ Spesial Hari Ini</span>
        <h1>Festival UMKM Medan Berkah 2026</h1>
        <p>Temukan produk lokal, kuliner khas, kopi, dan kerajinan dari pelaku UMKM Kota Medan.</p>
        <div class="home-promo-bottom">
            <a href="#produk">Jelajahi Produk</a>
            <small>Belanja langsung dari UMKM lokal</small>
        </div>
    </section>

    <section class="home-section" id="promosi">
        <div class="home-section-head">
            <div><h2>Promo &amp; Festival UMKM</h2><p>Temukan penawaran dan kampanye produk lokal Medan</p></div>
            <a href="/medan_umkm_connect/catalog.php">Jelajahi Promo ›</a>
        </div>
        <div class="home-campaigns">
            <?php if ($activeCampaigns): foreach ($activeCampaigns as $campaign): ?>
                <article class="home-campaign festival">
                    <span class="home-campaign-tag">✦ KAMPANYE AKTIF</span>
                    <div><h3><?= e($campaign['title']) ?></h3><p><?= e($campaign['description'] ?: 'Ikuti penawaran produk UMKM pilihan Kota Medan.') ?></p></div>
                    <a href="/medan_umkm_connect/catalog.php">Lihat Produk ›</a>
                </article>
            <?php endforeach; else: ?>
                <div class="home-campaign festival"><span class="home-campaign-tag">✦ MEDAN UMKM CONNECT</span><div><h3>Belum Ada Kampanye Aktif</h3><p>Kunjungi katalog untuk melihat produk unggulan dari UMKM Kota Medan.</p></div><a href="/medan_umkm_connect/catalog.php">Jelajahi Produk ›</a></div>
            <?php endif; ?>
        </div>
    </section>

    <section class="home-section">
        <div class="home-section-head">
            <div><h2>Kategori Produk UMKM</h2><p>Jelajahi produk berdasarkan jenis usaha</p></div>
            <a href="/medan_umkm_connect/catalog.php">Semua Kategori ›</a>
        </div>
        <div class="home-category-admin">
            <a class="home-category-card" href="?category=<?= urlencode('Kuliner Khas') ?>">
                <span class="cat-icon">🍰</span><span><b>Kuliner Khas Medan</b><small>Bika Ambon, Bolu, dan oleh-oleh</small></span>
            </a>
            <a class="home-category-card" href="?category=<?= urlencode('Tenun Ulos & Kriya') ?>">
                <span class="cat-icon">🧵</span><span><b>Tenun Ulos &amp; Kriya</b><small>Kerajinan dan produk budaya</small></span>
            </a>
            <a class="home-category-card" href="?category=<?= urlencode('Kopi & Minuman') ?>">
                <span class="cat-icon">☕</span><span><b>Kopi &amp; Minuman</b><small>Kopi lokal dan minuman khas</small></span>
            </a>
            <a class="home-category-card" href="/medan_umkm_connect/catalog.php">
                <span class="cat-icon">▦</span><span><b>Semua Produk</b><small>Lihat katalog UMKM Medan</small></span>
            </a>
        </div>
    </section>

    <section class="home-section" id="peta-umkm">
        <div class="home-section-head">
            <div><h2>Jelajahi UMKM Terdekat</h2><p>Peta lokasi usaha mitra UMKM Kota Medan</p></div>
            <a href="/medan_umkm_connect/map.php">Peta Penuh ›</a>
        </div>

        <div class="home-map-wrap">
            <div class="home-map-top">
                <div><b>⌖ Peta UMKM Medan</b><small id="home-location-status">Peta berpusat di Kota Medan</small></div>
                <a href="#" id="home-find-me">Gunakan Lokasi Saya</a>
            </div>
            <div id="home-umkm-map" role="application" aria-label="Peta lokasi UMKM Kota Medan"></div>
            <div class="home-map-note" id="home-map-note">
                <?php if ($hasShopCoordinates && $mapShops): ?>
                    Menampilkan lokasi toko berdasarkan koordinat yang tersimpan di database.
                <?php else: ?>
                    Peta menampilkan wilayah Kota Medan. Lokasi toko belum dapat diberi pin karena tabel sellers belum memiliki data koordinat latitude dan longitude. Tidak ada titik toko yang dibuat secara perkiraan.
                <?php endif; ?>
                Lokasi perangkat hanya digunakan jika kamu menekan tombol dan memberikan izin browser.
            </div>
            <?php if ($shops): ?>
                <div class="home-map-list">
                    <?php foreach (array_slice($shops, 0, 6) as $shop): ?>
                        <article class="home-map-shop">
                            <b><?= e($shop['business_name']) ?></b>
                            <small><?= e($shop['city'] ?: 'Kota Medan') ?> · Mitra terverifikasi</small>
                            <a href="/medan_umkm_connect/seller/directory.php">Lihat UMKM →</a>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <section class="home-section" id="produk">
        <div class="home-section-head">
            <div><h2>Rekomendasi Produk UMKM</h2><p>Pilihan produk unggulan dari pelaku usaha terverifikasi</p></div>
            <a href="/medan_umkm_connect/catalog.php">Lihat Semua ›</a>
        </div>

        <div class="home-recommend-note">✦ Rekomendasi berdasarkan produk unggulan dan produk terbaru</div>
        <div class="home-products">
            <?php if (!$products): ?>
                <div class="home-empty">Produk belum ditemukan. Coba kata kunci atau kategori lain.</div>
            <?php endif; ?>

            <?php foreach ($products as $p): ?>
                <article class="home-product">
                    <a class="home-product-link" href="/medan_umkm_connect/product-detail.php?id=<?= (int)$p['id'] ?>">
                        <div class="home-product-image">
                            <?php if (!empty($p['image'])): ?>
                                <img src="/medan_umkm_connect/uploads/<?= e($p['image']) ?>"
                                     alt="<?= e($p['name']) ?>" loading="lazy">
                            <?php else: ?>
                                <div class="home-product-placeholder"><?= e(strtoupper(substr($p['category'], 0, 1))) ?></div>
                            <?php endif; ?>
                            <?php if (!empty($p['badge'])): ?>
                                <span class="home-product-badge"><?= e($p['badge']) ?></span>
                            <?php endif; ?>
                        </div>
                        <div class="home-product-info">
                            <small>♧ <?= e($p['business_name']) ?> · <?= e($p['city'] ?: 'Medan') ?></small>
                            <h3><?= e($p['name']) ?></h3>
                            <div class="home-product-rating">★ <?= number_format((float)$p['rating'], 1) ?>
                                <span>· <?= (int)$p['review_count'] ?> ulasan</span>
                            </div>
                            <strong class="home-product-price"><?= rupiah($p['final_price']) ?></strong>
                            <?php if ($p['discount_amount'] > 0): ?><small><del><?= rupiah($p['original_price']) ?></del> · Promo <?= e($p['campaign_title']) ?></small><?php endif; ?>
                        </div>
                    </a>
                    <div class="home-product-actions">
                        <a class="view" href="/medan_umkm_connect/product-detail.php?id=<?= (int)$p['id'] ?>">
                            Lihat Produk
                        </a>

                        <?php if ($role !== 'seller'): ?>
                            <form method="post" action="/medan_umkm_connect/cart.php" class="home-add-cart-form">
                                <input type="hidden" name="csrf_token" value="<?= e($cartCsrf) ?>">
                                <input type="hidden" name="action" value="add">
                                <input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>">
                                <button type="submit" class="add-cart-button">🛒 Keranjang</button>
                            </form>
                        <?php else: ?>
                            <a class="view" href="/medan_umkm_connect/product-detail.php?id=<?= (int)$p['id'] ?>">Lihat Detail</a>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="home-section" id="pelaku">
        <div class="home-section-head">
            <div><h2>Sentra UMKM Medan</h2><p>Pelaku usaha yang telah terverifikasi</p></div>
            <a href="/medan_umkm_connect/seller/directory.php">Lihat Semua ›</a>
        </div>
        <div class="home-sellers">
            <?php foreach ($shops as $shop): ?>
                <a class="home-seller" href="/medan_umkm_connect/seller/directory.php">
                    <span class="home-seller-icon"><?= e(strtoupper(substr($shop['business_name'], 0, 1))) ?></span>
                    <span><b><?= e($shop['business_name']) ?> ✓</b>
                        <small><?= e($shop['city']) ?> · <?= (int)$shop['product_count'] ?> produk aktif</small></span>
                </a>
            <?php endforeach; ?>
            <?php if (!$shops): ?><div class="home-empty">Belum ada mitra UMKM terverifikasi.</div><?php endif; ?>
        </div>
    </section>

    <?php if ($role === 'guest'): ?>
        <section class="home-join">
                <h2>Gabung Bersama Medan UMKM Connect</h2>
                <p>Belanja produk lokal atau kembangkan usaha UMKM bersama kami.</p>
                <div class="home-join-actions">
                    <a href="/medan_umkm_connect/auth/login.php">Masuk Akun</a>
                    <a class="secondary" href="/medan_umkm_connect/auth/register_buyer.php">Daftar Pembeli</a>
                    <a class="secondary" href="/medan_umkm_connect/auth/register.php">Daftar UMKM</a>
                </div>
        </section>
    <?php endif; ?>

    <?php endif; // akhir tampilan publik untuk pembeli/tamu ?>

</main>

<?php if ($role !== 'seller'): ?>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
(function () {
    const mapElement = document.getElementById('home-umkm-map');
    if (!mapElement || typeof L === 'undefined') {
        if (mapElement) mapElement.textContent = 'Peta tidak dapat dimuat. Periksa koneksi internet.';
        return;
    }

    // Titik pusat kota Medan hanya sebagai posisi awal peta, bukan lokasi toko.
    const medanCenter = [3.5952, 98.6722];
    const map = L.map(mapElement, { scrollWheelZoom: false }).setView(medanCenter, 12);

    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; OpenStreetMap'
    }).addTo(map);

    const shopLocations = <?= json_encode(array_map(static function ($shop) {
        return [
            'name' => $shop['business_name'],
            'city' => $shop['city'],
            'address' => $shop['address'],
            'lat' => (float)$shop['map_lat'],
            'lng' => (float)$shop['map_lng']
        ];
    }, $mapShops), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

    shopLocations.forEach(function (shop) {
        if (!Number.isFinite(shop.lat) || !Number.isFinite(shop.lng)) return;
        if (shop.lat < -90 || shop.lat > 90 || shop.lng < -180 || shop.lng > 180) return;

        L.marker([shop.lat, shop.lng]).addTo(map).bindPopup(
            '<b>' + escapeHtml(shop.name) + '</b><br>' +
            escapeHtml(shop.address || shop.city || 'Kota Medan')
        );
    });

    const status = document.getElementById('home-location-status');
    const locateButton = document.getElementById('home-find-me');
    let userMarker = null;

    function locateUser() {
        if (!navigator.geolocation) {
            status.textContent = 'Browser tidak mendukung lokasi perangkat.';
            return;
        }
        status.textContent = 'Meminta izin lokasi perangkat...';
        navigator.geolocation.getCurrentPosition(function (position) {
            const point = [position.coords.latitude, position.coords.longitude];
            if (userMarker) map.removeLayer(userMarker);
            userMarker = L.circleMarker(point, {
                radius: 9, color: '#ffffff', weight: 3,
                fillColor: '#087b58', fillOpacity: 1
            }).addTo(map).bindPopup('Lokasi perangkat kamu');
            map.setView(point, 14);
            userMarker.openPopup();
            status.textContent = 'Lokasi perangkat berhasil ditemukan.';
        }, function () {
            status.textContent = 'Izin lokasi tidak diberikan. Peta tetap menampilkan Kota Medan.';
        }, { enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 });
    }

    locateButton.addEventListener('click', function (event) {
        event.preventDefault();
        locateUser();
    });

    function escapeHtml(value) {
        return String(value || '').replace(/[&<>"']/g, function (char) {
            return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[char]);
        });
    }
})();
</script>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>


