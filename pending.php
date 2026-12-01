<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

// Hanya BPJS yang mengurus pending klaim/irisan lintas faskes
requireRole(['admin_bpjs', 'verifikator_bpjs']);
$pdo = getConnection();

$opsiFktp = getFktpOptions($pdo);
$opsiIds  = array_map('intval', array_column($opsiFktp, 'id'));
$src = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;

/* Periode: default = bulan data terakhir yang ada irisan (atau bulan data terakhir) */
$bulan = inputInt($src, 'bulan', 0, 0, 12);
$tahun = inputInt($src, 'tahun', 0, 0, 2100);
if ($bulan < 1 || $tahun < 2000) {
    $tgl = $pdo->query("SELECT COALESCE((SELECT MAX(tanggal) FROM okupansi_harian WHERE status='irisan'), (SELECT MAX(tanggal) FROM okupansi_harian))")->fetchColumn();
    $ref = $tgl ? strtotime($tgl) : time();
    $bulan = (int)date('n', $ref);
    $tahun = (int)date('Y', $ref);
}
$awal  = sprintf('%04d-%02d-01', $tahun, $bulan);
$akhir = date('Y-m-t', strtotime($awal));

/* FKTP: default = FKTP dengan irisan terbanyak pada periode */
$fktpId = inputInt($src, 'fktp_id', 0, 0, PHP_INT_MAX);
if (!in_array($fktpId, $opsiIds, true)) {
    $st = $pdo->prepare("SELECT r.fktp_id FROM okupansi_harian o JOIN ruangan r ON r.id = o.ruangan_id
                          WHERE o.status = 'irisan' AND o.tanggal BETWEEN ? AND ?
                          GROUP BY r.fktp_id ORDER BY COUNT(*) DESC LIMIT 1");
    $st->execute([$awal, $akhir]);
    $fktpId = (int)$st->fetchColumn();
    if (!in_array($fktpId, $opsiIds, true)) $fktpId = $opsiIds[0] ?? 0;
}
$kembali = 'pending.php?' . http_build_query(['fktp_id' => $fktpId, 'bulan' => $bulan, 'tahun' => $tahun]);

$namaFktp = '';
foreach ($opsiFktp as $o) if ((int)$o['id'] === $fktpId) $namaFktp = $o['nama_fktp'];

/* ---------------- Aksi POST ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrfVerify();
    $aksi = (string)($_POST['aksi'] ?? '');
    $uid  = (int)$_SESSION['user_id'];

    try {
        if ($aksi === 'hitung_ulang' && $fktpId > 0) {
            $st = $pdo->prepare('SELECT COUNT(*) FROM okupansi_harian o JOIN ruangan r ON r.id = o.ruangan_id WHERE r.fktp_id = ?');
            $st->execute([$fktpId]);
            $total = (int)$st->fetchColumn();
            $n = hitungUlangOkupansi($pdo, $fktpId);
            logAktivitas($pdo, $uid, 'Hitung ulang okupansi', 'okupansi_harian', "{$namaFktp} | {$total} baris diperiksa, {$n} diperbarui");
            if ($n > 0) {
                setFlash('success', "Perhitungan ulang selesai: {$n} baris diperbarui.");
            } else {
                setFlash('info', "Perhitungan ulang selesai: tidak ada yang perlu diubah.");
            }

        } elseif ($aksi === 'hapus_satu') {
            $st = $pdo->prepare("DELETE o FROM okupansi_harian o JOIN ruangan r ON r.id = o.ruangan_id
                                  WHERE o.id = ? AND o.status = 'irisan' AND r.fktp_id = ?");
            $st->execute([(int)($_POST['id'] ?? 0), $fktpId]);
            logAktivitas($pdo, $uid, 'Hapus data irisan', 'okupansi_harian', "{$namaFktp} | {$st->rowCount()} baris");
            setFlash('success', 'Data irisan berhasil dihapus.');

        } elseif ($aksi === 'hapus_terpilih') {
            $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])))));
            if (!$ids) {
                setFlash('warning', 'Belum ada baris yang dipilih.');
            } else {
                $in = implode(',', array_fill(0, count($ids), '?'));
                $st = $pdo->prepare("DELETE o FROM okupansi_harian o JOIN ruangan r ON r.id = o.ruangan_id
                                      WHERE o.id IN ($in) AND o.status = 'irisan' AND r.fktp_id = ?");
                $st->execute(array_merge($ids, [$fktpId]));
                logAktivitas($pdo, $uid, 'Hapus massal data irisan', 'okupansi_harian', "{$namaFktp} | {$st->rowCount()} baris");
                setFlash('success', $st->rowCount() . ' data terpilih berhasil dihapus.');
            }

        } elseif ($aksi === 'hapus_ruangan') {
            $st = $pdo->prepare("DELETE o FROM okupansi_harian o JOIN ruangan r ON r.id = o.ruangan_id
                                  WHERE o.ruangan_id = ? AND r.fktp_id = ? AND o.tanggal BETWEEN ? AND ? AND o.status = 'irisan'");
            $st->execute([(int)($_POST['ruangan_id'] ?? 0), $fktpId, $awal, $akhir]);
            logAktivitas($pdo, $uid, 'Hapus irisan per ruangan', 'okupansi_harian', "{$namaFktp} | {$st->rowCount()} baris");
            setFlash('success', $st->rowCount() . ' data irisan pada ruangan tersebut telah dihapus.');
        }
    } catch (Throwable $e) {
        error_log('PUSPITA pending: ' . $e->getMessage());
        setFlash('danger', 'Operasi gagal dijalankan.');
    }
    header('Location: ' . $kembali);
    exit;
}

/* ---------------- Data ---------------- */
$irisanList = [];
$totalIrisanHari = 0;
$totalKelebihan  = 0;
if ($fktpId > 0) {
    $st = $pdo->prepare("SELECT o.id, o.ruangan_id, o.tanggal, o.jumlah_pasien, o.irisan, r.nama_ruangan, r.kapasitas_bed
                           FROM okupansi_harian o JOIN ruangan r ON r.id = o.ruangan_id
                          WHERE r.fktp_id = ? AND o.tanggal BETWEEN ? AND ? AND o.status = 'irisan'
                          ORDER BY r.nama_ruangan, o.tanggal");
    $st->execute([$fktpId, $awal, $akhir]);
    foreach ($st->fetchAll() as $row) {
        $irisanList[$row['ruangan_id']]['nama'] = $row['nama_ruangan'];
        $irisanList[$row['ruangan_id']]['kapasitas'] = $row['kapasitas_bed'];
        $irisanList[$row['ruangan_id']]['data'][] = $row;
        $totalIrisanHari++;
        $totalKelebihan += (int)$row['irisan'];
    }
}

/* Ringkasan lintas FKTP pada periode (peta cepat) - mengikuti filter wilayah / role */
[$scPeta, $spPeta] = fktpScope('f');
$st = $pdo->prepare("SELECT f.id, f.nama_fktp, f.wilayah, COUNT(*) AS hari, COUNT(DISTINCT r.id) AS ruang
                       FROM okupansi_harian o JOIN ruangan r ON r.id = o.ruangan_id JOIN fktp f ON f.id = r.fktp_id
                      WHERE o.status = 'irisan' AND o.tanggal BETWEEN ? AND ? {$scPeta}
                      GROUP BY f.id, f.nama_fktp, f.wilayah ORDER BY hari DESC, f.nama_fktp LIMIT 12");
$st->execute(array_merge([$awal, $akhir], $spPeta));
$peta = $st->fetchAll();

$tahunMin = min($tahun, (int)date('Y') - 3);
$tahunMax = max($tahun, (int)date('Y'));

$pageTitle = 'Pending / Irisan';
include __DIR__ . '/includes/header.php';
?>

<style>
    /* ==========================================
       CSS MODERN ENTERPRISE PENDING / IRISAN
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
    
    .btn-primary-modern {
        display: inline-flex; align-items: center; justify-content: center; gap: 8px;
        padding: 12px 24px; border-radius: 8px; font-size: 15px; font-weight: 700;
        background: #1e293b; color: #ffffff; border: none; cursor: pointer;
        transition: all 0.2s; height: 46px; box-shadow: 0 4px 12px rgba(30,41,59,0.2);
    }
    .btn-primary-modern:hover { background: #0f172a; transform: translateY(-1px); }

    /* Kartu Statistik (Warna Tegas) */
    .stats-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 20px; margin-bottom: 24px; }
    @media (max-width: 900px) { .stats-grid { grid-template-columns: 1fr; } }
    
    .stat-box {
        background: #ffffff; border-radius: 12px; padding: 24px;
        border: 1px solid #e2e8f0; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.02);
        position: relative; overflow: hidden; display: flex; flex-direction: column; justify-content: center;
    }
    .stat-box.border-red { border-left: 6px solid #ef4444; }
    .stat-box.border-blue { border-left: 6px solid #0ea5e9; }
    .stat-box.border-amber { border-left: 6px solid #f59e0b; }

    .stat-label { font-size: 13px; font-weight: 800; color: #64748b; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 12px; }
    .stat-value { font-size: 42px; font-weight: 900; color: #0f172a; line-height: 1; margin-bottom: 8px; }
    .stat-value.c-red { color: #dc2626; }
    .stat-value.c-amber { color: #d97706; }
    .stat-hint { font-size: 14px; color: #64748b; font-weight: 600; }

    /* Panel FKTP Chips */
    .panel-card {
        background: #ffffff; border: 1px solid #cbd5e1; border-radius: 12px;
        box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05); margin-bottom: 24px; overflow: hidden;
    }
    .panel-header {
        padding: 20px 24px; border-bottom: 1px solid #e2e8f0; background: #f8fafc;
        font-size: 16px; font-weight: 800; color: #0f172a;
    }
    .chips-wrap { padding: 20px 24px; display: flex; flex-wrap: wrap; gap: 12px; }
    .chip-item {
        display: inline-flex; align-items: center; gap: 8px; padding: 10px 16px;
        background: #ffffff; border: 2px solid #cbd5e1; border-radius: 8px;
        font-size: 14px; font-weight: 700; color: #334155; text-decoration: none;
        transition: all 0.2s;
    }
    .chip-item:hover { background: #f8fafc; border-color: #94a3b8; }
    .chip-item.active { background: #1e293b; border-color: #1e293b; color: #ffffff; box-shadow: 0 4px 12px rgba(30,41,59,0.2); }
    .chip-badge {
        background: #ef4444; color: #ffffff; padding: 4px 10px; border-radius: 12px;
        font-size: 13px; font-weight: 800;
    }
    .chip-item.active .chip-badge { background: #ffffff; color: #dc2626; }

    /* Panel Ruangan (List) */
    .room-card {
        background: #ffffff; border: 1px solid #cbd5e1; border-radius: 12px;
        box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05); margin-bottom: 24px; overflow: hidden;
    }
    .room-header {
        padding: 24px; background: #991b1b; color: #ffffff;
        display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px;
    }
    .room-title { font-size: 22px; font-weight: 800; color: #ffffff; margin: 0 0 6px 0; }
    .room-sub { font-size: 14px; font-weight: 600; color: #fca5a5; }
    
    /* Tombol Aksi Hapus */
    .btn-hapus-massal {
        background: #ffffff; color: #991b1b; border: none; padding: 10px 20px;
        border-radius: 8px; font-size: 14px; font-weight: 800; cursor: pointer;
        transition: all 0.2s; box-shadow: 0 2px 4px rgba(0,0,0,0.1);
    }
    .btn-hapus-massal:hover:not(:disabled) { background: #fee2e2; transform: translateY(-1px); }
    .btn-hapus-massal:disabled { opacity: 0.5; cursor: not-allowed; }
    
    .btn-outline-modern {
        background: transparent; color: #ffffff; border: 2px solid #fca5a5;
        padding: 10px 20px; border-radius: 8px; font-size: 14px; font-weight: 700;
        cursor: pointer; transition: all 0.2s;
    }
    .btn-outline-modern:hover { background: rgba(255,255,255,0.1); border-color: #ffffff; }

    /* Tabel (Kontras Tinggi) */
    .table-modern { width: 100%; border-collapse: collapse; }
    .table-modern th {
        padding: 16px 24px; font-size: 13px; font-weight: 800; color: #475569;
        text-transform: uppercase; border-bottom: 2px solid #e2e8f0; background: #f8fafc;
    }
    .table-modern td { padding: 16px 24px; font-size: 15px; color: #334155; border-bottom: 1px solid #e2e8f0; vertical-align: middle; }
    .table-modern tr:hover td { background: #fef2f2; }
    
    /* Badge Angka */
    .badge-angka {
        display: inline-block; padding: 6px 14px; border-radius: 6px; font-weight: 800; font-size: 15px;
    }
    .badge-angka.merah { background: #fee2e2; color: #b91c1c; border: 1px solid #fecaca; }
    .badge-angka.orange { background: #ffedd5; color: #c2410c; border: 1px solid #fed7aa; }

    /* Tombol Hapus Baris */
    .btn-hapus-row {
        background: #ffffff; color: #dc2626; border: 1px solid #fca5a5;
        padding: 6px 12px; border-radius: 6px; font-size: 13px; font-weight: 700;
        cursor: pointer; transition: all 0.2s;
    }
    .btn-hapus-row:hover { background: #dc2626; color: #ffffff; }

    /* Checkbox Custom */
    .cb-modern { width: 18px; height: 18px; accent-color: #dc2626; cursor: pointer; }
</style>

<div class="page-wrap">

    <!-- Filter -->
    <form method="get" class="filter-card">
        <div class="filter-group" style="flex: 2;">
            <label class="filter-label" for="fktp_id">Pilih FKTP</label>
            <select class="filter-control" id="fktp_id" name="fktp_id" data-autosubmit>
                <?php foreach ($opsiFktp as $o): ?>
                    <option value="<?= (int)$o['id'] ?>" <?= $fktpId === (int)$o['id'] ? 'selected' : '' ?>><?= e($o['nama_fktp']) ?> &mdash; <?= e($o['wilayah']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        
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
        
        <?php if ($fktpId > 0): ?>
        <div>
            <button type="submit" form="formHitung" class="btn-primary-modern">Hitung Ulang Okupansi</button>
        </div>
        <?php endif; ?>
    </form>
    
    <form method="post" id="formHitung" data-confirm="Hitung ulang status & irisan seluruh data FKTP ini berdasarkan kapasitas bed saat ini?">
        <?= csrfField() ?>
        <input type="hidden" name="aksi" value="hitung_ulang">
        <input type="hidden" name="fktp_id" value="<?= $fktpId ?>">
        <input type="hidden" name="bulan" value="<?= $bulan ?>"><input type="hidden" name="tahun" value="<?= $tahun ?>">
    </form>

    <!-- Kartu Statistik -->
    <div class="stats-grid">
        <div class="stat-box border-red">
            <div class="stat-label">Total Hari Irisan</div>
            <div class="stat-value c-red"><?= $totalIrisanHari ?></div>
            <div class="stat-hint"><?= e($namaFktp) ?> &middot; <?= e(namaBulan($bulan)) ?> <?= $tahun ?></div>
        </div>
        
        <div class="stat-box border-blue">
            <div class="stat-label">Ruangan Terdampak</div>
            <div class="stat-value"><?= count($irisanList) ?></div>
            <div class="stat-hint">Ruangan yang melebihi kapasitas</div>
        </div>
        
        <div class="stat-box border-amber">
            <div class="stat-label">Total Kelebihan Pasien</div>
            <div class="stat-value c-amber"><?= $totalKelebihan ?></div>
            <div class="stat-hint">Akumulasi pasien di atas kapasitas</div>
        </div>
    </div>

    <!-- Daftar FKTP Terdampak -->
    <?php if ($peta): ?>
    <section class="panel-card">
        <div class="panel-header">FKTP dengan irisan &mdash; <?= e(namaBulan($bulan)) ?> <?= $tahun ?></div>
        <div class="chips-wrap">
            <?php foreach ($peta as $p): ?>
                <a class="chip-item <?= (int)$p['id'] === $fktpId ? 'active' : '' ?>" href="pending.php?<?= e(http_build_query(['fktp_id' => $p['id'], 'bulan' => $bulan, 'tahun' => $tahun])) ?>">
                    <?= e($p['nama_fktp']) ?> <span class="chip-badge"><?= (int)$p['hari'] ?></span>
                </a>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <!-- Daftar Ruangan & Data Irisan -->
    <?php if (empty($irisanList)): ?>
        <div style="background:#ecfdf5; color:#065f46; padding:24px; border-radius:12px; border:1px solid #a7f3d0; font-weight:600; font-size:16px; text-align:center;">
            Tidak ada data irisan (over kapasitas) untuk <b><?= e($namaFktp) ?></b> pada periode ini.
        </div>
    <?php else: foreach ($irisanList as $rId => $ruang): ?>
        <section class="room-card">
            <form method="post" data-bulk>
                <?= csrfField() ?>
                <input type="hidden" name="fktp_id" value="<?= $fktpId ?>">
                <input type="hidden" name="bulan" value="<?= $bulan ?>"><input type="hidden" name="tahun" value="<?= $tahun ?>">
                
                <div class="room-header">
                    <div>
                        <h3 class="room-title"><?= e($ruang['nama']) ?></h3>
                        <div class="room-sub">Kapasitas <?= (int)$ruang['kapasitas'] ?> bed &middot; <?= count($ruang['data']) ?> hari irisan</div>
                    </div>
                    <div style="display:flex; gap:12px;">
                        <button type="submit" name="aksi" value="hapus_terpilih" class="btn-hapus-massal" data-bulk-btn disabled
                                onclick="return confirm('Hapus semua baris irisan yang dicentang?')">Hapus Terpilih (<span data-bulk-count>0</span>)</button>
                        <button type="submit" name="aksi" value="hapus_ruangan" class="btn-outline-modern"
                                onclick="this.form.querySelector('[name=ruangan_id]').value='<?= (int)$rId ?>'; return confirm('Hapus SELURUH irisan ruangan ini pada bulan ini?')">Hapus Semua</button>
                        <input type="hidden" name="ruangan_id" value="">
                    </div>
                </div>
                
                <table class="table-modern">
                    <thead>
                        <tr>
                            <th style="width:60px; text-align:center;"><input type="checkbox" data-check-all class="cb-modern" aria-label="Pilih semua"></th>
                            <th>TANGGAL</th>
                            <th style="text-align:center;">JML PASIEN</th>
                            <th style="text-align:center;">KELEBIHAN (IRISAN)</th>
                            <th style="width:100px; text-align:right;">AKSI</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($ruang['data'] as $d): ?>
                        <tr>
                            <td style="text-align:center;"><input type="checkbox" name="ids[]" value="<?= (int)$d['id'] ?>" data-check-item class="cb-modern" aria-label="Pilih <?= e($d['tanggal']) ?>"></td>
                            <td style="font-weight:800; color:#1e293b; font-size:15px;"><?= e(formatTanggalIndo($d['tanggal'])) ?></td>
                            <td style="text-align:center;"><span class="badge-angka merah"><?= (int)$d['jumlah_pasien'] ?> Pasien</span></td>
                            <td style="text-align:center;"><span class="badge-angka orange">+<?= (int)$d['irisan'] ?> Bed</span></td>
                            <td style="text-align:right;">
                                <button type="submit" name="aksi" value="hapus_satu" class="btn-hapus-row"
                                        onclick="this.form.querySelector('[data-hapus-id]').value='<?= (int)$d['id'] ?>'; return confirm('Hapus data irisan tanggal ini?')">Hapus</button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <input type="hidden" name="id" value="" data-hapus-id>
            </form>
        </section>
    <?php endforeach; endif; ?>

</div>

<?php include __DIR__ . '/includes/footer.php'; ?>