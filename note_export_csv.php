<?php
require_once 'config/database.php';
require_once 'includes/auth.php';

require_role('owner');

$id = (int)($_GET['id'] ?? 0);
if ($id < 1) {
    http_response_code(400);
    exit('ID nota tidak valid.');
}

$noteStmt = $pdo->prepare("SELECT id, note_number, client_name, project_name, note_date, status, owner_notes FROM client_notes WHERE id = ? LIMIT 1");
$noteStmt->execute([$id]);
$note = $noteStmt->fetch(PDO::FETCH_ASSOC);
if (!$note) {
    http_response_code(404);
    exit('Nota tidak ditemukan.');
}

$itemStmt = $pdo->prepare(
    "SELECT i.quantity, i.head_color, i.body_color,
            i.price_per_piece, i.negotiated_price_per_piece,
            i.color_price_base_per_piece, i.color_extra_per_piece,
            i.pcs_per_unit, i.price_per_unit, i.line_total,
            p.code, p.name, p.product_type, p.size, p.concrete_grade, p.unit
     FROM client_note_items i
     INNER JOIN products p ON p.id = i.product_id
     WHERE i.client_note_id = ?
     ORDER BY i.id ASC"
);
$itemStmt->execute([$id]);
$items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

$filenameNote = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string)$note['note_number']);
$filename = 'detail-nota-' . trim($filenameNote, '-') . '.csv';
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

$out = fopen('php://output', 'w');
// BOM agar karakter Bahasa Indonesia terbaca dengan baik di Excel.
fwrite($out, "\xEF\xBB\xBF");

$csvSafeText = static function ($value): string {
    $value = (string)$value;
    return preg_match('/^[=+@\-\t\r]/', $value) ? "'" . $value : $value;
};

fputcsv($out, ['DETAIL NOTA PESANAN - CV. MERRIENA JAYA'], ';');
fputcsv($out, ['Nomor Nota', $csvSafeText($note['note_number'])], ';');
fputcsv($out, ['Tanggal Nota', $note['note_date']], ';');
fputcsv($out, ['Nama Klien', $csvSafeText($note['client_name'])], ';');
fputcsv($out, ['Proyek / Alamat', $csvSafeText($note['project_name'] ?? '')], ';');
fputcsv($out, ['Status Nota', $note['status']], ';');
fputcsv($out, ['Catatan', $csvSafeText($note['owner_notes'] ?? '')], ';');
fputcsv($out, [], ';');

$headers = [
    'No', 'Kode Produk', 'Nama Produk', 'Jenis Produk', 'Ukuran', 'Mutu Beton',
    'Jumlah (PCS)', 'Warna Kepalaan', 'Warna Full Body', 'Konversi (PCS per M1/M2)',
    'Estimasi Konversi (M1/M2)', 'Harga Dasar per PCS (Rp)',
    'Harga Kesepakatan per PCS (Rp)', 'Harga Acuan Warna per PCS (Rp)',
    'Tambahan Warna per PCS (Rp)', 'Harga per M1/M2 (Rp)', 'Total Produk (Rp)'
];
fputcsv($out, $headers, ';');

$total = 0.0;
$index = 0;
foreach ($items as $item) {
    $index++;
    $quantity = (int)$item['quantity'];
    $ratio = (float)($item['pcs_per_unit'] ?? 0);
    $conversion = $ratio > 0 ? $quantity / $ratio : 0;
    $total += (float)$item['line_total'];
    $row = [
        $index,
        $item['code'],
        $item['name'],
        $item['product_type'],
        $item['size'],
        $item['concrete_grade'],
        $quantity,
        $item['head_color'] ?: 'Tanpa warna',
        $item['body_color'] ?: 'Tanpa warna',
        $ratio,
        round($conversion, 2),
        (float)$item['price_per_piece'],
        $item['negotiated_price_per_piece'] === null ? '' : (float)$item['negotiated_price_per_piece'],
        $item['color_price_base_per_piece'] === null ? '' : (float)$item['color_price_base_per_piece'],
        (float)$item['color_extra_per_piece'],
        (float)$item['price_per_unit'],
        (float)$item['line_total'],
    ];
    // Awalan apostrof untuk mencegah formula injection pada teks dari database.
    foreach ($row as $key => $value) {
        if (is_string($value)) {
            $row[$key] = $csvSafeText($value);
        }
    }
    fputcsv($out, $row, ';');
}

fputcsv($out, [], ';');
fputcsv($out, ['TOTAL KESELURUHAN (Rp)', $total], ';');
fclose($out);
exit;
