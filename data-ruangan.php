<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

requireRole(['admin_bpjs', 'verifikator_bpjs', 'admin_fktp']);
$pdo = getConnection();

const PER_PAGE_RUANGAN = 25;

$errors   = [];
$showForm = false;
$form = ['id' => 0, 'fktp_id' => 0, 'nama_ruangan' => '', 'kapasitas_bed' => '', 'keterangan' => ''];
$fktpSendiri = isUserFktp() ? (int)($_SESSION['fktp_id'] ?? 0) : 0;

/* PROSES POST */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrfVerify();
    $aksi = (string)($_POST['aksi'] ?? '');
    $uid  = (int)$_SESSION['user_id'];

    if ($aksi === 'simpan') {
        $form['id']            = inputInt($_POST, 'id', 0, 0, PHP_INT_MAX);
        $form['nama_ruangan']  = trim((string)($_POST['nama_ruangan'] ?? ''));
        $form['kapasitas_bed'] = trim((string)($_POST['kapasitas_bed'] ?? ''));
        $form['keterangan']    = trim((string)($_POST['keterangan'] ?? ''));

        $ruanganLama = null;
        if ($form['id'] > 0) {
            $st = $pdo->prepare('SELECT id, fktp_id, nama_ruangan, kapasitas_bed FROM ruangan WHERE id = ?');
            $st->execute([$form['id']]);
            $ruanganLama = $st->fetch();
            if (!$ruanganLama || !bolehAksesFktp((int)$ruanganLama['fktp_id'])) {
                setFlash('danger', 'Ruangan tidak ditemukan atau Anda tidak berhak mengubahnya.');
                header('Location: data-ruangan.php');
                exit;
            }
            $form['fktp_id'] = (int)$ruanganLama['fktp_id'];
        } else {
            $form['fktp_id'] = isUserFktp() ? $fktpSendiri : inputInt($_POST, 'fktp_id', 0, 0, PHP_INT_MAX);
        }

        $fktpRow = null;
        if ($form['fktp_id'] > 0) {
            $st = $pdo->prepare('SELECT id, nama_fktp FROM fktp WHERE id = ?');
            $st->execute([$form['fktp_id']]);
            $fktpRow = $st->fetch();
        }
        
        if (!$fktpRow || !bolehAksesFktp((int)$fktpRow['id'])) {
            $errors[] = 'FKTP tidak valid.';
        }
        if ($form['nama_ruangan'] === '' || mb_strlen($form['nama_ruangan']) > 100) {
            $errors[] = 'Nama ruangan wajib diisi (maks. 100 karakter).';
        }
        if (!preg_match('/^\d{1,3}$/', $form['kapasitas_bed']) || (int)$form['kapasitas_bed'] < 1) {
            $errors[] = 'Kapasitas bed harus berupa angka bulat 1–999.';
        }
        if (mb_strlen($form['keterangan']) > 1000) {
            $errors[] = 'Keterangan maksimal 1000 karakter.';
        }
        
        if (!$errors) {
            $cek = $pdo->prepare('SELECT id FROM ruangan WHERE fktp_id = ? AND nama_ruangan = ? AND id <> ? LIMIT 1');
            $cek->execute([$form['fktp_id'], $form['nama_ruangan'], $form['id']]);
            if ($cek->fetchColumn()) {
                $errors[] = 'FKTP tersebut sudah memiliki ruangan bernama "' . $form['nama_ruangan'] . '".';
            }
        }

        if (!$errors) {
            $kap = (int)$form['kapasitas_bed'];
            $ket = $form['keterangan'] === '' ? null : $form['keterangan'];

            $pdo->beginTransaction();
            try {
                if ($ruanganLama) {
                    $pdo->prepare('UPDATE ruangan SET nama_ruangan = ?, kapasitas_bed = ?, keterangan = ? WHERE id = ?')
                        ->execute([$form['nama_ruangan'], $kap, $ket, $form['id']]);

                    $dihitung = 0;
                    if ((int)$ruanganLama['kapasitas_bed'] !== $kap) {
                        $u = $pdo->prepare(
                            "UPDATE okupansi_harian
                                SET irisan = jumlah_pasien - ?,
                                    status = IF(jumlah_pasien > ?, 'irisan', 'normal')
                              WHERE ruangan_id = ?"
                        );
                        $u->execute([$kap, $kap, $form['id']]);
                        $dihitung = $u->rowCount();
                    }
                    logAktivitas($pdo, $uid, 'Mengubah data ruangan', 'ruangan',
                        "ID {$form['id']} ({$fktpRow['nama_fktp']}): {$ruanganLama['nama_ruangan']} → {$form['nama_ruangan']}, "
                        . "bed {$ruanganLama['kapasitas_bed']} → {$kap}" . ($dihitung ? ", {$dihitung} data okupansi dihitung ulang" : ''));
                    
                    $pesan = 'Ruangan "' . $form['nama_ruangan'] . '" berhasil diperbarui.'
                           . ($dihitung ? " {$dihitung} data okupansi dihitung ulang sesuai kapasitas baru." : '');
                } else {
                    $pdo->prepare('INSERT INTO ruangan (fktp_id, nama_ruangan, kapasitas_bed, keterangan) VALUES (?, ?, ?, ?)')
                        ->execute([$form['fktp_id'], $form['nama_ruangan'], $kap, $ket]);
                    logAktivitas($pdo, $uid, 'Menambah data ruangan', 'ruangan',
                        'ID ' . $pdo->lastInsertId() . " ({$fktpRow['nama_fktp']}): {$form['nama_ruangan']}, {$kap} bed");
                    $pesan = 'Ruangan "' . $form['nama_ruangan'] . '" berhasil ditambahkan.';
                }
                $pdo->commit();
            } catch (Throwable $ex) {
                $pdo->rollBack();
                error_log('PUSPITA ruangan error: ' . $ex->getMessage());
                setFlash('danger', 'Terjadi kesalahan saat menyimpan data ruangan.');
                header('Location: data-ruangan.php');
                exit;
            }
            setFlash('success', $pesan);
            header('Location: data-ruangan.php' . (isUserBpjs() ? '?fktp_id=' . $form['fktp_id'] : ''));
            exit;
        }
        $showForm = true;
    }

    if ($aksi === 'hapus') {
        $id = inputInt($_POST, 'id', 0, 0, PHP_INT_MAX);
        $st = $pdo->prepare(
            'SELECT r.id, r.fktp_id, r.nama_ruangan, f.nama_fktp,
                    (SELECT COUNT(*) FROM okupansi_harian o WHERE o.ruangan_id = r.id) AS jml_data
               FROM ruangan r JOIN fktp f ON f.id = r.fktp_id WHERE r.id = ?'
        );
        $st->execute([$id]);
        $row = $st->fetch();

        if (!$row || !bolehAksesFktp((int)$row['fktp_id'])) {
            setFlash('danger', 'Ruangan tidak ditemukan atau Anda tidak berhak menghapusnya.');
        } else {
            $pdo->prepare('DELETE FROM ruangan WHERE id = ?')->execute([$id]);
            logAktivitas($pdo, $uid, 'Menghapus data ruangan', 'ruangan',
                "ID {$id} ({$row['nama_fktp']}): {$row['nama_ruangan']}, {$row['jml_data']} data okupansi ikut terhapus");
            setFlash('success', 'Ruangan "' . $row['nama_ruangan'] . '" telah dihapus.');
        }
        header('Location: data-ruangan.php');
        exit;
    }
}

/* Opsi FKTP */
$opsiFktp = getFktpOptions($pdo);
$opsiIds  = array_map('intval', array_column($opsiFktp, 'id'));
$filterFktp = isUserFktp() ? $fktpSendiri : inputInt($_GET, 'fktp_id', 0, 0, PHP_INT_MAX);
if ($filterFktp === 0 && !empty($opsiIds)) {
    $filterFktp = $opsiIds[0];
}

/* MODE FORM */
if (!$errors && $_SERVER['REQUEST_METHOD'] === 'GET') {
    if (isset($_GET['edit'])) {
        $st = $pdo->prepare('SELECT id, fktp_id, nama_ruangan, kapasitas_bed, keterangan FROM ruangan WHERE id = ?');
        $st->execute([inputInt($_GET, 'edit', 0, 0, PHP_INT_MAX)]);
        $row = $st->fetch();
        
        if ($row && bolehAksesFktp((int)$row['fktp_id'])) {
            $form = array_merge($form, array_map(function ($v) { return $v === null ? '' : $v; }, $row));
            $showForm = true;
        } else {
            setFlash('danger', 'Ruangan yang akan diubah tidak ditemukan atau bukan milik FKTP Anda.');
            header('Location: data-ruangan.php');
            exit;
        }
    } elseif (isset($_GET['tambah'])) {
        $form['fktp_id'] = isUserFktp() ? $fktpSendiri : $filterFktp;
        $showForm = true;
    }
}

// Nama FKTP untuk form
$namaFktpForm = '';
if ($showForm && $form['fktp_id'] > 0) {
    $st = $pdo->prepare('SELECT nama_fktp FROM fktp WHERE id = ?');
    $st->execute([(int)$form['fktp_id']]);
    $namaFktpForm = (string)$st->fetchColumn();
}

/* DAFTAR RUANGAN */
$page = inputInt($_GET, 'page', 1, 1, 100000);

[$sc, $sp] = fktpScope('f');
$where  = "WHERE r.fktp_id = ?";
$params = [$filterFktp];

$st = $pdo->prepare("SELECT COUNT(*), COALESCE(SUM(r.kapasitas_bed), 0) FROM ruangan r WHERE r.fktp_id = ?");
$st->execute([$filterFktp]);
[$total, $totalBed] = array_map('intval', $st->fetch(PDO::FETCH_NUM));
$totalPages = max(1, (int)ceil($total / PER_PAGE_RUANGAN));
$page   = min($page, $totalPages);
$offset = ($page - 1) * PER_PAGE_RUANGAN;
$limit  = PER_PAGE_RUANGAN;

$st = $pdo->prepare("SELECT r.id, r.nama_ruangan, r.kapasitas_bed, r.keterangan FROM ruangan r {$where} ORDER BY r.nama_ruangan LIMIT {$limit} OFFSET {$offset}");
$st->execute($params);
$daftar = $st->fetchAll();

$queryAktif = ['fktp_id' => $filterFktp];

/* HITUNG RATA-RATA BED */
$rataBed = $total > 0 ? round($totalBed / $total) : 0;

/* ============================================================ */
/* DETAIL OKUPANSI BED — LOGIKA TANGGAL REALTIME HARI INI        */
/* ============================================================ */
$detailOkupansi = [];
$tglKolom       = null;
$tanggalData    = date('Y-m-d'); // Default hari ini
$totalTerisi    = 0;
$totalKosong    = 0;
$ruangPenuh     = 0;
$adaDataOkup    = false;
$mapOkupansiRuangan = []; // Untuk menyimpan data terisi per ruangan

if ($filterFktp > 0 && $total > 0) {
    // Cek kolom tanggal yang tersedia
    $kolomKandidat = ['tanggal', 'tgl', 'periode', 'date', 'created_at'];
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM okupansi_harian")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($kolomKandidat as $k) {
            if (in_array($k, $cols, true)) { $tglKolom = $k; break; }
        }
    } catch (Throwable $ex) {
        $tglKolom = null;
    }

    try {
        if ($tglKolom) {
            // 1. Coba ambil data HARI INI
            $sqlOkup = "
                SELECT o.ruangan_id, o.jumlah_pasien, o.irisan, o.status, o.`{$tglKolom}` AS tgl_data
                  FROM okupansi_harian o
                 WHERE o.ruangan_id IN (SELECT id FROM ruangan WHERE fktp_id = ?)
                   AND DATE(o.`{$tglKolom}`) = CURDATE()
            ";
            $stO = $pdo->prepare($sqlOkup);
            $stO->execute([$filterFktp]);
            $rowsOkup = $stO->fetchAll(PDO::FETCH_ASSOC);

            // 2. Jika HARI INI KOSONG, ambil data terakhir (Fallback)
            if (empty($rowsOkup)) {
                $sqlOkup = "
                    SELECT o.ruangan_id, o.jumlah_pasien, o.irisan, o.status, o.`{$tglKolom}` AS tgl_data
                      FROM okupansi_harian o
                      INNER JOIN (
                          SELECT ruangan_id, MAX(`{$tglKolom}`) AS max_tgl
                            FROM okupansi_harian
                           GROUP BY ruangan_id
                      ) mx ON mx.ruangan_id = o.ruangan_id AND mx.max_tgl = o.`{$tglKolom}`
                     WHERE o.ruangan_id IN (SELECT id FROM ruangan WHERE fktp_id = ?)
                ";
                $stO = $pdo->prepare($sqlOkup);
                $stO->execute([$filterFktp]);
                $rowsOkup = $stO->fetchAll(PDO::FETCH_ASSOC);
            }
        } else {
            // Jika tidak ada kolom tanggal, pakai id terbesar (data terakhir yang diinput)
            $sqlOkup = "
                SELECT o.ruangan_id, o.jumlah_pasien, o.irisan, o.status, NULL AS tgl_data
                  FROM okupansi_harian o
                  INNER JOIN (
                      SELECT ruangan_id, MAX(id) AS max_id
                        FROM okupansi_harian
                       GROUP BY ruangan_id
                  ) mx ON mx.ruangan_id = o.ruangan_id AND mx.max_id = o.id
                 WHERE o.ruangan_id IN (SELECT id FROM ruangan WHERE fktp_id = ?)
            ";
            $stO = $pdo->prepare($sqlOkup);
            $stO->execute([$filterFktp]);
            $rowsOkup = $stO->fetchAll(PDO::FETCH_ASSOC);
        }

        // Map ruangan_id => data okupansi
        $mapOkup = [];
        foreach ($rowsOkup as $o) {
            $mapOkup[(int)$o['ruangan_id']] = $o;
            $adaDataOkup = true;
        }

        // Gabungkan dengan daftar ruangan
        foreach ($daftar as $r) {
            $rid  = (int)$r['id'];
            $kap  = (int)$r['kapasitas_bed'];
            $okup = $mapOkup[$rid] ?? null;
            
            $terisi = $okup ? max(0, (int)$okup['jumlah_pasien']) : 0;
            $terisi = min($terisi, $kap); // jaga-jaga kalau melebihi kapasitas
            $kosong = max(0, $kap - $terisi);
            $persen = $kap > 0 ? round(($terisi / $kap) * 100) : 0;

            if ($persen >= 100)      $warna = '#dc2626'; // merah - penuh
            elseif ($persen >= 70)   $warna = '#f59e0b'; // kuning - hampir penuh
            elseif ($persen >= 30)   $warna = '#10b981'; // hijau - sedang
            else                     $warna = '#38bdf8'; // biru - longgar

            if ($persen >= 100) $ruangPenuh++;
            $totalTerisi += $terisi;
            $totalKosong += $kosong;

            // Simpan untuk dipakai di JS Modal
            $mapOkupansiRuangan[$rid] = $terisi;

            $detailOkupansi[] = [
                'id'      => $rid,
                'nama'    => $r['nama_ruangan'],
                'kapasitas' => $kap,
                'terisi'  => $terisi,
                'kosong'  => $kosong,
                'persen'  => $persen,
                'warna'   => $warna,
                'tgl'     => $okup['tgl_data'] ?? null,
                'status'  => $okup['status'] ?? null,
                'ada'     => $okup !== null,
            ];

            // Set tanggal badge ke data terakhir jika hari ini kosong
            if ($tanggalData === date('Y-m-d') && !empty($okup['tgl_data'])) {
                $tanggalData = $okup['tgl_data'];
            }
        }
    } catch (Throwable $ex) {
        error_log('PUSPITA detail okupansi: ' . $ex->getMessage());
    }
}

$persenBOR = $totalBed > 0 ? round(($totalTerisi / $totalBed) * 100) : 0;

$pageTitle = 'Data Ruangan';
include __DIR__ . '/includes/header.php';
?>

<style>
    /* CSS MODERN DATA RUANGAN */
    .dash-wrap { width: 100%; max-width: 100%; margin: 0 auto; padding-bottom: 40px; }

    .toolbar-top { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; margin-bottom: 24px; }
    .toolbar-label { font-weight: 700; font-size: 15px; color: #334155; }
    
    .form-control-modern {
        padding: 10px 16px; border-radius: 8px; border: 1px solid #cbd5e1; background: #ffffff;
        font-size: 15px; color: #0f172a; outline: none; transition: all 0.2s; box-sizing: border-box;
    }
    .form-control-modern:focus { border-color: #1e293b; box-shadow: 0 0 0 3px rgba(30,41,59,0.1); }
    .form-control-modern:disabled { background: #f1f5f9; color: #94a3b8; cursor: not-allowed; }
    
    /* Tombol Modern */
    .btn-modern {
        display: inline-flex; align-items: center; justify-content: center; gap: 8px; padding: 10px 20px; border-radius: 8px;
        font-size: 15px; font-weight: 600; text-decoration: none; cursor: pointer; transition: all 0.2s; border: none; outline: none;
    }
    .btn-primary { background: #1e293b; color: #ffffff; box-shadow: 0 4px 12px rgba(30,41,59,0.2); }
    .btn-primary:hover { background: #0f172a; transform: translateY(-1px); }
    .btn-outline { background: #ffffff; color: #475569; border: 1px solid #cbd5e1; }
    .btn-outline:hover { background: #f8fafc; border-color: #94a3b8; }
    
    /* KARTU INFORMASI FKTP */
    .info-strip {
        display: flex; flex-wrap: wrap; gap: 48px; 
        background: #1e293b; border: 1px solid #0f172a; border-radius: 12px; padding: 24px 32px;
        box-shadow: 0 4px 15px rgba(0,0,0,0.1); margin-bottom: 24px; color: #ffffff;
    }
    .info-item span { display: block; font-size: 12px; font-weight: 700; color: #94a3b8; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 6px; }
    .info-item b { font-size: 20px; font-weight: 800; color: #ffffff; }

    /* Form Container */
    .glass-card {
        background: #ffffff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 28px;
        box-shadow: 0 2px 8px rgba(0,0,0,0.02); margin-bottom: 24px;
    }
    .glass-card h3 { font-size: 20px; font-weight: 800; color: #0f172a; margin-top: 0; margin-bottom: 20px; }
    .form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 24px; }
    .form-full { grid-column: span 2; }
    .form-group label { display: block; font-size: 13px; font-weight: 700; color: #475569; margin-bottom: 8px; text-transform: uppercase; letter-spacing: 0.5px; }
    textarea.form-control-modern { resize: vertical; min-height: 100px; }

    /* Tabel Modern */
    .table-container { overflow-x: auto; }
    .table-modern { width: 100%; border-collapse: collapse; text-align: left; }
    .table-modern th {
        padding: 16px; font-size: 13px; font-weight: 700; color: #475569; text-transform: uppercase;
        border-bottom: 2px solid #e2e8f0; background: #f1f5f9; white-space: nowrap;
    }
    .table-modern td { padding: 16px; font-size: 15px; font-weight: 500; color: #334155; border-bottom: 1px solid #e2e8f0; }
    .table-modern tr:hover { background-color: #f8fafc; }
    .table-modern tr:last-child td { border-bottom: none; }
    
    /* TOMBOL AKSI */
    .action-group { display: flex; gap: 8px; justify-content: flex-end; }
    .btn-action {
        padding: 8px 16px; border-radius: 6px; font-size: 13.5px; font-weight: 700; text-decoration: none;
        transition: all 0.2s; cursor: pointer; border: none; display: inline-flex; align-items: center; justify-content: center;
        color: #ffffff;
    }
    .btn-edit { background: #1e293b; }
    .btn-edit:hover { background: #0f172a; transform: translateY(-1px); }
    .btn-delete { background: #dc2626; }
    .btn-delete:hover { background: #b91c1c; transform: translateY(-1px); }

    /* Alert */
    .alert-modern { padding: 16px 20px; border-radius: 8px; margin-bottom: 24px; font-size: 15px; font-weight: 500; }
    .alert-danger { background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; }
    
    .room-text { font-weight: 700; color: #1e293b; font-size: 15.5px; }

    /* --- AREA TAMBAHAN BAWAH (DASHBOARD WIDGETS) --- */
    .bottom-dashboard { display: grid; grid-template-columns: 1fr 1.5fr; gap: 24px; margin-top: 24px; }
    @media (max-width: 900px) { .bottom-dashboard { grid-template-columns: 1fr; } }

    /* KARTU STATISTIK */
    .stat-widget {
        background: #f0f9ff; border: 1px solid #bae6fd; border-radius: 16px; padding: 32px;
        box-shadow: 0 8px 24px -8px rgba(14, 165, 233, 0.15); 
        display: flex; flex-direction: column; justify-content: center;
    }
    .stat-widget .label { font-size: 14px; font-weight: 800; color: #0369a1; text-transform: uppercase; letter-spacing: 1px; margin-bottom: 12px; }
    .stat-widget .value { font-size: 56px; font-weight: 900; color: #0f172a; line-height: 1; }
    .stat-widget .value span { font-size: 22px; font-weight: 700; color: #0284c7; }
    .stat-widget .desc { font-size: 15px; color: #0ea5e9; margin-top: 12px; font-weight: 600; }

    /* GRAFIK DONAT */
    .chart-widget {
        background: #ffffff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 32px;
        box-shadow: 0 4px 24px -4px rgba(0,0,0,0.04); display: flex; align-items: center; gap: 40px;
    }
    .chart-title { font-size: 18px; font-weight: 800; color: #0f172a; margin-bottom: 6px; }
    .chart-sub { font-size: 14px; color: #64748b; font-weight: 500; }
    
    .donut-chart {
        width: 160px; height: 160px; border-radius: 50%; position: relative; flex-shrink: 0;
    }
    .donut-chart::after {
        content: attr(data-val); position: absolute; width: 110px; height: 110px; background: #ffffff;
        border-radius: 50%; top: 25px; left: 25px; display: flex; align-items: center; justify-content: center;
        font-size: 28px; font-weight: 900; color: #0f172a; box-shadow: inset 0 2px 4px rgba(0,0,0,0.05);
    }
    .chart-legend { display: flex; flex-direction: column; gap: 12px; margin-top: 24px; }
    .legend-item { display: flex; align-items: center; gap: 12px; font-size: 15px; font-weight: 600; color: #334155; }
    .legend-dot { width: 14px; height: 14px; border-radius: 4px; flex-shrink: 0; }

    /* ============================================ */
    /* PANEL DETAIL OKUPANSI BED                    */
    /* ============================================ */
    .detail-okupansi-card {
        background: #ffffff; border: 1px solid #e2e8f0; border-radius: 16px;
        box-shadow: 0 4px 24px -4px rgba(0,0,0,0.06); margin-top: 24px; overflow: hidden;
    }
    .detail-header {
        background: linear-gradient(135deg, #1e293b 0%, #334155 100%);
        color: #ffffff; padding: 24px 32px; display: flex; flex-wrap: wrap;
        justify-content: space-between; align-items: center; gap: 16px;
    }
    .detail-header h3 { margin: 0; font-size: 22px; font-weight: 800; letter-spacing: 0.3px; }
    .detail-header .sub { font-size: 14px; color: #cbd5e1; margin-top: 6px; }
    .detail-header .tgl-badge {
        background: rgba(255,255,255,0.12); border: 1px solid rgba(255,255,255,0.2);
        padding: 10px 20px; border-radius: 8px; font-size: 15px; font-weight: 700; letter-spacing: 0.5px;
    }

    /* Ringkasan total di atas daftar */
    .detail-summary {
        display: grid; grid-template-columns: repeat(4, 1fr); gap: 0;
        border-bottom: 1px solid #e2e8f0;
    }
    @media (max-width: 900px) { .detail-summary { grid-template-columns: repeat(2, 1fr); } }
    .sum-item {
        padding: 24px 32px; border-right: 1px solid #e2e8f0; text-align: left;
    }
    .sum-item:last-child { border-right: none; }
    .sum-item .sum-label { font-size: 13px; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: 0.8px; margin-bottom: 8px; }
    .sum-item .sum-value { font-size: 32px; font-weight: 900; color: #0f172a; line-height: 1.1; }
    .sum-item .sum-value span { font-size: 16px; font-weight: 600; color: #64748b; }
    .sum-item.sum-terisi .sum-value { color: #059669; }
    .sum-item.sum-kosong .sum-value { color: #0284c7; }
    .sum-item.sum-penuh .sum-value { color: #dc2626; }
    .sum-item.sum-bor .sum-value { color: #7c3aed; }

    /* Baris per ruangan */
    .detail-list { padding: 8px 0; max-height: 520px; overflow-y: auto; }
    .detail-row {
        display: grid; grid-template-columns: 1.2fr 2.5fr auto;
        gap: 24px; align-items: center; padding: 24px 32px;
        border-bottom: 1px solid #f1f5f9; transition: background 0.15s;
    }
    .detail-row:last-child { border-bottom: none; }
    .detail-row:hover { background: #f8fafc; }
    
    .detail-row .room-name { font-weight: 800; color: #1e293b; font-size: 18px; }
    .detail-row .room-sub  { font-size: 14px; color: #94a3b8; margin-top: 6px; font-weight: 500; }

    /* Progress bar */
    .prog-wrap { display: flex; flex-direction: column; gap: 8px; }
    .prog-bar {
        height: 26px; background: #f1f5f9; border-radius: 13px; overflow: hidden;
        position: relative; box-shadow: inset 0 1px 2px rgba(0,0,0,0.04);
    }
    .prog-fill {
        height: 100%; border-radius: 13px; transition: width 0.6s ease;
        display: flex; align-items: center; justify-content: flex-end;
        padding-right: 12px; color: #ffffff; font-size: 14px; font-weight: 800;
        min-width: 40px; box-sizing: border-box;
    }
    .prog-info { display: flex; justify-content: space-between; font-size: 14px; color: #64748b; font-weight: 600; }

    /* Badge angka */
    .bed-badge {
        display: flex; flex-direction: column; align-items: center; justify-content: center;
        min-width: 100px; padding: 12px 20px; border-radius: 10px;
        background: #f8fafc; border: 1px solid #e2e8f0;
    }
    .bed-badge .num { font-size: 24px; font-weight: 900; color: #0f172a; line-height: 1; }
    .bed-badge .lbl { font-size: 12px; font-weight: 700; color: #94a3b8; text-transform: uppercase; letter-spacing: 0.5px; margin-top: 6px; }

    /* Empty state */
    .detail-empty {
        padding: 48px 32px; text-align: center; color: #94a3b8; font-size: 16px;
    }
    .detail-empty strong { display: block; color: #475569; font-size: 18px; margin-bottom: 8px; }

    /* --- STYLE TOMBOL BED & POPUP MODAL --- */
    .bed-btn {
        background: #e2e8f0; color: #334155; padding: 8px 16px; border-radius: 6px;
        font-weight: 700; font-size: 14px; border: 1px solid #cbd5e1;
        cursor: pointer; transition: all 0.2s; display: inline-flex; align-items: center; gap: 8px;
    }
    .bed-btn:hover { background: #1e293b; color: #ffffff; border-color: #1e293b; transform: translateY(-1px); box-shadow: 0 4px 12px rgba(30,41,59,0.2); }
    .bed-btn::after { content: 'Cek Detail'; font-size: 11px; font-weight: 800; text-transform: uppercase; opacity: 0.7; }
    .bed-btn:hover::after { opacity: 1; }

    /* Modal Overlay */
    .modal-overlay {
        position: fixed; top: 0; left: 0; width: 100%; height: 100%;
        background: rgba(15, 23, 42, 0.7); backdrop-filter: blur(4px);
        display: none; align-items: center; justify-content: center; z-index: 9999;
    }
    .modal-overlay.active { display: flex; }
    
    /* Modal Content */
    .modal-content {
        background: #ffffff; border-radius: 16px; width: 100%; max-width: 800px;
        box-shadow: 0 25px 50px -12px rgba(0,0,0,0.5); overflow: hidden; transform: translateY(20px);
        transition: transform 0.3s ease; display: flex; flex-direction: column;
    }
    .modal-overlay.active .modal-content { transform: translateY(0); }
    
    .modal-header {
        background: #1e293b; color: #ffffff; padding: 20px 24px;
        display: flex; justify-content: space-between; align-items: center;
    }
    .modal-header h3 { margin: 0; font-size: 20px; font-weight: 800; }
    .modal-header .close-btn {
        background: none; border: none; color: #94a3b8; font-size: 28px;
        cursor: pointer; line-height: 1; transition: color 0.2s; padding: 0;
    }
    .modal-header .close-btn:hover { color: #ffffff; }
    
    .modal-body { padding: 24px; max-height: 75vh; overflow-y: auto; background: #f8fafc; }
    
    .bed-grid {
        display: grid; grid-template-columns: repeat(auto-fill, minmax(140px, 1fr));
        gap: 16px;
    }
    
    .bed-item {
        border: 1px solid #e2e8f0; border-radius: 12px; padding: 16px; text-align: left;
        background: #ffffff; transition: all 0.2s; position: relative; overflow: hidden;
        box-shadow: 0 1px 3px rgba(0,0,0,0.05);
    }
    
    .bed-item .bed-num { font-size: 18px; font-weight: 900; color: #64748b; margin-bottom: 8px; display: flex; justify-content: space-between; align-items: center; }
    .bed-item .bed-status { font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 12px; }
    
    /* Desain untuk Bed Terisi (Data Dummy Pasien) */
    .bed-item.terisi { border-color: #93c5fd; background: #eff6ff; }
    .bed-item.terisi .bed-num { color: #1e3a8a; }
    .bed-item.terisi .bed-status { color: #2563eb; }
    
    .patient-info { border-top: 1px dashed #bfdbfe; padding-top: 10px; margin-top: 10px; }
    .patient-name { font-size: 14px; font-weight: 800; color: #1e293b; margin-bottom: 4px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .patient-diag { font-size: 12px; color: #64748b; margin-bottom: 4px; }
    .patient-date { font-size: 11px; color: #94a3b8; font-weight: 600; }
    
    /* Desain untuk Bed Kosong */
    .bed-item.kosong { background: #f8fafc; border-style: dashed; }
    .bed-item.kosong .bed-status { color: #94a3b8; }
</style>

<div class="dash-wrap">
    <!-- TOOLBAR ATAS -->
    <div class="toolbar-top">
        <div class="toolbar-label">Pilih FKTP:</div>
        
        <?php if (isUserBpjs()): ?>
            <input type="search" class="form-control-modern" id="cariFktp" placeholder="Cari FKTP..." style="width: 250px;" autocomplete="off">
            <form method="get" style="margin: 0;">
                <select class="form-control-modern" id="fktp_id" name="fktp_id" style="min-width: 300px;" data-autosubmit>
                    <?php foreach ($opsiFktp as $o): ?>
                        <option value="<?= (int)$o['id'] ?>" <?= $filterFktp === (int)$o['id'] ? 'selected' : '' ?>><?= e($o['nama_fktp']) ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
        <?php else: ?>
            <div class="form-control-modern" style="font-weight:600; background:#f8fafc; border-color:#cbd5e1;">
                <?= e($opsiFktp[0]['nama_fktp'] ?? 'FKTP Anda') ?>
            </div>
        <?php endif; ?>
        
        <?php if (!$showForm && $filterFktp > 0): ?>
            <a href="data-ruangan.php?tambah=1&amp;fktp_id=<?= $filterFktp ?>" class="btn-modern btn-primary" style="margin-left: auto;">+ Tambah Ruangan</a>
        <?php endif; ?>
    </div>

    <?php
    $ringkasF = null;
    if ($filterFktp > 0) {
        $stR = $pdo->prepare('SELECT f.kode_fktp, f.jenis_fktp, f.wilayah, COUNT(r.id) AS jml_ruang, COALESCE(SUM(r.kapasitas_bed), 0) AS total_bed
                                FROM fktp f LEFT JOIN ruangan r ON r.fktp_id = f.id WHERE f.id = ? GROUP BY f.id, f.kode_fktp, f.jenis_fktp, f.wilayah');
        $stR->execute([$filterFktp]);
        $ringkasF = $stR->fetch() ?: null;
    }
    ?>

    <!-- INFORMASI FKTP -->
    <?php if ($ringkasF): ?>
    <div class="info-strip">
        <div class="info-item"><span>Kode</span><b><?= e($ringkasF['kode_fktp']) ?></b></div>
        <div class="info-item"><span>Jenis</span><b><?= e($ringkasF['jenis_fktp']) ?></b></div>
        <div class="info-item"><span>Wilayah</span><b><?= e($ringkasF['wilayah']) ?></b></div>
        <div class="info-item"><span>Jumlah Ruangan</span><b><?= (int)$ringkasF['jml_ruang'] ?></b></div>
        <div class="info-item"><span>Total Bed</span><b><?= (int)$ringkasF['total_bed'] ?></b></div>
    </div>
    <?php endif; ?>

    <!-- ERROR ALERT -->
    <?php if ($errors): ?>
        <div class="alert-modern alert-danger">
            <strong>Data belum dapat disimpan:</strong>
            <?php foreach ($errors as $err): ?><div style="margin-top:4px;">• <?= e($err) ?></div><?php endforeach; ?>
        </div>
    <?php endif; ?>

    <!-- FORM TAMBAH/EDIT -->
    <?php if ($showForm): ?>
    <div class="glass-card" id="formRuangan">
        <h3><?= $form['id'] ? 'Ubah Ruangan' : 'Tambah Ruangan Baru' ?></h3>
        <form method="post" action="data-ruangan.php" autocomplete="off">
            <?= csrfField() ?>
            <input type="hidden" name="aksi" value="simpan">
            <input type="hidden" name="id" value="<?= (int)$form['id'] ?>">
            <input type="hidden" name="fktp_id" value="<?= (int)$form['fktp_id'] ?>">

            <div class="form-grid">
                <div class="form-group">
                    <label for="fktp_id_form">FKTP</label>
                    <input class="form-control-modern" id="fktp_id_form" value="<?= e($namaFktpForm) ?>" disabled style="width:100%">
                </div>
                <div class="form-group">
                    <label for="nama_ruangan">Nama Ruangan <span style="color:red">*</span></label>
                    <input class="form-control-modern" id="nama_ruangan" name="nama_ruangan" maxlength="100" required
                           placeholder="mis. Ruang Flamboyan / Kamar 1" value="<?= e($form['nama_ruangan']) ?>" style="width:100%">
                </div>
                <div class="form-group">
                    <label for="kapasitas_bed">Kapasitas Bed <span style="color:red">*</span></label>
                    <input class="form-control-modern" type="number" id="kapasitas_bed" name="kapasitas_bed" min="1" max="999" required value="<?= e((string)$form['kapasitas_bed']) ?>" style="width:100%">
                    <?php if ($form['id']): ?><div style="font-size:11px; color:#64748b; margin-top:6px;">Mengubah kapasitas menghitung ulang irisan data okupansi yang sudah ada.</div><?php endif; ?>
                </div>
                <div class="form-group form-full">
                    <label for="keterangan">Keterangan</label>
                    <textarea class="form-control-modern" id="keterangan" name="keterangan" maxlength="1000" style="width:100%"><?= e($form['keterangan']) ?></textarea>
                </div>
            </div>

            <div style="display:flex; gap:12px;">
                <button type="submit" class="btn-modern btn-primary">Simpan</button>
                <a href="data-ruangan.php?fktp_id=<?= $filterFktp ?>" class="btn-modern btn-outline">Batal</a>
            </div>
        </form>
    </div>
    <?php endif; ?>

    <!-- TABEL DAFTAR RUANGAN -->
    <div class="glass-card" style="padding: 0;">
        <div class="table-container">
            <table class="table-modern">
                <thead>
                    <tr>
                        <th style="width: 60px; text-align: center;">NO</th>
                        <th>NAMA RUANGAN</th>
                        <th>KAPASITAS BED</th>
                        <th>KETERANGAN</th>
                        <th style="text-align:right; padding-right: 24px;">AKSI</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$daftar): ?>
                    <tr><td colspan="5" style="text-align:center; padding:60px; color:#94a3b8;">Belum ada ruangan yang ditambahkan untuk FKTP ini.</td></tr>
                <?php endif; ?>
                <?php $no = $offset + 1; foreach ($daftar as $r): 
                    $rid = (int)$r['id'];
                    $terisiJS = $mapOkupansiRuangan[$rid] ?? 0; // Ambil data terisi dari PHP
                ?>
                    <tr>
                        <td style="text-align: center;"><?= $no++ ?></td>
                        <td class="room-text"><?= e($r['nama_ruangan']) ?></td>
                        <td>
                            <!-- TOMBOL INTERAKTIF -->
                            <button type="button" class="bed-btn" onclick="showBedDetail('<?= e($r['nama_ruangan']) ?>', <?= (int)$r['kapasitas_bed'] ?>, <?= $terisiJS ?>)">
                                <?= (int)$r['kapasitas_bed'] ?> bed
                            </button>
                        </td>
                        <td style="color:#64748b;"><?= e($r['keterangan'] ?? '') ?: '—' ?></td>
                        
                        <td style="text-align:right; padding-right: 24px;">
                            <div class="action-group">
                                <a class="btn-action btn-edit" href="?<?= e(http_build_query($queryAktif + ['page' => $page, 'edit' => $r['id']])) ?>">Edit</a>
                                <form method="post" action="data-ruangan.php" style="margin:0;"
                                      data-confirm="Hapus ruangan &quot;<?= e($r['nama_ruangan']) ?>&quot;? Seluruh data okupansinya akan ikut terhapus dan tidak dapat dikembalikan.">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="aksi" value="hapus">
                                    <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                    <button type="submit" class="btn-action btn-delete">Hapus</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- Footer Tabel -->
        <div style="display:flex; justify-content:space-between; align-items:center; padding: 20px 24px; font-size:14px; color:#64748b; border-top: 1px solid #e2e8f0; background: #f8fafc; border-bottom-left-radius: 12px; border-bottom-right-radius: 12px;">
            <span>Menampilkan <strong><?= $total === 0 ? 0 : $offset + 1 ?>–<?= min($offset + PER_PAGE_RUANGAN, $total) ?></strong> dari <strong><?= fmtAngka($total) ?></strong> ruangan</span>
            <div><?php renderPagination($page, $totalPages, $queryAktif); ?></div>
        </div>
    </div>

    <!-- ========================================== -->
    <!-- DASHBOARD WIDGET BAWAH                     -->
    <!-- ========================================== -->
    <?php if ($filterFktp > 0): ?>
    <div class="bottom-dashboard">
        
        <!-- Card Statistik Rata-rata Bed -->
        <div class="stat-widget">
            <div class="label">Rata-rata Bed per Ruangan</div>
            <div class="value"><?= $rataBed ?> <span>bed</span></div>
            <div class="desc">Berdasarkan <?= $total ?> ruangan aktif saat ini.</div>
        </div>

        <!-- Card Grafik Donat -->
        <div class="chart-widget">
            <?php
            $color1 = '#1e293b';
            $color2 = '#38bdf8';
            ?>
            <style>
                <?php if ($total > 0): ?>
                    .donut-chart {
                        background: conic-gradient(<?= $color1 ?> 0% 45%, <?= $color2 ?> 45% 100%);
                    }
                <?php else: ?>
                    .donut-chart {
                        background: #e2e8f0;
                    }
                <?php endif; ?>
            </style>
            <div class="donut-chart" data-val="<?= $total ?>"></div>

            <div>
                <div class="chart-title">Distribusi Kapasitas</div>
                <div class="chart-sub">Visualisasi ketersediaan bed & ruangan</div>
                <div class="chart-legend">
                    <div class="legend-item"><span class="legend-dot" style="background:<?= $color1 ?>;"></span> Total Bed: <?= $totalBed ?></div>
                    <div class="legend-item"><span class="legend-dot" style="background:<?= $color2 ?>;"></span> Ruangan Terpakai: <?= $total ?></div>
                </div>
            </div>
        </div>

    </div>

    <!-- ========================================== -->
    <!-- PANEL DETAIL OKUPANSI BED                  -->
    <!-- ========================================== -->
    <div class="detail-okupansi-card">
        <div class="detail-header">
            <div>
                <h3>Detail Okupansi Bed per Ruangan</h3>
                <div class="sub">Status keterisian bed terkini untuk setiap ruangan</div>
            </div>
            <div class="tgl-badge">
                <?= $tanggalData ? e(date('d M Y', strtotime($tanggalData))) : date('d M Y') ?>
            </div>
        </div>

        <?php if (!$adaDataOkup): ?>
            <div class="detail-empty">
                <strong>Belum ada data okupansi</strong>
                Silakan input data okupansi harian terlebih dahulu melalui menu <b>Input Okupansi</b>.
            </div>
        <?php else: ?>
            <!-- Ringkasan Total -->
            <div class="detail-summary">
                <div class="sum-item sum-terisi">
                    <div class="sum-label">Total Terisi</div>
                    <div class="sum-value"><?= $totalTerisi ?> <span>/ <?= $totalBed ?> bed</span></div>
                </div>
                <div class="sum-item sum-kosong">
                    <div class="sum-label">Bed Kosong</div>
                    <div class="sum-value"><?= $totalKosong ?> <span>bed</span></div>
                </div>
                <div class="sum-item sum-penuh">
                    <div class="sum-label">Ruangan Penuh</div>
                    <div class="sum-value"><?= $ruangPenuh ?> <span>/ <?= $total ?> ruang</span></div>
                </div>
                <div class="sum-item sum-bor">
                    <div class="sum-label">BOR (Bed Occupancy Rate)</div>
                    <div class="sum-value"><?= $persenBOR ?>%</div>
                </div>
            </div>

            <!-- Daftar per Ruangan -->
            <div class="detail-list">
                <?php foreach ($detailOkupansi as $d): ?>
                    <div class="detail-row">
                        <div>
                            <div class="room-name"><?= e($d['nama']) ?></div>
                            <div class="room-sub">
                                <?php if (!$d['ada']): ?>
                                    Belum ada data okupansi
                                <?php elseif ($d['status'] === 'irisan'): ?>
                                    Melebihi kapasitas (irisan)
                                <?php else: ?>
                                    Data tersedia
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="prog-wrap">
                            <div class="prog-bar">
                                <div class="prog-fill" style="width: <?= max(2, $d['persen']) ?>%; background: <?= $d['warna'] ?>;">
                                    <?php if ($d['persen'] >= 15): ?><?= $d['persen'] ?>%<?php endif; ?>
                                </div>
                            </div>
                            <div class="prog-info">
                                <span><?= $d['terisi'] ?> terisi</span>
                                <span><?= $d['kosong'] ?> kosong</span>
                            </div>
                        </div>
                        <div class="bed-badge">
                            <div class="num"><?= $d['terisi'] ?>/<?= $d['kapasitas'] ?></div>
                            <div class="lbl">BED</div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
    <!-- ========================================== -->
    <?php endif; ?>

</div>

<!-- MODAL DETAIL BED (DUMMY PASIEN) -->
<div class="modal-overlay" id="modalBed">
    <div class="modal-content">
        <div class="modal-header">
            <h3 id="modalBedTitle">Detail Bed</h3>
            <button class="close-btn" onclick="closeBedDetail()">&times;</button>
        </div>
        <div class="modal-body">
            <p style="margin-top:0; margin-bottom:20px; font-size:14px; color:#475569; background:#e0f2fe; padding:12px; border-radius:8px; border-left:4px solid #0ea5e9;">
                <b>Mode Simulasi:</b> Nama pasien dan diagnosa di bawah ini adalah data contoh (dummy). Data asli dapat diintegrasikan dengan rekam medis elektronik (EMR) di masa mendatang.
            </p>
            <div class="bed-grid" id="modalBedGrid">
                <!-- Item bed akan di-generate oleh JS -->
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    var q = document.getElementById('cariFktp'), sel = document.getElementById('fktp_id');
    if (!q || !sel) return;
    var semua = Array.prototype.map.call(sel.options, function (o) { return {v: o.value, t: o.text, s: o.selected}; });
    q.addEventListener('input', function () {
        var kata = q.value.trim().toLowerCase(), pilih = sel.value;
        sel.innerHTML = '';
        semua.forEach(function (o) {
            if (kata === '' || o.t.toLowerCase().indexOf(kata) !== -1 || o.v === pilih) {
                var op = document.createElement('option'); op.value = o.v; op.text = o.t; op.selected = (o.v === pilih); sel.appendChild(op);
            }
        });
    });
    q.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter') return; e.preventDefault();
        var kata = q.value.trim().toLowerCase(); if (!kata) return;
        for (var i = 0; i < sel.options.length; i++) {
            if (sel.options[i].text.toLowerCase().indexOf(kata) !== -1) { sel.selectedIndex = i; sel.form.submit(); return; }
        }
    });
})();

// ==========================================
// FUNGSI MODAL DETAIL BED (DUMMY PASIEN)
// ==========================================
const dummyNames = ["Budi Santoso", "Siti Aminah", "Agus Pratama", "Dewi Lestari", "Rizky Ramadhan", "Rina Wijaya", "Fajar Nugraha", "Ayu Permata", "Hendra Kusuma", "Maya Sari"];
const dummyDiag = ["Observasi Febris", "GEA (Gastroenteritis)", "Hipertensi", "ISPA", "Dispepsia", "Vertigo", "Migrain", "DM Tipe 2"];

function showBedDetail(namaRuangan, kapasitas, terisi) {
    // 1. Set Judul
    document.getElementById('modalBedTitle').innerText = 'Denah Bed: ' + namaRuangan;
    
    // 2. Generate HTML Grid Bed
    let gridHtml = '';
    let currentDummyNameIndex = Math.floor(Math.random() * dummyNames.length);
    
    for (let i = 1; i <= kapasitas; i++) {
        let isTerisi = i <= terisi;
        
        if (isTerisi) {
            // Data Dummy Pasien
            let pName = dummyNames[currentDummyNameIndex];
            let pDiag = dummyDiag[Math.floor(Math.random() * dummyDiag.length)];
            // Tanggal masuk acak (1-5 hari yang lalu)
            let date = new Date();
            date.setDate(date.getDate() - Math.floor(Math.random() * 5) - 1);
            let dateStr = date.toLocaleDateString('id-ID', { day: '2-digit', month: 'short', year: 'numeric' });
            
            gridHtml += `
                <div class="bed-item terisi">
                    <div class="bed-num">Bed ${i} <span style="font-size:10px; color:#10b981; background:#d1fae5; padding:2px 6px; border-radius:4px;">Aktif</span></div>
                    <div class="patient-info">
                        <div class="patient-name" title="${pName}">${pName}</div>
                        <div class="patient-diag">${pDiag}</div>
                        <div class="patient-date">Masuk: ${dateStr}</div>
                    </div>
                </div>
            `;
            // Rotasi nama agar bervariasi
            currentDummyNameIndex = (currentDummyNameIndex + 1) % dummyNames.length;
        } else {
            // Bed Kosong
            gridHtml += `
                <div class="bed-item kosong">
                    <div class="bed-num">Bed ${i}</div>
                    <div class="bed-status" style="color:#94a3b8;">Kosong</div>
                    <div style="height: 24px;"></div>
                </div>
            `;
        }
    }
    
    document.getElementById('modalBedGrid').innerHTML = gridHtml;
    
    // 3. Tampilkan Modal
    document.getElementById('modalBed').classList.add('active');
}

function closeBedDetail() {
    document.getElementById('modalBed').classList.remove('active');
}

// Menutup modal jika klik di luar area konten
document.getElementById('modalBed').addEventListener('click', function(e) {
    if (e.target === this) {
        closeBedDetail();
    }
});
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>