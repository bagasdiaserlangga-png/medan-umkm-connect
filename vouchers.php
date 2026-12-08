
<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/functions.php';
if (session_status() === PHP_SESSION_NONE) session_start();
$user=current_user(); $userId=(int)($user['id']??0);
if (($user['role']??'')!=='buyer' || $userId<1) { set_flash('Masuk sebagai pembeli untuk mengklaim voucher.','error'); header('Location: /medan_umkm_connect/auth/login.php'); exit; }
if (empty($_SESSION['voucher_csrf'])) $_SESSION['voucher_csrf']=bin2hex(random_bytes(32));
$csrf=$_SESSION['voucher_csrf'];
if ($_SERVER['REQUEST_METHOD']==='POST') {
 if (!hash_equals($csrf,(string)($_POST['csrf_token']??''))) { set_flash('Sesi tidak valid.','error'); header('Location: vouchers.php'); exit; }
 try {
  $voucherId=(int)($_POST['voucher_id']??0); $pdo->beginTransaction();
  $q=$pdo->prepare("SELECT * FROM vouchers WHERE id=? AND status='active' AND starts_at<=NOW() AND ends_at>=NOW() FOR UPDATE"); $q->execute([$voucherId]); $v=$q->fetch(PDO::FETCH_ASSOC);
  if (!$v) throw new RuntimeException('Voucher tidak aktif atau masa berlakunya sudah lewat.');
  $q=$pdo->prepare("SELECT COUNT(*) FROM voucher_claims WHERE voucher_id=?"); $q->execute([$voucherId]);
  if ((int)$q->fetchColumn()>=(int)$v['quota']) throw new RuntimeException('Kuota klaim voucher sudah habis.');
  $q=$pdo->prepare("INSERT INTO voucher_claims(voucher_id,user_id,status) VALUES(?,?,'claimed')"); $q->execute([$voucherId,$userId]);
  $pdo->commit(); set_flash('Voucher berhasil diklaim. Gunakan kodenya saat checkout.','success');
 } catch(Throwable $e) { if($pdo->inTransaction())$pdo->rollBack(); set_flash($e instanceof PDOException?'Kamu sudah mengklaim voucher ini atau terjadi kendala database.':$e->getMessage(),'error'); }
 header('Location: vouchers.php'); exit;
}
$q=$pdo->prepare("SELECT v.*, (SELECT COUNT(*) FROM voucher_claims x WHERE x.voucher_id=v.id) claimed, vc.id claim_id, vc.status claim_status FROM vouchers v LEFT JOIN voucher_claims vc ON vc.voucher_id=v.id AND vc.user_id=? WHERE v.status='active' AND v.starts_at<=NOW() AND v.ends_at>=NOW() ORDER BY v.ends_at ASC"); $q->execute([$userId]); $vouchers=$q->fetchAll(PDO::FETCH_ASSOC);
$pageTitle='Voucher Saya'; require __DIR__ . '/includes/header.php';
?>
<style>
.voucher-page{width:min(1080px,calc(100% - 32px));margin:26px auto 105px;color:#20352c}
.voucher-hero{position:relative;overflow:hidden;padding:24px 26px;border-radius:20px;background:linear-gradient(115deg,#075c43,#087b58 60%,#299a78);color:#fff;box-shadow:0 10px 25px #087b5820}
.voucher-hero:after{content:"%";position:absolute;right:25px;top:-18px;color:#ffffff20;font:900 130px 'Plus Jakarta Sans',sans-serif;transform:rotate(12deg)}
.voucher-kicker{display:inline-flex;padding:6px 10px;border-radius:30px;background:#ffffff24;color:#fff;font-size:10px;font-weight:850;letter-spacing:.05em}
.voucher-hero h1{position:relative;z-index:1;margin:11px 0 6px;font:800 clamp(22px,3vw,30px) 'Plus Jakarta Sans',sans-serif}
.voucher-hero p{position:relative;z-index:1;max-width:620px;margin:0;color:#e4f5ec;font-size:12px;line-height:1.6}
.voucher-section-head{display:flex;justify-content:space-between;align-items:end;gap:12px;margin:22px 0 12px}
.voucher-section-head h2{font:800 17px 'Plus Jakarta Sans',sans-serif;margin:0}
.voucher-section-head p{font-size:11px;color:#819087;margin:4px 0 0}
.voucher-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
.voucher-card{position:relative;overflow:hidden;display:flex;flex-direction:column;gap:9px;padding:19px;border:1px solid #e4ede7;border-radius:17px;background:#fff;box-shadow:0 6px 18px #173b2a0a}
.voucher-card:before{content:"";position:absolute;left:0;top:0;bottom:0;width:5px;background:linear-gradient(#087b58,#80c9a5)}
.voucher-code{display:inline-flex;align-self:flex-start;padding:7px 11px;border:1px dashed #0c9168;border-radius:8px;background:#eaf8f0;color:#087b58;font-size:11px;font-weight:900;letter-spacing:1px}
.voucher-card h3{margin:2px 0 0;font:800 15px 'Plus Jakarta Sans',sans-serif;color:#20352c}
.voucher-card p{margin:0;color:#718078;font-size:11px;line-height:1.6}
.voucher-discount{display:flex;align-items:baseline;gap:6px;color:#087b58;font:900 24px 'Plus Jakarta Sans',sans-serif}
.voucher-meta{display:flex;flex-wrap:wrap;gap:7px;margin-top:2px;color:#6f7e75;font-size:10px}
.voucher-meta span{padding:6px 8px;border-radius:20px;background:#f1f6f2}
.voucher-card form{margin-top:auto;padding-top:7px}
.voucher-card button{width:100%;min-height:40px;border:0;border-radius:10px;background:#087b58;color:#fff;font:800 11px 'DM Sans',sans-serif;cursor:pointer;box-shadow:0 4px 12px #087b5820}
.voucher-card button:hover{background:#075c43}
.voucher-card button:disabled{background:#e9efeb;color:#718078;box-shadow:none;cursor:not-allowed}
.voucher-empty{grid-column:1/-1;padding:28px;border:1px dashed #d7e5dc;border-radius:16px;background:#fff;text-align:center;color:#718078;font-size:12px}
@media(max-width:650px){.voucher-page{width:calc(100% - 22px);margin:15px auto 100px}.voucher-hero{padding:19px 17px;border-radius:16px}.voucher-hero:after{right:6px;font-size:95px}.voucher-hero h1{font-size:21px}.voucher-hero p{font-size:10px;max-width:85%}.voucher-section-head h2{font-size:15px}.voucher-grid{grid-template-columns:1fr;gap:10px}.voucher-card{padding:16px}.voucher-card h3{font-size:14px}}
</style>
<main class="voucher-page"><header class="voucher-hero"><span class="voucher-kicker">✦ PROMO KHUSUS PEMBELI</span><h1>Voucher & Promo Hemat</h1><p>Temukan penawaran dari UMKM Kota Medan. Klaim voucher ke akunmu dan gunakan kode saat checkout sesuai syarat yang berlaku.</p></header><div class="voucher-section-head"><div><h2>Voucher tersedia</h2><p>Pilih voucher yang masih aktif dan punya kuota.</p></div></div><div class="voucher-grid">
<?php foreach($vouchers as $v): $remaining=max(0,(int)$v['quota']-(int)$v['claimed']); ?>
<article class="voucher-card"><span class="voucher-code">🎟 <?= e($v['code']) ?></span><div class="voucher-discount"><?= $v['discount_type']==='percentage'?e($v['discount_value']).'%':rupiah($v['discount_value']) ?></div><h3><?= e($v['title']) ?></h3><p>Potongan berlaku dengan minimum belanja <?= rupiah($v['minimum_order']) ?>.</p><div class="voucher-meta"><span>◉ Sisa kuota: <?= $remaining ?></span><span>◷ Sampai <?= e(date('d/m/Y H:i',strtotime($v['ends_at']))) ?></span></div>
<?php if($v['claim_id']): ?><button type="button" disabled><?= $v['claim_status']==='used'?'Sudah digunakan':'Sudah diklaim' ?></button><?php elseif($remaining>0): ?><form method="post"><input type="hidden" name="csrf_token" value="<?= e($csrf) ?>"><input type="hidden" name="voucher_id" value="<?= (int)$v['id'] ?>"><button type="submit">Klaim Voucher</button></form><?php else: ?><button disabled>Kuota Habis</button><?php endif; ?></article>
<?php endforeach; ?>
<?php if(!$vouchers): ?><div class="voucher-empty">Belum ada voucher aktif saat ini.</div><?php endif; ?></div></main>
<?php require __DIR__ . '/includes/footer.php'; ?>

