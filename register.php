
<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

$pageTitle = 'Daftar Mitra UMKM';
$error = '';

// Halaman ini khusus pendaftaran pelaku UMKM.
$selectedRole = 'seller';

function umkm_upload_photo(string $field, string $prefix): ?string
{
    if (empty($_FILES[$field]) || $_FILES[$field]['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    if ($_FILES[$field]['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Gagal mengunggah foto. Silakan coba kembali.');
    }

    if ($_FILES[$field]['size'] > 5 * 1024 * 1024) {
        throw new RuntimeException('Ukuran setiap foto maksimal 5 MB.');
    }

    $tmp = $_FILES[$field]['tmp_name'];
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($tmp);

    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];

    if (!isset($allowed[$mime])) {
        throw new RuntimeException('Format foto harus JPG, PNG, atau WEBP.');
    }

    $uploadDir = dirname(__DIR__) . '/uploads/umkm';

    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
        throw new RuntimeException('Folder penyimpanan foto tidak dapat dibuat.');
    }

    $filename = $prefix . '_' . bin2hex(random_bytes(12)) . '.' . $allowed[$mime];

    if (!move_uploaded_file($tmp, $uploadDir . '/' . $filename)) {
        throw new RuntimeException('Foto gagal disimpan ke server.');
    }

    return $filename;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Role dikunci sebagai seller agar halaman ini tidak menerima pendaftaran pembeli.
    $role = 'seller';
    $selectedRole = 'seller';

    $name = trim($_POST['name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $phone = preg_replace('/\s+/', '', trim($_POST['phone'] ?? ''));
    $password = $_POST['password'] ?? '';
    $passwordConfirmation = $_POST['password_confirmation'] ?? '';

    // Data khusus pelaku UMKM.
    $businessName = trim($_POST['business_name'] ?? '');
    $category = trim($_POST['category'] ?? '');
    $ownership = trim($_POST['ownership'] ?? '');
    $nibStatus = $_POST['nib_status'] ?? 'no_nib';
    $nibNumber = trim($_POST['nib_number'] ?? '');
    $whatsapp = preg_replace('/\s+/', '', trim($_POST['whatsapp'] ?? $phone));
    $address = trim($_POST['address'] ?? '');
    $district = trim($_POST['district'] ?? '');
    $kelurahan = trim($_POST['kelurahan'] ?? '');

    $agreement = isset($_POST['agreement']);

    $businessPhoto = null;
    $productPhoto = null;

    try {
        if ($name === '' || $email === '' || $phone === '' || $password === '') {
            throw new RuntimeException('Lengkapi seluruh data akun yang wajib diisi.');
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Format email tidak valid.');
        }

        if (strlen($password) < 8) {
            throw new RuntimeException('Kata sandi minimal 8 karakter.');
        }

        if ($password !== $passwordConfirmation) {
            throw new RuntimeException('Konfirmasi kata sandi tidak sama.');
        }

        if ($role === 'seller') {
            if (!$agreement) {
                throw new RuntimeException('Centang persetujuan sebelum mengirim pendaftaran.');
            }

            if (
                $businessName === '' || $category === '' || $ownership === '' ||
                $whatsapp === '' || $address === '' || $district === '' || $kelurahan === ''
            ) {
                throw new RuntimeException('Lengkapi seluruh data usaha yang wajib diisi.');
            }

            if (!in_array($nibStatus, ['has_nib', 'no_nib'], true)) {
                throw new RuntimeException('Pilih status kepemilikan NIB.');
            }

            if ($nibStatus === 'has_nib' && $nibNumber === '') {
                throw new RuntimeException('Masukkan nomor NIB.');
            }
        }

        if ($role === 'seller') {
            $businessPhoto = umkm_upload_photo('business_photo', 'tempat');
            $productPhoto = umkm_upload_photo('product_photo', 'produk');
        }

        $pdo->beginTransaction();

        $check = $pdo->prepare('SELECT id FROM users WHERE email = ? OR phone = ? LIMIT 1');
        $check->execute([$email, $phone]);

        if ($check->fetch()) {
            throw new RuntimeException('Email atau nomor WhatsApp sudah terdaftar.');
        }

        /*
         * Password tetap disimpan menggunakan password_hash agar tidak
         * tersimpan sebagai teks terbuka. File login harus menggunakan
         * password_verify() untuk memeriksa kata sandi.
         */
        $stmt = $pdo->prepare(
            'INSERT INTO users (name, email, phone, password, role) VALUES (?, ?, ?, ?, ?)'
        );

        $stmt->execute([
            $name,
            $email,
            $phone,
            password_hash($password, PASSWORD_DEFAULT),
            $role
        ]);

        $userId = (int)$pdo->lastInsertId();

        if ($role === 'seller') {
            $sellerStmt = $pdo->prepare(
                "INSERT INTO sellers
                (user_id, business_name, city, address, whatsapp, status, category,
                 ownership_status, nib_status, nib_number, district, kelurahan,
                 business_photo, product_photo)
                VALUES (?, ?, 'Medan', ?, ?, 'pending', ?, ?, ?, ?, ?, ?, ?, ?)"
            );

            $sellerStmt->execute([
                $userId,
                $businessName,
                $address,
                $whatsapp,
                $category,
                $ownership,
                $nibStatus,
                $nibStatus === 'has_nib' ? $nibNumber : null,
                $district,
                $kelurahan,
                $businessPhoto,
                $productPhoto
            ]);
        }

        $pdo->commit();

        set_flash(
            $role === 'seller'
                ? 'Pendaftaran UMKM berhasil dikirim dan menunggu verifikasi admin.'
                : 'Akun pembeli berhasil dibuat. Silakan masuk.',
            'success'
        );

        header('Location: login.php');
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if (!empty($businessPhoto)) {
            @unlink(dirname(__DIR__) . '/uploads/umkm/' . $businessPhoto);
        }

        if (!empty($productPhoto)) {
            @unlink(dirname(__DIR__) . '/uploads/umkm/' . $productPhoto);
        }

        $error = $e instanceof PDOException
            ? 'Pendaftaran gagal. Pastikan struktur database sudah sesuai dan email belum digunakan.'
            : $e->getMessage();
    }
}

require __DIR__ . '/../includes/header.php';
?>

<style>
.registration-page {
    max-width: 760px;
    margin: 28px auto 56px;
    padding: 0 18px;
    color: #263b32;
    font-family: 'DM Sans', sans-serif;
}
.reg-hero {
    padding: 24px;
    border-radius: 20px;
    background: linear-gradient(120deg, #e4f6ec, #edf1ff);
    border: 1px solid #e2eee7;
    margin-bottom: 18px;
}
.reg-hero .eyebrow {
    display: inline-flex;
    padding: 6px 10px;
    border-radius: 30px;
    background: #d2f0e1;
    color: #087b58;
    font-size: 10px;
    font-weight: 800;
}
.reg-hero h1 {
    font: 800 25px 'Plus Jakarta Sans', sans-serif;
    color: #173c2e;
    margin: 12px 0 6px;
}
.reg-hero p {
    font-size: 12px;
    color: #718078;
    line-height: 1.6;
    margin: 0;
}
.reg-steps {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 8px;
    margin: 18px 0;
}
.reg-step {
    text-align: center;
    font-size: 10px;
    color: #7b8981;
}
.reg-step b {
    display: grid;
    place-items: center;
    width: 28px;
    height: 28px;
    border-radius: 50%;
    background: #e9edfa;
    color: #58647a;
    margin: 0 auto 5px;
}
.reg-step.active b {
    background: #087b58;
    color: white;
}
.reg-card {
    background: #fff;
    border: 1px solid #e8eeea;
    border-radius: 17px;
    padding: 20px;
    margin: 14px 0;
    box-shadow: 0 4px 16px rgba(20, 50, 38, .045);
}
.reg-card h2 {
    font: 700 15px 'Plus Jakarta Sans', sans-serif;
    margin: 0 0 16px;
    color: #203b30;
}
.reg-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 13px;
}
.reg-field { min-width: 0; }
.reg-field.full { grid-column: 1 / -1; }
.reg-field label {
    display: block;
    font-size: 11px;
    font-weight: 700;
    margin-bottom: 7px;
    color: #33483e;
}
.reg-field input,
.reg-field select,
.reg-field textarea {
    width: 100%;
    box-sizing: border-box;
    border: 1px solid #dfe7e2;
    border-radius: 10px;
    background: #f8f9fd;
    padding: 12px;
    font: 12px 'DM Sans', sans-serif;
    color: #263b32;
    outline: none;
}
.reg-field textarea {
    min-height: 76px;
    resize: vertical;
}
.reg-field input:focus,
.reg-field select:focus,
.reg-field textarea:focus {
    border-color: #087b58;
    background: #fff;
    box-shadow: 0 0 0 3px #087b5812;
}
.reg-help {
    font-size: 10px;
    color: #89958e;
    margin-top: 5px;
    line-height: 1.45;
}
.reg-choice {
    display: flex;
    flex-wrap: wrap;
    gap: 7px;
}
.reg-choice label {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    border: 1px solid #dfe7e2;
    border-radius: 30px;
    padding: 8px 11px;
    font-size: 10px;
    background: #f7f8fc;
    cursor: pointer;
}
.reg-choice input { accent-color: #087b58; }
.reg-upload {
    border: 1px dashed #b9c9bf;
    border-radius: 12px;
    padding: 15px;
    background: #fbfcfb;
}
.reg-upload input { background: white; }
.reg-alert {
    padding: 12px 14px;
    border-radius: 10px;
    background: #fff0ef;
    color: #a13e38;
    font-size: 12px;
    margin-bottom: 14px;
}
.reg-notice {
    padding: 14px;
    border-radius: 13px;
    background: #edf1ff;
    border: 1px solid #e2e8ff;
    font-size: 11px;
    color: #68758a;
    line-height: 1.55;
    margin: 14px 0;
}
.reg-submit {
    width: 100%;
    border: 0;
    border-radius: 11px;
    background: linear-gradient(110deg, #087b58, #07966c);
    color: white;
    font-weight: 800;
    padding: 15px;
    cursor: pointer;
}
.reg-submit:hover { filter: brightness(.96); }
.reg-login {
    text-align: center;
    font-size: 11px;
    color: #77837c;
    margin-top: 16px;
}
.reg-login a {
    color: #087b58;
    font-weight: 800;
    text-decoration: none;
}
.seller-only[hidden],
.buyer-only[hidden],
.nib-number[hidden] {
    display: none !important;
}
.reg-terms {
    display: flex;
    gap: 9px;
    align-items: flex-start;
    font-size: 11px;
    color: #65736b;
    line-height: 1.5;
    margin: 16px 2px;
}
.reg-terms input {
    margin-top: 2px;
    accent-color: #087b58;
    flex: 0 0 auto;
}
.reg-terms a {
    color: #087b58;
    font-weight: 700;
}
@media (max-width: 600px) {
    .registration-page { margin: 12px auto 35px; padding: 0 14px; }
    .reg-hero { padding: 20px; }
    .reg-hero h1 { font-size: 22px; }
    .reg-card { padding: 16px; }
    .reg-grid { grid-template-columns: 1fr; }
    .reg-field.full { grid-column: auto; }
}
</style>

<main class="registration-page">
    <?php if ($error): ?>
        <div class="reg-alert"><?= e($error) ?></div>
    <?php endif; ?>

    <section class="reg-hero">
        <span class="eyebrow" >♧ Mitra Kebanggaan Medan</span>
        <h1>Daftar Mitra UMKM</h1>
        <p>
            Bergabung dengan komunitas belanja lokal Medan. Nikmati kemudahan menemukan produk kuliner, kriya, dan kopi khas Sumatera Utara.
        </p>
    </section>

    <div class="reg-steps" id="sellerSteps">
        <div class="reg-step active"><b>1</b>Data Akun</div>
        <div class="reg-step"><b>2</b>Data Usaha</div>
        <div class="reg-step"><b>3</b>Verifikasi</div>
    </div>

    <form method="post" enctype="multipart/form-data" id="registrationForm">
        <section class="reg-card">
            <h2>♙ Data Akun</h2>

            <div class="reg-grid">
                <div class="reg-field full">
                    <label>Jenis pendaftaran</label>
                    <div class="reg-choice">
                        <span style="display:inline-flex;align-items:center;gap:7px;border:1px solid #cfe8dc;border-radius:30px;padding:9px 13px;background:#edf8f2;color:#087b58;font-size:11px;font-weight:700">
                            🏪 Pelaku UMKM
                        </span>
                    </div>
                    <div class="reg-help">Halaman ini khusus untuk pendaftaran mitra UMKM.</div>
                </div>

                <div class="reg-field">
                    <label>Nama lengkap *</label>
                    <input name="name" required value="<?= e($_POST['name'] ?? '') ?>"
                           placeholder="Nama sesuai identitas">
                </div>

                <div class="reg-field">
                    <label>Email *</label>
                    <input type="email" name="email" required value="<?= e($_POST['email'] ?? '') ?>"
                           placeholder="nama@email.com">
                </div>

                <div class="reg-field">
                    <label>Nomor WhatsApp *</label>
                    <input name="phone" required value="<?= e($_POST['phone'] ?? '') ?>"
                           placeholder="08123456789">
                    <div class="reg-help">Gunakan nomor WhatsApp yang aktif.</div>
                </div>

                <div class="reg-field">
                    <label>Kata sandi *</label>
                    <input type="password" name="password" id="password" minlength="8" required
                           placeholder="Minimal 8 karakter" autocomplete="new-password">
                    <div class="reg-help">Gunakan kata sandi yang kuat dan jangan dibagikan.</div>
                </div>

                <div class="reg-field full">
                    <label>Konfirmasi kata sandi *</label>
                    <input type="password" name="password_confirmation" id="passwordConfirmation"
                           minlength="8" required placeholder="Ulangi kata sandi Anda"
                           autocomplete="new-password">
                </div>
            </div>
        </section>

        <div class="seller-only" id="sellerFields">
            <section class="reg-card">
                <h2>♧ Data Pemilik & Merek</h2>
                <div class="reg-grid">
                    <div class="reg-field full">
                        <label>Nama Usaha / Merek Dagang *</label>
                        <input name="business_name" value="<?= e($_POST['business_name'] ?? '') ?>"
                               placeholder="Contoh: Kedai Kopi Medan">
                    </div>

                    <div class="reg-field full">
                        <label>Kategori Komoditas Utama *</label>
                        <select name="category">
                            <option value="">Pilih kategori</option>
                            <?php foreach (['Kuliner & Minuman', 'Kriya & Tenun Ulos', 'Fashion & Batik Medan', 'Jasa Kreatif'] as $cat): ?>
                                <option value="<?= e($cat) ?>"
                                    <?= (($_POST['category'] ?? '') === $cat) ? 'selected' : '' ?>>
                                    <?= e($cat) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="reg-field full">
                        <label>Status Kepemilikan Usaha *</label>
                        <select name="ownership">
                            <option value="">Pilih status</option>
                            <?php foreach (['Milik sendiri', 'Keluarga', 'Kemitraan'] as $ownershipOption): ?>
                                <option value="<?= e($ownershipOption) ?>"
                                    <?= (($_POST['ownership'] ?? '') === $ownershipOption) ? 'selected' : '' ?>>
                                    <?= e($ownershipOption) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </section>

            <section class="reg-card">
                <h2>♧ Legalitas & Izin Usaha</h2>
                <div class="reg-field">
                    <label>Status Nomor Induk Berusaha (NIB) *</label>
                    <div class="reg-choice" style="margin:8px 0">
                        <label>
                            <input type="radio" name="nib_status" value="has_nib"
                                <?= (($_POST['nib_status'] ?? 'no_nib') === 'has_nib') ? 'checked' : '' ?>>
                            Sudah memiliki NIB
                        </label>
                        <label>
                            <input type="radio" name="nib_status" value="no_nib"
                                <?= (($_POST['nib_status'] ?? 'no_nib') === 'no_nib') ? 'checked' : '' ?>>
                            Belum memiliki NIB
                        </label>
                    </div>

                    <div class="reg-field nib-number" id="nibNumberField" hidden>
                        <input name="nib_number" value="<?= e($_POST['nib_number'] ?? '') ?>"
                               placeholder="Masukkan nomor NIB">
                    </div>

                    <div class="reg-help">
                        Informasi NIB digunakan sebagai bagian dari proses pemeriksaan administrasi oleh pengelola.
                    </div>
                </div>
            </section>

            <section class="reg-card">
                <h2>♧ Lokasi & Kontak Bisnis</h2>
                <div class="reg-grid">
                    <div class="reg-field full">
                        <label>Nomor WhatsApp Bisnis *</label>
                        <input name="whatsapp" value="<?= e($_POST['whatsapp'] ?? '') ?>"
                               placeholder="+62 812 3456 7890">
                    </div>

                    <div class="reg-field full">
                        <label>Alamat Operasional *</label>
                        <textarea name="address" placeholder="Nama jalan, nomor, dan patokan lokasi"><?= e($_POST['address'] ?? '') ?></textarea>
                    </div>

                    <div class="reg-field">
                        <label>Kecamatan *</label>
                        <select name="district">
                            <option value="">Pilih Kecamatan</option>
                            <?php
                            $districts = [
                                'Medan Amplas', 'Medan Area', 'Medan Barat', 'Medan Baru',
                                'Medan Belawan', 'Medan Deli', 'Medan Denai', 'Medan Helvetia',
                                'Medan Johor', 'Medan Kota', 'Medan Labuhan', 'Medan Maimun',
                                'Medan Marelan', 'Medan Perjuangan', 'Medan Petisah',
                                'Medan Polonia', 'Medan Selayang', 'Medan Sunggal',
                                'Medan Tembung', 'Medan Timur', 'Medan Tuntungan'
                            ];
                            foreach ($districts as $districtOption):
                            ?>
                                <option value="<?= e($districtOption) ?>"
                                    <?= (($_POST['district'] ?? '') === $districtOption) ? 'selected' : '' ?>>
                                    <?= e($districtOption) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="reg-field">
                        <label>Kelurahan *</label>
                        <input name="kelurahan" value="<?= e($_POST['kelurahan'] ?? '') ?>"
                               placeholder="Nama kelurahan">
                    </div>
                </div>
            </section>

            <section class="reg-card">
                <h2>▧ Foto Tempat / Produk Sampel</h2>
                <div class="reg-grid">
                    <div class="reg-field reg-upload">
                        <label>Foto Tempat Usaha</label>
                        <input type="file" name="business_photo"
                               accept="image/jpeg,image/png,image/webp">
                        <div class="reg-help">JPG, PNG, WEBP · Maksimal 5 MB</div>
                    </div>

                    <div class="reg-field reg-upload">
                        <label>Foto Produk Unggulan</label>
                        <input type="file" name="product_photo"
                               accept="image/jpeg,image/png,image/webp">
                        <div class="reg-help">JPG, PNG, WEBP · Maksimal 5 MB</div>
                    </div>
                </div>
            </section>

            <section class="reg-notice">
                <b>ⓘ Informasi Verifikasi</b><br>
                Pendaftaran usaha akan berstatus menunggu (pending). Admin akan memeriksa data
                sebelum usaha ditampilkan di katalog.
            </section>

            <label class="reg-terms">
                <input type="checkbox" name="agreement" value="1"
                    <?= isset($_POST['agreement']) ? 'checked' : '' ?>>
                <span>
                    Saya menyatakan data usaha yang dimasukkan adalah benar dan dapat dipertanggungjawabkan.
                </span>
            </label>
        </div>

        <button class="reg-submit" type="submit" id="registerSubmit">
            Kirim Pendaftaran UMKM
        </button>

        <div class="reg-login">
            Sudah punya akun?
            <a href="login.php">Masuk di sini</a>
        </div>
    </form>
</main>

<script>
(function () {
    const nibInputs = document.querySelectorAll('input[name="nib_status"]');
    const nibField = document.getElementById('nibNumberField');
    const form = document.getElementById('registrationForm');

    function updateNib() {
        const hasNib = document.querySelector('input[name="nib_status"]:checked')?.value === 'has_nib';
        if (!nibField) return;
        nibField.hidden = !hasNib;
        const input = nibField.querySelector('input');
        input.required = hasNib;
    }

    nibInputs.forEach(function (el) {
        el.addEventListener('change', updateNib);
    });

    form.addEventListener('submit', function (event) {
        const password = document.getElementById('password').value;
        const confirmation = document.getElementById('passwordConfirmation').value;
        if (password !== confirmation) {
            event.preventDefault();
            alert('Konfirmasi kata sandi tidak sama.');
            document.getElementById('passwordConfirmation').focus();
        }
    });

    updateNib();
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

$pageTitle = 'Daftar Akun Pembeli';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim($_POST['name'] ?? '');
    $phone = preg_replace('/\s+/', '', trim($_POST['phone'] ?? ''));
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $passwordConfirmation = $_POST['password_confirmation'] ?? '';
    $agreement = isset($_POST['buyer_agreement']);

    try {
        if ($name === '' || $phone === '' || $email === '' || $password === '') {
            throw new RuntimeException('Lengkapi seluruh data yang wajib diisi.');
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Format alamat email tidak valid.');
        }

        if (strlen($password) < 8) {
            throw new RuntimeException('Kata sandi minimal 8 karakter.');
        }

        if ($password !== $passwordConfirmation) {
            throw new RuntimeException('Konfirmasi kata sandi tidak sama.');
        }

        if (!$agreement) {
            throw new RuntimeException('Setujui syarat dan ketentuan sebelum membuat akun.');
        }

        $check = $pdo->prepare('SELECT id FROM users WHERE email = ? OR phone = ? LIMIT 1');
        $check->execute([$email, $phone]);
        if ($check->fetch()) {
            throw new RuntimeException('Email atau nomor WhatsApp sudah terdaftar.');
        }

        $stmt = $pdo->prepare(
            'INSERT INTO users (name, email, phone, password, role) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $name,
            $email,
            $phone,
            password_hash($password, PASSWORD_DEFAULT),
            'buyer'
        ]);

        set_flash('Akun pembeli berhasil dibuat. Silakan masuk.', 'success');
        header('Location: login.php');
        exit;
    } catch (Throwable $e) {
        $error = $e instanceof PDOException
            ? 'Pendaftaran gagal. Pastikan email dan nomor WhatsApp belum digunakan serta struktur database sesuai.'
            : $e->getMessage();
    }
}

require __DIR__ . '/../includes/header.php';
?>

<style>
.buyer-register-page{max-width:720px;margin:24px auto 56px;padding:0 16px;color:#25382f;font-family:'DM Sans',sans-serif}
.buyer-register-hero{position:relative;overflow:hidden;padding:25px 24px;border-radius:20px;background:linear-gradient(112deg,#087b58 0%,#07966c 58%,#b34b16 100%);color:#fff;margin-bottom:20px}
.buyer-register-hero:after{content:'◇';position:absolute;right:22px;top:18px;font-size:92px;line-height:1;color:#ffffff30;font-weight:300;transform:rotate(-12deg)}
.buyer-register-hero .eyebrow{display:inline-flex;align-items:center;gap:7px;padding:6px 11px;border-radius:30px;background:#ffffff2c;color:#fff;font-size:10px;font-weight:800;letter-spacing:.3px}
.buyer-register-hero h1{position:relative;z-index:1;font:800 25px/1.25 'Plus Jakarta Sans',sans-serif;margin:12px 0 7px;color:#fff;max-width:510px}
.buyer-register-hero p{position:relative;z-index:1;margin:0;max-width:520px;color:#ffffffed;font-size:12px;line-height:1.65}
.buyer-register-card{background:#fff;border:1px solid #e9eeeb;border-radius:18px;padding:22px;box-shadow:0 5px 18px #183c2b0b}
.buyer-register-fields{display:grid;grid-template-columns:1fr 1fr;gap:17px 16px}
.buyer-register-field{min-width:0}
.buyer-register-field.full{grid-column:1/-1}
.buyer-register-field label{display:block;margin:0 0 8px;font-size:12px;font-weight:700;color:#263b32}
.buyer-register-field input,.buyer-register-field select{box-sizing:border-box;width:100%;min-height:49px;border:1px solid #e0e5ec;border-radius:12px;background:#f5f5fc;padding:12px 14px;color:#25382f;font:13px 'DM Sans',sans-serif;outline:none}
.buyer-register-field input:focus,.buyer-register-field select:focus{border-color:#07845d;background:#fff;box-shadow:0 0 0 3px #07845d15}
.buyer-register-field input::placeholder{color:#929ba5}
.buyer-register-help{font-size:10px;line-height:1.5;color:#78847d;margin:7px 1px 0}
.buyer-register-password{position:relative}
.buyer-register-password input{padding-right:48px}
.buyer-register-password button{position:absolute;right:8px;top:50%;transform:translateY(-50%);border:0;background:transparent;color:#64736b;font-size:17px;cursor:pointer;padding:7px}
.buyer-strength{display:flex;gap:5px;margin-top:9px}
.buyer-strength span{height:5px;flex:1;border-radius:10px;background:#e3e6f6}
.buyer-strength-label{display:flex;justify-content:space-between;gap:10px;margin-top:5px;font-size:10px;color:#89938d}
.buyer-terms{display:flex;align-items:flex-start;gap:9px;margin:20px 1px;color:#66736c;font-size:11px;line-height:1.6}
.buyer-terms input{margin:3px 0 0;accent-color:#087b58;flex:0 0 auto}
.buyer-terms a{color:#087b58;font-weight:700}
.buyer-register-submit{width:100%;min-height:52px;border:0;border-radius:12px;background:linear-gradient(110deg,#087b58,#07966c);color:#fff;font:800 13px 'DM Sans',sans-serif;box-shadow:0 7px 16px #087b5830;cursor:pointer}
.buyer-register-submit:hover{filter:brightness(.97)}
.buyer-login-link{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-top:18px;padding:17px 18px;border-radius:15px;background:linear-gradient(110deg,#fff1e9,#f0f2ff);text-decoration:none;color:#34443b}
.buyer-login-link small{display:block;color:#77827c;font-size:11px;margin-bottom:3px}
.buyer-login-link b{font:800 16px 'Plus Jakarta Sans',sans-serif;color:#a34b2c}
.buyer-login-icon{display:grid;place-items:center;width:40px;height:40px;border-radius:13px;background:#ffe0d2;color:#a34b2c;font-size:20px}
.buyer-security{margin-top:18px;padding:18px;border:1px solid #e5e9fa;border-radius:16px;background:linear-gradient(115deg,#f0f2ff,#f2f8f4);color:#59675f}
.buyer-security b{display:block;margin-bottom:7px;color:#263b32;font-size:11px}
.buyer-security p{margin:0;font-size:11px;line-height:1.6}
.buyer-security-foot{display:flex;justify-content:space-between;gap:10px;border-top:1px solid #dce2eb;margin-top:13px;padding-top:11px;font-size:10px;color:#78847d}
.buyer-register-alert{margin-bottom:14px;padding:12px 14px;border-radius:11px;background:#fff0ef;color:#a13e38;font-size:12px}
@media(max-width:600px){.buyer-register-page{margin:14px auto 35px;padding:0 14px}.buyer-register-hero{padding:21px 19px}.buyer-register-hero h1{font-size:22px;max-width:85%}.buyer-register-card{padding:17px}.buyer-register-fields{grid-template-columns:1fr;gap:15px}.buyer-register-field.full{grid-column:auto}.buyer-security-foot{flex-wrap:wrap}}
</style>

<main class="buyer-register-page">
    <?php if ($error): ?>
        <div class="buyer-register-alert"><?= e($error) ?></div>
    <?php endif; ?>

    <section class="buyer-register-hero">
        <span class="eyebrow">♧ DUKUNG PRODUK LOKAL MEDAN</span>
        <h1>Jelajahi Cita Rasa &amp; Kriya Khas Sumut</h1>
        <p>Bergabung dengan komunitas Belanja Lokal Medan. Dapatkan kemudahan menemukan kuliner, kriya, dan kopi khas Sumatera Utara langsung ke depan pintu Anda.</p>
    </section>

    <form class="buyer-register-card" method="post" id="buyerRegisterForm">
        <div class="buyer-register-fields">
            <div class="buyer-register-field full">
                <label for="buyerName">Nama Lengkap *</label>
                <input id="buyerName" name="name" required autocomplete="name"
                       value="<?= e($_POST['name'] ?? '') ?>" placeholder="Contoh: Ucok Siregar">
            </div>

            <div class="buyer-register-field full">
                <label for="buyerPhone">Nomor WhatsApp Aktif *</label>
                <input id="buyerPhone" name="phone" required autocomplete="tel"
                       value="<?= e($_POST['phone'] ?? '') ?>" placeholder="+62 812-3456-7890">
                <div class="buyer-register-help">Digunakan untuk koordinasi pengiriman pesanan dan informasi akun.</div>
            </div>

            <div class="buyer-register-field full">
                <label for="buyerEmail">Alamat Email *</label>
                <input id="buyerEmail" type="email" name="email" required autocomplete="email"
                       value="<?= e($_POST['email'] ?? '') ?>" placeholder="nama@email.com">
                <div class="buyer-register-help">Digunakan untuk identitas akun dan menerima informasi layanan.</div>
            </div>

            <div class="buyer-register-field full">
                <label for="buyerPassword">Buat Kata Sandi Baru *</label>
                <div class="buyer-register-password">
                    <input id="buyerPassword" type="password" name="password" minlength="8" required
                           autocomplete="new-password" placeholder="Minimal 8 karakter unik">
                    <button type="button" data-toggle-password="buyerPassword" aria-label="Tampilkan kata sandi">◉</button>
                </div>
                <div class="buyer-strength" aria-hidden="true"><span></span><span></span><span></span><span></span></div>
                <div class="buyer-strength-label"><span>Kekuatan Sandi:</span><b id="buyerStrengthText">Belum Diisi</b></div>
            </div>

            <div class="buyer-register-field full">
                <label for="buyerPasswordConfirmation">Konfirmasi Kata Sandi *</label>
                <div class="buyer-register-password">
                    <input id="buyerPasswordConfirmation" type="password" name="password_confirmation"
                           minlength="8" required autocomplete="new-password" placeholder="Ulangi kata sandi Anda">
                    <button type="button" data-toggle-password="buyerPasswordConfirmation" aria-label="Tampilkan konfirmasi kata sandi">◉</button>
                </div>
            </div>
        </div>

        <label class="buyer-terms">
            <input type="checkbox" name="buyer_agreement" value="1" required
                <?= isset($_POST['buyer_agreement']) ? 'checked' : '' ?>>
            <span>Saya menyetujui <a href="/medan_umkm_connect/terms.php" target="_blank" rel="noopener">Syarat &amp; Ketentuan Layanan Belanja</a> serta <a href="/medan_umkm_connect/terms.php" target="_blank" rel="noopener">Kebijakan Privasi Perlindungan Konsumen</a> Medan UMKM Connect.</span>
        </label>

        <button class="buyer-register-submit" type="submit">Daftar Akun Pembeli&nbsp; →</button>

        <a class="buyer-login-link" href="login.php">
            <span><small>Sudah punya akun belanja?</small><b>Masuk di sini&nbsp; ›</b></span>
            <span class="buyer-login-icon">⇥</span>
        </a>
    </form>

    <section class="buyer-security">
        <b>♧ KEAMANAN TERJAMIN &amp; TERDAFTAR</b>
        <p>Data akun diproses untuk layanan Medan UMKM Connect. Kata sandi disimpan dalam bentuk hash dan tidak ditampilkan sebagai teks biasa.</p>
        <div class="buyer-security-foot"><span>Dinas Koperasi &amp; UMKM Kota Medan</span><span>v2.4.0 Secure</span></div>
    </section>
</main>

<script>
(function () {
    document.querySelectorAll('[data-toggle-password]').forEach(function (button) {
        button.addEventListener('click', function () {
            const input = document.getElementById(button.dataset.togglePassword);
            if (!input) return;
            input.type = input.type === 'password' ? 'text' : 'password';
            button.textContent = input.type === 'password' ? '◉' : '◎';
        });
    });

    const password = document.getElementById('buyerPassword');
    const bars = document.querySelectorAll('.buyer-strength span');
    const strengthText = document.getElementById('buyerStrengthText');

    password.addEventListener('input', function () {
        const value = password.value;
        let score = 0;
        if (value.length >= 8) score++;
        if (/[A-Z]/.test(value) && /[a-z]/.test(value)) score++;
        if (/\d/.test(value)) score++;
        if (/[^A-Za-z0-9]/.test(value)) score++;
        bars.forEach(function (bar, index) {
            bar.style.background = index < score ? '#07845d' : '#e3e6f6';
        });
        strengthText.textContent = value.length === 0 ? 'Belum Diisi' :
            (score <= 1 ? 'Lemah' : score <= 2 ? 'Sedang' : score === 3 ? 'Kuat' : 'Sangat Kuat');
    });

    document.getElementById('buyerRegisterForm').addEventListener('submit', function (event) {
        const first = document.getElementById('buyerPassword').value;
        const second = document.getElementById('buyerPasswordConfirmation').value;
        if (first !== second) {
            event.preventDefault();
            alert('Konfirmasi kata sandi tidak sama.');
            document.getElementById('buyerPasswordConfirmation').focus();
        }
    });
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>

