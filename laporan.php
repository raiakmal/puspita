<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/xlsx.php';

requireLogin();
$pdo = getConnection();
$today = date('Y-m-d');

$opsiFktp = getFktpOptions($pdo);
$opsiIds  = array_map('intval', array_column($opsiFktp, 'id'));
$bolehWilayah = isUserBpjs();    // laporan lintas FKTP hanya untuk role BPJS

/* ---------------- Parameter ---------------- */
$jenis = (string)($_GET['jenis'] ?? 'fktp');
if (!$bolehWilayah || !in_array($jenis, ['fktp', 'wilayah'], true)) $jenis = 'fktp';

if (isUserFktp()) {
    $fktpId = (int)($_SESSION['fktp_id'] ?? 0);
} else {
    $fktpId = inputInt($_GET, 'fktp_id', 0, 0, PHP_INT_MAX);
    if (!in_array($fktpId, $opsiIds, true)) $fktpId = $opsiIds[0] ?? 0;
}
$wilayahPilih = (string)($_GET['wilayah_laporan'] ?? '');
if (!in_array($wilayahPilih, WILAYAH_LIST, true)) $wilayahPilih = '';      // '' = semua wilayah

// Periode: default = bulan dari data terakhir
$dari   = (string)($_GET['dari'] ?? '');
$sampai = (string)($_GET['sampai'] ?? '');
if (!tanggalValid($dari) || !tanggalValid($sampai) || $dari > $sampai) {
    $st = $pdo->query('SELECT MAX(tanggal) FROM okupansi_harian');
    $tglAkhir = $st->fetchColumn();
    $ref = $tglAkhir ? strtotime($tglAkhir) : time();
    $dari   = date('Y-m-01', $ref);
    $sampai = date('Y-m-t', $ref);
}
if ((strtotime($sampai) - strtotime($dari)) / 86400 > 366) {            // batasi 1 tahun
    $sampai = date('Y-m-d', strtotime($dari . ' +365 days'));
}
$jumlahHari = (int)((strtotime($sampai) - strtotime($dari)) / 86400) + 1;
$labelPeriode = formatTanggalIndo($dari) . ' s.d. ' . formatTanggalIndo($sampai);
if (date('Y-m-01', strtotime($dari)) === $dari && date('Y-m-t', strtotime($dari)) === $sampai) {
    $labelPeriode = namaBulan((int)date('n', strtotime($dari))) . ' ' . date('Y', strtotime($dari));
}

$profil = $pdo->query('SELECT * FROM profil_instansi ORDER BY id LIMIT 1')->fetch() ?: [];

// Pastikan kolom klarifikasi_irisan aman dibaca
$hasKlarifikasiCol = false;
try {
    $hasKlarifikasiCol = (bool)$pdo->query("SHOW COLUMNS FROM okupansi_harian LIKE 'klarifikasi_irisan'")->fetch();
} catch (Throwable $e) {
    $hasKlarifikasiCol = false;
}

/* ---------------- Query agregat per ruangan ---------------- */
$where = ''; $param = [];
if ($jenis === 'fktp') {
    $where = ' AND f.id = ?'; $param[] = $fktpId;
} else {
    $where = ''; $param = [];
    if ($wilayahPilih !== '') { $where .= ' AND f.wilayah = ?'; $param[] = $wilayahPilih; }
}
$st = $pdo->prepare(
    "SELECT f.id AS fid, f.kode_fktp, f.nama_fktp, f.wilayah, f.jenis_fktp,
            r.id AS rid, r.nama_ruangan, r.kapasitas_bed,
            COUNT(o.id) AS hari_data,
            COALESCE(SUM(o.jumlah_pasien), 0) AS pasien_hari,
            COALESCE(SUM(LEAST(o.jumlah_pasien, r.kapasitas_bed)), 0) AS layak,
            COALESCE(SUM(o.irisan), 0) AS pending,
            COALESCE(SUM(o.status = 'irisan'), 0) AS hari_irisan,
            COALESCE(MAX(o.jumlah_pasien), 0) AS puncak
       FROM fktp f
       JOIN ruangan r ON r.fktp_id = f.id
       LEFT JOIN okupansi_harian o ON o.ruangan_id = r.id AND o.tanggal BETWEEN ? AND ?
      WHERE 1=1 {$where}
      GROUP BY f.id, f.kode_fktp, f.nama_fktp, f.wilayah, f.jenis_fktp, r.id, r.nama_ruangan, r.kapasitas_bed
      ORDER BY f.wilayah, f.nama_fktp, r.nama_ruangan"
);
$st->execute(array_merge([$dari, $sampai], $param));
$baris = $st->fetchAll();

/* Agregasi per FKTP, per wilayah, total */
function agr0(): array { return ['ruangan' => 0, 'bed' => 0, 'hari_data' => 0, 'pasien_hari' => 0, 'bed_hari' => 0, 'layak' => 0, 'pending' => 0, 'hari_irisan' => 0, 'puncak' => 0]; }
function agrTambah(array &$a, array $r): void
{
    $a['ruangan']++; $a['bed'] += (int)$r['kapasitas_bed'];
    $a['hari_data'] += (int)$r['hari_data']; $a['pasien_hari'] += (int)$r['pasien_hari'];
    $a['bed_hari'] += (int)$r['hari_data'] * (int)$r['kapasitas_bed'];
    $a['layak'] += (int)$r['layak']; $a['pending'] += (int)$r['pending'];
    $a['hari_irisan'] += (int)$r['hari_irisan']; $a['puncak'] = max($a['puncak'], (int)$r['puncak']);
}
$perFktp = []; $perWilayah = []; $total = agr0();
foreach ($baris as $r) {
    $k = (int)$r['fid'];
    if (!isset($perFktp[$k])) $perFktp[$k] = ['info' => $r, 'agr' => agr0()];
    agrTambah($perFktp[$k]['agr'], $r);
    if (!isset($perWilayah[$r['wilayah']])) $perWilayah[$r['wilayah']] = agr0() + ['fktp' => 0];
    agrTambah($perWilayah[$r['wilayah']], $r);
    agrTambah($total, $r);
}
foreach ($perFktp as $v) $perWilayah[$v['info']['wilayah']]['fktp']++;
$total['fktp'] = count($perFktp);
$potensial = $total['ruangan'] * $jumlahHari;
$kelengkapan = $potensial > 0 ? $total['hari_data'] / $potensial * 100 : 0;
$borTotal = hitungBOR($total['pasien_hari'], $total['bed_hari']);

/* ---------------- Indikator Mutu Rawat Inap (ALOS, TOI, BTO) ---------------- */
$pasienKeluarTotal = 0;
$pasienDirujukTotal = 0;
$pasienPulangTotal = 0;
$totalLamaRawatKeluar = 0;
$adaLogPasien = false;

if ($baris) {
    try {
        $ids = array_values(array_unique(array_map(function ($r) { return (int)$r['fid']; }, $baris)));
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stMutu = $pdo->prepare("
            SELECT status_rawat, tanggal_masuk, tanggal_keluar
            FROM pasien_rawat_inap
            WHERE fktp_id IN ($in)
              AND tanggal_keluar IS NOT NULL
              AND tanggal_keluar BETWEEN ? AND ?
        ");
        $stMutu->execute(array_merge($ids, [$dari, $sampai]));
        $rowsKeluar = $stMutu->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rowsKeluar as $rk) {
            $pasienKeluarTotal++;
            if ($rk['status_rawat'] === 'dirujuk') $pasienDirujukTotal++;
            else $pasienPulangTotal++;

            $los = max(1, (int)round((strtotime($rk['tanggal_keluar']) - strtotime($rk['tanggal_masuk'])) / 86400) + 1);
            $totalLamaRawatKeluar += $los;
        }
        $adaLogPasien = ($pasienKeluarTotal > 0);
    } catch (Throwable $e) {
        $adaLogPasien = false;
    }
}

// Perhitungan ALOS, TOI, BTO standar pelayanan rawat inap
$kapasitasBedHariPeriode = $total['bed'] * $jumlahHari;
$alosVal = $pasienKeluarTotal > 0 ? ($totalLamaRawatKeluar / $pasienKeluarTotal) : null;
$toiVal  = $pasienKeluarTotal > 0 ? max(0, ($kapasitasBedHariPeriode - $total['pasien_hari']) / $pasienKeluarTotal) : null;
$btoVal  = ($total['bed'] > 0 && $pasienKeluarTotal > 0) ? ($pasienKeluarTotal / $total['bed']) : null;

/* Daftar tanggal irisan + klarifikasi */
$irisanRows = [];
if ($baris) {
    $ids = array_values(array_unique(array_map(function ($r) { return (int)$r['fid']; }, $baris)));
    $in = implode(',', array_fill(0, count($ids), '?'));
    $colKlarifikasi = $hasKlarifikasiCol ? 'o.klarifikasi_irisan' : 'NULL AS klarifikasi_irisan';
    $st = $pdo->prepare("SELECT f.nama_fktp, r.nama_ruangan, o.tanggal, o.jumlah_pasien, r.kapasitas_bed, o.irisan, {$colKlarifikasi}
                           FROM okupansi_harian o JOIN ruangan r ON r.id = o.ruangan_id JOIN fktp f ON f.id = r.fktp_id
                          WHERE o.status = 'irisan' AND o.tanggal BETWEEN ? AND ? AND f.id IN ($in)
                          ORDER BY f.nama_fktp, r.nama_ruangan, o.tanggal LIMIT 500");
    $st->execute(array_merge([$dari, $sampai], $ids));
    $irisanRows = $st->fetchAll();
}

$judulLaporan = $jenis === 'fktp'
    ? 'Laporan Rekap Okupansi & Berita Acara Verifikasi — ' . ($perFktp ? reset($perFktp)['info']['nama_fktp'] : '')
    : 'Laporan Rekap Okupansi Rawat Inap per Wilayah' . ($wilayahPilih !== '' ? ' — ' . $wilayahPilih : ' — Semua Wilayah');

/* ---------------- Ekspor Excel ---------------- */
if (isset($_GET['export']) && $baris) {
    $r1 = [
        ['BPJS Kesehatan Cabang Tasikmalaya'],
        [$judulLaporan],
        ['Periode: ' . $labelPeriode . ' (' . $jumlahHari . ' hari)  |  Dicetak: ' . date('d-m-Y H:i') . ' oleh ' . ($_SESSION['nama_lengkap'] ?? '')],
        [],
        ['Indikator', 'Nilai'],
        ['Jumlah FKTP', $total['fktp']], ['Jumlah ruangan', $total['ruangan']], ['Total bed', $total['bed']],
        ['Pasien-hari', $total['pasien_hari']], ['Bed-hari (hari terdata)', $total['bed_hari']],
        ['BOR (%)', round($borTotal, 2)],
        ['ALOS (Rata-rata lama rawat / hari)', $alosVal !== null ? round($alosVal, 2) : 'Belum ada pasien keluar'],
        ['TOI (Turn Over Interval / hari)', $toiVal !== null ? round($toiVal, 2) : 'Belum ada pasien keluar'],
        ['BTO (Bed Turn Over / kali)', $btoVal !== null ? round($btoVal, 2) : 'Belum ada pasien keluar'],
        ['Total Pasien Keluar (Pulang / Dirujuk)', $pasienKeluarTotal],
        ['Hari irisan (ruangan-hari)', $total['hari_irisan']],
        ['Kelengkapan data (%)', round($kelengkapan, 1)],
        [],
        ['Berita Acara Verifikasi (pasien-hari)', ''],
        ['Total pasien-hari', $total['pasien_hari']],
        ['Layak (dalam kapasitas)', $total['layak']],
        ['Pending (melebihi kapasitas / irisan)', $total['pending']],
    ];
    $kepala2 = ['Wilayah', 'Kode', 'FKTP', 'Ruangan', 'Bed', 'Hari terdata', 'Pasien-hari', 'BOR %', 'Hari irisan', 'Layak', 'Pending', 'Puncak pasien'];
    $r2 = [$kepala2];
    foreach ($baris as $r) {
        $bh = (int)$r['hari_data'] * (int)$r['kapasitas_bed'];
        $r2[] = [$r['wilayah'], $r['kode_fktp'], $r['nama_fktp'], $r['nama_ruangan'], (int)$r['kapasitas_bed'], (int)$r['hari_data'], (int)$r['pasien_hari'],
                 $bh > 0 ? round($r['pasien_hari'] / $bh * 100, 1) : '', (int)$r['hari_irisan'], (int)$r['layak'], (int)$r['pending'], (int)$r['puncak']];
    }
    $r2[] = ['TOTAL', '', '', '', $total['bed'], $total['hari_data'], $total['pasien_hari'], round($borTotal, 1), $total['hari_irisan'], $total['layak'], $total['pending'], $total['puncak']];
    $r3 = [['FKTP', 'Ruangan', 'Tanggal', 'Pasien', 'Bed', 'Kelebihan', 'Klarifikasi / Alasan Medis']];
    foreach ($irisanRows as $x) {
        $r3[] = [$x['nama_fktp'], $x['nama_ruangan'], $x['tanggal'], (int)$x['jumlah_pasien'], (int)$x['kapasitas_bed'], (int)$x['irisan'], (string)($x['klarifikasi_irisan'] ?: '-')];
    }
    $sheets = [
        ['nama' => 'Ringkasan', 'lebar' => [44, 26], 'baris' => $r1, 'gaya' => [0 => 'judul', 1 => 'tebal', 4 => 'kepala', 18 => 'total']],
        ['nama' => 'Rincian Ruangan', 'lebar' => [22, 12, 34, 28, 7, 12, 12, 9, 11, 9, 9, 13], 'baris' => $r2, 'gaya' => [0 => 'kepala', count($r2) - 1 => 'total']],
        ['nama' => 'Daftar Irisan', 'lebar' => [30, 24, 13, 9, 7, 11, 45], 'baris' => $r3, 'gaya' => [0 => 'kepala']],
    ];
    logAktivitas($pdo, (int)$_SESSION['user_id'], 'Ekspor laporan', 'okupansi_harian', $judulLaporan . ' | ' . $labelPeriode);
    kirimTabel('laporan-puspita-' . $dari . '_' . $sampai, $sheets);
}

/* ---------------- Unduh PDF (dibuat di server) ---------------- */
if (isset($_GET['pdf']) && $baris) {
    require_once __DIR__ . '/includes/pdf.php';
    $namaUser = (string)($_SESSION['nama_lengkap'] ?? '');
    $pdf = new PuspitaPdf($judulLaporan, $namaUser, 'Dokumen dihasilkan otomatis oleh PUSPITA · ' . date('d-m-Y H:i') . ' · ' . $namaUser);
    $merah = [155, 28, 18]; $kuning = [138, 96, 10]; $hijau = [20, 110, 70];
    $warnaBor = function ($b) use ($merah, $kuning) { return $b > 100 ? $merah : ($b > 85 ? $kuning : null); };

    // --- Kop surat PDF ---
    $y0 = $pdf->y();
    $xTeks = $pdf->mL;
    $logoPath = __DIR__ . '/assets/img/logo_1793147320.jpg';
    if (file_exists($logoPath)) {
        $ukuran = $pdf->image($logoPath, $pdf->mL, $y0, 70, 70);
        if ($ukuran) { $xTeks = $pdf->mL + $ukuran[0] + 14; }
    }
    
    $lebarTeks = PuspitaPdf::W - $pdf->mR - $xTeks;
    $yy = $y0 + 5;
    $pdf->textAt($xTeks, $yy, 'BPJS Kesehatan Cabang Tasikmalaya', 13, true, 'L', $lebarTeks, [31, 61, 115]);
    $yy += 18;
    foreach ($pdf->wrap('Jl. Tanuwijaya No. 9, Tasikmalaya 46113 - Jawa Barat', 8.5, false, $lebarTeks) as $ln) { 
        $pdf->textAt($xTeks, $yy, $ln, 8.5, false, 'L', $lebarTeks, [70, 78, 95]); $yy += 11.5; 
    }
    $pdf->textAt($xTeks, $yy, 'Telp. +62 65332314, Fax. +62 65328810', 8.5, false, 'L', $lebarTeks, [70, 78, 95]);
    $yy += 11.5;
    $pdf->textAt($xTeks, $yy, 'Email: kc-tasikmalaya@bpjs-kesehatan.go.id  |  Web: www.bpjs-kesehatan.go.id', 8.5, false, 'L', $lebarTeks, [70, 78, 95]);
    
    $yy = max($yy + 15, $y0 + 75);
    $pdf->setY($yy);
    $pdf->line($pdf->mL, $pdf->y(), PuspitaPdf::W - $pdf->mR, $pdf->y(), [31, 61, 115], 1.6);
    $pdf->line($pdf->mL, $pdf->y() + 2.6, PuspitaPdf::W - $pdf->mR, $pdf->y() + 2.6, [184, 137, 43], 0.7);
    $pdf->setY($pdf->y() + 16);

    // --- Judul ---
    $pdf->paragraph($judulLaporan, 12, true, 'C', 2, [31, 61, 115]);
    $pdf->paragraph('Periode ' . $labelPeriode . ' (' . $jumlahHari . ' hari)', 9, false, 'C', 12, [70, 78, 95]);

    // --- 1. Rekapitulasi & Indikator Mutu ---
    $pdf->heading('1. Rekapitulasi Okupansi & Indikator Pelayanan (BOR, ALOS, TOI, BTO)');
    $pdf->table(
        ['FKTP', 'Ruangan', 'Total Bed', 'Pasien-Hari', 'BOR', 'ALOS', 'TOI', 'BTO', 'Irisan'],
        [[
            (string)$total['fktp'],
            (string)$total['ruangan'],
            fmtAngka($total['bed']),
            fmtAngka($total['pasien_hari']),
            ['t' => fmtAngka($borTotal, 1) . '%', 'b' => true],
            $alosVal !== null ? fmtAngka($alosVal, 1) . ' hr' : '-',
            $toiVal !== null ? fmtAngka($toiVal, 1) . ' hr' : '-',
            $btoVal !== null ? fmtAngka($btoVal, 1) . 'x' : '-',
            ['t' => fmtAngka($total['hari_irisan']), 'c' => $total['hari_irisan'] > 0 ? $merah : null]
        ]],
        [0.7, 0.8, 0.9, 1.1, 0.9, 0.9, 0.9, 0.8, 0.8], array_fill(0, 9, 'C'), 8.5
    );

    // --- 2. Rincian ---
    if ($jenis === 'wilayah') {
        $pdf->heading('2. Rekap per Wilayah dan FKTP');
        $rows = [];
        foreach (WILAYAH_LIST as $w) {
            if (!isset($perWilayah[$w])) continue;
            $pw = $perWilayah[$w];
            $bw = hitungBOR($pw['pasien_hari'], $pw['bed_hari']);
            $rows[] = ['type' => 'grp', 'cells' => [$w . ' (' . $pw['fktp'] . ' FKTP)', (string)$pw['ruangan'], fmtAngka($pw['bed']), fmtAngka($pw['pasien_hari']),
                       $pw['bed_hari'] > 0 ? fmtAngka($bw, 1) . '%' : '-', fmtAngka($pw['hari_irisan']), fmtAngka($pw['pending'])]]; 
            foreach ($perFktp as $pf) {
                if ($pf['info']['wilayah'] !== $w) continue;
                $a = $pf['agr']; $bor = hitungBOR($a['pasien_hari'], $a['bed_hari']);
                $rows[] = ['• ' . $pf['info']['nama_fktp'], (string)$a['ruangan'], fmtAngka($a['bed']), fmtAngka($a['pasien_hari']),
                           ['t' => $a['bed_hari'] > 0 ? fmtAngka($bor, 1) . '%' : '-', 'c' => $warnaBor($bor)],
                           ['t' => fmtAngka($a['hari_irisan']), 'c' => $a['hari_irisan'] > 0 ? $merah : null], fmtAngka($a['pending'])];
            }
        }
        $rows[] = ['type' => 'total', 'cells' => ['TOTAL', (string)$total['ruangan'], fmtAngka($total['bed']), fmtAngka($total['pasien_hari']),
                   fmtAngka($borTotal, 1) . '%', fmtAngka($total['hari_irisan']), fmtAngka($total['pending'])]]; 
        $pdf->table(['Wilayah / FKTP', 'Ruang', 'Bed', 'Pasien-Hari', 'BOR', 'Hari Irisan', 'Pending'], $rows,
                    [4.2, 1, 1, 1.5, 1.2, 1.3, 1.3], ['L', 'R', 'R', 'R', 'R', 'R', 'R']);
    } else {
        $pdf->heading('2. Rincian per Ruangan');
        $rows = [];
        foreach ($baris as $r) {
            $bh = (int)$r['hari_data'] * (int)$r['kapasitas_bed'];
            $bor = $bh > 0 ? $r['pasien_hari'] / $bh * 100 : 0;
            $rows[] = [$r['nama_ruangan'], (string)(int)$r['kapasitas_bed'], (int)$r['hari_data'] . '/' . $jumlahHari, fmtAngka($r['pasien_hari']),
                       ['t' => $bh > 0 ? fmtAngka($bor, 1) . '%' : '-', 'c' => $warnaBor($bor)], (string)(int)$r['puncak'],
                       ['t' => (string)(int)$r['hari_irisan'], 'c' => $r['hari_irisan'] > 0 ? $merah : null]];
        }
        $pdf->table(['Ruangan', 'Bed', 'Hari Terdata', 'Pasien-Hari', 'BOR', 'Puncak', 'Hari Irisan'], $rows,
                    [3.2, 0.9, 1.4, 1.4, 1.1, 1, 1.2], ['L', 'R', 'R', 'R', 'R', 'R', 'R']);
    }

    // --- 3. Berita acara ---
    $pdf->heading('3. Berita Acara Verifikasi Klaim');
    $pdf->paragraph('Pada hari ini, ' . formatTanggalIndo($today) . ', sistem PUSPITA telah melakukan perhitungan otomatis atas data okupansi rawat inap periode '
                    . $labelPeriode . ' dengan hasil sebagai berikut:', 9, false, 'L', 6);
    $pdf->table(['Uraian', 'Nilai'], [
        ['Total pasien-hari tercatat', ['t' => fmtAngka($total['pasien_hari']), 'b' => true]],
        ['Status layak (pasien-hari dalam kapasitas bed)', ['t' => fmtAngka($total['layak']), 'c' => $hijau, 'b' => true]],
        ['Status pending (pasien-hari melebihi kapasitas / irisan)', ['t' => fmtAngka($total['pending']), 'c' => $merah, 'b' => true]],
        ['Persentase layak', ($total['pasien_hari'] > 0 ? fmtAngka($total['layak'] / $total['pasien_hari'] * 100, 1) : '0') . '%'],
    ], [4.5, 1.3], ['L', 'R'], 9);
    $pdf->paragraph('Dasar perhitungan: pasien-hari layak = jumlah pasien harian yang tidak melebihi kapasitas bed ruangan; pending = kelebihan pasien di atas kapasitas pada hari yang sama. Data yang belum diinput tidak dihitung.',
                    8, false, 'L', 10, [90, 98, 115]);

    // --- 4. Daftar irisan & klarifikasi ---
    if ($irisanRows) {
        $pdf->heading('4. Daftar Tanggal Irisan & Klarifikasi' . (count($irisanRows) >= 500 ? ' (500 baris pertama)' : ''));
        $rows = [];
        foreach ($irisanRows as $x) {
            $rows[] = [
                $x['nama_fktp'],
                $x['nama_ruangan'],
                formatTanggalIndo($x['tanggal'], true),
                (string)(int)$x['jumlah_pasien'] . '/' . (string)(int)$x['kapasitas_bed'],
                ['t' => '+' . (int)$x['irisan'], 'c' => $merah, 'b' => true],
                (string)($x['klarifikasi_irisan'] ?: '-')
            ];
        }
        $pdf->table(['FKTP', 'Ruangan', 'Tanggal', 'Psn/Bed', 'Lebih', 'Klarifikasi Medis'], $rows, [2.1, 1.8, 1.4, 0.9, 0.7, 2.6], ['L', 'L', 'L', 'R', 'R', 'L'], 8);
    }

    // --- Tanda tangan ---
    $pdf->ensure(120);
    $bx = PuspitaPdf::W - $pdf->mR - 190;
    $by = $pdf->y() + 8;
    $pdf->textAt($bx, $by, 'Tasikmalaya, ' . formatTanggalIndo($today), 9, false, 'C', 190);
    $pdf->textAt($bx, $by + 13, 'Kepala Bidang PMU', 9, false, 'C', 190);
    $pdf->textAt($bx, $by + 78, '(______________________)', 9, true, 'C', 190);

    logAktivitas($pdo, (int)$_SESSION['user_id'], 'Ekspor laporan PDF', 'okupansi_harian', $judulLaporan . ' | ' . $labelPeriode);
    $pdf->download('laporan-puspita-' . $dari . '_' . $sampai);
}

/* ---------------- Tampilan ---------------- */
$q = function (array $ubah = []) use ($jenis, $fktpId, $wilayahPilih, $dari, $sampai) {
    return http_build_query(array_merge(['jenis' => $jenis, 'fktp_id' => $fktpId, 'wilayah_laporan' => $wilayahPilih, 'dari' => $dari, 'sampai' => $sampai], $ubah));
};
$bulanIni  = [date('Y-m-01'), date('Y-m-t')];
$bulanLalu = [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))];

$pageTitle = 'Laporan & Berita Acara';
include __DIR__ . '/includes/header.php';
?>

<style>
    /* ==========================================
       CSS MODERN ENTERPRISE LAPORAN (BERWARNA)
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
    
    .btn-primary-modern {
        display: inline-flex; align-items: center; justify-content: center; gap: 8px;
        padding: 12px 24px; border-radius: 8px; font-size: 15px; font-weight: 700;
        background: #1e293b; color: #ffffff; border: none; cursor: pointer;
        transition: all 0.2s; height: 46px; box-shadow: 0 4px 12px rgba(30,41,59,0.2);
    }
    .btn-primary-modern:hover { background: #0f172a; transform: translateY(-1px); }

    /* Tombol Arsip (History) */
    .archive-group { display: flex; gap: 12px; margin-left: auto; align-items: center; }
    .archive-btn {
        display: inline-flex; align-items: center; gap: 6px; padding: 10px 16px; border-radius: 8px;
        background: #ffffff; border: 1px solid #cbd5e1; color: #334155; font-size: 14px; font-weight: 700;
        cursor: pointer; transition: all 0.2s; text-decoration: none;
    }
    .archive-btn:hover { background: #f1f5f9; border-color: #94a3b8; }
    .archive-btn.active { background: #e0f2fe; border-color: #38bdf8; color: #0369a1; }
    .archive-icon { font-size: 16px; }

    /* Action Buttons */
    .action-bar { display: flex; gap: 12px; margin-bottom: 24px; }
    .btn-action {
        display: inline-flex; align-items: center; gap: 8px; padding: 12px 24px; border-radius: 8px;
        font-size: 14px; font-weight: 700; text-decoration: none; cursor: pointer; border: 2px solid transparent; transition: all 0.2s;
    }
    .btn-excel { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
    .btn-excel:hover { background: #d1fae5; }
    .btn-pdf { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
    .btn-pdf:hover { background: #fee2e2; }
    .btn-print { background: #f8fafc; color: #475569; border-color: #cbd5e1; }
    .btn-print:hover { background: #f1f5f9; }

    /* Kartu Indikator Mutu (BOR, ALOS, TOI, BTO) */
    .kpi-mutu-grid {
        display: grid; grid-template-columns: repeat(4, 1fr); gap: 14px; margin-bottom: 22px;
        font-family: Arial, sans-serif;
    }
    @media (max-width: 768px) { .kpi-mutu-grid { grid-template-columns: repeat(2, 1fr); } }
    .kpi-mutu-box {
        background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 10px; padding: 14px 16px;
        border-top: 3px solid #0284c7;
    }
    .kpi-mutu-lbl { font-size: 11px; font-weight: 800; color: #475569; text-transform: uppercase; letter-spacing: 0.4px; }
    .kpi-mutu-val { font-size: 24px; font-weight: 900; color: #0f172a; margin: 4px 0; }
    .kpi-mutu-sub { font-size: 11px; color: #64748b; line-height: 1.4; }

    /* Kertas Laporan (Workspace) */
    .report-workspace {
        background: #e2e8f0; padding: 40px; border-radius: 12px;
        display: flex; justify-content: center; border: 1px solid #cbd5e1;
    }
    .report-paper {
        background: #ffffff; width: 100%; max-width: 950px;
        padding: 60px; box-shadow: 0 20px 40px rgba(0,0,0,0.1); border-radius: 4px;
        color: #1e293b; font-family: "Times New Roman", Times, serif;
    }

    /* Kop Surat Berwarna */
    .r-kop { 
        display: flex; align-items: center; gap: 20px; 
        background: #f0f9ff; padding: 20px; border-radius: 8px;
        border-bottom: 4px solid #0284c7; margin-bottom: 8px; 
    }
    .r-kop-text h2 { font-family: "Helvetica Neue", Arial, sans-serif; font-size: 22px; font-weight: 800; color: #0369a1; margin: 0 0 6px 0; letter-spacing: 0.5px; }
    .r-kop-text p { font-family: Arial, sans-serif; font-size: 12px; color: #475569; margin: 0; line-height: 1.5; }

    /* Judul Laporan */
    .r-title { text-align: center; margin: 40px 0 32px 0; }
    .r-title h3 { font-family: Arial, sans-serif; font-size: 18px; font-weight: 800; color: #0f172a; margin: 0 0 8px 0; }
    .r-title small { display: block; font-size: 14px; color: #64748b; font-weight: 600; }

    /* Bagian Laporan */
    .r-section { margin-bottom: 32px; }
    .r-section h4 { font-family: Arial, sans-serif; font-size: 15px; font-weight: 800; color: #0f172a; margin: 0 0 16px 0; padding-bottom: 8px; border-bottom: 2px solid #cbd5e1; }

    /* Tabel Laporan (Berwarna) */
    .r-table { width: 100%; border-collapse: collapse; font-family: Arial, sans-serif; font-size: 13px; }
    .r-table th { padding: 12px 14px; text-align: left; font-weight: 800; color: #ffffff; background: #1e293b; }
    .r-table td { padding: 11px 14px; border-bottom: 1px solid #cbd5e1; color: #334155; }
    .r-table tr:last-child td { border-bottom: none; }
    .r-table .n { text-align: right; }
    
    .r-table tbody tr:nth-child(even) { background-color: #f8fafc; }
    .r-table tbody tr:hover { background-color: #e0f2fe; }
    
    .r-table tfoot td { background: #1e293b; color: #ffffff; font-weight: 800; border: none; }

    .text-bad { color: #dc2626; font-weight: 800; }
    .text-ok { color: #059669; font-weight: 800; }
    
    .bor-chip { display: inline-block; padding: 4px 10px; border-radius: 6px; font-weight: 800; }
    .bor-chip.over { background: #fee2e2; color: #b91c1c; }
    .bor-chip.warn { background: #fef3c7; color: #b45309; }
    .bor-chip.safe { background: #dcfce7; color: #166534; }

    /* Tanda Tangan & QR */
    .r-sign { margin-top: 60px; display: flex; justify-content: space-between; align-items: flex-end; }
    .r-sign-box { text-align: center; font-family: Arial, sans-serif; font-size: 14px; color: #1e293b; }
    .r-sign-space { height: 80px; }

    /* Footer Laporan */
    .r-footer { margin-top: 60px; padding-top: 20px; border-top: 1px solid #e2e8f0; text-align: center; font-family: Arial, sans-serif; font-size: 11px; color: #94a3b8; }

    /* Print Media Query */
    @media print {
        body { background: #fff; }
        .sp-noprint { display: none !important; }
        .report-workspace { background: none; padding: 0; border: none; }
        .report-paper { box-shadow: none; padding: 0; max-width: 100%; }
        .r-kop { background: transparent !important; border-bottom: 3px solid #0284c7 !important; -webkit-print-color-adjust: exact; }
        .r-table th { background: #1e293b !important; color: #fff !important; -webkit-print-color-adjust: exact; }
        .r-table tbody tr:nth-child(even) { background-color: #f8fafc !important; -webkit-print-color-adjust: exact; }
    }
</style>

<div class="page-wrap">

    <!-- Filter & Arsip -->
    <form method="get" class="filter-card sp-noprint">
        <?php if ($bolehWilayah): ?>
        <div class="filter-group">
            <label class="filter-label" for="jenis">Jenis Laporan</label>
            <select class="filter-control" id="jenis" name="jenis" data-autosubmit>
                <option value="fktp" <?= $jenis === 'fktp' ? 'selected' : '' ?>>Per FKTP (Berita Acara)</option>
                <option value="wilayah" <?= $jenis === 'wilayah' ? 'selected' : '' ?>>Rekap per Wilayah</option>
            </select>
        </div>
        <?php endif; ?>
        
        <?php if ($jenis === 'fktp' && isUserBpjs()): ?>
        <div class="filter-group" style="flex: 2;">
            <label class="filter-label" for="fktp_id">FKTP</label>
            <select class="filter-control" id="fktp_id" name="fktp_id" data-autosubmit>
                <?php foreach ($opsiFktp as $o): ?>
                    <option value="<?= (int)$o['id'] ?>" <?= $fktpId === (int)$o['id'] ? 'selected' : '' ?>><?= e($o['nama_fktp']) ?> &mdash; <?= e($o['wilayah']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php elseif ($jenis === 'wilayah'): ?>
        <div class="filter-group" style="flex: 2;">
            <label class="filter-label" for="wl">Wilayah</label>
            <select class="filter-control" id="wl" name="wilayah_laporan" data-autosubmit>
                <option value="">Semua wilayah</option>
                <?php foreach (WILAYAH_LIST as $w): ?><option value="<?= e($w) ?>" <?= $wilayahPilih === $w ? 'selected' : '' ?>><?= e($w) ?></option><?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        
        <div class="filter-group">
            <label class="filter-label" for="dari">Dari Tanggal</label>
            <input class="filter-control" type="date" id="dari" name="dari" value="<?= e($dari) ?>" max="<?= e($today) ?>">
        </div>
        
        <div class="filter-group">
            <label class="filter-label" for="sampai">Sampai Tanggal</label>
            <input class="filter-control" type="date" id="sampai" name="sampai" value="<?= e($sampai) ?>">
        </div>
        
        <div>
            <button type="submit" class="btn-primary-modern">Tampilkan</button>
        </div>
        
        <!-- Tombol Arsip (History) -->
        <div class="archive-group">
            <a href="?<?= e($q(['dari' => $bulanIni[0], 'sampai' => $bulanIni[1]])) ?>" class="archive-btn <?= ($dari === $bulanIni[0] && $sampai === $bulanIni[1]) ? 'active' : '' ?>">
                <span class="archive-icon">📄</span> Bulan Ini
            </a>
            <a href="?<?= e($q(['dari' => $bulanLalu[0], 'sampai' => $bulanLalu[1]])) ?>" class="archive-btn <?= ($dari === $bulanLalu[0] && $sampai === $bulanLalu[1]) ? 'active' : '' ?>">
                <span class="archive-icon">🗄️</span> Bulan Lalu
            </a>
        </div>
    </form>

    <?php if (!$baris): ?>
        <div style="background:#fffbeb; color:#b45309; padding:24px; border-radius:12px; border:1px solid #fde68a; font-weight:600; font-size:16px;">Tidak ada data ruangan untuk pilihan ini.</div>
    <?php else: ?>

    <!-- Action Bar -->
    <div class="action-bar sp-noprint">
        <a class="btn-action btn-excel" href="?<?= e($q(['export' => 1])) ?>">Ekspor Excel (.xlsx)</a>
        <a class="btn-action btn-pdf" href="?<?= e($q(['pdf' => 1])) ?>">Unduh PDF</a>
        <button type="button" class="btn-action btn-print" onclick="window.print()">Cetak Dokumen</button>
    </div>

    <!-- Area Kertas Laporan -->
    <div class="report-workspace">
        <article class="report-paper">
            
            <!-- KOP SURAT BERWARNA -->
            <header class="r-kop">
                <img src="assets/img/logo_1793147320.jpg" alt="Logo BPJS" style="width: 85px; height: 85px; object-fit: contain; border-radius: 8px; mix-blend-mode: multiply;">
                <div class="r-kop-text">
                    <h2>BPJS Kesehatan Cabang Tasikmalaya</h2>
                    <p>
                        Jl. Tanuwijaya No. 9, Tasikmalaya 46113 - Jawa Barat<br>
                        Telp. +62 65332314, Fax. +62 65328810<br>
                        Email: kc-tasikmalaya@bpjs-kesehatan.go.id &middot; Web: www.bpjs-kesehatan.go.id
                    </p>
                </div>
            </header>
            <div style="width: 100%; height: 2px; background: #d97706; margin-bottom: 30px;"></div>

            <div class="r-title">
                <h3><?= e($judulLaporan) ?></h3>
                <small>Periode <?= e($labelPeriode) ?> (<?= $jumlahHari ?> hari)</small>
            </div>

            <!-- BAGIAN 1: INDIKATOR PELAYANAN RAWAT INAP (BOR, ALOS, TOI, BTO) -->
            <div class="r-section">
                <h4>1. Indikator Mutu &amp; Rekapitulasi Okupansi Rawat Inap</h4>

                <div class="kpi-mutu-grid">
                    <div class="kpi-mutu-box" style="border-top-color:#0284c7;">
                        <div class="kpi-mutu-lbl">BOR (Okupansi)</div>
                        <div class="kpi-mutu-val"><?= fmtAngka($borTotal, 1) ?>%</div>
                        <div class="kpi-mutu-sub">Ideal: 60% – 85%<br><?= fmtAngka($total['pasien_hari']) ?> / <?= fmtAngka($total['bed_hari']) ?> bed-hari</div>
                    </div>
                    <div class="kpi-mutu-box" style="border-top-color:#059669;">
                        <div class="kpi-mutu-lbl">ALOS (Lama Rawat)</div>
                        <div class="kpi-mutu-val"><?= $alosVal !== null ? fmtAngka($alosVal, 1) . ' hr' : '—' ?></div>
                        <div class="kpi-mutu-sub">Rata-rata hari rawat<br><?= $pasienKeluarTotal > 0 ? "{$pasienKeluarTotal} pasien keluar ({$pasienPulangTotal} plg, {$pasienDirujukTotal} rjk)" : 'Menunggu data pasien keluar' ?></div>
                    </div>
                    <div class="kpi-mutu-box" style="border-top-color:#d97706;">
                        <div class="kpi-mutu-lbl">TOI (Bed Kosong)</div>
                        <div class="kpi-mutu-val"><?= $toiVal !== null ? fmtAngka($toiVal, 1) . ' hr' : '—' ?></div>
                        <div class="kpi-mutu-sub">Ideal: 1 – 3 hari<br>Rata-rata jeda bed kosong</div>
                    </div>
                    <div class="kpi-mutu-box" style="border-top-color:#6366f1;">
                        <div class="kpi-mutu-lbl">BTO (Perputaran)</div>
                        <div class="kpi-mutu-val"><?= $btoVal !== null ? fmtAngka($btoVal, 1) . 'x' : '—' ?></div>
                        <div class="kpi-mutu-sub">Frekuensi pakai kasur<br>Kapasitas <?= fmtAngka($total['bed']) ?> tempat tidur</div>
                    </div>
                </div>

                <table class="r-table">
                    <thead><tr><th>FKTP</th><th>Ruangan</th><th class="n">Total Bed</th><th class="n">Pasien-Hari</th><th class="n">BOR</th><th class="n">Hari Irisan</th><th class="n">Kelengkapan</th></tr></thead>
                    <tbody><tr>
                        <td><?= $total['fktp'] ?></td><td><?= $total['ruangan'] ?></td><td class="n"><?= fmtAngka($total['bed']) ?></td>
                        <td class="n"><?= fmtAngka($total['pasien_hari']) ?></td><td class="n"><strong><?= fmtAngka($borTotal, 1) ?>%</strong></td>
                        <td class="n <?= $total['hari_irisan'] > 0 ? 'text-bad' : '' ?>"><?= fmtAngka($total['hari_irisan']) ?></td><td class="n"><?= fmtAngka($kelengkapan, 1) ?>%</td>
                    </tr></tbody>
                </table>
            </div>

            <?php if ($jenis === 'wilayah'): ?>
                <div class="r-section">
                    <h4>2. Rekap per Wilayah dan FKTP</h4>
                    <table class="r-table">
                        <thead><tr><th>Wilayah / FKTP</th><th class="n">Ruang</th><th class="n">Bed</th><th class="n">Pasien-Hari</th><th class="n">BOR</th><th class="n">Hari Irisan</th><th class="n">Pending</th></tr></thead>
                        <tbody>
                        <?php foreach (WILAYAH_LIST as $w): if (!isset($perWilayah[$w])) continue; $pw = $perWilayah[$w]; ?>
                            <tr style="background:#e2e8f0; font-weight:800;"><td><?= e($w) ?> <span style="color:#475569; font-weight:600;">(<?= $pw['fktp'] ?> FKTP)</span></td><td class="n"><?= $pw['ruangan'] ?></td><td class="n"><?= fmtAngka($pw['bed']) ?></td><td class="n"><?= fmtAngka($pw['pasien_hari']) ?></td><td class="n"><?= fmtAngka(hitungBOR($pw['pasien_hari'], $pw['bed_hari']), 1) ?>%</td><td class="n"><?= fmtAngka($pw['hari_irisan']) ?></td><td class="n"><?= fmtAngka($pw['pending']) ?></td></tr>
                            <?php foreach ($perFktp as $pf): if ($pf['info']['wilayah'] !== $w) continue; $a = $pf['agr']; $bor = hitungBOR($a['pasien_hari'], $a['bed_hari']); ?>
                            <tr><td style="padding-left:32px; color:#475569;"><?= e($pf['info']['nama_fktp']) ?></td><td class="n"><?= $a['ruangan'] ?></td><td class="n"><?= fmtAngka($a['bed']) ?></td><td class="n"><?= fmtAngka($a['pasien_hari']) ?></td>
                                <td class="n"><span class="bor-chip <?= $bor > 100 ? 'over' : ($bor > 85 ? 'warn' : 'safe') ?>"><?= $a['bed_hari'] > 0 ? fmtAngka($bor, 1) . '%' : '—' ?></span></td>
                                <td class="n <?= $a['hari_irisan'] > 0 ? 'text-bad' : '' ?>"><?= fmtAngka($a['hari_irisan']) ?></td><td class="n"><?= fmtAngka($a['pending']) ?></td></tr>
                            <?php endforeach; ?>
                        <?php endforeach; ?>
                        </tbody>
                        <tfoot><tr><td>TOTAL</td><td class="n"><?= $total['ruangan'] ?></td><td class="n"><?= fmtAngka($total['bed']) ?></td><td class="n"><?= fmtAngka($total['pasien_hari']) ?></td><td class="n"><?= fmtAngka($borTotal, 1) ?>%</td><td class="n"><?= fmtAngka($total['hari_irisan']) ?></td><td class="n"><?= fmtAngka($total['pending']) ?></td></tr></tfoot>
                    </table>
                </div>
            <?php else: ?>
                <div class="r-section">
                    <h4>2. Rincian per Ruangan</h4>
                    <table class="r-table">
                        <thead><tr><th>Ruangan</th><th class="n">Bed</th><th class="n">Hari Terdata</th><th class="n">Pasien-Hari</th><th class="n">BOR</th><th class="n">Puncak</th><th class="n">Hari Irisan</th></tr></thead>
                        <tbody>
                        <?php foreach ($baris as $r): $bh = (int)$r['hari_data'] * (int)$r['kapasitas_bed']; $bor = $bh > 0 ? $r['pasien_hari'] / $bh * 100 : 0; ?>
                            <tr><td style="font-weight:700;"><?= e($r['nama_ruangan']) ?></td><td class="n"><?= (int)$r['kapasitas_bed'] ?></td><td class="n"><?= (int)$r['hari_data'] ?>/<?= $jumlahHari ?></td><td class="n"><?= fmtAngka($r['pasien_hari']) ?></td>
                                <td class="n"><span class="bor-chip <?= $bor > 100 ? 'over' : ($bor > 85 ? 'warn' : 'safe') ?>"><?= $bh > 0 ? fmtAngka($bor, 1) . '%' : '—' ?></span></td>
                                <td class="n"><?= (int)$r['puncak'] ?></td><td class="n <?= $r['hari_irisan'] > 0 ? 'text-bad' : '' ?>"><?= (int)$r['hari_irisan'] ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <div class="r-section">
                <h4>3. Berita Acara Verifikasi Klaim</h4>
                <p style="font-size:14px; line-height:1.6; color:#334155; margin-bottom:16px;">Pada hari ini, <strong><?= e(formatTanggalIndo($today)) ?></strong>, sistem PUSPITA telah melakukan perhitungan otomatis atas data okupansi rawat inap periode <strong><?= e($labelPeriode) ?></strong> dengan hasil sebagai berikut:</p>
                <table class="r-table">
                    <tbody>
                        <tr><td>Total pasien-hari tercatat</td><td class="n"><strong><?= fmtAngka($total['pasien_hari']) ?></strong></td></tr>
                        <tr><td>Status layak (pasien-hari dalam kapasitas bed)</td><td class="n"><span class="bor-chip safe" style="background:transparent; padding:0; color:#059669;"><?= fmtAngka($total['layak']) ?></span></td></tr>
                        <tr><td>Status pending (pasien-hari melebihi kapasitas / irisan)</td><td class="n"><span class="bor-chip over" style="background:transparent; padding:0; color:#dc2626;"><?= fmtAngka($total['pending']) ?></span></td></tr>
                        <tr><td>Persentase layak</td><td class="n"><strong><?= $total['pasien_hari'] > 0 ? fmtAngka($total['layak'] / $total['pasien_hari'] * 100, 1) : '0' ?>%</strong></td></tr>
                    </tbody>
                </table>
                <p style="font-size:12px; color:#64748b; margin-top:16px; font-style:italic;">Dasar perhitungan: pasien-hari layak = jumlah pasien harian yang tidak melebihi kapasitas bed ruangan; pending = kelebihan pasien di atas kapasitas pada hari yang sama. Data yang belum diinput tidak dihitung.</p>
            </div>

            <?php if ($irisanRows): ?>
            <div class="r-section">
                <h4>4. Daftar Tanggal Irisan &amp; Klarifikasi Audit<?= count($irisanRows) >= 500 ? ' (500 baris pertama)' : '' ?></h4>
                <table class="r-table">
                    <thead>
                        <tr>
                            <th>FKTP</th>
                            <th>Ruangan</th>
                            <th>Tanggal</th>
                            <th class="n">Pasien</th>
                            <th class="n">Bed</th>
                            <th class="n">Lebih</th>
                            <th>Klarifikasi / Alasan Medis</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($irisanRows as $x): ?>
                        <tr>
                            <td><?= e($x['nama_fktp']) ?></td>
                            <td><?= e($x['nama_ruangan']) ?></td>
                            <td style="white-space:nowrap;"><?= e(formatTanggalIndo($x['tanggal'], true)) ?></td>
                            <td class="n"><?= (int)$x['jumlah_pasien'] ?></td>
                            <td class="n"><?= (int)$x['kapasitas_bed'] ?></td>
                            <td class="n text-bad">+<?= (int)$x['irisan'] ?></td>
                            <td style="font-size:12px; color:#1e293b;">
                                <?= $x['klarifikasi_irisan'] ? e($x['klarifikasi_irisan']) : '<span style="color:#94a3b8; font-style:italic;">Belum ada catatan klarifikasi</span>' ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>

            <!-- Tanda Tangan & QR Code -->
            <div class="r-sign">
                <div style="text-align: center;">
                    <div id="qr-validasi" style="display: inline-block; padding: 10px; background: #fff; border: 1px solid #cbd5e1; border-radius: 8px;"></div>
                    <div style="font-family: Arial; font-size: 10px; color: #64748b; margin-top: 8px; font-weight: 700;">
                        Scan untuk Validasi
                    </div>
                </div>

                <div class="r-sign-box">
                    <p>Tasikmalaya, <?= e(formatTanggalIndo($today)) ?><br>Kepala Bidang PMU</p>
                    <div class="r-sign-space"></div>
                    <p><strong>(______________________)</strong></p>
                </div>
            </div>

            <footer class="r-footer">
                Dokumen dihasilkan otomatis oleh PUSPITA &middot; <?= e(date('d-m-Y H:i')) ?> &middot; <?= e($_SESSION['nama_lengkap'] ?? '') ?>
            </footer>
        </article>
    </div>

    <?php endif; ?>
</div>

<!-- Script Generate QR Code -->
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script>
    document.addEventListener("DOMContentLoaded", function() {
        var qrContainer = document.getElementById("qr-validasi");
        if (qrContainer) {
            var urlDokumen = window.location.href; 
            new QRCode(qrContainer, {
                text: urlDokumen,
                width: 80,
                height: 80,
                colorDark : "#1e293b",
                colorLight : "#ffffff",
                correctLevel : QRCode.CorrectLevel.H
            });
        }
    });
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>