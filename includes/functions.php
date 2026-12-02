<?php
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_set_cookie_params([
        'lifetime' => 0, 'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true, 'samesite' => 'Lax'
    ]);
    session_start();
}
function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function redirect($url): void { header('Location: '.$url); exit; }
function flash($message, $type='success'): void { $_SESSION['flash'] = [$message,$type]; }
function show_flash(): void {
    if (!empty($_SESSION['flash'])) {
        [$message, $type] = $_SESSION['flash'];
        unset($_SESSION['flash']);
        $type = in_array($type, ['success', 'error', 'warning'], true) ? $type : 'success';
        $icon = $type === 'success' ? '✓' : ($type === 'error' ? '!' : 'i');
        echo '<div class="alert '.e($type).'" role="status" aria-live="polite">';
        echo '<span class="alert-icon" aria-hidden="true">'.e($icon).'</span>';
        echo '<span class="alert-message">'.e($message).'</span>';
        echo '<button type="button" class="alert-close" aria-label="Tutup pemberitahuan" onclick="this.parentElement.remove()">×</button>';
        echo '</div>';
    }
}
function csrf_field(): void {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf']=bin2hex(random_bytes(32));
    echo '<input type="hidden" name="csrf" value="'.e($_SESSION['csrf']).'">';
}
function verify_csrf(): void {
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        $token=$_POST['csrf']??'';
        if (!is_string($token) || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'],$token)) {
            http_response_code(403); exit('Permintaan tidak valid (CSRF). Muat ulang halaman.');
        }
    }
}

function friendly_error_message(Throwable $error): string {
    // Simpan detail teknis ke log server agar kegagalan INSERT/UPDATE dapat ditelusuri,
    // tanpa membocorkan nama tabel, query, atau kredensial ke layar pengguna.
    error_log('[Merriena Jaya] ' . get_class($error) . ': ' . $error->getMessage());

    // Kesalahan validasi yang memang ditulis untuk pengguna tetap ditampilkan.
    if (!($error instanceof PDOException)) {
        return $error->getMessage();
    }

    $message = $error->getMessage();

    if (stripos($message, 'Duplicate entry') !== false) {
        if (stripos($message, 'note_number') !== false) {
            return 'Nomor nota tersebut sudah pernah digunakan. Periksa kembali nomor nota atau masukkan nomor yang berbeda.';
        }
        if (stripos($message, 'number') !== false) {
            return 'Nomor dokumen tersebut sudah digunakan. Periksa kembali nomor dokumen atau masukkan nomor yang berbeda.';
        }
        return 'Data yang dimasukkan sudah tercatat sebelumnya. Periksa kembali nomor atau pilihan yang digunakan.';
    }

    if (stripos($message, 'foreign key constraint') !== false) {
        return 'Data belum dapat diproses karena masih terhubung dengan transaksi lain. Periksa kembali data terkait.';
    }

    if (stripos($message, 'Data too long') !== false) {
        return 'Ada keterangan yang terlalu panjang. Ringkas keterangan, lalu coba simpan kembali.';
    }

    if (stripos($message, 'cannot be null') !== false || stripos($message, 'doesn\'t have a default value') !== false) {
        return 'Masih ada data wajib yang belum diisi. Periksa kembali formulir sebelum menyimpan.';
    }

    return 'Maaf, data belum berhasil disimpan karena ada kendala pada sistem. Silakan coba kembali. Jika masih terjadi, hubungi pengelola sistem.';
}

function role(): string { return $_SESSION['role']??''; }
function role_label(?string $r=null): string {
    $r=$r??role();
    return ['owner'=>'Master Admin/Owner','superadmin'=>'Master Admin/Owner','production'=>'Admin Produksi','warehouse'=>'Admin Gudang'][$r]??'Pengguna';
}
function is_logged_in(): bool { return !empty($_SESSION['user_id']); }
function require_login(): void { if (!is_logged_in()) redirect('login.php'); }
function require_role(...$roles): void {
    require_login();
    $r=role();
    if ($r==='superadmin') $r='owner';
    if (!in_array($r,$roles,true)) { http_response_code(403); flash('Akses tidak diizinkan.','error'); redirect('dashboard.php'); }
}
function rupiah($n): string { return number_format((float)$n,0,',','.'); }

/** Format angka desimal tanpa nol yang tidak diperlukan: 2,50 menjadi 2,5; 43,00 menjadi 43. */
function format_decimal_compact($value, int $precision = 2): string {
    $formatted = number_format((float)$value, $precision, ',', '.');
    if (strpos($formatted, ',') !== false) {
        $formatted = rtrim(rtrim($formatted, '0'), ',');
    }
    return $formatted;
}
function upload_file(array $file, array $allowed, int $maxBytes, string $directory): ?string {
    if (($file['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE) return null;
    if (($file['error']??UPLOAD_ERR_OK)!==UPLOAD_ERR_OK || ($file['size']??0)>$maxBytes) throw new RuntimeException('File gagal diunggah atau melebihi batas ukuran.');
    $finfo=new finfo(FILEINFO_MIME_TYPE); $mime=$finfo->file($file['tmp_name']);
    $map=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','application/pdf'=>'pdf'];
    if (!isset($map[$mime]) || !in_array($map[$mime],$allowed,true)) throw new RuntimeException('Format file tidak diizinkan.');
    if (!is_dir($directory) && !mkdir($directory,0755,true) && !is_dir($directory)) throw new RuntimeException('Folder upload tidak dapat dibuat.');
    $name=bin2hex(random_bytes(16)).'.'.$map[$mime];
    if (!move_uploaded_file($file['tmp_name'],$directory.'/'.$name)) throw new RuntimeException('Gagal menyimpan file.');
    return $name;
}




/**
 * Pastikan setiap detail nota klien yang sudah dikirim memiliki satu permintaan Gudang.
 * Ini juga memperbaiki nota lama yang dibuat sebelum integrasi otomatis dipasang.
 * Tidak mengubah stok dan tidak membuat permintaan Produksi; Produksi baru dibuat
 * setelah Gudang menyetujui dan memeriksa ketersediaan stok.
 */
function sync_client_note_requests(PDO $pdo): int {
    $sql = "
        INSERT INTO goods_requests
            (document_number, document_date, product_id, quantity, status,
             created_by, notes, client_note_item_id, received_note_at)
        SELECT
            cn.note_number,
            cn.note_date,
            cni.product_id,
            cni.quantity,
            'draft',
            cn.created_by,
            CONCAT(
                'Pesanan klien ', cn.note_number,
                ' – ', cn.client_name,
                CASE
                    WHEN COALESCE(cn.project_name, '') <> ''
                    THEN CONCAT(' | Proyek: ', cn.project_name)
                    ELSE ''
                END
            ),
            cni.id,
            COALESCE(cn.sent_at, cn.created_at, NOW())
        FROM client_notes cn
        INNER JOIN client_note_items cni
            ON cni.client_note_id = cn.id
        LEFT JOIN goods_requests gr
            ON gr.client_note_item_id = cni.id
        WHERE cn.status IN ('sent', 'received', 'completed', 'verified')
          AND gr.id IS NULL
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute();
    return $stmt->rowCount();
}

function friendly_stock_reference(array $movement): string {
    $ref = (string)($movement['reference'] ?? '');
    $name = (string)($movement['name'] ?? 'Produk');
    $dateValue = $movement['created_at'] ?? date('Y-m-d');
    $date = date('d/m/Y', strtotime((string)$dateValue));

    if (strpos($ref, 'OPENING-PROD-') === 0) {
        return 'Stok Awal – ' . $name . ' – ' . $date;
    }
    if (strpos($ref, 'MANUAL-IN-') === 0) {
        return 'Tambah Stok – ' . $name . ' – ' . $date;
    }
    if (strpos($ref, 'ADJ-IN-') === 0) {
        return 'Koreksi Stok Masuk – ' . $name . ' – ' . $date;
    }
    if (strpos($ref, 'ADJ-OUT-') === 0) {
        return 'Koreksi Stok Keluar – ' . $name . ' – ' . $date;
    }
    if (strpos($ref, 'PROD-') === 0) {
        $productionDate = !empty($movement['report_production_date'])
            ? date('d/m/Y', strtotime((string)$movement['report_production_date']))
            : $date;
        return 'Hasil Produksi – ' . $name . ' – ' . $productionDate;
    }
    if (strpos($ref, 'SJ-') === 0) {
        $label = 'Pengiriman – ' . $name;
        if (!empty($movement['delivery_number'])) {
            $label .= ' – Surat Jalan ' . $movement['delivery_number'];
        } else {
            $label .= ' – ' . $date;
        }
        return $label;
    }
    return 'Transaksi Stok – ' . $name . ' – ' . $date;
}
