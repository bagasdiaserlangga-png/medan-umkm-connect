
<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

$pageTitle = 'Masuk Akun';

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $identity = trim($_POST['identity'] ?? '');
    $password = (string)($_POST['password'] ?? '');

    // Login dapat menggunakan email atau nomor WhatsApp.
    // Nomor WhatsApp dinormalisasi agar 0812..., 62812..., dan +62812... cocok.
    if ($identity === '' || $password === '') {
        set_flash('Nomor WhatsApp/email dan kata sandi wajib diisi.', 'error');
    } else {
        // Buat beberapa bentuk nomor agar input 08..., 8..., 62...,
        // dan +62... tetap cocok dengan nomor yang tersimpan di database.
        $identityDigits = preg_replace('/\D+/', '', $identity);
        $phoneCandidates = [];

        if ($identityDigits !== '') {
            $phoneCandidates[] = $identityDigits;

            if (substr($identityDigits, 0, 1) === '0') {
                $phoneCandidates[] = '62' . substr($identityDigits, 1);
            } elseif (substr($identityDigits, 0, 2) === '62') {
                $phoneCandidates[] = '0' . substr($identityDigits, 2);
            } elseif (substr($identityDigits, 0, 1) === '8') {
                $phoneCandidates[] = '0' . $identityDigits;
                $phoneCandidates[] = '62' . $identityDigits;
            }
        }

        $phoneCandidates = array_values(array_unique(array_filter($phoneCandidates)));

        try {
            // Email dibandingkan tanpa membedakan huruf besar/kecil.
            // Karakter umum pada nomor telepon dibuang sebelum dicocokkan.
            $where = 'LOWER(email) = LOWER(?)';
            $params = [$identity];

            if ($phoneCandidates) {
                $normalizedPhone = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, '+', ''), ' ', ''), '-', ''), '(', ''), ')', ''), '.', '')";
                $placeholders = implode(',', array_fill(0, count($phoneCandidates), '?'));
                $where .= " OR $normalizedPhone IN ($placeholders)";
                $params = array_merge($params, $phoneCandidates);
            }

            $stmt = $pdo->prepare("
                SELECT id, name, email, phone, password, role
                FROM users
                WHERE $where
                LIMIT 1
            ");

            $stmt->execute($params);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            // Mengikuti permintaan proyek: kata sandi dibandingkan sebagai teks biasa.
            // Nilai password pada tabel users harus sama persis dengan input pengguna.
            if ($user && hash_equals((string)$user['password'], $password)) {

                // Simpan informasi akun tanpa menyimpan kata sandi ke session.
                unset($user['password']);

                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_regenerate_id(true);
                }

                $_SESSION['user'] = $user;

                // Arahkan pengguna sesuai jenis akun.
                if ($user['role'] === 'admin') {

                    header('Location: /medan_umkm_connect/admin/dashboard.php');
                    exit;

                } elseif ($user['role'] === 'seller') {

                    header('Location: /medan_umkm_connect/seller/dashboard.php');
                    exit;

                } else {

                    header('Location: /medan_umkm_connect/auth/account.php');
                    exit;
                }

            } else {

                set_flash('Email, nomor WhatsApp, atau kata sandi tidak sesuai.', 'error');
            }

        } catch (PDOException $e) {
            set_flash('Terjadi kesalahan saat menghubungkan akun ke database. Periksa tabel users.', 'error');
        }
    }
}

require __DIR__ . '/../includes/header.php';
?>

<style>
/* =====================================
   LOGIN MEDAN UMKM CONNECT
===================================== */

.login-page {
    max-width: 460px;
    margin: 35px auto 55px;
    padding: 0 18px;
    font-family: 'DM Sans', sans-serif;
}

.login-intro {
    padding: 25px;
    margin-bottom: 20px;
    border-radius: 20px;
    background: linear-gradient(120deg, #e5f6ed, #edf2ff);
    border: 1px solid #e3eee8;
}

.login-intro .portal-label {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    color: #087b58;
    font-size: 11px;
    font-weight: 800;
    margin-bottom: 12px;
}

.login-intro h1 {
    font-family: 'Plus Jakarta Sans', sans-serif;
    font-size: 25px;
    color: #173c2e;
    margin: 0 0 8px;
    font-weight: 800;
}

.login-intro p {
    font-size: 13px;
    line-height: 1.7;
    color: #718078;
    margin: 0;
}

.login-card {
    background: #fff;
    border: 1px solid #e9eeeb;
    border-radius: 19px;
    padding: 22px;
    box-shadow: 0 5px 18px rgba(20, 50, 38, .07);
}

.login-field {
    margin-bottom: 17px;
}

.login-field label {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 8px;
    font-size: 13px;
    font-weight: 700;
    color: #263b32;
}

.login-field label svg {
    color: #087b58;
}

.login-input-wrap {
    position: relative;
}

.login-input {
    width: 100%;
    height: 49px;
    padding: 0 43px 0 13px;
    border: 1px solid #dce3e0;
    border-radius: 12px;
    background: #f8f9fd;
    color: #263b32;
    font-family: inherit;
    font-size: 13px;
    outline: none;
    box-sizing: border-box;
    transition: .2s;
}

.login-input:focus {
    border-color: #087b58;
    background: #fff;
    box-shadow: 0 0 0 3px rgba(8,123,88,.08);
}

.login-input::placeholder {
    color: #9ba49f;
}

.login-field-icon {
    position: absolute;
    right: 14px;
    top: 50%;
    transform: translateY(-50%);
    color: #7d8982;
    display: flex;
    align-items: center;
}

.login-password-toggle {
    background: none;
    border: none;
    cursor: pointer;
    padding: 5px;
}

.login-options {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
    margin: 4px 0 20px;
    font-size: 11px;
}

.login-remember {
    display: flex;
    align-items: center;
    gap: 6px;
    color: #69766e;
}

.login-remember input {
    accent-color: #087b58;
}

.login-forgot {
    color: #087b58;
    text-decoration: none;
    font-weight: 700;
}

.login-submit {
    width: 100%;
    height: 49px;
    border: none;
    border-radius: 12px;
    background: linear-gradient(110deg, #087b58, #07966c);
    color: white;
    font-family: inherit;
    font-size: 14px;
    font-weight: 800;
    cursor: pointer;
    transition: .2s;
}

.login-submit:hover {
    filter: brightness(.95);
    transform: translateY(-1px);
}

.login-divider {
    display: flex;
    align-items: center;
    gap: 12px;
    margin: 23px 0 17px;
    color: #929b95;
    font-size: 10px;
    font-weight: 700;
}

.login-divider::before,
.login-divider::after {
    content: '';
    flex: 1;
    height: 1px;
    background: #e4e9e6;
}

.login-register {
    text-align: center;
    margin-top: 21px;
    font-size: 12px;
    color: #758078;
}

.login-register a {
    color: #087b58;
    font-weight: 800;
    text-decoration: none;
    margin-left: 4px;
}

.login-security {
    display: flex;
    align-items: center;
    gap: 13px;
    padding: 17px;
    margin-top: 22px;
    border-radius: 15px;
    background: #edf1ff;
    border: 1px solid #e4e9ff;
}

.login-security-icon {
    width: 39px;
    height: 39px;
    flex-shrink: 0;
    display: grid;
    place-items: center;
    background: #fff;
    border-radius: 12px;
    color: #087b58;
}

.login-security b {
    display: block;
    font-size: 12px;
    color: #263b32;
    margin-bottom: 4px;
}

.login-security p {
    font-size: 11px;
    line-height: 1.5;
    color: #78847d;
    margin: 0;
}

.login-help {
    text-align: center;
    margin-top: 22px;
    font-size: 11px;
    color: #77837c;
    line-height: 1.8;
}

.login-help a {
    display: block;
    color: #087b58;
    font-weight: 800;
    text-decoration: none;
}

.login-version {
    text-align: center;
    font-size: 10px;
    color: #9ba49e;
    margin-top: 18px;
}

/* RESPONSIVE */

@media (max-width: 600px) {

    .login-page {
        margin: 12px auto 35px;
        padding: 0 15px;
    }

    .login-intro {
        padding: 20px;
        border-radius: 17px;
    }

    .login-intro h1 {
        font-size: 22px;
    }

    .login-card {
        padding: 17px;
        border-radius: 17px;
    }

}

@media (min-width: 900px) {
    .login-page {
        max-width: 470px;
        margin-top: 40px;
    }
}
</style>

<main class="login-page">

    <!-- INTRO -->
    <section class="login-intro">

        <div class="portal-label">
            <span>◉</span>
            Portal Resmi Terpadu UMKM Kota Medan
        </div>

        <h1>Masuk ke Akun Anda</h1>

        <p>
            Satu akun untuk belanja produk lokal,
            kelola etalase UMKM, atau akses panel pengawasan.
        </p>

    </section>

    <!-- FORM LOGIN -->
    <form class="login-card" method="post">

        <div class="login-field">

            <label>
                <svg width="17" height="17" viewBox="0 0 24 24"
                     fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="12" cy="8" r="4"/>
                    <path d="M5 21v-2a7 7 0 0 1 14 0v2"/>
                </svg>

                Nomor WhatsApp atau Email
            </label>

            <div class="login-input-wrap">

                <input
                    class="login-input"
                    type="text"
                    name="identity"
                    required
                    autocomplete="username"
                    placeholder="cth. 08123456789 atau nama@email.com"
                    value="<?= e($_POST['identity'] ?? '') ?>"
                >

                <span class="login-field-icon">▣</span>

            </div>

        </div>

        <div class="login-field">

            <label>
                <svg width="17" height="17" viewBox="0 0 24 24"
                     fill="none" stroke="currentColor" stroke-width="2">
                    <rect x="3" y="11" width="18" height="11" rx="2"/>
                    <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
                </svg>

                Kata Sandi
            </label>

            <div class="login-input-wrap">

                <input
                    class="login-input"
                    id="loginPassword"
                    type="password"
                    name="password"
                    required
                    autocomplete="current-password"
                    placeholder="Masukkan kata sandi akun Anda"
                >

                <button
                    type="button"
                    class="login-field-icon login-password-toggle"
                    id="togglePassword"
                    aria-label="Tampilkan kata sandi"
                >
                    <svg id="eyeIcon" width="20" height="20"
                         viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="1.8">
                        <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/>
                        <circle cx="12" cy="12" r="3"/>
                    </svg>
                </button>

            </div>

        </div>

        <div class="login-options">

            <label class="login-remember">
                <input type="checkbox" name="remember">
                Ingat saya di perangkat ini
            </label>

            <a href="forgot-password.php" class="login-forgot">
                Lupa Kata Sandi?
            </a>

        </div>

        <button type="submit" class="login-submit">
            Masuk Sekarang &nbsp; →
        </button>

        <div class="login-register">
            Belum punya akun?
            <a href="register.php">Daftar Sekarang</a>
        </div>

    </form>

    <!-- KEAMANAN -->
    <section class="login-security">

        <div class="login-security-icon">
            <svg width="22" height="22" viewBox="0 0 24 24"
                 fill="none" stroke="currentColor" stroke-width="2">
                <path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/>
                <path d="m9 12 2 2 4-4"/>
            </svg>
        </div>

        <div>
            <b>Keamanan Akun</b>
            <p>
                Lindungi informasi akun Anda.
                Jangan bagikan kata sandi kepada orang lain.
            </p>
        </div>

    </section>

    <!-- BANTUAN -->
    <section class="login-help">

        <span>ⓘ &nbsp; Butuh panduan pendaftaran atau kendala teknis?</span>

        <a href="/medan_umkm_connect/messages.php">
            Pusat Bantuan Medan UMKM Connect
        </a>

    </section>

    <div class="login-version">
        Medan UMKM Connect · Versi 2.4.0
    </div>

</main>

<script>
document.addEventListener('DOMContentLoaded', function () {

    const password = document.getElementById('loginPassword');
    const toggle = document.getElementById('togglePassword');

    toggle.addEventListener('click', function () {

        const visible = password.type === 'password';

        password.type = visible ? 'text' : 'password';

        toggle.setAttribute(
            'aria-label',
            visible ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi'
        );

    });

});
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>

