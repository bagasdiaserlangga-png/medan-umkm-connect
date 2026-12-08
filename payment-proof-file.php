
<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';
require_login();
if ((current_user()['role'] ?? '') !== 'admin') {
    http_response_code(403); exit('Akses ditolak.');
}
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id || $id < 1) { http_response_code(404); exit('Bukti tidak ditemukan.'); }
$stmt = $pdo->prepare('SELECT proof_file FROM transactions WHERE id=? LIMIT 1');
$stmt->execute([$id]);
$file = $stmt->fetchColumn();
if (!$file) { http_response_code(404); exit('Bukti belum diunggah.'); }
$file = basename((string)$file);
$path = dirname(__DIR__) . '/uploads/payment-proofs/' . $file;
if (!is_file($path)) { http_response_code(404); exit('File bukti tidak tersedia.'); }
$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = $finfo->file($path);
$allowed = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];
if (!in_array($mime, $allowed, true)) { http_response_code(415); exit('Format file tidak didukung.'); }
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('Content-Disposition: inline; filename="bukti-pembayaran-' . (int)$id . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');
readfile($path);

