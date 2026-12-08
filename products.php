

<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

if (session_status() === PHP_SESSION_NONE) session_start();
require_login();
$user = current_user();
if (($user['role'] ?? '') !== 'seller') {
    http_response_code(403);
    exit('Halaman khusus pelaku UMKM.');
}

$userId = (int)($user['id'] ?? 0);
$sellerStmt = $pdo->prepare('SELECT id, business_name FROM sellers WHERE user_id = ? LIMIT 1');
$sellerStmt->execute([$userId]);
$seller = $sellerStmt->fetch(PDO::FETCH_ASSOC);
if (!$seller) exit('Profil UMKM tidak ditemukan.');
$sellerId = (int)$seller['id'];

if (empty($_SESSION['seller_products_csrf'])) {
    $_SESSION['seller_products_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['seller_products_csrf'];
$allowedCategories = ['Kuliner Khas', 'Tenun Ulos & Kriya', 'Kopi & Minuman'];

function seller_product_upload(array $file): ?string {
    if (empty($file['name'])) return null;
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Foto produk gagal diunggah.');
    }
    if ((int)$file['size'] > 3 * 1024 * 1024) {
        throw new RuntimeException('Ukuran foto maksimal 3 MB.');
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    $types = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($types[$mime])) throw new RuntimeException('Format foto harus JPG, PNG, atau WEBP.');
    $dir = __DIR__ . '/../uploads/';
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('Folder uploads tidak dapat dibuat.');
    }
    $filename = bin2hex(random_bytes(12)) . '.' . $types[$mime];
    if (!move_uploaded_file($file['tmp_name'], $dir . $filename)) {
        throw new RuntimeException('Foto gagal disimpan ke folder uploads.');
    }
    return $filename;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrf, $token)) {
        set_flash('Sesi formulir tidak valid. Muat ulang halaman lalu coba kembali.', 'error');
        header('Location: products.php'); exit;
    }
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'delete') {
            $productId = (int)($_POST['product_id'] ?? 0);
            $find = $pdo->prepare('SELECT image FROM products WHERE id = ? AND seller_id = ? LIMIT 1');
            $find->execute([$productId, $sellerId]);
            $old = $find->fetch(PDO::FETCH_ASSOC);
            if (!$old) throw new RuntimeException('Produk tidak ditemukan atau bukan milik tokomu.');
            $del = $pdo->prepare('DELETE FROM products WHERE id = ? AND seller_id = ?');
            $del->execute([$productId, $sellerId]);
            if (!empty($old['image'])) {
                $oldPath = __DIR__ . '/../uploads/' . basename((string)$old['image']);
                if (is_file($oldPath)) @unlink($oldPath);
            }
            set_flash('Produk berhasil dihapus.', 'success');
            header('Location: products.php'); exit;
        }

        if ($action === 'save') {
            $productId = (int)($_POST['product_id'] ?? 0);
            $name = trim((string)($_POST['name'] ?? ''));
            $category = (string)($_POST['category'] ?? '');
            $price = filter_var($_POST['price'] ?? null, FILTER_VALIDATE_FLOAT);
            $description = trim((string)($_POST['description'] ?? ''));
            if ($name === '' || mb_strlen($name) > 180 || !in_array($category, $allowedCategories, true) || $price === false || $price <= 0) {
                throw new RuntimeException('Periksa kembali nama, kategori, dan harga produk.');
            }

            if ($productId > 0) {
                $check = $pdo->prepare('SELECT id, image, status FROM products WHERE id = ? AND seller_id = ? LIMIT 1');
                $check->execute([$productId, $sellerId]);
                $existing = $check->fetch(PDO::FETCH_ASSOC);
                if (!$existing) throw new RuntimeException('Produk tidak ditemukan atau bukan milik tokomu.');
                $newImage = seller_product_upload($_FILES['image'] ?? []);
                if ($newImage !== null) {
                    $update = $pdo->prepare('UPDATE products SET name = ?, category = ?, description = ?, price = ?, image = ?, status = \'pending\' WHERE id = ? AND seller_id = ?');
                    $update->execute([$name, $category, $description, $price, $newImage, $productId, $sellerId]);
                    if (!empty($existing['image'])) {
                        $oldPath = __DIR__ . '/../uploads/' . basename((string)$existing['image']);
                        if (is_file($oldPath)) @unlink($oldPath);
                    }
                } else {
                    // Perubahan informasi dikirim ulang untuk verifikasi admin.
                    $update = $pdo->prepare("UPDATE products SET name = ?, category = ?, description = ?, price = ?, status = 'pending' WHERE id = ? AND seller_id = ?");
                    $update->execute([$name, $category, $description, $price, $productId, $sellerId]);
                }
                set_flash('Perubahan produk disimpan dan dikirim kembali untuk verifikasi admin.', 'success');
            } else {
                $image = seller_product_upload($_FILES['image'] ?? []);
                $insert = $pdo->prepare("INSERT INTO products (seller_id, name, category, description, price, image, status) VALUES (?, ?, ?, ?, ?, ?, 'pending')");
                $insert->execute([$sellerId, $name, $category, $description, $price, $image]);
                set_flash('Produk berhasil ditambahkan dan menunggu verifikasi admin.', 'success');
            }
            header('Location: products.php'); exit;
        }
        if ($action === 'campaign_submit') {
            $campaignId=(int)($_POST['campaign_id'] ?? 0); $productId=(int)($_POST['product_id'] ?? 0);
            $type=(string)($_POST['discount_type'] ?? 'percentage'); $value=(float)($_POST['discount_value'] ?? 0);
            if (!in_array($type,['percentage','fixed'],true) || $value <= 0 || ($type==='percentage' && $value > 100)) throw new RuntimeException('Nilai diskon tidak valid.');
            $valid=$pdo->prepare("SELECT c.id FROM campaigns c JOIN products p ON p.id=? AND p.seller_id=? AND p.status='active' WHERE c.id=? AND c.status IN ('active','scheduled') AND c.ends_at >= NOW() LIMIT 1");
            $valid->execute([$productId,$sellerId,$campaignId]); if (!$valid->fetchColumn()) throw new RuntimeException('Kampanye atau produk tidak tersedia.');
            $submit=$pdo->prepare("INSERT INTO campaign_products (campaign_id,product_id,seller_id,discount_type,discount_value,status) VALUES (?,?,?,?,?,'pending') ON DUPLICATE KEY UPDATE discount_type=VALUES(discount_type), discount_value=VALUES(discount_value), status='pending', submitted_at=NOW(), review_note=NULL");
            $submit->execute([$campaignId,$productId,$sellerId,$type,$value]); set_flash('Produk berhasil diajukan ke kampanye dan menunggu persetujuan admin.','success');
            header('Location: products.php#kampanye'); exit;
        }
        throw new RuntimeException('Aksi tidak dikenali.');
    } catch (Throwable $e) {
        set_flash($e instanceof PDOException ? 'Terjadi kesalahan database saat menyimpan produk.' : $e->getMessage(), 'error');
        header('Location: products.php'); exit;
    }
}

$editId = (int)($_GET['edit'] ?? 0);
$editing = null;
if ($editId > 0) {
    $editStmt = $pdo->prepare('SELECT * FROM products WHERE id = ? AND seller_id = ? LIMIT 1');
    $editStmt->execute([$editId, $sellerId]);
    $editing = $editStmt->fetch(PDO::FETCH_ASSOC);
    if (!$editing) {
        set_flash('Produk yang ingin diedit tidak ditemukan.', 'error');
        header('Location: products.php'); exit;
    }
}

$search = trim((string)($_GET['q'] ?? ''));
$statusFilter = (string)($_GET['status'] ?? 'all');
$validStatuses = ['all', 'active', 'pending', 'rejected'];
if (!in_array($statusFilter, $validStatuses, true)) $statusFilter = 'all';
$sql = 'SELECT id, name, category, description, price, image, status, created_at FROM products WHERE seller_id = ?';
$params = [$sellerId];
if ($search !== '') {
    $sql .= ' AND (name LIKE ? OR category LIKE ?)';
    $params[] = '%' . $search . '%'; $params[] = '%' . $search . '%';
}
if ($statusFilter !== 'all') { $sql .= ' AND status = ?'; $params[] = $statusFilter; }
$sql .= ' ORDER BY created_at DESC';
$listStmt = $pdo->prepare($sql);
$listStmt->execute($params);
$products = $listStmt->fetchAll(PDO::FETCH_ASSOC);

$countStmt = $pdo->prepare("SELECT COUNT(*) total, SUM(status = 'active') active_count, SUM(status = 'pending') pending_count, SUM(status = 'rejected') rejected_count FROM products WHERE seller_id = ?");
$countStmt->execute([$sellerId]);
$counts = $countStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$availableCampaigns = $pdo->query("SELECT id,title,starts_at,ends_at FROM campaigns WHERE status IN ('active','scheduled') AND ends_at >= NOW() ORDER BY starts_at ASC")->fetchAll(PDO::FETCH_ASSOC);
$campaignApplicationsStmt=$pdo->prepare("SELECT cp.id,cp.status,cp.discount_type,cp.discount_value,p.name AS product_name,c.title AS campaign_title,cp.review_note FROM campaign_products cp JOIN products p ON p.id=cp.product_id JOIN campaigns c ON c.id=cp.campaign_id WHERE cp.seller_id=? ORDER BY cp.submitted_at DESC");
$campaignApplicationsStmt->execute([$sellerId]); $campaignApplications=$campaignApplicationsStmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Kelola Produk';
require __DIR__ . '/../includes/header.php';
?>
<style>
/* Kelola Produk - visual selaras dengan Dashboard UMKM */
.pm-wrap{width:min(1120px,calc(100% - 30px));margin:26px auto 110px;color:var(--ink,#20352c)}
.pm-hero{position:relative;overflow:hidden;padding:25px 27px;border:1px solid #deeee5;border-radius:20px;background:linear-gradient(115deg,#e8f7ef 0%,#edf3ff 100%);box-shadow:0 5px 20px rgba(25,55,40,.035)}
.pm-kicker{display:inline-flex;align-items:center;gap:7px;margin-bottom:9px;color:#087b58;font-size:11px;font-weight:800;letter-spacing:.04em;text-transform:uppercase}
.pm-hero h1{font:800 clamp(23px,3vw,29px) 'Plus Jakarta Sans',sans-serif;margin:0 0 7px;color:#18372b}
.pm-hero p{margin:0;color:#687a70;font-size:13px;line-height:1.6}
.pm-actions{display:flex;gap:9px;flex-wrap:wrap;margin-top:17px}
.pm-btn{display:inline-flex;align-items:center;justify-content:center;gap:7px;border:0;border-radius:10px;padding:11px 15px;background:linear-gradient(110deg,#087b58,#07936a);color:#fff;text-decoration:none;font-size:12px;font-weight:800;cursor:pointer;transition:transform .15s,box-shadow .15s}
.pm-btn:hover{transform:translateY(-1px);box-shadow:0 5px 13px rgba(8,123,88,.16)}
.pm-btn.light{background:#eaf5ee;color:#087b58}.pm-btn.danger{background:#fff0ef;color:#b13b35}
.pm-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:13px;margin:17px 0}
.pm-stat,.pm-panel{background:#fff;border:1px solid #e8eee9;border-radius:16px;padding:18px;box-shadow:0 4px 16px rgba(25,55,40,.045)}
.pm-stat{min-height:108px}.pm-stat-top{display:flex;align-items:center;justify-content:space-between;gap:8px}
.pm-stat-icon{width:35px;height:35px;display:grid;place-items:center;border-radius:11px;background:#e8f7ef;color:#087b58;font-size:17px}
.pm-stat small{display:block;color:#718078;font-size:11px}.pm-stat strong{display:block;margin-top:8px;font:800 25px 'Plus Jakarta Sans',sans-serif;color:#087b58}
.pm-panel{margin-top:16px}.pm-panel-head{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;margin-bottom:15px}
.pm-panel h2{font:750 17px 'Plus Jakarta Sans',sans-serif;margin:0;color:#20352c}.pm-panel-sub{margin:5px 0 0;color:#78877e;font-size:11px;line-height:1.5}
.pm-filter{display:grid;grid-template-columns:minmax(0,1fr) 200px auto;gap:9px;margin-bottom:16px}
.pm-input{width:100%;box-sizing:border-box;border:1px solid #dfe8e1;border-radius:10px;padding:12px 13px;font:inherit;font-size:13px;background:#fff;color:#20352c;outline:none;transition:border-color .15s,box-shadow .15s}
.pm-input:focus{border-color:#0b8b63;box-shadow:0 0 0 3px rgba(8,123,88,.09)}
.pm-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}.pm-card{border:1px solid #e9efea;border-radius:15px;overflow:hidden;background:#fff;min-width:0;transition:transform .16s,box-shadow .16s}
.pm-card:hover{transform:translateY(-2px);box-shadow:0 8px 22px rgba(25,55,40,.08)}.pm-photo{width:100%;height:175px;object-fit:cover;background:#edf6f0;display:grid;place-items:center;color:#087b58;font-size:35px}
.pm-body{padding:14px}.pm-title{font:750 14px 'Plus Jakarta Sans',sans-serif;margin:0 0 6px;color:#20352c}.pm-meta{font-size:11px;color:#78877e;line-height:1.5}
.pm-price{font-weight:850;color:#087b58;margin:11px 0}.pm-badge{display:inline-flex;align-items:center;border-radius:30px;padding:6px 10px;font-size:10px;font-weight:800;background:#fff5df;color:#93621b}
.pm-badge.active{background:#e4f7eb;color:#087548}.pm-badge.rejected{background:#fff0ef;color:#b13b35}
.pm-card-actions{display:flex;gap:7px;flex-wrap:wrap;margin-top:13px}.pm-card-actions form{margin:0}.pm-card-actions .pm-btn{padding:8px 11px;font-size:11px}
.pm-empty{text-align:center;padding:38px 15px;color:#77867d;border:1px dashed #dbe7de;border-radius:13px;background:#fbfdfb;font-size:13px}
.pm-form-grid{display:grid;grid-template-columns:1fr 1fr;gap:13px}.pm-field label{display:block;font-size:12px;font-weight:750;margin-bottom:7px;color:#31463b}
.pm-field.full{grid-column:1/-1}.pm-help{font-size:11px;color:#74847b;margin-top:6px}.pm-form-actions{display:flex;align-items:center;gap:9px;flex-wrap:wrap}
@media(max-width:760px){.pm-stats{grid-template-columns:repeat(2,minmax(0,1fr))}.pm-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.pm-filter{grid-template-columns:1fr 1fr}.pm-filter button{grid-column:1/-1}.pm-photo{height:145px}}
@media(max-width:480px){.pm-wrap{width:calc(100% - 22px);margin-top:16px}.pm-hero{padding:19px}.pm-grid{grid-template-columns:1fr}.pm-photo{height:190px}.pm-form-grid{grid-template-columns:1fr}.pm-field.full{grid-column:auto}.pm-panel{padding:15px}.pm-filter{grid-template-columns:1fr}.pm-filter button{grid-column:auto}.pm-panel-head{display:block}}
</style>
<main class="pm-wrap">
    <section class="pm-hero">
        <div class="pm-kicker">▣ Pusat Pengelolaan UMKM</div>
        <h1>Kelola Produk</h1>
        <p><?= e($seller['business_name']) ?> · Tambahkan, perbarui, dan pantau seluruh produk tokomu dalam satu halaman.</p>
        <div class="pm-actions"><a class="pm-btn light" href="dashboard.php">← Kembali ke Dashboard</a><a class="pm-btn" href="#form-produk">＋ Tambah Produk</a></div>
    </section>
    <section class="pm-stats" aria-label="Statistik produk">
        <div class="pm-stat"><div class="pm-stat-top"><small>Total Produk</small><span class="pm-stat-icon">▦</span></div><strong><?= number_format((int)($counts['total'] ?? 0),0,',','.') ?></strong></div>
        <div class="pm-stat"><div class="pm-stat-top"><small>Produk Aktif</small><span class="pm-stat-icon">✓</span></div><strong><?= number_format((int)($counts['active_count'] ?? 0),0,',','.') ?></strong></div>
        <div class="pm-stat"><div class="pm-stat-top"><small>Menunggu Verifikasi</small><span class="pm-stat-icon">◷</span></div><strong><?= number_format((int)($counts['pending_count'] ?? 0),0,',','.') ?></strong></div>
        <div class="pm-stat"><div class="pm-stat-top"><small>Produk Ditolak</small><span class="pm-stat-icon">!</span></div><strong><?= number_format((int)($counts['rejected_count'] ?? 0),0,',','.') ?></strong></div>
    </section>

    <section class="pm-panel" id="form-produk">
        <div class="pm-panel-head"><div><h2><?= $editing ? 'Edit Produk' : 'Tambah Produk Baru' ?></h2><p class="pm-panel-sub">Lengkapi informasi produk agar mudah ditemukan oleh pembeli. Produk baru akan diperiksa admin sebelum ditampilkan.</p></div></div>
        <form method="post" enctype="multipart/form-data" class="pm-form-grid">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="product_id" value="<?= (int)($editing['id'] ?? 0) ?>">
            <div class="pm-field full"><label for="pm-name">Nama Produk</label><input class="pm-input" id="pm-name" name="name" maxlength="180" required value="<?= e($editing['name'] ?? '') ?>"></div>
            <div class="pm-field"><label for="pm-category">Kategori</label><select class="pm-input" id="pm-category" name="category" required><?php foreach ($allowedCategories as $cat): ?><option value="<?= e($cat) ?>" <?= (($editing['category'] ?? '') === $cat) ? 'selected' : '' ?>><?= e($cat) ?></option><?php endforeach; ?></select></div>
            <div class="pm-field"><label for="pm-price">Harga (Rp)</label><input class="pm-input" id="pm-price" type="number" name="price" min="1" step="1" required value="<?= e((string)($editing['price'] ?? '')) ?>"></div>
            <div class="pm-field full"><label for="pm-description">Deskripsi</label><textarea class="pm-input" id="pm-description" name="description" rows="3"><?= e($editing['description'] ?? '') ?></textarea></div>
            <div class="pm-field full"><label for="pm-image">Foto Produk (JPG/PNG/WEBP, maks. 3 MB)</label><input class="pm-input" id="pm-image" type="file" name="image" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"><div class="pm-help"><?= $editing && !empty($editing['image']) ? 'Kosongkan jika tidak ingin mengganti foto.' : 'Foto produk membantu pembeli mengenali produk.' ?></div></div>
            <div class="pm-field full"><div class="pm-form-actions"><button class="pm-btn" type="submit"><?= $editing ? 'Simpan Perubahan' : '＋ Kirim Produk untuk Verifikasi' ?></button><?php if ($editing): ?> <a class="pm-btn light" href="products.php">Batal</a><?php endif; ?></div></div>
        </form>
    </section>

    <section class="pm-panel" id="kampanye">
        <div class="pm-panel-head"><div><h2>Ikuti Kampanye UMKM</h2><p class="pm-panel-sub">Pilih produk aktif dan ajukan diskon. Produk akan tampil dalam kampanye setelah disetujui admin.</p></div></div>
        <?php if (!$availableCampaigns): ?><div class="pm-empty">Belum ada kampanye yang dapat diikuti.</div><?php else: ?>
        <form method="post" class="pm-form-grid"><input type="hidden" name="csrf_token" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="campaign_submit">
            <div class="pm-field"><label>Kampanye</label><select class="pm-input" name="campaign_id" required><?php foreach($availableCampaigns as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['title']) ?> (<?= e(date('d/m/Y',strtotime($c['starts_at']))) ?>)</option><?php endforeach; ?></select></div>
            <div class="pm-field"><label>Produk Aktif</label><select class="pm-input" name="product_id" required><?php foreach($products as $p): if($p['status']==='active'): ?><option value="<?= (int)$p['id'] ?>"><?= e($p['name']) ?> — <?= rupiah($p['price']) ?></option><?php endif; endforeach; ?></select></div>
            <div class="pm-field"><label>Jenis Diskon</label><select class="pm-input" name="discount_type"><option value="percentage">Persentase (%)</option><option value="fixed">Potongan nominal (Rp)</option></select></div>
            <div class="pm-field"><label>Nilai Diskon</label><input class="pm-input" type="number" name="discount_value" min="1" step="0.01" required></div>
            <div class="pm-field full"><button class="pm-btn" type="submit">Ajukan Produk ke Kampanye</button></div>
        </form><?php endif; ?>
        <h3 style="margin-top:20px">Riwayat Pengajuan</h3>
        <?php if (!$campaignApplications): ?><p class="pm-help">Belum ada pengajuan kampanye.</p><?php else: foreach($campaignApplications as $a): ?><div style="padding:10px 0;border-bottom:1px solid #edf1ee"><b><?= e($a['product_name']) ?></b> · <?= e($a['campaign_title']) ?><span class="pm-badge <?= e($a['status']) ?>" style="margin-left:8px"><?= e(ucfirst($a['status'])) ?></span><small style="display:block;color:#718078"><?= $a['discount_type']==='percentage' ? e($a['discount_value']).'%' : rupiah($a['discount_value']) ?><?= $a['review_note'] ? ' · Catatan: '.e($a['review_note']) : '' ?></small></div><?php endforeach; endif; ?>
    </section>

    <section class="pm-panel">
        <div class="pm-panel-head"><div><h2>Daftar Produk Saya</h2><p class="pm-panel-sub">Semua produk yang terhubung dengan akun UMKM ini.</p></div></div>
        <form method="get" class="pm-filter">
            <input class="pm-input" type="search" name="q" placeholder="Cari nama atau kategori produk..." value="<?= e($search) ?>">
            <select class="pm-input" name="status"><option value="all" <?= $statusFilter==='all'?'selected':'' ?>>Semua Status</option><option value="active" <?= $statusFilter==='active'?'selected':'' ?>>Aktif</option><option value="pending" <?= $statusFilter==='pending'?'selected':'' ?>>Menunggu Verifikasi</option><option value="rejected" <?= $statusFilter==='rejected'?'selected':'' ?>>Ditolak</option></select>
            <button class="pm-btn" type="submit">Terapkan Filter</button>
        </form>
        <?php if (!$products): ?>
            <div class="pm-empty">Belum ada produk yang sesuai. Tambahkan produk baru melalui formulir di atas.</div>
        <?php else: ?>
            <div class="pm-grid">
                <?php foreach ($products as $p): $status = (string)$p['status']; $imageName = (string)($p['image'] ?? ''); $imageUrl = $imageName !== '' ? '../uploads/' . rawurlencode(basename($imageName)) : ''; ?>
                    <article class="pm-card">
                        <?php if ($imageUrl): ?><img class="pm-photo" src="<?= e($imageUrl) ?>" alt="<?= e($p['name']) ?>" loading="lazy"><?php else: ?><div class="pm-photo">♧</div><?php endif; ?>
                        <div class="pm-body">
                            <h3 class="pm-title"><?= e($p['name']) ?></h3>
                            <div class="pm-meta"><?= e($p['category']) ?> · <?= date('d/m/Y', strtotime((string)$p['created_at'])) ?></div>
                            <div class="pm-price"><?= rupiah($p['price']) ?></div>
                            <span class="pm-badge <?= e($status) ?>"><?= $status === 'active' ? 'Aktif' : ($status === 'pending' ? 'Menunggu Verifikasi' : 'Ditolak') ?></span>
                            <div class="pm-card-actions"><a class="pm-btn light" href="products.php?edit=<?= (int)$p['id'] ?>#form-produk">Edit</a><form method="post" onsubmit="return confirm('Yakin ingin menghapus produk ini?')"><input type="hidden" name="csrf_token" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>"><button class="pm-btn danger" type="submit">Hapus</button></form></div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</main>
<?php require __DIR__ . '/../includes/footer.php'; ?>


