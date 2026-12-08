
<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';
require_login();

if ((current_user()['role'] ?? '') !== 'admin') {
    http_response_code(403);
    exit('Akses ditolak.');
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (empty($_SESSION['campaign_admin_csrf'])) {
    $_SESSION['campaign_admin_csrf'] = bin2hex(random_bytes(32));
}
$campaignCsrf = $_SESSION['campaign_admin_csrf'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['campaign_action'])) {
    if (!hash_equals($campaignCsrf, (string)($_POST['csrf_token'] ?? ''))) {
        set_flash('Sesi formulir tidak valid. Silakan coba kembali.', 'error');
        header('Location: categories.php');
        exit;
    }

    try {
        $action = (string) $_POST['campaign_action'];

        if ($action === 'create') {
            $title = trim((string)($_POST['title'] ?? ''));
            $description = trim((string)($_POST['description'] ?? ''));
            $start = trim((string)($_POST['starts_at'] ?? ''));
            $end = trim((string)($_POST['ends_at'] ?? ''));
            $startTime = $start !== '' ? strtotime($start) : false;
            $endTime = $end !== '' ? strtotime($end) : false;

            if ($title === '' || mb_strlen($title) > 180 || $startTime === false || $endTime === false || $endTime <= $startTime) {
                throw new RuntimeException('Lengkapi nama kampanye dan rentang waktu yang benar.');
            }

            $status = $startTime > time() ? 'scheduled' : ($endTime >= time() ? 'active' : 'ended');
            $insert = $pdo->prepare('INSERT INTO campaigns (title, description, starts_at, ends_at, status, created_by) VALUES (?, ?, ?, ?, ?, ?)');
            $insert->execute([
                $title,
                $description !== '' ? $description : null,
                date('Y-m-d H:i:s', $startTime),
                date('Y-m-d H:i:s', $endTime),
                $status,
                (int)(current_user()['id'] ?? 0),
            ]);
            set_flash('Kampanye berhasil dibuat.', 'success');

        } elseif (in_array($action, ['approve', 'reject'], true)) {
            $submissionId = (int)($_POST['campaign_product_id'] ?? 0);
            $newStatus = $action === 'approve' ? 'approved' : 'rejected';
            $reviewNote = trim((string)($_POST['review_note'] ?? ''));
            $review = $pdo->prepare("UPDATE campaign_products SET status = ?, reviewed_by = ?, reviewed_at = NOW(), review_note = ? WHERE id = ? AND status = 'pending'");
            $review->execute([$newStatus, (int)(current_user()['id'] ?? 0), $reviewNote !== '' ? $reviewNote : null, $submissionId]);
            set_flash(
                $review->rowCount() ? 'Pengajuan produk kampanye berhasil diperbarui.' : 'Pengajuan tidak ditemukan atau sudah ditinjau.',
                $review->rowCount() ? 'success' : 'error'
            );

        } elseif ($action === 'campaign_status') {
            $campaignId = (int)($_POST['campaign_id'] ?? 0);
            $newStatus = (string)($_POST['status'] ?? '');
            if (!in_array($newStatus, ['active', 'cancelled', 'ended'], true)) {
                throw new RuntimeException('Status kampanye tidak valid.');
            }
            $update = $pdo->prepare('UPDATE campaigns SET status = ? WHERE id = ?');
            $update->execute([$newStatus, $campaignId]);
            set_flash($update->rowCount() ? 'Status kampanye diperbarui.' : 'Tidak ada perubahan status kampanye.', 'success');
        } elseif ($action === 'recommend_product') {
            $productId = (int)($_POST['product_id'] ?? 0);
            $featured = (int)($_POST['is_featured'] ?? 0) === 1 ? 1 : 0;
            $q = $pdo->prepare("UPDATE products SET is_featured = ? WHERE id = ? AND status = 'active'");
            $q->execute([$featured, $productId]);
            set_flash($q->rowCount() ? 'Rekomendasi produk diperbarui.' : 'Produk tidak ditemukan atau tidak berubah.', 'success');
        } elseif ($action === 'voucher_create') {
            $code = strtoupper(trim((string)($_POST['code'] ?? '')));
            $title = trim((string)($_POST['voucher_title'] ?? ''));
            $type = (string)($_POST['discount_type'] ?? 'fixed');
            $value = (float)($_POST['discount_value'] ?? 0);
            $minimum = (float)($_POST['minimum_order'] ?? 0);
            $quota = (int)($_POST['quota'] ?? 0);
            $start = strtotime((string)($_POST['starts_at'] ?? ''));
            $end = strtotime((string)($_POST['ends_at'] ?? ''));
            if (!preg_match('/^[A-Z0-9_-]{4,30}$/', $code) || $title === '' || !in_array($type, ['fixed','percentage'], true) || $value <= 0 || ($type === 'percentage' && $value > 100) || $quota < 1 || $start === false || $end === false || $end <= $start) {
                throw new RuntimeException('Data voucher tidak valid. Periksa kode, diskon, kuota, dan masa berlaku.');
            }
            $q = $pdo->prepare('INSERT INTO vouchers (code,title,discount_type,discount_value,minimum_order,quota,starts_at,ends_at,status,created_by) VALUES (?,?,?,?,?,?,?,?,?,?)');
            $q->execute([$code,$title,$type,$value,$minimum,$quota,date('Y-m-d H:i:s',$start),date('Y-m-d H:i:s',$end),'active',(int)(current_user()['id'] ?? 0)]);
            set_flash('Voucher berhasil dibuat dan tersedia untuk diklaim.', 'success');
        } elseif ($action === 'voucher_status') {
            $voucherId = (int)($_POST['voucher_id'] ?? 0);
            $status = (string)($_POST['status'] ?? 'inactive');
            if (!in_array($status, ['active','inactive'], true)) throw new RuntimeException('Status voucher tidak valid.');
            $q = $pdo->prepare('UPDATE vouchers SET status=? WHERE id=?');
            $q->execute([$status,$voucherId]);
            set_flash('Status voucher diperbarui.', 'success');
        }
    } catch (Throwable $e) {
        set_flash($e instanceof PDOException
            ? 'Gagal menyimpan data. Pastikan migrasi kampanye sudah dijalankan.'
            : $e->getMessage(), 'error');
    }

    header('Location: categories.php');
    exit;
}

// Perbarui status berdasarkan tanggal agar jadwal yang sudah lewat tidak tetap tampil aktif.
$pdo->exec("UPDATE campaigns SET status = 'ended' WHERE status IN ('active','scheduled') AND ends_at < NOW()");
$pdo->exec("UPDATE campaigns SET status = 'active' WHERE status = 'scheduled' AND starts_at <= NOW() AND ends_at >= NOW()");

$campaigns = $pdo->query("SELECT c.*,
    (SELECT COUNT(*) FROM campaign_products cp WHERE cp.campaign_id = c.id AND cp.status = 'approved') AS approved_products,
    (SELECT COUNT(*) FROM campaign_products cp WHERE cp.campaign_id = c.id AND cp.status = 'pending') AS pending_products
    FROM campaigns c ORDER BY CASE c.status WHEN 'active' THEN 0 WHEN 'scheduled' THEN 1 ELSE 2 END, c.starts_at DESC LIMIT 30")
    ->fetchAll(PDO::FETCH_ASSOC);

$campaignSubmissions = $pdo->query("SELECT cp.id, cp.discount_type, cp.discount_value, cp.submitted_at,
    cp.review_note, p.name AS product_name, p.price, p.image AS product_image,
    s.business_name, c.title AS campaign_title
    FROM campaign_products cp
    JOIN products p ON p.id = cp.product_id
    JOIN sellers s ON s.id = cp.seller_id
    JOIN campaigns c ON c.id = cp.campaign_id
    WHERE cp.status = 'pending' ORDER BY cp.submitted_at ASC")
    ->fetchAll(PDO::FETCH_ASSOC);

$categoryStmt = $pdo->query("SELECT p.category, COUNT(*) AS product_count,
    SUM(CASE WHEN p.status = 'active' THEN 1 ELSE 0 END) AS active_count,
    SUM(CASE WHEN p.status = 'pending' THEN 1 ELSE 0 END) AS pending_count,
    (SELECT p2.image FROM products p2 WHERE p2.category = p.category AND p2.image IS NOT NULL AND p2.image <> '' ORDER BY (p2.status = 'active') DESC, p2.created_at DESC LIMIT 1) AS category_image
    FROM products p WHERE p.category IS NOT NULL AND TRIM(p.category) <> ''
    GROUP BY p.category ORDER BY p.category ASC");
$categories = $categoryStmt->fetchAll(PDO::FETCH_ASSOC);

$productStats = $pdo->query("SELECT COUNT(*) AS total,
    SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active,
    SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending FROM products")
    ->fetch(PDO::FETCH_ASSOC) ?: ['total' => 0, 'active' => 0, 'pending' => 0];
$sellerCount = (int)$pdo->query("SELECT COUNT(*) FROM sellers WHERE status = 'verified'")->fetchColumn();
$activeCampaignCount = (int)$pdo->query("SELECT COUNT(*) FROM campaigns WHERE status = 'active' AND starts_at <= NOW() AND ends_at >= NOW()")->fetchColumn();
$scheduledCampaignCount = (int)$pdo->query("SELECT COUNT(*) FROM campaigns WHERE status = 'scheduled'")->fetchColumn();
$pendingSubmissionCount = count($campaignSubmissions);

$featuredCampaign = null;
foreach ($campaigns as $campaign) {
    if ($campaign['status'] === 'active') {
        $featuredCampaign = $campaign;
        break;
    }
}

$categoryIcons = [
    'Kuliner' => '♨',
    'Tenun Ulos' => '♧',
    'Kriya' => '♧',
    'Fashion' => '✦',
    'Batik' => '✦',
    'Kopi' => '☕',
    'Minuman' => '☕',
];
$recommendProducts = $pdo->query("SELECT p.id,p.name,p.price,p.is_featured,s.business_name FROM products p JOIN sellers s ON s.id=p.seller_id WHERE p.status='active' ORDER BY p.is_featured DESC,p.created_at DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
$voucherRows = $pdo->query("SELECT v.*, (SELECT COUNT(*) FROM voucher_claims vc WHERE vc.voucher_id=v.id) AS claim_count FROM vouchers v ORDER BY v.created_at DESC LIMIT 30")->fetchAll(PDO::FETCH_ASSOC);
$voucherStats = $pdo->query("SELECT COUNT(*) total, COALESCE(SUM((SELECT COUNT(*) FROM voucher_claims vc WHERE vc.voucher_id=v.id)),0) claims FROM vouchers v")->fetch(PDO::FETCH_ASSOC) ?: ['total'=>0,'claims'=>0];

$pageTitle = 'Kategori & Promosi';
require __DIR__ . '/../includes/header.php';
?>

<style>
.admin-hub{--green:#087b58;--green-dark:#075c43;--muted:#718078;width:min(1120px,calc(100% - 30px));margin:22px auto 110px;color:var(--ink,#20352c)}
.admin-hub *{box-sizing:border-box}.admin-hub button,.admin-hub input,.admin-hub select,.admin-hub textarea{font:inherit}
.admin-hub .eyebrow{display:inline-flex;align-items:center;gap:7px;padding:7px 11px;border-radius:30px;background:#dff8eb;color:#087b58;font-size:10px;font-weight:850;letter-spacing:.04em}
.admin-hub .intro{margin:14px 0 18px}.admin-hub .intro h1{font:800 clamp(23px,3vw,31px) 'Plus Jakarta Sans',sans-serif;margin:0 0 5px}.admin-hub .intro p{font-size:12px;line-height:1.6;color:#7b8981;margin:0;max-width:680px}
.admin-hub .steps{display:flex;align-items:center;justify-content:center;gap:12px;padding:13px 10px;margin:16px 0 24px;border-radius:16px;background:linear-gradient(110deg,#f0faf4,#f0f3ff)}
.admin-hub .step{display:flex;flex-direction:column;align-items:center;gap:5px;min-width:65px;color:#61756a;font-size:10px;font-weight:750}.admin-hub .step b{display:grid;place-items:center;width:25px;height:25px;border-radius:50%;background:#087b58;color:#fff;font-size:11px}.admin-hub .step-line{width:35px;height:2px;background:#9ccdb5}
.admin-hub .section{margin-top:22px}.admin-hub .section-head{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:12px}.admin-hub .section-head h2{font:750 17px 'Plus Jakarta Sans',sans-serif;margin:0}.admin-hub .section-head p{font-size:11px;color:#7b8981;margin:3px 0 0;line-height:1.5}
.admin-hub .btn{display:inline-flex;align-items:center;justify-content:center;gap:7px;border:0;border-radius:11px;padding:10px 14px;background:var(--green);color:#fff;text-decoration:none;font-size:11px;font-weight:800;cursor:pointer}.admin-hub .btn:hover{background:var(--green-dark)}.admin-hub .btn.soft{background:#edf5ff;color:#354b88}.admin-hub .btn.danger{background:#fff0ed;color:#a33c2c}.admin-hub .btn.small{padding:8px 10px;font-size:10px}
.admin-hub .stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px}.admin-hub .stat{padding:14px;border:1px solid #e9efeb;border-radius:15px;background:#fff;box-shadow:0 4px 14px #173b2a08}.admin-hub .stat span{display:block;color:#7b8981;font-size:10px;font-weight:700}.admin-hub .stat strong{display:block;margin:6px 0 2px;color:#087b58;font:800 25px 'Plus Jakarta Sans',sans-serif}.admin-hub .stat small{font-size:9px;color:#849087}
.admin-hub .category-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.admin-hub .category-card{display:flex;align-items:center;gap:12px;padding:12px;border:1px solid #e9efeb;border-radius:16px;background:#fff;box-shadow:0 4px 13px #173b2a07;min-width:0}.admin-hub .category-photo{width:62px;height:62px;flex:0 0 62px;overflow:hidden;border-radius:12px;background:#edf5ef;display:grid;place-items:center;color:#087b58;font-size:23px}.admin-hub .category-photo img{width:100%;height:100%;object-fit:cover}.admin-hub .category-copy{flex:1;min-width:0}.admin-hub .category-copy h3{font:750 12px 'Plus Jakarta Sans',sans-serif;margin:0 0 4px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.admin-hub .category-copy p{font-size:10px;color:#839087;margin:0 0 8px}.admin-hub .category-meta{display:flex;flex-wrap:wrap;gap:6px}.admin-hub .category-meta span{font-size:9px;font-weight:750;color:#52675b;background:#f0f5f1;padding:4px 7px;border-radius:20px}.admin-hub .category-meta .active{background:#e5f8ed;color:#087b58}
.admin-hub .panel{padding:17px;border:1px solid #e8efea;border-radius:17px;background:#fff;box-shadow:0 4px 15px #173b2a08}.admin-hub .promo-feature{position:relative;overflow:hidden;min-height:190px;display:flex;align-items:flex-end;padding:18px;border-radius:16px;color:#fff;background:linear-gradient(115deg,#075d43,#087b58 55%,#315f9b)}.admin-hub .promo-feature:before,.admin-hub .promo-feature:after{content:"";position:absolute;border:18px solid #ffffff17;border-radius:50%;width:190px;height:190px;right:-35px;top:-95px}.admin-hub .promo-feature:after{width:100px;height:100px;right:110px;top:auto;bottom:-75px;border-width:13px}.admin-hub .promo-content{position:relative;z-index:1;max-width:650px}.admin-hub .promo-label{display:inline-block;padding:6px 9px;border-radius:30px;background:#ffffff25;font-size:9px;font-weight:850}.admin-hub .promo-feature h3{font:800 21px 'Plus Jakarta Sans',sans-serif;margin:9px 0 5px}.admin-hub .promo-feature p{font-size:11px;line-height:1.55;color:#e4f5ec;margin:0;max-width:560px}.admin-hub .promo-empty{padding:23px;border:1px dashed #d8e6dd;border-radius:15px;text-align:center;color:#748279;font-size:11px;line-height:1.6}
.admin-hub .campaign-list{display:grid;gap:10px}.admin-hub .campaign-row{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:13px;border:1px solid #e9efeb;border-radius:14px;background:#fff}.admin-hub .campaign-row h3{font-size:12px;margin:0 0 5px}.admin-hub .campaign-row p{font-size:10px;color:#7b8981;margin:0;line-height:1.5}.admin-hub .status{display:inline-flex;padding:5px 8px;border-radius:20px;font-size:9px;font-weight:800}.admin-hub .status.active{background:#e2f8ec;color:#087b58}.admin-hub .status.scheduled{background:#fff4d9;color:#91620a}.admin-hub .status.ended,.admin-hub .status.cancelled{background:#f0f1f2;color:#68736c}
.admin-hub .submission{display:flex;align-items:center;gap:11px;padding:12px 0;border-bottom:1px solid #edf1ee}.admin-hub .submission:last-child{border-bottom:0}.admin-hub .submission-photo{width:52px;height:52px;flex:0 0 52px;border-radius:10px;object-fit:cover;background:#eef4ef}.admin-hub .submission-info{min-width:0;flex:1}.admin-hub .submission-info b{display:block;font-size:11px}.admin-hub .submission-info small{display:block;margin-top:4px;color:#7b8981;font-size:9px;line-height:1.4}.admin-hub .actions{display:flex;gap:6px;flex-wrap:wrap}
.admin-hub .form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:11px}.admin-hub .field{display:block;color:#52645a;font-size:10px;font-weight:750}.admin-hub .field input,.admin-hub .field textarea,.admin-hub .field select{display:block;width:100%;margin-top:6px;padding:11px 12px;border:1px solid #dfe8e2;border-radius:10px;background:#fff;color:#20352c;font-size:11px;outline:none}.admin-hub .field input:focus,.admin-hub .field textarea:focus{border-color:#0a8a63;box-shadow:0 0 0 3px #0a8a6315}.admin-hub .span-all{grid-column:1/-1}.admin-hub .search{max-width:230px;padding:9px 11px;border:1px solid #dfe8e2;border-radius:10px;font-size:11px}
.admin-hub .sync{margin-top:23px;padding:17px;border-radius:17px;background:linear-gradient(110deg,#087b58,#07966b);color:#fff;display:flex;align-items:center;gap:13px}.admin-hub .sync-icon{width:43px;height:43px;flex:0 0 43px;border-radius:50%;display:grid;place-items:center;background:#ffffff25;font-size:21px}.admin-hub .sync h3{font-size:14px;margin:0 0 4px}.admin-hub .sync p{font-size:10px;line-height:1.5;color:#e1f7eb;margin:0}.admin-hub .empty{padding:20px;text-align:center;color:#7b8981;font-size:11px;border:1px dashed #dce7df;border-radius:13px}
@media(max-width:700px){.admin-hub{width:calc(100% - 22px);margin:15px auto 100px}.admin-hub .steps{gap:8px}.admin-hub .step-line{width:25px}.admin-hub .stats{gap:7px}.admin-hub .stat{padding:11px 9px}.admin-hub .stat strong{font-size:21px}.admin-hub .category-grid{grid-template-columns:1fr}.admin-hub .category-photo{width:55px;height:55px;flex-basis:55px}.admin-hub .section-head{align-items:flex-start}.admin-hub .section-head h2{font-size:15px}.admin-hub .search{max-width:135px}.admin-hub .campaign-row{align-items:flex-start;flex-direction:column}.admin-hub .submission{align-items:flex-start;flex-wrap:wrap}.admin-hub .submission-info{min-width:calc(100% - 70px)}.admin-hub .actions{width:100%;padding-left:63px}.admin-hub .form-grid{grid-template-columns:1fr}.admin-hub .span-all{grid-column:auto}.admin-hub .promo-feature{min-height:175px}.admin-hub .promo-feature h3{font-size:18px}}

/* =========================================================
   REKOMENDASI & VOUCHER — VISUAL MEDAN UMKM CONNECT
   Komponen tambahan berada di luar .admin-hub, jadi diberi
   namespace tersendiri agar tidak kehilangan styling.
========================================================= */
.admin-category-section{width:min(1120px,calc(100% - 30px));margin:24px auto 0;color:#20352c}
.admin-category-section *{box-sizing:border-box}
.admin-category-section-head{display:flex;align-items:flex-end;justify-content:space-between;gap:14px;margin-bottom:13px}
.admin-category-section-head h2{font:800 19px 'Plus Jakarta Sans',sans-serif;margin:0;color:#20352c}
.admin-category-section-head p{font-size:12px;line-height:1.55;color:#78877f;margin:5px 0 0;max-width:700px}
.admin-category-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:13px}
.admin-category-card{position:relative;min-width:0;padding:16px;border:1px solid #e6eee8;border-radius:17px;background:linear-gradient(145deg,#fff 0%,#fbfdfb 100%);box-shadow:0 6px 20px #173b2a0b;overflow:hidden}
.admin-category-card:before{content:"";position:absolute;left:0;top:0;bottom:0;width:4px;background:linear-gradient(#087b58,#6dc6a0)}
.admin-category-copy{min-width:0;padding-left:3px}
.admin-category-copy h3{font:800 13px 'Plus Jakarta Sans',sans-serif;color:#20352c;margin:0 0 6px;line-height:1.4;overflow-wrap:anywhere}
.admin-category-copy p{font-size:11px;line-height:1.55;color:#7b8981;margin:0 0 12px}
.admin-category-copy form{margin:0}
.admin-category-section .admin-promo-link{display:inline-flex;align-items:center;justify-content:center;gap:7px;min-height:36px;padding:9px 13px;border:0;border-radius:10px;background:#087b58;color:#fff;font:800 10px 'DM Sans',sans-serif;text-decoration:none;cursor:pointer;box-shadow:0 4px 10px #087b5820;transition:.18s ease}
.admin-category-section .admin-promo-link:hover{background:#075c43;transform:translateY(-1px)}
.admin-category-section .admin-category-search{width:100%;min-height:42px;padding:10px 12px;border:1px solid #dfe9e2;border-radius:10px;background:#fff;color:#20352c;font:500 12px 'DM Sans',sans-serif;outline:none}
.admin-category-section .admin-category-search:focus{border-color:#0b9369;box-shadow:0 0 0 3px #0b936918}
.admin-category-stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;margin:0 0 15px}
.admin-category-stat{padding:15px;border:1px solid #e6eee8;border-radius:15px;background:#fff;box-shadow:0 4px 14px #173b2a08}
.admin-category-stat .stat-label{display:block;font-size:10px;font-weight:800;color:#7c8b82}
.admin-category-stat strong{display:block;margin:7px 0 3px;font:800 24px 'Plus Jakarta Sans',sans-serif;color:#087b58}
.admin-category-stat small{font-size:10px;color:#87938c;line-height:1.5}
.admin-category-stat a{color:#087b58;font-weight:800;text-decoration:none}
.admin-category-section form.admin-category-card{padding:19px;gap:13px!important}
.admin-category-section form.admin-category-card label{display:block;min-width:0;color:#53645a;font-size:11px;font-weight:800}
.admin-category-section .admin-category-meta{display:flex;flex-wrap:wrap;gap:6px;margin-top:10px}
.admin-category-section .admin-category-meta span{display:inline-flex;align-items:center;padding:5px 8px;border-radius:20px;background:#f0f5f1;color:#5f7065;font-size:9px;font-weight:800}
.admin-category-section .admin-category-meta span.active{background:#e2f8ec;color:#087b58}
.admin-category-section .admin-category-card button{margin-top:10px}
@media(max-width:760px){
 .admin-category-section{width:calc(100% - 22px);margin-top:20px}
 .admin-category-section-head{align-items:flex-start}
 .admin-category-section-head h2{font-size:16px}
 .admin-category-section-head p{font-size:10px}
 .admin-category-grid{grid-template-columns:1fr;gap:9px}
 .admin-category-card{padding:14px;border-radius:14px}
 .admin-category-stats{grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}
 .admin-category-stat{padding:12px}
 .admin-category-stat strong{font-size:21px}
 .admin-category-section form.admin-category-card{grid-template-columns:1fr!important;padding:14px}
 .admin-category-section form.admin-category-card button{grid-column:auto!important;width:100%}
}

</style>

<main class="admin-hub">
    <span class="eyebrow">♧ PORTAL ADMINISTRATOR</span>
    <header class="intro">
        <h1>Manajemen Kategori & Promosi Kota</h1>
        <p>Kelola kategori produk UMKM, kampanye promosi, dan pengajuan produk dari pelaku UMKM Kota Medan.</p>
    </header>

    <div class="steps" aria-label="Tahapan pengelolaan">
        <div class="step"><b>1</b><span>Kategori</span></div><i class="step-line"></i>
        <div class="step"><b>2</b><span>Promosi</span></div><i class="step-line"></i>
        <div class="step"><b>✓</b><span>Selesai</span></div>
    </div>

    <section class="section">
        <div class="section-head"><div><h2>▦ Kategori Produk UMKM</h2><p><?= count($categories) ?> kategori yang tercatat pada data produk.</p></div><span class="eyebrow">AKTUAL</span></div>
        <div class="stats" style="margin-bottom:12px">
            <article class="stat"><span>Kategori digunakan</span><strong><?= count($categories) ?></strong><small>Dari data produk</small></article>
            <article class="stat"><span>Produk aktif</span><strong><?= (int)($productStats['active'] ?? 0) ?></strong><small><?= (int)($productStats['total'] ?? 0) ?> produk terdaftar</small></article>
            <article class="stat"><span>UMKM terverifikasi</span><strong><?= $sellerCount ?></strong><small>Mitra aktif terverifikasi</small></article>
        </div>
        <div class="section-head"><div></div><input class="search" id="categorySearch" type="search" placeholder="Cari kategori..." aria-label="Cari kategori"></div>
        <div class="category-grid" id="categoryGrid">
            <?php if (!$categories): ?>
                <div class="empty" style="grid-column:1/-1">Belum ada kategori produk. Kategori akan muncul setelah produk UMKM tersimpan.</div>
            <?php else: foreach ($categories as $category):
                $categoryName = (string)$category['category'];
                $categoryIcon = '▦';
                foreach ($categoryIcons as $knownName => $knownIcon) {
                    if (stripos($categoryName, $knownName) !== false) { $categoryIcon = $knownIcon; break; }
                }
                $categoryImage = trim((string)($category['category_image'] ?? ''));
                $categoryImageUrl = $categoryImage !== '' ? '../uploads/' . rawurlencode(basename($categoryImage)) : '';
            ?>
                <article class="category-card" data-category="<?= e(mb_strtolower($categoryName)) ?>">
                    <div class="category-photo"><?php if ($categoryImageUrl): ?><img src="<?= e($categoryImageUrl) ?>" alt="<?= e($categoryName) ?>" loading="lazy"><?php else: ?><?= e($categoryIcon) ?><?php endif; ?></div>
                    <div class="category-copy"><h3><?= e($categoryName) ?></h3><p>Ringkasan produk kategori</p><div class="category-meta"><span><?= (int)$category['product_count'] ?> Produk</span><span class="active"><?= (int)$category['active_count'] ?> Aktif</span><?php if ((int)$category['pending_count'] > 0): ?><span><?= (int)$category['pending_count'] ?> Menunggu</span><?php endif; ?></div></div>
                </article>
            <?php endforeach; endif; ?>
        </div>
    </section>

    <section class="section">
        <div class="section-head"><div><h2>⚑ Konten & Promosi Kota</h2><p>Kampanye yang dikelola dan ditampilkan berdasarkan status serta periode.</p></div><a class="btn soft" href="#form-kampanye">＋ Jadwalkan</a></div>
        <?php if ($featuredCampaign): ?>
            <article class="promo-feature"><div class="promo-content"><span class="promo-label">● SEDANG AKTIF DI BERANDA</span><h3><?= e($featuredCampaign['title']) ?></h3><p><?= e($featuredCampaign['description'] ?: 'Kampanye promosi produk UMKM Kota Medan.') ?></p></div></article>
        <?php else: ?>
            <div class="promo-empty">Belum ada kampanye aktif saat ini. Buat kampanye baru dan atur tanggal tayangnya untuk menampilkannya kepada pembeli.</div>
        <?php endif; ?>
        <div class="stats" style="margin-top:11px">
            <article class="stat"><span>Kampanye aktif</span><strong><?= $activeCampaignCount ?></strong><small>Sedang berlangsung</small></article>
            <article class="stat"><span>Terjadwal</span><strong><?= $scheduledCampaignCount ?></strong><small>Menunggu tanggal mulai</small></article>
            <article class="stat"><span>Pengajuan produk</span><strong><?= $pendingSubmissionCount ?></strong><small>Menunggu tinjauan admin</small></article>
        </div>
    </section>

    <section class="section panel" id="form-kampanye">
        <div class="section-head"><div><h2>＋ Buat Promosi Baru</h2><p>Tentukan nama, deskripsi, serta jadwal kampanye.</p></div></div>
        <form method="post" class="form-grid">
            <input type="hidden" name="csrf_token" value="<?= e($campaignCsrf) ?>"><input type="hidden" name="campaign_action" value="create">
            <label class="field">Nama Kampanye<input name="title" maxlength="180" placeholder="Contoh: Festival UMKM Medan" required></label>
            <label class="field">Deskripsi<input name="description" maxlength="500" placeholder="Deskripsi singkat kampanye"></label>
            <label class="field">Mulai<input type="datetime-local" name="starts_at" required></label>
            <label class="field">Berakhir<input type="datetime-local" name="ends_at" required></label>
            <button class="btn span-all" type="submit">＋ Buat Kampanye</button>
        </form>
    </section>

    <section class="section">
        <div class="section-head"><div><h2>▤ Jadwal & Daftar Promosi</h2><p>Kelola kampanye aktif, terjadwal, maupun yang sudah berakhir.</p></div></div>
        <div class="campaign-list">
            <?php if (!$campaigns): ?><div class="empty">Belum ada kampanye yang dibuat.</div><?php else: foreach ($campaigns as $campaign):
                $statusText = ['active' => 'Aktif', 'scheduled' => 'Terjadwal', 'ended' => 'Berakhir', 'cancelled' => 'Dibatalkan'][$campaign['status']] ?? ucfirst((string)$campaign['status']);
            ?>
                <article class="campaign-row"><div><h3><?= e($campaign['title']) ?> <span class="status <?= e($campaign['status']) ?>"><?= e($statusText) ?></span></h3><p><?= e(date('d M Y H:i', strtotime($campaign['starts_at']))) ?> – <?= e(date('d M Y H:i', strtotime($campaign['ends_at']))) ?> · <?= (int)$campaign['approved_products'] ?> produk disetujui · <?= (int)$campaign['pending_products'] ?> menunggu</p></div>
                    <form method="post" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap"><input type="hidden" name="csrf_token" value="<?= e($campaignCsrf) ?>"><input type="hidden" name="campaign_action" value="campaign_status"><input type="hidden" name="campaign_id" value="<?= (int)$campaign['id'] ?>"><select name="status" class="search" aria-label="Status kampanye"><option value="active" <?= $campaign['status'] === 'active' ? 'selected' : '' ?>>Aktifkan</option><option value="ended">Akhiri</option><option value="cancelled">Batalkan</option></select><button class="btn small" type="submit">Simpan</button></form>
                </article>
            <?php endforeach; endif; ?>
        </div>
    </section>

    <section class="section panel">
        <div class="section-head"><div><h2>♧ Persetujuan Produk Kampanye</h2><p>Tinjau diskon yang diajukan oleh pelaku UMKM.</p></div><span class="status scheduled"><?= $pendingSubmissionCount ?> Menunggu</span></div>
        <?php if (!$campaignSubmissions): ?><div class="empty">Tidak ada pengajuan produk kampanye yang menunggu persetujuan.</div><?php else: foreach ($campaignSubmissions as $submission):
            $submissionImage = trim((string)($submission['product_image'] ?? ''));
            $submissionImageUrl = $submissionImage !== '' ? '../uploads/' . rawurlencode(basename($submissionImage)) : '';
            $discountLabel = $submission['discount_type'] === 'percentage' ? rtrim(rtrim(number_format((float)$submission['discount_value'], 2, ',', '.'), '0'), ',') . '%' : rupiah($submission['discount_value']);
        ?>
            <article class="submission">
                <?php if ($submissionImageUrl): ?><img class="submission-photo" src="<?= e($submissionImageUrl) ?>" alt="<?= e($submission['product_name']) ?>" loading="lazy"><?php else: ?><div class="submission-photo" style="display:grid;place-items:center">▦</div><?php endif; ?>
                <div class="submission-info"><b><?= e($submission['product_name']) ?></b><small><?= e($submission['business_name']) ?> · <?= e($submission['campaign_title']) ?><br>Harga <?= rupiah($submission['price']) ?> · Diskon <?= e($discountLabel) ?></small></div>
                <div class="actions">
                    <form method="post"><input type="hidden" name="csrf_token" value="<?= e($campaignCsrf) ?>"><input type="hidden" name="campaign_action" value="approve"><input type="hidden" name="campaign_product_id" value="<?= (int)$submission['id'] ?>"><button class="btn small" type="submit">Setujui</button></form>
                    <form method="post"><input type="hidden" name="csrf_token" value="<?= e($campaignCsrf) ?>"><input type="hidden" name="campaign_action" value="reject"><input type="hidden" name="campaign_product_id" value="<?= (int)$submission['id'] ?>"><button class="btn small danger" type="submit">Tolak</button></form>
                </div>
            </article>
        <?php endforeach; endif; ?>
    </section>

    <aside class="sync"><div class="sync-icon">✓</div><div><h3>Status Pengelolaan</h3><p>Data kategori dan kampanye ditampilkan dari database Medan UMKM Connect. Status kampanye mengikuti jadwal yang tersimpan.</p></div></aside>
</main>

<script>
(() => {
    const search = document.getElementById('categorySearch');
    const cards = Array.from(document.querySelectorAll('.category-card'));
    if (!search) return;
    search.addEventListener('input', () => {
        const term = search.value.trim().toLocaleLowerCase();
        cards.forEach(card => { card.hidden = !card.dataset.category.includes(term); });
    });
})();
</script>


<section class="admin-category-section" id="rekomendasi">
  <div class="admin-category-section-head"><div><h2>Rekomendasi Produk UMKM</h2><p>Pilih produk yang ingin ditonjolkan pada beranda. Pilihan ini menggunakan kolom is_featured yang sudah ada.</p></div></div>
  <div class="admin-category-grid">
  <?php foreach ($recommendProducts as $rp): ?>
    <article class="admin-category-card"><div class="admin-category-copy"><h3><?= e($rp['name']) ?></h3><p><?= e($rp['business_name']) ?> · <?= rupiah($rp['price']) ?></p>
      <form method="post"><input type="hidden" name="csrf_token" value="<?= e($campaignCsrf) ?>"><input type="hidden" name="campaign_action" value="recommend_product"><input type="hidden" name="product_id" value="<?= (int)$rp['id'] ?>"><input type="hidden" name="is_featured" value="<?= (int)$rp['is_featured'] ? 0 : 1 ?>"><button class="admin-promo-link" type="submit"><?= (int)$rp['is_featured'] ? 'Hapus dari rekomendasi' : 'Jadikan rekomendasi' ?></button></form>
    </div></article>
  <?php endforeach; ?>
  <?php if (!$recommendProducts): ?><p>Belum ada produk aktif untuk direkomendasikan.</p><?php endif; ?>
  </div>
</section>
<section class="admin-category-section" id="voucher">
  <div class="admin-category-section-head"><div><h2>Voucher & Klaim Voucher</h2><p>Buat voucher, atur kuota dan periode, lalu pantau klaim yang tercatat dari akun pembeli.</p></div></div>
  <div class="admin-category-stats"><article class="admin-category-stat"><span class="stat-label">Voucher dibuat</span><strong><?= (int)$voucherStats['total'] ?></strong><small>Total voucher tersimpan</small></article><article class="admin-category-stat"><span class="stat-label">Klaim tercatat</span><strong><?= (int)$voucherStats['claims'] ?></strong><small>Jumlah klaim nyata di database</small></article><article class="admin-category-stat"><span class="stat-label">Kode akses pembeli</span><strong>Voucher</strong><small><a href="/medan_umkm_connect/vouchers.php">Buka halaman voucher ↗</a></small></article></div>
  <form method="post" class="admin-category-card" style="display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;margin-bottom:16px"><input type="hidden" name="csrf_token" value="<?= e($campaignCsrf) ?>"><input type="hidden" name="campaign_action" value="voucher_create">
    <label>Kode voucher<input class="admin-category-search" style="width:100%;margin-top:6px" name="code" maxlength="30" placeholder="MEDANHEMAT" required></label>
    <label>Nama voucher<input class="admin-category-search" style="width:100%;margin-top:6px" name="voucher_title" maxlength="150" required></label>
    <label>Jenis diskon<select class="admin-category-search" style="width:100%;margin-top:6px" name="discount_type"><option value="fixed">Nominal (Rp)</option><option value="percentage">Persentase (%)</option></select></label>
    <label>Nilai diskon<input class="admin-category-search" style="width:100%;margin-top:6px" name="discount_value" type="number" min="1" step="0.01" required></label>
    <label>Minimum belanja (Rp)<input class="admin-category-search" style="width:100%;margin-top:6px" name="minimum_order" type="number" min="0" value="0"></label>
    <label>Kuota klaim<input class="admin-category-search" style="width:100%;margin-top:6px" name="quota" type="number" min="1" required></label>
    <label>Mulai<input class="admin-category-search" style="width:100%;margin-top:6px" name="starts_at" type="datetime-local" required></label>
    <label>Berakhir<input class="admin-category-search" style="width:100%;margin-top:6px" name="ends_at" type="datetime-local" required></label>
    <button class="admin-promo-link" type="submit" style="border:0;grid-column:1/-1;cursor:pointer">＋ Buat Voucher</button>
  </form>
  <div class="admin-category-grid">
  <?php foreach ($voucherRows as $v): ?><article class="admin-category-card"><div class="admin-category-copy"><h3><?= e($v['title']) ?> · <?= e($v['code']) ?></h3><p><?= $v['discount_type']==='percentage' ? e($v['discount_value']).'%' : rupiah($v['discount_value']) ?> · Minimum <?= rupiah($v['minimum_order']) ?></p><div class="admin-category-meta"><span><?= (int)$v['claim_count'] ?> klaim</span><span><?= (int)$v['quota'] ?> kuota</span><span><?= e($v['starts_at']) ?> – <?= e($v['ends_at']) ?></span><span class="active"><?= e($v['status']) ?></span></div><form method="post" style="margin-top:10px"><input type="hidden" name="csrf_token" value="<?= e($campaignCsrf) ?>"><input type="hidden" name="campaign_action" value="voucher_status"><input type="hidden" name="voucher_id" value="<?= (int)$v['id'] ?>"><input type="hidden" name="status" value="<?= $v['status']==='active'?'inactive':'active' ?>"><button class="admin-promo-link" type="submit"><?= $v['status']==='active'?'Nonaktifkan':'Aktifkan' ?></button></form></div></article><?php endforeach; ?>
  <?php if (!$voucherRows): ?><p>Belum ada voucher yang dibuat.</p><?php endif; ?>
  </div>
</section>

<?php require __DIR__ . '/../includes/footer.php'; ?>

