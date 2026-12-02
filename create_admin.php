<?php
// Jalankan dari CLI saja: php create_admin.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once 'config/database.php';
$s=$pdo->query("SELECT id FROM users WHERE role='owner' LIMIT 1");
if($s->fetch()){echo "Akun Owner sudah tersedia. Tidak ada perubahan.\n";exit;}
$username='owner';$password=getenv('OWNER_INITIAL_PASSWORD') ?: '';
if(strlen($password)<12){fwrite(STDERR,"Set OWNER_INITIAL_PASSWORD minimal 12 karakter sebelum menjalankan script.\n");exit(1);}
$hash=password_hash($password,PASSWORD_DEFAULT);
$st=$pdo->prepare("INSERT INTO users(username,password,role) VALUES(?,?,'owner')");
$st->execute([$username,$hash]);
echo "Akun Owner berhasil dibuat. Username: owner. Segera ubah password setelah login.\n";
