<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

if (!empty($_SESSION['user_id'])) {
    header('Location: dashboard.php');
    exit;
}

$error    = '';
$username = '';
$info     = (string)($_SESSION['login_info'] ?? '');
unset($_SESSION['login_info']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrfVerify();
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($username === '' || $password === '') {
        $error = 'Username dan password wajib diisi.';
    } else {
        $hasil = attemptLogin(getConnection(), $username, $password);
        if ($hasil === true) {
            header('Location: dashboard.php');
            exit;
        }
        $error = $hasil;
    }
}

/* Angka ringkas panel kiri diambil dari database */
$jmlFktp = 0;
try {
    $jmlFktp = (int)getConnection()->query('SELECT COUNT(id) FROM fktp')->fetchColumn();
} catch (Throwable $ex) {
    $jmlFktp = 0;
}

$demo = defined('APP_DEMO') && APP_DEMO;
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Masuk — PUSPITA BPJS Kesehatan</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
    :root {
        --primary: #0056b3;
        --primary-hover: #004494;
        --accent: #00a86b;
        --bg-dark: #0a192f;
        --bg-light: #f4f7fb;
        --text-main: #1e293b;
        --text-muted: #64748b;
        --border: #e2e8f0;
        --radius: 12px;
    }
    
    * { box-sizing: border-box; margin: 0; padding: 0; }
    
    body { 
        font-family: 'Plus Jakarta Sans', sans-serif; 
        display: flex; 
        min-height: 100vh; 
        background-color: var(--bg-light); 
        color: var(--text-main); 
    }

    /* ===== Panel Kiri (Branding) ===== */
    .panel {
        flex: 1.1;
        position: relative;
        color: #fff;
        background: linear-gradient(135deg, #002b5e 0%, #0056b3 50%, #009973 100%);
        padding: 60px 80px 40px;
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        overflow: hidden;
    }

    .panel::before {
        content: '';
        position: absolute;
        top: -10%; left: -20%;
        width: 500px; height: 500px;
        background: radial-gradient(circle, rgba(255,255,255,0.1) 0%, transparent 70%);
        border-radius: 50%;
        z-index: 0;
    }
    .panel::after {
        content: '';
        position: absolute;
        bottom: -20%; right: -10%;
        width: 600px; height: 600px;
        background: radial-gradient(circle, rgba(255,255,255,0.08) 0%, transparent 70%);
        border-radius: 50%;
        z-index: 0;
    }

    .panel > * { position: relative; z-index: 1; }

    /* --- LOGO DIPERBESAR --- */
    .brand { display: flex; align-items: center; gap: 20px; }
    .brand-logo { 
        width: 80px; /* Dari 60px menjadi 80px */
        height: 80px; 
        background: #ffffff;
        border-radius: 16px;
        display: grid; 
        place-items: center; 
        padding: 10px;
        box-shadow: 0 6px 16px rgba(0,0,0,0.2);
        overflow: hidden;
    }
    .brand-logo img {
        width: 100%;
        height: 100%;
        object-fit: contain;
    }

    .brand-text h2 { font-size: 24px; font-weight: 800; letter-spacing: 0.5px; }
    .brand-text p { font-size: 13px; color: rgba(255,255,255,0.8); letter-spacing: 1px; text-transform: uppercase; margin-top: 4px; }

    .hero { max-width: 520px; margin-top: 40px; }
    .hero-badge { 
        display: inline-block;
        background: rgba(0, 168, 107, 0.2); 
        border: 1px solid rgba(0, 168, 107, 0.4);
        color: #a7f3d0;
        padding: 6px 14px; 
        border-radius: 20px; 
        font-size: 12px; 
        font-weight: 600; 
        letter-spacing: 1px; 
        text-transform: uppercase; 
        margin-bottom: 20px;
    }
    .hero h1 { font-size: 42px; font-weight: 800; line-height: 1.15; margin-bottom: 20px; }
    .hero p { font-size: 16px; line-height: 1.6; color: rgba(255,255,255,0.85); }

    .stats-container {
        display: flex;
        gap: 20px;
        margin-top: 40px;
    }
    .stat-box {
        background: rgba(255, 255, 255, 0.1);
        backdrop-filter: blur(10px);
        border: 1px solid rgba(255, 255, 255, 0.15);
        border-radius: var(--radius);
        padding: 16px 24px;
        flex: 1;
    }
    .stat-box b { display: block; font-size: 28px; font-weight: 700; color: #fff; }
    .stat-box span { font-size: 12px; color: rgba(255,255,255,0.7); text-transform: uppercase; letter-spacing: 0.5px; }

    .footer-text { font-size: 12px; color: rgba(255,255,255,0.6); margin-top: 40px; }

    /* ===== Panel Kanan (Form) ===== */
    .main { 
        flex: 0.9; 
        display: flex; 
        align-items: center; 
        justify-content: center; 
        padding: 40px; 
        background: #fff;
        position: relative;
    }
    
    .main::before {
        content: '';
        position: absolute;
        left: -80px; top: 0; bottom: 0;
        width: 80px;
        background: #fff;
        border-radius: 50% 0 0 50%;
        z-index: 2;
        pointer-events: none;
    }

    /* Menengahkan semua isi form */
    .login-box { 
        width: 100%; 
        max-width: 420px; /* Sedikit dilebarkan agar proporsional */
        z-index: 3; 
        text-align: center; 
    }
    
    /* --- TEKS SELAMAT DATANG DIPERBESAR --- */
    .login-header { margin-bottom: 32px; }
    .login-header h2 { 
        font-size: 36px; /* Dari 24px menjadi 36px */
        font-weight: 800; 
        color: var(--bg-dark); 
        margin-bottom: 12px; 
        letter-spacing: -0.5px;
    }
    .login-header p { 
        font-size: 15px; /* Dari 13px menjadi 15px */
        color: var(--text-muted); 
        font-weight: 500;
    }

    .alert { 
        background: #fef2f2; 
        border-left: 4px solid #ef4444; 
        color: #991b1b; 
        padding: 12px 16px; 
        border-radius: 8px; 
        font-size: 13px; 
        margin-bottom: 20px; 
        display: flex;
        align-items: center;
        gap: 10px;
        text-align: left; 
    }
    .notice { 
        background: #ecfdf5; 
        border-left: 4px solid #10b981; 
        color: #065f46; 
        padding: 12px 16px; 
        border-radius: 8px; 
        font-size: 13px; 
        margin-bottom: 20px; 
        text-align: left;
    }

    .input-group { position: relative; margin-bottom: 20px; }
    .input-group input {
        width: 100%;
        padding: 16px; /* Input dibuat lebih tebal */
        border: 1.5px solid var(--border);
        border-radius: var(--radius);
        font-family: inherit;
        font-size: 15px;
        color: var(--text-main);
        background: transparent;
        transition: all 0.2s ease;
    }
    .input-group input:focus {
        outline: none;
        border-color: var(--primary);
        box-shadow: 0 0 0 4px rgba(0, 86, 179, 0.1);
    }
    .input-group label {
        position: absolute;
        left: 16px;
        top: 50%;
        transform: translateY(-50%);
        background: #fff;
        padding: 0 4px;
        color: var(--text-muted);
        font-size: 15px;
        transition: all 0.2s ease;
        pointer-events: none;
    }
    .input-group input:focus + label,
    .input-group input:not(:placeholder-shown) + label {
        top: 0;
        font-size: 12px;
        font-weight: 600;
        color: var(--primary);
    }
    
    .pw-toggle {
        position: absolute;
        right: 16px;
        top: 50%;
        transform: translateY(-50%);
        background: none;
        border: none;
        color: var(--text-muted);
        font-size: 13px;
        font-weight: 600;
        cursor: pointer;
        padding: 4px;
    }
    .pw-toggle:hover { color: var(--primary); }

    .btn-submit {
        width: 100%;
        padding: 16px;
        background: linear-gradient(135deg, var(--primary) 0%, #003d82 100%);
        color: #fff;
        border: none;
        border-radius: var(--radius);
        font-family: inherit;
        font-size: 16px;
        font-weight: 700;
        cursor: pointer;
        transition: transform 0.2s, box-shadow 0.2s;
        margin-top: 8px;
    }
    .btn-submit:hover {
        transform: translateY(-2px);
        box-shadow: 0 8px 20px rgba(0, 86, 179, 0.3);
    }
    .btn-submit:active { transform: translateY(0); }

    .help-text { text-align: center; margin-top: 24px; font-size: 13px; color: var(--text-muted); }
    .help-text a { color: var(--primary); font-weight: 600; text-decoration: none; }
    .help-text a:hover { text-decoration: underline; }

    /* Bagian Pilih Akun */
    .demo-section {
        margin-top: 32px;
        padding-top: 24px;
        border-top: 1px dashed var(--border);
    }
    .demo-title { font-size: 13px; font-weight: 600; color: var(--text-muted); margin-bottom: 16px; }
    .demo-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
    .demo-btn {
        background: var(--bg-light);
        border: 1px solid var(--border);
        padding: 10px;
        border-radius: 8px;
        font-family: inherit;
        font-size: 13px;
        font-weight: 600;
        color: var(--text-main);
        cursor: pointer;
        transition: all 0.2s;
    }
    .demo-btn:hover { background: #e2e8f0; border-color: #cbd5e1; }

    /* Responsive */
    @media (max-width: 1024px) {
        .panel { padding: 40px; }
        .hero h1 { font-size: 32px; }
        .stats-container { flex-direction: column; }
    }
    @media (max-width: 768px) {
        body { flex-direction: column; }
        .panel { flex: none; padding: 30px 20px; }
        .hero h1 { font-size: 24px; }
        .hero p { font-size: 14px; }
        .stats-container { display: none; }
        .footer-text { display: none; }
        .main { padding: 30px 20px; flex: 1; }
        .main::before { display: none; }
        .login-header h2 { font-size: 28px; }
    }
</style>
</head>
<body>

<!-- PANEL KIRI -->
<section class="panel">
    <div>
        <div class="brand">
            <div class="brand-logo">
                <img src="assets/img/logo_1793147320.jpg" alt="Logo BPJS Kesehatan">
            </div>
            <div class="brand-text">
                <h2>BPJS Kesehatan</h2>
                <p>Cabang Tasikmalaya &middot; PMU</p>
            </div>
        </div>
    </div>

    <div class="hero">
        <div class="hero-badge">PUSPITA System</div>
        <h1>Pemantauan Okupansi Rawat Inap FKTP</h1>
        <p>Pusat Ukuran Statistik Pelayanan Informasi Tingkat Awal. Perhitungan okupansi dan deteksi irisan kamar secara otomatis untuk dasar verifikasi klaim yang lebih akurat.</p>
        
        <div class="stats-container">
            <div class="stat-box">
                <b><?= (int)$jmlFktp ?></b>
                <span>FKTP Terpantau</span>
            </div>
            <div class="stat-box">
                <b>3</b>
                <span>Wilayah Kerja</span>
            </div>
            <div class="stat-box">
                <b>Harian</b>
                <span>Update Data</span>
            </div>
        </div>
    </div>

    <div class="footer-text">
        &copy; <?= date('Y') ?> BPJS Kesehatan Kantor Cabang Tasikmalaya.
    </div>
</section>

<!-- PANEL KANAN (FORM) -->
<section class="main">
    <div class="login-box">
        <div class="login-header">
            <h2>Selamat Datang</h2>
            <p>Silakan masuk menggunakan akun Anda.</p>
        </div>

        <?php if ($info !== ''): ?>
            <div class="notice" role="status"><?= e($info) ?></div>
        <?php endif; ?>
        
        <?php if ($error !== ''): ?>
            <div class="alert" role="alert">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                <?= e($error) ?>
            </div>
        <?php endif; ?>

        <form method="post" autocomplete="off">
            <?= csrfField() ?>
            
            <div class="input-group">
                <input type="text" id="username" name="username" value="<?= e($username) ?>" placeholder=" " required autofocus>
                <label for="username">Username</label>
            </div>
            
            <div class="input-group">
                <input type="password" id="password" name="password" placeholder=" " required style="padding-right: 80px;">
                <label for="password">Password</label>
                <button type="button" class="pw-toggle" id="togglePassword">Lihat</button>
            </div>
            
            <button type="submit" class="btn-submit">Masuk ke Sistem</button>
        </form>

        <div class="help-text">
            <a href="lupa-password.php">Lupa password?</a> Hubungi Admin jika terkendala.
        </div>

        <?php if ($demo): ?>
        <div class="demo-section">
            <div class="demo-title">Pilih Akun :</div>
            <div class="demo-grid">
                <button type="button" class="demo-btn" onclick="fillDemo('admin','admin123')">Admin BPJS</button>
                <button type="button" class="demo-btn" onclick="fillDemo('verifikator','admin123')">Verifikator</button>
                <button type="button" class="demo-btn" onclick="fillDemo('viewer','admin123')">Viewer BPJS</button>
                <button type="button" class="demo-btn" onclick="fillDemo('admin_bagendit','admin123')">Admin FKTP</button>
            </div>
        </div>
        <?php endif; ?>
    </div>
</section>

<script>
    var pw = document.getElementById('password');
    document.getElementById('togglePassword').addEventListener('click', function () {
        var hide = pw.type === 'password';
        pw.type = hide ? 'text' : 'password';
        this.textContent = hide ? 'Sembunyikan' : 'Lihat';
    });
    
    function fillDemo(u, p) {
        document.getElementById('username').value = u;
        pw.value = p;
        document.getElementById('username').dispatchEvent(new Event('input'));
        pw.dispatchEvent(new Event('input'));
    }
</script>
</body>
</html>