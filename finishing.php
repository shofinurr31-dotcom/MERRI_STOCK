<?php
require_once 'config/database.php';
require_once 'includes/auth.php';
require_role('production','owner');
$isOwner = in_array(role(), ['owner','superadmin'], true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($isOwner) { http_response_code(403); exit('Owner hanya dapat memantau finishing.'); }
    verify_csrf();
    $requestId = (int)($_POST['finishing_request_id'] ?? 0);
    $date = $_POST['finishing_date'] ?? date('Y-m-d');
    $good = filter_var($_POST['good_quantity'] ?? null, FILTER_VALIDATE_INT);
    $failed = filter_var($_POST['failed_quantity'] ?? null, FILTER_VALIDATE_INT);
    $notes = trim($_POST['notes'] ?? '');
    try {
        if ($requestId < 1 || $good === false || $failed === false || $good < 0 || $failed < 0) {
            throw new RuntimeException('Data laporan finishing tidak valid.');
        }
        $pdo->beginTransaction();
        $q = $pdo->prepare("SELECT fr.*, gr.quantity AS order_quantity
            FROM finishing_requests fr JOIN goods_requests gr ON gr.id=fr.goods_request_id
            WHERE fr.id=? FOR UPDATE");
        $q->execute([$requestId]);
        $req = $q->fetch();
        if (!$req || !in_array($req['status'], ['waiting','in_progress','returned'], true)) {
            throw new RuntimeException('Permintaan finishing tidak tersedia untuk dilaporkan.');
        }
        if ($good + $failed > (int)$req['quantity']) {
            throw new RuntimeException('Jumlah hasil baik dan gagal tidak boleh melebihi jumlah finishing.');
        }
        $q = $pdo->prepare("SELECT COUNT(*) FROM finishing_reports WHERE finishing_request_id=? AND status='pending'");
        $q->execute([$requestId]);
        if ((int)$q->fetchColumn() > 0) throw new RuntimeException('Laporan sebelumnya masih menunggu verifikasi Gudang.');
        $q = $pdo->prepare("INSERT INTO finishing_reports
            (finishing_request_id,finishing_date,good_quantity,failed_quantity,notes,status,created_by)
            VALUES (?,?,?,?,?,'pending',?)");
        $q->execute([$requestId,$date,$good,$failed,$notes,$_SESSION['user_id']]);
        $pdo->prepare("UPDATE finishing_requests SET status='pending_verification' WHERE id=?")->execute([$requestId]);
        $pdo->commit();
        flash('Laporan finishing berhasil dikirim ke Gudang untuk diverifikasi.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash(friendly_error_message($e),'error');
    }
    redirect('finishing.php');
}

$sql = "SELECT fr.*, gr.document_number, gr.quantity AS order_quantity,
        p.code,p.name,p.unit,cni.head_color,cni.body_color,
        (SELECT x.id FROM finishing_reports x WHERE x.finishing_request_id=fr.id ORDER BY x.id DESC LIMIT 1) AS latest_report_id,
        (SELECT x.status FROM finishing_reports x WHERE x.finishing_request_id=fr.id ORDER BY x.id DESC LIMIT 1) AS latest_report_status
    FROM finishing_requests fr
    JOIN goods_requests gr ON gr.id=fr.goods_request_id
    JOIN products p ON p.id=gr.product_id
    LEFT JOIN client_note_items cni ON cni.id=gr.client_note_item_id
    ORDER BY fr.id DESC";
$rows = $pdo->query($sql)->fetchAll();
$page_title='Finishing';
require 'includes/header.php';
?>
<div class="page-title"><div><h1>Finishing Produk</h1><p>Proses pewarnaan merupakan pekerjaan terpisah setelah produk polos tersedia.</p></div></div>
<section class="panel">
<h2>Daftar Pekerjaan Finishing</h2>
<div style="overflow-x:auto"><table>
<tr><th>Referensi</th><th>Produk</th><th>Jumlah</th><th>Warna Kepalaan</th><th>Warna Full Body</th><th>Status</th><th>Aksi</th></tr>
<?php foreach($rows as $r): ?>
<tr>
<td><?=e($r['document_number'] ?: 'SPB-'.$r['goods_request_id'])?></td>
<td><?=e($r['code'].' - '.$r['name'])?></td>
<td><?= (int)$r['quantity'].' '.e($r['unit']) ?></td>
<td><?=e($r['head_color'] ?: 'Tidak ada')?></td>
<td><?=e($r['body_color'] ?: 'Tidak ada')?></td>
<td><?=e(str_replace('_',' ',ucfirst($r['status'])))?></td>
<td>
<?php if(!$isOwner && in_array($r['status'],['waiting','in_progress','returned'],true)): ?>
<form method="post" style="min-width:220px">
<?php csrf_field(); ?><input type="hidden" name="finishing_request_id" value="<?=$r['id']?>">
<label>Tanggal finishing<input type="date" name="finishing_date" value="<?=date('Y-m-d')?>" required></label>
<label>Hasil baik<input type="number" name="good_quantity" min="0" max="<?=$r['quantity']?>" required></label>
<label>Hasil gagal<input type="number" name="failed_quantity" min="0" max="<?=$r['quantity']?>" value="0" required></label>
<label>Catatan<textarea name="notes" rows="2"></textarea></label>
<button class="btn primary small">Kirim Laporan Finishing</button>
</form>
<?php elseif($r['status']==='pending_verification'): ?>Menunggu verifikasi Gudang
<?php else: ?><?=e($r['latest_report_status'] ?: 'Monitoring')?><?php endif; ?>
</td></tr>
<?php endforeach; ?>
<?php if(!$rows): ?><tr><td colspan="7">Belum ada pekerjaan finishing. Pekerjaan muncul dari permintaan barang yang membutuhkan warna.</td></tr><?php endif; ?>
</table></div></section>
<?php require 'includes/footer.php'; ?>
