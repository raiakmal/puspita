<?php
/**
 * Layout pembuka: <head>, sidebar kiri, topbar atas, pembuka area konten.
 */
$currentUser = currentUser();
$currentFile = basename($_SERVER['SCRIPT_NAME']);
$pageTitle   = $pageTitle ?? 'PUSPITA';
$appRoot     = dirname(__DIR__);

$allRoles = array_keys(ROLE_LABEL);
$menuUtama = [
    ['dashboard.php',        'Dashboard',        'dashboard', $allRoles],
    ['data-fktp.php',        'Data FKTP',        'fktp',      ['admin_bpjs', 'verifikator_bpjs']],
    ['data-ruangan.php',     'Data Ruangan',     'ruangan',   ['admin_bpjs', 'verifikator_bpjs', 'admin_fktp']],
    ['input-okupansi.php',   'Input Okupansi',   'input',     ['admin_bpjs', 'verifikator_bpjs', 'admin_fktp']],
    ['matriks-okupansi.php', 'Matriks Okupansi', 'matriks',   $allRoles],
    ['gantt-chart.php',      'Gantt Chart',      'gantt',     $allRoles],
    ['pending.php',          'Pending / Irisan', 'pending',   ['admin_bpjs', 'verifikator_bpjs']],
    ['laporan.php',          'Laporan',          'laporan',   $allRoles],
];
$menuAdmin = [
    ['profil-instansi.php',  'Profil Instansi',  'profil',    ['admin_bpjs']],
    ['manajemen-user.php',   'Manajemen User',   'user',      ['admin_bpjs']],
    ['log-aktivitas.php',    'Log Aktivitas',    'log',       ['admin_bpjs']],
];

$badgePending = 0;
if (is_file(__DIR__ . '/../pending.php') && in_array($currentUser['role'], ['admin_bpjs', 'verifikator_bpjs'], true)) {
    try {
        $stmtBadge = $pdo->query("SELECT COUNT(id) FROM okupansi_harian WHERE status = 'irisan'");
        $badgePending = (int)$stmtBadge->fetchColumn();
    } catch (Throwable $ex) {
        $badgePending = 0;
    }
}

$renderMenu = function (array $items) use ($currentUser, $currentFile, $appRoot, $badgePending) {
    foreach ($items as [$file, $label, $icon, $roles]) {
        if (!in_array($currentUser['role'], $roles, true) || !is_file(__DIR__ . '/../' . $file)) continue;
        
        $active = $currentFile === $file ? ' active' : '';
        echo '<a href="' . e($file) . '" class="sp-nav-item' . $active . '">' . svgIcon($icon) . '<span>' . e($label) . '</span>';
        
        if ($file === 'pending.php' && $badgePending > 0) {
            echo '<span class="sp-nav-badge">' . ($badgePending > 99 ? '99+' : $badgePending) . '</span>';
        }
        echo '</a>';
    }
};

$filterWilayah = wilayahAktif() ?? '';
$roleLabel     = ROLE_LABEL[$currentUser['role']] ?? $currentUser['role'];
$tanggalHariIni = formatTanggalIndo(date('Y-m-d'), true);
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= e($pageTitle) ?> — PUSPITA BPJS Kesehatan</title>
<script>
try { if (localStorage.getItem('sp-theme') === 'dark') document.documentElement.setAttribute('data-theme', 'dark'); } catch (e) {}
</script>
<link rel="stylesheet" href="assets/css/style.css?v=<?= @filemtime(dirname(__DIR__) . '/assets/css/style.css') ?: 1 ?>">
<link rel="stylesheet" href="assets/css/theme-formal.css?v=<?= @filemtime(dirname(__DIR__) . '/assets/css/theme-formal.css') ?: 1 ?>">

<style>
    @import url('https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap');

    :root {
        --sp-sidebar-bg: #1e293b; 
        --sp-sidebar-border: #334155;
        --sp-text-main: #0f172a;
        --sp-bg-canvas: #f1f5f9;
        --sp-bg-main: #ffffff;
        --sp-border-card: #e2e8f0;
        --sp-text-muted: #64748b;
        --sp-primary: #3b82f6;
        --sp-primary-bg: #3b82f6;
        --sp-hover-bg: #334155;
    }

    [data-theme="dark"] {
        --sp-sidebar-bg: #0f172a; 
        --sp-sidebar-border: #1e293b;
        --sp-text-main: #f8fafc;
        --sp-bg-canvas: #0b1120; 
        --sp-bg-main: #1e293b;   
        --sp-border-card: #334155;
        --sp-text-muted: #94a3b8;
        --sp-primary: #60a5fa;
        --sp-primary-bg: #1d4ed8;
        --sp-hover-bg: #1e293b;
    }

    body {
        font-family: 'Inter', sans-serif !important;
        background-color: var(--sp-bg-canvas) !important; 
        color: var(--sp-text-main) !important;
        transition: background-color 0.3s, color 0.3s;
        overflow: hidden; 
    }

    /* --- SIDEBAR FLOATING (DIPERBESAR) --- */
    .sp-sidebar {
        background: var(--sp-sidebar-bg) !important;
        border: 1px solid var(--sp-sidebar-border) !important;
        border-radius: 20px !important;
        margin: 16px;
        width: 280px !important; /* Lebar diperbesar */
        height: calc(100vh - 32px);
        box-shadow: 0 10px 30px rgba(0,0,0,0.1) !important;
        display: flex;
        flex-direction: column;
        position: fixed;
        top: 0; left: 0;
        z-index: 100;
    }
    
    .sp-brand {
        padding: 24px 20px !important;
        border-bottom: 1px solid var(--sp-sidebar-border) !important;
        text-decoration: none;
        display: flex;
        align-items: center;
        gap: 14px;
    }
    .sp-brand-mark {
        background: #ffffff !important;
        border-radius: 8px !important;
        width: 44px; /* Logo diperbesar */
        height: 44px;
        display: flex;
        align-items: center;
        justify-content: center;
        overflow: hidden;
        padding: 4px;
        flex-shrink: 0;
    }
    .sp-brand-mark img { width: 100%; height: 100%; object-fit: contain; }
    .sp-brand-name { font-size: 18px !important; font-weight: 800 !important; color: #ffffff !important; letter-spacing: -0.5px; }
    .sp-brand-sub { font-size: 11px !important; color: #94a3b8 !important; font-weight: 600; display: block; margin-top: 3px; text-transform: uppercase; letter-spacing: 0.5px; line-height: 1.2; }

    .sp-nav { padding: 16px 12px !important; flex: 1; overflow-y: auto; }
    .sp-nav-sep { height: 1px !important; background: var(--sp-sidebar-border) !important; margin: 16px 8px !important; }

    /* Menu Item (Diperbesar) */
    .sp-nav-item {
        display: flex !important; align-items: center !important; gap: 14px !important;
        padding: 12px 16px !important; /* Padding diperbesar */
        border-radius: 10px !important; color: #94a3b8 !important;
        font-size: 15px !important; /* Font diperbesar */
        font-weight: 600 !important; 
        text-decoration: none !important;
        transition: all 0.2s ease !important; margin-bottom: 4px;
    }
    .sp-nav-item svg { 
        width: 20px !important; /* Ikon diperbesar */
        height: 20px !important; 
        stroke-width: 2px !important; 
        color: inherit; 
        flex-shrink: 0;
    }
    
    .sp-nav-item:hover { background-color: var(--sp-hover-bg) !important; color: #ffffff !important; }
    .sp-nav-item.active { background-color: var(--sp-primary-bg) !important; color: #ffffff !important; font-weight: 700 !important; box-shadow: 0 4px 12px rgba(59, 130, 246, 0.3); }
    .sp-nav-logout { color: #fca5a5 !important; margin-top: 8px; }
    .sp-nav-logout:hover { background-color: rgba(239, 68, 68, 0.15) !important; color: #ffffff !important; }
    .sp-nav-badge { margin-left: auto; background: #ef4444; color: white; font-size: 12px; font-weight: 700; padding: 3px 8px; border-radius: 20px; }

    .sp-sidebar-foot { padding: 20px !important; border-top: 1px solid var(--sp-sidebar-border) !important; font-size: 12px !important; color: #64748b !important; text-align: left; line-height: 1.6; }

    /* --- AREA KONTEN YANG IKUT FLOATING --- */
    .sp-main {
        margin-left: 312px; /* Disesuaikan dengan lebar sidebar baru (280px + margin) */
        margin-top: 16px;
        margin-right: 16px;
        margin-bottom: 16px; 
        height: calc(100vh - 32px); 
        background-color: var(--sp-bg-main);
        border-radius: 20px;
        display: flex;
        flex-direction: column;
        overflow: hidden; 
        box-shadow: 0 10px 30px rgba(0,0,0,0.05);
    }

    .sp-topbar {
        background: var(--sp-bg-main) !important; 
        border-bottom: 1px solid var(--sp-border-card) !important;
        height: 70px !important; 
        padding: 0 24px !important; 
        display: flex; 
        align-items: center; 
        justify-content: space-between;
        border-top-left-radius: 20px;
        border-top-right-radius: 20px;
    }
    .sp-topbar-title { font-size: 18px !important; font-weight: 800 !important; color: var(--sp-text-main) !important; margin: 0 !important; }
    
    .sp-user { display: flex; align-items: center; gap: 12px; background: var(--sp-bg-canvas); padding: 6px 16px 6px 6px; border-radius: 30px; border: 1px solid var(--sp-border-card); }
    .sp-user-avatar { width: 32px; height: 32px; background: var(--sp-primary-bg); color: #ffffff; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 14px; }
    .sp-user-info { display: flex; flex-direction: column; }
    .sp-user-name { font-size: 13px; font-weight: 700; color: var(--sp-text-main); line-height: 1.2; }
    .sp-user-role { font-size: 11px; color: var(--sp-text-muted); }

    .sp-icon-btn { background: transparent; border: 1px solid var(--sp-border-card); border-radius: 8px; width: 36px; height: 36px; display: flex; align-items: center; justify-content: center; color: var(--sp-text-muted); cursor: pointer; transition: all 0.2s; }
    .sp-icon-btn:hover { background: var(--sp-bg-canvas); color: var(--sp-text-main); }
    .sp-select { border: 1px solid var(--sp-border-card); border-radius: 8px; padding: 8px 12px; font-size: 13px; font-weight: 600; color: var(--sp-text-main); background: var(--sp-bg-main); outline: none; }
    .sp-select:focus { border-color: var(--sp-primary); box-shadow: 0 0 0 3px var(--sp-bg-canvas); }
    .sp-topbar-date { font-size: 13px; color: var(--sp-text-muted); font-weight: 500; }

    /* Scrollbar Content */
    .sp-content {
        padding: 24px;
        overflow-y: auto;
        flex: 1;
        display: flex;
        flex-direction: column;
    }
    .sp-content::-webkit-scrollbar { width: 6px; }
    .sp-content::-webkit-scrollbar-track { background: transparent; }
    .sp-content::-webkit-scrollbar-thumb { background: var(--sp-border-card); border-radius: 3px; }

    /* Animasi Fade-in */
    @keyframes fadeIn { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: translateY(0); } }
    .sp-content > * { animation: fadeIn 0.4s ease-out forwards; }
    
    /* Gaya Dropdown Notifikasi */
    .notif-item:hover { background-color: #f8fafc !important; }
</style>

</head>
<body>
<div class="sp-app">

    <!-- ===== SIDEBAR ===== -->
    <aside class="sp-sidebar" id="spSidebar">
        <a href="dashboard.php" class="sp-brand">
            <!-- Logo BPJS -->
            <span class="sp-brand-mark">
                <img src="assets/img/logo_1793147320.jpg" alt="Logo BPJS">
            </span>
            <span>
                <span class="sp-brand-name">PUSPITA</span>
                <span class="sp-brand-sub">Monitoring Rawat Inap</span>
            </span>
        </a>
        <nav class="sp-nav" aria-label="Menu utama">
            <?php $renderMenu($menuUtama); ?>
            <?php if (isAdminBpjs()): ?>
                <div class="sp-nav-sep"></div>
                <?php $renderMenu($menuAdmin); ?>
            <?php endif; ?>
            <div class="sp-nav-sep"></div>
            <a href="ganti-password.php" class="sp-nav-item<?= $currentFile === 'ganti-password.php' ? ' active' : '' ?>"><?= svgIcon('user') ?><span>Ubah Password</span></a>
            <a href="logout.php" class="sp-nav-item sp-nav-logout"><?= svgIcon('logout') ?><span>Logout</span></a>
        </nav>
        <div class="sp-sidebar-foot">
            &copy; <?= date('Y') ?> PUSPITA<br>
            BPJS Kesehatan Tasikmalaya - Bidang PMU
        </div>
    </aside>
    <div class="sp-overlay" id="spOverlay"></div>

    <div class="sp-main">

        <!-- ===== TOPBAR ===== -->
        <header class="sp-topbar">
            <div style="display:flex; align-items:center; gap:16px;">
                <button type="button" class="sp-icon-btn sp-menu-btn" id="spMenuBtn" aria-label="Buka menu"><?= svgIcon('menu') ?></button>
                <h1 class="sp-topbar-title"><?= e($pageTitle) ?></h1>
            </div>

            <div class="sp-topbar-right" style="display:flex; align-items:center; gap:16px;">
                <span class="sp-topbar-date"><?= e($tanggalHariIni) ?></span>

                <?php if (isUserBpjs()): ?>
                <form method="get" class="sp-topbar-filter" id="formWilayah" style="margin:0;">
                    <?php foreach ($_GET as $k => $v): if ($k === 'wilayah' || $k === 'page' || !is_scalar($v)) continue; ?>
                        <input type="hidden" name="<?= e((string)$k) ?>" value="<?= e((string)$v) ?>">
                    <?php endforeach; ?>
                    <label class="sp-sr-only" for="wilayah">Filter wilayah</label>
                    <select name="wilayah" id="wilayah" class="sp-select" data-autosubmit>
                        <option value="">Semua Wilayah</option>
                        <?php foreach (WILAYAH_LIST as $w): ?>
                            <option value="<?= e($w) ?>" <?= $filterWilayah === $w ? 'selected' : '' ?>><?= e($w) ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>
                <?php endif; ?>

                <!-- FITUR BARU: Lonceng Notifikasi -->
                <div style="position: relative;">
                    <button type="button" class="sp-icon-btn" id="notifBell" aria-label="Notifikasi" style="position: relative;">
                        <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"></path></svg>
                        <span id="notifBadge" style="display:none; position:absolute; top:-2px; right:-2px; background:#ef4444; color:white; border-radius:50%; font-size:10px; font-weight:bold; width:16px; height:16px; display:none; align-items:center; justify-content:center; border: 2px solid var(--sp-bg-main);">0</span>
                    </button>
                    
                    <!-- Dropdown Notifikasi -->
                    <div id="notifDropdown" style="display:none; position:absolute; top:45px; right:0; width:320px; background:#fff; border-radius:12px; box-shadow:0 10px 25px -5px rgba(0,0,0,0.2); border:1px solid #e2e8f0; z-index:9999; overflow:hidden;">
                        <div style="background:#f8fafc; padding:12px 16px; border-bottom:1px solid #e2e8f0; font-weight:800; color:#0f172a; font-size:14px; display:flex; justify-content:space-between; align-items:center;">
                            <span>Notifikasi</span>
                            <a href="pending.php" style="font-size:12px; color:#0284c7; text-decoration:none;">Lihat Semua</a>
                        </div>
                        <div id="notifList" style="max-height:300px; overflow-y:auto; padding:8px;">
                            <div style="padding:20px; text-align:center; color:#64748b; font-size:13px;">Memuat data...</div>
                        </div>
                    </div>
                </div>
                <!-- END FITUR LONCENG -->

                <button type="button" class="sp-icon-btn" id="themeToggleBtn" aria-label="Ganti tema terang/gelap"><?= svgIcon('moon', 16) ?></button>

                <div class="sp-user">
                    <span class="sp-user-avatar"><?= e(mb_strtoupper(mb_substr($currentUser['nama'], 0, 1))) ?></span>
                    <span class="sp-user-info">
                        <span class="sp-user-name"><?= e($currentUser['nama']) ?></span>
                        <span class="sp-user-role"><?= e($roleLabel) ?></span>
                    </span>
                </div>
            </div>
        </header>

        <!-- ===== KONTEN ===== -->
        <main class="sp-content">
            <?php renderFlash(); ?>