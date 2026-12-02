<?php
require_once __DIR__ . '/config.php';
try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
         PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
} catch (PDOException $e) {
    error_log('Merriena Jaya database: ' . $e->getMessage());
    http_response_code(503);
    exit('Koneksi database gagal. Periksa layanan MySQL, nama database dan log PHP. Data tidak dihapus oleh aplikasi.');
}
