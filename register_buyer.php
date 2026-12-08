
<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

$pageTitle = 'Daftar Akun Pembeli';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim($_POST['name'] ?? '');
    $phone = preg_replace('/\s+/', '', trim($_POST['phone'] ?? ''));
    $email = trim($_POST['email'] ?? '');
    $district = trim($_POST['district'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm = $_POST['password_confirmation'] ?? '';
    $agreement = isset($_POST['agreement']);

    try {
        if ($name === '' || $phone === '' || $district === '' || $password === '') {
            throw new RuntimeException('Lengkapi seluruh data yang wajib diisi.');
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Format email tidak valid.');
        }
        if (strlen($password) < 8) {
            throw new RuntimeException('Kata sandi minimal 8 karakter.');
        }
        if ($password !== $confirm) {
            throw new RuntimeException('Konfirmasi kata sandi tidak sama.');
        }
        if (!$agreement) {
            throw new RuntimeException('Setujui syarat dan ketentuan sebelum mendaftar.');
        }

        $check = $pdo->prepare('SELECT id FROM users WHERE phone = ? OR (? <> "" AND email = ?) LIMIT 1');
        $check->execute([$phone, $email, $email]);
        if ($check->fetch(PDO::FETCH_ASSOC)) {
            throw new RuntimeException('Nomor WhatsApp atau email sudah terdaftar.');
        }

        // Mengikuti konfigurasi login lokal saat ini yang menggunakan perbandingan teks biasa.
        // Untuk website publik, wajib beralih ke password_hash() dan password_verify().
        $stmt = $pdo->prepare(
            "INSERT INTO users (name, email, phone, password, role, district)
             VALUES (?, ?, ?, ?, 'buyer', ?)"
        );
        $stmt->execute([$name, $email !== '' ? $email : null, $phone, $password, $district]);

        set_flash('Akun pembeli berhasil dibuat. Silakan masuk menggunakan nomor WhatsApp atau email.', 'success');
        header('Location: login.php');
        exit;
    } catch (Throwable $e) {
        $error = $e instanceof PDOException
            ? 'Pendaftaran gagal. Periksa pembaruan database atau pastikan nomor WhatsApp belum digunakan.'
            : $e->getMessage();
    }
}

require __DIR__ . '/../includes/header.php';
?>

<main class="buyer-register">
    <div class="buyer-top">
        <a href="/medan_umkm_connect/" aria-label="Kembali">←</a>
        <h1>Daftar Akun Pembeli</h1>
        <!-- Ikon tautan daftar UMKM dihapus sesuai permintaan. -->
    </div>

    <?php if ($error): ?><div class="buyer-error"><?= e($error) ?></div><?php endif; ?>

    <section class="buyer-hero">
        <span class="tag">♧ DUKUNG PRODUK LOKAL MEDAN</span>
        <h2>Jelajahi Cita Rasa & Kriya Khas Sumut</h2>
        <p>Bergabung dengan Komunitas Belanja Lokal Medan. Dapatkan kemudahan memesan kuliner, kriya, dan kopi khas Sumut langsung ke depan pintu Anda.</p>
    </section>

    <form class="buyer-panel" method="post" action="">
        <div class="buyer-field">
            <label for="buyer-name">Nama Lengkap <span>*</span></label>
            <div class="buyer-input"><span class="field-icon">♙</span><input id="buyer-name" name="name" required value="<?= e($_POST['name'] ?? '') ?>" placeholder="Contoh: Ucok Siregar"></div>
        </div>

        <div class="buyer-field">
            <label for="buyer-phone">Nomor WhatsApp Aktif <span>*</span></label>
            <div class="buyer-input"><span class="phone-prefix">+62</span><input id="buyer-phone" name="phone" required value="<?= e($_POST['phone'] ?? '') ?>" placeholder="812-3456-7890" inputmode="tel"><span class="field-icon">▤</span></div>
            <p class="hint">♧ Digunakan kurir lokal Medan untuk koordinasi pengiriman pesanan.</p>
        </div>

        <div class="buyer-field">
            <label for="buyer-email">Alamat Email <span class="optional">Opsional</span></label>
            <div class="buyer-input"><span class="field-icon">✉</span><input id="buyer-email" type="email" name="email" value="<?= e($_POST['email'] ?? '') ?>" placeholder="nama@email.com"></div>
            <p class="hint">Direkomendasikan untuk menerima struk resmi & kupon promo UMKM.</p>
        </div>

        <div class="buyer-field">
            <label for="buyer-district">Kecamatan Tempat Tinggal <span>*</span></label>
            <div class="buyer-input"><span class="field-icon">⌖</span>
                <select id="buyer-district" name="district" required>
                    <option value="">Pilih Kecamatan di Medan...</option>
                    <?php foreach (['Medan Amplas','Medan Area','Medan Barat','Medan Baru','Medan Belawan','Medan Deli','Medan Denai','Medan Helvetia','Medan Johor','Medan Kota','Medan Labuhan','Medan Maimun','Medan Marelan','Medan Perjuangan','Medan Petisah','Medan Polonia','Medan Selayang','Medan Sunggal','Medan Tembung','Medan Timur','Medan Tuntungan'] as $district): ?>
                        <option value="<?= e($district) ?>" <?= (($_POST['district'] ?? '') === $district) ? 'selected' : '' ?>><?= e($district) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="buyer-field">
            <label for="buyer-password">Buat Kata Sandi Baru <span>*</span></label>
            <div class="buyer-input"><span class="field-icon">♙</span><input id="buyer-password" type="password" name="password" minlength="8" required placeholder="Minimal 8 karakter unik"><button class="password-toggle" type="button" data-toggle="buyer-password" aria-label="Tampilkan kata sandi">◎</button></div>
            <div class="strength" aria-hidden="true"><span></span><span></span><span></span><span></span></div>
            <div class="strength-label"><span>Kekuatan Sandi:</span><b id="strength-text">Belum Diisi</b></div>
        </div>

        <div class="buyer-field">
            <label for="buyer-confirm">Konfirmasi Kata Sandi <span>*</span></label>
            <div class="buyer-input"><span class="field-icon">⟲</span><input id="buyer-confirm" type="password" name="password_confirmation" minlength="8" required placeholder="Ulangi kata sandi Anda"><button class="password-toggle" type="button" data-toggle="buyer-confirm" aria-label="Tampilkan konfirmasi kata sandi">◎</button></div>
        </div>

        <label class="buyer-check"><input type="checkbox" name="agreement" value="1" required> <span>Saya menyetujui <a href="/medan_umkm_connect/terms.php">Syarat & Ketentuan Layanan Belanja</a> serta <a href="/medan_umkm_connect/privacy.php">Kebijakan Privasi Perlindungan Konsumen</a> Medan UMKM Connect.</span></label>

        <button class="buyer-submit" type="submit">Daftar Akun Pembeli&nbsp; →</button>
        <div class="buyer-or">ATAU</div>
        <button class="buyer-google" type="button" disabled title="Integrasi Google belum dikonfigurasi">🌐 &nbsp; Daftar Cepat dengan Google</button>
    </form>

</main>

<script>
document.querySelectorAll('[data-toggle]').forEach(button => {
    button.addEventListener('click', () => {
        const input = document.getElementById(button.dataset.toggle);
        input.type = input.type === 'password' ? 'text' : 'password';
        button.textContent = input.type === 'password' ? '◎' : '◉';
    });
});
const password = document.getElementById('buyer-password');
const strengthText = document.getElementById('strength-text');
const bars = document.querySelectorAll('.strength span');
password.addEventListener('input', () => {
    const value = password.value;
    let score = 0;
    if (value.length >= 8) score++;
    if (/[A-Z]/.test(value) && /[a-z]/.test(value)) score++;
    if (/\d/.test(value)) score++;
    if (/[^A-Za-z0-9]/.test(value)) score++;
    const labels = ['Belum Diisi','Lemah','Cukup','Kuat','Sangat Kuat'];
    strengthText.textContent = labels[score];
    bars.forEach((bar, i) => bar.style.background = i < score ? '#087b58' : '#dce3f5');
});
</script>

<style>
.buyer-register{max-width:520px;margin:22px auto 48px;padding:0 16px;color:#202d28;font-family:'DM Sans',sans-serif}
.buyer-top{position:relative;display:flex;align-items:center;justify-content:center;min-height:28px;margin:0 2px 20px}
.buyer-top>a:first-child{position:absolute;left:0;top:50%;transform:translateY(-50%);z-index:1}
.buyer-top h1{width:100%;text-align:center}
.buyer-top a{color:#183b2e;text-decoration:none;font-size:14px}
.buyer-top h1{font:700 18px 'Plus Jakarta Sans',sans-serif;margin:0}
.buyer-hero{position:relative;overflow:hidden;border-radius:17px;padding:19px 18px 18px;background:linear-gradient(115deg,#087b58 0%,#07845f 58%,#a6420d 100%);color:#fff;margin-bottom:20px}
.buyer-hero:after{content:'◇';position:absolute;right:17px;top:20px;font-size:66px;line-height:1;color:#ffffff30;transform:rotate(-12deg)}
.buyer-hero .tag{display:inline-block;padding:5px 9px;border-radius:20px;background:#ffffff26;font-size:10px;font-weight:700;letter-spacing:.2px}
.buyer-hero h2{position:relative;z-index:1;font:800 20px/1.25 'Plus Jakarta Sans',sans-serif;margin:11px 0 6px;max-width:340px}
.buyer-hero p{position:relative;z-index:1;font-size:12px;line-height:1.5;margin:0;max-width:350px;color:#f1fff8}
.buyer-panel{background:#fff;border:1px solid #edf0ee;border-radius:17px;padding:19px 17px;box-shadow:0 5px 18px #183b2e08}
.buyer-field{margin-bottom:17px}
.buyer-field label{display:flex;align-items:center;justify-content:space-between;gap:8px;font-size:12px;font-weight:600;margin-bottom:7px;color:#1f3028}
.buyer-field label .optional{background:#eef1fb;border-radius:20px;padding:3px 8px;font-size:10px;font-weight:500}
.buyer-input{display:flex;align-items:center;gap:9px;min-height:49px;padding:0 12px;border-radius:11px;background:#f3f3fc;border:1px solid transparent}
.buyer-input:focus-within{border-color:#07845f;background:#fff;box-shadow:0 0 0 3px #07845f12}
.buyer-input .field-icon{color:#63716a;font-size:17px;flex:0 0 auto}
.buyer-input input,.buyer-input select{min-width:0;width:100%;border:0;outline:0;background:transparent;color:#263b32;font:12px 'DM Sans',sans-serif}
.buyer-input input::placeholder{color:#89918e}
.buyer-input select{appearance:auto}
.phone-prefix{font-size:12px;font-weight:700;color:#34483e;padding-right:9px;border-right:1px solid #cfd8d2}
.buyer-field .hint{font-size:10px;line-height:1.45;color:#6f7d75;margin:7px 1px 0}
.buyer-field .hint .hint-icon{margin-right:4px}
.password-toggle{border:0;background:none;color:#68766e;padding:3px;cursor:pointer;font-size:17px}
.strength{display:flex;gap:4px;margin-top:8px}
.strength span{height:5px;flex:1;border-radius:8px;background:#dce3f5}
.strength-label{display:flex;justify-content:space-between;font-size:10px;color:#7c8982;margin-top:5px}
.buyer-check{display:flex;align-items:flex-start;gap:9px;font-size:10px;line-height:1.55;color:#58665e;margin:16px 1px}
.buyer-check input{margin-top:2px;accent-color:#087b58}
.buyer-check a{color:#075f46;text-decoration:underline}
.buyer-submit{width:100%;border:0;border-radius:11px;padding:15px;background:linear-gradient(110deg,#087b58,#078d65);color:white;font:700 13px 'DM Sans',sans-serif;box-shadow:0 6px 12px #087b582b;cursor:pointer}
.buyer-or{display:flex;align-items:center;gap:12px;margin:18px 0 12px;color:#87928c;font-size:10px}
.buyer-or:before,.buyer-or:after{content:'';height:1px;background:#e7ece8;flex:1}
.buyer-google{width:100%;border:0;border-radius:10px;padding:13px;background:#f3f3fc;color:#29362f;font:600 12px 'DM Sans',sans-serif;cursor:pointer}
.buyer-google:disabled{opacity:.75;cursor:not-allowed}
.buyer-error{padding:11px 13px;border-radius:10px;background:#fff0ef;color:#a13e38;font-size:11px;margin-bottom:13px}
@media(max-width:600px){.buyer-register{margin:12px auto 30px;padding:0 14px}.buyer-top h1{font-size:16px}.buyer-hero{padding:18px}.buyer-hero h2{font-size:19px}.buyer-panel{padding:17px 15px}}
</style>

<?php require __DIR__ . '/../includes/footer.php'; ?>

