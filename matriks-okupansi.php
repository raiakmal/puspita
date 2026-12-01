<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/xlsx.php';

// Semua role boleh melihat; role FKTP otomatis dibatasi ke FKTP sendiri
requireLogin();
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

/* Periode: default = bulan data terakhir FKTP ini */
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
if ($bulan < 1 || $tahun < 2000) {
    $bulan = (int)date('n');
    $tahun = (int)date('Y');
}
$awal       = sprintf('%04d-%02d-01', $tahun, $bulan);
$jumlahHari = (int)date('t', strtotime($awal));
$akhir      = sprintf('%04d-%02d-%02d', $tahun, $bulan, $jumlahHari);

$ruangan = [];
$sel     = [];
$pasienPerSel = [];      // [ruangan_id][hari] => list of pasien
$bentrokBedPerSel = [];  // [ruangan_id][hari] => bool (ada 2 pasien di 1 bed yang sama)

if ($fktp) {
    $st = $pdo->prepare('SELECT id, nama_ruangan, kapasitas_bed FROM ruangan WHERE fktp_id = ? ORDER BY nama_ruangan');
    $st->execute([$fktp['id']]);
    $ruangan = $st->fetchAll();

    // 1. Ambil rekap okupansi_harian
    $st = $pdo->prepare(
        'SELECT o.ruangan_id, DAY(o.tanggal) AS hari, o.jumlah_pasien, o.irisan, o.status
           FROM okupansi_harian o JOIN ruangan r ON r.id = o.ruangan_id
          WHERE r.fktp_id = ? AND o.tanggal BETWEEN ? AND ?'
    );
    $st->execute([$fktp['id'], $awal, $akhir]);
    foreach ($st->fetchAll() as $row) {
        $sel[(int)$row['ruangan_id']][(int)$row['hari']] = [
            'p'      => (int)$row['jumlah_pasien'],
            'status' => $row['status'],
            'irisan' => (int)$row['irisan'],
        ];
    }

    // 2. Ambil rincian pasien_rawat_inap yang aktif di rentang bulan ini (jika tabel sudah ada)
    try {
        $stPas = $pdo->prepare("
            SELECT id, ruangan_id, nomor_bed, no_kartu_bpjs, nama_pasien, nama_penyakit,
                   tanggal_masuk, tanggal_keluar, status_rawat, keterangan
            FROM pasien_rawat_inap
            WHERE fktp_id = ?
              AND tanggal_masuk <= ?
              AND (tanggal_keluar IS NULL OR tanggal_keluar >= ?)
            ORDER BY nomor_bed ASC, tanggal_masuk ASC
        ");
        $stPas->execute([$fktp['id'], $akhir, $awal]);
        $allPasien = $stPas->fetchAll(PDO::FETCH_ASSOC);

        for ($d = 1; $d <= $jumlahHari; $d++) {
            $tglCur = sprintf('%04d-%02d-%02d', $tahun, $bulan, $d);
            $bedCounter = []; // [rid][nomor_bed] => count

            foreach ($allPasien as $p) {
                if ($p['tanggal_masuk'] <= $tglCur && ($p['tanggal_keluar'] === null || $p['tanggal_keluar'] >= $tglCur)) {
                    $rid = (int)$p['ruangan_id'];
                    $bed = (string)$p['nomor_bed'];
                    $bedCounter[$rid][$bed] = ($bedCounter[$rid][$bed] ?? 0) + 1;

                    $pasienPerSel[$rid][$d][] = [
                        'bed'      => $bed,
                        'nama'     => $p['nama_pasien'],
                        'no_bpjs'  => $p['no_kartu_bpjs'] ?: '-',
                        'penyakit' => $p['nama_penyakit'],
                        'masuk'    => formatTanggalIndo($p['tanggal_masuk'], true),
                        'keluar'   => $p['tanggal_keluar'] ? formatTanggalIndo($p['tanggal_keluar'], true) : 'Masih Dirawat',
                        'status'   => $p['status_rawat'],
                        'ket'      => $p['keterangan'] ?: 'Data Terverifikasi',
                        'is_dummy' => false,
                    ];
                }
            }

            foreach ($bedCounter as $rid => $beds) {
                foreach ($beds as $bName => $cnt) {
                    if ($cnt > 1 || $bName === 'Extra Bed (Titipan)') {
                        $bentrokBedPerSel[$rid][$d] = true;
                    }
                }
            }
        }
    } catch (Throwable $e) {
        // Abaikan jika tabel pasien_rawat_inap belum dibuat
    }
}

/* Ringkasan Perhitungan BOR, Irisan, dan Sel Tanpa Data */
$hariBerjalan = $awal > $today ? 0 : ($akhir < $today ? $jumlahHari : (int)date('j'));
$pasienHari = $bedHari = $selIrisan = $selKosong = 0;
$totalHarian = array_fill(1, $jumlahHari, 0);
$adaDataHarian = array_fill(1, $jumlahHari, false);
$borRuangan  = [];

foreach ($ruangan as $r) {
    $rid = (int)$r['id'];
    $kap = (int)$r['kapasitas_bed'];
    $pR = $bR = 0;

    for ($d = 1; $d <= $jumlahHari; $d++) {
        $tglIso = sprintf('%04d-%02d-%02d', $tahun, $bulan, $d);
        $isFuture = ($tglIso > $today);

        $hasRecord = isset($sel[$rid][$d]);
        $jmlPasien = $hasRecord ? $sel[$rid][$d]['p'] : 0;
        $isBentrokBed = !empty($bentrokBedPerSel[$rid][$d]);
        $isOverCap = ($hasRecord && ($sel[$rid][$d]['status'] === 'irisan' || $jmlPasien > $kap));

        if ($hasRecord) {
            $adaDataHarian[$d] = true;
            if ($isOverCap || $isBentrokBed) {
                $selIrisan++;
            }
        } elseif (!$isFuture) {
            $selKosong++;
        }

        $pasienHari += $jmlPasien;
        $bedHari    += $kap;
        $pR += $jmlPasien;
        $bR += $kap;
        $totalHarian[$d] += $jmlPasien;
    }
    $borRuangan[$rid] = $bR > 0 ? hitungBOR($pR, $bR) : null;
}

$borBulanan = hitungBOR($pasienHari, $bedHari);
$bolehUbah  = $fktp && in_array(currentRole(), ['admin_bpjs', 'verifikator_bpjs', 'admin_fktp'], true) && bolehAksesFktp((int)$fktp['id']);

/* ---- Ekspor Excel ---- */
if (isset($_GET['export']) && $fktp && $ruangan) {
    $kepala = ['Ruangan', 'Bed'];
    for ($d = 1; $d <= $jumlahHari; $d++) $kepala[] = $d;
    $kepala[] = 'BOR %';
    $baris = [
        ['Matriks Okupansi — ' . $fktp['nama_fktp']],
        [namaBulan($bulan) . ' ' . $tahun . ' · ' . $fktp['wilayah'] . ' · * = irisan (melebihi kapasitas / bentrok bed)'],
        [],
        $kepala,
    ];
    foreach ($ruangan as $r) {
        $rid = (int)$r['id'];
        $b = [$r['nama_ruangan'], (int)$r['kapasitas_bed']];
        for ($d = 1; $d <= $jumlahHari; $d++) {
            $c = $sel[$rid][$d] ?? null;
            $isIris = ($c && $c['status'] === 'irisan') || !empty($bentrokBedPerSel[$rid][$d]);
            $b[] = $c ? ($isIris ? $c['p'] . '*' : $c['p']) : '';
        }
        $b[] = $borRuangan[$rid] === null ? '' : round($borRuangan[$rid], 1);
        $baris[] = $b;
    }
    $tot = ['Total pasien', ''];
    for ($d = 1; $d <= $jumlahHari; $d++) $tot[] = $adaDataHarian[$d] ? (int)$totalHarian[$d] : '';
    $tot[] = round($borBulanan, 1);
    $baris[] = $tot;
    $lebar = array_merge([30, 8], array_fill(0, $jumlahHari, 5), [9]);
    logAktivitas($pdo, (int)$_SESSION['user_id'], 'Ekspor matriks okupansi', 'okupansi_harian', $fktp['nama_fktp'] . ' ' . namaBulan($bulan) . ' ' . $tahun);
    kirimTabel('matriks-' . $fktp['kode_fktp'] . '-' . $tahun . sprintf('%02d', $bulan), [[
        'nama' => 'Matriks', 'lebar' => $lebar, 'baris' => $baris, 'gaya' => [0 => 'judul', 3 => 'kepala', count($baris) - 1 => 'total'],
    ]]);
}

$tahunMin = min($tahun, (int)date('Y') - 3);
$tahunMax = max($tahun, (int)date('Y'));

$pageTitle = 'Matriks Okupansi';
include __DIR__ . '/includes/header.php';
?>

<style>
    /* ==========================================
       CSS MODERN ENTERPRISE MATRIKS OKUPANSI
       ========================================== */
    .page-wrap { width: 100%; max-width: 100%; margin: 0 auto; padding-bottom: 40px; }

    /* Filter Bar Elegan */
    .filter-card {
        background: #ffffff; border: 1px solid #cbd5e1; border-radius: 12px;
        padding: 20px 24px; margin-bottom: 24px; display: flex; flex-wrap: wrap;
        align-items: flex-end; gap: 20px; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05);
    }
    .filter-group { display: flex; flex-direction: column; gap: 8px; flex: 1; min-width: 200px; }
    .filter-label { font-size: 13px; font-weight: 800; color: #475569; text-transform: uppercase; letter-spacing: 0.5px; }
    .filter-control {
        padding: 12px 16px; border-radius: 8px; border: 1px solid #94a3b8; background: #f8fafc;
        font-size: 15px; font-weight: 600; color: #0f172a; outline: none; transition: all 0.2s; width: 100%;
    }
    .filter-control:focus { border-color: #1e293b; background: #ffffff; box-shadow: 0 0 0 3px rgba(30,41,59,0.1); }
    
    .btn-export {
        display: inline-flex; align-items: center; justify-content: center; gap: 8px;
        padding: 12px 24px; border-radius: 8px; font-size: 15px; font-weight: 700;
        background: #ffffff; color: #1e293b; border: 2px solid #cbd5e1; text-decoration: none;
        transition: all 0.2s; height: 46px;
    }
    .btn-export:hover { background: #f8fafc; border-color: #94a3b8; }

    /* Kartu Statistik */
    .stats-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 20px; margin-bottom: 24px; }
    @media (max-width: 1024px) { .stats-grid { grid-template-columns: repeat(2, 1fr); } }
    @media (max-width: 600px) { .stats-grid { grid-template-columns: 1fr; } }
    
    .stat-box {
        background: #ffffff; border-radius: 12px; padding: 24px;
        border: 1px solid #e2e8f0; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.02);
        position: relative; overflow: hidden;
    }
    .stat-box::before { content: ''; position: absolute; top: 0; left: 0; width: 100%; height: 4px; }
    .stat-box.border-blue::before { background: #1e293b; }
    .stat-box.border-green::before { background: #334155; }
    .stat-box.border-red::before { background: #991b1b; }
    .stat-box.border-amber::before { background: #d97706; }

    .stat-label { font-size: 13px; font-weight: 800; color: #64748b; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 12px; }
    .stat-value { font-size: 32px; font-weight: 900; color: #0f172a; line-height: 1.1; margin-bottom: 8px; }
    .stat-hint { font-size: 14px; color: #64748b; font-weight: 500; }

    /* Panel Tabel Matriks */
    .matrix-card {
        background: #ffffff; border: 1px solid #cbd5e1; border-radius: 12px;
        box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05); overflow: hidden;
    }
    .matrix-header {
        padding: 20px 24px; border-bottom: 1px solid #e2e8f0; background: #f8fafc;
        display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px;
    }
    .legend-wrapper { display: flex; align-items: center; gap: 24px; font-size: 14px; font-weight: 700; color: #1e293b; flex-wrap: wrap; }
    .legend-item { display: flex; align-items: center; gap: 8px; }
    .legend-dot { width: 16px; height: 16px; border-radius: 3px; }
    
    .matrix-wrap { overflow-x: auto; }
    .matrix-table { width: 100%; border-collapse: collapse; min-width: 1000px; }
    .matrix-table th {
        padding: 12px 4px; font-size: 13px; font-weight: 800; color: #475569;
        text-align: center; background: #f1f5f9; border: 1px solid #cbd5e1; white-space: nowrap;
    }
    .matrix-table td {
        text-align: center; padding: 10px 4px; font-size: 14px; font-weight: 700;
        border: 1px solid #e2e8f0; transition: background 0.15s, transform 0.1s; cursor: pointer;
    }
    
    .matrix-table .col-room {
        text-align: left; padding-left: 16px; position: sticky; left: 0; z-index: 10;
        background: #ffffff; border-right: 2px solid #cbd5e1; min-width: 210px; cursor: default;
    }
    .matrix-table th.col-room { background: #f1f5f9; border-left: none; }
    .matrix-table td.col-room { font-size: 15px; font-weight: 800; color: #1e293b; }
    .matrix-table tbody tr:hover td.col-room { background: #f8fafc; }
    
    .matrix-table .col-bor {
        position: sticky; right: 0; z-index: 10; background: #ffffff;
        font-weight: 900; color: #0f172a; border-left: 2px solid #cbd5e1; min-width: 80px; cursor: default;
    }
    .matrix-table th.col-bor { background: #f1f5f9; border-right: none; }
    .matrix-table tbody tr:hover td.col-bor { background: #f8fafc; }

    /* Warna Status Sel */
    .matrix-table td.cell-normal { background: #1e293b; color: #ffffff; }
    .matrix-table td.cell-normal:hover { background: #0284c7; }
    
    .matrix-table td.cell-irisan { background: #991b1b; color: #ffffff; }
    .matrix-table td.cell-irisan:hover { background: #dc2626; }
    
    .matrix-table td.cell-empty { background: #e2e8f0; color: #64748b; }
    .matrix-table td.cell-empty:hover { background: #cbd5e1; color: #0f172a; }
    
    .matrix-table td.cell-future { background: #f8fafc; color: #cbd5e1; cursor: default; }
    .matrix-table td.cell-future:hover { background: #f8fafc; }

    /* Footer Total */
    .matrix-table tfoot td {
        background: #0f172a; color: #ffffff; font-weight: 800; font-size: 15px;
        border: 1px solid #334155; cursor: default;
    }
    .matrix-table tfoot td.col-room { background: #0f172a; color: #ffffff; border-left: none; }
    .matrix-table tfoot td.col-bor { background: #0f172a; color: #ffffff; border-right: none; }
    .matrix-table tfoot .cell-total { color: #cbd5e1; }
    .matrix-table tfoot .cell-total.filled { color: #ffffff; }

    /* MODAL POP-UP DETAIL SEL & DENAH BED */
    dialog#modalDetail {
        border: none; border-radius: 16px; padding: 0; max-width: 880px; width: 95%;
        box-shadow: 0 25px 50px -12px rgba(0,0,0,0.45); background: #ffffff;
        color: #0f172a; margin: auto;
    }
    dialog#modalDetail::backdrop { background: rgba(15, 23, 42, 0.65); backdrop-filter: blur(4px); }
    .md-head {
        padding: 20px 26px; background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
        color: #fff; display: flex; justify-content: space-between; align-items: center;
    }
    .md-body { padding: 24px 26px; max-height: 70vh; overflow-y: auto; }
    .md-summary {
        display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; margin-bottom: 20px;
    }
    @media (max-width: 640px) { .md-summary { grid-template-columns: 1fr; } }

    .md-sum-box {
        background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 12px 16px;
    }
    .md-sum-lbl { font-size: 11px; font-weight: 800; color: #64748b; text-transform: uppercase; }
    .md-sum-val { font-size: 18px; font-weight: 900; color: #0f172a; margin-top: 2px; }

    /* Grid Visual Nomor Kasur / Bed */
    .bed-map-grid {
        display: grid; grid-template-columns: repeat(auto-fill, minmax(115px, 1fr));
        gap: 8px; margin-bottom: 22px;
    }
    .bed-slot {
        border-radius: 8px; padding: 9px 10px; font-size: 11.5px; border: 1px solid #e2e8f0;
        display: flex; flex-direction: column; gap: 3px;
    }
    .bed-slot.terisi {
        background: #eff6ff; border-color: #93c5fd; color: #1e3a8a;
    }
    .bed-slot.irisan {
        background: #fef2f2; border-color: #fca5a5; color: #991b1b;
    }
    .bed-slot.kosong {
        background: #f8fafc; border-color: #e2e8f0; color: #64748b;
    }
    .bed-slot-num { font-weight: 900; font-family: monospace; font-size: 12px; }
    .bed-slot-st  { font-size: 10.5px; font-weight: 700; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

    .md-table { width: 100%; border-collapse: collapse; font-size: 13px; }
    .md-table th {
        background: #f1f5f9; color: #475569; font-weight: 800; font-size: 11.5px;
        text-transform: uppercase; padding: 10px 12px; text-align: left; border-bottom: 2px solid #cbd5e1;
        white-space: nowrap;
    }
    .md-table td { padding: 11px 12px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
    .md-table tr:hover { background: #f8fafc; }

    .md-foot {
        padding: 16px 26px; border-top: 1px solid #e2e8f0; background: #f8fafc;
        display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap;
    }
    .btn-md-primary {
        background: #0284c7; color: #fff; padding: 10px 18px; border-radius: 8px;
        font-size: 13.5px; font-weight: 700; text-decoration: none; border: none; cursor: pointer;
    }
    .btn-md-primary:hover { background: #0369a1; }
    .btn-md-close {
        background: #fff; color: #1e293b; padding: 10px 18px; border-radius: 8px;
        font-size: 13.5px; font-weight: 700; border: 1.5px solid #cbd5e1; cursor: pointer;
    }
    .dummy-tag {
        display: inline-block; background: #fef3c7; color: #92400e; border: 1px solid #fde68a;
        padding: 2px 8px; border-radius: 99px; font-size: 10.5px; font-weight: 700; margin-left: 6px;
    }
</style>

<div class="page-wrap">

    <?php if (!$fktp): ?>
        <div style="background:#fffbeb; color:#b45309; padding:24px; border-radius:12px; border:1px solid #fde68a; font-weight:600; font-size:16px;">Tidak ada FKTP yang dapat ditampilkan.</div>
    <?php elseif (!$ruangan): ?>
        <div style="background:#fffbeb; color:#b45309; padding:24px; border-radius:12px; border:1px solid #fde68a; font-weight:600; font-size:16px;"><?= e($fktp['nama_fktp']) ?> belum memiliki data ruangan.</div>
    <?php else: ?>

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
            <div class="filter-control" style="background:#f1f5f9; border-color:#e2e8f0;"><?= e($fktp['nama_fktp']) ?></div>
        </div>
        <?php endif; ?>
        
        <div class="filter-group" style="flex: 1;">
            <label class="filter-label" for="bulan">Bulan</label>
            <select class="filter-control" id="bulan" name="bulan" data-autosubmit>
                <?php for ($m = 1; $m <= 12; $m++): ?>
                    <option value="<?= $m ?>" <?= $m === $bulan ? 'selected' : '' ?>><?= e(namaBulan($m)) ?></option>
                <?php endfor; ?>
            </select>
        </div>
        
        <div class="filter-group" style="flex: 1;">
            <label class="filter-label" for="tahun">Tahun</label>
            <select class="filter-control" id="tahun" name="tahun" data-autosubmit>
                <?php for ($y = $tahunMax; $y >= $tahunMin; $y--): ?>
                    <option value="<?= $y ?>" <?= $y === $tahun ? 'selected' : '' ?>><?= $y ?></option>
                <?php endfor; ?>
            </select>
        </div>
        
        <div>
            <a class="btn-export" href="?<?= e(http_build_query(['fktp_id' => $fktpId, 'bulan' => $bulan, 'tahun' => $tahun, 'export' => 1])) ?>">
                Ekspor Excel
            </a>
        </div>
    </form>

    <!-- Kartu Statistik -->
    <div class="stats-grid">
        <div class="stat-box border-blue">
            <div class="stat-label">FKTP</div>
            <div class="stat-value" style="font-size:22px; line-height:1.3;"><?= e($fktp['nama_fktp']) ?></div>
            <div class="stat-hint"><?= e($fktp['wilayah']) ?> &middot; <?= e(namaBulan($bulan)) ?> <?= $tahun ?></div>
        </div>
        
        <div class="stat-box border-green">
            <div class="stat-label">BOR Bulanan</div>
            <div class="stat-value" style="color:#1e293b;"><?= fmtAngka($borBulanan, 1) ?>%</div>
            <div class="stat-hint"><?= fmtAngka($pasienHari) ?> pasien-hari / <?= fmtAngka($bedHari) ?> bed-hari</div>
        </div>
        
        <div class="stat-box border-red">
            <div class="stat-label">Sel Irisan</div>
            <div class="stat-value" style="color:#991b1b;"><?= fmtAngka($selIrisan) ?></div>
            <div class="stat-hint">over kapasitas / bentrok bed</div>
        </div>
        
        <div class="stat-box border-amber">
            <div class="stat-label">Sel Tanpa Data</div>
            <div class="stat-value" style="color:#d97706;"><?= fmtAngka($selKosong) ?></div>
            <div class="stat-hint">belum diinput s.d. hari ini</div>
        </div>
    </div>

    <!-- Panel Tabel Matriks -->
    <section class="matrix-card">
        <div class="matrix-header">
            <div class="legend-wrapper">
                <div class="legend-item"><span class="legend-dot" style="background:#1e293b;"></span> Normal</div>
                <div class="legend-item"><span class="legend-dot" style="background:#991b1b;"></span> Irisan</div>
                <div class="legend-item"><span class="legend-dot" style="background:#e2e8f0; border:1px solid #cbd5e1;"></span> Belum ada data</div>
            </div>
            <div style="font-size:14px; font-weight:700; color:#0284c7;">Klik sel tanggal untuk melihat nomor bed &amp; detail pasien</div>
        </div>

        <div class="matrix-wrap">
            <table class="matrix-table">
                <thead>
                    <tr>
                        <th class="col-room">Ruangan (bed)</th>
                        <?php for ($d = 1; $d <= $jumlahHari; $d++): ?><th><?= $d ?></th><?php endfor; ?>
                        <th class="col-bor">BOR</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($ruangan as $r): 
                    $rid = (int)$r['id']; 
                    $kap = (int)$r['kapasitas_bed'];
                ?>
                    <tr>
                        <td class="col-room"><?= e($r['nama_ruangan']) ?> <span style="color:#64748b; font-weight:600; font-size:13px;">(<?= $kap ?>)</span></td>
                        
                        <?php for ($d = 1; $d <= $jumlahHari; $d++):
                            $tglIso   = sprintf('%04d-%02d-%02d', $tahun, $bulan, $d);
                            $tglLabel = formatTanggalIndo($tglIso);
                            $isFuture = ($tglIso > $today);
                            $hasData  = isset($sel[$rid][$d]);
                            $isBentrokBed = !empty($bentrokBedPerSel[$rid][$d]);

                            if ($isFuture):
                                $val    = '—';
                                $class  = 'cell-future';
                                $status = 'future';
                                $irisan = false;
                            elseif ($hasData):
                                $c = $sel[$rid][$d];
                                $val = $c['p'];
                                $irisan = ($c['status'] === 'irisan' || $val > $kap || $isBentrokBed);
                                $class  = $irisan ? 'cell-irisan' : 'cell-normal';
                                $status = $irisan ? 'irisan' : 'normal';
                            else:
                                $val    = '—';
                                $class  = 'cell-empty';
                                $status = 'empty';
                                $irisan = false;
                            endif;
                        ?>
                            <td class="<?= $class ?>" tabindex="0" role="button"
                                onclick="bukaDetailSel(this)"
                                data-rid="<?= $rid ?>"
                                data-day="<?= $d ?>"
                                data-tgliso="<?= e($tglIso) ?>"
                                data-room="<?= e($r['nama_ruangan']) ?>"
                                data-tgl="<?= e($tglLabel) ?>"
                                data-pasien="<?= $hasData ? (int)$sel[$rid][$d]['p'] : 0 ?>"
                                data-hasdata="<?= $hasData ? 1 : 0 ?>"
                                data-kap="<?= $kap ?>"
                                data-status="<?= $status ?>"
                                data-bentrok="<?= $isBentrokBed ? 1 : 0 ?>"
                                <?php if ($bolehUbah && !$isFuture): ?>data-edit="input-okupansi.php?<?= e(http_build_query(['fktp_id' => $fktpId, 'tanggal' => $tglIso])) ?>"<?php endif; ?>
                                title="Klik untuk detail bed &amp; pasien · <?= e($r['nama_ruangan'] . ' · ' . $tglLabel) ?>">
                                <?= $val ?>
                            </td>
                        <?php endfor; ?>
                        
                        <td class="col-bor"><?= $borRuangan[$rid] === null ? '—' : fmtAngka($borRuangan[$rid], 1) . '%' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <td class="col-room">Total Pasien</td>
                        <?php for ($d = 1; $d <= $jumlahHari; $d++): ?>
                            <td class="cell-total <?= $adaDataHarian[$d] ? 'filled' : '' ?>">
                                <?= $adaDataHarian[$d] ? (int)$totalHarian[$d] : '—' ?>
                            </td>
                        <?php endfor; ?>
                        <td class="col-bor"><?= fmtAngka($borBulanan, 1) ?>%</td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </section>

    <!-- Pop-up Detail Sel: Denah Nomor Kasur & Daftar Pasien -->
    <dialog id="modalDetail">
        <div class="md-head">
            <div>
                <h3 id="mdJudul" style="margin:0; font-size:17px; font-weight:800;">Detail Okupansi &amp; Nomor Bed</h3>
                <div id="mdSubJudul" style="font-size:12.5px; color:#94a3b8; margin-top:3px;"></div>
            </div>
            <button type="button" onclick="document.getElementById('modalDetail').close()" style="background:none; border:none; font-size:22px; color:#cbd5e1; cursor:pointer;">&times;</button>
        </div>
        <div class="md-body" id="mdIsi"></div>
        <div class="md-foot" id="mdAksi"></div>
    </dialog>

    <?php endif; ?>
</div>

<script>
const pasienMatriksData = <?= json_encode($pasienPerSel, JSON_UNESCAPED_UNICODE) ?>;
const namaBulanList = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

function escHtml(str) {
    return String(str ?? '').replace(/[&<>"']/g, m => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    })[m]);
}

function fmtTglIndoSingkat(isoDate) {
    if (!isoDate) return 'Masih Dirawat';
    const p = isoDate.split('-');
    if (p.length !== 3) return isoDate;
    const bln = namaBulanList[parseInt(p[1], 10)] || p[1];
    return `${parseInt(p[2], 10)} ${bln.slice(0, 3)} ${p[0]}`;
}

function geserHariIso(isoDate, deltaHari) {
    const dt = new Date(isoDate + 'T00:00:00');
    dt.setDate(dt.getDate() + deltaHari);
    const y = dt.getFullYear();
    const m = String(dt.getMonth() + 1).padStart(2, '0');
    const d = String(dt.getDate()).padStart(2, '0');
    return `${y}-${m}-${d}`;
}

/**
 * Generator data dummy konsisten berdasarkan tanggal & jumlah pasien
 * apabila data tanggal tersebut baru berupa angka rekap (belum diinput detail pasiennya).
 */
function buatDummyPasien(jumlah, kapasitas, tglIso, rid) {
    const bankNama = [
        'Ny. Siti Aminah', 'Tn. Ahmad Fauzi', 'An. Muhammad Rizki', 'Ny. Ratna Sari',
        'Tn. Dedi Kurniawan', 'Ny. Yulianti', 'Tn. Hendra Gunawan', 'An. Alya Putri',
        'Ny. Nani Suryani', 'Tn. Usep Saepudin', 'Ny. Euis Kartika', 'Tn. Asep Sunandar',
        'Ny. Imas Masitoh', 'Tn. Cecep Supriatna', 'An. Rafi Pratama', 'Ny. Tati Rohayati'
    ];
    const bankPenyakit = [
        'Demam Berdarah Dengue (A91)',
        'Demam Tifoid / Typhus (A01.0)',
        'Gastroenteritis Akut / Diare (A09)',
        'Observasi Febris Hari ke-3 (R50.9)',
        'Pneumonia Ringan (J18.9)',
        'Hipertensi Urgensi (I10)',
        'Dispepsia Akut (K30)',
        'Infeksi Saluran Kemih (N39.0)',
        'Asma Bronkial Eksaserbasi (J45)',
        'Vertigo Perifer (H81.3)'
    ];
    const bankKet = [
        'Rawat inap reguler BPJS PBI',
        'Rujukan UGD Puskesmas',
        'Observasi cairan & tanda vital',
        'Rawat inap BPJS Non-PBI',
        'Kondisi membaik, rencana pulang besok',
        'Terapi antibiotik intravena'
    ];

    const seedBase = parseInt(tglIso.replace(/-/g, ''), 10) + (parseInt(rid, 10) * 17);
    const list = [];

    for (let i = 0; i < jumlah; i++) {
        const idxNama = (seedBase + i * 3) % bankNama.length;
        const idxPeny = (seedBase + i * 5) % bankPenyakit.length;
        const idxKet  = (seedBase + i * 2) % bankKet.length;

        // Jika jumlah > kapasitas, pasien berlebih masuk ke bed yang sama (irisan) atau Extra Bed
        let noBed = '';
        if (i < kapasitas) {
            noBed = 'Bed ' + String(i + 1).padStart(2, '0');
        } else {
            const bedBentrok = ((i - kapasitas) % kapasitas) + 1;
            noBed = 'Bed ' + String(bedBentrok).padStart(2, '0');
        }

        const lamaSebelum = (i % 3); // masuk 0, 1, atau 2 hari sebelum tanggal ini
        const tglMasukIso = geserHariIso(tglIso, -lamaSebelum);
        const sudahPulang = (i % 4 === 3); // sebagian status rencana/sudah pulang
        const tglKeluarIso = sudahPulang ? geserHariIso(tglIso, 1) : null;

        const noBpjs = '000' + String(1420000000 + ((seedBase + i * 7919) % 850000000));

        list.push({
            bed: noBed,
            nama: bankNama[idxNama],
            no_bpjs: noBpjs,
            penyakit: bankPenyakit[idxPeny],
            masuk: fmtTglIndoSingkat(tglMasukIso),
            keluar: tglKeluarIso ? fmtTglIndoSingkat(tglKeluarIso) : 'Masih Dirawat',
            status: sudahPulang ? 'rencana_pulang' : 'dirawat',
            ket: bankKet[idxKet],
            is_dummy: true
        });
    }
    return list;
}

function bukaDetailSel(td) {
    const status = td.getAttribute('data-status');
    if (status === 'future') return;

    const rid      = td.getAttribute('data-rid');
    const day      = td.getAttribute('data-day');
    const tglIso   = td.getAttribute('data-tgliso');
    const room     = td.getAttribute('data-room');
    const tgl      = td.getAttribute('data-tgl');
    const pasien   = parseInt(td.getAttribute('data-pasien') || '0');
    const hasData  = td.getAttribute('data-hasdata') === '1';
    const kap      = parseInt(td.getAttribute('data-kap') || '0');
    const bentrok  = td.getAttribute('data-bentrok') === '1';
    const editUrl  = td.getAttribute('data-edit');

    // Ambil data asli dari DB; jika kosong tapi angka pasien > 0, gunakan dummy otomatis
    let daftarPasien = (pasienMatriksData[rid] && pasienMatriksData[rid][day]) ? pasienMatriksData[rid][day] : [];
    let pakaiDummy = false;
    if (daftarPasien.length === 0 && hasData && pasien > 0) {
        daftarPasien = buatDummyPasien(pasien, kap, tglIso, rid);
        pakaiDummy = true;
    }

    document.getElementById('mdJudul').textContent = `${room} — ${tgl}`;
    document.getElementById('mdSubJudul').innerHTML = `Pemetaan Keterisian Nomor Kasur (Bed) &amp; Rincian Pasien Rawat Inap` +
        (pakaiDummy ? `<span class="dummy-tag">Simulasi Data Pasien</span>` : '');

    let statusText = '<span style="color:#64748b;">Belum Diinput</span>';
    if (status === 'irisan') {
        statusText = bentrok
            ? '<span style="color:#dc2626;">IRISAN (Bentrok No. Kasur)</span>'
            : '<span style="color:#dc2626;">IRISAN (Over Kapasitas)</span>';
    } else if (hasData) {
        statusText = '<span style="color:#059669;">Normal</span>';
    }

    // Petakan status tiap nomor kasur (Bed 01 s/d kapasitas)
    const bedMap = {};
    daftarPasien.forEach(p => {
        if (!bedMap[p.bed]) bedMap[p.bed] = [];
        bedMap[p.bed].push(p);
    });

    const nomorTerisiList = Object.keys(bedMap);
    const ringkasanBedText = nomorTerisiList.length > 0
        ? nomorTerisiList.join(', ')
        : 'Semua kasur kosong';

    let html = `
        <div class="md-summary">
            <div class="md-sum-box">
                <div class="md-sum-lbl">Okupansi Kasur</div>
                <div class="md-sum-val">${hasData ? pasien : 0} / ${kap} Bed</div>
            </div>
            <div class="md-sum-box">
                <div class="md-sum-lbl">Status Ruangan</div>
                <div class="md-sum-val" style="font-size:15px;">${statusText}</div>
            </div>
            <div class="md-sum-box">
                <div class="md-sum-lbl">Kasur Tersedia</div>
                <div class="md-sum-val" style="color:#0284c7;">${Math.max(0, kap - nomorTerisiList.length)} Bed Kosong</div>
            </div>
        </div>

        <div style="margin-bottom: 18px;">
            <div style="font-size:12px; font-weight:800; color:#475569; margin-bottom:8px; text-transform:uppercase; display:flex; justify-content:space-between; flex-wrap:wrap; gap:6px;">
                <span>Denah Status Nomor Kasur (Bed 01 – Bed ${String(kap).padStart(2, '0')})</span>
                <span style="color:#0284c7; font-weight:700;">Terisi: ${escHtml(ringkasanBedText)}</span>
            </div>
            <div class="bed-map-grid">
    `;

    for (let b = 1; b <= kap; b++) {
        const labelBed = 'Bed ' + String(b).padStart(2, '0');
        const penghuni = bedMap[labelBed] || [];
        if (penghuni.length > 1) {
            html += `
                <div class="bed-slot irisan" title="${escHtml(penghuni.map(x => x.nama).join(' & '))}">
                    <div class="bed-slot-num">${labelBed} &bull; IRISAN</div>
                    <div class="bed-slot-st">${penghuni.length} Pasien (${escHtml(penghuni[0].nama)})</div>
                </div>
            `;
        } else if (penghuni.length === 1) {
            html += `
                <div class="bed-slot terisi" title="${escHtml(penghuni[0].nama)} - ${escHtml(penghuni[0].penyakit)}">
                    <div class="bed-slot-num">${labelBed} &bull; TERISI</div>
                    <div class="bed-slot-st">${escHtml(penghuni[0].nama)}</div>
                </div>
            `;
        } else {
            html += `
                <div class="bed-slot kosong">
                    <div class="bed-slot-num">${labelBed}</div>
                    <div class="bed-slot-st">Kosong</div>
                </div>
            `;
        }
    }

    // Jika ada Extra Bed (Titipan)
    if (bedMap['Extra Bed (Titipan)']) {
        const ex = bedMap['Extra Bed (Titipan)'];
        html += `
            <div class="bed-slot irisan">
                <div class="bed-slot-num">EXTRA BED</div>
                <div class="bed-slot-st">${ex.length} Pasien Titipan</div>
            </div>
        `;
    }

    html += `</div></div>`;

    if (daftarPasien.length > 0) {
        html += `
            <div style="font-size:12.5px; font-weight:800; color:#1e293b; margin-bottom:10px; text-transform:uppercase;">
                Rincian Pasien Rawat Inap (${daftarPasien.length} Pasien)
            </div>
            <div style="overflow-x:auto; border:1px solid #e2e8f0; border-radius:10px;">
                <table class="md-table">
                    <thead>
                        <tr>
                            <th>No. Kasur</th>
                            <th>Nama Pasien &amp; No. BPJS</th>
                            <th>Diagnosa / Penyakit</th>
                            <th>Tgl Masuk</th>
                            <th>Tgl Keluar</th>
                            <th>Keterangan</th>
                        </tr>
                    </thead>
                    <tbody>
        `;
        daftarPasien.forEach(p => {
            const isDouble = ((bedMap[p.bed] || []).length > 1) || p.bed === 'Extra Bed (Titipan)';
            const bedBadgeStyle = isDouble
                ? 'background:#fef2f2; color:#dc2626; border:1px solid #fecaca;'
                : 'background:#eff6ff; color:#1d4ed8; border:1px solid #bfdbfe;';
            html += `
                <tr>
                    <td><span style="display:inline-block; padding:4px 9px; border-radius:6px; font-weight:800; font-size:11.5px; white-space:nowrap; ${bedBadgeStyle}">${escHtml(p.bed)}</span></td>
                    <td>
                        <div style="font-weight:800; color:#0f172a;">${escHtml(p.nama)}</div>
                        <div style="font-size:11.5px; color:#64748b; font-family:monospace;">${escHtml(p.no_bpjs)}</div>
                    </td>
                    <td style="font-weight:700; color:#1e293b;">${escHtml(p.penyakit)}</td>
                    <td style="white-space:nowrap; font-weight:600; color:#0f172a;">${escHtml(p.masuk)}</td>
                    <td style="white-space:nowrap; font-weight:600; color:${p.keluar === 'Masih Dirawat' ? '#0284c7' : '#475569'};">${escHtml(p.keluar)}</td>
                    <td style="color:#475569; font-size:12.5px;">${escHtml(p.ket || '—')}</td>
                </tr>
            `;
        });
        html += `</tbody></table></div>`;
    } else {
        html += `
            <div style="background:#f8fafc; border:1px dashed #cbd5e1; border-radius:10px; padding:24px; text-align:center; color:#64748b; font-size:13.5px;">
                Seluruh kasur pada tanggal <strong>${escHtml(tgl)}</strong> dalam keadaan kosong atau belum diinput.
            </div>
        `;
    }

    document.getElementById('mdIsi').innerHTML = html;

    let footHtml = `<button type="button" class="btn-md-close" onclick="document.getElementById('modalDetail').close()">Tutup</button>`;
    if (editUrl) {
        footHtml += `<a href="${escHtml(editUrl)}" class="btn-md-primary">+ Input / Edit Data Pasien Tanggal Ini</a>`;
    }
    document.getElementById('mdAksi').innerHTML = footHtml;

    document.getElementById('modalDetail').showModal();
}

const modalDetEl = document.getElementById('modalDetail');
if (modalDetEl) {
    modalDetEl.addEventListener('click', function(e) {
        if (e.target === this) this.close();
    });
}
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>