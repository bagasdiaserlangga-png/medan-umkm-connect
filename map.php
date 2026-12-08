
<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/functions.php';

$pageTitle = 'Peta UMKM';

// Periksa nama kolom koordinat agar halaman tetap aman jika migrasi belum dijalankan.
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

$shops = [];
$hasCoordinates = $latColumn !== null && $lngColumn !== null;

if ($hasCoordinates) {
    // Nama kolom berasal dari hasil pemeriksaan struktur tabel, bukan input pengguna.
    $latSql = '`' . $latColumn . '`';
    $lngSql = '`' . $lngColumn . '`';
    $sql = "SELECT id, business_name, city, district, kelurahan, address,
                   {$latSql} AS map_lat, {$lngSql} AS map_lng
            FROM sellers
            WHERE status = 'verified'
              AND {$latSql} IS NOT NULL
              AND {$lngSql} IS NOT NULL
              AND {$latSql} BETWEEN -90 AND 90
              AND {$lngSql} BETWEEN -180 AND 180
            ORDER BY is_featured DESC, business_name ASC";
    $shops = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

require __DIR__ . '/includes/header.php';
?>

<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<style>
    .umkm-map-page{width:min(1180px,calc(100% - 32px));margin:24px auto 48px;color:var(--ink,#20352c)}
    .umkm-map-heading{display:flex;justify-content:space-between;align-items:flex-end;gap:16px;margin-bottom:16px}
    .umkm-map-heading h1{margin:0;font-size:clamp(22px,3vw,30px)}
    .umkm-map-heading p{margin:6px 0 0;color:#7d8b83;font-size:13px}
    .umkm-map-actions{display:flex;gap:8px;flex-wrap:wrap}
    .umkm-map-button{border:0;border-radius:10px;padding:10px 13px;background:#087b58;color:#fff;font-weight:700;font-size:12px;cursor:pointer}
    .umkm-map-button.secondary{background:#eaf5ef;color:#087b58}
    .umkm-map-card{overflow:hidden;border:1px solid #e5ece7;border-radius:18px;background:#fff;box-shadow:0 6px 20px #183b2e0b}
    #umkm-real-map{height:clamp(360px,58vh,620px);width:100%;background:#e8f0ed;z-index:1}
    .umkm-map-status{padding:12px 15px;background:#f7faf8;color:#68786e;font-size:12px;line-height:1.5}
    .umkm-map-list{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;margin-top:16px}
    .umkm-map-shop{padding:14px;border:1px solid #e7eee9;border-radius:14px;background:#fff;min-width:0}
    .umkm-map-shop h3{margin:0 0 5px;font-size:14px}
    .umkm-map-shop p{margin:0;color:#7d8b83;font-size:11px;line-height:1.5}
    .umkm-map-shop button{margin-top:10px;border:0;background:transparent;color:#087b58;font-size:11px;font-weight:800;padding:0;cursor:pointer}
    .umkm-map-empty{padding:18px;border:1px dashed #cddbd2;border-radius:14px;background:#f8fbf9;color:#718078;font-size:12px;line-height:1.6}
    .umkm-map-page .leaflet-popup-content{font-family:inherit;line-height:1.5}
    .umkm-map-page .leaflet-popup-content b{font-size:13px}
    @media(max-width:700px){
        .umkm-map-page{width:calc(100% - 24px);margin:16px auto 36px}
        .umkm-map-heading{align-items:flex-start;flex-direction:column}
        .umkm-map-list{grid-template-columns:1fr 1fr;gap:8px}
        .umkm-map-shop{padding:11px}
        #umkm-real-map{height:55vh;min-height:340px}
    }
    @media(max-width:420px){.umkm-map-list{grid-template-columns:1fr}}
</style>

<main class="umkm-map-page">
    <div class="umkm-map-heading">
        <div>
            <h1>Jelajahi Lokasi UMKM</h1>
            <p>Peta lokasi usaha mitra UMKM Kota Medan yang telah terverifikasi.</p>
        </div>
        <div class="umkm-map-actions">
            <button type="button" class="umkm-map-button secondary" id="umkm-locate-me">⌖ Lokasi Saya</button>
            <a class="umkm-map-button" href="/medan_umkm_connect/seller/directory.php" style="text-decoration:none">Direktori UMKM</a>
        </div>
    </div>

    <section class="umkm-map-card" aria-label="Peta interaktif UMKM">
        <div id="umkm-real-map" role="application" aria-label="Peta interaktif Kota Medan"></div>
        <div class="umkm-map-status" id="umkm-map-status">
            <?php if (!$hasCoordinates): ?>
                Kolom koordinat belum tersedia. Jalankan migrasi koordinat pada tabel sellers agar lokasi usaha dapat ditampilkan.
            <?php elseif (!$shops): ?>
                Belum ada UMKM terverifikasi yang memiliki koordinat tersimpan. Peta tetap menampilkan wilayah Kota Medan.
            <?php else: ?>
                Menampilkan <?= count($shops) ?> lokasi UMKM berdasarkan koordinat yang tersimpan di database.
            <?php endif; ?>
        </div>
    </section>

    <section class="umkm-map-list" aria-label="Daftar UMKM pada peta">
        <?php if ($shops): ?>
            <?php foreach ($shops as $shop): ?>
                <article class="umkm-map-shop">
                    <h3><?= e($shop['business_name']) ?></h3>
                    <p><?= e(implode(', ', array_filter([$shop['kelurahan'] ?? '', $shop['district'] ?? '', $shop['city'] ?? 'Kota Medan']))) ?></p>
                    <?php if (!empty($shop['address'])): ?><p><?= e($shop['address']) ?></p><?php endif; ?>
                    <button type="button" class="umkm-show-shop" data-lat="<?= e((string)$shop['map_lat']) ?>" data-lng="<?= e((string)$shop['map_lng']) ?>">Lihat di peta →</button>
                </article>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="umkm-map-empty">
                Daftar lokasi akan muncul di sini setelah UMKM menyimpan koordinat latitude dan longitude yang sesuai dengan alamat usahanya. Peta tidak membuat titik lokasi perkiraan.
            </div>
        <?php endif; ?>
    </section>
</main>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
(function () {
    const mapElement = document.getElementById('umkm-real-map');
    const statusElement = document.getElementById('umkm-map-status');
    if (!mapElement) return;
    if (typeof L === 'undefined') {
        mapElement.textContent = 'Peta tidak dapat dimuat. Periksa koneksi internet lalu muat ulang halaman.';
        return;
    }

    // Titik pusat hanya untuk tampilan awal peta, bukan lokasi toko.
    const medanCenter = [3.5952, 98.6722];
    const map = L.map(mapElement, { scrollWheelZoom: false }).setView(medanCenter, 12);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>'
    }).addTo(map);

    const shops = <?= json_encode(array_map(static function ($shop) {
        return [
            'name' => $shop['business_name'],
            'city' => $shop['city'],
            'district' => $shop['district'],
            'kelurahan' => $shop['kelurahan'],
            'address' => $shop['address'],
            'lat' => (float)$shop['map_lat'],
            'lng' => (float)$shop['map_lng']
        ];
    }, $shops), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

    const markerPoints = [];
    shops.forEach(function (shop) {
        if (!Number.isFinite(shop.lat) || !Number.isFinite(shop.lng)) return;
        if (shop.lat < -90 || shop.lat > 90 || shop.lng < -180 || shop.lng > 180) return;
        const marker = L.marker([shop.lat, shop.lng]).addTo(map);
        const address = [shop.address, shop.kelurahan, shop.district, shop.city].filter(Boolean).join(', ');
        marker.bindPopup('<b>' + escapeHtml(shop.name) + '</b><br>' + escapeHtml(address || 'Kota Medan'));
        markerPoints.push([shop.lat, shop.lng]);
    });

    if (markerPoints.length > 1) {
        map.fitBounds(markerPoints, { padding: [35, 35], maxZoom: 14 });
    } else if (markerPoints.length === 1) {
        map.setView(markerPoints[0], 15);
    }

    document.querySelectorAll('.umkm-show-shop').forEach(function (button) {
        button.addEventListener('click', function () {
            const lat = Number(button.dataset.lat);
            const lng = Number(button.dataset.lng);
            if (!Number.isFinite(lat) || !Number.isFinite(lng)) return;
            map.setView([lat, lng], 16);
            // Buka marker terdekat dengan koordinat kartu yang dipilih.
            map.eachLayer(function (layer) {
                if (layer instanceof L.Marker) {
                    const point = layer.getLatLng();
                    if (Math.abs(point.lat - lat) < 0.000001 && Math.abs(point.lng - lng) < 0.000001) {
                        layer.openPopup();
                    }
                }
            });
            mapElement.scrollIntoView({ behavior: 'smooth', block: 'center' });
        });
    });

    const locateButton = document.getElementById('umkm-locate-me');
    locateButton.addEventListener('click', function () {
        if (!navigator.geolocation) {
            statusElement.textContent = 'Browser tidak mendukung fitur lokasi perangkat.';
            return;
        }
        statusElement.textContent = 'Meminta izin lokasi perangkat...';
        navigator.geolocation.getCurrentPosition(function (position) {
            const point = [position.coords.latitude, position.coords.longitude];
            L.circleMarker(point, {
                radius: 9, color: '#fff', weight: 3,
                fillColor: '#087b58', fillOpacity: 1
            }).addTo(map).bindPopup('Lokasi perangkat kamu').openPopup();
            map.setView(point, 15);
            statusElement.textContent = 'Lokasi perangkat berhasil ditemukan. Lokasi ini tidak disimpan ke database.';
        }, function () {
            statusElement.textContent = 'Lokasi tidak dapat diakses. Periksa izin lokasi pada browser.';
        }, { enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 });
    });

    function escapeHtml(value) {
        return String(value || '').replace(/[&<>"']/g, function (char) {
            return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[char];
        });
    }
})();
</script>

<?php require __DIR__ . '/includes/footer.php'; ?>

