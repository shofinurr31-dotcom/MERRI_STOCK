<?php
declare(strict_types=1);

require_once 'config/database.php';
require_once 'includes/auth.php';

require_role('owner');

$id = filter_var($_GET['id'] ?? '', FILTER_VALIDATE_INT);
if (!$id || $id < 1) {
    http_response_code(400);
    exit('ID nota tidak valid.');
}

$noteStmt = $pdo->prepare(
    "SELECT id, note_number, client_name, project_name, note_date, status, owner_notes
     FROM client_notes WHERE id = ? LIMIT 1"
);
$noteStmt->execute([$id]);
$note = $noteStmt->fetch(PDO::FETCH_ASSOC);

if (!$note) {
    http_response_code(404);
    exit('Nota tidak ditemukan.');
}

$itemStmt = $pdo->prepare(
    "SELECT i.quantity, i.head_color, i.body_color, i.price_per_piece,
            i.negotiated_price_per_piece, i.color_price_base_per_piece,
            i.color_extra_per_piece, i.pcs_per_unit, i.price_per_unit, i.line_total,
            p.code, p.name, p.product_type, p.size, p.concrete_grade, p.unit
     FROM client_note_items i
     INNER JOIN products p ON p.id = i.product_id
     WHERE i.client_note_id = ?
     ORDER BY i.id ASC"
);
$itemStmt->execute([$id]);
$items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

if (!$items) {
    http_response_code(404);
    exit('Detail produk nota tidak ditemukan.');
}

/*
 * XLSX adalah paket ZIP berisi beberapa XML OOXML.
 * Jangan kirim HTML/XML Spreadsheet 2003 dengan ekstensi .xlsx/.xls.
 * Jika ZipArchive tidak tersedia, tampilkan error yang jelas daripada
 * mengirim file berekstensi Excel tetapi formatnya berbeda.
 */
if (!class_exists('ZipArchive') && !class_exists('PharData')) {
    http_response_code(500);
    exit('Ekspor XLSX memerlukan ekstensi PHP ZipArchive atau PharData. Aktifkan salah satunya pada php.ini XAMPP, restart Apache, lalu coba kembali.');
}

$cleanXml = static function ($value): string {
    $text = (string)($value ?? '');
    // Buang karakter kontrol yang dilarang XML 1.0 dan ganti UTF-8 yang rusak.
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text) ?? '';
    return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};

$columnName = static function (int $number): string {
    $name = '';
    while ($number > 0) {
        $remainder = ($number - 1) % 26;
        $name = chr(65 + $remainder) . $name;
        $number = intdiv($number - 1, 26);
    }
    return $name;
};

$cell = static function (
    string $reference,
    $value,
    int $style = 0
) use ($cleanXml): string {
    return '<c r="' . $reference . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">'
        . $cleanXml($value)
        . '</t></is></c>';
};

$rows = [];
$merges = [];

$addRow = static function (int $rowNumber, array $cells, int $height = 24) use (&$rows): void {
    $rows[] = '<row r="' . $rowNumber . '" ht="' . $height . '" customHeight="1">'
        . implode('', $cells) . '</row>';
};

$addMerged = static function (
    int $rowNumber,
    string $startColumn,
    string $endColumn,
    $value,
    int $style
) use ($cell, $addRow, &$merges): void {
    $addRow($rowNumber, [$cell($startColumn . $rowNumber, $value, $style)]);
    $merges[] = $startColumn . $rowNumber . ':' . $endColumn . $rowNumber;
};


function noteExportTerbilang(int $number): string
{
    $words = ['', 'satu', 'dua', 'tiga', 'empat', 'lima', 'enam', 'tujuh', 'delapan', 'sembilan', 'sepuluh', 'sebelas'];
    if ($number < 0) return 'minus ' . noteExportTerbilang(abs($number));
    if ($number < 12) return $words[$number];
    if ($number < 20) return noteExportTerbilang($number - 10) . ' belas';
    if ($number < 100) return trim(noteExportTerbilang(intdiv($number, 10)) . ' puluh ' . ($number % 10 ? noteExportTerbilang($number % 10) : ''));
    if ($number < 200) return trim('seratus ' . ($number > 100 ? noteExportTerbilang($number - 100) : ''));
    if ($number < 1000) return trim(noteExportTerbilang(intdiv($number, 100)) . ' ratus ' . ($number % 100 ? noteExportTerbilang($number % 100) : ''));
    if ($number < 2000) return trim('seribu ' . ($number > 1000 ? noteExportTerbilang($number - 1000) : ''));
    if ($number < 1000000) return trim(noteExportTerbilang(intdiv($number, 1000)) . ' ribu ' . ($number % 1000 ? noteExportTerbilang($number % 1000) : ''));
    if ($number < 1000000000) return trim(noteExportTerbilang(intdiv($number, 1000000)) . ' juta ' . ($number % 1000000 ? noteExportTerbilang($number % 1000000) : ''));
    if ($number < 1000000000000) return trim(noteExportTerbilang(intdiv($number, 1000000000)) . ' miliar ' . ($number % 1000000000 ? noteExportTerbilang($number % 1000000000) : ''));
    return (string)$number;
}

$noteNumber = (string)$note['note_number'];
$safeNumber = trim((string)preg_replace('/[^A-Za-z0-9_-]+/', '-', $noteNumber), '-');
if ($safeNumber === '') {
    $safeNumber = (string)$id;
}
$filename = 'Nota-' . $safeNumber . '.xlsx';

$money = static function ($value): string {
    return 'Rp ' . number_format((float)$value, 0, ',', '.');
};
$unitFor = static function ($type): string {
    return ((string)$type === 'Kanstein') ? 'M¹' : 'M²';
};

$total = 0.0;
foreach ($items as $item) {
    $total += (float)$item['line_total'];
}

$addMerged(1, 'A', 'H', 'MERRIENA JAYA', 1);
$addMerged(2, 'A', 'H', 'SPESIALIS PAVING · KANSTEIN · BATACO · GRASS BLOCK', 2);
$addMerged(3, 'A', 'H', 'NOTA PESANAN', 3);

$addRow(4, [
    $cell('A4', 'Nomor Nota', 4),
    $cell('C4', $noteNumber, 5),
    $cell('E4', 'Tanggal', 4),
    $cell('G4', date('d/m/Y', strtotime((string)$note['note_date'])), 5),
], 26);
$merges = array_merge($merges, ['A4:B4', 'C4:D4', 'E4:F4', 'G4:H4']);

$addRow(5, [
    $cell('A5', 'Sudah diterima dari', 4),
    $cell('C5', (string)$note['client_name'], 5),
    $cell('E5', 'Proyek / Alamat', 4),
    $cell('G5', (string)($note['project_name'] ?: '-'), 5),
], 34);
$merges = array_merge($merges, ['A5:B5', 'C5:D5', 'E5:F5', 'G5:H5']);

$addMerged(6, 'A', 'H', 'Untuk pembayaran:', 6);

$headers = [
    'No.',
    'Produk / Mutu / Warna',
    'Jumlah PCS',
    'Konversi',
    'Harga Asli/PCS',
    'Harga Nego/PCS',
    'Harga per M¹/M²',
    'Jumlah',
];
$headerCells = [];
foreach ($headers as $index => $label) {
    $headerCells[] = $cell($columnName($index + 1) . '7', $label, 7);
}
$addRow(7, $headerCells, 34);

$rowNumber = 8;
foreach ($items as $index => $item) {
    $quantity = (int)$item['quantity'];
    $ratio = (float)($item['pcs_per_unit'] ?? 0);
    $conversion = $ratio > 0 ? $quantity / $ratio : 0.0;

    $colors = [];
    if (!empty($item['head_color'])) {
        $colors[] = 'Kepalaan: ' . $item['head_color'];
    }
    if (!empty($item['body_color'])) {
        $colors[] = 'Full body: ' . $item['body_color'];
    }
    if (!$colors) {
        $colors[] = 'Tanpa warna';
    }

    $description = (string)$item['code'] . ' - ' . (string)$item['name'];
    $description .= "\nMutu " . (string)($item['concrete_grade'] ?? '-') . ' · ' . (string)($item['size'] ?? '-');
    $description .= "\n" . implode(' | ', $colors);

    $colorBase = (float)($item['color_price_base_per_piece'] ?? 0);
    $colorExtra = (float)($item['color_extra_per_piece'] ?? 0);
    if ($colorBase > 0 || $colorExtra > 0) {
        $description .= "\nAcuan warna: " . $money($colorBase) . '/PCS · Tambahan: ' . $money($colorExtra) . '/PCS';
    }

    $nego = $item['negotiated_price_per_piece'] === null
        ? '-'
        : $money($item['negotiated_price_per_piece']);

    $addRow($rowNumber, [
        $cell('A' . $rowNumber, (string)($index + 1), 8),
        $cell('B' . $rowNumber, $description, 9),
        $cell('C' . $rowNumber, number_format($quantity, 0, ',', '.'), 8),
        $cell('D' . $rowNumber, number_format($conversion, 2, ',', '.') . ' ' . $unitFor($item['product_type']), 8),
        $cell('E' . $rowNumber, $money($item['price_per_piece']), 10),
        $cell('F' . $rowNumber, $nego, 10),
        $cell('G' . $rowNumber, $money($item['price_per_unit']), 10),
        $cell('H' . $rowNumber, $money($item['line_total']), 10),
    ], 76);

    $rowNumber++;
}

$addRow($rowNumber, [], 8);
$rowNumber++;
$addRow($rowNumber, [
    $cell('A' . $rowNumber, 'TOTAL PESANAN', 11),
    $cell('H' . $rowNumber, $money($total), 12),
], 30);
$merges[] = 'A' . $rowNumber . ':G' . $rowNumber;
$rowNumber++;

$addMerged(
    $rowNumber,
    'A',
    'H',
    'Uang sejumlah: ' . ucwords(noteExportTerbilang((int)round($total))) . ' Rupiah',
    13
);
$rowNumber++;

if (trim((string)($note['owner_notes'] ?? '')) !== '') {
    $addMerged($rowNumber, 'A', 'H', 'Keterangan: ' . (string)$note['owner_notes'], 13);
    $rowNumber++;
}

$rowNumber++;
$addRow($rowNumber, [
    $cell('A' . $rowNumber, 'Klien,', 14),
    $cell('E' . $rowNumber, 'Merriena Jaya,', 14),
], 24);
$merges[] = 'A' . $rowNumber . ':D' . $rowNumber;
$merges[] = 'E' . $rowNumber . ':H' . $rowNumber;
$rowNumber++;
$addRow($rowNumber, [], 58);
$rowNumber++;
$addRow($rowNumber, [
    $cell('A' . $rowNumber, '(________________________)', 14),
    $cell('E' . $rowNumber, '(________________________)', 14),
], 24);
$merges[] = 'A' . $rowNumber . ':D' . $rowNumber;
$merges[] = 'E' . $rowNumber . ':H' . $rowNumber;

$mergeXml = '<mergeCells count="' . count($merges) . '">';
foreach ($merges as $mergeRange) {
    $mergeXml .= '<mergeCell ref="' . $mergeRange . '"/>';
}
$mergeXml .= '</mergeCells>';

$sheetData = implode('', $rows);
$lastRow = $rowNumber;

$worksheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
    . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
    . '<dimension ref="A1:H' . $lastRow . '"/>'
    . '<sheetViews><sheetView workbookViewId="0" showGridLines="0" zoomScale="90"/></sheetViews>'
    . '<sheetFormatPr defaultRowHeight="20"/>'
    . '<cols>'
    . '<col min="1" max="1" width="7" customWidth="1"/>'
    . '<col min="2" max="2" width="38" customWidth="1"/>'
    . '<col min="3" max="3" width="13" customWidth="1"/>'
    . '<col min="4" max="4" width="13" customWidth="1"/>'
    . '<col min="5" max="6" width="16" customWidth="1"/>'
    . '<col min="7" max="7" width="18" customWidth="1"/>'
    . '<col min="8" max="8" width="18" customWidth="1"/>'
    . '</cols>'
    . '<sheetData>' . $sheetData . '</sheetData>'
    . $mergeXml
    // Urutan elemen berikut mengikuti urutan OOXML yang diwajibkan Excel.
    . '<printOptions horizontalCentered="1"/>'
    . '<pageMargins left="0.25" right="0.25" top="0.45" bottom="0.45" header="0.2" footer="0.2"/>'
    . '<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="1"/>'
    . '</worksheet>';

$styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
    . '<fonts count="4">'
    . '<font><sz val="10"/><name val="Arial"/><color rgb="FF263746"/></font>'
    . '<font><b/><sz val="20"/><name val="Arial"/><color rgb="FF0C324A"/></font>'
    . '<font><b/><sz val="9"/><name val="Arial"/><color rgb="FF9A773E"/></font>'
    . '<font><b/><sz val="15"/><name val="Arial"/><color rgb="FF0C324A"/></font>'
    . '</fonts>'
    . '<fills count="3">'
    . '<fill><patternFill patternType="none"/></fill>'
    . '<fill><patternFill patternType="gray125"/></fill>'
    . '<fill><patternFill patternType="solid"><fgColor rgb="FFEAF1F5"/><bgColor indexed="64"/></patternFill></fill>'
    . '</fills>'
    . '<borders count="2">'
    . '<border><left/><right/><top/><bottom/><diagonal/></border>'
    . '<border><left style="thin"><color rgb="FFCBD7DF"/></left><right style="thin"><color rgb="FFCBD7DF"/></right><top style="thin"><color rgb="FFCBD7DF"/></top><bottom style="thin"><color rgb="FFCBD7DF"/></bottom><diagonal/></border>'
    . '</borders>'
    . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
    . '<cellXfs count="15">'
    . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
    . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
    . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
    . '<xf numFmtId="0" fontId="3" fillId="2" borderId="0" xfId="0" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
    . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment vertical="center"/></xf>'
    . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
    . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
    . '<xf numFmtId="0" fontId="0" fillId="2" borderId="1" xfId="0" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
    . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
    . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
    . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyAlignment="1"><alignment horizontal="right" vertical="center" wrapText="1"/></xf>'
    . '<xf numFmtId="0" fontId="3" fillId="2" borderId="1" xfId="0" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
    . '<xf numFmtId="0" fontId="0" fillId="2" borderId="1" xfId="0" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
    . '<xf numFmtId="0" fontId="0" fillId="2" borderId="0" xfId="0" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
    . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
    . '</cellXfs>'
    . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
    . '</styleSheet>';

$contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
    . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
    . '<Default Extension="xml" ContentType="application/xml"/>'
    . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
    . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
    . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
    . '</Types>';

$rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
    . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
    . '</Relationships>';

$workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
    . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
    . '<bookViews><workbookView/></bookViews>'
    . '<sheets><sheet name="Nota Pesanan" sheetId="1" r:id="rId1"/></sheets>'
    . '</workbook>';

$workbookRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
    . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
    . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
    . '</Relationships>';

$tmpBase = tempnam(sys_get_temp_dir(), 'mj_nota_');
if ($tmpBase === false) {
    http_response_code(500);
    exit('File Excel tidak dapat dibuat pada server.');
}
@unlink($tmpBase);
// PharData mengenali format ZIP dari ekstensi .zip; kontennya tetap paket XLSX.
$tmpFile = $tmpBase . '.zip';

try {
    if (class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        $openResult = $zip->open($tmpFile, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if ($openResult !== true) {
            throw new RuntimeException('Tidak dapat membuka arsip ZIP.');
        }
        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', $rootRels);
        $zip->addFromString('xl/workbook.xml', $workbook);
        $zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRels);
        $zip->addFromString('xl/styles.xml', $styles);
        $zip->addFromString('xl/worksheets/sheet1.xml', $worksheet);
        if (!$zip->close()) {
            throw new RuntimeException('Gagal menyelesaikan arsip XLSX.');
        }
    } else {
        $zip = new PharData($tmpFile, 0, null, Phar::ZIP);
        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', $rootRels);
        $zip->addFromString('xl/workbook.xml', $workbook);
        $zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRels);
        $zip->addFromString('xl/styles.xml', $styles);
        $zip->addFromString('xl/worksheets/sheet1.xml', $worksheet);
        unset($zip);
    }
} catch (Throwable $error) {
    @unlink($tmpFile);
    http_response_code(500);
    exit('Paket XLSX gagal dibuat. Periksa ekstensi ZIP/Phar dan izin folder temporary XAMPP.');
}

if (!is_file($tmpFile) || filesize($tmpFile) < 500) {
    @unlink($tmpFile);
    http_response_code(500);
    exit('File XLSX gagal disimpan dengan benar.');
}

while (ob_get_level() > 0) {
    ob_end_clean();
}

header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . filesize($tmpFile));
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

readfile($tmpFile);
@unlink($tmpFile);
exit;
