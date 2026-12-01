<?php
/**
 * Kerangka halaman autentikasi (panel identitas di kiri + kotak formulir di kanan).
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/functions.php';

function authLayoutAwal(string $judulHalaman, string $judulKotak, string $pengantar): void
{
    $jmlFktp = 0;
    try { 
        // Mengambil koneksi database dengan benar
        $jmlFktp = (int)getConnection()->query('SELECT COUNT(id) FROM fktp')->fetchColumn(); 
    } catch (Throwable $ex) { 
        $jmlFktp = 0; 
    }
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="referrer" content="no-referrer">
<meta name="robots" content="noindex">
<title><?= e($judulHalaman) ?> — PUSPITA BPJS Kesehatan</title>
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

    .instansi { display: flex; align-items: center; gap: 16px; }
    
    .instansi-mark {
        width: 60px; 
        height: 60px;
        background: #ffffff;
        border-radius: 12px;
        display: grid; 
        place-items: center;
        padding: 8px;
        box-shadow: 0 4px 12px rgba(0,0,0,0.15);
        overflow: hidden;
    }
    .instansi-mark img {
        width: 100%; 
        height: 100%; 
        object-fit: contain;
    }

    .instansi-name { font-size: 20px; font-weight: 700; letter-spacing: 0.5px; }
    .instansi-sub { font-size: 12px; color: rgba(255,255,255,0.8); letter-spacing: 1px; text-transform: uppercase; margin-top: 2px; }

    .hero { max-width: 520px; margin-top: 40px; }
    .hero-kicker {
        display: inline-block;
        background: rgba(0, 168, 107, 0.2);
        border: 1px solid rgba(0, 168, 107, 0.4);
        color: #a7f3d0;
        padding: 6px 14px; border-radius: 20px;
        font-size: 12px; font-weight: 600;
        letter-spacing: 1px; text-transform: uppercase;
        margin-bottom: 20px;
    }
    .hero h1 { font-size: 42px; font-weight: 800; line-height: 1.15; margin-bottom: 20px; }
    .hero p { font-size: 16px; line-height: 1.6; color: rgba(255,255,255,0.85); }

    .figures { display: flex; gap: 20px; margin-top: 40px; }
    .fig {
        background: rgba(255, 255, 255, 0.1);
        backdrop-filter: blur(10px);
        border: 1px solid rgba(255, 255, 255, 0.15);
        border-radius: var(--radius);
        padding: 16px 24px; flex: 1;
    }
    .fig b { display: block; font-size: 28px; font-weight: 700; color: #fff; }
    .fig span { font-size: 12px; color: rgba(255,255,255,0.7); text-transform: uppercase; letter-spacing: 0.5px; }

    .wilayah { display: flex; gap: 15px; margin-top: 20px; font-size: 12px; color: rgba(255,255,255,0.7); flex-wrap: wrap; }
    .wilayah i { display: inline-block; width: 10px; height: 10px; border-radius: 50%; margin-right: 5px; }

    .copy { font-size: 12px; color: rgba(255,255,255,0.6); margin-top: 40px; }

    /* ===== Panel Kanan (Form) ===== */
    .main {
        flex: 0.9; display: flex; align-items: center; justify-content: center;
        padding: 40px; background: #fff; position: relative;
    }

    .main::before {
        content: '';
        position: absolute; left: -80px; top: 0; bottom: 0;
        width: 80px; background: #fff;
        border-radius: 50% 0 0 50%;
        z-index: 2; pointer-events: none;
    }

    .box {
        width: 100%; max-width: 400px;
        z-index: 3; text-align: center;
        background: transparent; border: none; padding: 0;
    }

    .box h2 { font-size: 24px; font-weight: 800; color: var(--bg-dark); margin-bottom: 6px; }
    .box .lead { font-size: 13px; color: var(--text-muted); line-height: 1.5; margin-bottom: 24px; }

    .alert {
        background: #fef2f2; border-left: 4px solid #ef4444;
        color: #991b1b; padding: 12px 16px; border-radius: 8px;
        font-size: 13px; margin-bottom: 20px;
        display: flex; align-items: center; gap: 10px; text-align: left;
    }
    .notice {
        background: #ecfdf5; border-left: 4px solid #10b981;
        color: #065f46; padding: 12px 16px; border-radius: 8px;
        font-size: 13px; margin-bottom: 20px; text-align: left;
    }

    /* Input Group dengan Floating Label */
    .field { position: relative; margin-bottom: 20px; text-align: left; }
    .field input.input {
        width: 100%; padding: 14px 16px;
        border: 1.5px solid var(--border);
        border-radius: var(--radius);
        font-family: inherit; font-size: 14px;
        color: var(--text-main); background: transparent;
        transition: all 0.2s ease;
    }
    .field input.input:focus {
        outline: none; border-color: var(--primary);
        box-shadow: 0 0 0 4px rgba(0, 86, 179, 0.1);
    }
    .field label {
        position: absolute; left: 16px; top: 50%;
        transform: translateY(-50%); background: #fff;
        padding: 0 4px; color: var(--text-muted);
        font-size: 14px; transition: all 0.2s ease;
        pointer-events: none;
    }
    .field input.input:focus + label,
    .field input.input:not(:placeholder-shown) + label {
        top: 0; font-size: 12px; font-weight: 600; color: var(--primary);
    }

    .hint { font-size: 11px; color: var(--text-muted); margin-top: 6px; text-align: left; }

    .submit {
        width: 100%; padding: 14px;
        background: linear-gradient(135deg, var(--primary) 0%, #003d82 100%);
        color: #fff; border: none; border-radius: var(--radius);
        font-family: inherit; font-size: 14px; font-weight: 700;
        cursor: pointer; transition: transform 0.2s, box-shadow 0.2s;
        margin-top: 4px;
    }
    .submit:hover {
        transform: translateY(-2px);
        box-shadow: 0 8px 20px rgba(0, 86, 179, 0.3);
    }
    .submit:active { transform: translateY(0); }

    .help { text-align: center; margin-top: 20px; font-size: 12px; color: var(--text-muted); line-height: 1.5; }
    .help a { color: var(--primary); font-weight: 600; text-decoration: none; }
    .linkback { text-align: center; margin-top: 16px; font-size: 13px; }
    .linkback a { color: var(--primary); font-weight: 600; text-decoration: none; }

    .foot { position: absolute; bottom: 18px; font-size: 11px; color: #8693a6; text-align: center; }

    @media (max-width: 900px) {
        body { flex-direction: column; }
        .panel { flex: none; padding: 40px 20px; }
        .hero h1 { font-size: 28px; }
        .hero p { font-size: 14px; }
        .figures, .wilayah, .foot { display: none; }
        .main { padding: 30px 20px; flex: 1; }
        .main::before { display: none; }
    }
</style>
</head>
<body>

<section class="panel" aria-label="Identitas instansi">
    <div>
        <div class="instansi">
            <div class="instansi-mark">
                <img src="assets/img/logo_1793147320.jpg" alt="Logo BPJS">
            </div>
            <div>
                <div class="instansi-name">BPJS Kesehatan</div>
                <div class="instansi-sub">Kantor Cabang Tasikmalaya &middot; Bidang PMU</div>
            </div>
        </div>
    </div>

    <div class="hero">
        <div class="hero-kicker">Sistem Informasi Monitoring</div>
        <h1>Pemantauan Okupansi Rawat Inap Fasilitas Kesehatan Tingkat Pertama</h1>
        <p>PUSPITA &mdash; Pusat Ukuran Statistik Pelayanan Informasi Tingkat Awal. Perhitungan okupansi dan deteksi irisan kamar dilakukan otomatis sebagai dasar verifikasi klaim.</p>
    </div>

    <div>
        <div class="figures">
            <div class="fig"><b><?= (int)$jmlFktp ?></b><span>FKTP terpantau</span></div>
            <div class="fig"><b>3</b><span>Wilayah kerja</span></div>
            <div class="fig"><b>Harian</b><span>Pembaruan data</span></div>
        </div>
        <div class="wilayah">
            <span><i style="background:#5385c9"></i>Kota Tasikmalaya</span>
            <span><i style="background:#b8913a"></i>Kabupaten Tasikmalaya</span>
            <span><i style="background:#9aa8bc"></i>Kabupaten Garut</span>
        </div>
        <div class="copy">&copy; <?= date('Y') ?> BPJS Kesehatan Kantor Cabang Tasikmalaya. Hak cipta dilindungi.</div>
    </div>
</section>

<section class="main">
    <div class="box">
        <h2><?= e($judulKotak) ?></h2>
        <p class="lead"><?= e($pengantar) ?></p>
<?php
}

function authLayoutAkhir(): void
{
?>
    </div>
    <div class="foot">Sistem Informasi Monitoring Okupansi Rawat Inap FKTP</div>
</section>
</body>
</html>
<?php
}