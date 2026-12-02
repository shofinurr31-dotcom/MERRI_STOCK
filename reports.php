<?php
require_once 'config/database.php';
require_once 'includes/auth.php';
require_once 'includes/failed_stock_helpers.php';
require_role('owner');
ensure_failed_stock_schema($pdo);

$from = trim($_GET['from'] ?? '');
$to = trim($_GET['to'] ?? '');
$export = trim($_GET['export'] ?? '');
$datePattern = '/^\d{4}-\d{2}-\d{2}$/';
$filterValid = (!$from || preg_match($datePattern, $from)) &&
               (!$to || preg_match($datePattern, $to)) &&
               (!$from || !$to || $from <= $to);

if (!$filterValid) {
    flash('Rentang tanggal tidak valid. Silakan periksa kembali tanggal awal dan akhirnya.', 'error');
    redirect('reports.php');
}

function report_date_clause(string $column, string $from, string $to, array &$params): string {
    $parts = [];
    if ($from !== '') { $parts[] = "$column >= ?"; $params[] = $from; }
    if ($to !== '') { $parts[] = "$column <= ?"; $params[] = $to; }
    return $parts ? ' WHERE ' . implode(' AND ', $parts) : '';
}

function report_csv(string $filename, array $headers, array $rows): void {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');
    $out = fopen('php://output', 'w');
    // BOM agar karakter Indonesia terbaca benar di Microsoft Excel.
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $headers, ';');
    foreach ($rows as $row) {
        $safe = [];
        foreach ($row as $value) {
            $value = (string)($value ?? '-');
            // Mencegah formula CSV dijalankan saat file dibuka di spreadsheet.
            if ($value !== '' && preg_match('/^[=+\-@\t\r]/', $value)) $value = "'" . $value;
            $safe[] = $value;
        }
        fputcsv($out, $safe, ';');
    }
    fclose($out);
    exit;
}

function report_status(string $status): string {
    $labels = [
        'draft' => 'Draf', 'ocr_received' => 'Nota diterima',
        'reviewed' => 'Sedang diperiksa', 'verified' => 'Terverifikasi',
        'sent' => 'Dikirim', 'received' => 'Sudah diterima',
        'completed' => 'Selesai', 'cancelled' => 'Dibatalkan',
        'pending' => 'Menunggu pemeriksaan', 'returned' => 'Perlu diperbaiki',
        'accepted' => 'Disetujui', 'issued' => 'Diterbitkan',
        'not_sent' => 'Belum dikirim', 'failed' => 'Gagal dibaca',
        'in_progress' => 'Sedang diproses', 'partial' => 'Terkirim sebagian',
        'fulfilled' => 'Terpenuhi', 'closed' => 'Selesai',
        'waiting' => 'Menunggu', 'open' => 'Belum diproses'
    ];
    return $labels[$status] ?? ucfirst(str_replace('_', ' ', $status));
}

$noteParams = [];
$noteWhere = report_date_clause('note_date', $from, $to, $noteParams);
$notesStmt = $pdo->prepare("SELECT note_number, client_name, note_date, due_date, status, ocr_status, created_at FROM client_notes $noteWhere ORDER BY note_date DESC, id DESC");
$notesStmt->execute($noteParams);
$notes = $notesStmt->fetchAll(PDO::FETCH_ASSOC);

$productionParams = [];
$productionWhere = report_date_clause('pr.production_date', $from, $to, $productionParams);
$productionStmt = $pdo->prepare("SELECT pr.*, p.code, p.name FROM production_reports pr JOIN products p ON p.id=pr.product_id $productionWhere ORDER BY pr.production_date DESC, pr.id DESC");
$productionStmt->execute($productionParams);
$productions = $productionStmt->fetchAll(PDO::FETCH_ASSOC);

$finishingParams = [];
$finishingWhere = report_date_clause('fr.finishing_date', $from, $to, $finishingParams);
$finishingStmt = $pdo->prepare("SELECT fr.*, p.code, p.name FROM finishing_reports fr JOIN finishing_requests fq ON fq.id=fr.finishing_request_id JOIN goods_requests gr ON gr.id=fq.goods_request_id JOIN products p ON p.id=gr.product_id $finishingWhere ORDER BY fr.finishing_date DESC, fr.id DESC");
$finishingStmt->execute($finishingParams);
$finishings = $finishingStmt->fetchAll(PDO::FETCH_ASSOC);

$stockParams = [];
$stockWhere = report_date_clause('sm.created_at', $from, $to, $stockParams);
$stockStmt = $pdo->prepare("SELECT sm.*, p.code, p.name, p.unit, u.username,
        dn.number AS delivery_number, pr.production_date AS report_production_date
    FROM stock_movements sm
    JOIN products p ON p.id=sm.product_id
    LEFT JOIN users u ON u.id=sm.created_by
    LEFT JOIN delivery_notes dn ON sm.reference=CONCAT('SJ-',dn.id)
    LEFT JOIN production_reports pr ON sm.reference=CONCAT('PROD-',pr.id)
    $stockWhere ORDER BY sm.created_at DESC, sm.id DESC");
$stockStmt->execute($stockParams);
$movements = $stockStmt->fetchAll(PDO::FETCH_ASSOC);

$deliveryParams = [];
$deliveryWhere = report_date_clause('d.delivery_date', $from, $to, $deliveryParams);
$deliveryStmt = $pdo->prepare("SELECT d.*, p.code, p.name, gr.document_number
    FROM delivery_notes d JOIN products p ON p.id=d.product_id
    JOIN goods_requests gr ON gr.id=d.goods_request_id
    $deliveryWhere ORDER BY d.delivery_date DESC, d.id DESC");
$deliveryStmt->execute($deliveryParams);
$deliveries = $deliveryStmt->fetchAll(PDO::FETCH_ASSOC);

$failedStockNow = $pdo->query(
    "SELECT p.id, p.code, p.name, p.unit, COALESCE(fs.quantity, 0) AS quantity
     FROM products p
     INNER JOIN failed_stocks fs ON fs.product_id = p.id
     WHERE fs.quantity > 0 OR EXISTS (SELECT 1 FROM failed_stock_movements fm WHERE fm.product_id=p.id AND fm.voided_at IS NULL)
     ORDER BY p.name"
)->fetchAll(PDO::FETCH_ASSOC);
$totalFailedAvailable = array_sum(array_map(static fn($r) => (int)$r['quantity'], $failedStockNow));

$failedMovementParams = [];
$failedMovementWhere = report_date_clause('fm.created_at', $from, $to, $failedMovementParams);
$failedMovementStmt = $pdo->prepare(
    "SELECT fm.*, p.code, p.name, u.username
     FROM failed_stock_movements fm
     JOIN products p ON p.id = fm.product_id
     LEFT JOIN users u ON u.id = fm.created_by
     $failedMovementWhere
     ORDER BY fm.created_at DESC, fm.id DESC"
);
$failedMovementStmt->execute($failedMovementParams);
$failedMovements = $failedMovementStmt->fetchAll(PDO::FETCH_ASSOC);

$failedPeriodTotals = ['IN' => 0, 'SALE' => 0, 'DISPOSE' => 0];
foreach ($failedMovements as $movement) {
    if (isset($failedPeriodTotals[$movement['movement_type']])) {
        $failedPeriodTotals[$movement['movement_type']] += (int)$movement['quantity'];
    }
}

// Linimasa lintas proses: satu riwayat kronologis, bukan hanya per tahapan.
$allHistory = [];
$addHistory = static function($date, $process, $reference, $description, $status) use (&$allHistory) {
    $allHistory[] = ['date' => (string)$date, 'process' => $process, 'reference' => (string)$reference,
        'description' => (string)$description, 'status' => (string)$status];
};
foreach ($notes as $n) $addHistory($n['created_at'] ?: $n['note_date'], 'Nota', $n['note_number'], $n['client_name'], report_status($n['status']));
foreach ($productions as $r) $addHistory($r['production_date'], 'Produksi', $r['code'], $r['name'].' · baik: '.$r['good_quantity'].' PCS, gagal: '.$r['failed_quantity'].' PCS', report_status($r['status']));
foreach ($finishings as $r) $addHistory($r['finishing_date'], 'Finishing', $r['code'], $r['name'].' · baik: '.$r['good_quantity'].' PCS', report_status($r['status']));
foreach ($movements as $m) $addHistory($m['created_at'], 'Pergerakan stok', $m['reference'], $m['name'].' · '.$m['movement_type'].' '.$m['quantity'].' PCS', 'Tercatat');
foreach ($deliveries as $d) $addHistory($d['issued_at'] ?: $d['delivery_date'], 'Pengiriman', $d['number'], $d['name'].' · '.$d['quantity'].' PCS', report_status($d['status']));
foreach ($failedMovements as $m) $addHistory($m['created_at'], 'Barang gagal', $m['reference'], $m['name'].' · '.failed_movement_label($m['movement_type']).' '.$m['quantity'].' PCS', empty($m['voided_at']) ? 'Tercatat' : 'Dibatalkan');
usort($allHistory, static fn($a,$b) => strcmp($b['date'], $a['date']));
if ($export === 'all_history') {
    $rows = [];
    foreach ($allHistory as $h) $rows[] = [$h['date'], $h['process'], $h['reference'], $h['description'], $h['status']];
    report_csv('riwayat-keseluruhan-' . date('Ymd-His') . '.csv', ['Waktu','Proses','Referensi','Keterangan','Status'], $rows);
}

// Unduh setiap rekap sebagai CSV terpisah agar mudah dibuka dan diarsipkan.
if ($export === 'notes') {
    $rows = [];
    foreach ($notes as $n) $rows[] = [$n['note_number'], $n['client_name'], $n['note_date'], $n['due_date'], report_status($n['status']), report_status($n['ocr_status']), $n['created_at']];
    report_csv('riwayat-nota-' . date('Ymd-His') . '.csv', ['Nomor Nota','Nama Klien','Tanggal Nota','Jatuh Tempo','Status Nota','Status Pembacaan Nota','Waktu Dicatat'], $rows);
}
if ($export === 'productions') {
    $rows = [];
    foreach ($productions as $r) $rows[] = [$r['production_date'], $r['code'], $r['name'], $r['good_quantity'], $r['failed_quantity'], $r['accepted_quantity'], $r['accepted_failed_quantity'] ?? null, report_status($r['status']), $r['verification_note']];
    report_csv('laporan-produksi-' . date('Ymd-His') . '.csv', ['Tanggal Produksi','Kode Produk','Nama Produk','Hasil Baik Dilaporkan (PCS)','Hasil Gagal Dilaporkan (PCS)','Barang Baik Diterima Gudang (PCS)','Barang Gagal Diterima Gudang (PCS)','Status','Catatan Verifikasi'], $rows);
}
if ($export === 'finishings') {
    $rows = [];
    foreach ($finishings as $r) $rows[] = [$r['finishing_date'], $r['code'], $r['name'], $r['good_quantity'], $r['failed_quantity'], $r['accepted_quantity'], report_status($r['status']), $r['verification_note']];
    report_csv('laporan-finishing-' . date('Ymd-His') . '.csv', ['Tanggal Finishing','Kode Produk','Nama Produk','Hasil Baik (PCS)','Hasil Gagal (PCS)','Jumlah Disetujui (PCS)','Status','Catatan Verifikasi'], $rows);
}
if ($export === 'stocks') {
    $rows = [];
    foreach ($movements as $m) $rows[] = [$m['created_at'], $m['code'], $m['name'], $m['movement_type'] === 'OUT' ? 'Stok Keluar' : ($m['movement_type'] === 'OPENING' ? 'Stok Awal' : 'Stok Masuk'), $m['quantity'], $m['balance_after'], friendly_stock_reference($m), $m['note'], $m['username']];
    report_csv('riwayat-stok-' . date('Ymd-His') . '.csv', ['Waktu','Kode Produk','Nama Produk','Jenis Transaksi','Jumlah (PCS)','Stok Setelah Transaksi (PCS)','Keterangan Referensi','Catatan','Petugas'], $rows);
}
if ($export === 'current_stock') {
    $currentStockRows = $pdo->query("SELECT p.code, p.name, s.quantity, p.unit FROM stocks s JOIN products p ON p.id=s.product_id ORDER BY p.name")->fetchAll(PDO::FETCH_ASSOC);
    $rows = [];
    foreach ($currentStockRows as $r) $rows[] = [$r['code'], $r['name'], $r['quantity'], strtoupper($r['unit']), date('d/m/Y H:i')];
    report_csv('posisi-stok-terkini-' . date('Ymd-His') . '.csv', ['Kode Produk','Nama Produk','Stok Tersedia','Satuan','Waktu Ekspor'], $rows);
}
if ($export === 'deliveries') {
    $rows = [];
    foreach ($deliveries as $d) $rows[] = [$d['number'], $d['delivery_date'], $d['document_number'], $d['code'], $d['name'], $d['quantity'], $d['recipient'], report_status($d['status']), $d['issued_at']];
    report_csv('riwayat-surat-jalan-' . date('Ymd-His') . '.csv', ['Nomor Surat Jalan','Tanggal Pengiriman','Nomor Nota','Kode Produk','Nama Produk','Jumlah Dikirim (PCS)','Penerima','Status','Waktu Diterbitkan'], $rows);
}
if ($export === 'failed_stock') {
    $rows = [];
    foreach ($failedStockNow as $item) {
        $rows[] = [$item['code'], $item['name'], $item['quantity'], strtoupper($item['unit'])];
    }
    $rows[] = ['TOTAL', 'SELURUH JENIS PAVING', $totalFailedAvailable, 'PCS'];
    report_csv('rekap-stok-paving-gagal-' . date('Ymd-His') . '.csv', ['Kode Produk','Jenis Paving','Stok Barang Gagal Tersedia','Satuan'], $rows);
}
if ($export === 'failed_movements') {
    $rows = [];
    foreach ($failedMovements as $m) {
        $rows[] = [$m['created_at'], $m['code'], $m['name'], failed_movement_label($m['movement_type']), $m['quantity'], $m['balance_after'], $m['note'], $m['username']];
    }
    report_csv('riwayat-barang-gagal-' . date('Ymd-His') . '.csv', ['Waktu','Kode Produk','Jenis Paving','Aktivitas','Jumlah (PCS)','Sisa Barang Gagal (PCS)','Keterangan','Petugas'], $rows);
}

$stockParamsCurrent = [];
$stockDateWhere = report_date_clause('sm.created_at', $from, $to, $stockParamsCurrent);
$stockTotalsStmt = $pdo->prepare("SELECT COUNT(*) AS movements_count, COALESCE(SUM(CASE WHEN movement_type='IN' THEN quantity ELSE 0 END),0) AS total_in, COALESCE(SUM(CASE WHEN movement_type='OUT' THEN quantity ELSE 0 END),0) AS total_out FROM stock_movements sm $stockDateWhere");
$stockTotalsStmt->execute($stockParamsCurrent);
$stockTotals = $stockTotalsStmt->fetch(PDO::FETCH_ASSOC);
$stockNow = $pdo->query("SELECT s.quantity, p.name, p.unit FROM stocks s JOIN products p ON p.id=s.product_id ORDER BY p.name")->fetchAll(PDO::FETCH_ASSOC);
$totalStock = array_sum(array_map(static fn($r) => (int)$r['quantity'], $stockNow));
$totalProduction = array_sum(array_map(static fn($r) => (int)($r['accepted_quantity'] ?? 0), $productions));
$totalDelivered = array_sum(array_map(static fn($r) => (int)$r['quantity'], array_filter($deliveries, static fn($r) => $r['status'] === 'issued')));
$totalGoodProduction = array_sum(array_map(static fn($r) => (int)$r['good_quantity'], $productions));
$totalFailedReported = array_sum(array_map(static fn($r) => (int)$r['failed_quantity'], $productions));
$totalFailedAccepted = array_sum(array_map(static fn($r) => (int)($r['accepted_failed_quantity'] ?? 0), $productions));

$filterQuery = array_filter(['from' => $from, 'to' => $to], static fn($v) => $v !== '');
$exportUrl = static function(string $type) use ($filterQuery): string {
    return 'reports.php?' . http_build_query($filterQuery + ['export' => $type]);
};
$periodLabel = ($from || $to)
    ? (($from ? date('d/m/Y', strtotime($from)) : 'Awal data') . ' – ' . ($to ? date('d/m/Y', strtotime($to)) : 'Hari ini'))
    : 'Semua periode';

$page_title = 'Laporan & Rekapitulasi';
require 'includes/header.php';
?>
<div class="page-title">
    <div>
        <h1>Laporan &amp; Rekapitulasi</h1>
        <p>Ringkasan aktivitas nota, produksi, finishing, stok gudang, dan pengiriman. Semua data dapat diunduh untuk arsip dan pelaporan.</p>
    </div>
</div>

<section class="panel report-filter">
    <div class="report-section-heading">
        <div><h2>Periode laporan</h2><p>Pilih rentang tanggal untuk menyaring seluruh tabel dan file CSV di halaman ini.</p></div>
        <span class="report-period"><?= e($periodLabel) ?></span>
    </div>
    <form method="get" class="formgrid report-filter-grid">
        <label>Dari tanggal<input type="date" name="from" value="<?= e($from) ?>"></label>
        <label>Sampai tanggal<input type="date" name="to" value="<?= e($to) ?>"></label>
        <button type="submit" class="btn primary">Terapkan Periode</button>
        <a class="btn" href="reports.php">Tampilkan Semua Periode</a>
    </form>
</section>

<section class="stats report-stats">
    <article class="stat"><small>Total nota</small><strong><?= number_format(count($notes)) ?></strong><span>dokumen pada periode</span></article>
    <article class="stat"><small>Hasil produksi baik</small><strong><?= number_format($totalGoodProduction) ?></strong><span>PCS dilaporkan</span></article>
    <article class="stat"><small>Barang gagal dilaporkan</small><strong><?= number_format($totalFailedReported) ?></strong><span>PCS pada periode</span></article>
    <article class="stat"><small>Stok masuk</small><strong><?= number_format((int)$stockTotals['total_in']) ?></strong><span>PCS pada periode</span></article>
    <article class="stat"><small>Barang terkirim</small><strong><?= number_format($totalDelivered) ?></strong><span>PCS dari Surat Jalan terbit</span></article>
    <article class="stat"><small>Stok paving gagal tersedia</small><strong><?= number_format($totalFailedAvailable) ?></strong><span>PCS semua jenis, posisi saat ini</span></article>
</section>

<section class="panel report-panel">
    <div class="report-section-heading"><div><h2>Riwayat keseluruhan proses</h2><p>Gabungan aktivitas nota, produksi, finishing, stok, pengiriman, dan barang gagal berdasarkan tanggal.</p></div><a class="btn primary report-download" href="<?= e($exportUrl('all_history')) ?>">Unduh CSV Keseluruhan</a></div>
    <div class="table-wrap"><table><thead><tr><th>Waktu</th><th>Proses</th><th>Referensi</th><th>Keterangan</th><th>Status</th></tr></thead><tbody>
    <?php if (!$allHistory): ?><tr><td colspan="5">Belum ada aktivitas pada periode yang dipilih.</td></tr><?php endif; ?>
    <?php foreach ($allHistory as $h): ?><tr><td><?=e($h['date'])?></td><td><?=e($h['process'])?></td><td><?=e($h['reference'])?></td><td><?=e($h['description'])?></td><td><?=e($h['status'])?></td></tr><?php endforeach; ?>
    </tbody></table></div>

    <div class="report-section-heading"><div><h2>Riwayat nota pesanan</h2><p>Daftar nota klien yang tercatat pada periode terpilih.</p></div><a class="btn primary report-download" href="<?= e($exportUrl('notes')) ?>">Unduh CSV Nota</a></div>
    <div class="table-wrap"><table><thead><tr><th>Nomor Nota</th><th>Nama Klien</th><th>Tanggal Nota</th><th>Jatuh Tempo</th><th>Status Nota</th><th>Pembacaan Nota</th></tr></thead><tbody>
    <?php if (!$notes): ?><tr><td colspan="6" class="report-empty">Belum ada nota pada periode ini.</td></tr><?php else: foreach ($notes as $n): ?>
    <tr><td><strong><?= e($n['note_number']) ?></strong></td><td><?= e($n['client_name']) ?></td><td><?= e(date('d/m/Y', strtotime($n['note_date']))) ?></td><td><?= $n['due_date'] ? e(date('d/m/Y', strtotime($n['due_date']))) : '-' ?></td><td><?= e(report_status($n['status'])) ?></td><td><?= e(report_status($n['ocr_status'])) ?></td></tr>
    <?php endforeach; endif; ?></tbody></table></div>
</section>

<section class="panel report-panel">
    <div class="report-section-heading"><div><h2>Laporan hasil produksi</h2><p>Jumlah hasil baik, hasil gagal, dan jumlah yang disetujui Gudang.</p></div><a class="btn primary report-download" href="<?= e($exportUrl('productions')) ?>">Unduh CSV Produksi</a></div>
    <div class="table-wrap"><table><thead><tr><th>Tanggal</th><th>Kode</th><th>Produk</th><th>Hasil Baik</th><th>Hasil Gagal</th><th>Barang Baik Diterima</th><th>Barang Gagal Diterima</th><th>Status</th></tr></thead><tbody>
    <?php if (!$productions): ?><tr><td colspan="8" class="report-empty">Belum ada laporan produksi pada periode ini.</td></tr><?php else: foreach ($productions as $r): ?>
    <tr><td><?= e(date('d/m/Y', strtotime($r['production_date']))) ?></td><td><?= e($r['code']) ?></td><td><?= e($r['name']) ?></td><td><?= number_format((int)$r['good_quantity']) ?> PCS</td><td><?= number_format((int)$r['failed_quantity']) ?> PCS</td><td><?= $r['accepted_quantity'] === null ? '-' : number_format((int)$r['accepted_quantity']) . ' PCS' ?></td><td><?= $r['accepted_failed_quantity'] === null ? '-' : number_format((int)$r['accepted_failed_quantity']) . ' PCS' ?></td><td><?= e(report_status($r['status'])) ?></td></tr>
    <?php endforeach; endif; ?></tbody></table></div>
</section>

<section class="panel report-panel">
    <div class="report-section-heading">
        <div><h2>Rekap keseluruhan stok paving gagal</h2><p>Ringkasan gabungan semua jenis paving. Stok tersedia menunjukkan jumlah barang gagal yang masih tercatat saat ini.</p></div>
        <a class="btn primary report-download" href="<?= e($exportUrl('failed_stock')) ?>">Unduh CSV Rekap Barang Gagal</a>
    </div>
    <div class="stats report-stats">
        <article class="stat"><small>Barang gagal tersedia</small><strong><?= number_format($totalFailedAvailable) ?></strong><span>PCS semua jenis</span></article>
        <article class="stat"><small>Diterima pada periode</small><strong><?= number_format($failedPeriodTotals['IN']) ?></strong><span>PCS setelah verifikasi Gudang</span></article>
        <article class="stat"><small>Terjual kualitas rendah</small><strong><?= number_format($failedPeriodTotals['SALE']) ?></strong><span>PCS pada periode</span></article>
        <article class="stat"><small>Dibuang / dimusnahkan</small><strong><?= number_format($failedPeriodTotals['DISPOSE']) ?></strong><span>PCS pada periode</span></article>
    </div>
    <div class="table-wrap"><table><thead><tr><th>Kode</th><th>Jenis Paving</th><th>Barang Gagal Tersedia</th><th>Satuan</th></tr></thead><tbody>
    <?php foreach ($failedStockNow as $item): ?>
        <tr><td><?= e($item['code']) ?></td><td><?= e($item['name']) ?></td><td><strong><?= number_format((int)$item['quantity']) ?></strong></td><td><?= e(strtoupper($item['unit'])) ?></td></tr>
    <?php endforeach; ?>
    <tr><th colspan="2">TOTAL SEMUA JENIS</th><th><?= number_format($totalFailedAvailable) ?></th><th>PCS</th></tr>
    </tbody></table></div>
</section>

<section class="panel report-panel">
    <div class="report-section-heading"><div><h2>Riwayat pengelolaan barang gagal</h2><p>Penerimaan dari Produksi, penjualan kualitas rendah, dan barang yang dibuang pada periode terpilih.</p></div><a class="btn primary report-download" href="<?= e($exportUrl('failed_movements')) ?>">Unduh CSV Riwayat Barang Gagal</a></div>
    <div class="table-wrap"><table><thead><tr><th>Waktu</th><th>Jenis Paving</th><th>Aktivitas</th><th>Jumlah</th><th>Sisa</th><th>Keterangan</th><th>Petugas</th></tr></thead><tbody>
    <?php if (!$failedMovements): ?><tr><td colspan="7" class="report-empty">Belum ada aktivitas barang gagal pada periode ini.</td></tr><?php else: foreach ($failedMovements as $m): ?>
        <tr><td><?= e(date('d/m/Y H:i', strtotime($m['created_at']))) ?></td><td><?= e($m['code'] . ' - ' . $m['name']) ?></td><td><?= e(failed_movement_label($m['movement_type'])) ?></td><td><?= number_format((int)$m['quantity']) ?> PCS</td><td><?= number_format((int)$m['balance_after']) ?> PCS</td><td><?= e($m['note'] ?: '-') ?></td><td><?= e($m['username'] ?: '-') ?></td></tr>
    <?php endforeach; endif; ?></tbody></table></div>
</section>

<section class="panel report-panel">
    <div class="report-section-heading"><div><h2>Laporan proses finishing</h2><p>Rekap hasil pewarnaan atau finishing beserta hasil pemeriksaan Gudang.</p></div><a class="btn primary report-download" href="<?= e($exportUrl('finishings')) ?>">Unduh CSV Finishing</a></div>
    <div class="table-wrap"><table><thead><tr><th>Tanggal</th><th>Kode</th><th>Produk</th><th>Hasil Baik</th><th>Hasil Gagal</th><th>Disetujui Gudang</th><th>Status</th></tr></thead><tbody>
    <?php if (!$finishings): ?><tr><td colspan="7" class="report-empty">Belum ada laporan finishing pada periode ini.</td></tr><?php else: foreach ($finishings as $r): ?>
    <tr><td><?= e(date('d/m/Y', strtotime($r['finishing_date']))) ?></td><td><?= e($r['code']) ?></td><td><?= e($r['name']) ?></td><td><?= number_format((int)$r['good_quantity']) ?> PCS</td><td><?= number_format((int)$r['failed_quantity']) ?> PCS</td><td><?= $r['accepted_quantity'] === null ? '-' : number_format((int)$r['accepted_quantity']) . ' PCS' ?></td><td><?= e(report_status($r['status'])) ?></td></tr>
    <?php endforeach; endif; ?></tbody></table></div>
</section>

<section class="panel report-panel">
    <div class="report-section-heading"><div><h2>Stok terkini per produk</h2><p>Posisi stok saat halaman dibuka. Angka ini menunjukkan kondisi sekarang, bukan saldo pada tanggal lampau.</p></div><a class="btn primary report-download" href="<?= e($exportUrl('current_stock')) ?>">Unduh CSV Stok Terkini</a></div>
    <div class="table-wrap"><table><thead><tr><th>Produk</th><th>Stok tersedia</th><th>Satuan</th></tr></thead><tbody>
    <?php if (!$stockNow): ?><tr><td colspan="3" class="report-empty">Belum ada data stok.</td></tr><?php else: foreach ($stockNow as $s): ?>
    <tr><td><?= e($s['name']) ?></td><td><strong><?= number_format((int)$s['quantity']) ?></strong></td><td><?= e(strtoupper($s['unit'])) ?></td></tr>
    <?php endforeach; endif; ?></tbody></table></div>
</section>

<section class="panel report-panel">
    <div class="report-section-heading"><div><h2>Riwayat pergerakan stok</h2><p>Setiap transaksi stok masuk, stok keluar, dan stok awal pada periode terpilih.</p></div><a class="btn primary report-download" href="<?= e($exportUrl('stocks')) ?>">Unduh CSV Riwayat Stok</a></div>
    <div class="table-wrap"><table><thead><tr><th>Waktu</th><th>Produk</th><th>Jenis Transaksi</th><th>Jumlah</th><th>Stok Setelah Transaksi</th><th>Keterangan</th><th>Petugas</th></tr></thead><tbody>
    <?php if (!$movements): ?><tr><td colspan="7" class="report-empty">Belum ada transaksi stok pada periode ini.</td></tr><?php else: foreach ($movements as $m): ?>
    <tr><td><?= e(date('d/m/Y H:i', strtotime($m['created_at']))) ?></td><td><?= e($m['code'] . ' – ' . $m['name']) ?></td><td><?= $m['movement_type'] === 'OUT' ? 'Stok Keluar' : ($m['movement_type'] === 'OPENING' ? 'Stok Awal' : 'Stok Masuk') ?></td><td><?= number_format((int)$m['quantity']) ?> PCS</td><td><?= number_format((int)$m['balance_after']) ?> PCS</td><td><?= e(friendly_stock_reference($m)) ?></td><td><?= e($m['username'] ?? '-') ?></td></tr>
    <?php endforeach; endif; ?></tbody></table></div>
</section>

<section class="panel report-panel">
    <div class="report-section-heading"><div><h2>Riwayat Surat Jalan</h2><p>Daftar pengiriman yang dibuat pada periode terpilih. Hanya Surat Jalan terbit yang dihitung sebagai barang terkirim.</p></div><a class="btn primary report-download" href="<?= e($exportUrl('deliveries')) ?>">Unduh CSV Surat Jalan</a></div>
    <div class="table-wrap"><table><thead><tr><th>Nomor Surat Jalan</th><th>Tanggal</th><th>Nomor Nota</th><th>Produk</th><th>Jumlah</th><th>Penerima</th><th>Status</th></tr></thead><tbody>
    <?php if (!$deliveries): ?><tr><td colspan="7" class="report-empty">Belum ada Surat Jalan pada periode ini.</td></tr><?php else: foreach ($deliveries as $d): ?>
    <tr><td><strong><?= e($d['number']) ?></strong></td><td><?= e(date('d/m/Y', strtotime($d['delivery_date']))) ?></td><td><?= e($d['document_number'] ?? '-') ?></td><td><?= e($d['code'] . ' – ' . $d['name']) ?></td><td><?= number_format((int)$d['quantity']) ?> PCS</td><td><?= e($d['recipient'] ?? '-') ?></td><td><?= e(report_status($d['status'])) ?></td></tr>
    <?php endforeach; endif; ?></tbody></table></div>
</section>
<?php require 'includes/footer.php'; ?>
