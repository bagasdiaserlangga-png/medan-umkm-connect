
<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/functions.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$user = current_user();
$userId = (int)($user['id'] ?? 0);
$role = $user['role'] ?? 'guest';
$isAdmin = $role === 'admin';

$pageTitle = 'Pusat Pesan & Percakapan';

$errors = [];

if (empty($_SESSION['messages_csrf'])) {
    $_SESSION['messages_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['messages_csrf'];

function msg_h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function msg_time($value): string {
    if (!$value) return '';
    $time = strtotime($value);

    if (date('Y-m-d', $time) === date('Y-m-d')) {
        return date('H:i', $time);
    }

    return date('d/m/Y', $time);
}

$contacts = [];
$selected = null;
$thread = [];
$selectedId = 0;

// ============================================
// AMBIL DAFTAR KONTAK
// ============================================

if ($userId && $isAdmin) {

    // Admin dapat melihat percakapan UMKM dan pembeli.
    $stmt = $pdo->prepare("
        SELECT
            u.id,
            u.name,
            u.role,
            s.business_name,

            (
                SELECT m.message
                FROM messages m
                WHERE
                    (m.sender_id = u.id AND m.receiver_id = ?)
                    OR
                    (m.sender_id = ? AND m.receiver_id = u.id)
                ORDER BY m.created_at DESC, m.id DESC
                LIMIT 1
            ) AS last_message,

            (
                SELECT m.created_at
                FROM messages m
                WHERE
                    (m.sender_id = u.id AND m.receiver_id = ?)
                    OR
                    (m.sender_id = ? AND m.receiver_id = u.id)
                ORDER BY m.created_at DESC, m.id DESC
                LIMIT 1
            ) AS last_at,

            (
                SELECT COUNT(*)
                FROM messages m
                WHERE m.sender_id = u.id
                  AND m.receiver_id = ?
                  AND m.is_read = 0
            ) AS unread_count

        FROM users u
        LEFT JOIN sellers s ON s.user_id = u.id
        WHERE u.role IN ('seller', 'buyer')
        ORDER BY
            (last_at IS NULL) ASC,
            last_at DESC,
            u.name ASC
    ");

    $stmt->execute([
        $userId,
        $userId,
        $userId,
        $userId,
        $userId
    ]);

    $contacts = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $requestedId = (int)($_GET['user_id'] ?? 0);

    if ($requestedId) {
        foreach ($contacts as $contact) {
            if ((int)$contact['id'] === $requestedId) {
                $selected = $contact;
                break;
            }
        }
    }

    // Pilih percakapan terbaru secara otomatis.
    if (!$selected && !empty($contacts)) {
        $selected = $contacts[0];
    }

} elseif ($userId && $role === 'buyer') {

    // Pembeli dapat menghubungi UMKM terverifikasi dan admin.
    $stmt = $pdo->prepare("
        SELECT
            u.id, u.name, u.role, s.business_name,
            (SELECT m.message FROM messages m
             WHERE (m.sender_id = u.id AND m.receiver_id = ?)
                OR (m.sender_id = ? AND m.receiver_id = u.id)
             ORDER BY m.created_at DESC, m.id DESC LIMIT 1) AS last_message,
            (SELECT m.created_at FROM messages m
             WHERE (m.sender_id = u.id AND m.receiver_id = ?)
                OR (m.sender_id = ? AND m.receiver_id = u.id)
             ORDER BY m.created_at DESC, m.id DESC LIMIT 1) AS last_at,
            (SELECT COUNT(*) FROM messages m
             WHERE m.sender_id = u.id AND m.receiver_id = ? AND m.is_read = 0) AS unread_count
        FROM users u
        JOIN sellers s ON s.user_id = u.id
        WHERE u.role = 'seller' AND s.status = 'verified'
        ORDER BY (last_at IS NULL) ASC, last_at DESC, s.business_name ASC
    ");
    $stmt->execute([$userId, $userId, $userId, $userId, $userId]);
    $contacts = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Admin tetap tersedia sebagai pusat bantuan.
    $adminStmt = $pdo->query("SELECT id, name FROM users WHERE role='admin' ORDER BY id ASC LIMIT 1");
    if ($admin = $adminStmt->fetch(PDO::FETCH_ASSOC)) {
        $aid = (int)$admin['id'];
        $lastStmt = $pdo->prepare("
            SELECT message, created_at FROM messages
            WHERE (sender_id=? AND receiver_id=?) OR (sender_id=? AND receiver_id=?)
            ORDER BY created_at DESC, id DESC LIMIT 1
        ");
        $lastStmt->execute([$aid, $userId, $userId, $aid]);
        $last = $lastStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE sender_id=? AND receiver_id=? AND is_read=0");
        $unreadStmt->execute([$aid, $userId]);
        $contacts[] = [
            'id'=>$aid, 'name'=>$admin['name'], 'role'=>'admin',
            'business_name'=>'Medan UMKM Connect',
            'last_message'=>$last['message'] ?? '', 'last_at'=>$last['created_at'] ?? null,
            'unread_count'=>(int)$unreadStmt->fetchColumn()
        ];
    }

    $requestedId = (int)($_GET['user_id'] ?? 0);
    foreach ($contacts as $contact) {
        if ((int)$contact['id'] === $requestedId && $requestedId > 0) {
            $selected = $contact;
            break;
        }
    }
    if (!$selected && $contacts) $selected = $contacts[0];

} elseif ($userId && $role === 'seller') {

    // Penjual dapat membalas pembeli yang pernah menghubungi atau memesan dari tokonya.
    $sellerStmt = $pdo->prepare("SELECT id FROM sellers WHERE user_id=? LIMIT 1");
    $sellerStmt->execute([$userId]);
    $sellerId = (int)$sellerStmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT DISTINCT
            u.id, u.name, u.role, NULL AS business_name,
            (SELECT m.message FROM messages m
             WHERE (m.sender_id=u.id AND m.receiver_id=?)
                OR (m.sender_id=? AND m.receiver_id=u.id)
             ORDER BY m.created_at DESC, m.id DESC LIMIT 1) AS last_message,
            (SELECT m.created_at FROM messages m
             WHERE (m.sender_id=u.id AND m.receiver_id=?)
                OR (m.sender_id=? AND m.receiver_id=u.id)
             ORDER BY m.created_at DESC, m.id DESC LIMIT 1) AS last_at,
            (SELECT COUNT(*) FROM messages m
             WHERE m.sender_id=u.id AND m.receiver_id=? AND m.is_read=0) AS unread_count
        FROM users u
        LEFT JOIN messages mx
          ON (mx.sender_id=u.id AND mx.receiver_id=?)
          OR (mx.sender_id=? AND mx.receiver_id=u.id)
        LEFT JOIN orders o ON o.user_id=u.id
        LEFT JOIN seller_orders so ON so.order_id=o.id AND so.seller_id=?
        WHERE u.role='buyer' AND (mx.id IS NOT NULL OR so.id IS NOT NULL)
        ORDER BY (last_at IS NULL) ASC, last_at DESC, u.name ASC
    ");
    $stmt->execute([$userId,$userId,$userId,$userId,$userId,$userId,$userId,$sellerId]);
    $contacts = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $adminStmt = $pdo->query("SELECT id, name FROM users WHERE role='admin' ORDER BY id ASC LIMIT 1");
    if ($admin = $adminStmt->fetch(PDO::FETCH_ASSOC)) {
        $aid = (int)$admin['id'];
        $lastStmt = $pdo->prepare("
            SELECT message, created_at FROM messages
            WHERE (sender_id=? AND receiver_id=?) OR (sender_id=? AND receiver_id=?)
            ORDER BY created_at DESC, id DESC LIMIT 1
        ");
        $lastStmt->execute([$aid,$userId,$userId,$aid]);
        $last = $lastStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE sender_id=? AND receiver_id=? AND is_read=0");
        $unreadStmt->execute([$aid,$userId]);
        $contacts[] = [
            'id'=>$aid, 'name'=>$admin['name'], 'role'=>'admin',
            'business_name'=>'Medan UMKM Connect',
            'last_message'=>$last['message'] ?? '', 'last_at'=>$last['created_at'] ?? null,
            'unread_count'=>(int)$unreadStmt->fetchColumn()
        ];
    }

    $requestedId = (int)($_GET['user_id'] ?? 0);
    foreach ($contacts as $contact) {
        if ((int)$contact['id'] === $requestedId && $requestedId > 0) {
            $selected = $contact;
            break;
        }
    }
    if (!$selected && $contacts) $selected = $contacts[0];
}
// ============================================
// KIRIM PESAN
// ============================================

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $userId) {

    $token = $_POST['csrf_token'] ?? '';

    if (!hash_equals($csrf, $token)) {
        $errors[] = 'Sesi tidak valid. Muat ulang halaman.';
    } else {

        $receiverId = (int)($_POST['receiver_id'] ?? 0);
        $message = trim($_POST['message'] ?? '');

        $validReceiver = false;

        if ($isAdmin) {
            $check = $pdo->prepare("
                SELECT id
                FROM users
                WHERE id = ?
                  AND role IN ('seller', 'buyer')
                LIMIT 1
            ");

            $check->execute([$receiverId]);
            $validReceiver = (bool)$check->fetchColumn();

        } elseif ($role === 'buyer') {
            $check = $pdo->prepare("
                SELECT u.id
                FROM users u
                LEFT JOIN sellers s ON s.user_id = u.id
                WHERE u.id = ?
                  AND (u.role = 'admin' OR (u.role = 'seller' AND s.status = 'verified'))
                LIMIT 1
            ");
            $check->execute([$receiverId]);
            $validReceiver = (bool)$check->fetchColumn();

        } elseif ($role === 'seller') {
            $check = $pdo->prepare("
                SELECT id FROM users
                WHERE id = ? AND role IN ('admin', 'buyer')
                LIMIT 1
            ");
            $check->execute([$receiverId]);
            $validReceiver = (bool)$check->fetchColumn();
        }

        if (!$validReceiver) {
            $errors[] = 'Penerima pesan tidak valid.';
        } elseif ($receiverId === $userId) {
            $errors[] = 'Kamu tidak dapat mengirim pesan kepada akun sendiri.';
        } elseif ($message === '' || mb_strlen($message) > 3000) {
            $errors[] = 'Pesan wajib diisi dan maksimal 3.000 karakter.';
        }

        if (!$errors) {

            $insert = $pdo->prepare("
                INSERT INTO messages
                    (sender_id, receiver_id, message)
                VALUES (?, ?, ?)
            ");

            $insert->execute([
                $userId,
                $receiverId,
                $message
            ]);

            // Buat notifikasi untuk penerima.
            if (function_exists('create_notification')) {
                create_notification(
                    $pdo,
                    $receiverId,
                    'Pesan Baru',
                    'Kamu menerima pesan baru dari ' . ($user['name'] ?? 'Pengguna'),
                    '/medan_umkm_connect/messages.php' .
                    ($isAdmin ? '?user_id=' . $receiverId : '')
                );
            }

            if ($isAdmin) {
                header('Location: messages.php?user_id=' . $receiverId . '&sent=1');
            } else {
                header('Location: messages.php?user_id=' . $receiverId . '&sent=1');
            }

            exit;
        }
    }
}

// ============================================
// PILIH PENERIMA
// ============================================

if ($selected) {
    $selectedId = (int)$selected['id'];

    // Tandai pesan masuk sebagai sudah dibaca.
    $readStmt = $pdo->prepare("
        UPDATE messages
        SET is_read = 1
        WHERE sender_id = ?
          AND receiver_id = ?
          AND is_read = 0
    ");

    $readStmt->execute([$selectedId, $userId]);

    // Ambil riwayat percakapan.
    $threadStmt = $pdo->prepare("
        SELECT
            m.*,
            u.name AS sender_name,
            u.role AS sender_role
        FROM messages m
        JOIN users u ON u.id = m.sender_id
        WHERE
            (m.sender_id = ? AND m.receiver_id = ?)
            OR
            (m.sender_id = ? AND m.receiver_id = ?)
        ORDER BY m.created_at ASC, m.id ASC
    ");

    $threadStmt->execute([
        $userId,
        $selectedId,
        $selectedId,
        $userId
    ]);

    $thread = $threadStmt->fetchAll(PDO::FETCH_ASSOC);
}

require __DIR__ . '/includes/header.php';
?>

<style>
.messages-wrap {
    width: min(1180px, calc(100% - 32px));
    margin: 25px auto 40px;
    color: var(--ink);
}

.messages-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 18px;
}

.messages-heading h1 {
    font: 800 25px 'Plus Jakarta Sans', sans-serif;
    margin: 0;
}

.messages-heading p {
    color: var(--muted);
    font-size: 13px;
    margin: 6px 0 0;
}

.messages-search {
    margin-bottom: 16px;
}

.messages-search input {
    width: 100%;
    padding: 14px 17px;
    border: 1px solid var(--line);
    border-radius: 13px;
    background: white;
    font: inherit;
    outline: none;
}

.messages-search input:focus {
    border-color: var(--green);
}

.messages-tabs {
    display: flex;
    gap: 9px;
    margin-bottom: 17px;
    flex-wrap: wrap;
}

.messages-tab {
    text-decoration: none;
    border-radius: 30px;
    padding: 10px 17px;
    background: #eef1fb;
    color: #34483e;
    font-size: 12px;
    font-weight: 700;
}

.messages-tab.active {
    background: var(--green);
    color: white;
}

.messages-layout {
    display: grid;
    grid-template-columns: 320px minmax(0, 1fr);
    gap: 17px;
    align-items: start;
}

.messages-panel {
    background: white;
    border: 1px solid var(--line);
    border-radius: 16px;
    overflow: hidden;
    min-width: 0;
}

.messages-panel-title {
    padding: 16px;
    font-weight: 800;
    border-bottom: 1px solid var(--line);
}

.messages-contact-list {
    max-height: 610px;
    overflow-y: auto;
}

.messages-contact {
    display: flex;
    align-items: center;
    gap: 11px;
    padding: 14px;
    text-decoration: none;
    color: var(--ink);
    border-bottom: 1px solid #edf0ee;
}

.messages-contact:hover,
.messages-contact.active {
    background: #eff8f3;
}

.contact-avatar {
    width: 43px;
    height: 43px;
    border-radius: 50%;
    flex-shrink: 0;
    background: #e4f3eb;
    color: var(--green);
    display: grid;
    place-items: center;
    font-weight: 800;
}

.contact-content {
    min-width: 0;
    flex: 1;
}

.contact-content b {
    display: block;
    font-size: 12px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.contact-content small {
    display: block;
    font-size: 10px;
    color: var(--muted);
    margin-top: 5px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.contact-time {
    font-size: 10px;
    color: var(--muted);
    white-space: nowrap;
}

.unread-count {
    display: inline-grid;
    place-items: center;
    min-width: 19px;
    height: 19px;
    padding: 0 5px;
    border-radius: 20px;
    background: #07845f;
    color: white;
    font-size: 10px;
    font-weight: 800;
    margin-top: 5px;
}

.messages-chat {
    display: flex;
    flex-direction: column;
    min-height: 560px;
}

.chat-header {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 15px;
    border-bottom: 1px solid var(--line);
}

.chat-header-info b {
    display: block;
    font-size: 14px;
}

.chat-header-info small {
    color: var(--muted);
    font-size: 11px;
}

.chat-body {
    padding: 17px;
    display: flex;
    flex-direction: column;
    gap: 12px;
    min-height: 390px;
    max-height: 490px;
    overflow-y: auto;
    background: #f7f8fc;
}

.chat-date {
    text-align: center;
    font-size: 10px;
    color: var(--muted);
}

.chat-message {
    max-width: 78%;
    padding: 11px 14px;
    border-radius: 14px;
    background: white;
    align-self: flex-start;
    box-shadow: 0 2px 7px #00000008;
    font-size: 13px;
    line-height: 1.6;
    overflow-wrap: anywhere;
}

.chat-message.mine {
    align-self: flex-end;
    background: #087b58;
    color: white;
}

.message-status { margin-left: 4px; font-weight: 800; color: rgba(255,255,255,.72); }
.chat-message:not(.mine) .message-status { color: #7b8790; }
.message-status.delivered { color: rgba(255,255,255,.82); }
.message-status.read { color: #80d8ff; }
.chat-compose button:disabled { opacity: .6; cursor: wait; }
.chat-connection { padding: 7px 13px; font-size: 10px; color: var(--muted); background: #fff; border-top: 1px solid var(--line); }
.chat-message small {
    display: block;
    font-size: 10px;
    text-align: right;
    margin-top: 5px;
    opacity: .7;
}

.chat-empty {
    margin: auto;
    padding: 25px;
    text-align: center;
    color: var(--muted);
    font-size: 12px;
}

.chat-compose {
    padding: 13px;
    display: flex;
    gap: 9px;
    border-top: 1px solid var(--line);
    background: white;
}

.chat-compose textarea {
    flex: 1;
    min-width: 0;
    resize: none;
    height: 45px;
    border: 1px solid var(--line);
    border-radius: 12px;
    padding: 12px;
    font: inherit;
    font-size: 12px;
    outline: none;
}

.chat-compose button {
    border: 0;
    background: var(--green);
    color: white;
    padding: 0 20px;
    border-radius: 11px;
    font-weight: 800;
    cursor: pointer;
}

.messages-empty {
    padding: 35px 15px;
    text-align: center;
    color: var(--muted);
    font-size: 12px;
}

.messages-alert {
    padding: 12px 15px;
    border-radius: 10px;
    margin-bottom: 14px;
    background: #fff0ef;
    color: #a33;
    font-size: 12px;
}

@media(max-width:760px) {
    .messages-wrap {
        width: calc(100% - 22px);
        margin: 16px auto 30px;
    }

    .messages-heading h1 {
        font-size: 20px;
    }

    .messages-layout {
        display: flex;
        flex-direction: column;
    }

    .messages-layout > .messages-chat {
        order: 1;
        width: 100%;
    }

    .messages-layout > .messages-panel:not(.messages-chat) {
        order: 2;
        width: 100%;
    }

    .messages-contact-list {
        max-height: 280px;
    }

    .messages-chat {
        min-height: 480px;
    }

    .chat-body {
        min-height: 320px;
        max-height: 420px;
    }

    .chat-message {
        max-width: 90%;
    }
}

/* Penyempurnaan tampilan mobile mengikuti referensi Pusat Pesan */
.messages-wrap { max-width: 1180px; }
.messages-heading h1 { display:flex; align-items:center; gap:9px; }
.messages-search input { border-radius:18px; padding:15px 18px; box-shadow:0 3px 12px #172b1b08; }
.messages-tabs { align-items:center; }
.messages-tab { display:inline-flex; align-items:center; gap:7px; border:0; cursor:default; }
.messages-layout { gap:18px; }
.messages-panel { border-radius:20px; box-shadow:0 5px 16px #172b1b0b; }
.messages-contact { min-height:72px; }
.chat-header { background:#fff; }
.chat-body { background:#f3f3fc; border-radius:0 0 16px 16px; }
.chat-message { border-radius:18px 18px 18px 5px; padding:13px 15px; }
.chat-message.mine { border-radius:18px 18px 5px 18px; background:#087b58; }
.chat-compose { align-items:center; border-radius:0 0 18px 18px; }
.chat-compose textarea { min-height:46px; border-radius:15px; }
.chat-compose button { min-width:48px; min-height:46px; font-size:19px; }
@media(max-width:760px) {
    .messages-wrap { width:calc(100% - 22px); margin:15px auto 28px; }
    .messages-heading { margin-bottom:14px; }
    .messages-heading h1 { font-size:21px; }
    .messages-chat { min-height:0; }
    .chat-body { min-height:300px; max-height:430px; padding:16px 13px; }
    .messages-panel-title { padding:14px 16px; }
}

</style>

<main class="messages-wrap">

    <div class="messages-heading">
        <div>
            <h1>▤ Pusat Pesan & Percakapan</h1>
            <p>
                <?= $isAdmin
                    ? 'Kelola komunikasi dengan pelaku UMKM dan pembeli.'
                    : ($role === 'buyer'
                        ? 'Tanyakan produk langsung kepada pelaku UMKM atau hubungi pusat bantuan.'
                        : 'Kelola percakapan dengan pembeli dan pusat bantuan Medan UMKM Connect.') ?>
            </p>
        </div>
    </div>

    <?php foreach ($errors as $error): ?>
        <div class="messages-alert"><?= msg_h($error) ?></div>
    <?php endforeach; ?>

    <?php if (isset($_GET['sent'])): ?>
        <div class="messages-alert" style="background:#e5f5eb;color:#176342">
            Pesan berhasil dikirim.
        </div>
    <?php endif; ?>

    <?php if (!$userId): ?>

        <section class="messages-panel messages-empty">
            <h3>Masuk ke akun terlebih dahulu</h3>
            <p>Silakan login untuk menggunakan layanan pesan.</p>
            <a href="/medan_umkm_connect/auth/login.php" class="btn green">
                Masuk Sekarang
            </a>
        </section>

    <?php elseif (!$selected): ?>

        <section class="messages-panel messages-empty">
            <h3>Belum Ada Kontak</h3>
            <p>
                <?= $isAdmin
                    ? 'Belum terdapat akun UMKM atau pembeli yang dapat dihubungi.'
                    : 'Akun admin belum tersedia. Silakan hubungi pengelola sistem.' ?>
            </p>
        </section>

    <?php else: ?>

        <div class="messages-search">
            <input type="search" id="contactSearch"
                   placeholder="Cari nama UMKM atau pengguna...">
        </div>

        <?php
        $adminContactId = 0;
        foreach ($contacts as $tabContact) {
            if (($tabContact['role'] ?? '') === 'admin') {
                $adminContactId = (int)$tabContact['id'];
                break;
            }
        }
        ?>
        <div class="messages-tabs">
            <a class="messages-tab active" href="messages.php">Semua Chat</a>
            <?php if (!$isAdmin && $adminContactId > 0): ?>
                <a class="messages-tab <?= $selected && ($selected['role'] ?? '') === 'admin' ? 'active' : '' ?>"
                   href="messages.php?user_id=<?= $adminContactId ?>">
                    Admin Medan UMKM
                </a>
            <?php elseif ($isAdmin): ?>
                <span class="messages-tab">Pelaku UMKM & Pembeli</span>
            <?php endif; ?>
        </div>

        <div class="messages-layout">

            <!-- DAFTAR KONTAK -->
            <section class="messages-panel">

                <div class="messages-panel-title">
                    <?= $isAdmin ? 'Daftar Percakapan' : ($role === 'buyer' ? 'Penjual UMKM & Bantuan' : 'Percakapan Pembeli') ?>
                </div>

                <div class="messages-contact-list">

                    <?php foreach ($contacts as $contact): ?>

                        <?php
                        $contactName = $contact['business_name']
                            ?: $contact['name'];

                        $contactRole = $contact['role'] === 'admin'
                            ? 'Admin Medan UMKM Connect'
                            : ($contact['role'] === 'seller'
                                ? 'Pelaku UMKM'
                                : 'Pembeli');

                        $isActive = (int)$contact['id'] === $selectedId;
                        ?>

                        <a class="messages-contact <?= $isActive ? 'active' : '' ?>"
                           href="messages.php?user_id=<?= (int)$contact['id'] ?>"
                           data-contact-name="<?= msg_h(strtolower($contactName . ' ' . $contact['name'] . ' ' . $contactRole)) ?>">

                            <span class="contact-avatar">
                                <?= msg_h(strtoupper(substr($contactName, 0, 1))) ?>
                            </span>

                            <span class="contact-content">
                                <b><?= msg_h($contactName) ?></b>
                                <small>
                                    <?= msg_h($contact['last_message'] ?: $contactRole) ?>
                                </small>
                            </span>

                            <span class="contact-time">
                                <?= msg_h(msg_time($contact['last_at'] ?? null)) ?>

                                <?php if ((int)$contact['unread_count'] > 0): ?>
                                    <span class="unread-count">
                                        <?= (int)$contact['unread_count'] ?>
                                    </span>
                                <?php endif; ?>
                            </span>

                        </a>

                    <?php endforeach; ?>

                </div>
            </section>

            <!-- RUANG CHAT -->
            <section class="messages-panel messages-chat">

                <div class="chat-header">

                    <span class="contact-avatar">
                        <?= msg_h(strtoupper(substr(
                            $selected['business_name'] ?: $selected['name'],
                            0,
                            1
                        ))) ?>
                    </span>

                    <div class="chat-header-info">
                        <b>
                            <?= msg_h(
                                $selected['business_name']
                                ?: $selected['name']
                            ) ?>
                        </b>

                        <small>
                            <?= $selected['role'] === 'admin'
                                ? 'Admin Medan UMKM Connect'
                                : ($selected['role'] === 'seller'
                                    ? 'Pelaku UMKM'
                                    : 'Pembeli') ?>
                        </small>
                    </div>

                </div>

                <div class="chat-body" id="chatBody">

                    <?php if (!$thread): ?>

                        <div class="chat-empty">
                            <h3>Mulai Percakapan</h3>
                            <p>
                                Belum ada pesan. Silakan kirim pesan pertama.
                            </p>
                        </div>

                    <?php else: ?>

                        <?php foreach ($thread as $message): ?>

                            <?php $mine = (int)$message['sender_id'] === $userId; ?>

                            <div class="chat-message <?= $mine ? 'mine' : '' ?>"
                                 data-message-id="<?= (int)$message['id'] ?>"
                                 data-sender-id="<?= (int)$message['sender_id'] ?>">
                                <?= nl2br(msg_h($message['message'])) ?>
                                <small>
                                    <span><?= msg_h(msg_time($message['created_at'])) ?></span>
                                    <?php if ($mine): ?>
                                        <span class="message-status <?= !empty($message['is_read']) ? 'read' : (!empty($message['delivered_at']) ? 'delivered' : '') ?>" data-status-for="<?= (int)$message['id'] ?>">
                                            <?= !empty($message['is_read']) ? '✓✓' : (!empty($message['delivered_at']) ? '✓✓' : '✓') ?>
                                        </span>
                                    <?php endif; ?>
                                </small>
                            </div>

                        <?php endforeach; ?>

                    <?php endif; ?>

                </div>

                <form method="post" class="chat-compose" id="chatCompose" data-peer-id="<?= $selectedId ?>" data-api="messages_api.php">

                    <input type="hidden" name="csrf_token"
                           value="<?= msg_h($csrf) ?>">

                    <input type="hidden" name="receiver_id"
                           value="<?= $selectedId ?>">

                    <textarea id="chatMessageInput" name="message" maxlength="3000"
                              required
                              placeholder="Tulis pesan di sini..."></textarea>

                    <button type="submit" id="chatSendButton" aria-label="Kirim pesan">
                        ➤
                    </button>

                </form>

            </section>

        </div>

    <?php endif; ?>

</main>

<script>
(() => {
    // Pencarian kontak.
    document.getElementById('contactSearch')?.addEventListener('input', function () {
        const keyword = this.value.toLowerCase();
        document.querySelectorAll('.messages-contact').forEach(item => {
            const name = item.dataset.contactName || '';
            item.style.display = name.includes(keyword) ? 'flex' : 'none';
        });
    });

    const chatBody = document.getElementById('chatBody');
    const compose = document.getElementById('chatCompose');
    const input = document.getElementById('chatMessageInput');
    const sendButton = document.getElementById('chatSendButton');

    if (!chatBody || !compose || !input) {
        if (chatBody) chatBody.scrollTop = chatBody.scrollHeight;
        return;
    }

    const peerId = Number(compose.dataset.peerId || 0);
    const apiUrl = compose.dataset.api;
    const csrf = compose.querySelector('[name="csrf_token"]')?.value || '';
    let lastMessageId = Math.max(0, ...Array.from(chatBody.querySelectorAll('[data-message-id]'))
        .map(el => Number(el.dataset.messageId || 0)));
    let polling = false;

    const escapeHtml = value => String(value).replace(/[&<>"']/g, ch => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
    }[ch]));

    function appendMessage(message, mine) {
        if (chatBody.querySelector(`[data-message-id="${message.id}"]`)) return;
        const empty = chatBody.querySelector('.chat-empty');
        if (empty) empty.remove();

        const bubble = document.createElement('div');
        bubble.className = 'chat-message' + (mine ? ' mine' : '');
        bubble.dataset.messageId = message.id;
        bubble.dataset.senderId = message.sender_id;

        const content = escapeHtml(message.message).replace(/\n/g, '<br>');
        const time = escapeHtml(message.time || '');
        const status = mine
            ? `<span class="message-status ${message.is_read ? 'read' : (message.delivered_at ? 'delivered' : '')}" data-status-for="${message.id}">${message.is_read ? '✓✓' : (message.delivered_at ? '✓✓' : '✓')}</span>`
            : '';

        bubble.innerHTML = `${content}<small><span>${time}</span>${status}</small>`;
        chatBody.appendChild(bubble);
        lastMessageId = Math.max(lastMessageId, Number(message.id));
    }

    async function requestApi(payload) {
        const response = await fetch(apiUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
            body: JSON.stringify({ ...payload, csrf_token: csrf, peer_id: peerId })
        });
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.error || 'Tidak dapat menghubungi server.');
        return data;
    }

    async function refreshChat() {
        if (polling || !peerId) return;
        polling = true;
        try {
            const data = await requestApi({
                action: 'poll',
                after_id: lastMessageId,
                mark_read: document.visibilityState === 'visible' ? 1 : 0
            });

            (data.messages || []).forEach(message => {
                appendMessage(message, Number(message.sender_id) === Number(data.current_user_id));
            });

            (data.statuses || []).forEach(item => {
                const status = chatBody.querySelector(`[data-status-for="${item.id}"]`);
                if (status) {
                    status.textContent = item.is_read ? '✓✓' : (item.delivered_at ? '✓✓' : '✓');
                    status.classList.toggle('read', !!Number(item.is_read));
                    status.classList.toggle('delivered', !Number(item.is_read) && !!item.delivered_at);
                }
            });

            if (data.messages?.length && document.visibilityState === 'visible') {
                chatBody.scrollTop = chatBody.scrollHeight;
            }
        } catch (error) {
            console.warn('Pembaruan pesan:', error.message);
        } finally {
            polling = false;
        }
    }

    compose.addEventListener('submit', async event => {
        event.preventDefault();
        const message = input.value.trim();
        if (!message || sendButton.disabled) return;

        sendButton.disabled = true;
        try {
            const data = await requestApi({ action: 'send', message });
            appendMessage(data.message, true);
            input.value = '';
            chatBody.scrollTop = chatBody.scrollHeight;
            await refreshChat();
        } catch (error) {
            alert(error.message);
        } finally {
            sendButton.disabled = false;
            input.focus();
        }
    });

    input.addEventListener('keydown', event => {
        if (event.key === 'Enter' && !event.shiftKey) {
            event.preventDefault();
            compose.requestSubmit();
        }
    });

    chatBody.scrollTop = chatBody.scrollHeight;
    refreshChat();
    window.setInterval(refreshChat, 2000);
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') refreshChat();
    });
})();
</script>

<?php require __DIR__ . '/includes/footer.php'; ?>

