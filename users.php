
<?php
require_once 'config/database.php';
require_once 'includes/auth.php';

require_role('owner');

// Validasi username agar tidak terjadi duplikasi.
function mj_username_exists(PDO $pdo, string $username, int $excludeId = 0): bool
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM users
         WHERE LOWER(username) = LOWER(?)
         AND id <> ?"
    );

    $stmt->execute([$username, $excludeId]);

    return (int)$stmt->fetchColumn() > 0;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verify_csrf();

    $action = $_POST['action'] ?? 'create';
    $id = (int)($_POST['id'] ?? 0);
    $currentId = (int)$_SESSION['user_id'];

    try {

        // =====================================
        // TAMBAH AKUN
        // =====================================

        if ($action === 'create') {

            $username = trim($_POST['username'] ?? '');
            $password = $_POST['password'] ?? '';
            $r = $_POST['role'] ?? '';

            if ($username === '') {
                throw new RuntimeException(
                    'Username wajib diisi.'
                );
            }

            if (strlen($password) < 8) {
                throw new RuntimeException(
                    'Password minimal 8 karakter.'
                );
            }

            if (!in_array(
                $r,
                ['owner', 'production', 'warehouse'],
                true
            )) {
                throw new RuntimeException(
                    'Peran pengguna tidak valid.'
                );
            }

            if (mj_username_exists($pdo, $username)) {
                throw new RuntimeException(
                    'Username sudah digunakan. Silakan gunakan username lain.'
                );
            }

            $s = $pdo->prepare(
                "INSERT INTO users
                 (username, password, role, is_active)
                 VALUES (?, ?, ?, 1)"
            );

            $s->execute([
                $username,
                password_hash($password, PASSWORD_DEFAULT),
                $r
            ]);

            flash('Akun berhasil dibuat.');

        // =====================================
        // EDIT AKUN
        // =====================================

        } elseif ($action === 'update') {

            $username = trim($_POST['username'] ?? '');
            $r = $_POST['role'] ?? '';
            $active = isset($_POST['is_active']) ? 1 : 0;

            if (
                !$id ||
                $username === '' ||
                !in_array(
                    $r,
                    ['owner', 'production', 'warehouse'],
                    true
                )
            ) {
                throw new RuntimeException(
                    'Data akun tidak valid.'
                );
            }

            if (mj_username_exists($pdo, $username, $id)) {
                throw new RuntimeException(
                    'Username sudah digunakan oleh akun lain.'
                );
            }

            if (
                $id === $currentId &&
                (!$active || $r !== 'owner')
            ) {
                throw new RuntimeException(
                    'Akun yang sedang digunakan tidak boleh dinonaktifkan atau diubah perannya sendiri.'
                );
            }

            $s = $pdo->prepare(
                "SELECT id, role, is_active
                 FROM users WHERE id = ?"
            );

            $s->execute([$id]);
            $target = $s->fetch();

            if (!$target) {
                throw new RuntimeException(
                    'Akun tidak ditemukan.'
                );
            }

            // Melindungi Owner aktif terakhir.
            if (
                $target['role'] === 'owner' &&
                (int)$target['is_active'] === 1 &&
                ($r !== 'owner' || !$active)
            ) {

                $s = $pdo->prepare(
                    "SELECT COUNT(*) FROM users
                     WHERE role = 'owner'
                     AND is_active = 1
                     AND id <> ?"
                );

                $s->execute([$id]);

                if ((int)$s->fetchColumn() < 1) {
                    throw new RuntimeException(
                        'Minimal harus tersedia satu akun Owner aktif.'
                    );
                }
            }

            $s = $pdo->prepare(
                "UPDATE users
                 SET username = ?,
                     role = ?,
                     is_active = ?
                 WHERE id = ?"
            );

            $s->execute([
                $username,
                $r,
                $active,
                $id
            ]);

            if ($id === $currentId) {
                $_SESSION['username'] = $username;
            }

            flash('Data akun berhasil diperbarui.');

        // =====================================
        // UBAH PASSWORD
        // =====================================

        } elseif ($action === 'password') {

            $pw = $_POST['password'] ?? '';

            if (!$id || strlen($pw) < 8) {
                throw new RuntimeException(
                    'Password minimal 8 karakter.'
                );
            }

            $s = $pdo->prepare(
                "SELECT id FROM users WHERE id = ?"
            );

            $s->execute([$id]);

            if (!$s->fetch()) {
                throw new RuntimeException(
                    'Akun tidak ditemukan.'
                );
            }

            $s = $pdo->prepare(
                "UPDATE users SET password = ?
                 WHERE id = ?"
            );

            $s->execute([
                password_hash($pw, PASSWORD_DEFAULT),
                $id
            ]);

            flash('Password akun berhasil diperbarui.');

        // =====================================
        // HAPUS AKUN
        // =====================================

        } elseif ($action === 'delete') {

            if (!$id) {
                throw new RuntimeException(
                    'ID akun tidak valid.'
                );
            }

            if ($id === $currentId) {
                throw new RuntimeException(
                    'Akun yang sedang digunakan tidak dapat dihapus.'
                );
            }

            $s = $pdo->prepare(
                "SELECT id, username, role, is_active
                 FROM users WHERE id = ?"
            );

            $s->execute([$id]);
            $target = $s->fetch();

            if (!$target) {
                throw new RuntimeException(
                    'Akun tidak ditemukan.'
                );
            }

            if (
                $target['role'] === 'owner' &&
                (int)$target['is_active'] === 1
            ) {

                $s = $pdo->prepare(
                    "SELECT COUNT(*) FROM users
                     WHERE role = 'owner'
                     AND is_active = 1
                     AND id <> ?"
                );

                $s->execute([$id]);

                if ((int)$s->fetchColumn() < 1) {
                    throw new RuntimeException(
                        'Owner aktif terakhir tidak dapat dihapus.'
                    );
                }
            }

            $s = $pdo->prepare(
                "DELETE FROM users WHERE id = ?"
            );

            $s->execute([$id]);

            flash(
                'Akun ' . $target['username'] .
                ' berhasil dihapus.'
            );

        } else {

            throw new RuntimeException(
                'Aksi tidak dikenal.'
            );
        }

    } catch (PDOException $e) {

        $mysqlCode = (int)($e->errorInfo[1] ?? 0);

        if ($mysqlCode === 1062) {

            flash(
                'Username sudah digunakan. Silakan gunakan username lain.',
                'error'
            );

        } elseif ($mysqlCode === 1451) {

            flash(
                'Akun masih terhubung dengan data lain. Silakan nonaktifkan akun sebagai gantinya.',
                'error'
            );

        } else {

            error_log($e->getMessage());

            flash(
                'Terjadi kesalahan database. Silakan coba kembali.',
                'error'
            );
        }

    } catch (Throwable $e) {

        flash(friendly_error_message($e), 'error');
    }

    redirect('users.php');
}

$users = $pdo->query(
    "SELECT id, username, role, is_active, created_at
     FROM users
     ORDER BY id DESC"
)->fetchAll();

$page_title = 'Manajemen User';
require 'includes/header.php';
?>

<style>
    .mj-user-page .user-card {
        background: #ffffff;
        border: 1px solid #d5dde5;
        border-radius: 14px;
        padding: 22px;
        margin-bottom: 16px;
        box-shadow: 0 2px 8px rgba(15, 23, 42, .03);
    }

    .mj-user-page .user-card-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding-bottom: 16px;
        margin-bottom: 18px;
        border-bottom: 1px solid #e2e8f0;
    }

    .mj-user-page .user-identity {
        display: flex;
        align-items: center;
        gap: 12px;
        min-width: 0;
    }

    .mj-user-page .user-avatar {
        width: 44px;
        height: 44px;
        flex-shrink: 0;
        border-radius: 12px;
        background: #edf2f7;
        color: #142b40;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 18px;
        font-weight: 700;
    }

    .mj-user-page .user-name {
        font-size: 16px;
        font-weight: 700;
        color: #142b40;
        overflow-wrap: anywhere;
    }

    .mj-user-page .user-role {
        font-size: 12px;
        color: #64748b;
        margin-top: 3px;
    }

    .mj-user-page .user-status {
        padding: 6px 12px;
        border-radius: 20px;
        font-size: 12px;
        font-weight: 600;
        white-space: nowrap;
    }

    .mj-user-page .status-active {
        background: #e8f5ee;
        color: #166534;
    }

    .mj-user-page .status-inactive {
        background: #f1f5f9;
        color: #64748b;
    }

    .mj-user-page .user-fields {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 16px;
    }

    .mj-user-page label {
        display: block;
        margin-bottom: 0;
        font-weight: 600;
    }

    .mj-user-page input:not([type="checkbox"]),
    .mj-user-page select {
        width: 100%;
        box-sizing: border-box;
        min-height: 44px;
        margin-top: 7px;
        border: 1px solid #d5dde5;
        border-radius: 8px;
    }

    .mj-user-page .user-check {
        display: flex;
        align-items: center;
        gap: 8px;
        margin: 16px 0;
    }

    .mj-user-page .user-password {
        margin-top: 16px;
    }

    .mj-user-page .user-actions {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px;
        padding-top: 16px;
        margin-top: 18px;
        border-top: 1px solid #e2e8f0;
    }

    .mj-user-page .user-actions form {
        margin: 0 !important;
    }

    .mj-user-page .user-actions .btn {
        display: inline-flex !important;
        align-items: center;
        justify-content: center;
        gap: 7px;
        min-height: 40px;
        padding: 10px 16px !important;
        margin: 0 !important;
        border-radius: 8px !important;
        font-size: 13px;
        font-weight: 600;
        white-space: nowrap;
    }

    .mj-user-page .user-save {
        background: #973548 !important;
        color: #ffffff !important;
        border: 1px solid #973548 !important;
    }

    .mj-user-page .user-change-password {
        background: #edf2f7 !important;
        color: #142b40 !important;
        border: 1px solid #d5dde5 !important;
    }

    .mj-user-page .user-delete-form {
        margin-left: auto !important;
    }

    .mj-user-page .user-delete {
        background: #ffffff !important;
        color: #b42318 !important;
        border: 1px solid #e6b4b4 !important;
    }

    .mj-user-page .user-delete:not(:disabled):hover {
        background: #b42318 !important;
        color: #ffffff !important;
    }

    .mj-user-page .user-delete:disabled {
        background: #f1f5f9 !important;
        color: #94a3b8 !important;
        border-color: #e2e8f0 !important;
        cursor: not-allowed;
    }

    .mj-user-page .user-note {
        color: #64748b;
        font-size: 12px;
        margin-top: 10px;
    }

    .mj-user-page .create-user-actions {
        margin-top: 18px;
    }

    @media (max-width: 700px) {
        .mj-user-page .user-fields {
            grid-template-columns: 1fr;
        }

        .mj-user-page .user-card {
            padding: 16px;
        }

        .mj-user-page .user-actions {
            display: grid;
            grid-template-columns: 1fr;
        }

        .mj-user-page .user-actions .btn {
            width: 100%;
        }

        .mj-user-page .user-delete-form {
            margin-left: 0 !important;
        }
    }
</style>

<div class="mj-user-page">

    <div class="page-title">
        <div>
            <h1>Manajemen User</h1>
            <p>
                Kelola akun, peran, password, dan status aktif.
            </p>
        </div>
    </div>

    <section class="panel">

        <h2>Tambah pengguna</h2>

        <form method="post" autocomplete="off">

            <?php csrf_field(); ?>

            <input type="hidden" name="action" value="create">

            <div class="user-fields">

                <label>
                    Username
                    <input
                        name="username"
                        placeholder="Masukkan username"
                        autocomplete="off"
                        required
                    >
                </label>

                <label>
                    Password
                    <input
                        type="password"
                        name="password"
                        placeholder="Minimal 8 karakter"
                        autocomplete="new-password"
                        minlength="8"
                        required
                    >
                </label>

                <label>
                    Peran
                    <select name="role">
                        <option value="production">
                            Admin Produksi
                        </option>
                        <option value="warehouse">
                            Admin Gudang
                        </option>
                        <option value="owner">
                            Owner
                        </option>
                    </select>
                </label>

            </div>

            <div class="create-user-actions">
                <button type="submit" class="btn primary">
                    Buat Akun
                </button>
            </div>

        </form>

    </section>

    <section class="panel">

        <h2>Daftar akun</h2>

        <?php
        $roleLabels = [
            'owner' => 'Master Admin / Owner',
            'production' => 'Admin Produksi',
            'warehouse' => 'Admin Gudang'
        ];
        ?>

        <?php foreach ($users as $u): ?>

            <?php
            $uid = (int)$u['id'];
            $isCurrent = $uid === (int)$_SESSION['user_id'];
            $isActive = (int)$u['is_active'] === 1;
            ?>

            <div class="user-card">

                <div class="user-card-header">

                    <div class="user-identity">

                        <div class="user-avatar">
                            <?= e(strtoupper(substr($u['username'], 0, 1))) ?>
                        </div>

                        <div>
                            <div class="user-name">
                                <?= e($u['username']) ?>
                            </div>

                            <div class="user-role">
                                <?= e($roleLabels[$u['role']] ?? $u['role']) ?>

                                <?php if ($isCurrent): ?>
                                    · Akun saat ini
                                <?php endif; ?>
                            </div>
                        </div>

                    </div>

                    <span class="user-status <?= $isActive ? 'status-active' : 'status-inactive' ?>">
                        <?= $isActive ? 'Aktif' : 'Nonaktif' ?>
                    </span>

                </div>

                <form
                    method="post"
                    id="update-user-<?= $uid ?>"
                >

                    <?php csrf_field(); ?>

                    <input type="hidden" name="action" value="update">
                    <input type="hidden" name="id" value="<?= $uid ?>">

                    <div class="user-fields">

                        <label>
                            Username
                            <input
                                name="username"
                                value="<?= e($u['username']) ?>"
                                required
                            >
                        </label>

                        <label>
                            Peran
                            <select name="role">

                                <?php foreach ([
                                    'owner' => 'Owner',
                                    'production' => 'Admin Produksi',
                                    'warehouse' => 'Admin Gudang'
                                ] as $k => $v): ?>

                                    <option
                                        value="<?= e($k) ?>"
                                        <?= $u['role'] === $k ? 'selected' : '' ?>
                                    >
                                        <?= e($v) ?>
                                    </option>

                                <?php endforeach; ?>

                            </select>
                        </label>

                    </div>

                    <label class="user-check">

                        <input
                            type="checkbox"
                            name="is_active"
                            <?= $isActive ? 'checked' : '' ?>
                        >

                        Akun aktif

                    </label>

                </form>

                <form
                    method="post"
                    id="password-user-<?= $uid ?>"
                    class="user-password"
                >

                    <?php csrf_field(); ?>

                    <input type="hidden" name="action" value="password">
                    <input type="hidden" name="id" value="<?= $uid ?>">

                    <label>
                        Password baru

                        <input
                            type="password"
                            name="password"
                            placeholder="Masukkan password baru"
                            autocomplete="new-password"
                            minlength="8"
                            required
                        >
                    </label>

                </form>

                <div class="user-actions">

                    <button
                        type="submit"
                        form="update-user-<?= $uid ?>"
                        class="btn user-save"
                    >
                        Simpan akun
                    </button>

                    <button
                        type="submit"
                        form="password-user-<?= $uid ?>"
                        class="btn user-change-password"
                    >
                        Ubah password
                    </button>

                    <form
                        method="post"
                        class="user-delete-form"
                        onsubmit="return confirm('Yakin ingin menghapus akun ini? Tindakan ini tidak dapat dibatalkan.');"
                    >

                        <?php csrf_field(); ?>

                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?= $uid ?>">

                        <button
                            type="submit"
                            class="btn user-delete"
                            <?= $isCurrent ? 'disabled' : '' ?>
                        >
                            Hapus akun
                        </button>

                    </form>

                </div>

                <?php if ($isCurrent): ?>

                    <div class="user-note">
                        Akun yang sedang digunakan tidak dapat dihapus.
                    </div>

                <?php endif; ?>

            </div>

        <?php endforeach; ?>

    </section>

</div>

<?php require 'includes/footer.php'; ?>
