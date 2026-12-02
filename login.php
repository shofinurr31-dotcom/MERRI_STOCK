
<?php
require_once 'config/database.php';
require_once 'includes/auth.php';

if (is_logged_in()) {
    redirect('dashboard.php');
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $stmt = $pdo->prepare("
        SELECT id, username, password, role, is_active
        FROM users
        WHERE username = ?
        LIMIT 1
    ");

    $stmt->execute([trim($_POST['username'] ?? '')]);
    $user = $stmt->fetch();

    if (
        $user &&
        (int) $user['is_active'] === 1 &&
        password_verify($_POST['password'] ?? '', $user['password'])
    ) {
        session_regenerate_id(true);

        $_SESSION = [];
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['role'] = $user['role'];
        $_SESSION['role_label'] = role_label($user['role']);
        $_SESSION['csrf'] = bin2hex(random_bytes(32));

        redirect('dashboard.php');
    }

    $error = 'Username atau password salah, atau akun tidak aktif.';
}

$page_title = 'Login';
$page_class = 'page-login';
require 'includes/header.php';
?>

<div class="login-wrap">
    <section class="login-card login-landscape">
        <div class="login-visual" aria-label="Lokasi persediaan paving block Merriena Jaya">
            <div class="login-visual-copy">
                <span>CV. MERRIENA JAYA</span>
                <h2>Produksi terkelola.<br>Persediaan terkendali.</h2>
                <p>Sistem manajemen produksi dan stok paving block.</p>
            </div>
        </div>
        <div class="login-content">
            <div class="login-brand">
                <img src="assets/images/logo-mj-mark-transparent.png" alt="" class="login-logo">
                <div><strong>Merriena Jaya</strong><small>Spesialis Paving Block</small></div>
            </div>

        <div class="login-heading">
            <p class="eyebrow">
                SISTEM MANAJEMEN PRODUKSI DAN STOK PAVING BLOCK
            </p>

            <h1>Selamat Datang</h1>

            <p>
                Masuk untuk mengelola produksi dan persediaan paving block.
            </p>
        </div>

        <?php if ($error): ?>
            <div class="alert error">
                <?= e($error) ?>
            </div>
        <?php endif; ?>

        <form method="post" class="login-form">
            <?php csrf_field(); ?>

            <label>
                Username
                <input
                    name="username"
                    autocomplete="username"
                    placeholder="Masukkan username"
                    required
                >
            </label>

            <label>
                Password
                <input
                    type="password"
                    name="password"
                    autocomplete="current-password"
                    placeholder="Masukkan password"
                    required
                >
            </label>

            <button type="submit" class="btn primary full">
                Masuk
            </button>
        </form>

        <p class="login-footnote">CV. Merriena Jaya</p>

        </div>
    </section>
</div>

<?php require 'includes/footer.php'; ?>
