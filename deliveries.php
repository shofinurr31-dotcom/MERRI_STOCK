
<?php

require_once 'config/database.php';
require_once 'includes/auth.php';

require_role('warehouse', 'owner');

$isOwner = role() === 'owner';


// =====================================================
// VALIDASI TANGGAL
// =====================================================

function validDeliveryDate($date)
{
    $d = DateTime::createFromFormat('!Y-m-d', $date);

    return $d && $d->format('Y-m-d') === $date;
}


// =====================================================
// PROSES POST
// =====================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if ($isOwner) {
        http_response_code(403);
        exit('Owner hanya dapat memantau Surat Jalan.');
    }

    verify_csrf();

    $action = $_POST['action'] ?? '';

    try {

        // =============================================
        // A. MEMBUAT DRAFT SURAT JALAN
        // =============================================

        if ($action === 'create') {

            $req = (int) ($_POST['goods_request_id'] ?? 0);
            $qtyInput = trim((string)($_POST['quantity'] ?? ''));
            $qty = $qtyInput === '' ? 0 : filter_var($qtyInput, FILTER_VALIDATE_INT);
            $number = trim($_POST['number'] ?? '');
            $recipient = trim($_POST['recipient'] ?? '');
            $date = $_POST['delivery_date'] ?? '';

            if ($req < 1 || $number === '' || strlen($number) > 50 ||
                strlen($recipient) > 160 || !validDeliveryDate($date) ||
                ($qty !== 0 && ($qty === false || $qty < 1))) {
                throw new RuntimeException('Data Surat Jalan belum lengkap atau tidak valid.');
            }

            $pdo->beginTransaction();

            // Baca produk permintaan, lalu kunci produk dan permintaan agar
            // pengiriman bersamaan tidak mengurangi stok secara ganda.
            $stmt = $pdo->prepare("SELECT product_id FROM goods_requests WHERE id = ?");
            $stmt->execute([$req]);
            $productId = (int)$stmt->fetchColumn();

            if ($productId < 1) {
                throw new RuntimeException('Permintaan barang tidak ditemukan.');
            }

            $stmt = $pdo->prepare("SELECT id FROM products WHERE id = ? FOR UPDATE");
            $stmt->execute([$productId]);
            if (!$stmt->fetch()) {
                throw new RuntimeException('Produk pada permintaan tidak ditemukan.');
            }

            $stmt = $pdo->prepare("SELECT * FROM goods_requests WHERE id = ? FOR UPDATE");
            $stmt->execute([$req]);
            $request = $stmt->fetch();

            if (!$request || !in_array($request['status'], ['verified', 'partial', 'waiting', 'in_progress'], true)) {
                throw new RuntimeException('Permintaan belum disetujui Gudang atau sudah selesai dikirim.');
            }

            $remaining = max(0, (int)$request['quantity'] - (int)$request['shipped_quantity']);
            if ($remaining < 1) {
                throw new RuntimeException('Pesanan ini sudah seluruhnya terkirim.');
            }

            // Jika jumlah tidak diubah, kirim sebanyak stok yang benar-benar tersedia,
            // maksimal sebesar sisa pesanan. Ini memungkinkan pesanan berstatus waiting
            // dikirim sebagian tanpa menunggu seluruh kekurangan diproduksi.

            $stmt = $pdo->prepare("SELECT id FROM delivery_notes WHERE number = ? LIMIT 1");
            $stmt->execute([$number]);
            if ($stmt->fetch()) {
                throw new RuntimeException('Nomor Surat Jalan sudah digunakan. Gunakan nomor lain.');
            }

            $stmt = $pdo->prepare("SELECT quantity FROM stocks WHERE product_id = ? FOR UPDATE");
            $stmt->execute([$productId]);
            $stockValue = $stmt->fetchColumn();
            $balance = ($stockValue === false) ? 0 : (int)$stockValue;

            $stmt = $pdo->prepare(
                "SELECT COALESCE(SUM(quantity - shipped_quantity), 0)
                 FROM goods_requests
                 WHERE product_id = ?
                   AND status IN ('verified', 'partial')
                   AND id <> ?"
            );
            $stmt->execute([$productId, $req]);
            $allocatedOther = (int)$stmt->fetchColumn();
            $available = max(0, $balance - $allocatedOther);
            $maxDeliverable = min($remaining, $available);
            $qty = ($qty === 0) ? $maxDeliverable : (int)$qty;

            if ($qty < 1) {
                throw new RuntimeException('Belum ada stok yang dapat dikirim untuk permintaan ini.');
            }
            if ($qty > $remaining) {
                throw new RuntimeException('Jumlah kirim tidak boleh melebihi sisa pesanan ' . $remaining . ' unit.');
            }
            if ($qty > $available) {
                throw new RuntimeException("Stok yang dapat dikirim saat ini hanya $available unit. Kurangi jumlah pengiriman.");
            }

            $newBalance = $balance - $qty;

            // Terbitkan langsung; tidak membuat status draft.
            $stmt = $pdo->prepare(
                "INSERT INTO delivery_notes
                    (number, goods_request_id, product_id, quantity, recipient,
                     delivery_date, status, created_by, issued_at)
                 VALUES (?, ?, ?, ?, ?, ?, 'issued', ?, NOW())"
            );
            $stmt->execute([
                $number, $req, $productId, $qty, $recipient, $date, $_SESSION['user_id']
            ]);
            $deliveryId = (int)$pdo->lastInsertId();

            $stmt = $pdo->prepare("UPDATE stocks SET quantity = ? WHERE product_id = ?");
            $stmt->execute([$newBalance, $productId]);

            $stmt = $pdo->prepare(
                "INSERT INTO stock_movements
                    (product_id, movement_type, quantity, balance_after, reference, note, created_by)
                 VALUES (?, 'OUT', ?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                $productId, $qty, $newBalance, 'SJ-' . $deliveryId,
                'Surat Jalan ' . $number, $_SESSION['user_id']
            ]);

            $sent = (int)$request['shipped_quantity'] + $qty;
            $newStatus = ($sent >= (int)$request['quantity']) ? 'fulfilled' : 'partial';

            $stmt = $pdo->prepare(
                "UPDATE goods_requests SET shipped_quantity = ?, status = ? WHERE id = ?"
            );
            $stmt->execute([$sent, $newStatus, $req]);

            if ($newStatus === 'fulfilled') {
                $stmt = $pdo->prepare(
                    "UPDATE production_requests
                     SET status = 'fulfilled'
                     WHERE goods_request_id = ? AND status <> 'cancelled'"
                );
                $stmt->execute([$req]);

                $noteLookup = $pdo->prepare(
                    "SELECT cni.client_note_id
                     FROM goods_requests gr
                     JOIN client_note_items cni ON cni.id = gr.client_note_item_id
                     WHERE gr.id = ?"
                );
                $noteLookup->execute([$req]);
                $clientNoteId = (int)($noteLookup->fetchColumn() ?: 0);

                if ($clientNoteId > 0) {
                    $check = $pdo->prepare(
                        "SELECT COUNT(*) AS total_items,
                                SUM(CASE WHEN gr.status = 'fulfilled' THEN 1 ELSE 0 END) AS completed_items
                         FROM client_note_items cni
                         LEFT JOIN goods_requests gr ON gr.client_note_item_id = cni.id
                         WHERE cni.client_note_id = ?"
                    );
                    $check->execute([$clientNoteId]);
                    $counts = $check->fetch(PDO::FETCH_ASSOC);

                    if ((int)($counts['total_items'] ?? 0) > 0 &&
                        (int)$counts['completed_items'] === (int)$counts['total_items']) {
                        $pdo->prepare(
                            "UPDATE client_notes SET status = 'completed'
                             WHERE id = ? AND status IN ('received', 'sent')"
                        )->execute([$clientNoteId]);
                    }
                }
            }

            $pdo->commit();

            flash(
                $newStatus === 'fulfilled'
                    ? 'Surat Jalan berhasil diterbitkan. Seluruh jumlah pesanan sudah terkirim.'
                    : 'Surat Jalan berhasil diterbitkan. Pengiriman tercatat; sisa pesanan masih dapat dikirim berikutnya.',
                'success'
            );

        }

        // =============================================
        // C. MENERBITKAN SURAT JALAN
        // =============================================

        elseif ($action === 'issue') {

            $id = (int) ($_POST['id'] ?? 0);

            if ($id < 1) {
                throw new RuntimeException(
                    'ID Surat Jalan tidak valid.'
                );
            }

            $pdo->beginTransaction();

            // Ambil referensi awal tanpa mengunci.
            $stmt = $pdo->prepare(
                "SELECT product_id, goods_request_id
                 FROM delivery_notes
                 WHERE id = ?"
            );

            $stmt->execute([$id]);

            $reference = $stmt->fetch();

            if (!$reference) {
                throw new RuntimeException(
                    'Surat Jalan tidak ditemukan.'
                );
            }

            // Kunci produk terlebih dahulu.
            $stmt = $pdo->prepare(
                "SELECT id
                 FROM products
                 WHERE id = ?
                 FOR UPDATE"
            );

            $stmt->execute([$reference['product_id']]);

            if (!$stmt->fetch()) {
                throw new RuntimeException(
                    'Produk tidak ditemukan.'
                );
            }

            // Kunci permintaan barang.
            $stmt = $pdo->prepare(
                "SELECT *
                 FROM goods_requests
                 WHERE id = ?
                 FOR UPDATE"
            );

            $stmt->execute([
                $reference['goods_request_id']
            ]);

            $request = $stmt->fetch();

            if (
                !$request ||
                !in_array(
                    $request['status'],
                    ['verified', 'partial'],
                    true
                )
            ) {
                throw new RuntimeException(
                    'Permintaan barang tidak dapat dikirim.'
                );
            }

            // Kunci draft Surat Jalan.
            $stmt = $pdo->prepare(
                "SELECT *
                 FROM delivery_notes
                 WHERE id = ?
                 FOR UPDATE"
            );

            $stmt->execute([$id]);

            $delivery = $stmt->fetch();

            if (
                !$delivery ||
                $delivery['status'] !== 'draft'
            ) {
                throw new RuntimeException(
                    'Draft tidak ditemukan atau sudah diterbitkan.'
                );
            }

            // Pastikan produk Surat Jalan sesuai permintaan.
            if (
                (int) $delivery['product_id'] !==
                (int) $request['product_id']
            ) {
                throw new RuntimeException(
                    'Produk Surat Jalan tidak sesuai dengan permintaan.'
                );
            }

            // -----------------------------------------
            // VALIDASI SISA PESANAN
            // -----------------------------------------

            $remaining =
                (int) $request['quantity']
                - (int) $request['shipped_quantity'];

            $qty = (int) $delivery['quantity'];

            if (
                $qty < 1 ||
                $qty > $remaining ||
                $remaining < 1
            ) {
                throw new RuntimeException(
                    'Jumlah Surat Jalan melebihi sisa pesanan.'
                );
            }

            // -----------------------------------------
            // KUNCI SALDO STOK
            // -----------------------------------------

            $stmt = $pdo->prepare(
                "SELECT quantity
                 FROM stocks
                 WHERE product_id = ?
                 FOR UPDATE"
            );

            $stmt->execute([
                $delivery['product_id']
            ]);

            $balance = $stmt->fetchColumn();

            if ($balance === false) {
                throw new RuntimeException(
                    'Data stok produk tidak ditemukan.'
                );
            }

            $balance = (int) $balance;

            // -----------------------------------------
            // HITUNG ALOKASI PESANAN LAIN
            // -----------------------------------------

            $stmt = $pdo->prepare(
                "SELECT
                    COALESCE(
                        SUM(quantity - shipped_quantity),
                        0
                    )
                 FROM goods_requests
                 WHERE product_id = ?
                 AND status IN ('verified', 'partial')
                 AND id <> ?"
            );

            $stmt->execute([
                $delivery['product_id'],
                $request['id']
            ]);

            $allocatedOther = (int) $stmt->fetchColumn();

            $available = max(
                0,
                $balance - $allocatedOther
            );

            if ($qty > $available) {
                throw new RuntimeException(
                    "Stok tersedia hanya $available unit. Pengiriman dibatalkan."
                );
            }

            // -----------------------------------------
            // KURANGI STOK
            // -----------------------------------------

            $newBalance = $balance - $qty;

            $stmt = $pdo->prepare(
                "UPDATE stocks
                 SET quantity = ?
                 WHERE product_id = ?"
            );

            $stmt->execute([
                $newBalance,
                $delivery['product_id']
            ]);

            // -----------------------------------------
            // TERBITKAN SURAT JALAN
            // -----------------------------------------

            $stmt = $pdo->prepare(
                "UPDATE delivery_notes
                 SET status = 'issued',
                     issued_at = NOW()
                 WHERE id = ?
                 AND status = 'draft'"
            );

            $stmt->execute([$id]);

            if (!$stmt->rowCount()) {
                throw new RuntimeException(
                    'Surat Jalan gagal diterbitkan.'
                );
            }

            // -----------------------------------------
            // CATAT MUTASI STOK KELUAR
            // -----------------------------------------

            $stmt = $pdo->prepare(
                "INSERT INTO stock_movements
                (
                    product_id,
                    movement_type,
                    quantity,
                    balance_after,
                    reference,
                    note,
                    created_by
                )
                VALUES (?, 'OUT', ?, ?, ?, ?, ?)"
            );

            $stmt->execute([
                $delivery['product_id'],
                $qty,
                $newBalance,
                'SJ-' . $id,
                'Surat Jalan ' . $delivery['number'],
                $_SESSION['user_id']
            ]);

            // -----------------------------------------
            // PERBARUI TOTAL PENGIRIMAN
            // -----------------------------------------

            $sent =
                (int) $request['shipped_quantity']
                + $qty;

            $newStatus = $sent >= (int) $request['quantity']
                ? 'fulfilled'
                : 'partial';

            $stmt = $pdo->prepare(
                "UPDATE goods_requests
                 SET shipped_quantity = ?,
                     status = ?
                 WHERE id = ?"
            );

            $stmt->execute([
                $sent,
                $newStatus,
                $request['id']
            ]);

            // Tutup permintaan produksi terkait hanya setelah seluruh
            // jumlah pesanan Gudang benar-benar terkirim.
            if ($newStatus === 'fulfilled') {
                $closeProduction = $pdo->prepare(
                    "UPDATE production_requests
                     SET status = 'fulfilled',
                         updated_at = CURRENT_TIMESTAMP
                     WHERE goods_request_id = ?
                       AND status <> 'cancelled'"
                );
                $closeProduction->execute([(int)$request['id']]);
            }

            // Perbarui status nota klien setelah seluruh baris pesanan benar-benar terkirim.
            $noteLookup = $pdo->prepare(
                "SELECT cni.client_note_id
                 FROM goods_requests gr
                 JOIN client_note_items cni ON cni.id = gr.client_note_item_id
                 WHERE gr.id = ?"
            );
            $noteLookup->execute([(int)$request['id']]);
            $clientNoteId = (int)($noteLookup->fetchColumn() ?: 0);
            if ($clientNoteId > 0) {
                $completionCheck = $pdo->prepare(
                    "SELECT
                        COUNT(*) AS total_items,
                        SUM(CASE WHEN gr.status='fulfilled' THEN 1 ELSE 0 END) AS completed_items
                     FROM client_note_items cni
                     LEFT JOIN goods_requests gr ON gr.client_note_item_id=cni.id
                     WHERE cni.client_note_id=?"
                );
                $completionCheck->execute([$clientNoteId]);
                $completion = $completionCheck->fetch(PDO::FETCH_ASSOC);
                if ((int)($completion['total_items'] ?? 0) > 0 &&
                    (int)$completion['completed_items'] === (int)$completion['total_items']) {
                    $pdo->prepare(
                        "UPDATE client_notes SET status='completed' WHERE id=? AND status IN ('received','sent')"
                    )->execute([$clientNoteId]);
                }
            }

            $pdo->commit();

            flash(
                $newStatus === 'fulfilled'
                    ? 'Surat Jalan berhasil diterbitkan. Seluruh pesanan sudah terkirim dan permintaan produksi terkait otomatis ditandai Selesai. Riwayatnya tetap dapat dilihat.'
                    : 'Surat Jalan berhasil diterbitkan. Pengiriman sudah dicatat, tetapi pesanan masih memiliki sisa yang perlu dikirim.',
                'success'
            );

        } else {

            throw new RuntimeException(
                'Aksi Surat Jalan tidak dikenal.'
            );

        }

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        flash(friendly_error_message($e), 'error');
    }

    redirect('deliveries.php');
}


// =====================================================
// AMBIL PERMINTAAN SIAP DIKIRIM
// =====================================================

$sql = "
    SELECT
        gr.id,
        gr.document_number,
        gr.quantity,
        gr.shipped_quantity,
        gr.status,
        p.code,
        p.name,
        p.unit,
        COALESCE(s.quantity, 0) AS stock_qty,
        GREATEST(
            COALESCE(s.quantity, 0) - COALESCE((
                SELECT SUM(GREATEST(other_gr.quantity - other_gr.shipped_quantity, 0))
                FROM goods_requests other_gr
                WHERE other_gr.product_id = gr.product_id
                  AND other_gr.id <> gr.id
                  AND other_gr.status IN ('verified', 'partial')
            ), 0),
            0
        ) AS available_qty,
        cn.note_number,
        cn.client_name,
        cn.project_name,
        cni.head_color,
        cni.body_color

    FROM goods_requests gr
    JOIN products p ON p.id = gr.product_id
    LEFT JOIN stocks s ON s.product_id = gr.product_id
    LEFT JOIN client_note_items cni ON cni.id = gr.client_note_item_id
    LEFT JOIN client_notes cn ON cn.id = cni.client_note_id

    WHERE gr.status IN ('draft', 'verified', 'partial', 'waiting', 'in_progress')
      AND gr.shipped_quantity < gr.quantity
    ORDER BY gr.id DESC
";

$reqs = $pdo->query($sql)->fetchAll();


// =====================================================
// AMBIL DAFTAR SURAT JALAN
// =====================================================

$sql = "
    SELECT
        d.*,
        p.code,
        p.name,
        p.unit,
        gr.document_number,
        cn.note_number

    FROM delivery_notes d

    JOIN products p
        ON p.id = d.product_id

    JOIN goods_requests gr
        ON gr.id = d.goods_request_id

    LEFT JOIN client_note_items cni
        ON cni.id = gr.client_note_item_id

    LEFT JOIN client_notes cn
        ON cn.id = cni.client_note_id

    ORDER BY d.id DESC
";

$rows = $pdo->query($sql)->fetchAll();


$page_title = 'Surat Jalan & Pengiriman Barang';

require 'includes/header.php';

?>


<!-- =================================================
     JUDUL HALAMAN
================================================== -->

<div class="page-title">

    <div>

        <h1>Surat Jalan & Barang Keluar</h1>

        <p>
            Kelola pengiriman pesanan klien.
            Stok berkurang saat Surat Jalan diterbitkan.
        </p>

    </div>

</div>


<!-- =================================================
     FORM PENERBITAN SURAT JALAN LANGSUNG
================================================== -->

<?php if (!$isOwner): ?>
<section class="panel">
    <h2>Buat &amp; Terbitkan Surat Jalan</h2>
    <p class="hint">Permintaan yang masih memiliki sisa pengiriman tetap ditampilkan, termasuk yang sedang menunggu stok atau dalam proses pemenuhan. Admin Gudang dapat memilih mengirim seluruh sisa setelah stok cukup atau mengirim sebagian sesuai stok siap kirim saat ini. Sisa pesanan tetap tercatat untuk pengiriman berikutnya.</p>

    <?php if ($reqs): ?>
    <form method="POST" id="deliveryCreateForm" onsubmit="return confirm('Anda yakin ingin menerbitkan Surat Jalan ini? Stok Gudang akan langsung berkurang dan riwayat pengiriman diperbarui.');">
        <?php csrf_field(); ?>
        <input type="hidden" name="action" value="create">

        <div class="formgrid">
            <label>Permintaan Barang / Nota
                <select name="goods_request_id" id="deliveryRequestSelect" required>
                    <option value="">Pilih permintaan barang yang akan dikirim</option>
                    <?php foreach ($reqs as $r):
                        $left = max(0, (int)$r['quantity'] - (int)$r['shipped_quantity']);
                    ?>
                    <option
                        value="<?= (int)$r['id'] ?>"
                        data-note="<?= e($r['note_number'] ?: $r['document_number']) ?>"
                        data-client="<?= e($r['client_name'] ?? '') ?>"
                        data-project="<?= e($r['project_name'] ?? '') ?>"
                        data-product="<?= e($r['code'].' - '.$r['name']) ?>"
                        data-color-head="<?= e($r['head_color'] ?? '') ?>"
                        data-color-body="<?= e($r['body_color'] ?? '') ?>"
                        data-quantity="<?= $left ?>"
                        data-total="<?= (int)$r['quantity'] ?>"
                        data-shipped="<?= (int)$r['shipped_quantity'] ?>"
                        data-unit="<?= e($r['unit']) ?>"
                        data-stock="<?= (int)$r['stock_qty'] ?>"
                        data-available="<?= (int)$r['available_qty'] ?>"
                        data-status="<?= e($r['status']) ?>"
                    >
                        <?= e(($r['note_number'] ?: $r['document_number']).' - '.($r['client_name'] ?: 'Klien'). ' - '.$r['code'].' '.$r['name'].' | Sisa '.$left.' '.$r['unit'].' | Dapat dikirim sekarang '.min($left, (int)$r['available_qty']).' '.$r['unit'].($r['status'] === 'draft' ? ' (perlu pemeriksaan Gudang)' : ($r['status'] === 'waiting' ? ' (menunggu stok)' : ($r['status'] === 'in_progress' ? ' (proses pemenuhan)' : '')))) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label>Referensi Nota
                <input type="text" id="deliveryNoteRef" readonly placeholder="Terisi otomatis setelah memilih permintaan">
            </label>

            <label>Nama Klien
                <input type="text" id="deliveryClient" readonly placeholder="Terisi otomatis">
            </label>

            <label>Nama Proyek / Lokasi
                <input type="text" id="deliveryProject" readonly placeholder="Terisi otomatis">
            </label>

            <label>Produk
                <input type="text" id="deliveryProduct" readonly placeholder="Terisi otomatis">
            </label>

            <label>Warna Kepalaan
                <input type="text" id="deliveryHeadColor" readonly placeholder="Tanpa warna">
            </label>

            <label>Warna Full Body
                <input type="text" id="deliveryBodyColor" readonly placeholder="Tanpa warna">
            </label>

            <div class="delivery-shipment-mode">
                <span class="delivery-field-title">Metode Pengiriman</span>
                <div class="delivery-mode-options">
                    <label class="delivery-mode-option">
                        <input type="radio" name="shipment_mode" value="all" checked>
                        <span>Kirim seluruh sisa pesanan (jika stok sudah cukup)</span>
                    </label>
                    <label class="delivery-mode-option">
                        <input type="radio" name="shipment_mode" value="partial">
                        <span>Kirim sebagian sesuai stok tersedia</span>
                    </label>
                </div>
                <small>Anda bebas memilih: tunggu sampai stok mencukupi untuk mengirim seluruh sisa pesanan, atau kirim sebagian sesuai stok siap kirim saat ini. Sisa pesanan tetap tercatat untuk pengiriman berikutnya.</small>
            </div>

            <label>Jumlah Dikirim (PCS)
                <input type="number" name="quantity" id="deliveryQuantity" min="1" step="1" required placeholder="Masukkan jumlah yang dikirim">
                <small id="deliveryRemainingHint">Pilih permintaan terlebih dahulu.</small>
            </label>

            <div class="delivery-progress-preview" id="deliveryProgressPreview" aria-live="polite">
                <div class="delivery-progress-heading">Ringkasan Pengiriman</div>
                <div class="delivery-progress-stats">
                    <div><span>Total pesanan</span><strong id="deliveryTotalQty">-</strong></div>
                    <div><span>Sudah dikirim</span><strong id="deliveryShippedQty">-</strong></div>
                    <div><span>Pengiriman ini</span><strong id="deliveryCurrentQty">-</strong></div>
                    <div><span>Sisa setelah pengiriman</span><strong id="deliveryAfterQty">-</strong></div>
                </div>
                <div class="delivery-progress-track"><span id="deliveryProgressBar"></span></div>
                <small id="deliveryProgressCaption">Ringkasan akan tampil setelah permintaan dipilih.</small>
            </div>

            <label>Nomor Surat Jalan
                <input type="text" name="number" maxlength="80" required placeholder="Masukkan nomor Surat Jalan">
            </label>

            <label>Nama Penerima
                <input type="text" name="recipient" id="deliveryRecipient" maxlength="160" placeholder="Otomatis mengikuti nama klien; boleh disesuaikan">
            </label>

            <label>Tanggal Pengiriman
                <input type="date" name="delivery_date" value="<?= date('Y-m-d') ?>" required>
            </label>
        </div>

        <button type="submit" class="btn primary" id="deliverySubmitButton">Terbitkan Surat Jalan</button>
    </form>

    <script>
    (function () {
        const select = document.getElementById('deliveryRequestSelect');
        const fields = {
            note: document.getElementById('deliveryNoteRef'),
            client: document.getElementById('deliveryClient'),
            project: document.getElementById('deliveryProject'),
            product: document.getElementById('deliveryProduct'),
            head: document.getElementById('deliveryHeadColor'),
            body: document.getElementById('deliveryBodyColor'),
            quantity: document.getElementById('deliveryQuantity'),
            recipient: document.getElementById('deliveryRecipient'),
            hint: document.getElementById('deliveryRemainingHint')
        };

        const modeInputs = document.querySelectorAll('input[name="shipment_mode"]');
        const totalEl = document.getElementById('deliveryTotalQty');
        const shippedEl = document.getElementById('deliveryShippedQty');
        const currentEl = document.getElementById('deliveryCurrentQty');
        const afterEl = document.getElementById('deliveryAfterQty');
        const progressBar = document.getElementById('deliveryProgressBar');
        const progressCaption = document.getElementById('deliveryProgressCaption');

        function selectedMode() {
            const checked = document.querySelector('input[name="shipment_mode"]:checked');
            return checked ? checked.value : 'all';
        }

        const submitButton = document.getElementById('deliverySubmitButton');

        function updateShipmentPreview() {
            const option = select.options[select.selectedIndex];
            if (!option || !option.value) return;

            const data = option.dataset;
            const total = parseInt(data.total || '0', 10);
            const shipped = parseInt(data.shipped || '0', 10);
            const remaining = parseInt(data.quantity || '0', 10);
            const available = parseInt(data.available || '0', 10);
            const current = Math.max(0, Math.min(parseInt(fields.quantity.value || '0', 10), remaining));
            const after = Math.max(0, remaining - current);
            const percent = total > 0 ? Math.min(100, ((shipped + current) / total) * 100) : 0;
            const mode = selectedMode();
            const isDraft = data.status === 'draft';
            const canSubmit = !isDraft && (mode === 'all'
                ? available >= remaining
                : available > 0 && current > 0 && current <= available);

            totalEl.textContent = total + ' ' + (data.unit || 'PCS');
            shippedEl.textContent = shipped + ' ' + (data.unit || 'PCS');
            currentEl.textContent = current + ' ' + (data.unit || 'PCS');
            afterEl.textContent = after + ' ' + (data.unit || 'PCS');
            progressBar.style.width = percent + '%';

            if (isDraft) {
                progressCaption.textContent = 'Permintaan nota sudah tercatat, tetapi perlu diperiksa Gudang sebelum Surat Jalan dapat diterbitkan.';
                fields.hint.textContent = 'Silakan periksa dan proses permintaan ini terlebih dahulu pada menu Pemeriksaan Kebutuhan Barang.';
            } else if (mode === 'all' && available < remaining) {
                progressCaption.textContent = 'Stok belum mencukupi untuk mengirim seluruh sisa pesanan. Tunggu stok selesai diproduksi atau pilih pengiriman sebagian.';
                fields.hint.textContent = 'Sisa pesanan ' + remaining + ' ' + (data.unit || 'PCS') +
                    '. Stok siap kirim saat ini ' + available + ' ' + (data.unit || 'PCS') +
                    '. Opsi kirim seluruh akan aktif setelah stok mencukupi.';
            } else if (mode === 'partial') {
                progressCaption.textContent = after > 0
                    ? 'Pengiriman sebagian: setelah Surat Jalan diterbitkan, masih tersisa ' + after + ' ' + (data.unit || 'PCS') + '.'
                    : 'Jumlah ini akan memenuhi seluruh sisa pesanan.';
                fields.hint.textContent = 'Stok siap kirim saat ini ' + available + ' ' + (data.unit || 'PCS') +
                    '. Masukkan jumlah yang ingin dikirim, maksimal ' + available + ' ' + (data.unit || 'PCS') + '.';
            } else {
                progressCaption.textContent = 'Stok mencukupi. Seluruh sisa pesanan dapat dikirim sekaligus.';
                fields.hint.textContent = 'Seluruh sisa pesanan (' + remaining + ' ' + (data.unit || 'PCS') +
                    ') dapat dikirim. Stok siap kirim saat ini ' + available + ' ' + (data.unit || 'PCS') + '.';
            }

            submitButton.disabled = !canSubmit;
            submitButton.title = isDraft
                ? 'Permintaan harus diperiksa Gudang terlebih dahulu.'
                : (canSubmit ? '' : (available < 1
                    ? 'Belum ada stok siap kirim.'
                    : 'Stok belum mencukupi untuk pilihan pengiriman ini.'));
        }

        function applyShipmentMode() {
            const option = select.options[select.selectedIndex];
            if (!option || !option.value) return;

            const remaining = parseInt(option.dataset.quantity || '0', 10);
            const available = parseInt(option.dataset.available || '0', 10);

            if (selectedMode() === 'all') {
                fields.quantity.value = remaining;
                fields.quantity.max = remaining;
            } else {
                fields.quantity.value = '';
                fields.quantity.max = available;
                fields.quantity.focus();
            }
            updateShipmentPreview();
        }

        function fillFromRequest() {
            const option = select.options[select.selectedIndex];
            if (!option || !option.value) {
                Object.values(fields).forEach(function (field) {
                    if (field && 'value' in field) field.value = '';
                });
                fields.hint.textContent = 'Pilih permintaan terlebih dahulu.';
                totalEl.textContent = shippedEl.textContent = currentEl.textContent = afterEl.textContent = '-';
                progressBar.style.width = '0%';
                progressCaption.textContent = 'Ringkasan akan tampil setelah permintaan dipilih.';
                return;
            }

            const data = option.dataset;
            fields.note.value = data.note || '-';
            fields.client.value = data.client || '-';
            fields.project.value = data.project || '-';
            fields.product.value = data.product || '-';
            fields.head.value = data.colorHead || 'Tanpa warna';
            fields.body.value = data.colorBody || 'Tanpa warna';
            fields.recipient.value = data.client || '';
            fields.quantity.max = data.quantity || '0';
            applyShipmentMode();
        }

        select.addEventListener('change', fillFromRequest);
        modeInputs.forEach(function (input) {
            input.addEventListener('change', applyShipmentMode);
        });
        fields.quantity.addEventListener('input', updateShipmentPreview);
        fillFromRequest();
    })();
    </script>
    <?php else: ?>
        <p>Belum ada permintaan barang yang masih memiliki sisa pengiriman. Permintaan akan muncul di sini selama masih ada jumlah yang belum dikirim.</p>
    <?php endif; ?>
</section>
<?php endif; ?>


<!-- =================================================
     DAFTAR SURAT JALAN
================================================== -->

<section class="panel">

    <h2>Riwayat Surat Jalan</h2>


    <div style="overflow-x:auto;">

        <table>

            <thead>

                <tr>

                    <th>Nomor</th>
                    <th>Referensi Nota</th>
                    <th>Tanggal</th>
                    <th>Produk</th>
                    <th>Jumlah</th>
                    <th>Penerima</th>
                    <th>Status</th>
                    <th>Aksi</th>

                </tr>

            </thead>


            <tbody>

                <?php if (empty($rows)): ?>

                    <tr>

                        <td colspan="8" style="text-align:center;">

                            Belum ada Surat Jalan.

                        </td>

                    </tr>

                <?php else: ?>

                    <?php foreach ($rows as $r): ?>

                        <tr>

                            <td>
                                <?= e($r['number']) ?>
                            </td>


                            <td>
                                <?= e(
                                    $r['note_number']
                                    ?: $r['document_number']
                                ) ?>
                            </td>


                            <td>
                                <?= e($r['delivery_date']) ?>
                            </td>


                            <td>
                                <?= e($r['code'] . ' - ' . $r['name']) ?>
                            </td>


                            <td>
                                <?= (int) $r['quantity'] ?>
                                <?= e($r['unit']) ?>
                            </td>


                            <td>
                                <?= e($r['recipient'] ?: '-') ?>
                            </td>


                            <td>
                                <?= e($r['status'] === 'issued'
                                    ? 'Sudah diterbitkan'
                                    : ($r['status'] === 'draft' ? 'Belum diterbitkan' : ucfirst($r['status']))) ?>
                            </td>


                            <td>

                                <?php if (
                                    !$isOwner &&
                                    $r['status'] === 'draft'
                                ): ?>

                                    <div class="table-actions">
                                        <form method="POST" onsubmit="return confirm('Anda yakin ingin menerbitkan Surat Jalan ini? Stok Gudang akan langsung berkurang.');">
                                            <?php csrf_field(); ?>
                                            <input type="hidden" name="action" value="issue">
                                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                            <button type="submit" class="btn small primary">Terbitkan</button>
                                        </form>
                                    </div>

                                <?php else: ?>

                                    -

                                <?php endif; ?>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

            </tbody>

        </table>

    </div>

</section>


<!-- =================================================
     MONITORING SISA PESANAN
================================================== -->

<section class="panel">

    <h2>Sisa Pesanan yang Siap Dikirim</h2>


    <div style="overflow-x:auto;">

        <table>

            <thead>

                <tr>

                    <th>Referensi</th>
                    <th>Produk</th>
                    <th>Pesanan</th>
                    <th>Sudah Dikirim</th>
                    <th>Sisa</th>
                    <th>Stok Fisik</th>
                    <th>Status</th>

                </tr>

            </thead>


            <tbody>

                <?php if ($reqs): ?>

                    <?php foreach ($reqs as $r): ?>

                        <tr>

                            <td>
                                <?= e($r['document_number']) ?>
                            </td>


                            <td>
                                <?= e($r['code'] . ' - ' . $r['name']) ?>
                            </td>


                            <td>
                                <?= (int) $r['quantity'] ?>
                            </td>


                            <td>
                                <?= (int) $r['shipped_quantity'] ?>
                            </td>


                            <td>
                                <?= max(
                                    0,
                                    (int) $r['quantity']
                                    - (int) $r['shipped_quantity']
                                ) ?>
                            </td>


                            <td>
                                <?= (int) $r['stock_qty'] ?>
                            </td>


                            <td>
                                <?= e($r['status']) ?>
                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>

                        <td colspan="7" style="text-align:center;">

                            Tidak ada sisa pesanan yang siap dikirim.

                        </td>

                    </tr>

                <?php endif; ?>

            </tbody>

        </table>

    </div>

</section>


<?php require 'includes/footer.php'; ?>
