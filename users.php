
<?php
require_once 'config/database.php';
require_once 'includes/auth.php';
require_role('owner');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $action = $_POST['action'] ?? 'create';
    $id = (int)($_POST['id'] ?? 0);

    try {
        if ($action === 'create') {
            $username = trim($_POST['username'] ?? '');
            $password = $_POST['password'] ?? '';
            $r = $_POST['role'] ?? '';

            if (
                $username === '' ||
                strlen($password) < 8 ||
                !in_array($r, ['owner', 'production', 'warehouse'], true)
            ) {
                throw new RuntimeException(
                    'Username, role, atau password tidak valid.'
                );
            }

            $s = $pdo->prepare(
                "INSERT INTO users(username,password,role)
                 VALUES(?,?,?)"
            );

            $s->execute([
                $username,
                password_hash($password, PASSWORD_DEFAULT),
                $r
            ]);

            flash('Akun berhasil dibuat.');

        } elseif ($action === 'update') {
            $username = trim($_POST['username'] ?? '');
            $r = $_POST['role'] ?? '';
            $active = isset($_POST['is_active']) ? 1 : 0;

            if (
                !$id ||
                $username === '' ||
                !in_array($r, ['owner', 'production', 'warehouse'], true)
            ) {
                throw new RuntimeException('Data akun tidak valid.');
            }

            if (
                $id === (int)$_SESSION['user_id'] &&
                (!$active || $r !== 'owner')
            ) {
                throw new RuntimeException(
                    'Akun yang sedang digunakan tidak boleh dinonaktifkan atau diubah perannya sendiri.'
                );
            }

            if ($r !== 'owner') {
                $s = $pdo->prepare(
                    "SELECT COUNT(*) FROM users
                     WHERE role='owner' AND is_active=1 AND id<>?"
                );
                $s->execute([$id]);

                if ($s->fetchColumn() < 1) {
                    throw new RuntimeException(
                        'Minimal harus ada satu Owner aktif.'
                    );
                }
            }

            $s = $pdo->prepare(
                "UPDATE users
                 SET username=?, role=?, is_active=?
                 WHERE id=?"
            );

            $s->execute([$username, $r, $active, $id]);

            flash('Data akun diperbarui.');

        } elseif ($action === 'password') {
            $pw = $_POST['password'] ?? '';

            if (!$id || strlen($pw) < 8) {
                throw new RuntimeException(
                    'Password minimal 8 karakter.'
                );
            }

            $s = $pdo->prepare(
                "UPDATE users SET password=? WHERE id=?"
            );

            $s->execute([
                password_hash($pw, PASSWORD_DEFAULT),
                $id
            ]);

            flash('Password akun diperbarui.');

        } elseif ($action === 'delete') {

            if (!$id) {
                throw new RuntimeException('ID akun tidak valid.');
            }

            if ($id === (int)$_SESSION['user_id']) {
                throw new RuntimeException(
                    'Kamu tidak boleh menghapus akun yang sedang digunakan.'
                );
            }

            $s = $pdo->prepare(
                "SELECT id, username, role, is_active
                 FROM users WHERE id=?"
            );
            $s->execute([$id]);
            $target = $s->fetch();

            if (!$target) {
                throw new RuntimeException('Akun tidak ditemukan.');
            }

            // Pastikan selalu ada minimal satu Owner aktif.
            if ($target['role'] === 'owner') {
                $s = $pdo->prepare(
                    "SELECT COUNT(*) FROM users
                     WHERE role='owner'
                     AND is_active=1
                     AND id<>?"
                );
                $s->execute([$id]);

                if ((int)$s->fetchColumn() < 1) {
                    throw new RuntimeException(
                        'Akun ini tidak dapat dihapus karena merupakan satu-satunya Owner aktif.'
                    );
                }
            }

            $s = $pdo->prepare(
                "DELETE FROM users WHERE id=?"
            );
            $s->execute([$id]);

            flash('Akun ' . $target['username'] . ' berhasil dihapus.');

        } else {
            throw new RuntimeException('Aksi tidak dikenal.');
        }

    } catch (Throwable $e) {
        flash(friendly_error_message($e), 'error');
    }

    redirect('users.php');
}

$users = $pdo->query(
    "SELECT id,username,role,is_active,created_at
     FROM users ORDER BY id DESC"
)->fetchAll();

$page_title = 'Manajemen User';
require 'includes/header.php';
?>

<div class="page-title">
    <div>
        <h1>Manajemen User</h1>
        <p>Kelola akun, peran, password, dan status aktif.</p>
    </div>
</div>

<section class="panel">
    <h2>Tambah pengguna</h2>

    <form method="post">
        <?php csrf_field(); ?>

        <input type="hidden" name="action" value="create">

        <div class="formgrid">
            <label>
                Username
                <input name="username" required>
            </label>

            <label>
                Password
                <input type="password" name="password"
                       minlength="8" required>
            </label>

            <label>
                Peran
                <select name="role">
                    <option value="production">Admin Produksi</option>
                    <option value="warehouse">Admin Gudang</option>
                    <option value="owner">Owner</option>
                </select>
            </label>
        </div>

        <button class="btn primary">Buat Akun</button>
    </form>
</section>

<section class="panel">
    <h2>Daftar akun</h2>

    <?php foreach ($users as $u): ?>

        <div class="verify-card">

            <form method="post">
                <?php csrf_field(); ?>

                <input type="hidden" name="action" value="update">
                <input type="hidden" name="id"
                       value="<?= (int)$u['id'] ?>">

                <div class="formgrid">
                    <label>
                        Username
                        <input name="username"
                               value="<?= e($u['username']) ?>"
                               required>
                    </label>

                    <label>
                        Peran
                        <select name="role">
                            <?php foreach (
                                [
                                    'owner' => 'Owner',
                                    'production' => 'Admin Produksi',
                                    'warehouse' => 'Admin Gudang'
                                ] as $k => $v
                            ): ?>
                                <option value="<?= $k ?>"
                                    <?= $u['role'] === $k ? 'selected' : '' ?>>
                                    <?= $v ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>

                    <label class="check">
                        <input type="checkbox" name="is_active"
                            <?= $u['is_active'] ? 'checked' : '' ?>>
                        Aktif
                    </label>
                </div>

                <button class="btn small">Simpan akun</button>
            </form>

            <form method="post">
                <?php csrf_field(); ?>

                <input type="hidden" name="action" value="password">
                <input type="hidden" name="id"
                       value="<?= (int)$u['id'] ?>">

                <label>
                    Password baru
                    <input type="password" name="password"
                           minlength="8" required>
                </label>

                <button class="btn small">Ubah password</button>
            </form>

            <?php if ((int)$u['id'] !== (int)$_SESSION['user_id']): ?>

                <form method="post"
                      onsubmit="return confirm('Yakin ingin menghapus akun <?= e($u['username']) ?>? Tindakan ini tidak dapat dibatalkan.');">

                    <?php csrf_field(); ?>

                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id"
                           value="<?= (int)$u['id'] ?>">

                    <button type="submit"
                            class="btn small"
                            style="background:#b42318;color:white;margin-top:12px;">
                        Hapus Akun
                    </button>
                </form>

            <?php endif; ?>

        </div>

    <?php endforeach; ?>

</section>

<?php require 'includes/footer.php'; ?>
