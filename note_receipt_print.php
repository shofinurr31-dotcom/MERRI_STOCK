<?php
require_once 'config/database.php';
require_once 'includes/auth.php';
require_role('owner');
$id = (int)($_GET['id'] ?? 0);
if ($id < 1) { http_response_code(400); exit('Kwitansi tidak valid.'); }
$stmt = $pdo->prepare('SELECT pay.*, cn.note_number, cn.client_name, cn.project_name, u.username AS creator FROM client_note_payments pay JOIN client_notes cn ON cn.id=pay.client_note_id LEFT JOIN users u ON u.id=pay.created_by WHERE pay.id=?');
$stmt->execute([$id]);
$payment = $stmt->fetch();
if (!$payment) { http_response_code(404); exit('Kwitansi tidak ditemukan.'); }
function receipt_words(int $n): string {
    $a=['','satu','dua','tiga','empat','lima','enam','tujuh','delapan','sembilan','sepuluh','sebelas'];
    if ($n < 12) return $a[$n];
    if ($n < 20) return receipt_words($n-10).' belas';
    if ($n < 100) return receipt_words((int)floor($n/10)).' puluh '.receipt_words($n%10);
    if ($n < 200) return 'seratus '.receipt_words($n-100);
    if ($n < 1000) return receipt_words((int)floor($n/100)).' ratus '.receipt_words($n%100);
    if ($n < 2000) return 'seribu '.receipt_words($n-1000);
    if ($n < 1000000) return receipt_words((int)floor($n/1000)).' ribu '.receipt_words($n%1000);
    if ($n < 1000000000) return receipt_words((int)floor($n/1000000)).' juta '.receipt_words($n%1000000);
    if ($n < 1000000000000) return receipt_words((int)floor($n/1000000000)).' miliar '.receipt_words($n%1000000000);
    return 'jumlah terlalu besar';
}
function receipt_rupiah($n): string { return 'Rp ' . number_format((float)$n, 0, ',', '.'); }
$amount = (int)round((float)$payment['amount']);
?>
<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Kwitansi <?=e($payment['receipt_number'])?> - Merriena Jaya</title>
<style>
*{box-sizing:border-box}body{margin:0;padding:28px;background:#f3f6f8;color:#17364a;font:15px Arial,sans-serif}.paper{max-width:850px;margin:0 auto;background:#fff;border:1px solid #cbd8e0;padding:38px 44px;box-shadow:0 8px 28px rgba(12,50,74,.08)}.brand{display:flex;align-items:center;gap:18px;padding-bottom:18px;border-bottom:3px solid #0c324a}.brand img{width:100px;height:76px;object-fit:contain}.brand h1{font: bold 29px Georgia,serif;color:#0c324a;margin:0}.brand p{margin:6px 0 0;color:#9a6c2f;font-weight:bold;font-size:12px;letter-spacing:.6px}.heading{text-align:center;margin:26px 0 22px}.heading h2{font-size:24px;letter-spacing:2px;margin:0;color:#0c324a}.heading span{display:inline-block;margin-top:8px;color:#64798a}.receipt-no{font-weight:bold;color:#c11720}.amount-box{border:2px solid #0c324a;border-radius:8px;padding:18px 22px;margin:20px 0}.amount-box small{display:block;color:#64798a;margin-bottom:7px}.amount-box strong{font-size:28px;color:#0c324a}.details{width:100%;border-collapse:collapse;margin-top:14px}.details td{padding:11px 6px;vertical-align:top;border-bottom:1px solid #e3e9ed}.details td:first-child{width:190px;font-weight:bold;color:#34566b}.words{margin-top:22px;background:#f3f7f9;border-left:4px solid #c11720;padding:15px 18px;line-height:1.6}.sign{display:flex;justify-content:space-between;gap:30px;margin-top:64px;text-align:center}.sign div{width:220px}.sign .line{margin-top:82px;border-top:1px solid #526979;padding-top:8px}.actions{max-width:850px;margin:16px auto;display:flex;gap:10px}.actions a,.actions button{border:0;border-radius:7px;background:#0c324a;color:#fff;text-decoration:none;padding:11px 17px;font-weight:bold;cursor:pointer}.actions a.secondary{background:#fff;color:#0c324a;border:1px solid #cbd8e0}@media print{body{padding:0;background:#fff}.paper{max-width:none;border:0;box-shadow:none;padding:15mm}.actions{display:none}@page{size:A4;margin:12mm}}@media(max-width:600px){body{padding:8px}.paper{padding:20px}.brand img{width:70px;height:60px}.brand h1{font-size:21px}.details td:first-child{width:125px}.sign{gap:12px}.sign div{width:50%}}
</style></head><body>
<main class="paper"><header class="brand"><img src="assets/images/logo-mj.jpg" alt="Logo Merriena Jaya"><div><h1>MERRIENA JAYA</h1><p>SPESIALIS PAVING · KANSTEIN · BATACO · GRASS BLOCK</p></div></header>
<div class="heading"><h2>KWITANSI</h2><span>Nomor: <b class="receipt-no"><?=e($payment['receipt_number'])?></b></span></div>
<div class="amount-box"><small>Telah diterima uang sebesar</small><strong><?=e(receipt_rupiah($payment['amount']))?></strong></div>
<table class="details"><tr><td>Sudah diterima dari</td><td><?=e($payment['received_from'])?></td></tr><tr><td>Uang untuk pembayaran</td><td><?=e($payment['payment_purpose'])?></td></tr><tr><td>Nomor Nota</td><td><?=e($payment['note_number'])?></td></tr><tr><td>Proyek / Alamat</td><td><?=e($payment['project_name'] ?: '-')?></td></tr><tr><td>Tanggal Pembayaran</td><td><?=e(date('d/m/Y',strtotime($payment['payment_date'])))?></td></tr><tr><td>Metode Pembayaran</td><td><?=e($payment['payment_method'])?></td></tr><?php if (!empty($payment['payment_reference'])): ?><tr><td>Nomor Referensi</td><td><?=e($payment['payment_reference'])?></td></tr><?php endif; ?></table>
<div class="words"><b>Terbilang:</b> <?=e(ucwords(trim(receipt_words($amount))))?> Rupiah</div>
<?php if (!empty($payment['notes'])): ?><p><b>Catatan:</b> <?=nl2br(e($payment['notes']))?></p><?php endif; ?>
<div class="sign"><div>Merriena Jaya,<div class="line">Penerima Pembayaran</div></div><div>Klien,<div class="line"><?=e($payment['received_from'])?></div></div></div></main>
<div class="actions"><button onclick="window.print()">Cetak / Simpan PDF</button><a class="secondary" href="note_detail.php?id=<?= (int)$payment['client_note_id'] ?>">Kembali ke Detail Nota</a></div></body></html>
