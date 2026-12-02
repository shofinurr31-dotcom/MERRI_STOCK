<?php
require_once __DIR__ . '/config.php';
try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
} catch (PDOException $e) {
    http_response_code(503);
    die('Sistem sementara belum dapat terhubung ke penyimpanan data. Pastikan layanan database aktif, lalu coba beberapa saat lagi. Jika masalah berlanjut, hubungi pengelola sistem.');
}
