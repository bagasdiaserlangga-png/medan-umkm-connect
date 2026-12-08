

<?php
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/../config/database.php';

$flash = get_flash();
$pageTitle = $pageTitle ?? 'Medan UMKM Connect';

$user = current_user();
$role = $user['role'] ?? 'guest';

// Tujuan logo berdasarkan jenis akun
if ($role === 'admin') {
    $brandUrl = '/medan_umkm_connect/admin/dashboard.php';
} elseif ($role === 'seller') {
    $brandUrl = '/medan_umkm_connect/seller/dashboard.php';
} else {
    $brandUrl = '/medan_umkm_connect/';
}

// Data notifikasi
$notificationCount = 0;
$latestNotifications = [];

if (!empty($user['id'])) {
    $countStmt = $pdo->prepare(
        'SELECT COUNT(*) FROM notifications
         WHERE user_id = ? AND is_read = 0'
    );
    $countStmt->execute([(int)$user['id']]);
    $notificationCount = (int)$countStmt->fetchColumn();

    $latestStmt = $pdo->prepare(
        'SELECT id, title, message, link, is_read, created_at
         FROM notifications
         WHERE user_id = ?
         ORDER BY created_at DESC, id DESC
         LIMIT 5'
    );
    $latestStmt->execute([(int)$user['id']]);
    $latestNotifications = $latestStmt->fetchAll(PDO::FETCH_ASSOC);
}
?>

<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title><?= e($pageTitle) ?> | Medan UMKM Connect</title>

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">

<link rel="stylesheet" href="/medan_umkm_connect/assets/style.css">

<style>
/* =====================================
   HEADER ICON
===================================== */

.top-actions {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 15px;
}

.top-actions .icon-btn {
    width: 34px;
    height: 34px;
    min-width: 34px;
    padding: 0;

    display: inline-flex;
    align-items: center;
    justify-content: center;

    color: #087b58;
    background: transparent !important;
    border: none !important;
    border-radius: 50%;
    box-shadow: none !important;

    text-decoration: none;
    cursor: pointer;
    transition: color .2s, transform .2s;
}

.top-actions .icon-btn:hover {
    color: #045d42;
    background: transparent !important;
    transform: scale(1.08);
}

.top-actions .icon-btn:focus:not(:focus-visible) {
    outline: none;
    box-shadow: none !important;
}

.top-actions .icon-btn:focus-visible {
    outline: 2px solid #087b58;
    outline-offset: 3px;
}

/* Emoji profil */
.top-actions .profile-icon {
    font-family: "Segoe UI Emoji", sans-serif;
    font-size: 21px;
    line-height: 1;
}

/* =====================================
   NOTIFICATION
===================================== */

.notification-wrap {
    position: relative;
}

.notification-toggle svg {
    display: block;
}

.notification-count {
    position: absolute;
    top: -3px;
    right: -4px;

    min-width: 17px;
    height: 17px;
    padding: 0 4px;

    border-radius: 20px;
    background: #e34d4d;
    color: #fff;

    font: 700 10px/17px 'DM Sans', sans-serif;
    text-align: center;
    border: 2px solid #fff;
}

.notification-dropdown {
    position: absolute;
    right: 0;
    top: calc(100% + 12px);

    width: min(360px, calc(100vw - 28px));

    background: #fff;
    border: 1px solid #e5ebe7;
    border-radius: 15px;

    box-shadow: 0 14px 40px rgba(20,50,38,.16);
    z-index: 1000;
    overflow: hidden;
}

.notification-dropdown[hidden] {
    display: none;
}

.notification-dropdown-head {
    display: flex;
    justify-content: space-between;
    align-items: center;

    padding: 14px 16px;
    border-bottom: 1px solid #edf1ee;
    color: #173c2e;
}

.notification-dropdown-head a {
    font-size: 11px;
    color: #087b58;
    font-weight: 700;
    text-decoration: none;
}

.notification-dropdown-list {
    max-height: 360px;
    overflow-y: auto;
}

.notification-entry {
    display: flex;
    gap: 10px;
    padding: 12px 15px;

    text-decoration: none;
    color: #26352e;
    border-bottom: 1px solid #f0f3f1;
}

.notification-entry:hover,
.notification-entry.unread {
    background: #f2faf6;
}

.notification-dot {
    width: 8px;
    height: 8px;
    flex: 0 0 8px;
    border-radius: 50%;
    background: transparent;
    margin-top: 5px;
}

.notification-entry.unread .notification-dot {
    background: #07845d;
}

.notification-entry-copy {
    min-width: 0;
    display: grid;
    gap: 3px;
}

.notification-entry-copy b {
    font-size: 12px;
}

.notification-entry-copy small {
    font-size: 11px;
    line-height: 1.4;
    color: #738078;
}

.notification-entry-copy time {
    font-size: 10px;
    color: #98a29c;
}

.notification-empty {
    padding: 22px 15px;
    text-align: center;
    font-size: 12px;
    color: #7a8780;
}

/* =====================================
   RESPONSIVE MOBILE
===================================== */

@media (max-width: 600px) {
    .top-actions {
        gap: 10px;
    }

    .notification-dropdown {
        right: -45px;
    }
}
</style>

</head>

<body>

<header class="topbar">

    <!-- LOGO -->
    <a class="brand" href="<?= e($brandUrl) ?>">
        <span class="brand-mark">M</span>
        <span>
            <b>Medan UMKM</b>
            <small>CONNECT • KOTA MEDAN</small>
        </span>
    </a>

    <!-- LOKASI -->
    <div class="location">
        <span class="pin">⌖</span>
        <span>
            <b>Kota Medan</b>
            <small>Sumatera Utara</small>
        </span>
    </div>

    <!-- AKSI HEADER -->
    <nav class="top-actions">

        <!-- NOTIFIKASI -->
        <div class="notification-wrap">

            <button
                class="icon-btn notification-toggle"
                type="button"
                aria-label="Notifikasi"
                title="Notifikasi"
                aria-expanded="false"
                data-notification-toggle
            >
                <svg xmlns="http://www.w3.org/2000/svg"
                     width="21"
                     height="21"
                     viewBox="0 0 24 24"
                     fill="none"
                     stroke="currentColor"
                     stroke-width="1.8"
                     stroke-linecap="round"
                     stroke-linejoin="round">

                    <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"/>
                    <path d="M10 21h4"/>

                </svg>

                <?php if ($notificationCount > 0): ?>
                    <span class="notification-count">
                        <?= $notificationCount > 99 ? '99+' : $notificationCount ?>
                    </span>
                <?php endif; ?>

            </button>

            <!-- DROPDOWN NOTIFIKASI -->
            <div class="notification-dropdown"
                 data-notification-dropdown
                 hidden>

                <div class="notification-dropdown-head">
                    <b>Notifikasi</b>

                    <a href="/medan_umkm_connect/notifications.php">
                        Lihat semua
                    </a>
                </div>

                <?php if (!$user): ?>

                    <div class="notification-empty">
                        Masuk untuk melihat notifikasi.
                    </div>

                <?php elseif (!$latestNotifications): ?>

                    <div class="notification-empty">
                        Belum ada notifikasi.
                    </div>

                <?php else: ?>

                    <div class="notification-dropdown-list">

                        <?php foreach ($latestNotifications as $notice): ?>

                            <a
                                class="notification-entry <?= (int)$notice['is_read'] === 0 ? 'unread' : '' ?>"
                                href="/medan_umkm_connect/notifications.php?read=<?= (int)$notice['id'] ?>"
                            >

                                <span class="notification-dot"></span>

                                <span class="notification-entry-copy">

                                    <b><?= e($notice['title']) ?></b>

                                    <small><?= e($notice['message']) ?></small>

                                    <time>
                                        <?= date('d/m/Y H:i', strtotime($notice['created_at'])) ?>
                                    </time>

                                </span>

                            </a>

                        <?php endforeach; ?>

                    </div>

                <?php endif; ?>

            </div>

        </div>

        <!-- PROFIL AKUN -->
        <a
            class="icon-btn profile-icon"
            href="/medan_umkm_connect/auth/account.php"
            aria-label="Profil Akun"
            title="Profil Akun"
        >👤</a>

    </nav>

</header>

<?php if ($flash): ?>

    <div class="flash <?= e($flash['type']) ?>">
        <?= e($flash['message']) ?>
    </div>

<?php endif; ?>

<script>
document.addEventListener('click', function(event) {

    const toggle = event.target.closest('[data-notification-toggle]');
    const wrap = document.querySelector('.notification-wrap');
    const dropdown = document.querySelector('[data-notification-dropdown]');

    if (!wrap || !dropdown) return;

    if (toggle) {

        const opening = dropdown.hidden;

        dropdown.hidden = !opening;

        toggle.setAttribute(
            'aria-expanded',
            opening ? 'true' : 'false'
        );

        return;
    }

    if (!event.target.closest('.notification-wrap')) {

        dropdown.hidden = true;

        const button = document.querySelector(
            '[data-notification-toggle]'
        );

        if (button) {
            button.setAttribute('aria-expanded', 'false');
        }
    }

});
</script>
</body>
</html>

