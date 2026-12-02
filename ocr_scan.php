<?php
/**
 * Gerbang OCR untuk form Buat Nota.
 * MODE SIMULASI tidak menjalankan CNN dan tidak mengambil isi berkas.
 * MODE API mengirim berkas hanya ke endpoint Pina yang dikonfigurasi oleh pengelola.
 * Keluaran disimpan sementara di session sampai Owner menyimpan nota.
 */
require_once 'config/database.php';
require_once 'includes/auth.php';
require_role('owner');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function ocrReply(int $status, array $result): void {
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function ocrField($value): string {
    if (is_array($value)) $value = $value['value'] ?? '';
    return is_scalar($value) ? trim((string)$value) : '';
}
function ocrDate(string $value): string {
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        $d = DateTime::createFromFormat('!Y-m-d', $value);
        return $d && $d->format('Y-m-d') === $value ? $value : '';
    }
    return '';
}
function normalizedOcr(array $payload, PDO $pdo): array {
    $doc = $payload['fields'] ?? $payload;
    if (!is_array($doc)) $doc = [];
    $items = $doc['items'] ?? ($payload['items'] ?? []);
    if (!is_array($items)) $items = [];
    $products = $pdo->query('SELECT id, code, name FROM products WHERE is_active = 1')->fetchAll(PDO::FETCH_ASSOC);
    $normalizedItems = [];
    foreach (array_slice($items, 0, 30) as $item) {
        if (!is_array($item)) continue;
        $name = ocrField($item['product_name'] ?? $item['name'] ?? '');
        $code = ocrField($item['product_code'] ?? '');
        $qty = filter_var(ocrField($item['quantity'] ?? ''), FILTER_VALIDATE_INT);
        $match = null;
        foreach ($products as $product) {
            if ($code !== '' && strcasecmp(trim($product['code']), $code) === 0) {
                $match = (int)$product['id']; break;
            }
            if ($name !== '' && strcasecmp(trim($product['name']), $name) === 0) {
                $match = (int)$product['id']; break;
            }
        }
        $normalizedItems[] = [
            'product_name' => mbSafeTruncate($name, 120),
            'product_code' => mbSafeTruncate($code, 30),
            'product_id' => $match,
            'quantity' => ($qty !== false && $qty > 0) ? $qty : null,
            'unit' => mbSafeTruncate(ocrField($item['unit'] ?? ''), 20)
        ];
    }
    return [
        'document_number' => mbSafeTruncate(ocrField($doc['document_number'] ?? $doc['note_number'] ?? ''), 80),
        'document_date' => ocrDate(ocrField($doc['document_date'] ?? $doc['note_date'] ?? '')),
        'client_name' => mbSafeTruncate(ocrField($doc['client_name'] ?? ''), 160),
        'items' => $normalizedItems
    ];
}
function mbSafeTruncate(string $value, int $limit): string {
    return function_exists('mb_substr') ? mb_substr($value, 0, $limit, 'UTF-8') : substr($value, 0, $limit);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') ocrReply(405, ['ok'=>false,'message'=>'Gunakan tombol Baca Nota pada formulir.']);
if (empty($_SESSION['csrf']) || !is_string($_POST['csrf'] ?? null) || !hash_equals($_SESSION['csrf'], $_POST['csrf'])) {
    ocrReply(403, ['ok'=>false,'message'=>'Sesi formulir sudah tidak berlaku. Muat ulang halaman, lalu coba lagi.']);
}
$file = $_FILES['attachment'] ?? null;
if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
    ocrReply(422, ['ok'=>false,'message'=>'Pilih foto atau PDF nota terlebih dahulu.']);
}
if (($file['size'] ?? 0) < 1 || $file['size'] > 5 * 1024 * 1024) {
    ocrReply(422, ['ok'=>false,'message'=>'Berkas harus berukuran maksimal 5 MB.']);
}
$mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
$allowed = ['image/jpeg'=>'jpg','image/png'=>'png','application/pdf'=>'pdf'];
if (!isset($allowed[$mime])) {
    ocrReply(422, ['ok'=>false,'message'=>'Gunakan foto JPG, JPEG, PNG, atau PDF.']);
}
$mode = strtolower(trim((string)(getenv('PINA_OCR_MODE') ?: 'simulation')));
if (!in_array($mode, ['simulation','api'], true)) $mode = 'simulation';
$payload = [];
if ($mode === 'simulation') {
    // Data demonstrasi tetap, BUKAN hasil pembacaan berkas yang diunggah.
    $payload = [
        'document_number'=>'CONTOH-001',
        'document_date'=>date('Y-m-d'),
        'client_name'=>'Contoh Klien (ubah sesuai nota)',
        'items'=>[['product_name'=>'Contoh produk (pilih manual)', 'quantity'=>100, 'unit'=>'PCS']]
    ];
} else {
    $endpoint = trim((string)getenv('PINA_OCR_API_URL'));
    $parts = parse_url($endpoint);
    $host = strtolower($parts['host'] ?? '');
    $scheme = strtolower($parts['scheme'] ?? '');
    $local = in_array($host, ['127.0.0.1','localhost'], true);
    if (!$parts || !in_array($scheme, ['http','https'], true) || ($scheme !== 'https' && !$local)
        || empty($parts['host']) || !empty($parts['user']) || !empty($parts['pass'])) {
        ocrReply(503, ['ok'=>false,'message'=>'Alamat API OCR belum dikonfigurasi dengan aman. Hubungi pengelola sistem.']);
    }
    if (!function_exists('curl_init')) ocrReply(503, ['ok'=>false,'message'=>'Fitur penghubung OCR memerlukan ekstensi cURL pada PHP.']);
    $token = (string)(getenv('PINA_OCR_API_TOKEN') ?: '');
    if ($token === '') ocrReply(503, ['ok'=>false,'message'=>'Token layanan OCR belum dikonfigurasi. Hubungi pengelola sistem.']);
    $ch = curl_init($endpoint);
    $replyBody = '';
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => ['file' => new CURLFile($file['tmp_name'], $mime, basename((string)$file['name']))],
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer '.$token],
        CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 25,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_WRITEFUNCTION => static function($ch, $chunk) use (&$replyBody) {
            if (strlen($replyBody) + strlen($chunk) > 1024 * 1024) return 0;
            $replyBody .= $chunk;
            return strlen($chunk);
        }
    ]);
    $sent = curl_exec($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($sent === false || $http < 200 || $http >= 300) {
        ocrReply(502, ['ok'=>false,'message'=>'Layanan OCR belum berhasil membaca nota. Periksa koneksi atau lanjutkan dengan input manual.']);
    }
    $response = json_decode($replyBody, true);
    if (!is_array($response) || (($response['success'] ?? true) === false)) {
        ocrReply(502, ['ok'=>false,'message'=>'Format hasil layanan OCR belum sesuai. Periksa adapter atau lanjutkan dengan input manual.']);
    }
    $payload = $response;
}
$normalized = normalizedOcr($payload, $pdo);
$scanToken = bin2hex(random_bytes(16));
$_SESSION['ocr_scan'] = [
    'token'=>$scanToken,
    'sha256'=>hash_file('sha256', $file['tmp_name']),
    'at'=>time(),
    'mode'=>$mode,
    'normalized'=>$normalized,
    'payload'=>$payload
];
ocrReply(200, [
    'ok'=>true,
    'mode'=>$mode,
    'message'=>$mode==='simulation'
        ? 'MODE SIMULASI: contoh berikut bukan hasil membaca nota asli. Semua data wajib diperiksa dan diganti sesuai nota.'
        : 'OCR selesai membaca dokumen. Periksa seluruh hasil sebelum menyimpan nota.',
    'scan_token'=>$scanToken,
    'extracted'=>$normalized
]);
