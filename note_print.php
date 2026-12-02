<?php
require_once 'config/database.php';
require_once 'includes/auth.php';
require_role('owner');

$id = (int)($_GET['id'] ?? 0);
if ($id < 1) { http_response_code(400); exit('Nota tidak valid.'); }

$stmt = $pdo->prepare("SELECT * FROM client_notes WHERE id=?");
$stmt->execute([$id]);
$note = $stmt->fetch();
if (!$note) { http_response_code(404); exit('Nota tidak ditemukan.'); }

$stmt = $pdo->prepare(
    "SELECT i.*, p.code, p.name, p.product_type, p.unit, p.concrete_grade
     FROM client_note_items i
     JOIN products p ON p.id=i.product_id
     WHERE i.client_note_id=? ORDER BY i.id"
);
$stmt->execute([$id]);
$items = $stmt->fetchAll();

function note_terbilang(int $n): string {
    $a = ['', 'satu', 'dua', 'tiga', 'empat', 'lima', 'enam', 'tujuh', 'delapan', 'sembilan', 'sepuluh', 'sebelas'];
    if ($n < 12) return $a[$n];
    if ($n < 20) return note_terbilang($n - 10) . ' belas';
    if ($n < 100) return note_terbilang((int)floor($n / 10)) . ' puluh ' . note_terbilang($n % 10);
    if ($n < 200) return 'seratus ' . note_terbilang($n - 100);
    if ($n < 1000) return note_terbilang((int)floor($n / 100)) . ' ratus ' . note_terbilang($n % 100);
    if ($n < 2000) return 'seribu ' . note_terbilang($n - 1000);
    if ($n < 1000000) return note_terbilang((int)floor($n / 1000)) . ' ribu ' . note_terbilang($n % 1000);
    if ($n < 1000000000) return note_terbilang((int)floor($n / 1000000)) . ' juta ' . note_terbilang($n % 1000000);
    if ($n < 1000000000000) return note_terbilang((int)floor($n / 1000000000)) . ' miliar ' . note_terbilang($n % 1000000000);
    return 'jumlah terlalu besar';
}
function note_money($n): string { return 'Rp ' . number_format((float)$n, 0, ',', '.'); }

$total = 0;
foreach ($items as $item) $total += (float)$item['line_total'];
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Nota <?= e($note['note_number']) ?> - Merriena Jaya</title>
<style>
*{box-sizing:border-box}body{font:14px Arial,sans-serif;color:#172b36;background:#fff;margin:0;padding:28px}
.sheet{max-width:980px;margin:0 auto;border:1px solid #cbd7df;padding:28px 32px}
.brand{display:flex;align-items:center;gap:18px;border-bottom:2px solid #123d55;padding-bottom:16px}
.brand img{width:110px;height:85px;object-fit:contain}.brand h1{margin:0;color:#123d55;font-family:Georgia,serif;font-size:27px}.brand p{margin:5px 0 0;color:#9a773e;font-weight:bold;font-size:11px;letter-spacing:.5px}
h2{text-align:center;margin:20px 0;color:#123d55;font-size:20px;letter-spacing:1px}
.info{display:grid;grid-template-columns:1fr 1fr;gap:8px 24px;margin:18px 0 24px}.info div{display:grid;grid-template-columns:150px 1fr;gap:8px}.info strong{font-weight:600}.info span{overflow-wrap:anywhere}
table{width:100%;border-collapse:collapse;margin-top:12px}th,td{border:1px solid #bfcbd2;padding:10px 9px;text-align:left;vertical-align:top}th{background:#edf3f6;color:#123d55}td.num,th.num{text-align:right;white-space:nowrap}.sub{display:block;color:#5e6d75;font-size:12px;margin-top:4px}.total{margin:18px 0 8px auto;width:min(420px,100%);font-size:16px}.total div{display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px solid #d8e1e6}.words{margin-top:18px;padding:12px;background:#f5f8f9;border-radius:6px}.foot{display:flex;justify-content:space-between;margin-top:55px;text-align:center}.foot div{width:220px}.actions{max-width:980px;margin:14px auto;display:flex;gap:10px}.actions button,.actions a{border:0;border-radius:6px;padding:10px 16px;background:#123d55;color:white;text-decoration:none;cursor:pointer}
@media print{body{padding:0}.sheet{border:0;max-width:none;padding:12mm}.actions{display:none}@page{size:A4;margin:10mm}}
@media(max-width:650px){body{padding:8px}.sheet{padding:14px}.info{grid-template-columns:1fr}.info div{grid-template-columns:120px 1fr}.brand img{width:78px;height:65px}.brand h1{font-size:20px}table{font-size:12px}th,td{padding:6px}}
</style>
</head>
<body>
<div class="sheet">
    <div class="brand">
        <img src="assets/images/logo-mj.jpg" alt="Logo Merriena Jaya">
        <div><h1>MERRIENA JAYA</h1><p>SPESIALIS PAVING · KANSTEIN · BATACO · GRASS BLOCK</p></div>
    </div>
    <h2>NOTA PESANAN</h2>
    <div class="info">
        <div><strong>Nomor Nota</strong><span><?=e($note['note_number'])?></span></div>
        <div><strong>Tanggal</strong><span><?=e(date('d/m/Y', strtotime($note['note_date'])))?></span></div>
        <div><strong>Sudah diterima dari</strong><span><?=e($note['client_name'])?></span></div>
        <div><strong>Proyek / Alamat</strong><span><?=e($note['project_name'] ?: '-')?></span></div>
    </div>
    <strong>Untuk pembayaran:</strong>
    <table>
        <thead><tr><th>Produk / Mutu / Warna</th><th class="num">Jumlah PCS</th><th class="num">Konversi</th><th class="num">Harga Asli/PCS</th><th class="num">Harga Nego/PCS</th><th class="num">Harga per M¹/M²</th><th class="num">Jumlah</th></tr></thead>
        <tbody>
        <?php foreach ($items as $item):
            $isKanstein = ($item['product_type'] ?? '') === 'Kanstein';
            $unitLabel = $isKanstein ? 'M¹' : 'M²';
            $ratio = (float)($item['pcs_per_unit'] ?? 0);
            $area = $ratio > 0 ? (int)$item['quantity'] / $ratio : 0;
            $colorText = trim(($item['head_color'] ? 'Kepalaan: '.$item['head_color'] : '') . ($item['body_color'] ? ' | Full body: '.$item['body_color'] : ''));
        ?>
        <tr>
            <td><strong><?=e($item['code'].' - '.$item['name'])?></strong><span class="sub">Mutu <?=e($item['concrete_grade'] ?? '')?><?= $colorText ? ' · '.e($colorText) : '' ?><?= (float)$item['color_extra_per_piece'] > 0 ? ' · Tambahan warna '.e(note_money($item['color_extra_per_piece'])).'/PCS' : '' ?></span></td>
            <td class="num"><?=number_format((int)$item['quantity'],0,',','.')?> PCS</td>
            <td class="num"><?=number_format($area,2,',','.')?> <?=e($unitLabel)?></td>
            <td class="num"><?=note_money($item['price_per_piece'])?></td>
            <td class="num"><?= $item['negotiated_price_per_piece'] === null ? '-' : note_money($item['negotiated_price_per_piece']) ?></td>
            <td class="num"><?=note_money($item['price_per_unit'])?></td>
            <td class="num"><?=note_money($item['line_total'])?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <div class="total">
        <div><strong>Total Pesanan</strong><strong><?=note_money($total)?></strong></div>
    </div>
    <div class="words"><strong>Uang sejumlah:</strong> <?=e(ucwords(trim(note_terbilang((int)round($total)))) )?> Rupiah</div>
    <?php if (!empty($note['owner_notes'])): ?><p><strong>Keterangan:</strong> <?=nl2br(e($note['owner_notes']))?></p><?php endif; ?>
    <div class="foot"><div>Klien,<br><br><br><br>(__________________)</div><div>Merriena Jaya,<br><br><br><br>(__________________)</div></div>
</div>
<div class="actions"><button onclick="window.print()">Cetak / Simpan PDF</button><a href="note_export_excel.php?id=<?=$id?>">Unduh Excel Nota</a><a href="note_detail.php?id=<?=$id?>">Kembali ke Detail Nota</a></div>
</body></html>
