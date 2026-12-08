
<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

if (isset($_GET['logout'])) {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
    header('Location: /medan_umkm_connect/');
    exit;
}

require_login();
$user = current_user();
$role = $user['role'] ?? 'guest';
$roleLabels = [
    'admin' => 'Administrator',
    'seller' => 'Pelaku UMKM',
    'buyer' => 'Pembeli',
];
$roleLabel = $roleLabels[$role] ?? 'Pengunjung';
$dashboardUrl = [
    'admin' => '/medan_umkm_connect/admin/dashboard.php',
    'seller' => '/medan_umkm_connect/seller/dashboard.php',
    'buyer' => '/medan_umkm_connect/',
][$role] ?? '/medan_umkm_connect/';
$dashboardLabel = [
    'admin' => 'Buka Dashboard Admin',
    'seller' => 'Buka Dashboard UMKM',
    'buyer' => 'Mulai Belanja',
][$role] ?? 'Kembali ke Beranda';

$sellerProfileUrl = null;
if ($role === 'seller') {
    $sellerStmt = $pdo->prepare("SELECT id FROM sellers WHERE user_id = ? LIMIT 1");
    $sellerStmt->execute([(int)($user['id'] ?? 0)]);
    $sellerId = (int)$sellerStmt->fetchColumn();
    if ($sellerId > 0) {
        $sellerProfileUrl = '/medan_umkm_connect/seller-profile.php?id=' . $sellerId;
    }
}


$userId = (int)($user['id'] ?? 0);
$buyerStats = ['orders'=>0,'unpaid'=>0,'processing'=>0,'shipped'=>0,'completed'=>0,'cart'=>0,'favorites'=>0,'vouchers'=>0];
$recentOrders = [];
$favoriteProducts = [];
$claimedVouchers = [];
$hasVoucherTables = false;

if ($role === 'buyer') {
    $statStmt = $pdo->prepare("SELECT COUNT(*) AS total,
        SUM(payment_status IN ('unpaid','failed')) AS unpaid,
        SUM(status IN ('confirmed','processing')) AS processing,
        SUM(status='shipped') AS shipped,
        SUM(status='completed') AS completed
        FROM orders WHERE user_id = ?");
    $statStmt->execute([$userId]);
    $row = $statStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $buyerStats['orders'] = (int)($row['total'] ?? 0);
    foreach (['unpaid','processing','shipped','completed'] as $key) $buyerStats[$key] = (int)($row[$key] ?? 0);

    $cartStmt = $pdo->prepare("SELECT COALESCE(SUM(quantity),0) FROM cart_items WHERE user_id = ?");
    $cartStmt->execute([$userId]);
    $buyerStats['cart'] = (int)$cartStmt->fetchColumn();

    $favStmt = $pdo->prepare("SELECT COUNT(*) FROM favorites WHERE user_id = ?");
    $favStmt->execute([$userId]);
    $buyerStats['favorites'] = (int)$favStmt->fetchColumn();

    $orderListStmt = $pdo->prepare("SELECT id, order_number, total_amount, status, payment_status, created_at
        FROM orders WHERE user_id = ? ORDER BY created_at DESC LIMIT 3");
    $orderListStmt->execute([$userId]);
    $recentOrders = $orderListStmt->fetchAll(PDO::FETCH_ASSOC);

    $favoriteListStmt = $pdo->prepare("SELECT p.id, p.name, p.image, p.price, s.business_name
        FROM favorites f JOIN products p ON p.id=f.product_id
        JOIN sellers s ON s.id=p.seller_id
        WHERE f.user_id=? AND p.status='active' ORDER BY f.created_at DESC LIMIT 3");
    $favoriteListStmt->execute([$userId]);
    $favoriteProducts = $favoriteListStmt->fetchAll(PDO::FETCH_ASSOC);

    $voucherTableCheck = $pdo->query("SHOW TABLES LIKE 'voucher_claims'");
    $hasVoucherTables = (bool)$voucherTableCheck->fetchColumn();
    if ($hasVoucherTables) {
        $voucherStmt = $pdo->prepare("SELECT COUNT(*) FROM voucher_claims WHERE user_id=? AND status='claimed'");
        $voucherStmt->execute([$userId]);
        $buyerStats['vouchers'] = (int)$voucherStmt->fetchColumn();
        $claimedStmt = $pdo->prepare("SELECT v.code, v.title, v.discount_type, v.discount_value, v.ends_at, vc.status
            FROM voucher_claims vc JOIN vouchers v ON v.id=vc.voucher_id
            WHERE vc.user_id=? ORDER BY vc.claimed_at DESC LIMIT 3");
        $claimedStmt->execute([$userId]);
        $claimedVouchers = $claimedStmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

function account_hero_icon(string $name, string $class = ''): string
{
    // Heroicons outline style: inline SVG, no external library required.
    $paths = [
        'user' => '<path stroke-linecap="round" stroke-linejoin="round" d="M15.75 6a3.75 3.75 0 1 1-7.5 0 3.75 3.75 0 0 1 7.5 0ZM4.5 20.1a7.5 7.5 0 0 1 15 0A17.9 17.9 0 0 1 12 21.75 17.9 17.9 0 0 1 4.5 20.1Z"/>',
        'grid' => '<rect x="3.75" y="3.75" width="6.5" height="6.5" rx="1.25"/><rect x="13.75" y="3.75" width="6.5" height="6.5" rx="1.25"/><rect x="3.75" y="13.75" width="6.5" height="6.5" rx="1.25"/><rect x="13.75" y="13.75" width="6.5" height="6.5" rx="1.25"/>',
        'tag' => '<path stroke-linecap="round" stroke-linejoin="round" d="M2.25 12.75 11.2 21.7a2.1 2.1 0 0 0 2.97 0l7.53-7.53a2.1 2.1 0 0 0 0-2.97L12.75 2.25H5.1a2.85 2.85 0 0 0-2.85 2.85v7.65Z"/><circle cx="7.5" cy="7.5" r="1.25"/>',
        'store' => '<path stroke-linecap="round" stroke-linejoin="round" d="M3 10.5V20h18v-9.5M2.25 10.5l1.5-6h16.5l1.5 6M2.25 10.5a3 3 0 0 0 5.25 1.98A3 3 0 0 0 12 12.5a3 3 0 0 0 4.5-.02 3 3 0 0 0 5.25-1.98M9 20v-5.25h6V20"/>',
        'shopping-cart' => '<path stroke-linecap="round" stroke-linejoin="round" d="M2.25 3h2.1l2.1 12.15a2.25 2.25 0 0 0 2.22 1.86h8.9a2.25 2.25 0 0 0 2.2-1.78L21 8.25H5.25M9 21h.01M18 21h.01"/>',
        'chat' => '<path stroke-linecap="round" stroke-linejoin="round" d="M7.5 8.25h9m-9 4.5h6m-9.75 7.5 2.4-3.2A8.25 8.25 0 1 1 20.25 15.8L21 20.25l-4.2-1.05a8.2 8.2 0 0 1-4.05 1.05H9a8.2 8.2 0 0 1-1.5-.14Z"/>',
        'briefcase' => '<rect x="3" y="7" width="18" height="13" rx="2"/><path stroke-linecap="round" d="M8 7V5a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2M3 12h18m-11 0v2h4v-2"/>',
        'megaphone' => '<path stroke-linecap="round" stroke-linejoin="round" d="M3 11v2a2 2 0 0 0 2 2h2l3 5h3l-2.5-5.5L20 18V6L7 9H5a2 2 0 0 0-2 2Zm17-5v12"/>',
        'wallet' => '<rect x="2.75" y="5.25" width="18.5" height="14" rx="2"/><path stroke-linecap="round" d="M2.75 8.25h18.5M16 14.25h2.5"/>',
        'ticket' => '<path stroke-linecap="round" stroke-linejoin="round" d="M3 8a2 2 0 0 0 0 4v4a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-4a2 2 0 0 1 0-4V6a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v2Zm9-3v2m0 3v2m0 3v2"/>',
        'heart' => '<path stroke-linecap="round" stroke-linejoin="round" d="M20.8 8.7c0 5.2-8.8 10.1-8.8 10.1S3.2 13.9 3.2 8.7A4.45 4.45 0 0 1 12 6.8a4.45 4.45 0 0 1 8.8 1.9Z"/>',
        'clock' => '<circle cx="12" cy="12" r="9"/><path stroke-linecap="round" stroke-linejoin="round" d="M12 7v5l3.25 2"/>',
        'package' => '<path stroke-linecap="round" stroke-linejoin="round" d="m12 3 8.5 4.5v9L12 21l-8.5-4.5v-9L12 3Z"/><path stroke-linecap="round" stroke-linejoin="round" d="m3.75 7.75 8.25 4.5 8.25-4.5M12 12.25V21m-4-16.9 8.25 4.4"/>',
        'truck' => '<path stroke-linecap="round" stroke-linejoin="round" d="M2.5 6.5h12v11h-12zM14.5 10h4l3 3v4.5h-7"/><circle cx="6.5" cy="18.5" r="1.75"/><circle cx="18" cy="18.5" r="1.75"/>',
        'check-circle' => '<circle cx="12" cy="12" r="9"/><path stroke-linecap="round" stroke-linejoin="round" d="m8 12.25 2.5 2.5 5.5-5.5"/>',
        'receipt' => '<path stroke-linecap="round" stroke-linejoin="round" d="M5 3.5 7 5l2.5-1.5L12 5l2.5-1.5L17 5l2-1.5V21l-2.5-1.5L14 21l-2-1.5L9.5 21 7 19.5 5 21V3.5Z"/><path stroke-linecap="round" d="M8.5 9h7m-7 4h7m-7 4h4"/>',
        'star' => '<path stroke-linecap="round" stroke-linejoin="round" d="m12 3 2.7 5.5 6.05.88-4.38 4.27 1.03 6.03L12 16.83l-5.4 2.85 1.03-6.03-4.38-4.27 6.05-.88L12 3Z"/>',
        'percent' => '<path stroke-linecap="round" stroke-linejoin="round" d="m19 5-14 14"/><circle cx="6.5" cy="6.5" r="2.25"/><circle cx="17.5" cy="17.5" r="2.25"/>',
        'arrow-right' => '<path stroke-linecap="round" stroke-linejoin="round" d="M4.5 12h15m-6-6 6 6-6 6"/>',
        'chevron-right' => '<path stroke-linecap="round" stroke-linejoin="round" d="m9 18 6-6-6-6"/>',
        'logout' => '<path stroke-linecap="round" stroke-linejoin="round" d="M10 4H5.5A2.5 2.5 0 0 0 3 6.5v11A2.5 2.5 0 0 0 5.5 20H10m5-12 4 4-4 4m4-4H9"/>',
    ];
    if (!isset($paths[$name])) return '';
    $classAttr = $class !== '' ? ' class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '"' : '';
    return '<svg' . $classAttr . ' viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $paths[$name] . '</svg>';
}

$pageTitle = 'Profil Akun';
require __DIR__ . '/../includes/header.php';
?>
<style>
.account-page{width:min(1160px,calc(100% - 34px));margin:30px auto 115px;color:#19372d}
.account-hero{position:relative;display:flex;align-items:center;gap:24px;padding:34px 38px;min-height:190px;border-radius:26px;overflow:hidden;color:#fff;background:linear-gradient(118deg,#075b43 0%,#07845f 58%,#13a47a 100%);box-shadow:0 16px 35px rgba(5,93,66,.18)}
.account-hero:before,.account-hero:after{content:"";position:absolute;border:1px solid rgba(255,255,255,.13);border-radius:50%;pointer-events:none}.account-hero:before{width:360px;height:360px;right:-70px;top:-205px}.account-hero:after{width:240px;height:240px;right:90px;bottom:-190px;background:rgba(255,255,255,.05)}
.account-avatar{position:relative;z-index:1;width:94px;height:94px;flex:none;display:grid;place-items:center;border:4px solid rgba(255,255,255,.32);border-radius:28px;background:rgba(255,255,255,.17);color:#fff;font-size:39px;font-weight:850;box-shadow:0 10px 25px rgba(0,0,0,.12)}
.account-identity{position:relative;z-index:1;min-width:0}.account-kicker{display:inline-flex;padding:7px 11px;border-radius:30px;background:rgba(255,255,255,.15);font-size:9px;font-weight:850;letter-spacing:1.3px}.account-identity h1{font-size:clamp(26px,3vw,36px);line-height:1.15;margin:12px 0 7px;font-weight:850;color:#fff}.account-identity p{margin:0;color:rgba(255,255,255,.82);font-size:13px}.account-status{position:relative;z-index:1;margin-left:auto;align-self:flex-start;padding:10px 14px;border:1px solid rgba(255,255,255,.25);border-radius:30px;background:rgba(255,255,255,.13);font-size:11px;font-weight:800;color:#fff;white-space:nowrap}
.account-welcome{display:flex;align-items:center;justify-content:space-between;gap:15px;margin:27px 2px 14px}.account-welcome h2{margin:0;font-size:19px;font-weight:850;color:#1b382e}.account-welcome p{margin:5px 0 0;color:#7c8c83;font-size:12px}.account-welcome-tag{padding:8px 12px;border-radius:10px;background:#e8f6ef;color:#087b58;font-size:10px;font-weight:800}
.account-grid{display:grid;grid-template-columns:minmax(0,1.05fr) minmax(350px,.95fr);gap:20px;align-items:start}.account-card{background:#fff;border:1px solid #e5ece8;border-radius:21px;padding:25px;box-shadow:0 9px 28px rgba(29,65,47,.055)}.account-heading{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:17px}.account-heading-main{display:flex;align-items:center;gap:12px}.account-heading h2,.account-services h2{font-size:16px;margin:0;font-weight:850;color:#20392f}.account-heading-icon{width:43px;height:43px;display:grid;place-items:center;border-radius:14px;background:#e7f6ee;color:#087b58;font-size:20px}.account-role{padding:8px 12px;background:#eaf7f0;color:#087b58;border-radius:30px;font-size:10px;font-weight:850;white-space:nowrap}
.account-detail{display:flex;justify-content:space-between;gap:18px;align-items:center;padding:17px 2px;border-bottom:1px solid #edf1ee;font-size:12px}.account-detail:last-of-type{border-bottom:0}.account-detail span{color:#829087}.account-detail strong{text-align:right;color:#263b31;font-weight:800;overflow-wrap:anywhere}.account-primary{display:flex;align-items:center;justify-content:center;gap:10px;width:100%;margin-top:22px;padding:16px 18px;border-radius:14px;background:linear-gradient(110deg,#087b58,#07966b);color:#fff;text-decoration:none;font-size:13px;font-weight:850;box-shadow:0 8px 17px rgba(8,123,88,.17);transition:transform .18s,box-shadow .18s}.account-primary:hover{transform:translateY(-2px);box-shadow:0 12px 22px rgba(8,123,88,.22)}
.account-side{display:grid;gap:18px}.account-services{padding:24px}.account-services h2{margin:0 0 17px}.account-service{display:flex;align-items:center;gap:13px;min-height:76px;margin-top:10px;padding:13px;border:1px solid #edf1ee;border-radius:15px;text-decoration:none;color:inherit;background:#fff;transition:border-color .18s,background .18s,transform .18s}.account-service:hover{border-color:#b9dfcb;background:#f6fbf8;transform:translateY(-2px)}.account-service-icon{width:44px;height:44px;flex:none;display:grid;place-items:center;border-radius:14px;background:#eaf7f0;color:#087b58;font-size:19px}.account-service-copy{min-width:0;flex:1}.account-service-copy b{display:block;font-size:12px;font-weight:850;color:#263b31}.account-service-copy small{display:block;margin-top:4px;color:#829087;font-size:10px;line-height:1.45}.account-arrow{font-size:23px;color:#8a9990}.account-logout{display:flex;align-items:center;justify-content:space-between;gap:14px;padding:20px 22px;border:1px solid #f0e3dc;border-radius:18px;background:linear-gradient(110deg,#fff8f4,#fff)}.account-logout b{display:block;font-size:12px;color:#52382f}.account-logout small{display:block;margin-top:5px;color:#8a817b;font-size:10px}.account-logout a{flex:none;padding:11px 16px;border-radius:11px;background:#fff;color:#a64a32;border:1px solid #f0d8ce;text-decoration:none;font-size:11px;font-weight:850}.account-logout a:hover{background:#fff0e9}
@media(max-width:780px){.account-page{width:min(100% - 22px,580px);margin:17px auto 105px}.account-hero{min-height:160px;padding:25px 20px;gap:15px;border-radius:21px}.account-avatar{width:70px;height:70px;border-radius:22px;font-size:29px}.account-status{position:absolute;right:14px;top:14px;font-size:9px;padding:7px 9px}.account-identity{padding-top:17px}.account-kicker{font-size:8px;letter-spacing:.8px}.account-identity h1{font-size:23px;padding-right:45px;margin-top:9px}.account-identity p{font-size:11px}.account-welcome{margin:22px 2px 12px}.account-welcome h2{font-size:17px}.account-welcome-tag{font-size:9px}.account-grid{grid-template-columns:1fr;gap:14px}.account-card{padding:19px;border-radius:18px}.account-services{padding:19px}.account-detail{font-size:11px;padding:14px 1px}.account-heading h2,.account-services h2{font-size:15px}.account-logout{padding:17px}}
@media(max-width:390px){.account-hero{padding:21px 15px;gap:11px}.account-avatar{width:60px;height:60px}.account-identity h1{font-size:20px}.account-detail{align-items:flex-start}.account-detail strong{max-width:60%}.account-welcome-tag{display:none}}

/* CUSTOMER ACCOUNT HUB - MEDAN UMKM CONNECT */
.account-buyer-sections{display:grid;gap:18px;margin-top:18px}
.account-section{padding:23px;background:#fff;border:1px solid #e5ece8;border-radius:21px;box-shadow:0 9px 28px rgba(29,65,47,.045)}
.account-section-head{display:flex;align-items:flex-end;justify-content:space-between;gap:12px;margin-bottom:15px}
.account-section-head h2{margin:0;color:#20392f;font-size:17px;font-weight:850}
.account-section-head p{margin:5px 0 0;color:#829087;font-size:11px}
.account-text-link{color:#087b58;text-decoration:none;font-size:11px;font-weight:850;white-space:nowrap}
.account-wallet{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:11px}
.account-wallet-item{padding:17px;border:1px solid #e8f0eb;border-radius:16px;background:linear-gradient(145deg,#f8fcf9,#eef8f2)}
.account-wallet-icon{width:37px;height:37px;display:grid;place-items:center;border-radius:12px;background:#dff2e7;color:#087b58;font-size:18px}
.account-wallet-item b{display:block;margin-top:12px;color:#20392f;font-size:12px}
.account-wallet-item strong{display:block;margin-top:5px;color:#087b58;font-size:22px;font-weight:900}
.account-wallet-item small{display:block;margin-top:3px;color:#839087;font-size:10px}
.account-order-states{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px}
.account-order-state{display:flex;flex-direction:column;align-items:center;gap:8px;padding:15px 8px;border:1px solid #edf1ee;border-radius:15px;background:#fbfdfb;color:#355447;text-decoration:none;text-align:center}
.account-order-state span{width:39px;height:39px;display:grid;place-items:center;border-radius:13px;background:#e8f6ee;color:#087b58;font-size:18px}
.account-order-state b{font-size:17px;color:#20392f}.account-order-state small{font-size:10px;color:#78877e}
.account-list{display:grid;gap:10px}
.account-list-row{display:flex;align-items:center;gap:12px;padding:12px;border:1px solid #edf1ee;border-radius:14px;text-decoration:none;color:inherit;background:#fff}
.account-list-thumb{width:54px;height:54px;flex:none;display:grid;place-items:center;overflow:hidden;border-radius:12px;background:#edf6f0;color:#087b58;font-weight:850}
.account-list-thumb img{width:100%;height:100%;object-fit:cover}
.account-list-copy{flex:1;min-width:0}.account-list-copy b{display:block;color:#263b31;font-size:12px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.account-list-copy small{display:block;margin-top:4px;color:#849087;font-size:10px}
.account-list-value{color:#087b58;font-size:11px;font-weight:850;text-align:right;white-space:nowrap}
.account-status-pill{display:inline-flex;padding:5px 8px;border-radius:20px;background:#e8f6ee;color:#087b58;font-size:9px;font-weight:850}
.account-promo-banner{display:flex;align-items:center;justify-content:space-between;gap:15px;padding:20px 22px;border-radius:18px;background:linear-gradient(115deg,#075b43,#0a936b);color:#fff}
.account-promo-banner h3{margin:0 0 5px;font-size:16px;color:#fff}.account-promo-banner p{margin:0;color:#dff5e9;font-size:11px;line-height:1.5}.account-promo-banner a{flex:none;padding:11px 14px;border-radius:11px;background:#fff;color:#087653;text-decoration:none;font-size:11px;font-weight:850}
.account-empty{padding:18px;border:1px dashed #dce8df;border-radius:14px;color:#829087;background:#f9fcfa;font-size:11px;text-align:center}
@media(max-width:780px){.account-buyer-sections{gap:13px;margin-top:13px}.account-section{padding:17px;border-radius:18px}.account-section-head h2{font-size:15px}.account-wallet{gap:8px}.account-wallet-item{padding:12px}.account-wallet-item strong{font-size:18px}.account-wallet-item b{font-size:10px}.account-order-states{gap:7px}.account-order-state{padding:12px 5px}.account-order-state small{font-size:9px}.account-list-thumb{width:47px;height:47px}.account-promo-banner{align-items:flex-start;flex-direction:column;padding:17px}.account-promo-banner a{width:100%;text-align:center}}


/* HEROICONS - CONSISTENT OUTLINE ICON SYSTEM */
.account-page svg{width:21px;height:21px;display:block;flex:none}
.account-heading-icon svg{width:22px;height:22px}
.account-service-icon svg{width:22px;height:22px}
.account-wallet-icon svg{width:20px;height:20px}
.account-order-state span svg{width:21px;height:21px}
.account-list-thumb svg{width:22px;height:22px}
.account-arrow svg{width:18px;height:18px}
.account-primary svg{width:17px;height:17px}
.account-order-state{transition:border-color .18s,background .18s,transform .18s}
.account-order-state:hover{border-color:#b9dfcb;background:#f2faf5;transform:translateY(-2px)}

</style>

<main class="account-page">
    <section class="account-hero">
        <div class="account-avatar" aria-hidden="true">
            <?= e(strtoupper(substr((string)($user['name'] ?? 'U'), 0, 1))) ?>
        </div>
        <div class="account-identity">
            <span class="account-kicker">AKUN MEDAN UMKM CONNECT</span>
            <h1><?= e($user['name'] ?? 'Pengguna') ?></h1>
            <p><?= e($roleLabel) ?> · Kota Medan</p>
        </div>
        <span class="account-status">● Akun aktif</span>
    </section>

    <section class="account-welcome">
        <div><h2>Pengaturan & aktivitas akun</h2><p>Akses informasi dan layanan Medan UMKM Connect dari satu tempat.</p></div>
        <span class="account-welcome-tag">AREA AKUN</span>
    </section>

    <div class="account-grid">
        <section class="account-card">
            <div class="account-heading">
                <div class="account-heading-main">
                    <span class="account-heading-icon" aria-hidden="true"><?= account_hero_icon('user') ?></span>
                    <h2>Informasi Akun</h2>
                </div>
                <span class="account-role"><?= e($roleLabel) ?></span>
            </div>
            <div class="account-detail"><span>Nama lengkap</span><strong><?= e($user['name'] ?? '-') ?></strong></div>
            <div class="account-detail"><span>Alamat email</span><strong><?= e($user['email'] ?? '-') ?></strong></div>
            <div class="account-detail"><span>Nomor WhatsApp</span><strong><?= e($user['phone'] ?? 'Belum ditambahkan') ?></strong></div>
            <div class="account-detail"><span>Jenis akun</span><strong><?= e($roleLabel) ?></strong></div>
            <a class="account-primary" href="<?= e($dashboardUrl) ?>"><?= e($dashboardLabel) ?> <span aria-hidden="true"><?= account_hero_icon('arrow-right') ?></span></a>
        </section>

        <aside class="account-side">
            <section class="account-card account-services">
                <h2>Aktivitas & Layanan</h2>
                <?php if ($role === 'admin'): ?>
                    <a class="account-service" href="/medan_umkm_connect/admin/dashboard.php"><span class="account-service-icon"><?= account_hero_icon('grid') ?></span><span class="account-service-copy"><b>Dashboard Admin</b><small>Kelola UMKM, pengguna, dan produk</small></span><span class="account-arrow"><?= account_hero_icon('chevron-right') ?></span></a>
                    <a class="account-service" href="/medan_umkm_connect/admin/categories.php"><span class="account-service-icon"><?= account_hero_icon('tag') ?></span><span class="account-service-copy"><b>Kategori & Promosi</b><small>Atur kategori dan konten promosi</small></span><span class="account-arrow"><?= account_hero_icon('chevron-right') ?></span></a>
                <?php elseif ($role === 'seller'): ?>
                    <a class="account-service" href="/medan_umkm_connect/seller/dashboard.php"><span class="account-service-icon"><?= account_hero_icon('briefcase') ?></span><span class="account-service-copy"><b>Kelola Usaha</b><small>Kelola produk dan pesanan UMKM</small></span><span class="account-arrow"><?= account_hero_icon('chevron-right') ?></span></a>
                    <?php if ($sellerProfileUrl !== null): ?>
                        <a class="account-service" href="<?= e($sellerProfileUrl) ?>"><span class="account-service-icon"><?= account_hero_icon('store') ?></span><span class="account-service-copy"><b>Lihat Profil UMKM</b><small>Lihat halaman toko seperti yang dilihat pembeli</small></span><span class="account-arrow"><?= account_hero_icon('chevron-right') ?></span></a>
                    <?php endif; ?>
                    <a class="account-service" href="/medan_umkm_connect/marketing.php"><span class="account-service-icon"><?= account_hero_icon('megaphone') ?></span><span class="account-service-copy"><b>Pemasaran UMKM</b><small>Kelola informasi pemasaran usaha</small></span><span class="account-arrow"><?= account_hero_icon('chevron-right') ?></span></a>
                <?php else: ?>
                    <a class="account-service" href="/medan_umkm_connect/catalog.php"><span class="account-service-icon"><?= account_hero_icon('grid') ?></span><span class="account-service-copy"><b>Katalog Produk</b><small>Jelajahi produk UMKM Medan</small></span><span class="account-arrow"><?= account_hero_icon('chevron-right') ?></span></a>
                    <a class="account-service" href="/medan_umkm_connect/cart.php"><span class="account-service-icon"><?= account_hero_icon('shopping-cart') ?></span><span class="account-service-copy"><b>Keranjang Belanja</b><small>Lihat produk pilihan</small></span><span class="account-arrow"><?= account_hero_icon('chevron-right') ?></span></a>
                <?php endif; ?>
                <a class="account-service" href="/medan_umkm_connect/messages.php"><span class="account-service-icon"><?= account_hero_icon('chat') ?></span><span class="account-service-copy"><b>Pusat Pesan</b><small>Lihat percakapan dan bantuan</small></span><span class="account-arrow"><?= account_hero_icon('chevron-right') ?></span></a>
            </section>

            <section class="account-logout">
                <div><b>Keluar dari akun?</b><small>Pastikan pekerjaan kamu sudah tersimpan.</small></div>
                <a href="?logout=1">Keluar ↗</a>
            </section>
        </aside>
    </div>

    <?php if ($role === 'buyer'): ?>
    <div class="account-buyer-sections">
        <section class="account-section">
            <div class="account-section-head"><div><h2>Dompet & Reward Belanja</h2><p>Ringkasan aktivitas belanja dari akun kamu.</p></div><span class="account-role">PEMBELI MEDAN</span></div>
            <div class="account-wallet">
                <div class="account-wallet-item"><span class="account-wallet-icon"><?= account_hero_icon('shopping-cart') ?></span><b>Keranjang</b><strong><?= number_format($buyerStats['cart'],0,',','.') ?></strong><small>Produk dalam keranjang</small></div>
                <div class="account-wallet-item"><span class="account-wallet-icon"><?= account_hero_icon('ticket') ?></span><b>Voucher aktif</b><strong><?= number_format($buyerStats['vouchers'],0,',','.') ?></strong><small><?= $hasVoucherTables ? 'Voucher yang sudah diklaim' : 'Aktifkan migrasi voucher' ?></small></div>
                <div class="account-wallet-item"><span class="account-wallet-icon"><?= account_hero_icon('heart') ?></span><b>Produk favorit</b><strong><?= number_format($buyerStats['favorites'],0,',','.') ?></strong><small>Produk yang disimpan</small></div>
            </div>
        </section>

        <section class="account-section">
            <div class="account-section-head"><div><h2>Pesanan Saya</h2><p>Pantau proses pesanan dari UMKM Medan.</p></div><a class="account-text-link" href="/medan_umkm_connect/buyer-orders.php">Semua pesanan →</a></div>
            <div class="account-order-states">
                <a class="account-order-state" href="/medan_umkm_connect/buyer-orders.php"><span><?= account_hero_icon('clock') ?></span><b><?= $buyerStats['unpaid'] ?></b><small>Belum dibayar</small></a>
                <a class="account-order-state" href="/medan_umkm_connect/buyer-orders.php"><span><?= account_hero_icon('package') ?></span><b><?= $buyerStats['processing'] ?></b><small>Diproses</small></a>
                <a class="account-order-state" href="/medan_umkm_connect/buyer-orders.php"><span><?= account_hero_icon('truck') ?></span><b><?= $buyerStats['shipped'] ?></b><small>Dikirim</small></a>
                <a class="account-order-state" href="/medan_umkm_connect/buyer-orders.php"><span><?= account_hero_icon('check-circle') ?></span><b><?= $buyerStats['completed'] ?></b><small>Selesai</small></a>
            </div>
            <div class="account-section-head" style="margin:19px 0 11px"><div><h2 style="font-size:13px">Pesanan Terbaru</h2></div><span class="account-text-link"><?= number_format($buyerStats['orders'],0,',','.') ?> total pesanan</span></div>
            <?php if ($recentOrders): ?><div class="account-list">
                <?php foreach ($recentOrders as $order): ?>
                <a class="account-list-row" href="/medan_umkm_connect/buyer-orders.php">
                    <span class="account-list-thumb"><?= account_hero_icon('receipt') ?></span>
                    <span class="account-list-copy"><b><?= e($order['order_number']) ?></b><small><?= date('d M Y',strtotime($order['created_at'])) ?> · <?= e(ucfirst($order['payment_status'])) ?></small></span>
                    <span class="account-list-value"><?= rupiah($order['total_amount']) ?><br><small><?= e(ucfirst($order['status'])) ?></small></span>
                </a>
                <?php endforeach; ?>
            </div><?php else: ?><div class="account-empty">Belum ada pesanan. Yuk, jelajahi produk UMKM lokal Medan.</div><?php endif; ?>
        </section>

        <section class="account-section">
            <div class="account-section-head"><div><h2>Toko & Produk Favorit</h2><p>Produk yang kamu simpan untuk dilihat kembali.</p></div><a class="account-text-link" href="/medan_umkm_connect/catalog.php">Jelajahi katalog →</a></div>
            <?php if ($favoriteProducts): ?><div class="account-list">
                <?php foreach ($favoriteProducts as $favorite): ?>
                <a class="account-list-row" href="/medan_umkm_connect/product-detail.php?id=<?= (int)$favorite['id'] ?>">
                    <span class="account-list-thumb"><?php if (!empty($favorite['image'])): ?><img src="/medan_umkm_connect/uploads/<?= e($favorite['image']) ?>" alt=""><?php else: ?>♡<?php endif; ?></span>
                    <span class="account-list-copy"><b><?= e($favorite['name']) ?></b><small><?= e($favorite['business_name']) ?></small></span>
                    <span class="account-list-value"><?= rupiah($favorite['price']) ?></span>
                </a>
                <?php endforeach; ?>
            </div><?php else: ?><div class="account-empty">Belum ada produk favorit. Simpan produk yang kamu sukai dari katalog.</div><?php endif; ?>
        </section>

        <section class="account-section">
            <div class="account-section-head"><div><h2>Voucher & Promo Khusus</h2><p>Lihat voucher yang sudah kamu klaim.</p></div><a class="account-text-link" href="/medan_umkm_connect/vouchers.php">Lihat semua →</a></div>
            <?php if (!$hasVoucherTables): ?><div class="account-empty">Fitur voucher akan tampil setelah migrasi voucher dijalankan oleh administrator.</div>
            <?php elseif ($claimedVouchers): ?><div class="account-list">
                <?php foreach ($claimedVouchers as $voucher): ?>
                <div class="account-list-row"><span class="account-list-thumb"><?= account_hero_icon('ticket') ?></span><span class="account-list-copy"><b><?= e($voucher['title']) ?></b><small>Kode: <?= e($voucher['code']) ?> · Berlaku s.d. <?= date('d M Y',strtotime($voucher['ends_at'])) ?></small></span><span class="account-status-pill"><?= e(ucfirst($voucher['status'])) ?></span></div>
                <?php endforeach; ?>
            </div><?php else: ?><div class="account-empty">Belum ada voucher yang diklaim. Temukan promo menarik untuk belanja produk lokal.</div><?php endif; ?>
            <div class="account-promo-banner" style="margin-top:14px"><div><h3>Belanja Produk Lokal Medan</h3><p>Dukung pelaku UMKM dan temukan produk khas dari berbagai wilayah Kota Medan.</p></div><a href="/medan_umkm_connect/catalog.php">Mulai Belanja →</a></div>
        </section>
    </div>
    <?php endif; ?>
</main>

<?php require __DIR__ . '/../includes/footer.php'; ?>

