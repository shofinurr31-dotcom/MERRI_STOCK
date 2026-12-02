<?php
require_once 'config/database.php';
require_once 'includes/auth.php';
require_role('warehouse','owner');
$isOwner = in_array(role(), ['owner','superadmin'], true);
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if ($isOwner) { http_response_code(403); exit('Owner hanya dapat memantau.'); }
    verify_csrf();
    $id=(int)($_POST['report_id']??0);
    $action=$_POST['action']??'';
    $note=trim($_POST['verification_note']??'');
    try {
        if ($id<1 || !in_array($action,['accept','return'],true)) throw new RuntimeException('Aksi verifikasi tidak valid.');
        $pdo->beginTransaction();
        $q=$pdo->prepare("SELECT rp.*,fr.goods_request_id,fr.quantity AS finishing_quantity,gr.product_id,gr.status AS goods_status
            FROM finishing_reports rp
            JOIN finishing_requests fr ON fr.id=rp.finishing_request_id
            JOIN goods_requests gr ON gr.id=fr.goods_request_id
            WHERE rp.id=? FOR UPDATE");
        $q->execute([$id]); $r=$q->fetch();
        if (!$r || $r['status']!=='pending') throw new RuntimeException('Laporan tidak ditemukan atau sudah diverifikasi.');
        if ($action==='return') {
            $pdo->prepare("UPDATE finishing_reports SET status='returned',verified_by=?,verification_note=?,verified_at=NOW() WHERE id=?")
                ->execute([$_SESSION['user_id'],$note,$id]);
            $pdo->prepare("UPDATE finishing_requests SET status='returned' WHERE id=?")->execute([$r['finishing_request_id']]);
            $message='Laporan finishing dikembalikan kepada Tim Produksi.';
        } else {
            $accepted=filter_var($_POST['accepted_quantity']??null,FILTER_VALIDATE_INT);
            if ($accepted===false || $accepted<1 || $accepted>(int)$r['good_quantity'] || $accepted !== (int)$r['finishing_quantity']) {
                throw new RuntimeException('Jumlah yang diterima harus sama dengan seluruh jumlah finishing yang diminta dan tidak melebihi hasil baik. Jika kurang, kembalikan laporan untuk tindak lanjut produksi.');
            }
            // Stok tetap tercatat sampai Surat Jalan diterbitkan.
            // Permintaan finishing berstatus in_progress sehingga dialokasikan
            // dan tidak tersedia untuk pesanan lain. Pengurangan fisik dilakukan
            // satu kali oleh modul Surat Jalan.
            $q=$pdo->prepare("SELECT quantity FROM stocks WHERE product_id=? FOR UPDATE");
            $q->execute([$r['product_id']]); $balance=$q->fetchColumn();
            if ($balance===false || (int)$balance<$accepted) {
                throw new RuntimeException('Stok produk polos tidak mencukupi untuk menyelesaikan finishing. Periksa stok fisik terlebih dahulu.');
            }
            $pdo->prepare("UPDATE finishing_reports SET status='accepted',verified_by=?,accepted_quantity=?,verification_note=?,verified_at=NOW() WHERE id=?")
                ->execute([$_SESSION['user_id'],$accepted,$note,$id]);
            $pdo->prepare("UPDATE finishing_requests SET status='verified' WHERE id=?")->execute([$r['finishing_request_id']]);
            $pdo->prepare("UPDATE goods_requests SET status='verified' WHERE id=?")->execute([$r['goods_request_id']]);
            $message='Laporan finishing diterima. Stok tetap dialokasikan sampai Gudang menerbitkan Surat Jalan.';
        }
        $pdo->commit(); flash($message);
    } catch(Throwable $e) {
        if($pdo->inTransaction()) $pdo->rollBack();
        flash(friendly_error_message($e),'error');
    }
    redirect('finishing_verification.php');
}
$rows=$pdo->query("SELECT rp.*,fr.quantity AS finishing_quantity,fr.status AS finishing_status,gr.id AS goods_request_id,
    gr.document_number,gr.product_id,p.code,p.name,p.unit,cni.head_color,cni.body_color,u.username
    FROM finishing_reports rp JOIN finishing_requests fr ON fr.id=rp.finishing_request_id
    JOIN goods_requests gr ON gr.id=fr.goods_request_id JOIN products p ON p.id=gr.product_id
    LEFT JOIN client_note_items cni ON cni.id=gr.client_note_item_id
    JOIN users u ON u.id=rp.created_by ORDER BY rp.id DESC")->fetchAll();
$page_title='Verifikasi Finishing'; require 'includes/header.php';
?>
<div class="page-title"><div><h1>Verifikasi Finishing</h1><p>Gudang memeriksa hasil pewarnaan sebelum pesanan dilanjutkan ke Surat Jalan.</p></div></div>
<section class="panel"><h2>Daftar Laporan Finishing</h2><div style="overflow-x:auto"><table>
<tr><th>Tanggal</th><th>Referensi</th><th>Produk</th><th>Warna</th><th>Jumlah diminta</th><th>Hasil baik/gagal</th><th>Status</th><th>Aksi verifikasi</th></tr>
<?php foreach($rows as $r): ?><tr>
<td><?=e($r['finishing_date'])?></td><td><?=e($r['document_number'] ?: 'SPB-'.$r['goods_request_id'])?></td>
<td><?=e($r['code'].' - '.$r['name'])?></td>
<td>Kepalaan: <?=e($r['head_color'] ?: '-')?><br>Full body: <?=e($r['body_color'] ?: '-')?></td>
<td><?= (int)$r['finishing_quantity'].' '.e($r['unit'])?></td>
<td><?= (int)$r['good_quantity']?> / <?= (int)$r['failed_quantity']?></td>
<td><?=e(ucfirst($r['status']))?></td><td>
<?php if(!$isOwner && $r['status']==='pending'): ?>
<form method="post" style="min-width:220px"><?php csrf_field(); ?><input type="hidden" name="report_id" value="<?=$r['id']?>">
<label>Jumlah diterima<input type="number" name="accepted_quantity" min="1" max="<?=$r['good_quantity']?>" value="<?=$r['good_quantity']?>" required></label>
<label>Catatan verifikasi<textarea name="verification_note" rows="2"></textarea></label>
<button class="btn primary small" name="action" value="accept">Terima</button>
<button class="btn danger small" name="action" value="return" onclick="return confirm('Kembalikan laporan finishing?')">Kembalikan</button></form>
<?php elseif($r['status']==='pending'): ?>Menunggu pemeriksaan Gudang
<?php else: ?><?=e($r['verification_note'] ?: '-')?><?php endif; ?>
</td></tr><?php endforeach; ?>
<?php if(!$rows): ?><tr><td colspan="8">Belum ada laporan finishing.</td></tr><?php endif; ?>
</table></div></section>
<?php require 'includes/footer.php'; ?>
