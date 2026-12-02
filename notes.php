
<?php
require_once 'config/database.php';
require_once 'includes/schema_compat.php';
ensure_note_schema($pdo);
require_once 'includes/auth.php';
require_once 'includes/stock_helpers.php';

require_role('owner');

// Pastikan riwayat Owner dan daftar Gudang membaca permintaan dari sumber data yang sama.
sync_client_note_requests($pdo);

// Tentukan halaman yang sedang dibuka.
$isHistory = isset($_GET['history']) && $_GET['history'] === '1';

// Validasi tanggal.
function validNoteDate($date) {
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    return $d && $d->format('Y-m-d') === $date;
}

// =====================================================
// PROSES FORM POST
// =====================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verify_csrf();

    $action = $_POST['action'] ?? '';

    try {

        // ---------------------------------------------
        // 1. MEMBUAT NOTA BARU
        // ---------------------------------------------

        if ($action === 'create') {

            $number = trim($_POST['note_number'] ?? '');
            $client = trim($_POST['client_name'] ?? '');
            $projectName = trim($_POST['project_name'] ?? '');
            $date = $_POST['note_date'] ?? '';

            $pids = $_POST['product_id'] ?? [];
            $qtys = $_POST['quantity'] ?? [];
            $headColors = $_POST['head_color'] ?? [];
            $bodyColors = $_POST['body_color'] ?? [];
            $pricesPerPiece = $_POST['price_per_piece'] ?? [];
            $negotiatedPrices = $_POST['negotiated_price_per_piece'] ?? [];
            $colorPriceBases = $_POST['color_price_base_per_piece'] ?? [];

            if (
                $number === '' ||
                $client === '' ||
                $projectName === '' ||
                !validNoteDate($date) ||
                !is_array($pids) ||
                !is_array($qtys) ||
                !is_array($headColors) || !is_array($bodyColors) ||
                !is_array($pricesPerPiece) || !is_array($negotiatedPrices) || !is_array($colorPriceBases) ||
                count($pids) < 1 ||
                count($pids) !== count($qtys) ||
                count($pids) !== count($headColors) ||
                count($pids) !== count($bodyColors) ||
                count($pids) !== count($pricesPerPiece) || count($pids) !== count($negotiatedPrices) || count($pids) !== count($colorPriceBases)
            ) {
                throw new RuntimeException(
                    'Lengkapi nomor nota, nama klien, nama proyek/alamat, tanggal, dan detail produk.'
                );
            }

            // Validasi produk dan jumlah sebelum transaksi.
            // Ambil juga jenis produk dan nilai konversi dari Master Produk.
            // Nilai ini dibutuhkan untuk menghitung M² (Paving Stone) atau M¹ (Kanstein).
            $checkProduct = $pdo->prepare(
                "SELECT id, product_type, pieces_per_m2, pieces_per_m1, name, code
                 FROM products
                 WHERE id = ? AND is_active = 1
                 LIMIT 1"
            );

            $details = [];

            foreach ($pids as $i => $pid) {

                $pid = filter_var($pid, FILTER_VALIDATE_INT);
                $qty = filter_var($qtys[$i], FILTER_VALIDATE_INT);

                if (!$pid || !$qty || $qty < 1) {
                    throw new RuntimeException(
                        'Produk dan jumlah pesanan tidak valid.'
                    );
                }

                $checkProduct->execute([$pid]);
                $product = $checkProduct->fetch();

                if (!$product) {
                    throw new RuntimeException(
                        'Produk tidak ditemukan atau sudah tidak aktif.'
                    );
                }

                $priceRaw = preg_replace('/\D+/', '', (string)($pricesPerPiece[$i] ?? ''));
                $negoInput = trim((string)($negotiatedPrices[$i] ?? ''));
                $negoRaw = $negoInput === '' ? null : preg_replace('/\D+/', '', $negoInput);
                if ($negoRaw !== null && (!is_numeric($negoRaw) || (float)$negoRaw <= 0)) throw new RuntimeException('Harga kesepakatan harus lebih dari nol.');
                $effectivePrice = $negoRaw === null ? (float)$priceRaw : (float)$negoRaw;
                $colorBaseRaw = trim((string)($colorPriceBases[$i] ?? ''));
                $colorBase = $colorBaseRaw === '' ? 0.0 : (float)preg_replace('/\D+/', '', $colorBaseRaw);
                if (!is_numeric($priceRaw) || (float)$priceRaw <= 0) {
                    throw new RuntimeException('Harga per PCS harus diisi lebih dari nol.');
                }
                $isPaving = (($product['product_type'] ?? '') !== 'Kanstein');
                $head = trim((string)$headColors[$i]);
                $body = trim((string)$bodyColors[$i]);
                $rawRatio = $isPaving
                    ? ($product['pieces_per_m2'] ?? null)
                    : ($product['pieces_per_m1'] ?? null);
                $ratio = ($rawRatio !== null && $rawRatio !== '') ? (float)$rawRatio : 0.0;
                if ($ratio <= 0) {
                    $unitLabel = $isPaving ? 'PCS per M²' : 'PCS per M¹';
                    $productLabel = trim(($product['code'] ?? '') . ' - ' . ($product['name'] ?? ''), ' -');
                    throw new RuntimeException(
                        'Konversi ' . $unitLabel . ' untuk produk ' . $productLabel .
                        ' belum diisi. Lengkapi konversinya di Master Data Produk, lalu coba buat nota kembali.'
                    );
                }

                $allowedColors = ['', 'Hitam', 'Merah', 'Hijau', 'Biru', 'Kuning'];
                $head = trim((string)$headColors[$i]);
                $body = trim((string)$bodyColors[$i]);
                if (!in_array($head, $allowedColors, true) || !in_array($body, $allowedColors, true)) {
                    throw new RuntimeException('Pilihan warna tidak valid.');
                }
                // Warna bersifat opsional. Jika dipilih, tarif tertinggi yang dipilih menjadi tambahan harga.
                $colorRate = in_array('Biru', [$head, $body], true) ? 0.60 : (in_array('Hijau', [$head, $body], true) ? 0.30 : 0.0);
                if ($colorRate > 0 && $colorBase <= 0) {
                    throw new RuntimeException('Isi Harga Acuan Warna per PCS jika memilih warna Hijau atau Biru. Jika produk tanpa warna, biarkan pilihan warna dan harga acuan tetap kosong.');
                }
                $colorExtra = round($colorBase * $colorRate);
                $details[] = [
                    'product_id' => $pid,
                    'quantity' => $qty,
                    'head_color' => $head !== '' ? $head : null,
                    'body_color' => $body !== '' ? $body : null,
                    'price_per_piece' => (float)$priceRaw,
                    'negotiated_price_per_piece' => $negoRaw === null ? null : (float)$negoRaw,
                    'color_extra_per_piece' => $colorExtra,
                    'color_price_base_per_piece' => $colorBase > 0 ? $colorBase : null,
                    'pcs_per_unit' => $ratio,
                    'price_per_unit' => ($effectivePrice + $colorExtra) * $ratio,
                    'line_total' => $qty * ($effectivePrice + $colorExtra)
                ];
            }

            // Cek nomor nota lebih awal agar pengguna mendapat pesan yang jelas,
            // bukan pesan teknis dari database ketika nomor sudah pernah dipakai.
            $checkNoteNumber = $pdo->prepare(
                "SELECT id FROM client_notes WHERE note_number = ? LIMIT 1"
            );
            $checkNoteNumber->execute([$number]);
            if ($checkNoteNumber->fetchColumn()) {
                throw new RuntimeException(
                    'Nomor nota ' . $number . ' sudah pernah digunakan. Silakan periksa kembali nomor nota atau gunakan nomor lain.'
                );
            }

            // Upload lampiran nota.
            $attachment = upload_file(
                $_FILES['attachment'] ?? [],
                ['jpg', 'jpeg', 'png', 'pdf'],
                5 * 1024 * 1024,
                __DIR__ . '/uploads/client_notes'
            );

            $attachmentPath = $attachment
                ? 'uploads/client_notes/' . $attachment
                : null;

            // Hasil OCR disimpan hanya bila berasal dari scan resmi dalam sesi yang sama
            // DAN berkas yang akhirnya disimpan sama dengan berkas yang dipindai.
            $scan = $_SESSION['ocr_scan'] ?? null;
            $ocrScan = null;
            if ($attachmentPath && is_array($scan) &&
                hash_equals((string)($scan['token'] ?? ''), (string)($_POST['ocr_scan_token'] ?? '')) &&
                (time() - (int)($scan['at'] ?? 0)) <= 900 &&
                is_file(__DIR__ . '/' . $attachmentPath) &&
                hash_equals((string)($scan['sha256'] ?? ''), hash_file('sha256', __DIR__ . '/' . $attachmentPath))) {
                $ocrScan = $scan;
            }

            if ($ocrScan !== null && ($_POST['ocr_applied'] ?? '0') !== '1') {
                throw new RuntimeException(
                    'Hasil OCR sudah tersedia. Tekan “Masukkan Hasil ke Form”, periksa dan koreksi datanya pada halaman ini, lalu kirim nota.'
                );
            }

            // Simpan nota dan detail secara transaksional.
            $pdo->beginTransaction();

            $stmt = $pdo->prepare(
                "INSERT INTO client_notes
                (
                    note_number,
                    client_name,
                    project_name,
                    note_date,
                    attachment_path,
                    status,
                    created_by,
                    owner_notes
                )
                VALUES (?, ?, ?, ?, ?, 'sent', ?, ?)"
            );

            $stmt->execute([
                $number,
                $client,
                $projectName,
                $date,
                $attachmentPath,
                $_SESSION['user_id'],
                trim($_POST['owner_notes'] ?? '')
            ]);

            $noteId = (int) $pdo->lastInsertId();

            $insertItem = $pdo->prepare(
                "INSERT INTO client_note_items
                (client_note_id, product_id, quantity, head_color, body_color, notes,
                 price_per_piece, negotiated_price_per_piece, color_price_base_per_piece, color_extra_per_piece, pcs_per_unit, price_per_unit, line_total)
                VALUES (?, ?, ?, ?, ?, '', ?, ?, ?, ?, ?, ?, ?)"
            );

            foreach ($details as $detail) {

                $insertItem->execute([
                    $noteId,
                    $detail['product_id'],
                    $detail['quantity'],
                    $detail['head_color'],
                    $detail['body_color'],
                    $detail['price_per_piece'],
                    $detail['negotiated_price_per_piece'],
                    $detail['color_price_base_per_piece'],
                    $detail['color_extra_per_piece'],
                    $detail['pcs_per_unit'],
                    $detail['price_per_unit'],
                    $detail['line_total']
                ]);

                // Setiap detail nota langsung menjadi satu permintaan Gudang.
                // Status draft berarti menunggu persetujuan/pemeriksaan Gudang.
                // Stok dan kebutuhan Produksi belum diubah pada tahap ini.
                $noteItemId = (int)$pdo->lastInsertId();
                $createGoodsRequest = $pdo->prepare(
                    "INSERT INTO goods_requests
                     (document_number, document_date, product_id, quantity, status,
                      created_by, notes, client_note_item_id, received_note_at)
                     VALUES (?, ?, ?, ?, 'draft', ?, ?, ?, NOW())"
                );
                $createGoodsRequest->execute([
                    $number,
                    $date,
                    $detail['product_id'],
                    $detail['quantity'],
                    (int)$_SESSION['user_id'],
                    'Pesanan klien ' . $number . ' – ' . $client .
                        ($projectName !== '' ? ' | Proyek: ' . $projectName : ''),
                    $noteItemId
                ]);
            }

            // Catat waktu pengiriman nota ke alur Gudang.
            $pdo->prepare(
                "UPDATE client_notes SET sent_at=NOW() WHERE id=?"
            )->execute([$noteId]);

            if ($ocrScan !== null) {
                $extractedJson = json_encode($ocrScan['normalized'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $rawPayload = json_encode($ocrScan['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $provider = $ocrScan['mode'] === 'simulation' ? 'Simulasi' : 'Pina';
                $pdo->prepare(
                    "INSERT INTO ocr_results (client_note_id, provider, status, extracted_json, raw_payload)
                     VALUES (?, ?, 'received', ?, ?)"
                )->execute([$noteId, $provider, $extractedJson, $rawPayload]);
                $pdo->prepare(
                    "UPDATE client_notes SET ocr_provider=?, ocr_status='received', ocr_payload=? WHERE id=?"
                )->execute([$provider, $extractedJson, $noteId]);
            }

            $pdo->commit();
            unset($_SESSION['ocr_scan']);

            flash(
                'Nota berhasil dikirim. Permintaan barang langsung masuk ke daftar Gudang dan menunggu persetujuan Gudang. Hasil OCR yang digunakan sudah dapat diperiksa pada form yang sama.',
                'success'
            );

            redirect('notes.php?history=1');
        }

        // ---------------------------------------------
        // 2. VERIFIKASI NOTA
        // ---------------------------------------------

        elseif ($action === 'verify') {

            $id = (int) ($_POST['id'] ?? 0);

            $stmt = $pdo->prepare(
                "UPDATE client_notes
                 SET status = 'verified',
                     verified_by = ?,
                     verified_at = NOW()
                 WHERE id = ?
                 AND status IN ('draft', 'ocr_received', 'reviewed')"
            );

            $stmt->execute([
                $_SESSION['user_id'],
                $id
            ]);

            if (!$stmt->rowCount()) {
                throw new RuntimeException(
                    'Nota tidak ditemukan atau tidak dapat diverifikasi.'
                );
            }

            flash('Nota berhasil diverifikasi.');

            redirect('notes.php?history=1');
        }

        // ---------------------------------------------
        // 3. KIRIM NOTA KE GUDANG
        // ---------------------------------------------

        elseif ($action === 'send') {

            $id = (int) ($_POST['id'] ?? 0);
            if ($id < 1) {
                throw new RuntimeException('Nota yang akan dikirim tidak valid.');
            }

            $pdo->beginTransaction();
            $lockNote = $pdo->prepare("SELECT * FROM client_notes WHERE id=? FOR UPDATE");
            $lockNote->execute([$id]);
            $note = $lockNote->fetch();

            if (!$note || $note['status'] !== 'verified') {
                throw new RuntimeException('Nota harus diperiksa dan diverifikasi Owner sebelum dikirim ke Gudang.');
            }

            $itemStmt = $pdo->prepare(
                "SELECT i.*, p.product_type, p.pieces_per_m2, p.pieces_per_m1
                 FROM client_note_items i
                 JOIN products p ON p.id=i.product_id
                 WHERE i.client_note_id=? ORDER BY i.id ASC FOR UPDATE"
            );
            $itemStmt->execute([$id]);
            $noteItems = $itemStmt->fetchAll();
            if (!$noteItems) {
                throw new RuntimeException('Nota belum memiliki rincian produk.');
            }

            $insertRequest = $pdo->prepare(
                "INSERT INTO goods_requests
                 (document_number, document_date, product_id, quantity, status, created_by,
                  notes, client_note_item_id, received_note_at)
                 VALUES (?, ?, ?, ?, 'waiting', ?, ?, ?, NOW())"
            );

            foreach ($noteItems as $item) {
                // Idempotensi: satu baris nota hanya boleh membuat satu permintaan gudang.
                $existing = $pdo->prepare("SELECT id FROM goods_requests WHERE client_note_item_id=? LIMIT 1 FOR UPDATE");
                $existing->execute([(int)$item['id']]);
                if ($existing->fetchColumn()) {
                    continue;
                }

                $productId = (int)$item['product_id'];
                $balance = ensure_stock_row($pdo, $productId);

                $allocatedStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(quantity-shipped_quantity),0)
                     FROM goods_requests
                     WHERE product_id=?
                       AND (status IN ('verified','partial')
                         OR (status='in_progress' AND EXISTS (
                            SELECT 1 FROM finishing_requests fr
                            WHERE fr.goods_request_id=goods_requests.id
                              AND fr.status NOT IN ('verified','cancelled')
                         )))"
                );
                $allocatedStmt->execute([$productId]);
                $available = max(0, $balance - (int)$allocatedStmt->fetchColumn());

                $insertRequest->execute([
                    $note['note_number'],
                    $note['note_date'],
                    $productId,
                    (int)$item['quantity'],
                    (int)$_SESSION['user_id'],
                    'Pesanan klien ' . $note['note_number'] . ' – ' . $note['client_name'],
                    (int)$item['id']
                ]);
                $goodsRequestId = (int)$pdo->lastInsertId();

                // Alokasi otomatis FIFO: bila stok mencukupi, permintaan langsung siap diproses.
                // Bila belum cukup, sistem membuat kekurangan produksi berdasarkan stok bebas setelah alokasi.
                allocate_stock_to_waiting_requests(
                    $pdo, $productId, $balance, (int)$_SESSION['user_id']
                );

                $statusStmt = $pdo->prepare("SELECT status FROM goods_requests WHERE id=? FOR UPDATE");
                $statusStmt->execute([$goodsRequestId]);
                $newRequestStatus = $statusStmt->fetchColumn();

                if ($newRequestStatus === 'waiting') {
                    $reservedStmt = $pdo->prepare(
                        "SELECT COALESCE(SUM(quantity-shipped_quantity),0)
                         FROM goods_requests
                         WHERE product_id=?
                           AND (status IN ('verified','partial')
                             OR (status='in_progress' AND EXISTS (
                                SELECT 1 FROM finishing_requests fr
                                WHERE fr.goods_request_id=goods_requests.id
                                  AND fr.status NOT IN ('verified','cancelled')
                             )))"
                    );
                    $reservedStmt->execute([$productId]);
                    $freeStock = max(0, $balance - (int)$reservedStmt->fetchColumn());
                    $shortage = max(1, (int)$item['quantity'] - $freeStock);

                    $pdo->prepare(
                        "INSERT INTO production_requests
                         (goods_request_id, product_id, shortage_quantity, status, created_by)
                         VALUES (?, ?, ?, 'open', ?)"
                    )->execute([
                        $goodsRequestId, $productId, $shortage, (int)$_SESSION['user_id']
                    ]);
                }
            }

            $update = $pdo->prepare(
                "UPDATE client_notes
                 SET status='received', sent_at=NOW(), received_at=NOW()
                 WHERE id=? AND status='verified'"
            );
            $update->execute([$id]);

            $pdo->commit();

            flash('Nota berhasil dikirim. Permintaan Gudang dan kebutuhan Produksi sudah dibuat otomatis tanpa input ulang atau verifikasi penerimaan nota.');
            redirect('notes.php?history=1');
        }

        // ---------------------------------------------
        // 4. KOREKSI HASIL OCR PINA
        // ---------------------------------------------

        elseif ($action === 'correct_ocr') {

            $id = (int) ($_POST['id'] ?? 0);

            $client = trim($_POST['client_name'] ?? '');
            $number = trim($_POST['note_number'] ?? '');
            $date = $_POST['note_date'] ?? '';

            if (
                $id < 1 ||
                $client === '' ||
                $number === '' ||
                !validNoteDate($date)
            ) {
                throw new RuntimeException(
                    'Data koreksi OCR belum lengkap atau tidak valid.'
                );
            }

            $stmt = $pdo->prepare(
                "UPDATE client_notes
                 SET client_name = ?,
                     note_number = ?,
                     note_date = ?,
                     status = 'reviewed'
                 WHERE id = ?
                 AND status IN ('ocr_received', 'draft', 'reviewed')"
            );

            $stmt->execute([
                $client,
                $number,
                $date,
                $id
            ]);

            if (!$stmt->rowCount()) {

                // Pastikan nota memang masih dapat dikoreksi.
                $check = $pdo->prepare(
                    "SELECT id FROM client_notes
                     WHERE id = ?
                     AND status IN ('ocr_received', 'draft', 'reviewed')"
                );

                $check->execute([$id]);

                if (!$check->fetch()) {
                    throw new RuntimeException(
                        'Nota tidak ditemukan atau tidak dapat dikoreksi.'
                    );
                }
            }

            flash('Koreksi hasil pembacaan OCR berhasil disimpan.');

            redirect('notes.php?history=1');
        }

        else {

            throw new RuntimeException(
                'Aksi yang diminta tidak dikenal.'
            );
        }

    } catch (Throwable $e) {

        // Detail teknis dicatat di log XAMPP agar penyebab SQL sebenarnya bisa dilacak.
        error_log('[Merriena Jaya][notes.php][' . ($action ?: 'unknown') . '] ' .
            get_class($e) . ': ' . $e->getMessage());

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        flash(friendly_error_message($e), 'error');

        redirect($isHistory ? 'notes.php?history=1' : 'notes.php');
    }
}

// =====================================================
// AMBIL DATA PRODUK
// =====================================================

$products = $pdo->query(
    "SELECT id, code, product_type, name, size, concrete_grade, unit,
            pieces_per_m2, pieces_per_m1
     FROM products
     WHERE is_active = 1
     ORDER BY name ASC"
)->fetchAll();

// =====================================================
// AMBIL RIWAYAT NOTA JIKA HALAMAN HISTORY
// =====================================================

$notes = [];

if ($isHistory) {

    $notes = $pdo->query(
        "SELECT cn.*,
                COUNT(gr.id) AS request_count,
                COALESCE(SUM(gr.quantity),0) AS ordered_quantity,
                COALESCE(SUM(gr.shipped_quantity),0) AS shipped_quantity,
                COALESCE(SUM(CASE WHEN gr.status='draft' THEN 1 ELSE 0 END),0) AS waiting_warehouse_approval,
                COALESCE(SUM(CASE WHEN gr.status='waiting' THEN 1 ELSE 0 END),0) AS waiting_production,
                COALESCE(SUM(CASE WHEN gr.status='in_progress' THEN 1 ELSE 0 END),0) AS processing_requests,
                COALESCE(SUM(CASE WHEN gr.status='verified' THEN 1 ELSE 0 END),0) AS ready_requests,
                COALESCE(SUM(CASE WHEN gr.status='fulfilled' THEN 1 ELSE 0 END),0) AS fulfilled_requests,
                (SELECT GROUP_CONCAT(
                    CONCAT(COALESCE(p.code, ''), ' - ', p.name, ' (', cni.quantity, ' PCS)')
                    ORDER BY cni.id SEPARATOR '; '
                 )
                 FROM client_note_items cni
                 JOIN products p ON p.id = cni.product_id
                 WHERE cni.client_note_id = cn.id) AS product_details
         FROM client_notes cn
         LEFT JOIN client_note_items cni ON cni.client_note_id=cn.id
         LEFT JOIN goods_requests gr ON gr.client_note_item_id=cni.id
         GROUP BY cn.id
         ORDER BY cn.id DESC"
    )->fetchAll();
}

// =====================================================
// JUDUL HALAMAN
// =====================================================

$page_title = $isHistory
    ? 'Riwayat Nota'
    : 'Pembuatan Nota';

require 'includes/header.php';

?>

<div class="page-title">

    <div>

        <h1>
            <?= $isHistory ? 'Riwayat Nota' : 'Pembuatan Nota' ?>
        </h1>

        <p>
            <?php if ($isHistory): ?>

                Daftar nota pesanan klien dan perkembangan pemenuhan oleh Gudang serta Produksi.

            <?php else: ?>

                Catat nota fisik klien. Setelah dikirim, permintaan barang otomatis masuk ke Gudang untuk diperiksa.

            <?php endif; ?>
        </p>

    </div>

</div>


<?php if (!$isHistory): ?>

<!-- =================================================
     HALAMAN PEMBUATAN NOTA
================================================== -->

<section class="panel">

    <h2>Buat Nota Pesanan Klien</h2>

    <form method="POST" enctype="multipart/form-data" id="clientNoteForm">

        <?php csrf_field(); ?>

        <input
            type="hidden"
            name="action"
            value="create"
        >

        <div class="formgrid">

            <label>
                Nomor Nota

                <input
                    type="text"
                    name="note_number"
                    maxlength="80"
                    required
                >
            </label>


            <label>
                Nama Klien

                <input
                    type="text"
                    name="client_name"
                    maxlength="160"
                    required
                >
            </label>


            <label>
                Nama Proyek / Alamat Pengerjaan

                <input type="text" name="project_name" maxlength="200" required
                       placeholder="Contoh: Proyek Gacoan Makroman">
            </label>

            <label>
                Tanggal Nota

                <input
                    type="date"
                    name="note_date"
                    required
                >
            </label>


            <label>
                Scan Nota / Invoice

                <input
                    type="file"
                    id="noteAttachment"
                    name="attachment"
                    accept=".jpg,.jpeg,.png,.pdf"
                >

                <small>
                    Format JPG, JPEG, PNG, atau PDF.
                    Maksimal 5 MB. Periksa kembali foto/berkas sebelum nota dikirim.
                </small>
            </label>
            <div id="noteAttachmentPreview" class="file-preview" hidden>
                    <div class="file-preview-heading">Pratinjau nota / invoice</div>
                    <img id="noteAttachmentImage" alt="Pratinjau foto nota" hidden>
                    <div id="noteAttachmentPdf" class="pdf-preview" hidden>
                        <span aria-hidden="true">PDF</span>
                        <span id="noteAttachmentName"></span>
                        <small>File PDF dipilih. Tekan “Lihat Berkas” untuk memeriksanya.</small>
                    </div>
                <a id="noteAttachmentOpen" class="btn small" href="#" target="_blank" rel="noopener">Lihat Berkas</a>
            </div>

        </div>

        <div class="ocr-scan-box">
            <div class="ocr-scan-head">
                <div>
                    <h3>Baca Nota dengan OCR</h3>
                    <p class="hint">Pilih foto/scan nota, klik Baca Nota, lalu periksa hasilnya di bagian ini. Setelah diterapkan ke form, koreksi jika perlu. Tidak perlu membuka halaman verifikasi terpisah.</p>
                </div>
                <button type="button" id="runOcr" class="btn">Baca Nota dengan OCR</button>
            </div>
            <input type="hidden" id="ocrScanToken" name="ocr_scan_token" value="">
            <input type="hidden" id="ocrApplied" name="ocr_applied" value="0">
            <div id="ocrScanNotice" role="status" aria-live="polite" class="ocr-scan-notice" hidden></div>
            <div id="ocrScanResults" hidden>
                <h4>Hasil pembacaan nota – periksa sebelum dikirim</h4>
                <p class="hint">Cocokkan nomor, tanggal, nama klien, proyek, produk, warna, dan jumlah dengan nota fisik. Perbaiki langsung pada form ini sebelum menekan Kirim Nota.</p>
                <div id="ocrResultSummary"></div>
                <button type="button" id="applyOcr" class="btn small">Masukkan Hasil ke Form</button>
            </div>
        </div>

        <h3>Detail Pesanan</h3>


        <div id="items">

            <div class="formgrid note-item note-price-grid">

                <label>
                    Produk

                    <select name="product_id[]" required>
                        <option value="">-- Pilih Produk --</option>

                        <?php foreach ($products as $p): ?>

                            <option value="<?= (int) $p['id'] ?>"
                                data-type="<?= e($p['product_type'] ?? 'Paving Stone') ?>"
                                data-m2="<?= e($p['pieces_per_m2'] ?? '') ?>"
                                data-m1="<?= e($p['pieces_per_m1'] ?? '') ?>"
                                data-unit="<?= e(($p['product_type'] ?? '') === 'Kanstein' ? 'M¹' : 'M²') ?>">

                                <?= e(
                                    (($p['product_type'] ?? '') === 'Kanstein' ? 'Kanstein' : (($p['product_type'] ?? '') === 'Grassblock' ? 'Grassblock' : 'Paving Stone')) .
                                    ' | ' . $p['name'] .
                                    ' (' . $p['code'] . ')' .
                                    (!empty($p['size']) ? ' | ' . $p['size'] : '')
                                ) ?>

                            </option>

                        <?php endforeach; ?>

                    </select>

                </label>


                <label>
                    Jumlah Pesanan (PCS)

                    <input type="number" name="quantity[]" min="1" step="1" required>
                </label>

                <label>
                    Harga Dasar per PCS (Rp)
                    <input type="text" name="price_per_piece[]" inputmode="numeric"
                           placeholder="Ketik harga, contoh: 18000" required>
                </label>

                <label>Harga Kesepakatan / Nego per PCS (Rp)
                    <input type="text" name="negotiated_price_per_piece[]" inputmode="numeric"
                           placeholder="Opsional, jika ada negosiasi">

                </label>

                <label>Harga Acuan Warna per PCS (Rp)
                    <input type="text" name="color_price_base_per_piece[]" inputmode="numeric"
                           placeholder="Kosongkan jika tidak memakai warna">
                </label>
                <p class="note-money-hint">Isi harga acuan warna hanya jika pesanan memakai warna. Hijau dihitung +30% dan Biru +60% dari harga acuan ini. Hitam, Merah, dan Kuning tidak menambah harga. Jika tidak memakai warna, biarkan harga ini kosong dan pilih “Tanpa warna”.</p>

                <div class="note-price-preview" aria-live="polite">
                    Pilih produk dan isi jumlah serta harga untuk melihat konversi dan total.
                </div>

                <label>Warna Kepalaan
                    <select name="head_color[]">
                        <option value="">Tanpa warna</option>
                        <?php foreach (['Hitam','Merah','Hijau','Biru','Kuning'] as $c): ?>
                            <option value="<?=e($c)?>"><?=e($c)?></option>
                        <?php endforeach; ?>
                    </select>
                </label>

                <label>Warna Full Body
                    <select name="body_color[]">
                        <option value="">Tanpa warna</option>
                        <?php foreach (['Hitam','Merah','Hijau','Biru','Kuning'] as $c): ?>
                            <option value="<?=e($c)?>"><?=e($c)?></option>
                        <?php endforeach; ?>
                    </select>
                </label>

            </div>

        </div>


        <button
            type="button"
            class="btn small"
            onclick="addItem()"
        >
            + Tambah Produk
        </button>

        <div class="note-total-panel">
            <div><span>Perkiraan total nota</span><strong id="noteGrandTotal">Rp0</strong></div>
            <p id="noteGrandTotalWords">Terbilang: nol rupiah</p>
            <small>Harga ini untuk kelengkapan informasi nota dan rekap pesanan. Tidak mengubah nilai stok.</small>
        </div>


        <label>
            Catatan Owner

            <textarea
                name="owner_notes"
                placeholder="Catatan tambahan mengenai pesanan klien..."
            ></textarea>

        </label>


        <button
            type="submit"
            class="btn primary"
        >
            Kirim Nota ke Gudang
        </button>

    </form>


    <p class="hint">

        Periksa kembali data nota dan hasil OCR (jika digunakan) pada form ini sebelum dikirim.
        Setelah dikirim, permintaan otomatis muncul di akun Gudang dan menunggu persetujuan Gudang.

    </p>

</section>


<?php else: ?>

<!-- =================================================
     HALAMAN RIWAYAT NOTA
================================================== -->

<section class="panel">

    <h2>Daftar Riwayat Nota Klien</h2>

    <div style="overflow-x:auto;">

        <table>

            <thead>

                <tr>

                    <th>No.</th>
                    <th>Nomor Nota</th>
                    <th>Nama Klien</th>
                    <th>Proyek</th>
                    <th>Detail Pesanan Produk</th>
                    <th>Tanggal</th>
                    <th>Kemajuan Pengiriman</th>
                    <th>Status Nota</th>
                    <th>Status OCR</th>
                    <th>Aksi</th>

                </tr>

            </thead>


            <tbody>

                <?php if (empty($notes)): ?>

                    <tr>

                        <td colspan="10" style="text-align:center;">

                            Belum ada nota pesanan klien.

                        </td>

                    </tr>

                <?php else: ?>

                    <?php foreach ($notes as $i => $n): ?>

                        <tr>

                            <td>
                                <?= $i + 1 ?>
                            </td>


                            <td>
                                <?= e($n['note_number']) ?>
                            </td>


                            <td>
                                <?= e($n['client_name']) ?>
                            </td>
                            <td><?= e($n['project_name'] ?? '-') ?></td>
                        <td><?= e($n['product_details'] ?? 'Belum ada detail produk') ?></td>

                            <td>
                                <?= e($n['note_date']) ?>
                            </td>


                            <td>
                                <?php if ((int)$n['request_count'] > 0): ?>
                                    <?= number_format((int)$n['shipped_quantity'], 0, ',', '.') ?>
                                    / <?= number_format((int)$n['ordered_quantity'], 0, ',', '.') ?> PCS
                                <?php else: ?>
                                    Menunggu persetujuan Gudang
                                <?php endif; ?>
                            </td>

                            <td>
                                <?php
                                $noteStatusLabels = [
                                    'draft' => 'Menunggu pemeriksaan',
                                    'ocr_received' => 'Hasil OCR perlu diperiksa',
                                    'reviewed' => 'Sudah diperiksa',
                                    'verified' => 'Siap dikirim',
                                    'sent' => 'Terkirim – menunggu persetujuan Gudang',
                                    'received' => 'Permintaan Gudang dibuat otomatis',
                                    'completed' => 'Pesanan selesai dikirim',
                                    'cancelled' => 'Dibatalkan'
                                ];
                                ?>
                                <?php
                                $liveNoteStatus = $noteStatusLabels[$n['status']] ?? ucfirst(str_replace('_', ' ', $n['status']));
                                if ((int)$n['request_count'] > 0) {
                                    if ((int)$n['shipped_quantity'] >= (int)$n['ordered_quantity']) {
                                        $liveNoteStatus = 'Selesai dikirim';
                                    } elseif ((int)$n['waiting_warehouse_approval'] > 0) {
                                        $liveNoteStatus = 'Menunggu persetujuan Gudang';
                                    } elseif ((int)$n['waiting_production'] > 0) {
                                        $liveNoteStatus = 'Menunggu pemenuhan Produksi';
                                    } elseif ((int)$n['processing_requests'] > 0) {
                                        $liveNoteStatus = 'Sedang diproses';
                                    } elseif ((int)$n['ready_requests'] > 0) {
                                        $liveNoteStatus = 'Siap dikirim';
                                    }
                                }
                                ?>
                                <?= e($liveNoteStatus) ?>
                            </td>


                            <td>
                                <?php
                                $ocrLabels = [
                                    'not_sent' => 'Tidak menggunakan OCR',
                                    'pending' => 'Sedang dibaca',
                                    'received' => 'Hasil tersedia',
                                    'failed' => 'Pembacaan gagal'
                                ];
                                ?>
                                <?= e($ocrLabels[$n['ocr_status'] ?? 'not_sent'] ?? 'Tidak menggunakan OCR') ?>
                            </td>


                            <td>

                                <a
                                    href="note_detail.php?id=<?= (int) $n['id'] ?>"
                                    class="btn small"
                                >
                                    Detail
                                </a>


                                <?php if (in_array($n['status'], ['sent', 'received', 'completed'], true)): ?>
                                    <span class="status-pill">Sudah masuk Permintaan Gudang</span>
                                <?php else: ?>
                                    <span class="muted">Lihat detail nota</span>
                                <?php endif; ?>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

            </tbody>

        </table>

    </div>

</section>

<?php endif; ?>


<!-- =================================================
     JAVASCRIPT TAMBAH DETAIL PRODUK
================================================== -->

<?php if (!$isHistory): ?>

<script src="assets/note-money.js?v=20261117-color-optional"></script>
<script>

function addItem() {
    const box = document.getElementById('items');
    const original = box.querySelector('.note-item');
    const row = original.cloneNode(true);
    row.querySelectorAll('input').forEach(input => {
        input.value = '';
    });
    row.querySelectorAll('select').forEach(select => select.selectedIndex = 0);
    const preview = row.querySelector('.note-price-preview');
    if (preview) preview.textContent = 'Pilih produk dan isi jumlah serta harga untuk melihat konversi dan total.';
    box.appendChild(row);
}

document.addEventListener('input', event => {
    if (event.target.closest('.note-item')) {
        updateNoteItem(event.target.closest('.note-item'));
        updateNoteGrandTotal();
    }
});
document.addEventListener('change', event => {
    if (event.target.closest('.note-item')) {
        updateNoteItem(event.target.closest('.note-item'));
        updateNoteGrandTotal();
    }
});

function updateNoteItem(row) {
    const select = row.querySelector('select[name="product_id[]"]');
    const option = select && select.selectedOptions[0];
    const quantity = parseInt(row.querySelector('input[name="quantity[]"]').value || '0', 10);
    const price = parseFloat(((row.querySelector('input[name="negotiated_price_per_piece[]"]').value || row.querySelector('input[name="price_per_piece[]"]').value || '0')).replace(/\D/g,''));
    const colors = [...row.querySelectorAll('select[name="head_color[]"],select[name="body_color[]"]')].map(el => el.value);
    const colorBase = parseFloat((row.querySelector('input[name="color_price_base_per_piece[]"]')?.value || '').replace(/\D/g,'')) || 0;
    const rate = colors.includes('Biru') ? 0.60 : (colors.includes('Hijau') ? 0.30 : 0);
    const extra = Math.round(colorBase * rate);
    const preview = row.querySelector('.note-price-preview');
    if (!option || !option.value) {
        preview.textContent = 'Pilih produk dan isi jumlah serta harga untuk melihat konversi dan total.';
        return;
    }
    const isKanstein = option.dataset.type === 'Kanstein';
    const ratio = parseFloat(isKanstein ? option.dataset.m1 : option.dataset.m2);
    const unit = isKanstein ? 'M¹' : 'M²';
    if (!ratio || ratio <= 0) {
        preview.textContent = 'Konversi produk belum diatur di Master Data Produk.';
        return;
    }
    if (!quantity || !price || price < 0 || !Number.isFinite(price)) {
        preview.textContent = 'Isi jumlah dan harga per PCS untuk melihat perhitungan.';
        return;
    }
    const area = quantity / ratio;
    const unitPrice = (price + (Number.isFinite(extra) ? extra : 0)) * ratio;
    const total = quantity * (price + (Number.isFinite(extra) ? extra : 0));
    const money = value => 'Rp' + Math.round(value).toLocaleString('id-ID');
    preview.textContent = `${quantity.toLocaleString('id-ID')} PCS ≈ ${area.toLocaleString('id-ID',{minimumFractionDigits:0,maximumFractionDigits:2})} ${unit} × ${money(unitPrice)}/${unit} = ${money(total)} (harga berlaku ${money(price)}/PCS${extra > 0 ? ', tambahan warna '+money(extra)+'/PCS' : ''})`;
    updateNoteGrandTotal();
}
function updateNoteGrandTotal() {
    let total = 0;
    document.querySelectorAll('.note-item').forEach(row => {
        const qty = parseInt(row.querySelector('input[name="quantity[]"]').value || '0', 10);
        const price = parseFloat(((row.querySelector('input[name="negotiated_price_per_piece[]"]').value || row.querySelector('input[name="price_per_piece[]"]').value || '0')).replace(/\D/g,'')) || 0;
        const colors = [...row.querySelectorAll('select[name="head_color[]"],select[name="body_color[]"]')].map(el => el.value);
        const colorBase = parseFloat((row.querySelector('input[name="color_price_base_per_piece[]"]')?.value || '').replace(/\D/g,'')) || 0;
        const rate = colors.includes('Biru') ? 0.60 : (colors.includes('Hijau') ? 0.30 : 0);
        total += qty * (price + Math.round(colorBase * rate));
    });
    const money = 'Rp' + Math.round(total).toLocaleString('id-ID');
    const totalEl = document.getElementById('noteGrandTotal');
    const wordsEl = document.getElementById('noteGrandTotalWords');
    if (totalEl) totalEl.textContent = money;
    if (wordsEl) wordsEl.textContent = 'Terbilang: ' + terbilang(Math.round(total)) + ' rupiah';
}
function terbilang(n) {
    const angka = ['', 'satu', 'dua', 'tiga', 'empat', 'lima', 'enam', 'tujuh', 'delapan', 'sembilan', 'sepuluh', 'sebelas'];
    n = Math.floor(Math.abs(n));
    if (n < 12) return angka[n] || '';
    if (n < 20) return terbilang(n - 10) + ' belas';
    if (n < 100) return terbilang(Math.floor(n/10)) + ' puluh ' + terbilang(n%10);
    if (n < 200) return 'seratus ' + terbilang(n-100);
    if (n < 1000) return terbilang(Math.floor(n/100)) + ' ratus ' + terbilang(n%100);
    if (n < 2000) return 'seribu ' + terbilang(n-1000);
    if (n < 1000000) return terbilang(Math.floor(n/1000)) + ' ribu ' + terbilang(n%1000);
    if (n < 1000000000) return terbilang(Math.floor(n/1000000)) + ' juta ' + terbilang(n%1000000);
    if (n < 1000000000000) return terbilang(Math.floor(n/1000000000)) + ' miliar ' + terbilang(n%1000000000);
    return 'jumlah terlalu besar';
}
document.querySelectorAll('.note-item').forEach(updateNoteItem);
updateNoteGrandTotal();

</script>

<?php endif; ?>


<?php if (!$isHistory): ?>
<script>
(() => {
    const input = document.getElementById('noteAttachment');
    const preview = document.getElementById('noteAttachmentPreview');
    const image = document.getElementById('noteAttachmentImage');
    const pdf = document.getElementById('noteAttachmentPdf');
    const name = document.getElementById('noteAttachmentName');
    const open = document.getElementById('noteAttachmentOpen');
    let currentUrl = null;

    if (!input) return;
    input.addEventListener('change', () => {
        const file = input.files && input.files[0];
        if (currentUrl) URL.revokeObjectURL(currentUrl);
        currentUrl = null;
        image.hidden = true;
        pdf.hidden = true;
        preview.hidden = !file;
        if (!file) return;

        if (file.size > 5 * 1024 * 1024) {
            alert('Ukuran berkas melebihi 5 MB. Silakan pilih berkas yang lebih kecil.');
            input.value = '';
            preview.hidden = true;
            return;
        }
        currentUrl = URL.createObjectURL(file);
        open.href = currentUrl;
        name.textContent = file.name;
        if (file.type.startsWith('image/')) {
            image.src = currentUrl;
            image.hidden = false;
        } else if (file.type === 'application/pdf' || file.name.toLowerCase().endsWith('.pdf')) {
            pdf.hidden = false;
        } else {
            alert('Format berkas tidak didukung. Gunakan JPG, JPEG, PNG, atau PDF.');
            input.value = '';
            preview.hidden = true;
        }
    });
})();
</script>
<?php endif; ?>
<?php if (!$isHistory): ?>
<script>
(() => {
    const fileInput = document.getElementById('noteAttachment');
    const tokenInput = document.getElementById('ocrScanToken');
    const readButton = document.getElementById('runOcr');
    const applyButton = document.getElementById('applyOcr');
    const notice = document.getElementById('ocrScanNotice');
    const resultBox = document.getElementById('ocrScanResults');
    const resultSummary = document.getElementById('ocrResultSummary');
    const form = fileInput && fileInput.closest('form');
    if (!fileInput || !form || !readButton) return;
    form.addEventListener('submit', event => {
        if (tokenInput.value && document.getElementById('ocrApplied')?.value !== '1') {
            event.preventDefault();
            showNotice('Periksa hasil OCR terlebih dahulu. Tekan “Masukkan Hasil ke Form”, koreksi jika perlu, lalu kirim nota.', true);
            resultBox.hidden = false;
        }
    });
    let current = null;
    const showNotice = (message, isError = false) => {
        notice.hidden = false;
        notice.textContent = message;
        notice.classList.toggle('error', isError);
    };
    fileInput.addEventListener('change', () => {
        current = null;
        tokenInput.value = '';
        const appliedInput = document.getElementById('ocrApplied');
        if (appliedInput) appliedInput.value = '0';
        resultBox.hidden = true;
        notice.hidden = true;
    });
    readButton.addEventListener('click', async () => {
        if (!fileInput.files.length) {
            showNotice('Pilih foto atau PDF nota terlebih dahulu.', true);
            return;
        }
        const payload = new FormData();
        payload.append('csrf', form.querySelector('input[name="csrf"]').value);
        payload.append('attachment', fileInput.files[0]);
        const appliedInput = document.getElementById('ocrApplied');
        if (appliedInput) appliedInput.value = '0';
        readButton.disabled = true;
        readButton.textContent = 'Sedang membaca nota…';
        resultBox.hidden = true;
        try {
            const response = await fetch('ocr_scan.php', {method: 'POST', body: payload, credentials: 'same-origin'});
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message || 'OCR belum dapat dijalankan.');
            current = data;
            tokenInput.value = data.scan_token || '';
            const extracted = data.extracted || {};
            const lines = [
                ['Nomor Nota', extracted.document_number || '(tidak terbaca)'],
                ['Tanggal Nota', extracted.document_date || '(tidak terbaca)'],
                ['Nama Klien', extracted.client_name || '(tidak terbaca)'],
                ['Proyek / Alamat', extracted.project_name || '(periksa dan isi pada form jika tersedia)']
            ];
            const items = Array.isArray(extracted.items) ? extracted.items : [];
            items.forEach((item, i) => lines.push([
                'Produk ' + (i+1), (item.product_name || item.product_code || '(tidak terbaca)') +
                    ' — ' + (item.quantity || '?') + ' ' + (item.unit || 'PCS') +
                    (item.product_id ? '' : ' (pilih produk manual)')
            ]));
            resultSummary.replaceChildren();
            lines.forEach(([key, value]) => {
                const row = document.createElement('div');
                row.className = 'ocr-scan-result-line';
                const label = document.createElement('strong');
                label.textContent = key;
                const detail = document.createElement('span');
                detail.textContent = String(value);
                row.append(label, detail);
                resultSummary.appendChild(row);
            });
            resultBox.hidden = false;
            showNotice(data.message);
        } catch (error) {
            current = null;
            tokenInput.value = '';
            showNotice(error.message || 'Tidak dapat terhubung ke OCR. Isi nota secara manual.', true);
        } finally {
            readButton.disabled = false;
            readButton.textContent = 'Baca Nota dengan OCR';
        }
    });
    applyButton.addEventListener('click', () => {
        if (!current) return;
        const data = current.extracted || {};
        const setValue = (name, value) => {
            const input = form.querySelector('[name="' + name + '"]');
            if (input && value) input.value = value;
        };
        setValue('note_number', data.document_number);
        setValue('client_name', data.client_name);
        setValue('note_date', data.document_date);
        setValue('project_name', data.project_name);
        const appliedInput = document.getElementById('ocrApplied');
        if (appliedInput) appliedInput.value = '1';
        const items = Array.isArray(data.items) ? data.items : [];
        const box = document.getElementById('items');
        if (items.length) {
            const row = box.querySelector('.note-item');
            box.replaceChildren(row);
            items.forEach((item, index) => {
                if (index > 0) window.addItem();
                const itemRow = box.children[index];
                const selection = itemRow.querySelector('select[name="product_id[]"]');
                const quantity = itemRow.querySelector('input[name="quantity[]"]');
                selection.value = item.product_id ? String(item.product_id) : '';
                if (selection.selectedIndex < 0) selection.selectedIndex = 0;
                quantity.value = item.quantity || '';
            });
        }
        showNotice(current.mode === 'simulation'
            ? 'Data contoh simulasi dimasukkan ke form. Ganti sesuai nota asli, pilih produk, lalu periksa semua isian sebelum menyimpan.'
            : 'Hasil OCR dimasukkan ke form. Cocokkan dengan nota asli dan perbaiki jika diperlukan.');
    });
})();
</script>
<?php endif; ?>
<?php require 'includes/footer.php'; ?>
