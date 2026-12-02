<?php
require_once 'config/database.php';
require_once 'includes/auth.php';
require_role('owner');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? 'save';

    try {
        $id = (int)($_POST['id'] ?? 0);

        // Nonaktifkan: data dan seluruh riwayat tetap disimpan.
        if ($action === 'deactivate') {
            if ($id <= 0) {
                throw new RuntimeException('Produk tidak valid.');
            }
            $s = $pdo->prepare("UPDATE products SET is_active=0 WHERE id=?");
            $s->execute([$id]);
            if ($s->rowCount() === 0) {
                $check = $pdo->prepare("SELECT id FROM products WHERE id=?");
                $check->execute([$id]);
                if (!$check->fetchColumn()) {
                    throw new RuntimeException('Produk tidak ditemukan.');
                }
            }
            flash('Produk berhasil dinonaktifkan. Riwayat dan stok lama tetap tersimpan.');
            redirect('products.php');
        }

        // Aktifkan kembali produk yang dinonaktifkan.
        if ($action === 'activate') {
            if ($id <= 0) {
                throw new RuntimeException('Produk tidak valid.');
            }
            $s = $pdo->prepare("UPDATE products SET is_active=1 WHERE id=?");
            $s->execute([$id]);
            if ($s->rowCount() === 0) {
                $check = $pdo->prepare("SELECT id FROM products WHERE id=?");
                $check->execute([$id]);
                if (!$check->fetchColumn()) {
                    throw new RuntimeException('Produk tidak ditemukan.');
                }
            }
            flash('Produk berhasil diaktifkan kembali.');
            redirect('products.php');
        }

        // Hapus permanen hanya jika produk benar-benar belum pernah dipakai.
        if ($action === 'delete') {
            if ($id <= 0) {
                throw new RuntimeException('Produk tidak valid.');
            }

            $pdo->beginTransaction();
            $s = $pdo->prepare("SELECT id, code, image_path FROM products WHERE id=? FOR UPDATE");
            $s->execute([$id]);
            $product = $s->fetch(PDO::FETCH_ASSOC);

            if (!$product) {
                throw new RuntimeException('Produk tidak ditemukan.');
            }

            $stockStmt = $pdo->prepare("SELECT quantity FROM stocks WHERE product_id=?");
            $stockStmt->execute([$id]);
            $stockQuantity = $stockStmt->fetchColumn();

            if ($stockQuantity !== false && (int)$stockQuantity > 0) {
                throw new RuntimeException('Produk tidak dapat dihapus permanen karena masih memiliki stok. Kosongkan stok melalui transaksi resmi atau gunakan Nonaktifkan.');
            }

            // Periksa tabel transaksi/riwayat yang menggunakan product_id.
            // Tabel yang belum ada atau tidak memiliki kolom product_id akan dilewati.
            $referenceTables = [
                'client_note_items',
                'goods_requests',
                'production_requests',
                'production_reports',
                'stock_movements',
                'delivery_notes'
            ];

            foreach ($referenceTables as $table) {
                try {
                    $check = $pdo->prepare("SELECT COUNT(*) FROM `$table` WHERE product_id=?");
                    $check->execute([$id]);
                    if ((int)$check->fetchColumn() > 0) {
                        throw new RuntimeException(
                            'Produk tidak dapat dihapus permanen karena sudah memiliki riwayat transaksi (' . $table . '). Gunakan Nonaktifkan agar riwayat tetap aman.'
                        );
                    }
                } catch (PDOException $tableError) {
                    // Abaikan hanya jika tabel/kolom memang tidak tersedia pada versi database ini.
                    $message = $tableError->getMessage();
                    if (strpos($message, '42S02') === false &&
                        strpos($message, '42S22') === false &&
                        strpos($message, '1146') === false &&
                        strpos($message, '1054') === false) {
                        throw $tableError;
                    }
                }
            }

            // Baris saldo nol boleh dihapus karena belum ada pergerakan/transaksi.
            $pdo->prepare("DELETE FROM stocks WHERE product_id=? AND quantity=0")->execute([$id]);
            $pdo->prepare("DELETE FROM products WHERE id=?")->execute([$id]);
            $pdo->commit();

            // File gambar tidak dihapus otomatis agar tidak merusak file yang mungkin dipakai ulang.
            flash('Produk berhasil dihapus permanen.');
            redirect('products.php');
        }

        // Simpan atau ubah master produk.
        $id = (int)($_POST['id'] ?? 0);
        $code = ''; // Dibuat otomatis oleh sistem setelah spesifikasi produk tervalidasi.
        $name = trim($_POST['name'] ?? '');
        $length = (float)str_replace(',', '.', $_POST['length_cm'] ?? '0');
        $width = (float)str_replace(',', '.', $_POST['width_cm'] ?? '0');
        $thickness = (float)str_replace(',', '.', $_POST['thickness_cm'] ?? '0');
        $dimension4Input = trim($_POST['dimension_4_cm'] ?? '');
        $dimension4 = $dimension4Input === '' ? null : (float)str_replace(',', '.', $dimension4Input);
        $productType = trim($_POST['product_type'] ?? '');
        $gradeChoice = trim($_POST['concrete_grade'] ?? '');
        $grade = $gradeChoice === '__manual' ? strtoupper(trim($_POST['manual_grade'] ?? '')) : $gradeChoice;
        $unit = 'pcs'; // Saldo persediaan utama tetap disimpan dalam PCS.
        $desc = trim($_POST['description'] ?? '');
        $active = isset($_POST['is_active']) ? 1 : 0;
        $conversionUnit = strtoupper(trim($_POST['conversion_unit'] ?? ''));
        $conversionPcs = (float)str_replace(',', '.', trim((string)($_POST['conversion_pcs'] ?? '0')));

        // Pilihan mutu dan satuan mengikuti jenis produk.
        $gradeOptions = [
            'Paving Stone' => ['150', '200', 'K250', 'K300'],
            'Kanstein' => ['200', 'K250', 'K300'],
            'Grassblock' => ['200', 'K250', 'K300']
        ];
        $requiredUnit = [
            'Paving Stone' => 'M2',
            'Kanstein' => 'M1',
            'Grassblock' => 'M2'
        ];

        // Desimal boleh memakai koma/titik, tetapi nol di akhir desimal tidak perlu ditulis.
        // Contoh valid: 10,5 dan 10,25. Contoh yang ditolak: 10,0 dan 10,50.
        $decimalInputs = [
            trim((string)($_POST['length_cm'] ?? '')),
            trim((string)($_POST['width_cm'] ?? '')),
            trim((string)($_POST['thickness_cm'] ?? '')),
            trim((string)($_POST['dimension_4_cm'] ?? '')),
            trim((string)($_POST['conversion_pcs'] ?? ''))
        ];
        foreach ($decimalInputs as $rawValue) {
            if ($rawValue !== '' && preg_match('/[,.]0+$/', $rawValue)) {
                throw new RuntimeException('Jika memakai angka desimal, jangan akhiri dengan nol. Contoh: tulis 10 atau 10,5, bukan 10,0.');
            }
            if ($rawValue !== '' && !preg_match('/^\d+([,.]\d*[1-9])?$/', $rawValue)) {
                throw new RuntimeException('Format angka belum benar. Gunakan angka bulat atau desimal tanpa nol di bagian akhir.');
            }
        }

        if (!isset($gradeOptions[$productType])) {
            throw new RuntimeException('Pilih jenis produk Paving Stone, Kanstein, atau Grassblock.');
        }
        if (
            $name === '' || strlen($name) > 120 ||
            $length <= 0 || $width <= 0 || $thickness <= 0 ||
            ($dimension4 !== null && $dimension4 <= 0) ||
            !preg_match('/^[A-Z0-9][A-Z0-9 .\/-]{0,9}$/D', $grade) ||
            ($gradeChoice !== '__manual' && !in_array($grade, $gradeOptions[$productType], true)) ||
            $conversionUnit !== $requiredUnit[$productType] ||
            $conversionPcs <= 0
        ) {
            throw new RuntimeException('Periksa kembali kode, nama, empat ukuran produk, mutu, satuan, dan isi PCS. Mutu maksimal 10 karakter dan satuan harus sesuai jenis produk.');
        }

        // Form menyimpan isi untuk tepat 1 M² (Paving Stone) atau 1 M¹ (Kanstein).
        $selectedRatio = $conversionPcs;
        $fmt = static function (float $n): string {
            return rtrim(rtrim(number_format($n, 2, ',', ''), '0'), ',');
        };
        $sizeParts = [$fmt($length), $fmt($width), $fmt($thickness)];
        if ($dimension4 !== null) $sizeParts[] = $fmt($dimension4);
        $size = implode(' x ', $sizeParts) . ' cm';

        // Pertahankan rasio satuan lain saat produk lama diedit.
        $oldRatios = ['m2' => null, 'm1' => null];
        if ($id > 0) {
            $oldStmt = $pdo->prepare('SELECT pieces_per_m2, pieces_per_m1 FROM products WHERE id=?');
            $oldStmt->execute([$id]);
            $old = $oldStmt->fetch(PDO::FETCH_ASSOC);
            if (!$old) throw new RuntimeException('Produk yang akan diubah tidak ditemukan.');
            $oldRatios = ['m2' => $old['pieces_per_m2'], 'm1' => $old['pieces_per_m1']];
        }
        $piecesPerM2 = $conversionUnit === 'M2' ? $selectedRatio : $oldRatios['m2'];
        $piecesPerM1 = $conversionUnit === 'M1' ? $selectedRatio : $oldRatios['m1'];

        // Kode produk otomatis: awalan berbeda per jenis, ringkasan nama,
        // ukuran, mutu, dan nomor urut agar tetap unik walau nama sama.
        if ($id > 0) {
            $existingCodeStmt = $pdo->prepare("SELECT code, product_type, name, length_cm, width_cm, thickness_cm, dimension_4_cm, concrete_grade FROM products WHERE id=? LIMIT 1");
            $existingCodeStmt->execute([$id]);
            $existingProduct = $existingCodeStmt->fetch(PDO::FETCH_ASSOC);
            $code = (string)($existingProduct['code'] ?? '');
            if ($code === '') {
                throw new RuntimeException('Data produk yang akan diubah tidak ditemukan.');
            }
        }
        $originalType = ($existingProduct['product_type'] ?? '') === 'Paving Block' ? 'Paving Stone' : ($existingProduct['product_type'] ?? '');
        if (!$id || $originalType !== $productType || $existingProduct['name'] !== $name ||
            (float)$existingProduct['length_cm'] !== $length || (float)$existingProduct['width_cm'] !== $width ||
            (float)$existingProduct['thickness_cm'] !== $thickness || (float)$existingProduct['dimension_4_cm'] !== (float)$dimension4 ||
            $existingProduct['concrete_grade'] !== $grade) {
            $typePrefix = ($productType === 'Kanstein' ? 'KS' : ($productType === 'Grassblock' ? 'GB' : 'PS'));

            // Kode terstruktur: jenis + singkatan nama (2-4 karakter) +
            // ukuran + mutu + nomor urut. Ukuran dan mutu wajib menjadi bagian
            // kode agar setiap varian memiliki stok/riwayat yang terpisah.
            $typePrefix = ($productType === 'Kanstein' ? 'KS' : ($productType === 'Grassblock' ? 'GB' : 'PS'));

            $asciiName = strtoupper((string)iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name));
            $words = preg_split('/[^A-Z0-9]+/', $asciiName, -1, PREG_SPLIT_NO_EMPTY);
            $shortName = '';
            if (count($words) > 1) {
                foreach ($words as $word) {
                    $shortName .= substr($word, 0, 1);
                    if (strlen($shortName) >= 4) break;
                }
            } elseif (count($words) === 1) {
                $consonants = preg_replace('/[AEIOU]/', '', $words[0]);
                $shortName = substr($consonants, 0, 4);
                if (strlen($shortName) < 2) {
                    $shortName = substr($words[0], 0, 2);
                }
            }
            $shortName = substr($shortName !== '' ? $shortName : 'PR', 0, 4);

            $dimensionTokens = [];
            foreach ([$length, $width, $thickness, $dimension4] as $dimensionValue) {
                if ($dimensionValue === null || $dimensionValue === '') continue;
                $formatted = rtrim(rtrim(number_format((float)$dimensionValue, 2, '.', ''), '0'), '.');
                $dimensionTokens[] = str_replace('.', '', $formatted);
            }
            if (!$dimensionTokens) {
                throw new RuntimeException('Ukuran produk belum lengkap sehingga kode produk belum dapat dibuat.');
            }
            $dimensionToken = implode('X', $dimensionTokens);
            $gradeToken = strtoupper((string)preg_replace('/[^A-Z0-9]/', '', $grade));
            $baseCode = $typePrefix . '-' . $shortName . '-' . $dimensionToken . '-' . $gradeToken;

            // Empat komponen utama harus unik: jenis, singkatan nama, ukuran, dan mutu.
            // Nomor urut hanya penanda format, bukan cara mengizinkan produk spesifikasi
            // identik didaftarkan berulang kali.
            $duplicateVariantStmt = $pdo->prepare(
                "SELECT code FROM products WHERE code LIKE ? AND id <> ? LIMIT 1"
            );
            $duplicateVariantStmt->execute([$baseCode . '-%', $id]);
            $existingVariantCode = $duplicateVariantStmt->fetchColumn();

            if ($existingVariantCode) {
                throw new RuntimeException(
                    'Produk dengan jenis, nama, ukuran, dan mutu yang sama sudah terdaftar (' .
                    $existingVariantCode .
                    '). Periksa daftar Master Produk agar tidak membuat stok ganda.'
                );
            }

            $code = $baseCode . '-01';
            if (strlen($code) > 30) throw new RuntimeException('Kode otomatis melebihi 30 karakter. Persingkat spesifikasi atau mutu produk.');
        }

        // Kode otomatis tetap diperiksa ke database untuk menjaga keunikannya.
        $duplicate = $pdo->prepare("SELECT id, is_active FROM products WHERE code=? LIMIT 1");
        $duplicate->execute([$code]);
        $sameCode = $duplicate->fetch(PDO::FETCH_ASSOC);

        if ($sameCode && (!$id || (int)$sameCode['id'] !== $id) && (int)$sameCode['is_active'] === 1) {
            throw new RuntimeException('Kode produk ' . $code . ' sudah digunakan oleh produk aktif. Gunakan kode lain atau ubah produk yang sudah ada.');
        }
        if ($sameCode && $id && (int)$sameCode['id'] !== $id) {
            throw new RuntimeException('Kode produk ' . $code . ' sudah terdaftar pada produk lain.');
        }

        $image = upload_file(
            $_FILES['image'] ?? [],
            ['jpg', 'png'],
            2 * 1024 * 1024,
            __DIR__ . '/uploads/products'
        );
        $imagePath = $image ? 'uploads/products/' . $image : null;

        if ($id) {
            $sql = "UPDATE products SET code=?, product_type=?, name=?, size=?, length_cm=?, width_cm=?, thickness_cm=?, dimension_4_cm=?, concrete_grade=?, unit=?, pieces_per_m2=?, pieces_per_m1=?, description=?, is_active=?";
            $params = [$code, $productType, $name, $size, $length, $width, $thickness, $dimension4, $grade, $unit, $piecesPerM2, $piecesPerM1, $desc, $active];
            if ($imagePath) {
                $sql .= ", image_path=?";
                $params[] = $imagePath;
            }
            $sql .= " WHERE id=?";
            $params[] = $id;
            $pdo->prepare($sql)->execute($params);
            $savedMessage = 'Data produk berhasil diperbarui.';
        } elseif ($sameCode && (int)$sameCode['is_active'] === 0) {
            $restoreId = (int)$sameCode['id'];
            $restoreStmt = $pdo->prepare('SELECT pieces_per_m2, pieces_per_m1 FROM products WHERE id=?');
            $restoreStmt->execute([$restoreId]);
            $restoreRatios = $restoreStmt->fetch(PDO::FETCH_ASSOC) ?: ['pieces_per_m2' => null, 'pieces_per_m1' => null];
            if ($conversionUnit === 'M2') {
                $piecesPerM1 = $restoreRatios['pieces_per_m1'];
            } else {
                $piecesPerM2 = $restoreRatios['pieces_per_m2'];
            }
            $sql = "UPDATE products SET product_type=?, name=?, size=?, length_cm=?, width_cm=?, thickness_cm=?, dimension_4_cm=?, concrete_grade=?, unit=?, pieces_per_m2=?, pieces_per_m1=?, description=?, is_active=?";
            $params = [$productType, $name, $size, $length, $width, $thickness, $dimension4, $grade, $unit, $piecesPerM2, $piecesPerM1, $desc, $active];
            if ($imagePath) {
                $sql .= ", image_path=?";
                $params[] = $imagePath;
            }
            $sql .= " WHERE id=?";
            $params[] = $restoreId;
            $pdo->prepare($sql)->execute($params);
            $savedMessage = $active
                ? 'Produk dengan kode ' . $code . ' ditemukan dalam status nonaktif dan berhasil diaktifkan kembali. Riwayat dan stok lama tetap dipakai.'
                : 'Data produk lama diperbarui dan tetap nonaktif.';
        } else {
            $s = $pdo->prepare(
                "INSERT INTO products
                (code,product_type,name,size,length_cm,width_cm,thickness_cm,dimension_4_cm,concrete_grade,unit,pieces_per_m2,pieces_per_m1,description,is_active,image_path)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
            );
            $s->execute([
                $code, $productType, $name, $size, $length, $width, $thickness, $dimension4,
                $grade, $unit, $piecesPerM2, $piecesPerM1, $desc, $active, $imagePath
            ]);
            // Master produk tidak membuat saldo stok. Baris stok dibuat saat transaksi stok pertama.
            $savedMessage = 'Data produk berhasil disimpan. Stok belum dibuat; catat stok awal melalui menu Gudang.';
        }

        flash($savedMessage);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash(friendly_error_message($e), 'error');
    }

    redirect('products.php');
}

$edit = null;
if (isset($_GET['edit'])) {
    $s = $pdo->prepare("SELECT * FROM products WHERE id=?");
    $s->execute([(int)$_GET['edit']]);
    $edit = $s->fetch();
    if ($edit) {
        // Kompatibilitas data lama yang hanya menyimpan ukuran sebagai teks.
        $parts = [];
        if (preg_match('/([0-9]+(?:[.,][0-9]+)?)\s*x\s*([0-9]+(?:[.,][0-9]+)?)\s*x\s*([0-9]+(?:[.,][0-9]+)?)(?:\s*x\s*([0-9]+(?:[.,][0-9]+)?))?/i', $edit['size'] ?? '', $parts)) {
            $edit['length_cm'] = $edit['length_cm'] ?? str_replace(',', '.', $parts[1]);
            $edit['width_cm'] = $edit['width_cm'] ?? str_replace(',', '.', $parts[2]);
            $edit['thickness_cm'] = $edit['thickness_cm'] ?? str_replace(',', '.', $parts[3]);
            $edit['dimension_4_cm'] = $edit['dimension_4_cm'] ?? (isset($parts[4]) ? str_replace(',', '.', $parts[4]) : '');
        }
    }
}

$rows = $pdo->query("SELECT * FROM products ORDER BY name,size,concrete_grade")->fetchAll();
$page_title = 'Data Produk';
require 'includes/header.php';
?>

<div class="page-title">
    <div>
        <h1>Master Data Produk</h1>
        <p>Kelola jenis, ukuran, mutu beton, dan gambar produk paving block Merriena Jaya.</p>
    </div>
</div>

<section class="panel">
    <h2><?= $edit ? 'Ubah Produk' : 'Tambah Produk Baru' ?></h2>
    <form method="post" enctype="multipart/form-data">
        <?php csrf_field(); ?>
        <input type="hidden" name="id" value="<?= e($edit['id'] ?? '') ?>">

        <h3>Identitas Produk</h3>
        <?php
            $currentType = $edit['product_type'] ?? 'Paving Stone';
            if ($currentType === 'Paving Block') $currentType = 'Paving Stone';
            if (!in_array($currentType, ['Paving Stone', 'Kanstein', 'Grassblock'], true)) $currentType = 'Paving Stone';
            $currentUnit = $currentType === 'Kanstein' ? 'M1' : 'M2';
            $currentRatio = $currentUnit === 'M1'
                ? ($edit['pieces_per_m1'] ?? '')
                : ($edit['pieces_per_m2'] ?? '');
            $currentGrades = $currentType !== 'Paving Stone'
                ? ['200', 'K250', 'K300']
                : ['150', '200', 'K250', 'K300'];
            $currentGrade = $edit['concrete_grade'] ?? '';
            $manualSelected = $currentGrade !== '' && !in_array($currentGrade, $currentGrades, true);
            $displayNumber = static function ($value): string {
                $value = (string)$value;
                return strpos($value, '.') !== false ? rtrim(rtrim($value, '0'), '.') : $value;
            };
        ?>
        <div class="formgrid">
            <label class="form-span-2">Kode Produk
                <input id="generated-product-code" type="text" value="<?= e($edit['code'] ?? 'Kode akan dibuat otomatis setelah spesifikasi diisi') ?>"
                       readonly aria-readonly="true">
                <small class="hint">Contoh: PS-KB-21X105X8-150-01.</small>
            </label>

            <fieldset class="choice-field">
                <legend>Jenis Produk</legend>
                <div class="choice-options">
                    <label class="choice-card">
                        <input type="radio" name="product_type" value="Paving Stone"
                               <?= $currentType === 'Paving Stone' ? 'checked' : '' ?> required>
                        <span>Paving Stone</span>
                    </label>
                    <label class="choice-card">
                        <input type="radio" name="product_type" value="Kanstein"
                               <?= $currentType === 'Kanstein' ? 'checked' : '' ?>>
                        <span>Kanstein</span>
                    </label>
                    <label class="choice-card">
                        <input type="radio" name="product_type" value="Grassblock"
                               <?= $currentType === 'Grassblock' ? 'checked' : '' ?>>
                        <span>Grassblock</span>
                    </label>
                </div>
            </fieldset>

            <label>Nama Produk
                <input name="name" maxlength="120" placeholder="Contoh: Kotak Besar / Curbin L"
                       value="<?= e($edit['name'] ?? '') ?>" required>
            </label>

            <div class="dimension-field form-span-2">
                <span class="field-label">Ukuran Produk (cm)</span>
                <div class="dimension-inputs">
                    <label class="dimension-control">
                        <span id="dimension-label-1">Panjang</span>
                        <input type="text" inputmode="decimal" pattern="[0-9]+([,.][0-9]*[1-9])?" autocomplete="off"
                               name="length_cm" placeholder="Dimensi 1"
                               value="<?= e($displayNumber($edit['length_cm'] ?? '')) ?>" required>
                    </label>
                    <span class="dimension-times">×</span>
                    <label class="dimension-control">
                        <span id="dimension-label-2">Lebar</span>
                        <input type="text" inputmode="decimal" pattern="[0-9]+([,.][0-9]*[1-9])?" autocomplete="off"
                               name="width_cm" placeholder="Dimensi 2"
                               value="<?= e($displayNumber($edit['width_cm'] ?? '')) ?>" required>
                    </label>
                    <span class="dimension-times">×</span>
                    <label class="dimension-control">
                        <span id="dimension-label-3">Tebal</span>
                        <input type="text" inputmode="decimal" pattern="[0-9]+([,.][0-9]*[1-9])?" autocomplete="off"
                               name="thickness_cm" placeholder="Dimensi 3"
                               value="<?= e($displayNumber($edit['thickness_cm'] ?? '')) ?>" required>
                    </label>
                    <span class="dimension-times">×</span>
                    <label class="dimension-control">
                        <span id="dimension-label-4">Dimensi ke-4 (opsional)</span>
                        <input type="text" inputmode="decimal" pattern="[0-9]+([,.][0-9]*[1-9])?" autocomplete="off"
                               name="dimension_4_cm" placeholder="Dimensi 4"
                               value="<?= e($displayNumber($edit['dimension_4_cm'] ?? '')) ?>">
                    </label>
                </div>
                <small class="hint" id="dimension-help">
                    Paving Stone: masukkan panjang × lebar × tebal. Dimensi keempat diisi jika tercantum pada spesifikasi produk.
                </small>
            </div>

            <fieldset class="choice-field">
                <legend>Mutu Beton</legend>
                <div class="choice-options" id="grade-options">
                    <?php foreach (['150', '200', 'K250', 'K300'] as $g): ?>
                        <label class="choice-card" data-grade="<?= e($g) ?>" data-for="Paving Stone">
                            <input type="radio" name="concrete_grade" value="<?= e($g) ?>"
                                   <?= $currentType === 'Paving Stone' && $currentGrade === $g ? 'checked' : '' ?>>
                            <span><?= e($g) ?></span>
                        </label>
                    <?php endforeach; ?>
                    <?php foreach (['200', 'K250', 'K300'] as $g): ?>
                        <label class="choice-card" data-grade="<?= e($g) ?>" data-for="Grassblock">
                            <input type="radio" name="concrete_grade" value="<?= e($g) ?>"
                                   <?= $currentType === 'Grassblock' && $currentGrade === $g ? 'checked' : '' ?>>
                            <span><?= e($g) ?></span>
                        </label>
                    <?php endforeach; ?>
                    <?php foreach (['200', 'K250', 'K300'] as $g): ?>
                        <label class="choice-card" data-grade="<?= e($g) ?>" data-for="Kanstein">
                            <input type="radio" name="concrete_grade" value="<?= e($g) ?>"
                                   <?= $currentType === 'Kanstein' && $currentGrade === $g ? 'checked' : '' ?>>
                            <span><?= e($g) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <label class="choice-card" style="margin-top:8px">
                    <input type="radio" name="concrete_grade" value="__manual" <?= $manualSelected ? 'checked' : '' ?>>
                    <span>Mutu lainnya (manual)</span>
                </label>
                <label id="manual-grade-field" <?= $manualSelected ? '' : 'hidden' ?>>Mutu beton manual
                    <input type="text" name="manual_grade" id="manual-grade" maxlength="10" placeholder="Contoh: K350 atau K400" value="<?= e($manualSelected ? $currentGrade : '') ?>" <?= $manualSelected ? 'required' : 'disabled' ?>>
                </label>
                <small class="hint">Pilih mutu yang tersedia atau masukkan mutu lainnya secara manual (maks. 10 karakter).</small>
            </fieldset>

            <fieldset class="choice-field">
                <legend>Satuan Konversi</legend>
                <div class="choice-options" id="unit-options">
                    <label class="choice-card" data-unit="M2">
                        <input type="radio" name="conversion_unit" value="M2"
                               <?= $currentUnit === 'M2' ? 'checked' : '' ?>>
                        <span>M²</span>
                    </label>
                    <label class="choice-card" data-unit="M1">
                        <input type="radio" name="conversion_unit" value="M1"
                               <?= $currentUnit === 'M1' ? 'checked' : '' ?>>
                        <span>M¹</span>
                    </label>
                </div>
                <small class="hint" id="unit-help">
                    Paving Stone menggunakan M². Kanstein menggunakan M¹.
                </small>
            </fieldset>

            <label class="form-span-2" id="conversion-label">
                Isi PCS untuk 1 <?= $currentUnit === 'M1' ? 'M¹' : 'M²' ?>
                <input type="text" inputmode="decimal" name="conversion_pcs" id="conversion-pcs"
                       pattern="[0-9]+([,.][0-9]*[1-9])?" autocomplete="off" placeholder="Masukkan jumlah PCS"
                       value="<?= e($displayNumber($currentRatio)) ?>" required>
                <small class="hint" id="conversion-help">
                    Isi jumlah keping yang setara dengan 1 <?= $currentUnit === 'M1' ? 'meter panjang' : 'meter persegi' ?> untuk produk ini.
                </small>
            </label>

            <label class="form-span-2">Foto Produk (JPG/JPEG/PNG, maksimal 2 MB)
                <input type="file" name="image" accept=".jpg,.jpeg,.png">
            </label>
        </div>

        <?php if (!empty($edit['image_path'])): ?>
            <p><img src="<?= e($edit['image_path']) ?>" alt="Foto produk" style="max-width:150px"></p>
        <?php endif; ?>

        <label>Spesifikasi / Deskripsi Produk
            <textarea name="description" placeholder="Keterangan tambahan produk..."><?= e($edit['description'] ?? '') ?></textarea>
        </label>

        <label class="check">
            <input type="checkbox" name="is_active" <?= !$edit || ($edit['is_active'] ?? 0) ? 'checked' : '' ?>>
            Produk Aktif
        </label>
        <button class="btn primary">Simpan Produk</button>
    </form>
</section>

<section class="panel">
    <h2>Daftar Master Produk</h2>
    <table class="product-master-table">
        <colgroup><col style="width:5%"><col style="width:17%"><col style="width:8%"><col style="width:11%"><col style="width:10%"><col style="width:6%"><col style="width:11%"><col style="width:5%"><col style="width:7%"><col style="width:20%"></colgroup>
        <tr>
            <th>Foto</th><th>Kode</th><th>Jenis</th><th>Nama Produk</th><th>Ukuran</th>
            <th>Mutu</th><th>Konversi</th><th>Satuan</th><th>Status</th><th>Aksi</th>
        </tr>
        <?php foreach ($rows as $r): ?>
        <tr>
            <td>
                <?php if ($r['image_path']): ?>
                    <img src="<?= e($r['image_path']) ?>" style="max-width:55px" alt="">
                <?php endif; ?>
            </td>
            <td><?= e($r['code']) ?></td>
            <td><?= e(($r['product_type'] ?? '') === 'Paving Block' ? 'Paving Stone' : ($r['product_type'] ?? '-')) ?></td>
            <td><?= e($r['name']) ?></td>
            <td><?= e($r['size'] ?? '-') ?></td>
            <td><?= e($r['concrete_grade'] ?? '-') ?></td>
            <td>
                <?= $r['pieces_per_m2'] !== null ? format_decimal_compact($r['pieces_per_m2']) . ' PCS/m²' : '' ?>
                <?= $r['pieces_per_m1'] !== null ? ($r['pieces_per_m2'] !== null ? '<br>' : '') . format_decimal_compact($r['pieces_per_m1']) . ' PCS/m¹' : '' ?>
                <?= $r['pieces_per_m2'] === null && $r['pieces_per_m1'] === null ? '-' : '' ?>
            </td>
            <td>PCS</td>
            <td><?= (int)$r['is_active'] === 1 ? 'Aktif' : 'Nonaktif' ?></td>
            <td class="product-actions">
                <a class="btn small" href="?edit=<?= (int)$r['id'] ?>">Ubah</a>

                <?php if ((int)$r['is_active'] === 1): ?>
                    <form method="post" onsubmit="return confirm('Nonaktifkan produk ini? Produk tidak muncul untuk transaksi baru, tetapi stok dan riwayat tetap tersimpan.');">
                        <?php csrf_field(); ?>
                        <input type="hidden" name="action" value="deactivate">
                        <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                        <button class="btn small" type="submit">Nonaktifkan</button>
                    </form>
                <?php else: ?>
                    <form method="post" onsubmit="return confirm('Aktifkan kembali produk ini?');">
                        <?php csrf_field(); ?>
                        <input type="hidden" name="action" value="activate">
                        <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                        <button class="btn small" type="submit">Aktifkan</button>
                    </form>
                <?php endif; ?>

                <form method="post" onsubmit="return confirm('Hapus permanen produk ini? Penghapusan hanya berhasil jika belum ada stok dan belum memiliki riwayat transaksi.');">
                    <?php csrf_field(); ?>
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                    <button class="btn danger small" type="submit">Hapus</button>
                </form>
            </td>
        </tr>
        <?php endforeach; ?>
    </table>
</section>

<script>
(function () {
    const typeRadios = document.querySelectorAll('input[name="product_type"]');
    const gradeCards = document.querySelectorAll('#grade-options .choice-card');
    const gradeRadios = document.querySelectorAll('input[name="concrete_grade"]');
    const unitCards = document.querySelectorAll('#unit-options .choice-card');
    const unitRadios = document.querySelectorAll('input[name="conversion_unit"]');
    const conversionInput = document.getElementById('conversion-pcs');
    const conversionLabel = document.getElementById('conversion-label');
    const conversionHelp = document.getElementById('conversion-help');
    const dimensionHelp = document.getElementById('dimension-help');
    const codePreview = document.getElementById('generated-product-code');
    const nameInput = document.querySelector('input[name="name"]');
    const dimensionInputs = [
        document.querySelector('input[name="length_cm"]'),
        document.querySelector('input[name="width_cm"]'),
        document.querySelector('input[name="thickness_cm"]'),
        document.querySelector('input[name="dimension_4_cm"]')
    ];
    const manualGrade = document.getElementById('manual-grade');
    const manualField = document.getElementById('manual-grade-field');
    let initialSignature = null;
    const existingProductCode = <?= json_encode($edit['code'] ?? '') ?>;
    const dimensionLabels = [
        document.getElementById('dimension-label-1'),
        document.getElementById('dimension-label-2'),
        document.getElementById('dimension-label-3'),
        document.getElementById('dimension-label-4')
    ];

    function selectedType() {
        const selected = document.querySelector('input[name="product_type"]:checked');
        return selected ? selected.value : 'Paving Stone';
    }

    function makeShortProductName(value) {
        const normalized = (value || '')
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .toUpperCase()
            .trim();
        const words = normalized.split(/[^A-Z0-9]+/).filter(Boolean);

        if (words.length > 1) {
            return words.map(word => word.charAt(0)).join('').slice(0, 4) || 'PR';
        }
        if (words.length === 1) {
            const consonants = words[0].replace(/[AEIOU]/g, '');
            return (consonants.length >= 2 ? consonants.slice(0, 4) : words[0].slice(0, 2)) || 'PR';
        }
        return 'NAMA';
    }

    function makeDimensionCode(value) {
        if (!value) return '';
        const normalized = String(value).trim().replace(',', '.');
        if (!/^\d+(\.\d+)?$/.test(normalized)) return '';
        const number = Number(normalized);
        if (!Number.isFinite(number) || number <= 0) return '';
        // Samakan dengan PHP: 2 angka desimal maksimum, nol di belakang dihapus,
        // lalu tanda desimal dihilangkan. Contoh 10,5 menjadi 105.
        const formatted = number.toFixed(2).replace(/0+$/, '').replace(/\.$/, '');
        return formatted.replace('.', '');
    }

    function updateCodePreview() {
        if (!codePreview) return;


        const prefix = selectedType() === 'Kanstein' ? 'KS' : (selectedType() === 'Grassblock' ? 'GB' : 'PS');
        const name = makeShortProductName(nameInput ? nameInput.value : '');
        const dims = dimensionInputs
            .map(input => input ? makeDimensionCode(input.value) : '')
            .filter(Boolean)
            .join('X');
        const grade = document.querySelector('input[name="concrete_grade"]:checked');
        const gradeValue = grade ? (grade.value === '__manual' ? manualGrade.value.trim() : grade.value) : '';
        const gradeToken = gradeValue.toUpperCase().replace(/[^A-Z0-9]/g, '') || 'MUTU';
        const signature = JSON.stringify([selectedType(), nameInput.value.trim(), ...dimensionInputs.map(i => Number(i.value.replace(',', '.'))), gradeValue.toUpperCase()]);
        if (initialSignature === null) initialSignature = signature;
        if (existingProductCode && signature === initialSignature) { codePreview.value = existingProductCode; return; }

        codePreview.value = prefix + '-' + name + '-' +
            (dims || 'UKURAN') + '-' + gradeToken + '-01';
    }

    function updateForm() {
        const type = selectedType();
        const isKanstein = type === 'Kanstein';
        const allowedGrades = (isKanstein || type === 'Grassblock') ? ['200', 'K250', 'K300'] : ['150', '200', 'K250', 'K300'];
        const requiredUnit = isKanstein ? 'M1' : 'M2';

        const previousGrade = document.querySelector('input[name="concrete_grade"]:checked')?.value;
        gradeCards.forEach(card => {
            const visible = card.dataset.for === type;
            card.hidden = !visible;
            const radio = card.querySelector('input');
            radio.disabled = !visible;
            if (!visible) radio.checked = false;
        });

        const currentGrade = document.querySelector('input[name="concrete_grade"]:checked');
        if (!currentGrade) {
            const firstAllowed = Array.from(gradeRadios).find(r => r.value === previousGrade && !r.disabled) || Array.from(gradeRadios).find(r => allowedGrades.includes(r.value) && !r.disabled);
            if (firstAllowed) firstAllowed.checked = true;
        }
        gradeRadios.forEach(r => r.required = !r.disabled);

        unitCards.forEach(card => {
            const radio = card.querySelector('input');
            const available = card.dataset.unit === requiredUnit;
            card.hidden = !available;
            radio.disabled = !available;
            radio.checked = available;
        });

        const unitText = isKanstein ? 'M¹' : 'M²';
        conversionLabel.firstChild.textContent = 'Isi PCS untuk 1 ' + unitText;
        conversionHelp.textContent = isKanstein
            ? 'Masukkan jumlah keping yang dibutuhkan untuk 1 meter panjang Kanstein.'
            : 'Masukkan jumlah keping untuk 1 meter persegi ' + (type === 'Grassblock' ? 'Grassblock.' : 'Paving Stone.');

        if (isKanstein) {
            dimensionLabels[0].textContent = 'Panjang';
            dimensionLabels[1].textContent = 'Tinggi';
            dimensionLabels[2].textContent = 'Lebar sisi 1';
            dimensionLabels[3].textContent = 'Lebar sisi 2 (opsional)';
            dimensionHelp.textContent = 'Kanstein dapat memiliki profil dengan empat ukuran. Masukkan ukuran mengikuti urutan yang tercantum pada katalog (contoh: 40 × 30 × 11 × 18 cm).';
        } else {
            dimensionLabels[0].textContent = 'Panjang';
            dimensionLabels[1].textContent = 'Lebar';
            dimensionLabels[2].textContent = 'Tebal';
            dimensionLabels[3].textContent = 'Dimensi ke-4 (opsional)';
            dimensionHelp.textContent = (type === 'Grassblock' ? 'Grassblock' : 'Paving Stone') + ' memakai panjang × lebar × tebal. Isi dimensi keempat jika tercantum pada spesifikasi produk.';
        }

        updateManualGrade();
    }

    typeRadios.forEach(radio => radio.addEventListener('change', () => {
        updateForm();
        updateCodePreview();
    }));
    [nameInput, ...dimensionInputs].forEach(input => {
        if (input) input.addEventListener('input', updateCodePreview);
    });
    function updateManualGrade() {
        const active = document.querySelector('input[name="concrete_grade"]:checked')?.value === '__manual';
        manualField.hidden = !active;
        manualField.style.display = active ? '' : 'none';
        manualGrade.disabled = !active;
        manualGrade.required = active;
    }
    gradeRadios.forEach(radio => radio.addEventListener('change', () => { updateManualGrade(); updateCodePreview(); }));
    manualGrade.addEventListener('input', updateCodePreview);
    updateForm();
    updateCodePreview();
})();
</script>

<?php require 'includes/footer.php'; ?>
