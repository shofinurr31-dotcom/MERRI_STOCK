<?php
require_once 'config/database.php';
require_once 'includes/auth.php';
require_role('owner');

$id = (int)($_GET['id'] ?? $_POST['client_note_id'] ?? 0);
if ($id < 1) { http_response_code(400); exit('Nota tidak valid.'); }

function receipt_valid_date(string $date): bool {
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    return $d && $d->format('Y-m-d') === $date;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT * FROM client_notes WHERE id=? FOR UPDATE');
        $stmt->execute([$id]);
        $note = $stmt->fetch();
        if (!$note) throw new RuntimeException('Nota tidak ditemukan.');

        $totalStmt = $pdo->prepare('SELECT COALESCE(SUM(line_total),0) FROM client_note_items WHERE client_note_id=?');
        $totalStmt->execute([$id]);
        $noteTotal = (float)$totalStmt->fetchColumn();
        $paidStmt = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM client_note_payments WHERE client_note_id=?');
        $paidStmt->execute([$id]);
        $paidTotal = (float)$paidStmt->fetchColumn();
        $remaining = max(0, $noteTotal - $paidTotal);

        $date = trim((string)($_POST['payment_date'] ?? ''));
        $amountRaw = trim((string)($_POST['amount'] ?? ''));
        $amountDigits = preg_replace('/[^0-9]/', '', $amountRaw);
        $amount = $amountDigits === '' ? 0 : (float)$amountDigits;
        $method = trim((string)($_POST['payment_method'] ?? ''));
        $reference = trim((string)($_POST['payment_reference'] ?? ''));
        $receivedFrom = trim((string)($_POST['received_from'] ?? $note['client_name']));
        $purpose = trim((string)($_POST['payment_purpose'] ?? ('Pembayaran Nota ' . $note['note_number'])));
        $notes = trim((string)($_POST['notes'] ?? ''));
        $methods = ['Tunai', 'Transfer Bank', 'QRIS', 'Lainnya'];

        if (!receipt_valid_date($date)) throw new RuntimeException('Tanggal pembayaran tidak valid.');
        if ($amount <= 0) throw new RuntimeException('Nominal pembayaran harus lebih dari Rp0.');
        if ($amount > $remaining) throw new RuntimeException('Nominal melebihi sisa tagihan sebesar Rp' . number_format($remaining, 0, ',', '.') . '.');
        if (!in_array($method, $methods, true)) throw new RuntimeException('Metode pembayaran tidak valid.');
        if ($receivedFrom === '' || strlen($receivedFrom) > 160) throw new RuntimeException('Nama pembayar wajib diisi dan maksimal 160 karakter.');
        if ($purpose === '' || strlen($purpose) > 255) throw new RuntimeException('Keperluan pembayaran wajib diisi dan maksimal 255 karakter.');
        if (strlen($reference) > 120) throw new RuntimeException('Nomor referensi maksimal 120 karakter.');

        $insert = $pdo->prepare('INSERT INTO client_note_payments (client_note_id, payment_date, amount, payment_method, payment_reference, received_from, payment_purpose, notes, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $insert->execute([$id, $date, $amount, $method, $reference !== '' ? $reference : null, $receivedFrom, $purpose, $notes !== '' ? $notes : null, (int)$_SESSION['user_id']]);
        $paymentId = (int)$pdo->lastInsertId();
        $receiptNumber = 'KWT-' . date('Ym', strtotime($date)) . '-' . str_pad((string)$paymentId, 6, '0', STR_PAD_LEFT);
        $update = $pdo->prepare('UPDATE client_note_payments SET receipt_number=? WHERE id=?');
        $update->execute([$receiptNumber, $paymentId]);
        $pdo->commit();
        flash('Pembayaran berhasil dicatat. Kwitansi ' . $receiptNumber . ' siap dicetak.', 'success');
        redirect('note_receipt_print.php?id=' . $paymentId);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash(friendly_error_message($e), 'error');
        redirect('note_receipt_create.php?id=' . $id);
    }
}

$stmt = $pdo->prepare('SELECT * FROM client_notes WHERE id=?');
$stmt->execute([$id]);
$note = $stmt->fetch();
if (!$note) { http_response_code(404); exit('Nota tidak ditemukan.'); }
$totalStmt = $pdo->prepare('SELECT COALESCE(SUM(line_total),0) FROM client_note_items WHERE client_note_id=?');
$totalStmt->execute([$id]);
$noteTotal = (float)$totalStmt->fetchColumn();
$paidStmt = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM client_note_payments WHERE client_note_id=?');
$paidStmt->execute([$id]);
$paidTotal = (float)$paidStmt->fetchColumn();
$remaining = max(0, $noteTotal - $paidTotal);
$page_title = 'Catat Pembayaran';
require 'includes/header.php';
?>
<section class="card" style="max-width:900px;margin:28px auto;padding:26px">
    <div class="page-title"><div><h1>Catat Pembayaran &amp; Buat Kwitansi</h1><p>Isi hanya pembayaran yang benar-benar sudah diterima oleh Merriena Jaya.</p></div></div>
    <div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(170px,1fr));margin:18px 0">
        <div class="stat-card"><span>Total Nota</span><strong>Rp <?=e(rupiah($noteTotal))?></strong></div>
        <div class="stat-card"><span>Sudah Dibayar</span><strong>Rp <?=e(rupiah($paidTotal))?></strong></div>
        <div class="stat-card"><span>Sisa Tagihan</span><strong>Rp <?=e(rupiah($remaining))?></strong></div>
    </div>
    <p><strong>Nota:</strong> <?=e($note['note_number'])?> &nbsp; <strong>Klien:</strong> <?=e($note['client_name'])?></p>
    <?php if ($remaining <= 0): ?>
        <div class="alert warning"><span class="alert-message">Tagihan nota ini sudah lunas. Tidak ada pembayaran tambahan yang dapat dicatat.</span></div>
    <?php else: ?>
    <form method="post" class="form-grid" style="display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px">
        <?php csrf_field(); ?><input type="hidden" name="client_note_id" value="<?= $id ?>">
        <label>Tanggal Pembayaran<input type="date" name="payment_date" value="<?=e(date('Y-m-d'))?>" required></label>
        <label>Nominal Diterima (Rp)<input type="text" name="amount" inputmode="numeric" placeholder="Contoh: 1500000" required></label>
        <label>Metode Pembayaran<select name="payment_method" required><option value="">Pilih metode</option><option>Tunai</option><option>Transfer Bank</option><option>QRIS</option><option>Lainnya</option></select></label>
        <label>Nomor Referensi / Bukti Transfer <span class="hint">(Opsional)</span><input type="text" name="payment_reference" maxlength="120" placeholder="Nomor referensi transaksi"></label>
        <label>Nama Pembayar<input type="text" name="received_from" maxlength="160" value="<?=e($note['client_name'])?>" required></label>
        <label>Keperluan Pembayaran<input type="text" name="payment_purpose" maxlength="255" value="<?=e('Pembayaran Nota ' . $note['note_number'])?>" required></label>
        <label style="grid-column:1/-1">Catatan <span class="hint">(Opsional)</span><textarea name="notes" rows="3" placeholder="Keterangan tambahan pembayaran"></textarea></label>
        <div style="grid-column:1/-1;display:flex;gap:10px;flex-wrap:wrap"><button type="submit" class="btn primary" onclick="return confirm('Pastikan pembayaran ini benar-benar sudah diterima. Simpan dan buat kwitansi?')">Simpan Pembayaran &amp; Buat Kwitansi</button><a class="btn" href="note_detail.php?id=<?=$id?>">Batal</a></div>
    </form>
    <?php endif; ?>
</section>
<style>@media(max-width:650px){.form-grid{grid-template-columns:1fr!important}.form-grid label[style*="grid-column"]{grid-column:1!important}}</style>
<?php require 'includes/footer.php'; ?>
