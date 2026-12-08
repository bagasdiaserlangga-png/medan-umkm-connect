
<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';
require_login();
if ((current_user()['role'] ?? '') !== 'admin') { http_response_code(403); exit('Akses ditolak.'); }
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="laporan_umkm_' . date('Y-m-d') . '.csv"');
header('Cache-Control: no-store');
$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");
fputcsv($out, ['ID UMKM','Nama Usaha','Kota','Status','Produk Aktif']);
$stmt = $pdo->query("SELECT s.id,s.business_name,s.city,s.status,COUNT(p.id) AS active_products FROM sellers s LEFT JOIN products p ON p.seller_id=s.id AND p.status='active' GROUP BY s.id,s.business_name,s.city,s.status ORDER BY s.id");
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $safe = array_map(static function($value) { $s = (string)$value; return preg_match('/^[=+@\-\t\r]/u', $s) ? "'".$s : $s; }, array_values($row));
    fputcsv($out, $safe);
}
fclose($out);

