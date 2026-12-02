
<?php

require_once 'config/database.php';
require_once 'includes/auth.php';

require_role('owner');

// =====================================================
// FUNGSI VALIDASI
// =====================================================

function detailValidDate($date)
{
    $d = DateTime::createFromFormat('!Y-m-d', $date);

    return $d && $d->format('Y-m-d') === $date;
}


// =====================================================
// AMBIL ID NOTA
// =====================================================

$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);

if ($id < 1) {
    http_response_code(400);
    exit('ID nota tidak valid.');
}


// =====================================================
// PROSES KOREKSI NOTA
// =====================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verify_csrf();

    try {

        $pdo->beginTransaction();

        // Kunci nota agar tidak diubah bersamaan.
        $stmt = $pdo->prepare(
            "SELECT *
             FROM client_notes
             WHERE id = ?
             FOR UPDATE"
        );

        $stmt->execute([$id]);

        $note = $stmt->fetch();

        if (!$note) {
            throw new RuntimeException(
                'Nota tidak ditemukan.'
            );
        }

        // Nota yang sudah dikirim tidak boleh dikoreksi.
        $editableStatuses = [
            'draft',
            'ocr_received',
            'reviewed'
        ];

        if (!in_array($note['status'], $editableStatuses, true)) {

            throw new RuntimeException(
                'Nota sudah dikirim atau tidak dapat dikoreksi.'
            );
        }


        // ---------------------------------------------
        // VALIDASI INFORMASI NOTA
        // ---------------------------------------------

        $number = trim($_POST['note_number'] ?? '');
        $client = trim($_POST['client_name'] ?? '');
        $date = $_POST['note_date'] ?? '';
        $ownerNotes = trim($_POST['owner_notes'] ?? '');
        $projectName = trim($_POST['project_name'] ?? '');

        if (
            $number === '' ||
            strlen($number) > 80 ||
            $client === '' ||
            strlen($client) > 160 ||
            !detailValidDate($date)
        ) {

            throw new RuntimeException(
                'Nomor nota, nama klien, atau tanggal tidak valid.'
            );
        }


        // ---------------------------------------------
        // VALIDASI DETAIL PRODUK
        // ---------------------------------------------

        $itemIds = $_POST['item_id'] ?? [];
        $productIds = $_POST['product_id'] ?? [];
        $quantities = $_POST['quantity'] ?? [];
        $headColors = $_POST['head_color'] ?? [];
        $bodyColors = $_POST['body_color'] ?? [];
        $pricesPerPiece = $_POST['price_per_piece'] ?? [];
        $negotiatedPrices = $_POST['negotiated_price_per_piece'] ?? [];
        $colorPriceBases = $_POST['color_price_base_per_piece'] ?? [];

        if (
            !is_array($itemIds) ||
            !is_array($productIds) ||
            !is_array($quantities) || !is_array($headColors) || !is_array($bodyColors) ||
            !is_array($pricesPerPiece) || !is_array($negotiatedPrices) || !is_array($colorPriceBases) ||
            count($itemIds) < 1 ||
            count($itemIds) !== count($productIds) ||
            count($productIds) !== count($quantities) || count($productIds) !== count($headColors) || count($productIds) !== count($bodyColors) || count($productIds) !== count($pricesPerPiece) || count($productIds) !== count($negotiatedPrices) || count($productIds) !== count($colorPriceBases)
        ) {

            throw new RuntimeException(
                'Detail nota tidak valid. Minimal harus ada satu produk.'
            );
        }


        // Ambil seluruh ID detail yang benar-benar
        // dimiliki nota ini.
        $stmt = $pdo->prepare(
            "SELECT id
             FROM client_note_items
             WHERE client_note_id = ?
             FOR UPDATE"
        );

        $stmt->execute([$id]);

        $existingIds = array_map(
            'intval',
            $stmt->fetchAll(PDO::FETCH_COLUMN)
        );

        $submittedIds = [];

        foreach ($itemIds as $itemId) {

            $itemId = filter_var(
                $itemId,
                FILTER_VALIDATE_INT
            );

            if (!$itemId || $itemId < 1) {

                throw new RuntimeException(
                    'ID detail produk tidak valid.'
                );
            }

            $submittedIds[] = (int) $itemId;
        }

        // Cegah manipulasi ID dan penghilangan detail.
        $checkExisting = $submittedIds;

        sort($checkExisting);
        sort($existingIds);

        if (
            count(array_unique($submittedIds)) !== count($submittedIds) ||
            $checkExisting !== $existingIds
        ) {

            throw new RuntimeException(
                'Detail produk tidak sesuai dengan nota yang dipilih.'
            );
        }


        // Periksa setiap produk.
        $checkProduct = $pdo->prepare(
            "SELECT id, product_type, pieces_per_m2, pieces_per_m1
             FROM products
             WHERE id = ?" 
        );

        $updateItem = $pdo->prepare(
            "UPDATE client_note_items
             SET product_id = ?,
                 quantity = ?,
                 head_color = ?,
                 body_color = ?,
                 price_per_piece = ?,
                 negotiated_price_per_piece = ?,
                 color_price_base_per_piece = ?,
                 color_extra_per_piece = ?,
                 pcs_per_unit = ?,
                 price_per_unit = ?,
                 line_total = ?
             WHERE id = ?
             AND client_note_id = ?"
        );

        foreach ($itemIds as $i => $itemId) {

            $productId = filter_var(
                $productIds[$i],
                FILTER_VALIDATE_INT
            );

            $quantity = filter_var(
                $quantities[$i],
                FILTER_VALIDATE_INT
            );

            if (
                !$productId ||
                !$quantity ||
                $quantity < 1
            ) {

                throw new RuntimeException(
                    'Produk dan jumlah pesanan harus valid.'
                );
            }

            $checkProduct->execute([$productId]);
            $product = $checkProduct->fetch();

            if (!$product) {
                throw new RuntimeException('Produk yang dipilih tidak ditemukan.');
            }

            $basePrice = (float)preg_replace('/\D+/', '', (string)($pricesPerPiece[$i] ?? ''));
            $negoInput = trim((string)($negotiatedPrices[$i] ?? ''));
            $negoPrice = $negoInput === '' ? null : (float)preg_replace('/\D+/', '', $negoInput);
            if ($negoPrice !== null && $negoPrice <= 0) throw new RuntimeException('Harga kesepakatan harus lebih dari nol.');
            $effectivePrice = $negoPrice ?? $basePrice;
            $colorBaseInput = trim((string)($colorPriceBases[$i] ?? ''));
            $colorBase = $colorBaseInput === '' ? 0.0 : (float)preg_replace('/\D+/', '', $colorBaseInput);
            if ($basePrice <= 0) {
                throw new RuntimeException('Harga dasar per PCS harus lebih dari nol.');
            }
            $isPaving = (($product['product_type'] ?? '') !== 'Kanstein');
            $ratio = $isPaving ? (float)$product['pieces_per_m2'] : (float)$product['pieces_per_m1'];
            if ($ratio <= 0) {
                throw new RuntimeException('Konversi produk belum diatur pada Master Data Produk.');
            }

            $allowedColors = ['', 'Hitam', 'Merah', 'Hijau', 'Biru', 'Kuning'];
            $head = trim((string)$headColors[$i]);
            $body = trim((string)$bodyColors[$i]);
            if (!in_array($head, $allowedColors, true) || !in_array($body, $allowedColors, true)) {
                throw new RuntimeException('Pilihan warna tidak valid.');
            }
            $colorRate = in_array('Biru', [$head, $body], true) ? 0.60 : (in_array('Hijau', [$head, $body], true) ? 0.30 : 0.0);
            if ($colorRate > 0 && $colorBase <= 0) {
                throw new RuntimeException('Isi Harga Acuan Warna per PCS jika memilih warna Hijau atau Biru. Jika produk tanpa warna, biarkan pilihan warna dan harga acuan tetap kosong.');
            }
            $colorExtra = round($colorBase * $colorRate);
            $updateItem->execute([
                $productId,
                $quantity,
                $head !== '' ? $head : null,
                $body !== '' ? $body : null,
                $basePrice,
                $negoPrice,
                $colorBase > 0 ? $colorBase : null,
                $colorExtra,
                $ratio,
                ($effectivePrice + $colorExtra) * $ratio,
                $quantity * ($effectivePrice + $colorExtra),
                (int) $itemId,
                $id
            ]);
        }


        // ---------------------------------------------
        // SIMPAN KOREKSI NOTA
        // ---------------------------------------------

        $stmt = $pdo->prepare(
            "UPDATE client_notes
             SET note_number = ?,
                 client_name = ?,
                 project_name = ?,
                 note_date = ?,
                 owner_notes = ?,
                 status = 'reviewed'
             WHERE id = ?"
        );

        $stmt->execute([
            $number,
            $client,
            $projectName,
            $date,
            $ownerNotes,
            $id
        ]);


        $pdo->commit();

        flash(
            'Koreksi nota dan detail pesanan berhasil disimpan. Silakan periksa kembali sebelum verifikasi.'
        );

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        flash(friendly_error_message($e), 'error');
    }

    redirect('note_detail.php?id=' . $id);
}


// =====================================================
// AMBIL DATA NOTA
// =====================================================

$stmt = $pdo->prepare(
    "SELECT *
     FROM client_notes
     WHERE id = ?"
);

$stmt->execute([$id]);

$note = $stmt->fetch();

if (!$note) {

    http_response_code(404);
    exit('Nota tidak ditemukan.');
}


// =====================================================
// AMBIL DETAIL PRODUK NOTA
// =====================================================

$stmt = $pdo->prepare(
    "SELECT
        i.id,
        i.product_id,
        i.quantity,
        i.notes,
        i.head_color,
        i.body_color,
        i.price_per_piece,
        i.negotiated_price_per_piece,
        i.color_extra_per_piece,
        i.color_price_base_per_piece,
        i.pcs_per_unit,
        i.price_per_unit,
        i.line_total,
        p.code,
        p.name,
        p.unit,
        p.is_active
     FROM client_note_items i
     JOIN products p ON p.id = i.product_id
     WHERE i.client_note_id = ?
     ORDER BY i.id ASC"
);

$stmt->execute([$id]);

$items = $stmt->fetchAll();


// =====================================================
// AMBIL MASTER PRODUK
// Produk nonaktif tetap ditampilkan agar data lama
// tetap dapat diperiksa tanpa kehilangan referensi.
// =====================================================

$products = $pdo->query(
    "SELECT id, code, name, unit, is_active
     FROM products
     ORDER BY name ASC"
)->fetchAll();


// =====================================================
// AMBIL HASIL OCR PINA TERBARU
// =====================================================

$stmt = $pdo->prepare(
    "SELECT
        provider,
        status,
        extracted_json,
        received_at
     FROM ocr_results
     WHERE client_note_id = ?
     ORDER BY id DESC
     LIMIT 1"
);

$stmt->execute([$id]);

$ocrData = $stmt->fetch();
$ocrExtracted = null;
if ($ocrData) {
    $decoded = json_decode($ocrData['extracted_json'] ?? '', true);
    if (is_array($decoded)) {
        $ocrExtracted = isset($decoded['fields']) && is_array($decoded['fields']) ? $decoded['fields'] : $decoded;
    }
}
function ocrDisplayValue($value): string {
    if (is_array($value)) $value = $value['value'] ?? '';
    return is_scalar($value) ? (string)$value : '';
}


// =====================================================
// STATUS EDIT
// =====================================================

$editable = in_array(
    $note['status'],
    ['draft', 'ocr_received', 'reviewed'],
    true
);


$page_title = 'Detail Nota';

require 'includes/header.php';

?>


<!-- =================================================
     INFORMASI HALAMAN
================================================== -->

<div class="page-title">

    <div>

        <h1>
            Detail Nota
        </h1>

        <p>
            <?= e($note['note_number']) ?>
            ·
            <?= e($note['client_name']) ?>
        </p>

    </div>

</div>


<!-- =================================================
     INFORMASI STATUS NOTA
================================================== -->

<section class="panel">

    <h2>Informasi Nota</h2>

    <div class="formgrid">

        <div>

            <strong>Nomor Nota</strong>

            <p><?= e($note['note_number']) ?></p>

        </div>


        <div>

            <strong>Nama Klien</strong>

            <p><?= e($note['client_name']) ?></p>

        </div>


        <div>
            <strong>Nama Proyek / Alamat</strong>
            <p><?= e($note['project_name'] ?? '-') ?></p>
        </div>

        <div>

            <strong>Tanggal Nota</strong>

            <p><?= e($note['note_date']) ?></p>

        </div>


        <div>

            <strong>Status Nota</strong>

            <p>
                <?= e(ucfirst(str_replace('_', ' ', $note['status']))) ?>
            </p>

        </div>


        <div>

            <strong>Status OCR</strong>

            <p>
                <?= e($note['ocr_status'] ?? 'not_sent') ?>
            </p>

        </div>

    </div>


    <?php if (!empty($note['attachment_path'])): ?>

        <p>

            <a
                href="<?= e($note['attachment_path']) ?>"
                target="_blank"
                rel="noopener noreferrer"
            >
                Lihat Lampiran Nota
            </a>

        </p>

    <?php endif; ?>

</section>


<!-- =================================================
     HASIL OCR PINA
================================================== -->

<section class="panel">

    <h2>Hasil Pembacaan OCR</h2>

    <?php if ($ocrData): ?>

        <p>
            Penyedia OCR:
            <strong><?= e($ocrData['provider']) ?></strong>
        </p>

        <p>
            Status:
            <?= e($ocrData['status']) ?>
        </p>

        <p>
            Waktu penerimaan:
            <?= e($ocrData['received_at']) ?>
        </p>

        <h3>Data hasil pembacaan</h3>

        <?php if ($ocrExtracted !== null): ?>
            <div class="ocr-extracted-table">
                <div><strong>Nomor Nota</strong><span><?= e(ocrDisplayValue($ocrExtracted['document_number'] ?? $ocrExtracted['note_number'] ?? '')) ?></span></div>
                <div><strong>Tanggal Nota</strong><span><?= e(ocrDisplayValue($ocrExtracted['document_date'] ?? $ocrExtracted['note_date'] ?? '')) ?></span></div>
                <div><strong>Nama Klien</strong><span><?= e(ocrDisplayValue($ocrExtracted['client_name'] ?? '')) ?></span></div>
            </div>
            <?php $ocrItems = $ocrExtracted['items'] ?? []; ?>
            <?php if (is_array($ocrItems) && $ocrItems): ?>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Produk yang Terbaca</th><th>Jumlah</th><th>Satuan</th></tr></thead>
                        <tbody>
                        <?php foreach (array_slice($ocrItems, 0, 30) as $ocrItem): ?>
                            <?php if (!is_array($ocrItem)) continue; ?>
                            <tr>
                                <td><?= e(ocrDisplayValue($ocrItem['product_name'] ?? $ocrItem['name'] ?? '')) ?></td>
                                <td><?= e(ocrDisplayValue($ocrItem['quantity'] ?? '')) ?></td>
                                <td><?= e(ocrDisplayValue($ocrItem['unit'] ?? '')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        <?php else: ?>
            <p class="hint">Data OCR lama belum memiliki format yang dapat ditampilkan sebagai tabel. Periksa dokumen asli dan koreksi manual di bawah.</p>
        <?php endif; ?>

        <p class="hint">
            Hasil OCR hanya menjadi bahan pemeriksaan, bukan data final.
            Periksa foto nota dan gunakan formulir koreksi di bawah untuk memperbaiki data sebelum verifikasi.
        </p>

    <?php else: ?>

        <p class="hint">
            Belum ada hasil pembacaan OCR dari Pina.
            Data nota tetap dapat diperiksa secara manual.
        </p>

    <?php endif; ?>

</section>


<!-- =================================================
     FORM KOREKSI NOTA
================================================== -->

<section class="panel">

    <h2>
        <?= $editable ? 'Pemeriksaan dan Koreksi Nota' : 'Detail Pesanan' ?>
    </h2>


    <?php if ($editable): ?>

        <form method="POST">

            <?php csrf_field(); ?>

            <input
                type="hidden"
                name="id"
                value="<?= $id ?>"
            >


            <div class="formgrid">

                <label>
                    Nomor Nota

                    <input
                        type="text"
                        name="note_number"
                        maxlength="80"
                        value="<?= e($note['note_number']) ?>"
                        required
                    >

                </label>


                <label>
                    Nama Klien

                    <input
                        type="text"
                        name="client_name"
                        maxlength="160"
                        value="<?= e($note['client_name']) ?>"
                        required
                    >

                </label>


                <label>
                    Nama Proyek / Alamat Pengerjaan
                    <input type="text" name="project_name" maxlength="200"
                           value="<?= e($note['project_name'] ?? '') ?>" required>
                </label>

                <label>
                    Tanggal Nota

                    <input
                        type="date"
                        name="note_date"
                        value="<?= e($note['note_date']) ?>"
                        required
                    >

                </label>

            </div>


            <label>
                Catatan Owner

                <textarea name="owner_notes"><?= e($note['owner_notes'] ?? '') ?></textarea>

            </label>


            <h3>Koreksi Detail Produk</h3>


            <?php if (empty($items)): ?>

                <p class="hint">
                    Nota belum memiliki detail produk.
                </p>

            <?php else: ?>

                <?php foreach ($items as $item): ?>

                    <div class="formgrid">

                        <input
                            type="hidden"
                            name="item_id[]"
                            value="<?= (int) $item['id'] ?>"
                        >


                        <label>
                            Produk

                            <select name="product_id[]" required>

                                <?php foreach ($products as $p): ?>

                                    <option
                                        value="<?= (int) $p['id'] ?>"
                                        <?= (int) $p['id'] === (int) $item['product_id'] ? 'selected' : '' ?>
                                    >

                                        <?= e(
                                            $p['code'] . ' - ' .
                                            $p['name'] . ' (' .
                                            $p['unit'] . ')' .
                                            ((int) $p['is_active'] !== 1 ? ' - Nonaktif' : '')
                                        ) ?>

                                    </option>

                                <?php endforeach; ?>

                            </select>

                        </label>


                        <label>
                            Jumlah Pesanan

                            <input
                                type="number"
                                name="quantity[]"
                                min="1"
                                value="<?= (int) $item['quantity'] ?>"
                                required
                            >
                        </label>

                        <label>Harga Dasar per PCS (Rp)
                            <input type="text" name="price_per_piece[]" inputmode="numeric"
                                   value="<?= e('Rp' . number_format((float)($item['price_per_piece'] ?? 0), 0, ',', '.')) ?>" required>
                        </label>
                        <label>Harga Kesepakatan / Nego per PCS (Rp)
                            <input type="text" name="negotiated_price_per_piece[]" inputmode="numeric"
                                   value="<?= $item['negotiated_price_per_piece'] === null ? '' : e('Rp' . number_format((float)$item['negotiated_price_per_piece'], 0, ',', '.')) ?>"
                                   placeholder="Opsional, jika ada negosiasi">
                        </label>
                        <label>Harga Acuan Warna per PCS (Rp)
                            <input type="text" name="color_price_base_per_piece[]" inputmode="numeric"
                                   value="<?= ($item['color_price_base_per_piece'] ?? null) !== null ? e('Rp' . number_format((float)$item['color_price_base_per_piece'], 0, ',', '.')) : (((float)($item['color_extra_per_piece'] ?? 0) > 0) ? e('Rp' . number_format((float)($item['negotiated_price_per_piece'] ?? $item['price_per_piece'] ?? 0), 0, ',', '.')) : '') ?>"
                                   placeholder="Kosongkan jika tidak memakai warna">
                        </label>
                        <p class="note-money-hint">Isi harga acuan warna hanya jika pesanan memakai warna. Hijau +30%, Biru +60% dari harga acuan ini. Hitam, Merah, dan Kuning tanpa tambahan. Jika tidak memakai warna, kosongkan harga dan pilih “Tanpa warna”.</p>

                        <label>Warna Kepalaan
                            <select name="head_color[]">
                                <option value="">Tanpa warna</option>
                                <?php foreach (['Hitam','Merah','Hijau','Biru','Kuning'] as $c): ?>
                                    <option value="<?=e($c)?>" <?=($item['head_color'] ?? '')===$c?'selected':''?>><?=e($c)?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>

                        <label>Warna Full Body
                            <select name="body_color[]">
                                <option value="">Tanpa warna</option>
                                <?php foreach (['Hitam','Merah','Hijau','Biru','Kuning'] as $c): ?>
                                    <option value="<?=e($c)?>" <?=($item['body_color'] ?? '')===$c?'selected':''?>><?=e($c)?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>

                    </div>

                <?php endforeach; ?>

            <?php endif; ?>


            <button
                type="submit"
                class="btn primary"
                <?= empty($items) ? 'disabled' : '' ?>
            >
                Simpan Koreksi Nota
            </button>

        </form>


    <?php else: ?>


        <table>

            <thead>

                <tr>

                    <th>Produk</th>
                    <th>Jumlah</th>
                    <th>Satuan</th>
                    <th>Harga Dasar/PCS</th>
                    <th>Harga per M¹/M²</th>
                    <th>Total</th>
                    <th>Warna Kepalaan</th>
                    <th>Warna Full Body</th>

                </tr>

            </thead>


            <tbody>

                <?php foreach ($items as $item): ?>

                    <tr>

                        <td>
                            <?= e($item['code'] . ' - ' . $item['name']) ?>
                        </td>

                        <td>
                            <?= (int) $item['quantity'] ?>
                        </td>

                        <td><?= e($item['unit']) ?></td>
                        <td><?= e(rupiah((float)($item['price_per_piece'] ?? 0))) ?><?= $item['negotiated_price_per_piece'] === null ? '' : ' (Nego: '.e(rupiah((float)$item['negotiated_price_per_piece'])).')' ?></td>
                        <td><?= e(rupiah((float)($item['price_per_unit'] ?? 0))) ?></td>
                        <td><?= e(rupiah((float)($item['line_total'] ?? 0))) ?></td>
                        <td><?= e($item['head_color'] ?: 'Tanpa warna') ?></td>
                        <td><?= e($item['body_color'] ?: 'Tanpa warna') ?></td>

                    </tr>

                <?php endforeach; ?>

            </tbody>

        </table>


        <p class="hint">

            Nota sudah masuk tahap pengiriman atau penerimaan.
            Koreksi melalui halaman ini sudah ditutup.

        </p>

    <?php endif; ?>

</section>


<!-- =================================================
     NAVIGASI KEMBALI
================================================== -->

<div class="note-detail-actions">
    <a class="btn primary" href="note_print.php?id=<?= $id ?>" target="_blank" rel="noopener">Pratinjau / Cetak Nota</a>
    <a class="btn" href="note_export_excel.php?id=<?= $id ?>">Unduh Excel Nota</a>
    <a href="notes.php?history=1" class="btn">Kembali ke Riwayat Nota</a>
</div>


<script src="assets/note-money.js?v=20261117"></script>
<?php require 'includes/footer.php'; ?>
