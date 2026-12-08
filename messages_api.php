
<?php


require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/functions.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function api_response(array $data, int $status = 200): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$user = current_user();
$userId = (int)($user['id'] ?? 0);
$role = $user['role'] ?? 'guest';

if (!$userId) {
    api_response(['ok' => false, 'error' => 'Sesi login berakhir. Silakan masuk kembali.'], 401);
}

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) $input = $_POST;

$token = (string)($input['csrf_token'] ?? '');
$sessionToken = (string)($_SESSION['messages_csrf'] ?? '');
if ($sessionToken === '' || !hash_equals($sessionToken, $token)) {
    api_response(['ok' => false, 'error' => 'Sesi tidak valid. Muat ulang halaman.'], 403);
}

$peerId = (int)($input['peer_id'] ?? 0);
if ($peerId < 1 || $peerId === $userId) {
    api_response(['ok' => false, 'error' => 'Kontak tidak valid.'], 422);
}

// Validasi hak akses percakapan mengikuti aturan halaman messages.php.
$validPeer = false;
if ($role === 'admin') {
    $check = $pdo->prepare("SELECT id FROM users WHERE id=? AND role IN ('seller','buyer') LIMIT 1");
    $check->execute([$peerId]);
    $validPeer = (bool)$check->fetchColumn();
} elseif ($role === 'buyer') {
    $check = $pdo->prepare("
        SELECT u.id
        FROM users u
        LEFT JOIN sellers s ON s.user_id=u.id
        WHERE u.id=? AND (
            u.role='admin' OR (u.role='seller' AND s.status='verified')
        )
        LIMIT 1
    ");
    $check->execute([$peerId]);
    $validPeer = (bool)$check->fetchColumn();
} elseif ($role === 'seller') {
    $check = $pdo->prepare("SELECT id FROM users WHERE id=? AND role='admin' LIMIT 1");
    $check->execute([$peerId]);
    $validPeer = (bool)$check->fetchColumn();

    if (!$validPeer) {
        $sellerStmt = $pdo->prepare("SELECT id FROM sellers WHERE user_id=? LIMIT 1");
        $sellerStmt->execute([$userId]);
        $sellerId = (int)$sellerStmt->fetchColumn();

        $check = $pdo->prepare("
            SELECT u.id
            FROM users u
            WHERE u.id=? AND u.role='buyer'
              AND (
                EXISTS (
                    SELECT 1 FROM messages m
                    WHERE (m.sender_id=u.id AND m.receiver_id=?)
                       OR (m.sender_id=? AND m.receiver_id=u.id)
                )
                OR EXISTS (
                    SELECT 1
                    FROM orders o
                    JOIN seller_orders so ON so.order_id=o.id
                    WHERE o.user_id=u.id AND so.seller_id=?
                )
              )
            LIMIT 1
        ");
        $check->execute([$peerId, $userId, $userId, $sellerId]);
        $validPeer = (bool)$check->fetchColumn();
    }
}

if (!$validPeer) {
    api_response(['ok' => false, 'error' => 'Kamu tidak memiliki akses ke percakapan ini.'], 403);
}

$action = (string)($input['action'] ?? '');

try {
    if ($action === 'send') {
        $message = trim((string)($input['message'] ?? ''));
        if ($message === '' || mb_strlen($message) > 3000) {
            api_response(['ok' => false, 'error' => 'Pesan wajib diisi dan maksimal 3.000 karakter.'], 422);
        }

        $insert = $pdo->prepare("
            INSERT INTO messages (sender_id, receiver_id, message)
            VALUES (?, ?, ?)
        ");
        $insert->execute([$userId, $peerId, $message]);
        $messageId = (int)$pdo->lastInsertId();

        if (function_exists('create_notification')) {
            create_notification(
                $pdo,
                $peerId,
                'Pesan Baru',
                'Kamu menerima pesan baru dari ' . ($user['name'] ?? 'Pengguna'),
                '/medan_umkm_connect/messages.php' . ($role === 'admin' ? '?user_id=' . $peerId : '')
            );
        }

        $stmt = $pdo->prepare("
            SELECT id, sender_id, receiver_id, message, created_at, is_read, delivered_at
            FROM messages WHERE id=? LIMIT 1
        ");
        $stmt->execute([$messageId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $row['time'] = date('H:i', strtotime($row['created_at']));
        api_response(['ok' => true, 'message' => $row]);
    }

    if ($action === 'poll') {
        $afterId = max(0, (int)($input['after_id'] ?? 0));
        $markRead = !empty($input['mark_read']);

        // Pesan masuk dianggap diterima ketika klien penerima mengambilnya.
        $delivered = $pdo->prepare("
            UPDATE messages
            SET delivered_at = COALESCE(delivered_at, NOW())
            WHERE sender_id=? AND receiver_id=? AND delivered_at IS NULL
        ");
        $delivered->execute([$peerId, $userId]);

        // Tandai dibaca hanya ketika halaman percakapan sedang terlihat.
        if ($markRead) {
            $read = $pdo->prepare("
                UPDATE messages
                SET is_read=1
                WHERE sender_id=? AND receiver_id=? AND is_read=0
            ");
            $read->execute([$peerId, $userId]);
        }

        $stmt = $pdo->prepare("
            SELECT id, sender_id, receiver_id, message, created_at, is_read, delivered_at
            FROM messages
            WHERE ((sender_id=? AND receiver_id=?) OR (sender_id=? AND receiver_id=?))
              AND id>?
            ORDER BY id ASC
            LIMIT 100
        ");
        $stmt->execute([$userId, $peerId, $peerId, $userId, $afterId]);
        $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($messages as &$row) {
            $row['time'] = date('H:i', strtotime($row['created_at']));
        }
        unset($row);

        // Status pesan terkirim milik pengguna sendiri, termasuk yang sudah lama.
        $statusStmt = $pdo->prepare("
            SELECT id, is_read, delivered_at
            FROM messages
            WHERE sender_id=? AND receiver_id=?
            ORDER BY id DESC
            LIMIT 100
        ");
        $statusStmt->execute([$userId, $peerId]);

        api_response([
            'ok' => true,
            'current_user_id' => $userId,
            'messages' => $messages,
            'statuses' => $statusStmt->fetchAll(PDO::FETCH_ASSOC)
        ]);
    }

    api_response(['ok' => false, 'error' => 'Aksi tidak dikenali.'], 400);
} catch (PDOException $e) {
    api_response([
        'ok' => false,
        'error' => 'Terjadi kesalahan database. Pastikan migrasi status pesan sudah dijalankan.'
    ], 500);
}

