<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

// Role BPJS boleh melihat semua, Role FKTP hanya faskes miliknya
requireRole(['admin_bpjs', 'verifikator_bpjs', 'viewer_bpjs', 'admin_fktp', 'viewer_fktp']);
$pdo   = getConnection();
$today = date('Y-m-d');

$opsiFktp = getFktpOptions($pdo);
$opsiIds  = array_map('intval', array_column($opsiFktp, 'id'));

if (isUserFktp()) {
    $fktpId = (int)($_SESSION['fktp_id'] ?? 0);
} else {
    $fktpId = inputInt($_GET, 'fktp_id', 0, 0, PHP_INT_MAX);
    if (!in_array($fktpId, $opsiIds, true)) {
        $fktpId = $opsiIds[0] ?? 0;
    }
}
$fktp = null;
if ($fktpId > 0) {
    $st = $pdo->prepare('SELECT id, kode_fktp, nama_fktp, wilayah FROM fktp WHERE id = ?');
    $st->execute([$fktpId]);
    $fktp = $st->fetch() ?: null;
}

$bulan = inputInt($_GET, 'bulan', 0, 0, 12);
$tahun = inputInt($_GET, 'tahun', 0, 0, 2100);
if (($bulan < 1 || $tahun < 2000) && $fktp) {
    $st = $pdo->prepare('SELECT MAX(o.tanggal) FROM okupansi_harian o JOIN ruangan r ON r.id = o.ruangan_id WHERE r.fktp_id = ?');
    $st->execute([$fktp['id']]);
    $terakhir = $st->fetchColumn();
    $ref   = $terakhir ? strtotime($terakhir) : time();
    $bulan = (int)date('n', $ref);
    $tahun = (int)date('Y', $ref);
}
if ($bulan < 1 || $tahun < 2000) { $bulan = (int)date('n'); $tahun = (int)date('Y'); }
$awal       = sprintf('%04d-%02d-01', $tahun, $bulan);
$jumlahHari = (int)date('t', strtotime($awal));
$akhir      = sprintf('%04d-%02d-%02d', $tahun, $bulan, $jumlahHari);
$hariIni    = ($today >= $awal && $today <= $akhir) ? (int)date('j') : 0;

$semuaRuangan = [];
$ruanganList  = [];
$okupansi     = [];
$ruanganId    = 0;
if ($fktp) {
    $st = $pdo->prepare('SELECT id, nama_ruangan, kapasitas_bed FROM ruangan WHERE fktp_id = ? ORDER BY nama_ruangan');
    $st->execute([$fktp['id']]);
    $semuaRuangan = $st->fetchAll();
    $idsR = array_map('intval', array_column($semuaRuangan, 'id'));
    $ruanganId = inputInt($_GET, 'ruangan_id', 0, 0, PHP_INT_MAX);
    if (!in_array($ruanganId, $idsR, true)) $ruanganId = 0;      // 0 = semua ruangan
    foreach ($semuaRuangan as $r) {
        if ($ruanganId === 0 || (int)$r['id'] === $ruanganId) $ruanganList[] = $r;
    }
    $st = $pdo->prepare('SELECT o.ruangan_id, DAY(o.tanggal) AS hari, o.jumlah_pasien, o.status, o.irisan
                           FROM okupansi_harian o JOIN ruangan r ON r.id = o.ruangan_id
                          WHERE r.fktp_id = ? AND o.tanggal BETWEEN ? AND ?');
    $st->execute([$fktp['id'], $awal, $akhir]);
    foreach ($st->fetchAll() as $row) {
        $okupansi[(int)$row['ruangan_id']][(int)$row['hari']] = $row;
    }
}

/** Klasifikasi tingkat keterisian per hari */
function pitaBand(int $pasien, int $kap, string $status): string
{
    if ($status === 'irisan' || $pasien > $kap) return 'irisan';
    $bor = $kap > 0 ? $pasien / $kap * 100 : 0;
    if ($bor > 85) return 'tinggi';
    if ($bor >= 60) return 'sedang';
    return 'rendah';
}
$labelBand = ['rendah' => 'Rendah (< 60%)', 'sedang' => 'Sedang (60–85%)', 'tinggi' => 'Tinggi (> 85%)', 'irisan' => 'Irisan (> 100%)'];

/* ========================================================= */
/* HITUNG DATA ANALITIK UNTUK BAGIAN BAWAH GANTT CHART       */
/* ========================================================= */
$hariRendah = $hariSedang = $hariTinggi = $hariIrisan = 0;
$maxPasien = 0;
$hariMax = '-';
$totalHarianPasien = array_fill(1, $jumlahHari, 0);

foreach ($ruanganList as $r) {
    $rid = (int)$r['id']; $kap = (int)$r['kapasitas_bed'];
    for ($d = 1; $d <= $jumlahHari; $d++) {
        if (isset($okupansi[$rid][$d])) {
            $c = $okupansi[$rid][$d];
            $band = pitaBand((int)$c['jumlah_pasien'], $kap, $c['status']);
            if ($band === 'rendah') $hariRendah++;
            elseif ($band === 'sedang') $hariSedang++;
            elseif ($band === 'tinggi') $hariTinggi++;
            else $hariIrisan++;
            
            $totalHarianPasien[$d] += (int)$c['jumlah_pasien'];
            if ((int)$c['jumlah_pasien'] > $maxPasien) {
                $maxPasien = (int)$c['jumlah_pasien'];
                $hariMax = $d;
            }
        }
    }
}

$tahunMin = min($tahun, (int)date('Y') - 3);
$tahunMax = max($tahun, (int)date('Y'));
$pageTitle = 'Gantt Chart';
include __DIR__ . '/includes/header.php';
?>

<style>
    /* ==========================================
       CSS MODERN ENTERPRISE GANTT CHART (BIRU TEMA)
       ========================================== */
    .page-wrap { width: 100%; max-width: 100%; margin: 0 auto; padding-bottom: 40px; }

    /* Filter Bar Elegan */
    .filter-card {
        background: #ffffff; border: 1px solid #cbd5e1; border-radius: 12px;
        padding: 20px 24px; margin-bottom: 24px; display: flex; flex-wrap: wrap;
        align-items: flex-end; gap: 20px; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05);
    }
    .filter-group { display: flex; flex-direction: column; gap: 8px; flex: 1; min-width: 180px; }
    .filter-label { font-size: 13px; font-weight: 800; color: #475569; text-transform: uppercase; letter-spacing: 0.5px; }
    .filter-control {
        padding: 12px 16px; border-radius: 8px; border: 1px solid #94a3b8; background: #f8fafc;
        font-size: 15px; font-weight: 600; color: #0f172a; outline: none; transition: all 0.2s; width: 100%;
    }
    .filter-control:focus { border-color: #1e293b; background: #ffffff; box-shadow: 0 0 0 3px rgba(30,41,59,0.1); }

    /* Card Gantt */
    .gantt-card {
        background: #ffffff; border: 1px solid #cbd5e1; border-radius: 12px;
        box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05); overflow: hidden; margin-bottom: 24px;
    }
    .gantt-header {
        padding: 24px 32px; border-bottom: 1px solid #e2e8f0; background: #ffffff;
        display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px;
    }
    .gantt-title { font-size: 22px; font-weight: 800; color: #0f172a; margin: 0; }
    .gantt-sub { font-size: 15px; color: #64748b; font-weight: 500; margin-top: 4px; }

    /* Legenda Warna (Pill style) */
    .legend-wrapper { 
        display: flex; flex-wrap: wrap; gap: 16px; align-items: center; 
        background: #f8fafc; padding: 20px 32px; border-bottom: 1px solid #e2e8f0; 
    }
    .legend-item { 
        display: flex; align-items: center; gap: 8px; font-size: 14px; font-weight: 700; color: #334155;
        background: #ffffff; padding: 8px 16px; border-radius: 20px; border: 1px solid #e2e8f0; box-shadow: 0 1px 2px rgba(0,0,0,0.02);
    }
    .legend-dot { width: 14px; height: 14px; border-radius: 4px; }
    .legend-dot.bg-rendah { background: #bae6fd; }
    .legend-dot.bg-sedang { background: #38bdf8; }
    .legend-dot.bg-tinggi { background: #0284c7; }
    .legend-dot.bg-irisan { background: #1e293b; }
    .legend-dot.bg-empty { background: transparent; border: 2px dashed #94a3b8; }

    /* Area Gantt */
    .gantt-scroll { overflow-x: auto; padding: 32px; }
    .gantt-container { min-width: 1000px; display: flex; flex-direction: column; }

    /* Baris Gantt (Dibuat lebih besar) */
    .gantt-row { display: flex; align-items: center; min-height: 72px; border-radius: 8px; transition: background 0.2s; }
    .gantt-row:not(.gantt-head):hover { background: #f0f9ff; }
    .gantt-row:nth-child(even):not(.gantt-head) { background: #f8fafc; }
    .gantt-row:nth-child(even):not(.gantt-head):hover { background: #f0f9ff; }
    
    /* Label Kiri (Ruangan) */
    .gantt-label {
        width: 280px; flex-shrink: 0; padding-left: 20px; padding-right: 24px;
        font-size: 16px; font-weight: 800; color: #1e293b; display: flex; flex-direction: column;
    }
    .gantt-label span { font-size: 14px; color: #64748b; font-weight: 600; margin-top: 4px; }

    /* Trek Kanan (Hari) */
    .gantt-track {
        flex: 1; display: grid; grid-template-columns: repeat(var(--hari), 1fr);
        align-items: center; position: relative; height: 100%; min-height: 72px;
        background-image: linear-gradient(to right, #cbd5e1 1px, transparent 1px);
        background-size: calc(100% / var(--hari)) 100%;
    }

    /* Header Tanggal */
    .gantt-head { border-bottom: 2px solid #cbd5e1; min-height: 48px; }
    .gantt-head .gantt-track { background-image: none; }
    .gantt-head .gantt-day {
        text-align: center; font-size: 14px; font-weight: 800; color: #475569;
    }
    .gantt-head .gantt-day.today { 
        color: #0284c7; background: #e0f2fe; border-radius: 6px; padding: 4px 0; box-shadow: 0 2px 4px rgba(2,132,199,0.2);
    }

    /* Batang Gantt (Bar) - Dibuat lebih tebal */
    .gantt-bar {
        height: 48px; border-radius: 6px; display: flex; align-items: center; justify-content: center;
        color: #ffffff; font-size: 15px; font-weight: 800; white-space: nowrap;
        margin: 0 4px; box-shadow: 0 2px 5px rgba(0,0,0,0.15); transition: all 0.2s;
        cursor: pointer; z-index: 2; overflow: hidden; text-overflow: ellipsis; padding: 0 12px;
        letter-spacing: 0.3px;
    }
    .gantt-bar:hover { transform: translateY(-2px) scale(1.02); z-index: 10; box-shadow: 0 6px 15px rgba(0,0,0,0.25); }

    /* Warna Bar (Semua Biru/Charcoal Tema) */
    .gantt-bar.bg-rendah { background: linear-gradient(135deg, #bae6fd 0%, #7dd3fc 100%); color: #0369a1; }
    .gantt-bar.bg-sedang { background: linear-gradient(135deg, #38bdf8 0%, #0ea5e9 100%); }
    .gantt-bar.bg-tinggi { background: linear-gradient(135deg, #0284c7 0%, #0369a1 100%); }
    .gantt-bar.bg-irisan { background: linear-gradient(135deg, #1e293b 0%, #0f172a 100%); }

    /* Garis Penanda Hari Ini (Biru) */
    .today-line {
        position: absolute; top: 0; bottom: 0; width: 2px; background: #0ea5e9;
        left: calc((100% / var(--hari)) * (var(--d) - 1) + (100% / var(--hari) / 2));
        z-index: 1; pointer-events: none; box-shadow: 0 0 8px rgba(14,165,233,0.5);
    }
    .today-line::before {
        content: 'Hari Ini'; position: absolute; top: -24px; left: 50%; transform: translateX(-50%);
        background: #0284c7; color: #ffffff; font-size: 12px; font-weight: 800; padding: 4px 10px;
        border-radius: 4px; white-space: nowrap; letter-spacing: 0.5px; box-shadow: 0 2px 4px rgba(2,132,199,0.3);
    }

    .gantt-empty { font-size: 16px; color: #94a3b8; font-style: italic; font-weight: 600; padding-left: 20px;}

    /* ==========================================
       PANEL ANALITIK BAWAH (BIRU TEMA)
       ========================================== */
    .insight-grid { display: grid; grid-template-columns: 1fr 1.5fr; gap: 24px; margin-bottom: 40px; }
    @media (max-width: 1024px) { .insight-grid { grid-template-columns: 1fr; } }

    /* KPI Statistik */
    .kpi-card {
        background: #ffffff; border: 1px solid #cbd5e1; border-radius: 12px;
        padding: 28px; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05);
        display: flex; flex-direction: column; justify-content: space-between;
    }
    .kpi-title { font-size: 18px; font-weight: 800; color: #0f172a; margin: 0 0 24px 0; }
    .kpi-row { display: flex; justify-content: space-between; align-items: center; padding: 16px 0; border-bottom: 1px solid #f1f5f9; }
    .kpi-row:last-child { border-bottom: none; }
    .kpi-label { font-size: 15px; font-weight: 700; color: #475569; display: flex; align-items: center; gap: 12px; }
    .kpi-value { font-size: 24px; font-weight: 900; color: #0284c7; }

    /* Grafik Trend CSS */
    .trend-card {
        background: #ffffff; border: 1px solid #cbd5e1; border-radius: 12px;
        padding: 28px 32px; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05);
    }
    .trend-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 24px; }
    .trend-title { font-size: 18px; font-weight: 800; color: #0f172a; margin: 0; }
    .trend-sub { font-size: 14px; color: #64748b; font-weight: 500; margin-top: 4px; }

    .chart-area {
        display: flex; align-items: flex-end; justify-content: space-between; gap: 6px;
        height: 220px; padding-top: 20px; border-bottom: 2px solid #cbd5e1;
    }
    .chart-col { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: flex-end; height: 100%; gap: 6px; position: relative; }
    .chart-bar {
        width: 100%; background: linear-gradient(to top, #0ea5e9, #38bdf8); border-radius: 4px 4px 0 0;
        transition: all 0.2s; min-height: 4px;
    }
    .chart-col:hover .chart-bar { background: linear-gradient(to top, #0284c7, #0ea5e9); transform: scaleX(1.1); }
    .chart-label { font-size: 12px; font-weight: 700; color: #94a3b8; margin-top: 8px; }
    .chart-col:hover .chart-label { color: #0f172a; }

    /* Tooltip CSS untuk chart */
    .chart-tooltip {
        position: absolute; bottom: calc(100% + 8px); background: #1e293b; color: #fff;
        font-size: 13px; font-weight: 700; padding: 8px 12px; border-radius: 6px;
        white-space: nowrap; opacity: 0; pointer-events: none; transition: opacity 0.2s;
        box-shadow: 0 4px 12px rgba(0,0,0,0.2); z-index: 10;
    }
    .chart-col:hover .chart-tooltip { opacity: 1; }
</style>

<div class="page-wrap">

    <!-- Filter -->
    <form method="get" class="filter-card">
        <?php if (isUserBpjs()): ?>
        <div class="filter-group" style="flex: 2;">
            <label class="filter-label" for="fktp_id">Pilih FKTP</label>
            <select class="filter-control" id="fktp_id" name="fktp_id" data-autosubmit>
                <?php foreach ($opsiFktp as $o): ?>
                    <option value="<?= (int)$o['id'] ?>" <?= $fktpId === (int)$o['id'] ? 'selected' : '' ?>><?= e($o['nama_fktp']) ?> &mdash; <?= e($o['wilayah']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php else: ?>
        <div class="filter-group" style="flex: 2;">
            <span class="filter-label">FKTP</span>
            <div class="filter-control" style="background:#f1f5f9; border-color:#e2e8f0;"><?= e($fktp['nama_fktp'] ?? '—') ?></div>
        </div>
        <?php endif; ?>
        
        <div class="filter-group" style="flex: 1.5;">
            <label class="filter-label" for="ruangan_id">Ruangan</label>
            <select class="filter-control" id="ruangan_id" name="ruangan_id" data-autosubmit>
                <option value="0">Semua ruangan</option>
                <?php foreach ($semuaRuangan as $r): ?>
                    <option value="<?= (int)$r['id'] ?>" <?= $ruanganId === (int)$r['id'] ? 'selected' : '' ?>><?= e($r['nama_ruangan']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        
        <div class="filter-group" style="flex: 1;">
            <label class="filter-label" for="bulan">Bulan</label>
            <select class="filter-control" id="bulan" name="bulan" data-autosubmit>
                <?php for ($m = 1; $m <= 12; $m++): ?><option value="<?= $m ?>" <?= $m === $bulan ? 'selected' : '' ?>><?= e(namaBulan($m)) ?></option><?php endfor; ?>
            </select>
        </div>
        
        <div class="filter-group" style="flex: 1;">
            <label class="filter-label" for="tahun">Tahun</label>
            <select class="filter-control" id="tahun" name="tahun" data-autosubmit>
                <?php for ($y = $tahunMax; $y >= $tahunMin; $y--): ?><option value="<?= $y ?>" <?= $y === $tahun ? 'selected' : '' ?>><?= $y ?></option><?php endfor; ?>
            </select>
        </div>
    </form>

    <?php if (!$fktp): ?>
        <div style="background:#fffbeb; color:#b45309; padding:24px; border-radius:12px; border:1px solid #fde68a; font-weight:600; font-size:16px;">Tidak ada FKTP yang dapat ditampilkan.</div>
    <?php elseif (!$ruanganList): ?>
        <div style="background:#fffbeb; color:#b45309; padding:24px; border-radius:12px; border:1px solid #fde68a; font-weight:600; font-size:16px;"><?= e($fktp['nama_fktp']) ?> belum memiliki ruangan.</div>
    <?php else: ?>

    <!-- Gantt Chart Card -->
    <section class="gantt-card">
        <div class="gantt-header">
            <div>
                <h3 class="gantt-title">Rentang Keterisian Bed</h3>
                <div class="gantt-sub"><?= e($fktp['nama_fktp']) ?> &mdash; <?= e(namaBulan($bulan)) ?> <?= $tahun ?></div>
            </div>
        </div>
        
        <div class="legend-wrapper">
            <div class="legend-item"><span class="legend-dot bg-rendah"></span> Rendah (< 60%)</div>
            <div class="legend-item"><span class="legend-dot bg-sedang"></span> Sedang (60–85%)</div>
            <div class="legend-item"><span class="legend-dot bg-tinggi"></span> Tinggi (> 85%)</div>
            <div class="legend-item"><span class="legend-dot bg-irisan"></span> Irisan (> 100%)</div>
            <div class="legend-item"><span class="legend-dot bg-empty"></span> Belum ada data</div>
        </div>

        <div class="gantt-scroll">
            <div class="gantt-container">
                <!-- Header Baris Tanggal -->
                <div class="gantt-row gantt-head">
                    <div class="gantt-label">Ruangan (kapasitas)</div>
                    <div class="gantt-track" style="--hari: <?= $jumlahHari ?>">
                        <?php for ($d = 1; $d <= $jumlahHari; $d++): ?>
                            <div class="gantt-day <?= $d === $hariIni ? 'today' : '' ?>"><?= $d ?></div>
                        <?php endfor; ?>
                    </div>
                </div>

                <!-- Baris Data Ruangan -->
                <?php foreach ($ruanganList as $r):
                    $rid = (int)$r['id']; $kap = (int)$r['kapasitas_bed'];
                    $runs = []; $cur = null;
                    for ($d = 1; $d <= $jumlahHari; $d++) {
                        $c = $okupansi[$rid][$d] ?? null;
                        if ($c === null) { if ($cur) { $runs[] = $cur; $cur = null; } continue; }
                        $band = pitaBand((int)$c['jumlah_pasien'], $kap, $c['status']);
                        if ($cur && $cur['band'] === $band && $cur['end'] === $d - 1) {
                            $cur['end'] = $d; $cur['sum'] += (int)$c['jumlah_pasien']; $cur['max'] = max($cur['max'], (int)$c['jumlah_pasien']);
                        } else {
                            if ($cur) $runs[] = $cur;
                            $cur = ['band' => $band, 'start' => $d, 'end' => $d, 'sum' => (int)$c['jumlah_pasien'], 'max' => (int)$c['jumlah_pasien']];
                        }
                    }
                    if ($cur) $runs[] = $cur;
                ?>
                <div class="gantt-row">
                    <div class="gantt-label">
                        <?= e($r['nama_ruangan']) ?> <span><?= $kap ?> Bed</span>
                    </div>
                    <div class="gantt-track" style="--hari: <?= $jumlahHari ?>">
                        <?php if ($hariIni): ?><div class="today-line" style="--hari: <?= $jumlahHari ?>; --d: <?= $hariIni ?>"></div><?php endif; ?>
                        
                        <?php if (!$runs): ?>
                            <span class="gantt-empty" style="grid-column: 1 / -1;">Belum ada data bulan ini</span>
                        <?php endif; ?>
                        
                        <?php foreach ($runs as $u):
                            $n = $u['end'] - $u['start'] + 1;
                            $avg = $u['sum'] / $n;
                            $rentang = $u['start'] === $u['end'] ? (string)$u['start'] : $u['start'] . '–' . $u['end'];
                            $tip = $r['nama_ruangan'] . ' · tgl ' . $rentang . ' ' . namaBulan($bulan) . ' · ' . $n . ' hari · rata-rata ' . fmtAngka($avg, 1) . ' pasien dari ' . $kap . ' bed (maks ' . $u['max'] . ') · ' . $labelBand[$u['band']];
                        ?>
                            <div class="gantt-bar bg-<?= $u['band'] ?>" style="grid-column: <?= $u['start'] ?> / span <?= $n ?>" title="<?= e($tip) ?>">
                                <?= $n >= 3 ? e($rentang) . ' &middot; ' . fmtAngka($avg, 0) . '/' . $kap : ($n === 2 ? fmtAngka($avg, 0) : '') ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        
        <div style="padding: 20px 32px; background: #f8fafc; border-top: 1px solid #e2e8f0; font-size: 14px; color: #64748b; font-weight: 500;">
            Setiap batang adalah rangkaian hari berturut-turut dengan tingkat keterisian yang sama. Angka pada batang = rata-rata pasien / jumlah bed. Arahkan kursor ke batang untuk rincian.
        </div>
    </section>

    <!-- ============================================== -->
    <!-- PANEL ANALITIK BAWAH (BIRU TEMA)               -->
    <!-- ============================================== -->
    <div class="insight-grid">
        
        <!-- Sebelah Kiri: Kartu KPI -->
        <div class="kpi-card">
            <h3 class="kpi-title">Ringkasan Distribusi Hari</h3>
            <div>
                <div class="kpi-row">
                    <div class="kpi-label"><span class="legend-dot bg-rendah"></span> Total Hari Rendah</div>
                    <div class="kpi-value"><?= $hariRendah ?> hari</div>
                </div>
                <div class="kpi-row">
                    <div class="kpi-label"><span class="legend-dot bg-sedang"></span> Total Hari Sedang</div>
                    <div class="kpi-value"><?= $hariSedang ?> hari</div>
                </div>
                <div class="kpi-row">
                    <div class="kpi-label"><span class="legend-dot bg-tinggi"></span> Total Hari Tinggi</div>
                    <div class="kpi-value"><?= $hariTinggi ?> hari</div>
                </div>
                <div class="kpi-row">
                    <div class="kpi-label"><span class="legend-dot bg-irisan"></span> Total Hari Irisan</div>
                    <div class="kpi-value"><?= $hariIrisan ?> hari</div>
                </div>
                <div class="kpi-row" style="margin-top: 16px; padding-top: 20px; border-top: 2px dashed #cbd5e1;">
                    <div class="kpi-label" style="font-weight:800; color:#0f172a;">Puncak Tertinggi</div>
                    <div class="kpi-value" style="color:#0f172a; font-size:18px;"><?= $maxPasien ?> pasien (Tgl <?= $hariMax ?>)</div>
                </div>
            </div>
        </div>

        <!-- Sebelah Kanan: Grafik Tren Harian -->
        <div class="trend-card">
            <div class="trend-header">
                <div>
                    <h3 class="trend-title">Tren Total Pasien Harian</h3>
                    <div class="trend-sub">Total pasien masuk dari semua ruangan per tanggal</div>
                </div>
            </div>
            
            <div class="chart-area">
                <?php 
                // Cari nilai tertinggi untuk patokan tinggi grafik
                $maxTrend = max(1, max($totalHarianPasien)); 
                for ($d = 1; $d <= $jumlahHari; $d++): 
                    $val = $totalHarianPasien[$d];
                    $heightPct = ($val / $maxTrend) * 100;
                    // Jangan tampilkan batang jika hari di masa depan dan belum ada data
                    if ($d > $hariIni && $val == 0) {
                        $heightPct = 0;
                    }
                ?>
                    <div class="chart-col">
                        <?php if ($heightPct > 0): ?>
                            <div class="chart-tooltip">Tgl <?= $d ?>: <?= $val ?> Pasien</div>
                        <?php endif; ?>
                        <div class="chart-bar" style="height: <?= $heightPct ?>%; <?= $heightPct == 0 ? 'background:transparent;' : '' ?>"></div>
                        <div class="chart-label"><?= $d ?></div>
                    </div>
                <?php endfor; ?>
            </div>
        </div>

    </div>

    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>