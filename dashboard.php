
<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_login();
$user = current_user();
if (($user['role'] ?? '') !== 'seller') {
    http_response_code(403);
    exit('Halaman khusus pelaku UMKM.');
}

$userId = (int)($user['id'] ?? 0);
$stmt = $pdo->prepare("SELECT * FROM sellers WHERE user_id = ? LIMIT 1");
$stmt->execute([$userId]);
$seller = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$seller) {
    exit('Profil UMKM tidak ditemukan.');
}

if (empty($_SESSION['seller_dashboard_csrf'])) {
    $_SESSION['seller_dashboard_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['seller_dashboard_csrf'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrf, $token)) {
        set_flash('Sesi formulir tidak valid. Silakan coba kembali.', 'error');
        header('Location: dashboard.php');
        exit;
    }

    $action = (string)($_POST['action'] ?? '');

    try {
        if ($action === 'save_location') {
            // Jika alamat utama kosong, gunakan teks pencarian alamat sebagai cadangan.
            $address = trim((string)($_POST['address'] ?? ''));
            if ($address === '') {
                $address = trim((string)($_POST['address_search'] ?? ''));
            }
            $district = trim((string)($_POST['district'] ?? ''));
            $kelurahan = trim((string)($_POST['kelurahan'] ?? ''));
            $city = trim((string)($_POST['city'] ?? 'Medan'));
            $latitudeRaw = trim((string)($_POST['latitude'] ?? ''));
            $longitudeRaw = trim((string)($_POST['longitude'] ?? ''));

            if ($address === '' || mb_strlen($address) > 2000) {
                throw new RuntimeException('Alamat usaha wajib diisi (maksimal 2.000 karakter).');
            }
            if ($city === '' || mb_strlen($city) > 100) {
                throw new RuntimeException('Kota/kabupaten wajib diisi.');
            }
            if (!is_numeric($latitudeRaw) || !is_numeric($longitudeRaw)) {
                throw new RuntimeException('Cari alamat atau tentukan titik lokasi pada peta terlebih dahulu.');
            }

            $latitude = (float)$latitudeRaw;
            $longitude = (float)$longitudeRaw;
            if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
                throw new RuntimeException('Koordinat lokasi tidak valid.');
            }

            $updateLocation = $pdo->prepare(
                "UPDATE sellers
                 SET address = ?, district = ?, kelurahan = ?, city = ?, latitude = ?, longitude = ?
                 WHERE id = ? AND user_id = ?"
            );
            $updateLocation->execute([
                $address,
                $district !== '' ? $district : null,
                $kelurahan !== '' ? $kelurahan : null,
                $city,
                $latitude,
                $longitude,
                (int)$seller['id'],
                $userId
            ]);

            // Verifikasi bahwa data lokasi benar-benar tersimpan pada profil penjual.
            $verifyLocation = $pdo->prepare(
                "SELECT address, district, kelurahan, city, latitude, longitude
                 FROM sellers
                 WHERE id = ? AND user_id = ?
                 LIMIT 1"
            );
            $verifyLocation->execute([(int)$seller['id'], $userId]);
            $savedLocation = $verifyLocation->fetch(PDO::FETCH_ASSOC);

            $locationSaved = $savedLocation
                && trim((string)($savedLocation['address'] ?? '')) === $address
                && trim((string)($savedLocation['city'] ?? '')) === $city
                && (string)($savedLocation['district'] ?? '') === ($district !== '' ? $district : '')
                && (string)($savedLocation['kelurahan'] ?? '') === ($kelurahan !== '' ? $kelurahan : '')
                && is_numeric($savedLocation['latitude'] ?? null)
                && is_numeric($savedLocation['longitude'] ?? null)
                && abs((float)$savedLocation['latitude'] - $latitude) < 0.0000002
                && abs((float)$savedLocation['longitude'] - $longitude) < 0.0000002;

            if (!$locationSaved) {
                throw new RuntimeException(
                    'Data lokasi belum tersimpan. Periksa kecocokan akun penjual dengan profil UMKM.'
                );
            }

            set_flash('Alamat dan titik lokasi usaha berhasil disimpan dan diverifikasi.', 'success');
            header('Location: dashboard.php#lokasi-usaha');
            exit;
        }

        throw new RuntimeException('Aksi formulir tidak dikenal.');
    } catch (Throwable $e) {
        set_flash(
            $e instanceof PDOException
                ? 'Database menolak penyimpanan lokasi: ' . $e->getMessage()
                : $e->getMessage(),
            'error'
        );
        header('Location: dashboard.php#lokasi-usaha');
        exit;
    }
}

$st = $pdo->prepare("SELECT * FROM products WHERE seller_id = ? ORDER BY created_at DESC");
$st->execute([(int)$seller['id']]);

$products = $st->fetchAll(PDO::FETCH_ASSOC);

// Statistik dashboard dihitung dari data produk milik penjual yang sedang login.
$productTotal = count($products);
$productActive = 0;
$productPending = 0;
foreach ($products as $productRow) {
    if (($productRow['status'] ?? '') === 'active') {
        $productActive++;
    } elseif (($productRow['status'] ?? '') === 'pending') {
        $productPending++;
    }
}
$displayName = trim((string)($user['name'] ?? 'Pelaku UMKM'));
if ($displayName === '') {
    $displayName = 'Pelaku UMKM';
}

$hasCoordinates = $seller['latitude'] !== null && $seller['longitude'] !== null
    && $seller['latitude'] !== '' && $seller['longitude'] !== '';
$initialLat = $hasCoordinates ? (float)$seller['latitude'] : 3.5952;
$initialLng = $hasCoordinates ? (float)$seller['longitude'] : 98.6722;
$pageTitle = 'Dashboard UMKM';
require __DIR__ . '/../includes/header.php';
?>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<style>
:root{--sd-green:#087b58;--sd-green-dark:#075b43;--sd-ink:#18372b;--sd-muted:#74847b;--sd-line:#e8eee9;--sd-soft:#f4f8f5}
.seller-dashboard{width:min(1120px,calc(100% - 32px));margin:26px auto 110px;color:var(--sd-ink)}
.sd-topline{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:17px}
.sd-topline small{color:var(--sd-muted);font-size:12px}
.sd-hero{position:relative;overflow:hidden;padding:24px;border:1px solid #dceee3;border-radius:22px;background:linear-gradient(118deg,#eaf8f0 0%,#f3f8ff 58%,#eff9f5 100%);box-shadow:0 8px 28px rgba(22,67,45,.055)}
.sd-hero:after{content:"";position:absolute;width:190px;height:190px;right:-65px;top:-90px;border-radius:50%;background:rgba(8,123,88,.07)}
.sd-hero-row{position:relative;z-index:1;display:flex;justify-content:space-between;gap:15px;align-items:flex-start}
.sd-chip-row{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:13px}
.sd-chip{display:inline-flex;align-items:center;gap:6px;padding:6px 10px;border-radius:30px;background:#d9f2e3;color:#126343;font-size:11px;font-weight:800}
.sd-chip.neutral{background:#fff0df;color:#865421}
.sd-hero h1{font-size:clamp(23px,3vw,30px);letter-spacing:-.8px;margin:0 0 6px;font-weight:850;color:#173c2d}
.sd-hero p{font-size:13px;color:#536b5d;margin:0}
.sd-open-state{display:flex;justify-content:space-between;align-items:center;gap:10px;margin-top:19px;padding:12px 14px;border:1px solid rgba(255,255,255,.9);border-radius:13px;background:rgba(255,255,255,.78);font-size:12px}
.sd-open-state strong{color:#087b58}
.sd-section-head{display:flex;align-items:center;justify-content:space-between;gap:10px;margin:27px 2px 13px}
.sd-section-head h2{margin:0;font-size:19px;letter-spacing:-.35px;color:#19392c}
.sd-section-head span{font-size:11px;color:var(--sd-muted)}
.sd-stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}
.sd-stat{background:#fff;border:1px solid var(--sd-line);border-radius:17px;padding:17px;box-shadow:0 5px 18px rgba(22,67,45,.035);min-width:0}
.sd-stat-icon{width:36px;height:36px;display:grid;place-items:center;border-radius:11px;background:#e3f6eb;color:#087b58;font-size:18px;margin-bottom:12px}
.sd-stat:nth-child(2) .sd-stat-icon{background:#fff0e9;color:#a54d32}
.sd-stat:nth-child(3) .sd-stat-icon{background:#fff3dc;color:#95621c}
.sd-stat strong{display:block;font-size:25px;line-height:1.1;letter-spacing:-.7px;color:#155c40}
.sd-stat:nth-child(2) strong{color:#9a4b32}.sd-stat:nth-child(3) strong{color:#8b641e}
.sd-stat span{display:block;font-size:12px;margin-top:5px;color:#314b3d}
.sd-stat small{display:block;margin-top:9px;font-size:10px;color:var(--sd-muted)}
.sd-panel{background:#fff;border:1px solid var(--sd-line);border-radius:19px;padding:20px;margin-top:14px;box-shadow:0 6px 22px rgba(22,67,45,.04)}
.sd-panel h2{font-size:17px;margin:0 0 7px;color:#193b2d;letter-spacing:-.25px}
.sd-muted{font-size:12px;line-height:1.65;color:var(--sd-muted);margin:0 0 14px}
.sd-action-row{display:flex;align-items:center;justify-content:space-between;gap:14px;padding:15px;border:1px solid #edf1ee;border-radius:15px;background:linear-gradient(110deg,#fff,#f8fbf9);text-decoration:none;color:inherit}
.sd-action-icon{width:47px;height:47px;display:grid;place-items:center;flex:none;border-radius:14px;background:#087b58;color:#fff;font-size:21px}
.sd-action-copy{flex:1;min-width:0}
.sd-action-copy b{display:block;font-size:13px}.sd-action-copy small{display:block;font-size:11px;color:var(--sd-muted);margin-top:4px;line-height:1.5}
.sd-arrow{width:30px;height:30px;border-radius:50%;display:grid;place-items:center;background:#eef4f0;color:#315c46;flex:none}
.sd-products{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}
.sd-product{overflow:hidden;min-width:0;border:1px solid #edf0ed;border-radius:14px;background:#fff}
.sd-product img,.sd-product-placeholder{width:100%;height:132px;object-fit:cover;display:grid;place-items:center;background:#edf6f0;color:#087b58;font-size:30px}
.sd-product-body{padding:11px}
.sd-product b{display:block;font-size:12px;line-height:1.4;min-height:34px}
.sd-product-price{display:block;font-size:11px;font-weight:800;color:#087b58;margin-top:6px}
.sd-product-status{display:inline-block;margin-top:7px;padding:4px 7px;border-radius:20px;background:#eef6f0;color:#47715a;font-size:9px}
.sd-button{display:inline-flex;align-items:center;justify-content:center;gap:7px;border:0;border-radius:11px;padding:11px 15px;background:linear-gradient(110deg,#087b58,#07936a);color:#fff;text-decoration:none;font-size:12px;font-weight:800;cursor:pointer;box-shadow:0 4px 12px rgba(8,123,88,.14)}
.sd-button:hover{filter:brightness(1.05)}
.sd-button:disabled{opacity:.65;cursor:wait}
.sd-button.secondary{background:#edf7f1;color:#087b58;box-shadow:none}
.sd-field{display:block;font-size:12px;font-weight:750;margin:13px 0 6px;color:#294638}
.sd-input{width:100%;box-sizing:border-box;padding:12px;border:1px solid #dfe8e1;border-radius:11px;background:#fff;color:#20352c;font:inherit;font-size:13px}
.sd-input:focus{outline:none;border-color:#15966d;box-shadow:0 0 0 3px rgba(21,150,109,.11)}
.sd-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}
.sd-search-row{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:8px}
.sd-help{background:#eff8f2;color:#496458;border:1px solid #deeee3;border-radius:11px;padding:12px;font-size:11px;line-height:1.6;margin:12px 0}
.sd-address-results{display:grid;gap:7px;margin:8px 0}
.sd-address-result{display:block;width:100%;padding:11px 12px;text-align:left;border:1px solid #dfe9e2;border-radius:10px;background:#fff;color:#294638;font:inherit;font-size:11px;line-height:1.5;cursor:pointer}
.sd-address-result:hover{border-color:#087b58;background:#f3faf5}
.sd-address-result strong{display:block;color:#087b58;margin-bottom:3px}
.sd-map{height:350px;border-radius:14px;border:1px solid #dfe9e2;margin-top:12px;z-index:1}
.sd-coordinate{font:11px monospace;color:#52665b;margin-top:9px;padding:9px 11px;background:#f6f9f6;border-radius:9px;overflow-wrap:anywhere}
.sd-empty{padding:22px;text-align:center;border:1px dashed #dbe7de;border-radius:13px;color:var(--sd-muted);font-size:12px}
@media(max-width:700px){.seller-dashboard{width:calc(100% - 24px);margin:17px auto 100px}.sd-hero{padding:19px;border-radius:18px}.sd-stats{gap:8px}.sd-stat{padding:13px}.sd-stat strong{font-size:22px}.sd-stat span{font-size:11px}.sd-products{gap:8px}.sd-product img,.sd-product-placeholder{height:100px}.sd-product-body{padding:9px}.sd-product b{font-size:11px}.sd-panel{padding:15px;border-radius:16px}.sd-grid{grid-template-columns:1fr}.sd-map{height:300px}.sd-form-grid{display:block}.sd-section-head h2{font-size:17px}}
@media(max-width:390px){.sd-stats{grid-template-columns:1fr}.sd-stat{display:grid;grid-template-columns:40px 1fr;column-gap:10px;align-items:center}.sd-stat-icon{grid-row:span 3;margin:0}.sd-stat strong{font-size:21px}.sd-products{grid-template-columns:repeat(2,minmax(0,1fr))}.sd-product:last-child:nth-child(odd){display:none}}
</style>

<main class="seller-dashboard">
    <div class="sd-topline">
        <small>Medan UMKM Connect · Area Penjual</small>
        <small><?= e($seller['city'] ?: 'Medan') ?>, Sumatera Utara</small>
    </div>

    <section class="sd-hero">
        <div class="sd-hero-row">
            <div>
                <div class="sd-chip-row">
                    <span class="sd-chip">✓ UMKM <?= e(ucfirst((string)$seller['status'])) ?></span>
                    <?php if (!empty($seller['city'])): ?>
                        <span class="sd-chip neutral"><?= e($seller['city']) ?></span>
                    <?php endif; ?>
                </div>
                <h1>Halo, <?= e($displayName) ?> 👋</h1>
                <p>🏪 <?= e($seller['business_name']) ?></p>
            </div>
        </div>
        <div class="sd-open-state">
            <span><strong>●</strong> Dashboard pengelolaan usaha</span>
            <a href="#lokasi-usaha" style="color:#087b58;text-decoration:none;font-weight:800">Atur lokasi ↓</a>
        </div>
    </section>

    <div class="sd-section-head">
        <h2>✦ Ringkasan Kinerja Usaha</h2>
        <span>Data saat ini</span>
    </div>
    <section class="sd-stats" aria-label="Ringkasan kinerja usaha">
        <div class="sd-stat">
            <div class="sd-stat-icon">▣</div>
            <strong><?= number_format($productTotal, 0, ',', '.') ?></strong>
            <span>Total Produk</span>
            <small>Semua produk milik toko</small>
        </div>
        <div class="sd-stat">
            <div class="sd-stat-icon">♧</div>
            <strong><?= number_format($productActive, 0, ',', '.') ?></strong>
            <span>Produk Aktif</span>
            <small>Produk yang tampil di katalog</small>
        </div>
        <div class="sd-stat">
            <div class="sd-stat-icon">◷</div>
            <strong><?= number_format($productPending, 0, ',', '.') ?></strong>
            <span>Menunggu Verifikasi</span>
            <small>Produk menunggu pemeriksaan admin</small>
        </div>
    </section>

    <div class="sd-section-head">
        <h2>Kelola Usaha &amp; Katalog</h2>
        <span>Kelola toko dari satu tempat</span>
    </div>

    <section class="sd-panel">
        <a class="sd-action-row" href="#lokasi-usaha">
            <span class="sd-action-icon">⌖</span>
            <span class="sd-action-copy">
                <b>Profil &amp; Lokasi Usaha</b>
                <small>Perbarui alamat dan titik lokasi toko pada peta</small>
            </span>
            <span class="sd-arrow">→</span>
        </a>
        <a class="sd-action-row" href="orders.php" style="margin-top:10px">
            <span class="sd-action-icon" style="background:#eaf4ff;color:#28618a">▤</span>
            <span class="sd-action-copy">
                <b>Kelola Pesanan Masuk</b>
                <small>Lihat dan tindak lanjuti pesanan dari pembeli</small>
            </span>
            <span class="sd-arrow">→</span>
        </a>
    </section>

    <section class="sd-panel" id="produk-saya">
        <div class="sd-section-head" style="margin:0 0 14px">
            <div>
                <h2>Katalog Produk Saya</h2>
                <p class="sd-muted" style="margin:4px 0 0"><?= number_format($productTotal, 0, ',', '.') ?> produk terdaftar</p>
            </div>
            <a class="sd-button" href="products.php">Kelola Produk →</a>
        </div>
        <?php if (!$products): ?>
            <div class="sd-empty">Belum ada produk. Tambahkan produk pertama tokomu.</div>
        <?php else: ?>
            <div class="sd-products">
                <?php foreach (array_slice($products, 0, 3) as $p): ?>
                    <article class="sd-product">
                        <?php if (!empty($p['image'])): ?>
                            <img src="<?= e($p['image']) ?>" alt="<?= e($p['name']) ?>" loading="lazy">
                        <?php else: ?>
                            <div class="sd-product-placeholder">♧</div>
                        <?php endif; ?>
                        <div class="sd-product-body">
                            <b><?= e($p['name']) ?></b>
                            <span class="sd-product-price"><?= rupiah($p['price']) ?></span>
                            <span class="sd-product-status"><?= e(ucfirst((string)$p['status'])) ?></span>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
            <?php if ($productTotal > 3): ?>
                <p class="sd-muted" style="margin:12px 0 0">Menampilkan 3 produk terbaru dari <?= number_format($productTotal, 0, ',', '.') ?> produk.</p>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <section class="sd-panel" id="lokasi-usaha">
        <h2>📍 Lokasi Usaha</h2>
        <p class="sd-muted">Alamat dan titik lokasi yang akurat membantu pembeli menemukan UMKM serta mendukung perhitungan pengiriman.</p>
        <form method="post" id="location-form">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="save_location">
            <label class="sd-field" for="address">Alamat lengkap usaha</label>
            <textarea class="sd-input" id="address" name="address" rows="3" maxlength="2000" required placeholder="Nama jalan, nomor, gedung atau patokan"><?= e($seller['address'] ?? '') ?></textarea>
            <div class="sd-grid">
                <div>
                    <label class="sd-field" for="kelurahan">Kelurahan</label>
                    <input class="sd-input" id="kelurahan" name="kelurahan" maxlength="100" value="<?= e($seller['kelurahan'] ?? '') ?>">
                </div>
                <div>
                    <label class="sd-field" for="district">Kecamatan</label>
                    <input class="sd-input" id="district" name="district" maxlength="100" value="<?= e($seller['district'] ?? '') ?>">
                </div>
                <div>
                    <label class="sd-field" for="city">Kota/Kabupaten</label>
                    <input class="sd-input" id="city" name="city" maxlength="100" value="<?= e($seller['city'] ?? 'Medan') ?>" required>
                </div>
            </div>
            <label class="sd-field" for="address-search">Cari alamat di peta</label>
            <div class="sd-search-row">
                <input class="sd-input" id="address-search" name="address_search" type="search" placeholder="Contoh: Jalan Gatot Subroto, Medan">
                <button class="sd-button" type="button" id="search-address">Cari Lokasi</button>
            </div>
            <div class="sd-help" id="map-message" role="status">Masukkan alamat singkat, misalnya Jl. Pimpinan No. 78. Sistem akan mencari alamat di wilayah kota yang dipilih.</div>
            <div id="address-results" class="sd-address-results" aria-live="polite"></div>
            <div id="seller-location-map" class="sd-map" aria-label="Peta pemilihan lokasi usaha"></div>
            <input type="hidden" name="latitude" id="latitude" value="<?= $hasCoordinates ? e((string)$seller['latitude']) : '' ?>">
            <input type="hidden" name="longitude" id="longitude" value="<?= $hasCoordinates ? e((string)$seller['longitude']) : '' ?>">
            <div class="sd-coordinate" id="coordinate-label"><?= $hasCoordinates ? 'Koordinat tersimpan: ' . e((string)$seller['latitude']) . ', ' . e((string)$seller['longitude']) : 'Koordinat belum ditentukan.' ?></div>
            <button class="sd-button" type="submit" style="margin-top:15px;width:100%">Simpan Alamat dan Titik Lokasi</button>
        </form>
    </section>


</main>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
(() => {
    const mapElement = document.getElementById('seller-location-map');
    if (!mapElement || typeof L === 'undefined') {
        document.getElementById('map-message').textContent = 'Peta gagal dimuat. Periksa koneksi internet lalu muat ulang halaman.';
        return;
    }

    const initialLat = <?= json_encode($initialLat) ?>;
    const initialLng = <?= json_encode($initialLng) ?>;
    const hasSavedPoint = <?= $hasCoordinates ? 'true' : 'false' ?>;
    const map = L.map(mapElement).setView([initialLat, initialLng], hasSavedPoint ? 16 : 12);

    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>'
    }).addTo(map);

    let marker = null;
    const latInput = document.getElementById('latitude');
    const lngInput = document.getElementById('longitude');
    const coordinateLabel = document.getElementById('coordinate-label');
    const message = document.getElementById('map-message');

    function setPoint(lat, lng, zoom = 16) {
        const latitude = Number(lat);
        const longitude = Number(lng);
        if (!Number.isFinite(latitude) || !Number.isFinite(longitude) || latitude < -90 || latitude > 90 || longitude < -180 || longitude > 180) {
            message.textContent = 'Koordinat dari hasil pencarian tidak valid.';
            return;
        }
        latInput.value = latitude.toFixed(7);
        lngInput.value = longitude.toFixed(7);
        coordinateLabel.textContent = `Titik terpilih: ${latitude.toFixed(7)}, ${longitude.toFixed(7)}`;
        if (!marker) marker = L.marker([latitude, longitude], {draggable: true}).addTo(map);
        else marker.setLatLng([latitude, longitude]);
        marker.off('dragend');
        marker.on('dragend', event => {
            const point = event.target.getLatLng();
            setPoint(point.lat, point.lng, map.getZoom());
            message.textContent = 'Pin dipindahkan. Periksa kembali posisinya sebelum menyimpan.';
        });
        map.setView([latitude, longitude], zoom);
    }

    if (hasSavedPoint) setPoint(initialLat, initialLng, 16);
    map.on('click', event => {
        setPoint(event.latlng.lat, event.latlng.lng, map.getZoom());
        message.textContent = 'Titik lokasi dipilih dari peta. Kamu masih bisa menggeser pin.';
    });

    const resultsContainer = document.getElementById('address-results');

    function normalizeAddress(value) {
        return value
            .replace(/\bjl\.?\s*/gi, 'Jalan ')
            .replace(/\bjln\.?\s*/gi, 'Jalan ')
            .replace(/\bno\.?\s*/gi, 'Nomor ')
            .replace(/\s+/g, ' ')
            .trim();
    }

    async function nominatimSearch(searchText, city) {
        const params = new URLSearchParams({
            q: `${searchText}, ${city}, Sumatera Utara, Indonesia`,
            format: 'jsonv2',
            limit: '5',
            countrycodes: 'id',
            addressdetails: '1'
        });
        const response = await fetch(`https://nominatim.openstreetmap.org/search?${params.toString()}`, {
            headers: {'Accept': 'application/json'}
        });
        if (!response.ok) throw new Error('Layanan pencarian alamat sedang tidak tersedia.');
        return response.json();
    }

    function showAddressResults(results) {
        resultsContainer.replaceChildren();
        results.forEach((result, index) => {
            const option = document.createElement('button');
            option.type = 'button';
            option.className = 'sd-address-result';
            const heading = document.createElement('strong');
            heading.textContent = `Pilihan ${index + 1} · ${result.type || result.class || 'Lokasi'}`;
            const detail = document.createElement('span');
            detail.textContent = result.display_name || 'Lokasi pada peta';
            option.append(heading, detail);
            option.addEventListener('click', () => {
                setPoint(result.lat, result.lon, 17);
                message.textContent = 'Lokasi dipilih. Periksa pin pada peta; jika nomor rumah belum tepat, geser pin ke posisi usaha.';
                resultsContainer.replaceChildren();
            });
            resultsContainer.appendChild(option);
        });
    }

    async function searchAddress() {
        const rawQuery = document.getElementById('address-search').value.trim() || document.getElementById('address').value.trim();
        const query = normalizeAddress(rawQuery);
        const city = document.getElementById('city').value.trim() || 'Medan';
        if (!query) {
            message.textContent = 'Masukkan alamat yang ingin dicari terlebih dahulu.';
            return;
        }

        const button = document.getElementById('search-address');
        button.disabled = true;
        button.textContent = 'Mencari…';
        message.textContent = 'Sedang mencari alamat. Mohon tunggu.';
        resultsContainer.replaceChildren();

        try {
            // Pencarian pertama memakai alamat lengkap, termasuk nomor rumah.
            let results = await nominatimSearch(query, city);

            // Jika nomor rumah tidak terdaftar di peta, coba cari nama jalannya saja.
            if (!Array.isArray(results) || results.length === 0) {
                const streetOnly = query
                    .replace(/,?\s*(nomor|no\.?|number)\s*[^,]+/i, '')
                    .replace(/,?\s*(rt\.?|rw\.?)\s*[^,]+/i, '')
                    .trim();
                if (streetOnly && streetOnly.toLowerCase() !== query.toLowerCase()) {
                    message.textContent = 'Nomor rumah belum ditemukan. Mencari nama jalannya…';
                    await new Promise(resolve => setTimeout(resolve, 1100));
                    results = await nominatimSearch(streetOnly, city);
                }
            }

            if (!Array.isArray(results) || results.length === 0) {
                message.textContent = 'Alamat belum ditemukan oleh data peta. Coba nama jalan dan kecamatan, atau klik peta untuk menentukan titik secara manual.';
                return;
            }

            showAddressResults(results);
            message.textContent = `Ditemukan ${results.length} pilihan lokasi. Pilih hasil yang paling sesuai; nomor rumah mungkin perlu disesuaikan dengan menggeser pin.`;
        } catch (error) {
            message.textContent = error.message || 'Pencarian gagal. Silakan coba kembali atau pilih titik secara manual.';
        } finally {
            button.disabled = false;
            button.textContent = 'Cari Lokasi';
        }
    }

    document.getElementById('search-address').addEventListener('click', searchAddress);
    document.getElementById('address-search').addEventListener('keydown', event => {
        if (event.key === 'Enter') {
            event.preventDefault();
            searchAddress();
        }
    });
    document.getElementById('location-form').addEventListener('submit', event => {
        const addressField = document.getElementById('address');
        const searchField = document.getElementById('address-search');
        // Teks pencarian menjadi alamat utama bila kolom alamat belum diisi.
        if (!addressField.value.trim() && searchField.value.trim()) {
            addressField.value = searchField.value.trim();
        }
        if (!latInput.value || !lngInput.value) {
            event.preventDefault();
            message.textContent = 'Tentukan titik lokasi terlebih dahulu dengan mencari alamat atau mengeklik peta.';
        } else if (!addressField.value.trim()) {
            event.preventDefault();
            addressField.focus();
            message.textContent = 'Isi alamat usaha atau ketik alamat pada kolom pencarian peta terlebih dahulu.';
        } else {
            const submitButton = document.querySelector('#location-form button[type="submit"]');
            if (submitButton) {
                submitButton.disabled = true;
                submitButton.textContent = 'Menyimpan lokasi…';
            }
        }
    });
    setTimeout(() => map.invalidateSize(), 250);
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>

