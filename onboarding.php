
<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';
require_login();

$user = current_user();
if (($user['role'] ?? '') !== 'seller') {
    http_response_code(403);
    exit('Halaman khusus pelaku UMKM.');
}

function onboarding_upload(string $field, string $prefix): ?string {
    if (empty($_FILES[$field]) || $_FILES[$field]['error'] === UPLOAD_ERR_NO_FILE) return null;
    if ($_FILES[$field]['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('Upload foto gagal.');
    if ($_FILES[$field]['size'] > 5 * 1024 * 1024) throw new RuntimeException('Ukuran foto maksimal 5 MB.');
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($_FILES[$field]['tmp_name']);
    $types = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
    if (!isset($types[$mime])) throw new RuntimeException('Foto harus JPG, PNG, atau WEBP.');
    $dir = dirname(__DIR__) . '/uploads/umkm';
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) throw new RuntimeException('Folder upload tidak tersedia.');
    $name = $prefix . '_' . bin2hex(random_bytes(12)) . '.' . $types[$mime];
    if (!move_uploaded_file($_FILES[$field]['tmp_name'], $dir . '/' . $name)) throw new RuntimeException('Foto gagal disimpan.');
    return $name;
}

$notice = '';
$error = '';
$sellerStmt = $pdo->prepare('SELECT * FROM sellers WHERE user_id = ? LIMIT 1');
$sellerStmt->execute([(int)$user['id']]);
$seller = $sellerStmt->fetch(PDO::FETCH_ASSOC);

if (!$seller) {
    $create = $pdo->prepare("INSERT INTO sellers (user_id,business_name,city,status) VALUES (?,?,'Medan','pending')");
    $create->execute([(int)$user['id'], $user['name']]);
    $sellerStmt->execute([(int)$user['id']]);
    $seller = $sellerStmt->fetch(PDO::FETCH_ASSOC);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $businessName = trim($_POST['business_name'] ?? '');
    $category = trim($_POST['category'] ?? '');
    $ownership = trim($_POST['ownership'] ?? '');
    $nibStatus = $_POST['nib_status'] ?? 'no_nib';
    $nibNumber = trim($_POST['nib_number'] ?? '');
    $whatsapp = trim($_POST['whatsapp'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $district = trim($_POST['district'] ?? '');
    $kelurahan = trim($_POST['kelurahan'] ?? '');
    $agreement = isset($_POST['agreement']);
    $newBusinessPhoto = null;
    $newProductPhoto = null;

    try {
        if (!$agreement) throw new RuntimeException('Centang pernyataan kebenaran data terlebih dahulu.');
        foreach ([$businessName,$category,$ownership,$whatsapp,$address,$district,$kelurahan] as $value) {
            if ($value === '') throw new RuntimeException('Lengkapi semua data usaha yang wajib diisi.');
        }
        if (!in_array($nibStatus, ['has_nib','no_nib'], true)) throw new RuntimeException('Status NIB tidak valid.');
        if ($nibStatus === 'has_nib' && $nibNumber === '') throw new RuntimeException('Nomor NIB wajib diisi jika sudah memiliki NIB.');

        $newBusinessPhoto = onboarding_upload('business_photo', 'tempat');
        $newProductPhoto = onboarding_upload('product_photo', 'produk');

        $update = $pdo->prepare(
            "UPDATE sellers SET business_name=?, city='Medan', address=?, whatsapp=?, category=?,
             ownership_status=?, nib_status=?, nib_number=?, district=?, kelurahan=?,
             business_photo=COALESCE(?,business_photo), product_photo=COALESCE(?,product_photo),
             status='pending' WHERE id=? AND user_id=?"
        );
        $update->execute([
            $businessName,$address,$whatsapp,$category,$ownership,$nibStatus,
            $nibStatus === 'has_nib' ? $nibNumber : null,
            $district,$kelurahan,$newBusinessPhoto,$newProductPhoto,
            (int)$seller['id'],(int)$user['id']
        ]);
        set_flash('Profil usaha berhasil disimpan dan dikirim untuk verifikasi admin.', 'success');
        header('Location: dashboard.php');
        exit;
    } catch (Throwable $e) {
        $error = $e instanceof PDOException
            ? 'Data gagal disimpan. Pastikan migrasi database sudah dijalankan.'
            : $e->getMessage();
        if ($newBusinessPhoto) @unlink(dirname(__DIR__) . '/uploads/umkm/' . $newBusinessPhoto);
        if ($newProductPhoto) @unlink(dirname(__DIR__) . '/uploads/umkm/' . $newProductPhoto);
    }
}

$pageTitle = 'Registrasi UMKM';
require __DIR__ . '/../includes/header.php';
?>
<style>
.onboard{max-width:760px;margin:25px auto 55px;padding:0 18px;font-family:'DM Sans',sans-serif;color:#263b32}
.onboard-hero{padding:24px;border-radius:20px;background:linear-gradient(120deg,#e4f6ec,#edf1ff);border:1px solid #e2eee7}
.onboard-hero .tag{display:inline-block;background:#d2f0e1;color:#087b58;padding:6px 10px;border-radius:30px;font-size:10px;font-weight:800}
.onboard-hero h1{font:800 24px 'Plus Jakarta Sans',sans-serif;margin:12px 0 6px;color:#173c2e}
.onboard-hero p{font-size:12px;color:#718078;margin:0;line-height:1.6}
.onboard-steps{display:grid;grid-template-columns:repeat(3,1fr);margin:18px 0;text-align:center;font-size:10px;color:#758078}
.onboard-steps b{display:grid;place-items:center;width:28px;height:28px;margin:0 auto 5px;border-radius:50%;background:#087b58;color:#fff}
.onboard-card{background:#fff;border:1px solid #e8eeea;border-radius:17px;padding:20px;margin:14px 0;box-shadow:0 4px 16px #14322608}
.onboard-card h2{font:700 15px 'Plus Jakarta Sans',sans-serif;margin:0 0 16px}
.onboard-grid{display:grid;grid-template-columns:1fr 1fr;gap:13px}
.onboard-field{min-width:0}.onboard-field.full{grid-column:1/-1}
.onboard-field label{display:block;font-size:11px;font-weight:700;margin-bottom:7px}
.onboard-field input,.onboard-field select,.onboard-field textarea{width:100%;box-sizing:border-box;border:1px solid #dfe7e2;border-radius:10px;background:#f8f9fd;padding:12px;font:12px 'DM Sans',sans-serif;color:#263b32}
.onboard-field textarea{min-height:75px}
.onboard-help{font-size:10px;color:#89958e;margin-top:5px}
.onboard-choice{display:flex;flex-wrap:wrap;gap:8px}
.onboard-choice label{border:1px solid #dfe7e2;border-radius:25px;padding:8px 10px;background:#f8f9fd;font-size:10px}
.onboard-choice input{width:auto;accent-color:#087b58}
.onboard-upload{padding:13px;border:1px dashed #b9c9bf;border-radius:11px;background:#fbfcfb}
.onboard-alert{padding:12px;border-radius:10px;background:#fff0ef;color:#a13e38;font-size:12px;margin-bottom:14px}
.onboard-notice{padding:14px;border-radius:13px;background:#edf1ff;color:#68758a;font-size:11px;line-height:1.5;margin:15px 0}
.onboard-submit{width:100%;border:0;border-radius:11px;padding:15px;background:linear-gradient(110deg,#087b58,#07966c);color:white;font-weight:800;cursor:pointer}
@media(max-width:600px){.onboard{margin:12px auto 35px;padding:0 14px}.onboard-hero{padding:20px}.onboard-card{padding:16px}.onboard-grid{grid-template-columns:1fr}.onboard-field.full{grid-column:auto}}
</style>
<main class="onboard">
    <?php if ($error): ?><div class="onboard-alert"><?= e($error) ?></div><?php endif; ?>
    <section class="onboard-hero">
        <span class="tag">♧ Mitra Kebanggaan Medan</span>
        <h1>Daftar Mitra UMKM</h1>
        <p>Kembangkan omzet usahamu dan jangkau pelanggan produk lokal Kota Medan.</p>
    </section>
    <div class="onboard-steps"><div><b>1</b>Data Usaha</div><div><b>2</b>Legalitas</div><div><b>3</b>Verifikasi</div></div>

    <form method="post" enctype="multipart/form-data">
        <section class="onboard-card">
            <h2>♙ Data Pemilik & Merek</h2>
            <div class="onboard-grid">
                <div class="onboard-field full"><label>Nama Pemilik / Penanggung Jawab</label><input value="<?= e($user['name']) ?>" disabled><div class="onboard-help">Nama mengikuti akun yang sedang masuk.</div></div>
                <div class="onboard-field full"><label>Nama Usaha / Merek Dagang *</label><input name="business_name" required value="<?= e($seller['business_name'] ?? '') ?>" placeholder="Nama usaha"></div>
                <div class="onboard-field full"><label>Kategori Komoditas Utama *</label><select name="category" required><option value="">Pilih kategori</option><?php foreach(['Kuliner & Minuman','Kriya & Tenun Ulos','Fashion & Batik Medan','Jasa Kreatif'] as $cat): ?><option <?= (($seller['category'] ?? '') === $cat) ? 'selected' : '' ?> value="<?= e($cat) ?>"><?= e($cat) ?></option><?php endforeach; ?></select></div>
                <div class="onboard-field full"><label>Status Kepemilikan Usaha *</label><select name="ownership" required><option value="">Pilih status</option><?php foreach(['Milik sendiri','Keluarga','Kemitraan'] as $v): ?><option value="<?= e($v) ?>" <?= (($seller['ownership_status'] ?? '') === $v) ? 'selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?></select></div>
            </div>
        </section>
        <section class="onboard-card">
            <h2>♧ Legalitas & Izin Usaha</h2>
            <div class="onboard-choice">
                <label><input type="radio" name="nib_status" value="has_nib" <?= (($seller['nib_status'] ?? 'no_nib') === 'has_nib') ? 'checked' : '' ?>> Sudah memiliki NIB</label>
                <label><input type="radio" name="nib_status" value="no_nib" <?= (($seller['nib_status'] ?? 'no_nib') === 'no_nib') ? 'checked' : '' ?>> Belum memiliki NIB</label>
            </div>
            <div class="onboard-field" id="nibField" style="margin-top:12px" <?= (($seller['nib_status'] ?? 'no_nib') !== 'has_nib') ? 'hidden' : '' ?>><label>Nomor NIB</label><input name="nib_number" value="<?= e($seller['nib_number'] ?? '') ?>" placeholder="Masukkan nomor NIB"></div>
        </section>
        <section class="onboard-card">
            <h2>♧ Lokasi & Kontak Bisnis</h2>
            <div class="onboard-grid">
                <div class="onboard-field full"><label>Nomor WhatsApp Bisnis *</label><input name="whatsapp" required value="<?= e($seller['whatsapp'] ?? '') ?>" placeholder="+62 812 3456 7890"></div>
                <div class="onboard-field full"><label>Alamat Operasional *</label><textarea name="address" required placeholder="Nama jalan, nomor, dan patokan"><?= e($seller['address'] ?? '') ?></textarea></div>
                <div class="onboard-field"><label>Kecamatan *</label><input name="district" required value="<?= e($seller['district'] ?? '') ?>" placeholder="Contoh: Medan Baru"></div>
                <div class="onboard-field"><label>Kelurahan *</label><input name="kelurahan" required value="<?= e($seller['kelurahan'] ?? '') ?>" placeholder="Nama kelurahan"></div>
            </div>
        </section>
        <section class="onboard-card">
            <h2>▧ Foto Tempat / Produk Sampel</h2>
            <div class="onboard-grid">
                <div class="onboard-field onboard-upload"><label>Foto Tempat Usaha</label><input type="file" name="business_photo" accept="image/jpeg,image/png,image/webp"><div class="onboard-help">JPG/PNG/WEBP · Maks. 5 MB</div></div>
                <div class="onboard-field onboard-upload"><label>Foto Produk Unggulan</label><input type="file" name="product_photo" accept="image/jpeg,image/png,image/webp"><div class="onboard-help">JPG/PNG/WEBP · Maks. 5 MB</div></div>
            </div>
        </section>
        <section class="onboard-card">
            <h2>♧ Persetujuan Pendaftaran</h2>
            <label style="display:flex;gap:9px;font-size:11px;line-height:1.5"><input type="checkbox" name="agreement" value="1" required> Saya menyatakan data usaha yang dimasukkan benar dan dapat dipertanggungjawabkan.</label>
        </section>
        <button class="onboard-submit" type="submit">♙ Kirim Pendaftaran & Verifikasi NIB</button>
    </form>
</main>
<script>
document.querySelectorAll('input[name="nib_status"]').forEach(el => el.addEventListener('change', () => {
    const has = document.querySelector('input[name="nib_status"]:checked')?.value === 'has_nib';
    const field = document.getElementById('nibField');
    field.hidden = !has;
    field.querySelector('input').required = has;
}));
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>

