<?php
require_once __DIR__ . '/auth.php';
// Presentation only: resolve active navigation before the first paint.
$mjNavActive = static function (string $href): bool {
    $current = basename($_SERVER['SCRIPT_NAME'] ?? 'dashboard.php');
    $target = basename(parse_url($href, PHP_URL_PATH) ?: '');
    if ($current !== $target) return false;
    if ($target !== 'notes.php') return true;
    parse_str(parse_url($href, PHP_URL_QUERY) ?? '', $query);
    return array_key_exists('history', $query) === array_key_exists('history', $_GET);
};
$mjNavAttrs = static function (string $href) use ($mjNavActive): string {
    return $mjNavActive($href) ? ' class="is-active" aria-current="page"' : '';
};
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($page_title ?? 'Dashboard') ?> - Merriena Jaya</title>
    <link rel="stylesheet" href="assets/style.css?v=note-money-20261117">
    <link rel="stylesheet" href="assets/redesign.css?v=20261130-professional-ui-v14">
</head>
<body class="<?= e($page_class ?? '') ?> <?= is_logged_in() ? 'is-authenticated' : 'is-guest' ?>">
<?php if (is_logged_in()): ?>
    <aside class="sidebar" id="appSidebar">
        <div class="brand sidebar-brand">
            <img src="assets/images/logo-mj-mark-transparent.png" alt="Logo MJ" class="brand-logo sidebar-logo">
            <div class="brand-lines">
                <strong>Merriena Jaya</strong>
                <small>Spesialis Paving Block</small>
            </div>
        </div>

        <nav class="sidebar-nav" aria-label="Menu utama">
            <?php
            $navRole = role() === 'superadmin' ? 'owner' : role();
            $navUser = (int)$_SESSION['user_id'];
            // Pending actions persist until resolved; monitoring updates are acknowledged per login session.
            $navCount = static function (string $sql) use ($pdo): int {
                try { return (int)$pdo->query($sql)->fetchColumn(); }
                catch (Throwable $e) { return 0; }
            };
            $navSeen = &$_SESSION['mj_nav_seen'][$navUser][$navRole];
            if (!is_array($navSeen)) $navSeen = [];
            $navNew = static function (string $href, string $sql) use (&$navSeen, $navCount, $mjNavActive): bool {
                $latest = $navCount($sql);
                $previous = (int)($navSeen[$href] ?? 0);
                if ($mjNavActive($href)) { $navSeen[$href] = $latest; return false; }
                if ($latest < $previous) $navSeen[$href] = $latest;
                return $latest > $previous;
            };
            $navLink = static function (string $href, string $label, bool $dot = false, string $reason = 'Ada pembaruan baru') use ($mjNavActive): void {
                $active = $mjNavActive($href);
                ?>
                <a href="<?= e($href) ?>" class="<?= $active ? 'is-active' : '' ?>"<?= $active ? ' aria-current="page"' : '' ?>><span class="mj-nav-label"><?= e($label) ?></span><span class="mj-nav-dot-slot"><?php if ($dot): ?><span class="nav-unread-dot" role="img" aria-label="<?= e($reason) ?>" title="<?= e($reason) ?>"></span><?php endif; ?></span></a>
                <?php
            };
            $navGroup = static function (string $label): void { echo '<div class="nav-group-title">'.e($label).'</div>'; };
            $navLink('dashboard.php', 'Dashboard');
            $actionHint = 'Ada pekerjaan yang perlu ditindaklanjuti';
            if ($navRole === 'owner'):
                $inspectionPending = $navCount("SELECT COUNT(*) FROM stock_inspections WHERE status='pending'") > 0;
                $failedNew = $navNew('failed_stock.php', "SELECT COALESCE(MAX(id),0) FROM failed_stock_movements WHERE movement_type='IN' AND reference LIKE 'FAILED-PROD-%'");
                $navGroup('TUGAS OPERASIONAL OWNER');
                $navLink('notes.php', 'Buat Nota Pesanan Klien');
                $navLink('notes.php?history=1', 'Kelola Nota & Pesanan', $navCount("SELECT COUNT(*) FROM client_notes WHERE status IN ('draft','ocr_received','reviewed','verified')") > 0, $actionHint);
                $navLink('products.php', 'Kelola Master Data Produk');
                $navLink('users.php', 'Kelola Akun Pengguna');
                $navLink('failed_stock.php', 'Kelola Barang Produksi Gagal', $inspectionPending || $failedNew, $inspectionPending ? $actionHint : 'Barang gagal baru masuk');
                $navLink('stock_inspections.php', 'Kelola Pemeriksaan Fisik', $inspectionPending, $actionHint);
                $navGroup('MONITORING');
                $navLink('requests.php', 'Permintaan Barang', $navNew('requests.php', 'SELECT COALESCE(MAX(id),0) FROM goods_requests'));
                $navLink('production_requests.php', 'Permintaan Produksi', $navNew('production_requests.php', 'SELECT COALESCE(MAX(id),0) FROM production_requests'));
                $navLink('production.php', 'Laporan Hasil Produksi', $navNew('production.php', 'SELECT COALESCE(MAX(id),0) FROM production_reports'));
                $navLink('finishing.php', 'Proses Finishing', $navNew('finishing.php', 'SELECT COALESCE(MAX(id),0) FROM finishing_requests'));
                $navLink('finishing_verification.php', 'Hasil Verifikasi Finishing', $navNew('finishing_verification.php', "SELECT COALESCE(MAX(id),0) FROM finishing_reports WHERE status IN ('accepted','returned')"));
                $navLink('verify_production.php', 'Hasil Verifikasi Produksi', $navNew('verify_production.php', "SELECT COALESCE(MAX(id),0) FROM production_reports WHERE status IN ('accepted','returned')"));
                $navLink('stock.php', 'Stok & Riwayat Gudang', $navNew('stock.php', 'SELECT COALESCE(MAX(id),0) FROM stock_movements'));
                $navLink('deliveries.php', 'Surat Jalan & Pengiriman', $navNew('deliveries.php', "SELECT COALESCE(MAX(id),0) FROM delivery_notes WHERE status='issued'"));
                $navLink('reports.php', 'Laporan & Rekapitulasi');
                $navGroup('PENGATURAN');
                $navLink('profile.php', 'Profil Saya');
                $navLink('reset.php', 'Pengaturan Reset Data');
            elseif ($navRole === 'warehouse'):
                $navGroup('TUGAS OPERASIONAL GUDANG');
                $navLink('requests.php', 'Pemeriksaan Kebutuhan Barang', $navCount("SELECT COUNT(*) FROM goods_requests WHERE status='draft'") > 0, $actionHint);
                $navLink('verify_production.php', 'Verifikasi Hasil Produksi', $navCount("SELECT COUNT(*) FROM production_reports WHERE status='pending'") > 0, $actionHint);
                $navLink('finishing_verification.php', 'Verifikasi Hasil Finishing', $navCount("SELECT COUNT(*) FROM finishing_reports WHERE status='pending'") > 0, $actionHint);
                $navLink('stock_inspections.php', 'Pemeriksaan Fisik Stok', $navCount("SELECT COUNT(*) FROM stock_inspections WHERE status='returned'") > 0, $actionHint);
                $navLink('stock.php', 'Kelola Stok & Riwayat Gudang');
                $navLink('deliveries.php', 'Surat Jalan Pengiriman', $navCount("SELECT COUNT(*) FROM goods_requests WHERE status IN ('verified','partial')") > 0, $actionHint);
                $navGroup('AKUN');
                $navLink('profile.php', 'Profil Saya');
            elseif ($navRole === 'production'):
                $navGroup('TUGAS OPERASIONAL PRODUKSI');
                $navLink('production_requests.php', 'Permintaan Produksi', $navCount("SELECT COUNT(*) FROM production_requests WHERE status='open'") > 0, $actionHint);
                $navLink('production_input.php', 'Input Laporan Produksi');
                $navLink('finishing.php', 'Laporan Hasil Finishing', $navCount("SELECT COUNT(*) FROM finishing_requests WHERE status IN ('waiting','in_progress','returned')") > 0, $actionHint);
                $navLink('production.php', 'Riwayat & Revisi Laporan', $navCount("SELECT COUNT(*) FROM production_reports WHERE status='returned' AND created_by=".$navUser) > 0, $actionHint);
                $navGroup('AKUN');
                $navLink('profile.php', 'Profil Saya');
            endif;
            $navLink('logout.php', 'Logout');
            ?>
        </nav>

        <div class="userbox">
            <?= e($_SESSION['username']) ?>
            <small><?= e($_SESSION['role_label'] ?? role()) ?></small>
        </div>
    </aside>
    <script>
    // Preserve only the sidebar viewport, not the content page scroll.
    // Run immediately after the complete sidebar is parsed, before main content.
    (() => {
        const nav = document.querySelector('#appSidebar .sidebar-nav');
        if (!nav) return;
        const key = 'mj-sidebar-scroll-v6:' + location.pathname.replace(/[^/]*$/, '') + ':' + <?= json_encode((string)$navUser . ':' . $navRole, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const desktop = () => window.matchMedia('(min-width: 761px)').matches;
        const restore = () => {
            if (!desktop()) return;
            try {
                const saved = sessionStorage.getItem(key);
                if (saved !== null) nav.scrollTop = Math.max(0, Number(saved) || 0);
            } catch (_) { /* Storage may be unavailable. */ }
        };
        const save = () => {
            if (!desktop()) return;
            try { sessionStorage.setItem(key, String(nav.scrollTop)); } catch (_) {}
        };
        restore();
        nav.addEventListener('scroll', save, {passive: true});
        nav.addEventListener('click', event => {
            if (event.target.closest('a[href]')) save();
        }, true);
        window.addEventListener('pagehide', save);
        window.addEventListener('pageshow', event => { if (event.persisted) restore(); });
    })();
    </script>
    <button type="button" class="sidebar-backdrop" aria-label="Tutup menu" tabindex="-1"></button>
<?php endif; ?>

<main class="<?= is_logged_in() ? 'main' : 'main full' ?>">
    <?php if (is_logged_in()): ?>
        <header class="topbar">
            <button type="button" class="mobile-menu-toggle" aria-controls="appSidebar" aria-expanded="false">
                <span class="menu-toggle-icon" aria-hidden="true">☰</span>
                <span>Menu</span>
            </button>
            <div class="topbar-copy">
                <strong>Sistem Manajemen Produksi dan Stok</strong>
                <span>Produksi &amp; Persediaan Barang · CV. Merriena Jaya</span>
            </div>
            <div class="topbar-meta">
                <span class="topbar-company">CV. Merriena Jaya</span>
                <span class="role-chip"><?= e($_SESSION['role_label'] ?? role()) ?></span>
            </div>
        </header>
    <?php endif; ?>
    <?php show_flash(); ?>
    <?php if (is_logged_in()): ?>
    <script>
    document.addEventListener('DOMContentLoaded', () => {
        const sidebar = document.getElementById('appSidebar');
        const toggle = document.querySelector('.mobile-menu-toggle');
        const backdrop = document.querySelector('.sidebar-backdrop');
        if (!sidebar || !toggle || !backdrop) return;

        const closeMenu = () => {
            sidebar.classList.remove('is-open');
            document.body.classList.remove('menu-open');
            toggle.setAttribute('aria-expanded', 'false');
        };
        const openMenu = () => {
            sidebar.classList.add('is-open');
            document.body.classList.add('menu-open');
            toggle.setAttribute('aria-expanded', 'true');
        };
        toggle.addEventListener('click', () => {
            sidebar.classList.contains('is-open') ? closeMenu() : openMenu();
        });
        backdrop.addEventListener('click', closeMenu);
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape') closeMenu();
        });
        sidebar.querySelectorAll('a[href]').forEach(link => link.addEventListener('click', closeMenu));
    });
    </script>
    <?php endif; ?>

    <?php if (!empty($_SESSION['flash']) === false): ?>
    <script>
    document.addEventListener('DOMContentLoaded', () => {
        const notice = document.querySelector('.alert[role="status"]');
        if (!notice) return;
        // Bunyi pendek dan lembut; jika browser memblokir audio otomatis,
        // pemberitahuan visual tetap tampil seperti biasa.
        try {
            const AudioContextClass = window.AudioContext || window.webkitAudioContext;
            if (!AudioContextClass) return;
            const context = new AudioContextClass();
            if (context.state === 'suspended') context.resume().catch(() => {});
            const oscillator = context.createOscillator();
            const gain = context.createGain();
            oscillator.type = 'sine';
            oscillator.frequency.value = notice.classList.contains('error') ? 440 : 660;
            gain.gain.setValueAtTime(0.0001, context.currentTime);
            gain.gain.exponentialRampToValueAtTime(0.045, context.currentTime + 0.025);
            gain.gain.exponentialRampToValueAtTime(0.0001, context.currentTime + 0.16);
            oscillator.connect(gain);
            gain.connect(context.destination);
            oscillator.start();
            oscillator.stop(context.currentTime + 0.17);
            oscillator.onended = () => context.close();
        } catch (error) {
            // Audio opsional; tidak mengganggu fungsi sistem.
        }
    });
    </script>
    <?php endif; ?>


