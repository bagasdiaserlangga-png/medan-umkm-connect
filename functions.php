
<?php
if (session_status() === PHP_SESSION_NONE) session_start();

function e(?string $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}
function rupiah($number): string {
    return 'Rp ' . number_format((float)$number, 0, ',', '.');
}
function logged_in(): bool {
    return !empty($_SESSION['user']);
}
function require_login(): void {
    if (!logged_in()) {
        header('Location: /medan_umkm_connect/auth/login.php');
        exit;
    }
}
function current_user(): array {
    return $_SESSION['user'] ?? [];
}
function set_flash(string $message, string $type = 'success'): void {
    $_SESSION['flash'] = ['message' => $message, 'type' => $type];
}
function get_flash(): ?array {
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $flash;
}


/**
 * Simpan notifikasi untuk satu pengguna.
 * $link harus berupa rute internal project Medan UMKM Connect.
 */
function create_notification(PDO $pdo, int $userId, string $title, string $message, ?string $link = null): void {
    if ($userId <= 0) return;

    if ($link !== null && !str_starts_with($link, '/medan_umkm_connect/')) {
        $link = '/medan_umkm_connect/notifications.php';
    }

    $stmt = $pdo->prepare(
        'INSERT INTO notifications (user_id, title, message, link) VALUES (?, ?, ?, ?)'
    );
    $stmt->execute([$userId, $title, $message, $link]);
}

/** Kirim notifikasi kepada seluruh akun admin. */
function notify_admins(PDO $pdo, string $title, string $message, ?string $link = null): void {
    $stmt = $pdo->query("SELECT id FROM users WHERE role = 'admin'");
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $adminId) {
        create_notification($pdo, (int)$adminId, $title, $message, $link);
    }
}

