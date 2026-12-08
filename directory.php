
<?php
require_once __DIR__ . '/../config/database.php'; require_once __DIR__ . '/../includes/functions.php';
$shops=$pdo->query("SELECT s.*,COUNT(p.id) product_count FROM sellers s LEFT JOIN products p ON p.seller_id=s.id AND p.status='active' WHERE s.status='verified' GROUP BY s.id ORDER BY s.business_name")->fetchAll();
$pageTitle='Direktori UMKM'; require __DIR__ . '/../includes/header.php';
?>
<main class="container" style="padding-top:28px;min-height:65vh"><div class="section-heading"><div><h2>Direktori Pelaku UMKM</h2><p>Temukan usaha lokal Kota Medan</p></div><a href="/medan_umkm_connect/index.php">Beranda</a></div><div class="seller-strip"><?php foreach($shops as $s): ?><div class="seller-pill"><span class="seller-logo"><?= e(strtoupper(substr($s['business_name'],0,1))) ?></span><span><b><?= e($s['business_name']) ?></b><small><?= e($s['city']) ?> · <?= (int)$s['product_count'] ?> produk</small></span></div><?php endforeach; ?></div></main>
<?php require __DIR__ . '/../includes/footer.php'; ?>

