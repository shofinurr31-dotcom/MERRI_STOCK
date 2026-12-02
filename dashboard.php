<?php
require_once 'config/database.php';
require_once 'includes/auth.php';
require_once 'includes/failed_stock_helpers.php';
require_login();
sync_client_note_requests($pdo);
$r = role();
$isOwner = in_array($r, ['owner', 'superadmin'], true);
$page_title = 'Dashboard';

$pendingInspectionCount = 0;
if ($isOwner) {
    ensure_stock_inspection_schema($pdo);
    $pendingInspectionCount = (int)$pdo->query("SELECT COUNT(*) FROM stock_inspections WHERE status = 'pending'")->fetchColumn();
    $stats = [
        'Nota menunggu dikirim' => (int)$pdo->query("SELECT COUNT(*) FROM client_notes WHERE status IN ('draft','ocr_received','reviewed','verified')")->fetchColumn(),
        'Nota dikirim' => (int)$pdo->query("SELECT COUNT(*) FROM client_notes WHERE status IN ('sent','received')")->fetchColumn(),
        'Produk aktif' => (int)$pdo->query("SELECT COUNT(*) FROM products WHERE is_active=1")->fetchColumn(),
        'Laporan produksi pending' => (int)$pdo->query("SELECT COUNT(*) FROM production_reports WHERE status='pending'")->fetchColumn(),
        'Laporan finishing pending' => (int)$pdo->query("SELECT COUNT(*) FROM finishing_reports WHERE status='pending'")->fetchColumn(),
        'Pemeriksaan fisik belum diperiksa' => $pendingInspectionCount,
        'Stok total' => (int)$pdo->query("SELECT COALESCE(SUM(quantity),0) FROM stocks")->fetchColumn(),
        'Surat Jalan draft' => (int)$pdo->query("SELECT COUNT(*) FROM delivery_notes WHERE status='draft'")->fetchColumn()
    ];
}
elseif($r==='production'){$s=$pdo->prepare("SELECT COUNT(*) FROM production_reports WHERE created_by=?");$s->execute([$_SESSION['user_id']]);$stats=['Laporan saya'=>(int)$s->fetchColumn(),'Menunggu pemeriksaan'=>(int)$pdo->query("SELECT COUNT(*) FROM production_reports WHERE status='pending' AND created_by=".(int)$_SESSION['user_id'])->fetchColumn(),'Perlu diperbaiki'=>(int)$pdo->query("SELECT COUNT(*) FROM production_reports WHERE status='returned' AND created_by=".(int)$_SESSION['user_id'])->fetchColumn(),'Finishing menunggu laporan'=>(int)$pdo->query("SELECT COUNT(*) FROM finishing_requests WHERE status IN ('waiting','in_progress','returned')")->fetchColumn(),'Permintaan terbuka'=>(int)$pdo->query("SELECT COUNT(*) FROM production_requests WHERE status IN ('open','in_progress','partial')")->fetchColumn()];}
else{$stats=['Permintaan menunggu persetujuan'=>(int)$pdo->query("SELECT COUNT(*) FROM goods_requests WHERE status='draft'")->fetchColumn(),'Kebutuhan produksi aktif'=>(int)$pdo->query("SELECT COUNT(*) FROM production_requests WHERE status IN ('open','in_progress','partial')")->fetchColumn(),'Laporan produksi pending'=>(int)$pdo->query("SELECT COUNT(*) FROM production_reports WHERE status='pending'")->fetchColumn(),'Laporan finishing pending'=>(int)$pdo->query("SELECT COUNT(*) FROM finishing_reports WHERE status='pending'")->fetchColumn(),'Total stok'=>(int)$pdo->query("SELECT COALESCE(SUM(quantity),0) FROM stocks")->fetchColumn(),'Pesanan belum selesai'=>(int)$pdo->query("SELECT COUNT(*) FROM goods_requests WHERE status IN ('verified','waiting','in_progress','partial')")->fetchColumn()];}
// Shared read-only dashboard, with role-specific actions and activity visibility.
$activities = [];
$uid = (int)$_SESSION['user_id'];
if ($isOwner) {
    $activeProduction = (int)$pdo->query("SELECT COUNT(*) FROM production_requests WHERE status IN ('open','in_progress','partial')")->fetchColumn();
    $cards = [
        ['Total stok',$stats['Stok total'],'PCS','Persediaan gudang','stock.php','stock'],
        ['Nota aktif',$stats['Nota menunggu dikirim']+$stats['Nota dikirim'],'','Nota belum selesai','notes.php?history=1','note'],
        ['Produksi berjalan',$activeProduction,'','Permintaan produksi aktif','production_requests.php','production'],
        ['Menunggu verifikasi',$pendingInspectionCount,'','Pemeriksaan fisik oleh Owner','stock_inspections.php','alert']
    ];
    $secondary = ['Produk aktif'=>$stats['Produk aktif'],'Produksi menunggu Gudang'=>$stats['Laporan produksi pending'],'Finishing menunggu Gudang'=>$stats['Laporan finishing pending'],'Surat jalan draft'=>$stats['Surat Jalan draft']];
} elseif ($r === 'production') {
    $cards = [
        ['Permintaan terbuka',$stats['Permintaan terbuka'],'','Permintaan produksi aktif','production_requests.php','stock'],
        ['Laporan saya',$stats['Laporan saya'],'','Riwayat laporan produksi','production.php','note'],
        ['Finishing aktif',$stats['Finishing menunggu laporan'],'','Finishing menunggu laporan','finishing.php','production'],
        ['Perlu diperbaiki',$stats['Perlu diperbaiki'],'','Laporan dikembalikan','production.php','alert']
    ];
    $secondary = ['Menunggu pemeriksaan'=>$stats['Menunggu pemeriksaan']];
} else {
    $cards = [
        ['Total stok',$stats['Total stok'],'PCS','Persediaan gudang','stock.php','stock'],
        ['Permintaan barang',$stats['Permintaan menunggu persetujuan'],'','Menunggu pemeriksaan Gudang','requests.php','note'],
        ['Verifikasi produksi',$stats['Laporan produksi pending'],'','Laporan menunggu tindakan','verify_production.php','production'],
        ['Verifikasi finishing',$stats['Laporan finishing pending'],'','Laporan menunggu tindakan','finishing_verification.php','alert']
    ];
    $secondary = ['Kebutuhan produksi aktif'=>$stats['Kebutuhan produksi aktif'],'Pesanan belum selesai'=>$stats['Pesanan belum selesai']];
}
$productionFilter = $r === 'production' ? "WHERE r.created_by=$uid" : '';
$finishingFilter = $r === 'production' ? "WHERE created_by=$uid" : '';
$sources = [
    ['Laporan produksi masuk', $r === 'warehouse' ? 'verify_production.php' : 'production.php', 'production', "SELECT r.id, r.created_at AS event_time, CONCAT(p.name, ' · ', r.good_quantity, ' PCS baik') AS detail FROM production_reports r JOIN products p ON p.id=r.product_id $productionFilter ORDER BY r.created_at DESC, r.id DESC LIMIT 8"],
    ['Laporan finishing masuk', $r === 'production' ? 'finishing.php' : 'finishing_verification.php', 'production', "SELECT id, created_at AS event_time, CONCAT('Laporan #', id, ' · ', good_quantity, ' PCS baik') AS detail FROM finishing_reports $finishingFilter ORDER BY created_at DESC, id DESC LIMIT 8"]
];
if ($isOwner || $r === 'warehouse') {
    $sources[] = ['Pemeriksaan fisik stok','stock_inspections.php','stock',"SELECT r.id, r.created_at AS event_time, p.name AS detail FROM stock_inspections r JOIN products p ON p.id=r.product_id ORDER BY r.created_at DESC, r.id DESC LIMIT 8"];
    $sources[] = ['Surat jalan diterbitkan','deliveries.php','note',"SELECT id, COALESCE(issued_at,created_at) AS event_time, number AS detail FROM delivery_notes WHERE status='issued' ORDER BY event_time DESC, id DESC LIMIT 8"];
}
if ($isOwner) $sources[] = ['Nota pesanan dibuat','notes.php?history=1','note',"SELECT id, created_at AS event_time, CONCAT(note_number, ' · ', client_name) AS detail FROM client_notes ORDER BY created_at DESC, id DESC LIMIT 8"];
$activityPartial = false;
foreach ($sources as [$label,$url,$type,$sql]) {
    try {
        foreach ($pdo->query($sql)->fetchAll() as $event) $activities[] = $event + ['label'=>$label,'url'=>$url,'type'=>$type];
    } catch (PDOException $ex) { $activityPartial = true; error_log('Dashboard activity: '.$ex->getMessage()); }
}
usort($activities, static function($a,$b){return strcmp($b['event_time'],$a['event_time']) ?: strcmp($a['type'],$b['type']) ?: ($b['id'] <=> $a['id']);});
$activities = array_slice($activities,0,8);
$page_title='Dashboard';require 'includes/header.php';?>
<div class="dashboard page-title"><div><h1><?= $isOwner?'Dashboard Owner':($r==='production'?'Dashboard Produksi':'Dashboard Gudang') ?></h1><p><?= $isOwner?'Monitoring seluruh proses perusahaan.':($r==='production'?'Tindak lanjuti permintaan dan laporan hasil produksi.':'Penerimaan nota, pemeriksaan stok, dan pengiriman.')?></p></div></div>
<div class="mj-overview-stats">
<?php foreach ($cards as [$label,$value,$unit,$detail,$href,$type]): ?>
<a class="mj-overview-stat" href="<?=e($href)?>"><div class="mj-stat-heading"><span class="mj-overview-icon mj-icon-<?=e($type)?>" aria-hidden="true"></span><span><?=e($label)?></span></div><strong><?=number_format($value,0,',','.')?> <small><?=e($unit)?></small></strong><span class="mj-stat-detail"><?=e($detail)?></span></a>
<?php endforeach; ?>
</div>
<div class="mj-secondary-stats"><?php foreach ($secondary as $label=>$value): ?><span><?=e($label)?> <b><?=number_format($value,0,',','.')?></b></span><?php endforeach; ?></div>
<?php if ($isOwner && $pendingInspectionCount > 0): ?>
<section class="inspection-dashboard-alert inspection-dashboard-alert--compact" role="status" aria-live="polite">
    <span class="inspection-dashboard-alert__dot" aria-hidden="true"></span>
    <div class="inspection-dashboard-alert__content">
        <strong><?= number_format($pendingInspectionCount) ?> laporan pemeriksaan fisik menunggu pemeriksaan</strong>
        <span>Periksa laporan yang dikirim Gudang.</span>
    </div>
    <a class="btn primary inspection-dashboard-alert__action" href="stock_inspections.php">Periksa</a>
</section>
<?php endif; ?>
<?php
// Ringkasan persediaan per produk: LEFT JOIN memastikan produk tanpa baris stok tetap terlihat sebagai 0.
$productStocks = $pdo->query(
    "SELECT p.code, p.name, p.image_path, p.size, p.concrete_grade, p.unit, p.pieces_per_m2, p.pieces_per_m1,
            COALESCE(s.quantity, 0) AS quantity
     FROM products p
     LEFT JOIN stocks s ON s.product_id = p.id
     WHERE p.is_active = 1
     ORDER BY p.name, p.code"
)->fetchAll();
?>
<div class="mj-overview-container"><div class="mj-overview-panels">
<section class="panel dashboard-stock-panel">
    <div class="mj-overview-panel-head"><div><h2>Ringkasan Stok Produk</h2><p>Persediaan aktual setiap produk aktif.</p></div><?php if ($r !== 'production'): ?><a href="stock.php">Lihat semua stok &rarr;</a><?php endif; ?></div>
    <div class="mj-stock-table-wrap">
    <table>
        <thead>
            <tr>
                
                <th>Nama Produk</th>
                <th>Ukuran</th>
                
                <th>Stok Tersedia (PCS)</th>
                <th>Estimasi</th>
                <th>Status</th>
            </tr>
        </thead>
        <tbody>
        <?php if (!$productStocks): ?>
            <tr><td colspan="5" class="mj-stock-empty">Belum ada produk aktif.</td></tr>
        <?php else: foreach ($productStocks as $product): ?>
            <tr>
                
                <td><div class="mj-product-cell"><?php if (!empty($product['image_path'])): ?><img src="<?=e($product['image_path'])?>" alt="" loading="lazy"><?php endif; ?><span><?=e($product['name'])?><small><?=e($product['code'])?></small></span></div></td>
                <td><?=e($product['size'] ?: '-')?><small class="mj-stock-grade"><?=e($product['concrete_grade'] ?: '-')?></small></td>
                
                <td><strong><?=number_format((int)$product['quantity'], 0, ',', '.')?> PCS</strong></td>
                <td class="mj-stock-estimate"><?php if ((float)$product['pieces_per_m2'] > 0): ?><span><?=format_decimal_compact((int)$product['quantity'] / (float)$product['pieces_per_m2'])?> m²</span><?php endif; ?><?php if ((float)$product['pieces_per_m1'] > 0): ?><span><?=format_decimal_compact((int)$product['quantity'] / (float)$product['pieces_per_m1'])?> m¹</span><?php endif; ?><?php if ((float)$product['pieces_per_m2'] <= 0 && (float)$product['pieces_per_m1'] <= 0): ?>–<?php endif; ?></td>
                <td><span class="dashboard-stock-status <?=((int)$product['quantity'] > 0) ? 'available' : 'empty'?>"><?=((int)$product['quantity'] > 0) ? 'Tersedia' : 'Habis'?></span></td>
            </tr>
        <?php endforeach; endif; ?>
        </tbody>
    </table>
    </div>
</section>
<section class="panel mj-activity-panel"><div class="mj-overview-panel-head"><div><h2>Aktivitas Terbaru</h2><p>Riwayat laporan dan transaksi.</p></div></div>
<?php if ($activityPartial): ?><p class="mj-activity-notice">Sebagian riwayat belum dapat dimuat.</p><?php endif; ?>
<?php if (!$activities): ?><div class="mj-activity-empty">Belum ada aktivitas tercatat.</div><?php else: ?><div class="mj-activity-list">
<?php foreach ($activities as $event): ?><a class="mj-activity-item" href="<?=e($event['url'])?>"><span class="mj-overview-icon mj-icon-<?=e($event['type'])?>" aria-hidden="true"></span><div><strong><?=e($event['label'])?></strong><span><?=e($event['detail'])?></span><time datetime="<?=e($event['event_time'])?>"><?=e(date('d/m/Y H:i',strtotime($event['event_time'])))?></time></div></a><?php endforeach; ?>
</div><?php endif; ?></section></div></div>
<?php require 'includes/footer.php';?>
