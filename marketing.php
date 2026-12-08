
<?php
declare(strict_types=1);

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/functions.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_login();
$user = current_user();
if (($user['role'] ?? '') !== 'seller') {
    http_response_code(403);
    exit('Halaman khusus pelaku UMKM.');
}

$sellerStmt = $pdo->prepare('SELECT id, business_name, status FROM sellers WHERE user_id = ? LIMIT 1');
$sellerStmt->execute([(int)$user['id']]);
$seller = $sellerStmt->fetch(PDO::FETCH_ASSOC);
if (!$seller) {
    http_response_code(404);
    exit('Profil UMKM tidak ditemukan.');
}
$sellerId = (int)$seller['id'];

if (empty($_SESSION['marketing_csrf'])) {
    $_SESSION['marketing_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['marketing_csrf'];
$message = '';
$error = '';

$period = (string)($_GET['periode'] ?? '7hari');
$periodOptions = ['7hari' => 7, '30hari' => 30, 'bulan' => 0];
if (!array_key_exists($period, $periodOptions)) {
    $period = '7hari';
}
if ($period === 'bulan') {
    $startDate = date('Y-m-01');
    $previousStart = date('Y-m-01', strtotime('first day of last month'));
    $previousEnd = date('Y-m-t', strtotime('last month'));
} else {
    $days = $periodOptions[$period];
    $startDate = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
    $previousStart = date('Y-m-d', strtotime('-' . ($days * 2 - 1) . ' days'));
    $previousEnd = date('Y-m-d', strtotime('-' . $days . ' days'));
}
$today = date('Y-m-d');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        exit('Token keamanan tidak valid. Muat ulang halaman.');
    }

    $offlinePercentage = filter_var($_POST['offline_percentage'] ?? null, FILTER_VALIDATE_INT);
    $monthlyBudget = filter_var($_POST['monthly_budget'] ?? null, FILTER_VALIDATE_INT);
    $targets = $_POST['target_customers'] ?? [];
    $focusProductId = filter_var($_POST['focus_product_id'] ?? null, FILTER_VALIDATE_INT);
    $allowedBudgets = [0, 500000, 1000000];
    $allowedTargets = ['medan_kota', 'kampus_usu', 'wisatawan', 'medan_barat'];

    if ($offlinePercentage === false || $offlinePercentage < 0 || $offlinePercentage > 100 ||
        $monthlyBudget === false || !in_array($monthlyBudget, $allowedBudgets, true) ||
        !is_array($targets)) {
        $error = 'Data pemasaran tidak valid. Periksa kembali isian formulir.';
    } else {
        $targets = array_values(array_unique(array_filter($targets, static function ($value) use ($allowedTargets) {
            return is_string($value) && in_array($value, $allowedTargets, true);
        })));

        if ($focusProductId) {
            $checkProduct = $pdo->prepare("SELECT id FROM products WHERE id = ? AND seller_id = ? AND status = 'active' LIMIT 1");
            $checkProduct->execute([$focusProductId, $sellerId]);
            if (!$checkProduct->fetchColumn()) {
                $error = 'Produk fokus tidak ditemukan atau bukan milik toko kamu.';
            }
        } else {
            $focusProductId = null;
        }

        if ($error === '') {
            $save = $pdo->prepare(
                'INSERT INTO seller_marketing_settings
                    (seller_id, offline_percentage, monthly_budget, target_customers, focus_product_id)
                 VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    offline_percentage = VALUES(offline_percentage),
                    monthly_budget = VALUES(monthly_budget),
                    target_customers = VALUES(target_customers),
                    focus_product_id = VALUES(focus_product_id),
                    updated_at = CURRENT_TIMESTAMP'
            );
            $save->execute([$sellerId, $offlinePercentage, $monthlyBudget, implode(',', $targets), $focusProductId]);
            $message = 'Data pemasaran berhasil disimpan.';
        }
    }
}

// Statistik produk aktif berasal langsung dari katalog milik seller yang login.
$productStats = $pdo->prepare("SELECT COUNT(*) FROM products WHERE seller_id = ? AND status = 'active'");
$productStats->execute([$sellerId]);
$activeProducts = (int)$productStats->fetchColumn();

// Kunjungan dihitung unik per sesi per toko per hari pada halaman profil publik.
$visitorStats = $pdo->prepare('SELECT COUNT(*) FROM seller_profile_visits WHERE seller_id = ? AND visit_date BETWEEN ? AND ?');
$visitorStats->execute([$sellerId, $startDate, $today]);
$visitors = (int)$visitorStats->fetchColumn();
$previousVisitorStats = $pdo->prepare('SELECT COUNT(*) FROM seller_profile_visits WHERE seller_id = ? AND visit_date BETWEEN ? AND ?');
$previousVisitorStats->execute([$sellerId, $previousStart, $previousEnd]);
$previousVisitors = (int)$previousVisitorStats->fetchColumn();

// Transaksi menghitung pesanan toko yang tidak dibatalkan, bukan jumlah item produk.
$orderStats = $pdo->prepare("SELECT COUNT(*) AS total_orders,
    SUM(status IN ('delivered','completed')) AS completed_orders
    FROM seller_orders WHERE seller_id = ? AND DATE(created_at) BETWEEN ? AND ? AND status <> 'cancelled'");
$orderStats->execute([$sellerId, $startDate, $today]);
$orderData = $orderStats->fetch(PDO::FETCH_ASSOC) ?: [];
$totalOrders = (int)($orderData['total_orders'] ?? 0);
$completedOrders = (int)($orderData['completed_orders'] ?? 0);
$completionRate = $totalOrders > 0 ? round(($completedOrders / $totalOrders) * 100) : 0;

$previousOrderStats = $pdo->prepare("SELECT COUNT(*) FROM seller_orders WHERE seller_id = ? AND DATE(created_at) BETWEEN ? AND ? AND status <> 'cancelled'");
$previousOrderStats->execute([$sellerId, $previousStart, $previousEnd]);
$previousOrders = (int)$previousOrderStats->fetchColumn();

// Data harian untuk grafik: sumbernya sama dengan statistik kartu di atas.
$dailyVisitorsStmt = $pdo->prepare(
    'SELECT visit_date AS metric_date, COUNT(*) AS total
     FROM seller_profile_visits
     WHERE seller_id = ? AND visit_date BETWEEN ? AND ?
     GROUP BY visit_date ORDER BY visit_date'
);
$dailyVisitorsStmt->execute([$sellerId, $startDate, $today]);
$dailyVisitorsRows = $dailyVisitorsStmt->fetchAll(PDO::FETCH_ASSOC);
$dailyVisitorsMap = [];
foreach ($dailyVisitorsRows as $row) {
    $dailyVisitorsMap[(string)$row['metric_date']] = (int)$row['total'];
}

$dailyOrdersStmt = $pdo->prepare(
    "SELECT DATE(created_at) AS metric_date, COUNT(*) AS total
     FROM seller_orders
     WHERE seller_id = ? AND DATE(created_at) BETWEEN ? AND ? AND status <> 'cancelled'
     GROUP BY DATE(created_at) ORDER BY DATE(created_at)"
);
$dailyOrdersStmt->execute([$sellerId, $startDate, $today]);
$dailyOrdersRows = $dailyOrdersStmt->fetchAll(PDO::FETCH_ASSOC);
$dailyOrdersMap = [];
foreach ($dailyOrdersRows as $row) {
    $dailyOrdersMap[(string)$row['metric_date']] = (int)$row['total'];
}

$chartLabels = [];
$chartVisitors = [];
$chartOrders = [];
$chartDate = new DateTimeImmutable($startDate);
$chartLastDate = new DateTimeImmutable($today);
while ($chartDate <= $chartLastDate) {
    $dateKey = $chartDate->format('Y-m-d');
    $chartLabels[] = $chartDate->format('d/m');
    $chartVisitors[] = $dailyVisitorsMap[$dateKey] ?? 0;
    $chartOrders[] = $dailyOrdersMap[$dateKey] ?? 0;
    $chartDate = $chartDate->modify('+1 day');
}

$productsStmt = $pdo->prepare("SELECT id, name FROM products WHERE seller_id = ? AND status = 'active' ORDER BY name ASC");
$productsStmt->execute([$sellerId]);
$products = $productsStmt->fetchAll(PDO::FETCH_ASSOC);

$settingsStmt = $pdo->prepare('SELECT * FROM seller_marketing_settings WHERE seller_id = ? LIMIT 1');
$settingsStmt->execute([$sellerId]);
$settings = $settingsStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$savedTargets = !empty($settings['target_customers']) ? explode(',', (string)$settings['target_customers']) : [];
$offlinePercentage = (int)($settings['offline_percentage'] ?? 65);
$monthlyBudget = (int)($settings['monthly_budget'] ?? 500000);
$focusProductId = (int)($settings['focus_product_id'] ?? 0);

$periodLabels = ['7hari' => '7 Hari Terakhir', '30hari' => '30 Hari Terakhir', 'bulan' => 'Bulan Ini'];
$pageTitle = 'Pemasaran UMKM';
require __DIR__ . '/includes/header.php';
?>
<style>
.marketing-shell{width:min(1180px,calc(100% - 28px));margin:26px auto 110px;color:var(--ink,#20352c)}
.marketing-hero{padding:25px;border-radius:20px;background:linear-gradient(115deg,#e7f7ef,#edf1ff);border:1px solid #e3eee7;margin-bottom:22px}
.marketing-hero .pill{display:inline-block;padding:6px 10px;border-radius:30px;background:#fff;color:#087b58;font-size:10px;font-weight:800}
.marketing-hero h1{font-size:25px;margin:13px 0 6px}.marketing-hero p{margin:0;color:#6b7b71;font-size:13px}
.marketing-head{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin:20px 0 13px}
.marketing-head h2{font-size:20px;margin:0}.marketing-head p{font-size:12px;color:#819087;margin:5px 0 0}
.marketing-period{padding:9px 12px;border:1px solid #dce8df;border-radius:10px;background:#fff;color:#315b46;font:inherit;font-size:12px}
.marketing-stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:15px}
.marketing-stat,.marketing-panel{background:#fff;border:1px solid #e7eee8;border-radius:16px;padding:19px;box-shadow:0 5px 18px #173b2a08}
.marketing-stat .ico{width:38px;height:38px;display:grid;place-items:center;border-radius:12px;background:#e7f6ed;color:#087b58;font-size:18px;margin-bottom:13px}
.marketing-stat strong{display:block;font-size:29px;color:#075d43;line-height:1.2}.marketing-stat span{display:block;font-size:12px;margin-top:4px}.marketing-stat small{display:block;color:#829087;font-size:10px;margin-top:7px}
.marketing-panel{margin-top:17px}.marketing-panel h2{font-size:17px;margin:0 0 7px}.marketing-panel>p{font-size:12px;color:#7b8980;margin:0 0 17px}
.marketing-form{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:15px}.marketing-field label{display:block;font-size:12px;font-weight:700;margin-bottom:7px}.marketing-field input[type=number],.marketing-field select{width:100%;padding:12px;border:1px solid #dfe8e1;border-radius:10px;background:#fff;font:inherit;font-size:13px}.marketing-full{grid-column:1/-1}
.marketing-targets{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:9px}.marketing-targets label{display:flex;align-items:center;gap:8px;padding:12px;border-radius:10px;background:#f5f8f6;font-size:12px;font-weight:500;margin:0}
.marketing-submit{border:0;border-radius:11px;background:linear-gradient(110deg,#087b58,#07936a);color:#fff;padding:14px;font-size:13px;font-weight:800;cursor:pointer}
.marketing-alert{padding:12px 14px;border-radius:10px;margin:12px 0;font-size:12px}.marketing-alert.success{background:#e8f7ee;color:#176b45}.marketing-alert.error{background:#fff0ed;color:#a43b2d}
.marketing-foot{font-size:10px;color:#87948b;margin-top:12px;line-height:1.6}
@media(max-width:700px){.marketing-shell{width:calc(100% - 20px);margin-top:16px}.marketing-stats{gap:8px}.marketing-stat{padding:12px}.marketing-stat strong{font-size:23px}.marketing-stat span{font-size:10px}.marketing-stat small{font-size:9px}.marketing-form{grid-template-columns:1fr}.marketing-full{grid-column:auto}.marketing-targets{grid-template-columns:1fr}.marketing-hero{padding:19px}.marketing-hero h1{font-size:21px}}
</style>
<main class="marketing-shell">
    <section class="marketing-hero">
        <span class="pill">Panel Pemasaran UMKM · <?= e(ucfirst((string)$seller['status'])) ?></span>
        <h1>Halo, <?= e($user['name'] ?? 'Mitra UMKM') ?> 👋</h1>
        <p><?= e($seller['business_name']) ?> · Pantau kinerja usaha dan simpan rencana pemasaran dari satu halaman.</p>
    </section>

    <?php if ($message): ?><div class="marketing-alert success" role="status"><?= e($message) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="marketing-alert error" role="alert"><?= e($error) ?></div><?php endif; ?>

    <div class="marketing-head">
        <div><h2>Ringkasan Kinerja Usaha</h2><p>Statistik dihitung dari data toko di database.</p></div>
        <form method="get"><select class="marketing-period" name="periode" aria-label="Pilih periode" onchange="this.form.submit()"><?php foreach ($periodLabels as $key => $label): ?><option value="<?= e($key) ?>" <?= $period === $key ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></form>
    </div>

    <section class="marketing-stats">
        <article class="marketing-stat"><div class="ico">▣</div><strong><?= number_format($activeProducts, 0, ',', '.') ?></strong><span>Produk Aktif</span><small>Produk berstatus aktif di katalog toko</small></article>
        <article class="marketing-stat"><div class="ico">♙</div><strong><?= number_format($visitors, 0, ',', '.') ?></strong><span>Pengunjung Profil</span><small>Kunjungan unik per sesi per hari pada profil publik</small></article>
        <article class="marketing-stat"><div class="ico">✓</div><strong><?= number_format($totalOrders, 0, ',', '.') ?></strong><span>Transaksi Toko</span><small><?= $completionRate ?>% diterima/selesai · <?= number_format($completedOrders, 0, ',', '.') ?> pesanan</small></article>
    </section>
    <p class="marketing-foot">Periode: <?= e($periodLabels[$period]) ?>. Perbandingan periode sebelumnya: pengunjung <?= number_format($previousVisitors, 0, ',', '.') ?> dan transaksi <?= number_format($previousOrders, 0, ',', '.') ?>. Kunjungan mulai tercatat setelah fitur pencatatan ini dipasang; data pengunjung lama tidak dapat dibuat kembali.</p>

    <section class="marketing-panel">
        <h2>Input &amp; Update Data Pemasaran</h2>
        <p>Data ini disimpan untuk membantu toko merencanakan promosi. Isian bukan data penjualan aktual.</p>
        <form class="marketing-form" method="post">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <div class="marketing-field"><label for="offline_percentage">Proporsi penjualan offline (%)</label><input id="offline_percentage" type="number" name="offline_percentage" min="0" max="100" value="<?= $offlinePercentage ?>" required></div>
            <div class="marketing-field"><label for="monthly_budget">Anggaran promosi per bulan</label><select id="monthly_budget" name="monthly_budget"><option value="0" <?= $monthlyBudget === 0 ? 'selected' : '' ?>>Di bawah Rp 500 ribu</option><option value="500000" <?= $monthlyBudget === 500000 ? 'selected' : '' ?>>Rp 500 ribu – Rp 1 juta</option><option value="1000000" <?= $monthlyBudget === 1000000 ? 'selected' : '' ?>>Di atas Rp 1 juta</option></select></div>
            <div class="marketing-field marketing-full"><label>Target pelanggan</label><div class="marketing-targets">
                <?php $targetOptions = ['medan_kota'=>'Medan Petisah & Kota','kampus_usu'=>'Medan Baru / Kampus USU','wisatawan'=>'Wisatawan luar kota','medan_barat'=>'Medan Barat & Sekitar']; foreach ($targetOptions as $key => $label): ?>
                    <label><input type="checkbox" name="target_customers[]" value="<?= e($key) ?>" <?= in_array($key, $savedTargets, true) ? 'checked' : '' ?>> <?= e($label) ?></label>
                <?php endforeach; ?>
            </div></div>
            <div class="marketing-field marketing-full"><label for="focus_product_id">Fokus produk bulan ini</label><select id="focus_product_id" name="focus_product_id"><option value="0">Belum memilih produk</option><?php foreach ($products as $product): ?><option value="<?= (int)$product['id'] ?>" <?= $focusProductId === (int)$product['id'] ? 'selected' : '' ?>><?= e($product['name']) ?></option><?php endforeach; ?></select></div>
            <button class="marketing-submit marketing-full" type="submit">✦ Simpan Data Pemasaran</button>
        </form>
    </section>
    <section class="marketing-panel marketing-chart-panel">
        <div class="marketing-chart-heading">
            <div><h2>Grafik Kinerja Usaha</h2><p>Pergerakan pengunjung profil dan transaksi toko per hari.</p></div>
            <div class="marketing-chart-legend"><span><i class="legend-dot visitors"></i>Pengunjung</span><span><i class="legend-dot orders"></i>Transaksi</span></div>
        </div>
        <div class="marketing-chart-wrap">
            <canvas id="marketingPerformanceChart" role="img" aria-label="Grafik pengunjung profil dan transaksi toko"></canvas>
            <div id="marketingChartTooltip" class="marketing-chart-tooltip" hidden></div>
        </div>
        <p class="marketing-foot">Grafik menggunakan data kunjungan profil dan pesanan toko yang tercatat di database. Hari tanpa aktivitas ditampilkan sebagai nol. Data pengunjung hanya tersedia sejak pencatatan kunjungan diaktifkan.</p>
    </section>
</main>
<style>
.marketing-chart-heading{display:flex;justify-content:space-between;align-items:flex-start;gap:14px;flex-wrap:wrap;margin-bottom:12px}
.marketing-chart-heading h2{margin-bottom:5px}.marketing-chart-heading p{margin:0!important}
.marketing-chart-legend{display:flex;gap:15px;flex-wrap:wrap;font-size:11px;color:#66766d;padding-top:3px}
.marketing-chart-legend span{display:inline-flex;align-items:center;gap:6px}
.legend-dot{width:9px;height:9px;border-radius:50%;display:inline-block}.legend-dot.visitors{background:#087b58}.legend-dot.orders{background:#e4a044}
.marketing-chart-wrap{height:300px;position:relative;width:100%}
#marketingPerformanceChart{display:block;width:100%;height:100%}
.marketing-chart-tooltip{position:absolute;z-index:2;pointer-events:none;background:#183b2d;color:#fff;border-radius:9px;padding:8px 10px;font-size:11px;line-height:1.6;box-shadow:0 5px 16px #102b1e30;white-space:nowrap}
@media(max-width:600px){.marketing-chart-wrap{height:245px}.marketing-chart-heading{display:block}.marketing-chart-legend{margin-top:10px}}
</style>
<script>
(() => {
    const canvas = document.getElementById('marketingPerformanceChart');
    if (!canvas) return;
    const context = canvas.getContext('2d');
    const tooltip = document.getElementById('marketingChartTooltip');
    const labels = <?= json_encode($chartLabels, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const visitors = <?= json_encode($chartVisitors, JSON_NUMERIC_CHECK) ?>;
    const orders = <?= json_encode($chartOrders, JSON_NUMERIC_CHECK) ?>;
    let hitPoints = [];
    const colors = { visitors: '#087b58', orders: '#e4a044', grid: '#e8eee9', text: '#829087' };

    function drawChart() {
        const rect = canvas.getBoundingClientRect();
        const dpr = Math.max(1, window.devicePixelRatio || 1);
        const width = Math.max(280, rect.width);
        const height = Math.max(200, rect.height);
        canvas.width = Math.round(width * dpr);
        canvas.height = Math.round(height * dpr);
        context.setTransform(dpr, 0, 0, dpr, 0, 0);
        context.clearRect(0, 0, width, height);

        const left = 38, right = 14, top = 16, bottom = 34;
        const plotWidth = width - left - right;
        const plotHeight = height - top - bottom;
        const maxValue = Math.max(4, ...visitors, ...orders);
        const maxScale = Math.ceil(maxValue / 4) * 4;
        const xAt = i => left + (labels.length <= 1 ? plotWidth / 2 : (i / (labels.length - 1)) * plotWidth);
        const yAt = value => top + plotHeight - (value / maxScale) * plotHeight;

        context.font = '10px Arial';
        context.textAlign = 'right';
        context.textBaseline = 'middle';
        context.fillStyle = colors.text;
        for (let tick = 0; tick <= 4; tick++) {
            const value = (maxScale / 4) * tick;
            const y = yAt(value);
            context.strokeStyle = colors.grid;
            context.lineWidth = 1;
            context.beginPath(); context.moveTo(left, y); context.lineTo(width - right, y); context.stroke();
            context.fillText(String(value), left - 9, y);
        }

        const labelStep = Math.max(1, Math.ceil(labels.length / 7));
        context.textAlign = 'center';
        context.textBaseline = 'top';
        labels.forEach((label, i) => {
            if (i % labelStep === 0 || i === labels.length - 1) {
                context.fillText(label, xAt(i), height - bottom + 11);
            }
        });

        hitPoints = [];
        const drawSeries = (values, color, key) => {
            context.strokeStyle = color;
            context.lineWidth = 2.5;
            context.lineJoin = 'round';
            context.lineCap = 'round';
            context.beginPath();
            values.forEach((value, i) => {
                const x = xAt(i), y = yAt(value);
                if (i === 0) context.moveTo(x, y); else context.lineTo(x, y);
                hitPoints.push({x, y, index:i, key, value});
            });
            context.stroke();
            values.forEach((value, i) => {
                const x = xAt(i), y = yAt(value);
                context.beginPath(); context.arc(x, y, 3.5, 0, Math.PI * 2);
                context.fillStyle = '#fff'; context.fill();
                context.lineWidth = 2; context.strokeStyle = color; context.stroke();
            });
        };
        drawSeries(visitors, colors.visitors, 'Pengunjung');
        drawSeries(orders, colors.orders, 'Transaksi');
    }

    canvas.addEventListener('mousemove', event => {
        if (!hitPoints.length) return;
        const rect = canvas.getBoundingClientRect();
        const x = event.clientX - rect.left;
        const nearest = hitPoints.reduce((best, point) => Math.abs(point.x - x) < Math.abs(best.x - x) ? point : best, hitPoints[0]);
        const sameDay = hitPoints.filter(point => point.index === nearest.index);
        tooltip.innerHTML = '<strong>' + labels[nearest.index] + '</strong><br>Pengunjung: ' + (sameDay.find(p => p.key === 'Pengunjung')?.value ?? 0) + '<br>Transaksi: ' + (sameDay.find(p => p.key === 'Transaksi')?.value ?? 0);
        tooltip.hidden = false;
        const tipLeft = Math.min(Math.max(8, nearest.x + 12), rect.width - 125);
        const tipTop = Math.max(4, nearest.y - 48);
        tooltip.style.left = tipLeft + 'px'; tooltip.style.top = tipTop + 'px';
    });
    canvas.addEventListener('mouseleave', () => { tooltip.hidden = true; });
    if ('ResizeObserver' in window) new ResizeObserver(drawChart).observe(canvas.parentElement);
    else window.addEventListener('resize', drawChart);
    drawChart();
})();
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>

