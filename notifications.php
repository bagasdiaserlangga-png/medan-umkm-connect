
<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/functions.php';
require_login();

$user = current_user();
$userId = (int)($user['id'] ?? 0);

if (empty($_SESSION['notification_csrf'])) {
    $_SESSION['notification_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['notification_csrf'];

/* Klik notifikasi: tandai sudah dibaca lalu arahkan ke halaman terkait. */
if (isset($_GET['read'])) {
    $noticeId = (int)$_GET['read'];
    $stmt = $pdo->prepare('SELECT link FROM notifications WHERE id = ? AND user_id = ?');
    $stmt->execute([$noticeId, $userId]);
    $notice = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($notice) {
        $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?')
            ->execute([$noticeId, $userId]);
    }

    $target = $notice['link'] ?? '/medan_umkm_connect/notifications.php';
    if (!str_starts_with($target, '/medan_umkm_connect/')) {
        $target = '/medan_umkm_connect/notifications.php';
    }
    header('Location: ' . $target);
    exit;
}

/* Tandai semua notifikasi sebagai dibaca. */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'read_all') {
    if (!hash_equals($csrf, (string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        exit('Token keamanan tidak valid. Muat ulang halaman.');
    }
    $stmt = $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0');
    $stmt->execute([$userId]);
    set_flash('Semua notifikasi telah ditandai sudah dibaca.');
    header('Location: notifications.php');
    exit;
}

$listStmt = $pdo->prepare(
    'SELECT id, title, message, link, is_read, created_at
     FROM notifications WHERE user_id = ?
     ORDER BY created_at DESC, id DESC LIMIT 100'
);
$listStmt->execute([$userId]);
$notifications = $listStmt->fetchAll(PDO::FETCH_ASSOC);

$countStmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
$countStmt->execute([$userId]);
$unreadCount = (int)$countStmt->fetchColumn();

$pageTitle = 'Notifikasi';
require __DIR__ . '/includes/header.php';
?>
<style>
.notification-page{width:min(900px,calc(100% - 32px));margin:28px auto 42px}
.notification-page-head{display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:18px}
.notification-page-head h1{font:800 27px 'Plus Jakarta Sans',sans-serif;margin:0}
.notification-page-head p{color:var(--muted);margin:6px 0 0;font-size:13px}
.notification-card{background:#fff;border:1px solid var(--line);border-radius:15px;overflow:hidden}
.notification-row{display:flex;gap:13px;padding:16px;border-bottom:1px solid #edf1ee;text-decoration:none;color:var(--ink)}
.notification-row:last-child{border-bottom:0}
.notification-row.unread{background:#f1faf5}
.notification-row:hover{background:#f7fbf8}
.notification-symbol{width:38px;height:38px;flex:0 0 38px;border-radius:12px;background:#e5f5ed;color:#087b58;display:grid;place-items:center}
.notification-row-copy{min-width:0;flex:1}
.notification-row-copy b{display:block;font-size:13px;margin-bottom:4px}
.notification-row-copy p{font-size:12px;color:var(--muted);margin:0 0 6px;line-height:1.5}
.notification-row-copy time{font-size:10px;color:#98a29c}
.notification-unread-mark{width:8px;height:8px;border-radius:50%;background:#07845d;margin:5px 3px 0}
.notification-no-data{padding:40px 18px;text-align:center;color:var(--muted);font-size:13px}
@media(max-width:600px){.notification-page-head{align-items:flex-start;flex-direction:column}.notification-page-head h1{font-size:23px}}
</style>

<main class="notification-page">
    <div class="notification-page-head">
        <div>
            <h1>Notifikasi</h1>
            <p><?= $unreadCount ?> notifikasi belum dibaca</p>
        </div>
        <?php if ($unreadCount > 0): ?>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="read_all">
            <button class="btn green" type="submit">Tandai Semua Dibaca</button>
        </form>
        <?php endif; ?>
    </div>

    <section class="notification-card">
        <?php if (!$notifications): ?>
            <div class="notification-no-data">Belum ada notifikasi untuk akun ini.</div>
        <?php else: foreach ($notifications as $notice): ?>
            <a class="notification-row <?= (int)$notice['is_read'] === 0 ? 'unread' : '' ?>"
               href="notifications.php?read=<?= (int)$notice['id'] ?>">
                <span class="notification-symbol">♧</span>
                <span class="notification-row-copy">
                    <b><?= e($notice['title']) ?></b>
                    <p><?= e($notice['message']) ?></p>
                    <time><?= date('d/m/Y H:i', strtotime($notice['created_at'])) ?></time>
                </span>
                <?php if ((int)$notice['is_read'] === 0): ?><span class="notification-unread-mark" aria-label="Belum dibaca"></span><?php endif; ?>
            </a>
        <?php endforeach; endif; ?>
    </section>
</main>
<?php require __DIR__ . '/includes/footer.php'; ?>

