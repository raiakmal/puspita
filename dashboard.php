<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

requireLogin();
$pdo = getConnection();

/* ==================================================================
 * PROSES POST: CATAT LOG PENGIRIMAN EMAIL RESMI (KHUSUS BPJS)
 * ================================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aksi'] ?? '') === 'kirim_email_log') {
    csrfVerify();
    $penerima = trim((string)($_POST['email_to'] ?? ''));
    $subjek   = trim((string)($_POST['email_subject'] ?? ''));
    $uid      = (int)($_SESSION['user_id'] ?? 0);

    if ($subjek !== '') {
        logAktivitas($pdo, $uid, 'Mengirim Korespondensi Email', 'fktp', "Tujuan: {$penerima} | Subjek: {$subjek}");
        setFlash('success', 'Korespondensi email berhasil dicatat ke Log Aktivitas sistem.');
    }
    header('Location: dashboard.php');
    exit;
}

/* ==================================================================
 * LOGIKA PHP UTAMA (MENDUKUNG MODE BPJS & MODE FKTP)
 * ================================================================== */
[$sc, $sp] = fktpScope('f');
$fromOkupansi = 'FROM okupansi_harian o
                 JOIN ruangan r ON r.id = o.ruangan_id
                 JOIN fktp f    ON f.id = r.fktp_id';

$bulan = inputInt($_GET, 'bulan', 0, 0, 12);
$tahun = inputInt($_GET, 'tahun', 0, 0, 2100);
if ($bulan < 1 || $tahun < 2000) {
    $st = $pdo->prepare("SELECT MAX(o.tanggal) {$fromOkupansi} WHERE 1=1 {$sc}");
    $st->execute($sp);
    $tglTerbaru = $st->fetchColumn();
    $ref   = $tglTerbaru ? strtotime($tglTerbaru) : time();
    $bulan = (int)date('n', $ref);
    $tahun = (int)date('Y', $ref);
}
$awal  = sprintf('%04d-%02d-01', $tahun, $bulan);
$akhir = date('Y-m-t', strtotime($awal));
$jumlahHari = (int)date('t', strtotime($awal));

$st = $pdo->prepare("SELECT COUNT(DISTINCT f.id) AS total_fktp, COUNT(r.id) AS total_ruangan, COALESCE(SUM(r.kapasitas_bed), 0) AS total_bed FROM fktp f LEFT JOIN ruangan r ON r.fktp_id = f.id WHERE 1=1 {$sc}");
$st->execute($sp);
$struktur = $st->fetch();

$st = $pdo->prepare("SELECT COALESCE(SUM(o.jumlah_pasien), 0) AS pasien_hari, COALESCE(SUM(r.kapasitas_bed), 0) AS bed_hari, COALESCE(SUM(o.status = 'irisan'), 0) AS hari_irisan, MAX(o.tanggal) AS tgl_terakhir {$fromOkupansi} WHERE o.tanggal BETWEEN ? AND ? {$sc}");
$st->execute(array_merge([$awal, $akhir], $sp));
$periode = $st->fetch();
$borRata = hitungBOR($periode['pasien_hari'], $periode['bed_hari']);
$tglAkhirData = $periode['tgl_terakhir'];

$pasienTerakhir = 0; $ruanganOver = 0; $fktpOver = 0; $fktpWaspada = 0;
if ($tglAkhirData) {
    $st = $pdo->prepare("SELECT COALESCE(SUM(o.jumlah_pasien), 0) {$fromOkupansi} WHERE o.tanggal = ? {$sc}");
    $st->execute(array_merge([$tglAkhirData], $sp));
    $pasienTerakhir = (int)$st->fetchColumn();

    $st = $pdo->prepare("SELECT COUNT(*) AS ruangan, COUNT(DISTINCT f.id) AS fktp {$fromOkupansi} WHERE o.tanggal = ? AND o.status = 'irisan' {$sc}");
    $st->execute(array_merge([$tglAkhirData], $sp));
    $over = $st->fetch();
    $ruanganOver = (int)$over['ruangan'];
    $fktpOver    = (int)$over['fktp'];

    if (isUserBpjs()) {
        $stWaspada = $pdo->prepare("
            SELECT COUNT(*) FROM (
                SELECT f.id, SUM(o.jumlah_pasien) AS p, SUM(r.kapasitas_bed) AS b, SUM(o.status = 'irisan') AS ir
                {$fromOkupansi}
                WHERE o.tanggal = ? {$sc}
                GROUP BY f.id
                HAVING b > 0 AND (p / b * 100) >= 85 AND ir = 0
            ) sub
        ");
        $stWaspada->execute(array_merge([$tglAkhirData], $sp));
        $fktpWaspada = (int)$stWaspada->fetchColumn();
    }
}

/* Tren Harian & Sparkline */
$st = $pdo->prepare("SELECT DAY(o.tanggal) AS hari, SUM(o.jumlah_pasien) AS pasien, SUM(r.kapasitas_bed) AS bed {$fromOkupansi} WHERE o.tanggal BETWEEN ? AND ? {$sc} GROUP BY o.tanggal ORDER BY o.tanggal");
$st->execute(array_merge([$awal, $akhir], $sp));
$tren = [];
foreach ($st->fetchAll() as $row) { $tren[(int)$row['hari']] = hitungBOR($row['pasien'], $row['bed']); }
$skalaTren = max(100, $tren ? max($tren) : 100);

$sparklinePoints = [];
if (!empty($tren)) {
    $maxVal = max($tren); $minVal = min($tren);
    $range = max(1, $maxVal - $minVal);
    $xStep = 100 / max(1, count($tren) - 1);
    $i = 0;
    foreach ($tren as $v) {
        $x = round($i * $xStep, 1);
        $y = 30 - (($v - $minVal) / $range * 20);
        $sparklinePoints[] = "$x,$y";
        $i++;
    }
}
$sparklineSvg = '<svg viewBox="0 0 100 30" preserveAspectRatio="none" style="width: 100%; height: 40px; stroke: var(--sp-primary); stroke-width: 2; fill: none;"><polyline points="' . implode(' ', $sparklinePoints) . '"/></svg>';

/* ==================================================================
 * DATA KHUSUS MODE FKTP (RUANGAN INTERNAL, STATUS HARI INI & PROFIL)
 * ================================================================== */
$profilFktpSaya = null;
$ruanganFktpList = [];
$sudahInputHariIni = false;
$hariIniStr = date('Y-m-d');

if (isUserFktp()) {
    $myFktpId = (int)($_SESSION['fktp_id'] ?? 0);
    $stMy = $pdo->prepare("SELECT * FROM fktp WHERE id = ? LIMIT 1");
    $stMy->execute([$myFktpId]);
    $profilFktpSaya = $stMy->fetch(PDO::FETCH_ASSOC);

    /* Cek apakah sudah input untuk tanggal hari ini */
    $stCekToday = $pdo->prepare("SELECT COUNT(*) FROM okupansi_harian o JOIN ruangan r ON r.id = o.ruangan_id WHERE r.fktp_id = ? AND o.tanggal = ?");
    $stCekToday->execute([$myFktpId, $hariIniStr]);
    $sudahInputHariIni = ((int)$stCekToday->fetchColumn() > 0);

    /* Okupansi per Ruangan pada tanggal data terakhir */
    $tglRefRuang = $tglAkhirData ?: $hariIniStr;
    $stRuang = $pdo->prepare("
        SELECT 
            r.*,
            COALESCE(o.jumlah_pasien, 0) AS pasien_terakhir,
            o.status AS status_terakhir
        FROM ruangan r
        LEFT JOIN okupansi_harian o ON o.ruangan_id = r.id AND o.tanggal = ?
        WHERE r.fktp_id = ?
        ORDER BY r.nama_ruangan ASC
    ");
    $stRuang->execute([$tglRefRuang, $myFktpId]);
    $ruanganFktpList = $stRuang->fetchAll(PDO::FETCH_ASSOC);
}

/* ==================================================================
 * DATA KHUSUS MODE BPJS (AGREGASI SELURUH WILAYAH)
 * ================================================================== */
$borPerFktp = [];
$perWilayah = [];
$donutBg = '';
$totalFktpWilayah = 0;
$warnaWilayah = ['Kota Tasikmalaya' => '#1c3f73', 'Kabupaten Tasikmalaya' => '#b8913a', 'Kabupaten Garut' => '#8fa3bf'];
$fktpIrisan = [];
$borWilayah = [];
$kepatuhan = ['total' => 0, 'sudah' => 0, 'belum' => []];
$listEmailsBelum = [];
$top5Patuh = [];
$hariBerjalan = $tglAkhirData
    ? max(1, (int)date('j', strtotime($tglAkhirData)))
    : (($tahun == (int)date('Y') && $bulan == (int)date('n')) ? max(1, (int)date('j')) : $jumlahHari);

if (isUserBpjs()) {
    $st = $pdo->prepare("SELECT f.id, f.nama_fktp, SUM(o.jumlah_pasien) AS pasien, SUM(r.kapasitas_bed) AS bed {$fromOkupansi} WHERE o.tanggal BETWEEN ? AND ? {$sc} GROUP BY f.id, f.nama_fktp HAVING SUM(r.kapasitas_bed) > 0 ORDER BY (SUM(o.jumlah_pasien) / SUM(r.kapasitas_bed)) DESC, f.nama_fktp LIMIT 10");
    $st->execute(array_merge([$awal, $akhir], $sp));
    $borPerFktp = $st->fetchAll();

    $st = $pdo->prepare("SELECT f.wilayah, COUNT(*) AS n FROM fktp f WHERE 1=1 {$sc} GROUP BY f.wilayah");
    $st->execute($sp);
    $perWilayah = array_column($st->fetchAll(), 'n', 'wilayah');
    $totalFktpWilayah = array_sum($perWilayah);
    $gradasi = []; $kumulatif = 0.0;
    foreach (WILAYAH_LIST as $w) {
        $n = (int)($perWilayah[$w] ?? 0);
        if ($n === 0) continue;
        $mulai = $kumulatif;
        $kumulatif += $n / $totalFktpWilayah * 100;
        $gradasi[] = $warnaWilayah[$w] . ' ' . round($mulai, 3) . '% ' . round($kumulatif, 3) . '%';
    }
    $donutBg = $gradasi ? 'conic-gradient(' . implode(', ', $gradasi) . ')' : 'conic-gradient(#cbd5e1 0 100%)';

    $st = $pdo->prepare("SELECT f.nama_fktp, f.wilayah, COUNT(DISTINCT r.id) AS ruangan, COUNT(*) AS hari_irisan {$fromOkupansi} WHERE o.tanggal BETWEEN ? AND ? AND o.status = 'irisan' {$sc} GROUP BY f.id, f.nama_fktp, f.wilayah ORDER BY hari_irisan DESC, f.nama_fktp LIMIT 8");
    $st->execute(array_merge([$awal, $akhir], $sp));
    $fktpIrisan = $st->fetchAll();

    $st = $pdo->prepare("SELECT f.wilayah, COUNT(DISTINCT f.id) AS fktp, SUM(o.jumlah_pasien) AS pasien, SUM(r.kapasitas_bed) AS bed, COALESCE(SUM(o.status = 'irisan'), 0) AS irisan {$fromOkupansi} WHERE o.tanggal BETWEEN ? AND ? {$sc} GROUP BY f.wilayah");
    $st->execute(array_merge([$awal, $akhir], $sp));
    foreach ($st->fetchAll() as $row) $borWilayah[$row['wilayah']] = $row;

    if ($tglAkhirData) {
        $st = $pdo->prepare("SELECT f.id, f.kode_fktp, f.nama_fktp, f.wilayah, f.email, EXISTS(SELECT 1 FROM okupansi_harian o JOIN ruangan r2 ON r2.id = o.ruangan_id WHERE r2.fktp_id = f.id AND o.tanggal = ?) AS sudah FROM fktp f WHERE EXISTS(SELECT 1 FROM ruangan r WHERE r.fktp_id = f.id) {$sc} ORDER BY f.nama_fktp");
        $st->execute(array_merge([$tglAkhirData], $sp));
        foreach ($st->fetchAll() as $row) {
            $kepatuhan['total']++;
            if ((int)$row['sudah'] === 1) {
                $kepatuhan['sudah']++;
            } else {
                $kepatuhan['belum'][] = $row;
                if (!empty($row['email']) && filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {
                    $listEmailsBelum[] = $row['email'];
                } else {
                    $slugKode = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $row['kode_fktp'] ?? 'fktp'));
                    $listEmailsBelum[] = $slugKode . '@fktp-bpjs.id';
                }
            }
        }
    }

    $stTopPatuh = $pdo->prepare("
        SELECT 
            f.id, f.kode_fktp, f.nama_fktp, f.wilayah,
            COUNT(DISTINCT o.tanggal) AS hari_input,
            ROUND(LEAST(100, (COUNT(DISTINCT o.tanggal) / ?) * 100), 0) AS skor_kepatuhan
        FROM fktp f
        LEFT JOIN ruangan r ON r.fktp_id = f.id
        LEFT JOIN okupansi_harian o ON o.ruangan_id = r.id AND o.tanggal BETWEEN ? AND ?
        WHERE EXISTS (SELECT 1 FROM ruangan r2 WHERE r2.fktp_id = f.id) {$sc}
        GROUP BY f.id, f.kode_fktp, f.nama_fktp, f.wilayah
        ORDER BY skor_kepatuhan DESC, hari_input DESC, f.nama_fktp ASC
        LIMIT 5
    ");
    $stTopPatuh->execute(array_merge([$hariBerjalan, $awal, $akhir], $sp));
    $top5Patuh = $stTopPatuh->fetchAll(PDO::FETCH_ASSOC);
}
$pctPatuh = $kepatuhan['total'] > 0 ? $kepatuhan['sudah'] / $kepatuhan['total'] * 100 : 0;

/* ==================================================================
 * DATA PETA INTERAKTIF (UNTUK BPJS & JEJARING RUJUKAN FKTP)
 * ================================================================== */
$tglAcuanPeta = $tglAkhirData ?: date('Y-m-d');
$stPeta = $pdo->prepare("
    SELECT 
        f.*,
        COALESCE(SUM(CASE WHEN o.tanggal = ? AND o.status = 'irisan' THEN 1 ELSE 0 END), 0) AS jml_irisan,
        COALESCE(SUM(CASE WHEN o.tanggal = ? THEN o.jumlah_pasien ELSE 0 END), 0) AS pasien_hari_ini,
        COALESCE((SELECT SUM(r2.kapasitas_bed) FROM ruangan r2 WHERE r2.fktp_id = f.id), 0) AS total_bed
    FROM fktp f
    LEFT JOIN ruangan r ON r.fktp_id = f.id
    LEFT JOIN okupansi_harian o ON o.ruangan_id = r.id AND o.tanggal = ?
    GROUP BY f.id
    ORDER BY f.wilayah, f.nama_fktp
");
$stPeta->execute([$tglAcuanPeta, $tglAcuanPeta, $tglAcuanPeta]);
$rawPetaFktp = $stPeta->fetchAll(PDO::FETCH_ASSOC);

$pusatGpsWilayah = [
    'Kota Tasikmalaya'      => ['lat' => -7.3274, 'lng' => 108.2207, 'rLat' => 0.032, 'rLng' => 0.038],
    'Kabupaten Tasikmalaya' => ['lat' => -7.3650, 'lng' => 108.1350, 'rLat' => 0.145, 'rLng' => 0.165],
    'Kabupaten Garut'       => ['lat' => -7.2279, 'lng' => 107.9087, 'rLat' => 0.145, 'rLng' => 0.155],
];

$mapMarkersJson = [];
$listIrisanPeta = [];
$gpsCounter = [];
$wilayahAktifBpjs = wilayahAktif();
$myFktpIdActive = isUserFktp() ? (int)($_SESSION['fktp_id'] ?? 0) : 0;

foreach ($rawPetaFktp as $fktp) {
    $wil = $fktp['wilayah'] ?? 'Kota Tasikmalaya';
    if (isUserBpjs() && $wilayahAktifBpjs && $wil !== $wilayahAktifBpjs) {
        continue;
    }

    $pusat = $pusatGpsWilayah[$wil] ?? ['lat' => -7.3274, 'lng' => 108.2207, 'rLat' => 0.04, 'rLng' => 0.04];
    $n = $gpsCounter[$wil] ?? 0;
    $gpsCounter[$wil] = $n + 1;

    $dbLat = $fktp['latitude'] ?? ($fktp['lat'] ?? null);
    $dbLng = $fktp['longitude'] ?? ($fktp['lng'] ?? null);

    if (!empty($dbLat) && !empty($dbLng)) {
        $lat = (float)$dbLat;
        $lng = (float)$dbLng;
    } else {
        $angle = $n * 2.39996323;
        $dist = min(0.9, sqrt(($n + 0.5) / 38));
        $lat = round($pusat['lat'] + sin($angle) * ($pusat['rLat'] * $dist), 5);
        $lng = round($pusat['lng'] + cos($angle) * ($pusat['rLng'] * $dist), 5);
    }

    $isIrisan = (int)$fktp['jml_irisan'] > 0;
    $pasienNow = (int)$fktp['pasien_hari_ini'];
    $bedNow    = (int)$fktp['total_bed'];
    $sisaBed   = max(0, $bedNow - $pasienNow);
    $borHarian = hitungBOR($pasienNow, $bedNow);

    $slugKode = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $fktp['kode_fktp'] ?? 'fktp'));
    $defaultEmail = !empty($fktp['email']) ? $fktp['email'] : ($slugKode . '@fktp-bpjs.id');

    $itemData = [
        'id'       => (int)$fktp['id'],
        'kode'     => $fktp['kode_fktp'] ?? '-',
        'nama'     => $fktp['nama_fktp'],
        'wilayah'  => $wil,
        'email'    => $defaultEmail,
        'telepon'  => $fktp['telepon'] ?? '',
        'lat'      => $lat,
        'lng'      => $lng,
        'irisan'   => (int)$fktp['jml_irisan'],
        'pasien'   => $pasienNow,
        'bed'      => $bedNow,
        'sisa_bed' => $sisaBed,
        'bor'      => fmtAngka($borHarian, 1),
        'is_self'  => ((int)$fktp['id'] === $myFktpIdActive)
    ];

    $mapMarkersJson[] = $itemData;
    if ($isIrisan && isUserBpjs()) {
        $listIrisanPeta[] = $itemData;
    }
}

$jam = (int)date('G');
$sapaan = $jam < 11 ? 'Selamat Pagi' : ($jam < 15 ? 'Selamat Siang' : ($jam < 19 ? 'Selamat Sore' : 'Selamat Malam'));
$wilayahLabel = wilayahAktif() ?? 'Semua Wilayah';
$tahunMin = min($tahun, (int)date('Y') - 3);
$tahunMax = max($tahun, (int)date('Y'));
$tglAcuanFormatted = $tglAkhirData ? formatTanggalIndo($tglAkhirData) : '-';

$pageTitle = 'Dashboard';
include __DIR__ . '/includes/header.php';
?>

<!-- LEAFLET CSS & JS -->
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="" />
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>

<style>
    .dash-wrap { max-width: 1400px; margin: 0 auto; padding-bottom: 20px; }
    
    /* Header Area */
    .dash-head { display: flex; justify-content: space-between; align-items: center; margin-bottom: 24px; flex-wrap: wrap; gap: 16px; }
    .dash-title { font-size: 22px; font-weight: 800; color: var(--sp-text-main); margin: 0; letter-spacing: -0.5px; }
    .dash-sub { font-size: 13px; color: var(--sp-text-muted); margin-top: 4px; font-weight: 500; }
    
    .dash-filter { display: flex; gap: 8px; }
    .dash-filter select {
        border: 1px solid var(--sp-border-card); background: var(--sp-bg-main); padding: 8px 32px 8px 12px; border-radius: 8px;
        font-size: 13px; font-weight: 600; color: var(--sp-text-main); outline: none; cursor: pointer;
        appearance: none;
        background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 24 24' stroke='%2364748b'%3E%3Cpath stroke-linecap='round' stroke-linejoin='round' stroke-width='2' d='M19 9l-7 7-7-7'%3E%3C/path%3E%3C/svg%3E");
        background-repeat: no-repeat; background-position: right 8px center; background-size: 14px;
    }

    /* Alert & Banner Aksi FKTP */
    .dash-alerts-stack { display: flex; flex-direction: column; gap: 10px; margin-bottom: 24px; }
    .dash-alert { 
        background: #eff6ff; border: 1px solid #bfdbfe; border-left: 4px solid var(--sp-primary); 
        padding: 16px 20px; border-radius: 10px; 
        display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px;
        color: #1e3a8a; font-size: 13px; font-weight: 500; 
    }
    .dash-alert.warn { background: #fffbeb; border-color: #fde68a; border-left-color: #d97706; color: #92400e; }
    .dash-alert.ok   { background: #f0fdf4; border-color: #bbf7d0; border-left-color: #16a34a; color: #166534; }
    [data-theme="dark"] .dash-alert { background: #1e3a8a; border-color: #1e40af; color: #eff6ff; }
    [data-theme="dark"] .dash-alert.warn { background: #451a03; border-color: #92400e; color: #fef3c7; }
    [data-theme="dark"] .dash-alert.ok { background: #052e16; border-color: #166534; color: #dcfce7; }

    .btn-cta-fktp {
        display: inline-flex; align-items: center; gap: 8px;
        background: var(--sp-primary); color: #fff; text-decoration: none;
        padding: 9px 16px; border-radius: 8px; font-size: 12.5px; font-weight: 700;
        box-shadow: 0 2px 8px rgba(0, 86, 179, 0.25); transition: opacity 0.15s;
    }
    .btn-cta-fktp:hover { opacity: 0.92; }

    /* Statistik Glassmorphism */
    .dash-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 16px; margin-bottom: 24px; }
    .d-stat {
        background: rgba(255, 255, 255, 0.85); backdrop-filter: blur(10px); -webkit-backdrop-filter: blur(10px);
        padding: 24px; border-radius: 12px; border: 1px solid #e2e8f0; 
        box-shadow: 0 4px 15px rgba(0, 0, 0, 0.03); display: flex; flex-direction: column; 
        transition: transform 0.2s, box-shadow 0.2s;
    }
    .d-stat:hover { transform: translateY(-3px); box-shadow: 0 10px 20px -5px rgba(0,0,0,0.08); }
    .d-stat-label { font-size: 12px; font-weight: 700; color: var(--sp-text-muted); text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 8px; }
    .d-stat-value { font-size: 28px; font-weight: 800; color: #0f172a; line-height: 1; }
    .d-stat-desc { font-size: 12px; color: var(--sp-text-muted); margin-top: 8px; font-weight: 500; }
    [data-theme="dark"] .d-stat { background: rgba(30, 41, 59, 0.85); border-color: #334155; }
    [data-theme="dark"] .d-stat-value { color: #ffffff; }

    /* Grid Layout */
    .dash-grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 24px; margin-bottom: 24px; }
    @media (max-width: 1024px) { .dash-grid-2 { grid-template-columns: 1fr; } }

    .d-card {
        background: var(--sp-bg-main); border-radius: 12px; padding: 24px; border: 1px solid var(--sp-border-card);
        display: flex; flex-direction: column;
    }
    .d-card-head { margin-bottom: 20px; }
    .d-card-title { font-size: 15px; font-weight: 800; color: var(--sp-text-main); margin: 0; }

    /* Grafik BOR */
    .d-bar-row { display: flex; align-items: center; margin-bottom: 16px; }
    .d-bar-name { width: 150px; font-size: 12.5px; font-weight: 600; color: var(--sp-text-main); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; padding-right: 16px; }
    .d-bar-track { flex: 1; background: var(--sp-border-card); height: 8px; border-radius: 4px; position: relative; overflow: hidden; }
    .d-bar-fill { height: 100%; border-radius: 4px; transition: width 1s ease; }
    .d-bar-fill.blue { background: var(--sp-primary); }
    .d-bar-fill.gold { background: #1e40af; }
    .d-bar-fill.red { background: #dc2626; }
    .d-bar-val { width: 55px; text-align: right; font-size: 12px; font-weight: 700; color: var(--sp-text-main); }

    /* Donut Chart */
    .d-donut-wrap { display: flex; flex-direction: column; align-items: center; justify-content: center; flex: 1; }
    .d-donut { width: 140px; height: 140px; border-radius: 50%; position: relative; display: flex; align-items: center; justify-content: center; margin-bottom: 24px; }
    .d-donut::after { content: attr(data-total); position: absolute; width: 90px; height: 90px; background: var(--sp-bg-main); border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 22px; font-weight: 800; color: var(--sp-text-main); }
    .d-legend { width: 100%; display: flex; flex-direction: column; gap: 10px; }
    .d-legend-item { display: flex; justify-content: space-between; align-items: center; font-size: 13px; font-weight: 600; color: var(--sp-text-muted); }
    .d-legend-left { display: flex; align-items: center; gap: 8px; }
    .d-dot { width: 8px; height: 8px; border-radius: 50%; }

    /* Tren Harian */
    .d-trend-container { overflow-x: auto; padding-bottom: 10px; }
    .d-trend { display: flex; align-items: flex-end; height: 140px; gap: 2px; padding-top: 10px; margin-bottom: 8px; width: 100%; }
    .d-trend-col { flex: 1; height: 100%; display: flex; flex-direction: column; justify-content: flex-end; }
    .d-trend-bar { width: 100%; border-radius: 3px 3px 0 0; transition: height 0.5s ease; min-height: 2px; }
    .d-trend-bar.blue { background: #93c5fd; }
    .d-trend-bar.gold { background: #1e40af; }
    .d-trend-bar.red { background: #dc2626; }
    .d-trend-bar.empty { background: var(--sp-border-card); height: 2px !important; }
    .d-trend-axis { display: flex; justify-content: space-between; font-size: 10px; color: var(--sp-text-muted); font-weight: 600; width: 100%; }

    /* Tabel */
    .d-table { width: 100%; border-collapse: collapse; }
    .d-table th { text-align: left; padding: 12px 8px; font-size: 11px; font-weight: 700; color: var(--sp-text-muted); text-transform: uppercase; border-bottom: 2px solid var(--sp-border-card); }
    .d-table td { padding: 14px 8px; font-size: 13px; font-weight: 500; color: var(--sp-text-main); border-bottom: 1px solid var(--sp-border-card); vertical-align: middle; }
    .d-table tr:last-child td { border-bottom: none; }
    .d-badge { padding: 4px 10px; border-radius: 6px; font-size: 11.5px; font-weight: 700; }
    .d-badge.red { background: #fef2f2; color: #dc2626; border: 1px solid #fecaca; }
    .d-badge.green { background: #f0fdf4; color: #166534; border: 1px solid #bbf7d0; }

    /* Progress Bar & Chips Email */
    .d-progress-wrap { margin-top: 10px; }
    .d-progress-bar { background: var(--sp-border-card); height: 8px; border-radius: 4px; overflow: hidden; margin-bottom: 12px; }
    .d-progress-fill { height: 100%; background: var(--sp-primary); border-radius: 4px; } 
    .d-progress-text { font-size: 13px; color: var(--sp-text-muted); font-weight: 500; margin-bottom: 16px; }
    .d-chips { display: flex; flex-wrap: wrap; gap: 8px; }
    .d-chip {
        background: var(--sp-bg-canvas); color: var(--sp-text-main); border: 1px solid var(--sp-border-card);
        padding: 5px 10px; border-radius: 6px; font-size: 11px; font-weight: 600;
        cursor: pointer; display: inline-flex; align-items: center; gap: 5px; transition: all 0.15s;
    }
    .d-chip:hover { border-color: var(--sp-primary); color: var(--sp-primary); background: #eff6ff; }

    .btn-email-formal {
        display: inline-flex; align-items: center; justify-content: center; gap: 6px;
        background: var(--sp-bg-canvas); color: var(--sp-primary); border: 1px solid #bfdbfe;
        padding: 6px 12px; border-radius: 7px; font-size: 12px; font-weight: 700;
        cursor: pointer; transition: all 0.15s;
    }
    .btn-email-formal:hover { background: var(--sp-primary); color: #fff; border-color: var(--sp-primary); }

    /* Peta Google Maps Style UI */
    .gmap-card {
        background: var(--sp-bg-main); border-radius: 16px; padding: 24px;
        border: 1px solid var(--sp-border-card); margin-bottom: 24px;
        box-shadow: 0 4px 20px rgba(0,0,0,0.03);
    }
    .gmap-header { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px; margin-bottom: 20px; }
    .gmap-filter-pills { display: flex; gap: 6px; background: var(--sp-bg-canvas); padding: 4px; border-radius: 10px; border: 1px solid var(--sp-border-card); flex-wrap: wrap; }
    .gmap-pill { border: none; background: transparent; padding: 6px 14px; border-radius: 7px; font-size: 12px; font-weight: 700; color: var(--sp-text-muted); cursor: pointer; transition: all 0.2s; }
    .gmap-pill.active { background: var(--sp-primary); color: #fff; box-shadow: 0 2px 8px rgba(0, 86, 179, 0.25); }
    .gmap-body { display: grid; grid-template-columns: 2.2fr 1.1fr; gap: 20px; align-items: stretch; }
    @media (max-width: 1024px) { .gmap-body { grid-template-columns: 1fr; } }

    .gmap-container { position: relative; border-radius: 14px; overflow: hidden; border: 1px solid var(--sp-border-card); min-height: 450px; z-index: 1; }
    #puspitaLeafletMap { width: 100%; height: 100%; z-index: 1; }

    .gmap-layer-switch {
        position: absolute; top: 12px; right: 12px; z-index: 1000;
        background: #fff; border-radius: 8px; padding: 3px;
        box-shadow: 0 2px 10px rgba(0,0,0,0.2); display: flex; gap: 2px; border: 1px solid #cbd5e1;
    }
    .gmap-layer-btn { border: none; background: transparent; padding: 6px 12px; font-size: 11.5px; font-weight: 700; color: #334155; border-radius: 6px; cursor: pointer; transition: all 0.15s; }
    .gmap-layer-btn.active { background: #0f172a; color: #fff; }

    .gmap-legend {
        position: absolute; bottom: 14px; left: 14px; z-index: 1000;
        background: rgba(255, 255, 255, 0.94); backdrop-filter: blur(6px);
        padding: 8px 14px; border-radius: 8px; font-size: 11.5px; font-weight: 700;
        color: #1e293b; box-shadow: 0 2px 10px rgba(0,0,0,0.15);
        display: flex; gap: 14px; border: 1px solid #e2e8f0;
    }

    /* Custom Pin Marker CSS */
    .custom-pin-wrap { position: relative; width: 30px; height: 30px; }
    .pin-drop {
        width: 24px; height: 24px; border-radius: 50% 50% 50% 0;
        transform: rotate(-45deg); position: absolute; left: 3px; top: 2px;
        border: 2.5px solid #ffffff; box-shadow: 0 3px 8px rgba(0,0,0,0.35);
        display: flex; align-items: center; justify-content: center;
    }
    .pin-drop::after { content: ''; width: 8px; height: 8px; border-radius: 50%; background: #fff; }
    .pin-green { background: #10b981; }
    .pin-red { background: #ef4444; }
    .pin-blue { background: #0284c7; }
    .pin-pulse {
        position: absolute; left: -2px; top: -2px; width: 34px; height: 34px;
        border-radius: 50%; background: rgba(239, 68, 68, 0.45);
        animation: pinRadarPulse 1.5s infinite ease-out;
    }
    @keyframes pinRadarPulse {
        0% { transform: scale(0.5); opacity: 0.9; }
        100% { transform: scale(1.6); opacity: 0; }
    }

    /* Panel Inspektor Kanan */
    .gmap-inspector {
        background: var(--sp-bg-canvas); border: 1px solid var(--sp-border-card);
        border-radius: 14px; padding: 20px; display: flex; flex-direction: column; justify-content: space-between;
    }
    .gmap-alert-list { margin-top: 16px; padding-top: 16px; border-top: 1px dashed var(--sp-border-card); }
    .gmap-alert-item {
        display: flex; justify-content: space-between; align-items: center;
        padding: 8px 10px; background: var(--sp-bg-main); border-radius: 8px;
        border: 1px solid var(--sp-border-card); margin-bottom: 6px;
        cursor: pointer; font-size: 12px; transition: all 0.15s;
    }
    .gmap-alert-item:hover { border-color: #ef4444; transform: translateX(3px); }

    .referral-box { background: var(--sp-bg-main); border: 1px solid var(--sp-border-card); border-radius: 10px; padding: 12px; margin-bottom: 14px; }
    .referral-item { display: flex; justify-content: space-between; align-items: center; padding: 7px 0; border-bottom: 1px solid var(--sp-border-card); font-size: 12px; }
    .referral-item:last-child { border-bottom: none; padding-bottom: 0; }

    /* MODAL POP-UP EMAIL RESMI */
    dialog#modalEmail {
        border: none; border-radius: 16px; padding: 0; max-width: 620px; width: 92%;
        box-shadow: 0 25px 50px -12px rgba(0,0,0,0.45); background: var(--sp-bg-main);
        color: var(--sp-text-main); margin: auto;
    }
    dialog#modalEmail::backdrop { background: rgba(15, 23, 42, 0.65); backdrop-filter: blur(4px); }
    .em-head { padding: 18px 24px; border-bottom: 1px solid var(--sp-border-card); display: flex; justify-content: space-between; align-items: center; }
    .em-body { padding: 20px 24px; display: flex; flex-direction: column; gap: 14px; }
    .em-field label { display: block; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.4px; color: var(--sp-text-muted); margin-bottom: 6px; }
    .em-input { width: 100%; padding: 10px 12px; border-radius: 8px; border: 1px solid var(--sp-border-card); background: var(--sp-bg-canvas); color: var(--sp-text-main); font-size: 13px; font-family: inherit; box-sizing: border-box; }
    .em-input:focus { outline: none; border-color: var(--sp-primary); background: var(--sp-bg-main); }
    .em-foot { padding: 16px 24px; border-top: 1px solid var(--sp-border-card); display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; background: var(--sp-bg-canvas); }
    .em-btn { padding: 9px 14px; border-radius: 8px; font-size: 12.5px; font-weight: 700; cursor: pointer; border: 1px solid transparent; display: inline-flex; align-items: center; gap: 6px; text-decoration: none; transition: all 0.15s; }
    .em-btn-primary { background: var(--sp-primary); color: #fff; }
    .em-btn-gmail { background: #ffffff; color: #0f172a; border-color: #cbd5e1; }
    .em-btn-ghost { background: transparent; color: var(--sp-text-muted); border-color: var(--sp-border-card); }
</style>

<div class="dash-wrap">
    <!-- HEADER -->
    <div class="dash-head">
        <div>
            <h2 class="dash-title"><?= e($sapaan) ?>, <?= e($currentUser['nama']) ?></h2>
            <div class="dash-sub">
                <?php if (isUserFktp() && $profilFktpSaya): ?>
                    Unit Layanan: <strong><?= e($profilFktpSaya['nama_fktp']) ?></strong> (Kode: <?= e($profilFktpSaya['kode_fktp'] ?? '-') ?>) &middot; <?= e($profilFktpSaya['wilayah']) ?>
                <?php else: ?>
                    Ringkasan Okupansi Rawat Inap &middot; <?= e($wilayahLabel) ?>
                <?php endif; ?>
            </div>
        </div>
        <form method="get" class="dash-filter">
            <select name="bulan" data-autosubmit>
                <?php for ($m = 1; $m <= 12; $m++): ?>
                    <option value="<?= $m ?>" <?= $m === $bulan ? 'selected' : '' ?>><?= e(namaBulan($m)) ?></option>
                <?php endfor; ?>
            </select>
            <select name="tahun" data-autosubmit>
                <?php for ($y = $tahunMax; $y >= $tahunMin; $y--): ?>
                    <option value="<?= $y ?>" <?= $y === $tahun ? 'selected' : '' ?>><?= $y ?></option>
                <?php endfor; ?>
            </select>
        </form>
    </div>

    <?php if (isUserFktp()): ?>
    <!-- ==================================================================
         TAMPILAN KHUSUS PETUGAS / ADMIN FKTP
         ================================================================== -->
        
        <!-- BANNER STATUS PELAPORAN HARI INI -->
        <div class="dash-alerts-stack">
            <?php if (!$sudahInputHariIni): ?>
                <div class="dash-alert warn">
                    <div style="display: flex; align-items: center; gap: 10px;">
                        <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                        <span><strong>Pengingat Pelaporan Harian:</strong> Data okupansi rawat inap untuk hari ini (<strong><?= e(formatTanggalIndo($hariIniStr)) ?></strong>) belum diinput.</span>
                    </div>
                    <?php if (canInputOkupansi()): ?>
                        <a href="input-okupansi.php?tanggal=<?= e($hariIniStr) ?>" class="btn-cta-fktp">
                            Input Okupansi Hari Ini &rarr;
                        </a>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="dash-alert ok">
                    <div style="display: flex; align-items: center; gap: 10px;">
                        <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                        <span><strong>Laporan Harian Lengkap:</strong> Data okupansi rawat inap tanggal <strong><?= e(formatTanggalIndo($hariIniStr)) ?></strong> sudah tercatat di sistem PUSPITA.</span>
                    </div>
                    <?php if (canInputOkupansi()): ?>
                        <a href="input-okupansi.php?tanggal=<?= e($hariIniStr) ?>" style="font-size: 12px; font-weight: 700; color: inherit; text-decoration: underline;">
                            Perbarui Data &rarr;
                        </a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if ($ruanganOver > 0): ?>
                <div class="dash-alert" style="background: #fef2f2; border-color: #fecaca; border-left-color: #dc2626; color: #991b1b;">
                    <span><strong>Peringatan Kapasitas:</strong> Terdapat <strong><?= $ruanganOver ?> ruangan</strong> di FKTP Anda yang melampaui kapasitas bed (Irisan) pada acuan <?= e($tglAcuanFormatted) ?>.</span>
                </div>
            <?php endif; ?>
        </div>

        <!-- 4 KARTU KPI INTERNAL PUSKESMAS -->
        <?php $sisaBedFktp = max(0, (int)$struktur['total_bed'] - $pasienTerakhir); ?>
        <div class="dash-stats">
            <div class="d-stat">
                <div class="d-stat-label">Ruangan Rawat Inap</div>
                <div class="d-stat-value"><?= fmtAngka($struktur['total_ruangan']) ?></div>
                <div class="d-stat-desc">Unit kamar aktif</div>
            </div>
            <div class="d-stat">
                <div class="d-stat-label">Kapasitas &amp; Sisa Bed</div>
                <div class="d-stat-value"><?= fmtAngka($sisaBedFktp) ?> <span style="font-size: 15px; font-weight: 600; color: var(--sp-text-muted);">/ <?= fmtAngka($struktur['total_bed']) ?></span></div>
                <div class="d-stat-desc">Tempat tidur kosong saat ini</div>
            </div>
            <div class="d-stat">
                <div class="d-stat-label">Pasien Dirawat</div>
                <div class="d-stat-value"><?= fmtAngka($pasienTerakhir) ?></div>
                <div class="d-stat-desc">Acuan <?= $tglAkhirData ? e(date('j M Y', strtotime($tglAkhirData))) : '-' ?></div>
            </div>
            <div class="d-stat">
                <div class="d-stat-label">Rata-rata BOR Bulan Ini</div>
                <div class="d-stat-value"><?= fmtAngka($borRata, 1) ?>%</div>
                <div style="margin-top: 8px; opacity: 0.6;"><?= $sparklineSvg ?></div>
            </div>
        </div>

        <!-- BARIS 1 FKTP: OKUPANSI PER RUANGAN & TREN BOR HARIAN -->
        <div class="dash-grid-2">
            <div class="d-card">
                <div class="d-card-head" style="display: flex; justify-content: space-between; align-items: center;">
                    <div>
                        <h3 class="d-card-title">Status Okupansi per Ruangan</h3>
                        <div style="font-size: 11.5px; color: var(--sp-text-muted); margin-top: 2px;">Acuan tanggal <?= e($tglAcuanFormatted) ?></div>
                    </div>
                    <a href="matriks-okupansi.php" style="font-size: 12px; font-weight: 700; color: var(--sp-primary); text-decoration: none;">Lihat Matriks &rarr;</a>
                </div>
                <?php if (empty($ruanganFktpList)): ?>
                    <div style="text-align:center; padding: 40px 0; color:var(--sp-text-muted);">Belum ada data ruangan terdaftar.</div>
                <?php else: ?>
                    <table class="d-table">
                        <thead>
                            <tr>
                                <th>Nama Ruangan</th>
                                <th>Pasien / Bed</th>
                                <th>Okupansi</th>
                                <th style="text-align: right;">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($ruanganFktpList as $rg): 
                                $kap = (int)$rg['kapasitas_bed'];
                                $pas = (int)$rg['pasien_terakhir'];
                                $pctRg = hitungBOR($pas, $kap);
                                $isOver = $pas > $kap;
                                $subRuang = $rg['jenis_ruangan'] ?? ($rg['keterangan'] ?? 'Rawat Inap');
                            ?>
                            <tr>
                                <td>
                                    <div style="font-weight: 700;"><?= e($rg['nama_ruangan']) ?></div>
                                    <div style="font-size: 11px; color: var(--sp-text-muted);"><?= e($subRuang) ?></div>
                                </td>
                                <td><strong><?= $pas ?></strong> <span style="color: var(--sp-text-muted);">/ <?= $kap ?> bed</span></td>
                                <td style="width: 120px;">
                                    <div style="font-size: 11.5px; font-weight: 700; margin-bottom: 4px;"><?= fmtAngka($pctRg, 0) ?>%</div>
                                    <div style="height: 6px; background: var(--sp-border-card); border-radius: 3px; overflow: hidden;">
                                        <div style="width: <?= min(100, $pctRg) ?>%; height: 100%; background: <?= $isOver ? '#dc2626' : 'var(--sp-primary)' ?>;"></div>
                                    </div>
                                </td>
                                <td style="text-align: right;">
                                    <?php if ($isOver): ?>
                                        <span class="d-badge red">Irisan (+<?= $pas - $kap ?>)</span>
                                    <?php else: ?>
                                        <span class="d-badge green">Aman</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>

            <div class="d-card">
                <div class="d-card-head">
                    <h3 class="d-card-title">Tren BOR Harian (<?= e(namaBulan($bulan) . ' ' . $tahun) ?>)</h3>
                    <div style="font-size: 11.5px; color: var(--sp-text-muted); margin-top: 2px;">Grafik persentase keterisian tempat tidur harian</div>
                </div>
                <?php if (!$tren): ?>
                    <div style="text-align:center; padding: 40px 0; color:var(--sp-text-muted);">Belum ada data pada periode ini.</div>
                <?php else: ?>
                    <div class="d-trend-container" style="margin-top: auto;">
                        <div class="d-trend" style="height: 180px;">
                            <?php for ($d = 1; $d <= $jumlahHari; $d++):
                                $v = $tren[$d] ?? null;
                                $cls = $v === null ? 'empty' : ($v > 100 ? 'red' : ($v > 85 ? 'gold' : 'blue'));
                                $tinggi = $v === null ? 0 : round($v / $skalaTren * 100, 1);
                            ?>
                                <div class="d-trend-col" title="Tgl <?= $d ?>: <?= $v === null ? 'Belum diisi' : 'BOR ' . fmtAngka($v, 1) . '%' ?>">
                                    <div class="d-trend-bar <?= $cls ?>" style="height:<?= $tinggi ?>%"></div>
                                </div>
                            <?php endfor; ?>
                        </div>
                        <div class="d-trend-axis">
                            <span>Tgl 1</span><span>Tgl 10</span><span>Tgl 20</span><span>Tgl <?= $jumlahHari ?></span>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- BARIS 2 FKTP: PETA LOKASI PUSKESMAS & JEJARING RUJUKAN TERDEKAT -->
        <div class="gmap-card">
            <div class="gmap-header">
                <div>
                    <h3 class="d-card-title" style="font-size: 17px;">Lokasi Layanan &amp; Jejaring Rujukan FKTP Sekitar</h3>
                    <div style="font-size: 12.5px; color: var(--sp-text-muted); margin-top: 4px;">
                        Peta terpusat pada lokasi <strong><?= e($profilFktpSaya['nama_fktp'] ?? 'FKTP Anda') ?></strong> beserta ketersediaan bed FKTP terdekat di <?= e($profilFktpSaya['wilayah'] ?? '') ?>
                    </div>
                </div>
                <button type="button" class="gmap-pill active" onclick="focusMyOwnFktp()">
                    Pusatkan ke Lokasi Saya
                </button>
            </div>

            <div class="gmap-body">
                <div class="gmap-container">
                    <div class="gmap-layer-switch">
                        <button type="button" class="gmap-layer-btn active" id="btnLayerStreet" onclick="switchBaseMap('street')">Peta Jalan</button>
                        <button type="button" class="gmap-layer-btn" id="btnLayerSat" onclick="switchBaseMap('satellite')">Satelit</button>
                    </div>

                    <div id="puspitaLeafletMap"></div>

                    <div class="gmap-legend">
                        <span style="display: flex; align-items: center; gap: 6px;">
                            <span style="width: 10px; height: 10px; border-radius: 50%; background: #0284c7;"></span> Lokasi FKTP Anda
                        </span>
                        <span style="display: flex; align-items: center; gap: 6px;">
                            <span style="width: 10px; height: 10px; border-radius: 50%; background: #10b981;"></span> FKTP Rujukan Tersedia
                        </span>
                        <span style="display: flex; align-items: center; gap: 6px;">
                            <span style="width: 10px; height: 10px; border-radius: 50%; background: #ef4444;"></span> FKTP Penuh / Irisan
                        </span>
                    </div>
                </div>

                <!-- PANEL INSPEKTOR & REKOMENDASI RUJUKAN FKTP -->
                <div class="gmap-inspector">
                    <div id="petaInfoBox"></div>
                </div>
            </div>
        </div>

    <?php else: ?>
    <!-- ==================================================================
         TAMPILAN KHUSUS VERIFIKATOR / ADMIN BPJS KESEHATAN
         ================================================================== -->

        <!-- ALERT & EARLY WARNING -->
        <?php if ($ruanganOver > 0 || $fktpWaspada > 0 || !$tglAkhirData): ?>
            <div class="dash-alerts-stack">
                <?php if ($ruanganOver > 0): ?>
                    <div class="dash-alert">
                        <div style="display: flex; align-items: center; gap: 10px;">
                            <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                            <span><strong>Status Irisan:</strong> Terdapat <strong><?= $ruanganOver ?> ruangan</strong> over kapasitas di <strong><?= $fktpOver ?> FKTP</strong> pada tanggal <?= e($tglAcuanFormatted) ?>.</span>
                        </div>
                        <a href="pending-irisan.php" style="font-size: 12px; font-weight: 700; color: inherit; text-decoration: underline;">Tindak Lanjuti &rarr;</a>
                    </div>
                <?php endif; ?>

                <?php if ($fktpWaspada > 0): ?>
                    <div class="dash-alert warn">
                        <div style="display: flex; align-items: center; gap: 10px;">
                            <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                            <span><strong>Peringatan Dini (Status Waspada):</strong> Terdapat <strong><?= $fktpWaspada ?> FKTP</strong> dengan tingkat hunian (BOR) &ge; 85% mendekati kapasitas penuh per <?= e($tglAcuanFormatted) ?>.</span>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if (!$tglAkhirData): ?>
                    <div class="dash-alert">
                        <span>Belum ada data okupansi pada <?= e(namaBulan($bulan) . ' ' . $tahun) ?>.</span>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <!-- STATISTIK GRID BPJS -->
        <div class="dash-stats">
            <div class="d-stat">
                <div class="d-stat-label">Total FKTP</div>
                <div class="d-stat-value"><?= fmtAngka($struktur['total_fktp']) ?></div>
            </div>
            <div class="d-stat">
                <div class="d-stat-label">Total Ruangan</div>
                <div class="d-stat-value"><?= fmtAngka($struktur['total_ruangan']) ?></div>
            </div>
            <div class="d-stat">
                <div class="d-stat-label">Total Bed</div>
                <div class="d-stat-value"><?= fmtAngka($struktur['total_bed']) ?></div>
            </div>
            <div class="d-stat">
                <div class="d-stat-label">Pasien Terakhir</div>
                <div class="d-stat-value"><?= fmtAngka($pasienTerakhir) ?></div>
                <div class="d-stat-desc"><?= $tglAkhirData ? e(date('j M Y', strtotime($tglAkhirData))) : '-' ?></div>
            </div>
            <div class="d-stat">
                <div class="d-stat-label">Hari Irisan</div>
                <div class="d-stat-value"><?= fmtAngka($periode['hari_irisan']) ?></div>
                <div class="d-stat-desc">Bulan ini</div>
            </div>
            <div class="d-stat">
                <div class="d-stat-label">Rata-rata BOR</div>
                <div class="d-stat-value"><?= fmtAngka($borRata, 1) ?>%</div>
                <div style="margin-top: 10px; opacity: 0.6;"><?= $sparklineSvg ?></div>
            </div>
        </div>

        <!-- BARIS 1 BPJS: BOR per FKTP & Donat Wilayah -->
        <div class="dash-grid-2">
            <div class="d-card">
                <div class="d-card-head"><h3 class="d-card-title">BOR per FKTP (Top 10)</h3></div>
                <?php if (!$borPerFktp): ?>
                    <div style="text-align:center; padding: 40px 0; color:var(--sp-text-muted);">Belum ada data pada periode ini.</div>
                <?php else: ?>
                    <?php foreach ($borPerFktp as $b): 
                        $bor = hitungBOR($b['pasien'], $b['bed']);
                        $cls = $bor > 100 ? 'red' : ($bor > 85 ? 'gold' : 'blue');
                    ?>
                    <div class="d-bar-row">
                        <div class="d-bar-name" title="<?= e($b['nama_fktp']) ?>"><?= e($b['nama_fktp']) ?></div>
                        <div class="d-bar-track">
                            <div class="d-bar-fill <?= $cls ?>" style="width:<?= min(100, $bor) ?>%"></div>
                        </div>
                        <div class="d-bar-val"><?= fmtAngka($bor, 1) ?>%</div>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <div class="d-card">
                <div class="d-card-head"><h3 class="d-card-title">Proporsi FKTP per Wilayah</h3></div>
                <?php if ($totalFktpWilayah === 0): ?>
                    <div style="text-align:center; padding: 40px 0; color:var(--sp-text-muted);">Belum ada data FKTP.</div>
                <?php else: ?>
                    <div class="d-donut-wrap">
                        <div class="d-donut" style="background:<?= e($donutBg) ?>" data-total="<?= (int)$totalFktpWilayah ?>"></div>
                        <div class="d-legend">
                            <?php foreach (WILAYAH_LIST as $w): $n = (int)($perWilayah[$w] ?? 0); if ($n === 0) continue; ?>
                                <div class="d-legend-item">
                                    <div class="d-legend-left">
                                        <span class="d-dot" style="background:<?= $warnaWilayah[$w] ?>"></span>
                                        <?= e($w) ?>
                                    </div>
                                    <strong><?= $n ?> FKTP</strong>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- BARIS 2 BPJS: PETA JALAN, REKOMENDASI RUJUKAN TERDEKAT & EMAIL TINDAK LANJUT -->
        <div class="gmap-card">
            <div class="gmap-header">
                <div>
                    <h3 class="d-card-title" style="font-size: 17px;">Peta Jalan &amp; Rekomendasi Rujukan FKTP</h3>
                    <div style="font-size: 12.5px; color: var(--sp-text-muted); margin-top: 4px;">
                        Klik pin marker untuk detail kapasitas, rekomendasi rujukan terdekat, dan korespondensi email &middot; Acuan <strong><?= e(formatTanggalIndo($tglAcuanPeta)) ?></strong>
                    </div>
                </div>

                <div class="gmap-filter-pills" id="mapWilayahFilter">
                    <button type="button" class="gmap-pill active" onclick="zoomWilayahMap('ALL', this)">Cabang Tasikmalaya</button>
                    <button type="button" class="gmap-pill" onclick="zoomWilayahMap('Kota Tasikmalaya', this)">Kota Tasik</button>
                    <button type="button" class="gmap-pill" onclick="zoomWilayahMap('Kabupaten Tasikmalaya', this)">Kab. Tasik</button>
                    <button type="button" class="gmap-pill" onclick="zoomWilayahMap('Kabupaten Garut', this)">Kab. Garut</button>
                </div>
            </div>

            <div class="gmap-body">
                <div class="gmap-container">
                    <div class="gmap-layer-switch">
                        <button type="button" class="gmap-layer-btn active" id="btnLayerStreet" onclick="switchBaseMap('street')">Peta Jalan</button>
                        <button type="button" class="gmap-layer-btn" id="btnLayerSat" onclick="switchBaseMap('satellite')">Satelit</button>
                    </div>

                    <div id="puspitaLeafletMap"></div>

                    <div class="gmap-legend">
                        <span style="display: flex; align-items: center; gap: 6px;">
                            <span style="width: 10px; height: 10px; border-radius: 50%; background: #10b981;"></span> Kapasitas Aman
                        </span>
                        <span style="display: flex; align-items: center; gap: 6px;">
                            <span style="width: 10px; height: 10px; border-radius: 50%; background: #ef4444;"></span> Terdeteksi Irisan
                        </span>
                    </div>
                </div>

                <div class="gmap-inspector">
                    <div id="petaInfoBox">
                        <div style="text-align: center; padding: 24px 10px; color: var(--sp-text-muted);">
                            <div style="width: 44px; height: 44px; border-radius: 12px; background: var(--sp-bg-main); border: 1px solid var(--sp-border-card); display: inline-flex; align-items: center; justify-content: center; margin-bottom: 12px; color: var(--sp-primary);">
                                <svg width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z" />
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z" />
                                </svg>
                            </div>
                            <div style="font-weight: 800; font-size: 14px; color: var(--sp-text-main); margin-bottom: 4px;">Inspektor Lokasi &amp; Rujukan</div>
                            <div style="font-size: 12px; line-height: 1.5;">Pilih salah satu titik FKTP pada peta untuk melihat sisa tempat tidur, rekomendasi rujukan terdekat, serta pengiriman email resmi.</div>
                        </div>
                    </div>

                    <?php if (!empty($listIrisanPeta)): ?>
                    <div class="gmap-alert-list">
                        <div style="font-size: 11px; font-weight: 800; color: #ef4444; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 8px; display: flex; align-items: center; gap: 6px;">
                            <span style="width: 6px; height: 6px; border-radius: 50%; background: #ef4444;"></span>
                            Prioritas Cek (<?= count($listIrisanPeta) ?> FKTP Irisan)
                        </div>
                        <div style="max-height: 140px; overflow-y: auto; padding-right: 2px;">
                            <?php foreach ($listIrisanPeta as $item): ?>
                            <div class="gmap-alert-item" onclick="focusMarkerById(<?= $item['id'] ?>)">
                                <div>
                                    <div style="font-weight: 700; color: var(--sp-text-main);"><?= e($item['nama']) ?></div>
                                    <div style="font-size: 10.5px; color: var(--sp-text-muted);"><?= e($item['wilayah']) ?></div>
                                </div>
                                <span style="background: #fef2f2; color: #dc2626; font-weight: 800; font-size: 11px; padding: 3px 8px; border-radius: 6px; border: 1px solid #fecaca;">
                                    <?= $item['irisan'] ?> Ruang
                                </span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- BARIS 3 BPJS: Tren Harian & Tabel FKTP Irisan -->
        <div class="dash-grid-2">
            <div class="d-card">
                <div class="d-card-head"><h3 class="d-card-title">Tren BOR Harian</h3></div>
                <?php if (!$tren): ?>
                    <div style="text-align:center; padding: 40px 0; color:var(--sp-text-muted);">Belum ada data pada periode ini.</div>
                <?php else: ?>
                    <div class="d-trend-container">
                        <div class="d-trend">
                            <?php for ($d = 1; $d <= $jumlahHari; $d++):
                                $v = $tren[$d] ?? null;
                                $cls = $v === null ? 'empty' : ($v > 100 ? 'red' : ($v > 85 ? 'gold' : 'blue'));
                                $tinggi = $v === null ? 0 : round($v / $skalaTren * 100, 1);
                            ?>
                                <div class="d-trend-col" title="Tgl <?= $d ?>: <?= $v === null ? 'Tanpa data' : 'BOR ' . fmtAngka($v, 1) . '%' ?>">
                                    <div class="d-trend-bar <?= $cls ?>" style="height:<?= $tinggi ?>%"></div>
                                </div>
                            <?php endfor; ?>
                        </div>
                        <div class="d-trend-axis">
                            <span>1</span><span>10</span><span>20</span><span><?= $jumlahHari ?></span>
                        </div>
                    </div>
                <?php endif; ?>
            </div>

            <div class="d-card">
                <div class="d-card-head"><h3 class="d-card-title">FKTP Over Kapasitas</h3></div>
                <?php if (!$fktpIrisan): ?>
                    <div style="text-align:center; padding: 40px 0; color:var(--sp-text-muted);">Tidak ada irisan di periode ini.</div>
                <?php else: ?>
                    <table class="d-table">
                        <thead><tr><th>FKTP</th><th style="text-align:right">Hari Irisan</th></tr></thead>
                        <tbody>
                        <?php foreach ($fktpIrisan as $r): ?>
                            <tr>
                                <td><?= e($r['nama_fktp']) ?><br><span style="font-size:11px; color:var(--sp-text-muted);"><?= e($r['wilayah']) ?></span></td>
                                <td style="text-align:right"><span class="d-badge red"><?= (int)$r['hari_irisan'] ?> Hari</span></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>

        <!-- BARIS 4 BPJS: BOR Wilayah & Kepatuhan Input + Pengingat Email Pop-up -->
        <div class="dash-grid-2">
            <div class="d-card">
                <div class="d-card-head"><h3 class="d-card-title">BOR per Wilayah</h3></div>
                <?php if (!$borWilayah): ?>
                    <div style="text-align:center; padding: 40px 0; color:var(--sp-text-muted);">Belum ada data pada periode ini.</div>
                <?php else: ?>
                    <?php foreach (WILAYAH_LIST as $w): if (!isset($borWilayah[$w])) continue; $bw = $borWilayah[$w]; $v = hitungBOR((int)$bw['pasien'], (int)$bw['bed']); $cls = $v > 100 ? 'red' : ($v > 85 ? 'gold' : 'blue'); ?>
                    <div class="d-bar-row">
                        <div class="d-bar-name"><?= e($w) ?><br><span style="font-size:10px; color:var(--sp-text-muted); font-weight:500"><?= (int)$bw['fktp'] ?> FKTP</span></div>
                        <div class="d-bar-track"><div class="d-bar-fill <?= $cls ?>" style="width: <?= min(100, $v) ?>%"></div></div>
                        <div class="d-bar-val"><?= fmtAngka($v, 1) ?>%</div>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <div class="d-card">
                <div class="d-card-head" style="display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; flex-wrap: wrap;">
                    <div>
                        <h3 class="d-card-title">Kepatuhan Input FKTP</h3>
                        <div style="font-size: 11.5px; color: var(--sp-text-muted); margin-top: 2px;">Acuan tanggal <?= e($tglAcuanFormatted) ?></div>
                    </div>
                    <?php if (!empty($kepatuhan['belum'])): ?>
                        <button type="button" class="btn-email-formal" onclick="bukaModalEmailMassal()">
                            <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
                            Kirim Email Pengingat (<?= count($kepatuhan['belum']) ?> FKTP)
                        </button>
                    <?php endif; ?>
                </div>

                <?php if ($kepatuhan['total'] === 0): ?>
                    <div style="text-align:center; padding: 40px 0; color:var(--sp-text-muted);">Belum ada data.</div>
                <?php else: ?>
                    <div style="display:flex; justify-content:space-between; align-items:flex-end;">
                        <div style="font-size:13px; color:var(--sp-text-muted); font-weight:500;">Progres Pengisian Data</div>
                        <div style="font-size:24px; font-weight:800; color:var(--sp-primary);"><?= fmtAngka($pctPatuh, 0) ?>%</div>
                    </div>
                    <div class="d-progress-wrap">
                        <div class="d-progress-bar"><div class="d-progress-fill" style="width: <?= round($pctPatuh, 1) ?>%"></div></div>
                        <div class="d-progress-text"><strong><?= $kepatuhan['sudah'] ?></strong> dari <strong><?= $kepatuhan['total'] ?></strong> FKTP telah mengisi.</div>
                    </div>
                    
                    <?php if ($kepatuhan['belum']): ?>
                        <div style="font-size:11px; font-weight:700; color:var(--sp-text-muted); text-transform:uppercase; margin-bottom:10px;">
                            Daftar Belum Mengisi (Klik nama FKTP untuk kirim email individu):
                        </div>
                        <div class="d-chips">
                            <?php foreach (array_slice($kepatuhan['belum'], 0, 10) as $b): 
                                $slugK = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $b['kode_fktp'] ?? 'fktp'));
                                $emailTujuan = !empty($b['email']) ? $b['email'] : ($slugK . '@fktp-bpjs.id');
                            ?>
                                <button type="button" class="d-chip" onclick="bukaModalEmailIndividu('<?= e(addslashes($b['nama_fktp'])) ?>', '<?= e(addslashes($emailTujuan)) ?>')">
                                    <svg width="11" height="11" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
                                    <?= e($b['nama_fktp']) ?>
                                </button>
                            <?php endforeach; ?>
                            <?php if (count($kepatuhan['belum']) > 10): ?>
                                <span style="padding:5px 8px; font-size:11px; font-weight:600; color:var(--sp-text-muted);">+<?= count($kepatuhan['belum']) - 10 ?> lainnya</span>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <div style="background:var(--sp-bg-canvas); color:var(--sp-primary); padding:12px; border-radius:8px; font-size:13px; font-weight:600; margin-top:10px; border:1px solid var(--sp-border-card);">
                            Seluruh FKTP telah mengisi data.
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- BARIS 5 BPJS: INDEKS KEPATUHAN PELAPORAN (TOP 5 FKTP) -->
        <div class="d-card" style="margin-bottom: 24px;">
            <div class="d-card-head" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; border-bottom: 1px solid var(--sp-border-card); padding-bottom: 16px;">
                <div>
                    <h3 class="d-card-title">Indeks Kepatuhan Pelaporan Tertinggi (Top 5 FKTP)</h3>
                    <div style="font-size: 12px; color: var(--sp-text-muted); margin-top: 4px;">
                        Evaluasi kelengkapan pelaporan okupansi harian periode <strong><?= e(namaBulan($bulan) . ' ' . $tahun) ?></strong> (Acuan <?= $hariBerjalan ?> hari berjalan)
                    </div>
                </div>
                <a href="data-fktp.php?sort=skor_desc" style="font-size: 12.5px; font-weight: 700; color: var(--sp-primary); text-decoration: none; padding: 6px 12px; border: 1px solid var(--sp-border-card); border-radius: 6px; background: var(--sp-bg-canvas);">
                    Rekapitulasi Lengkap &rarr;
                </a>
            </div>

            <?php if (empty($top5Patuh)): ?>
                <div style="text-align:center; padding: 30px 0; color:var(--sp-text-muted);">Belum ada data pelaporan pada periode ini.</div>
            <?php else: ?>
                <div style="overflow-x: auto;">
                    <table class="d-table">
                        <thead>
                            <tr>
                                <th style="width: 60px;">Peringkat</th>
                                <th>Kode &amp; Nama FKTP</th>
                                <th>Wilayah Kerja</th>
                                <th>Frekuensi Input</th>
                                <th style="width: 220px;">Indeks Kepatuhan</th>
                                <th style="text-align: right;">Status Evaluasi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($top5Patuh as $idx => $tp): 
                                $rank = str_pad((string)($idx + 1), 2, '0', STR_PAD_LEFT);
                                $skor = (int)$tp['skor_kepatuhan'];
                                $statusText = $skor >= 80 ? 'Sangat Baik' : ($skor >= 50 ? 'Cukup' : 'Perlu Pembinaan');
                                $statusStyle = $skor >= 80
                                    ? 'background: #f0fdf4; color: #166534; border: 1px solid #bbf7d0;'
                                    : ($skor >= 50
                                        ? 'background: #fffbeb; color: #92400e; border: 1px solid #fde68a;'
                                        : 'background: #fef2f2; color: #991b1b; border: 1px solid #fecaca;');
                            ?>
                            <tr>
                                <td>
                                    <span style="display: inline-flex; align-items: center; justify-content: center; width: 28px; height: 28px; border-radius: 6px; background: #eff6ff; color: #1e3a8a; font-weight: 800; font-size: 12px; border: 1px solid #dbeafe;">
                                        <?= $rank ?>
                                    </span>
                                </td>
                                <td>
                                    <div style="font-weight: 700; color: var(--sp-text-main);"><?= e($tp['nama_fktp']) ?></div>
                                    <div style="font-size: 11px; color: var(--sp-text-muted); font-family: monospace;"><?= e($tp['kode_fktp'] ?? '-') ?></div>
                                </td>
                                <td style="color: var(--sp-text-muted);"><?= e($tp['wilayah']) ?></td>
                                <td><strong><?= (int)$tp['hari_input'] ?></strong> <span style="color: var(--sp-text-muted);">/ <?= $hariBerjalan ?> hari</span></td>
                                <td>
                                    <div style="display: flex; align-items: center; gap: 10px;">
                                        <div style="flex: 1; height: 6px; background: var(--sp-border-card); border-radius: 3px; overflow: hidden;">
                                            <div style="width: <?= $skor ?>%; height: 100%; background: #1e3a8a; border-radius: 3px;"></div>
                                        </div>
                                        <span style="font-weight: 800; font-size: 13px; color: var(--sp-text-main); min-width: 48px; text-align: right;"><?= $skor ?>/100</span>
                                    </div>
                                </td>
                                <td style="text-align: right;">
                                    <span style="<?= $statusStyle ?> padding: 4px 10px; border-radius: 6px; font-size: 11.5px; font-weight: 700; display: inline-block;">
                                        <?= $statusText ?>
                                    </span>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

    <?php endif; ?>
</div>

<!-- MODAL POP-UP KORESPONDENSI EMAIL (BPJS) -->
<?php if (isUserBpjs()): ?>
<dialog id="modalEmail">
    <form method="post" action="dashboard.php" id="formModalEmail" style="margin:0;">
        <?= csrfField() ?>
        <input type="hidden" name="aksi" value="kirim_email_log">
        
        <div class="em-head">
            <div>
                <h3 id="emModalHeading" style="margin:0; font-size:16px; font-weight:800; color:var(--sp-text-main);">Korespondensi Email Resmi</h3>
                <div style="font-size:11.5px; color:var(--sp-text-muted); margin-top:2px;">Draf otomatis siap kirim via Gmail Web atau dicatat ke sistem</div>
            </div>
            <button type="button" onclick="document.getElementById('modalEmail').close()" style="background:none; border:none; font-size:20px; color:var(--sp-text-muted); cursor:pointer;">&times;</button>
        </div>

        <div class="em-body">
            <div class="em-field">
                <label for="emToInput" id="emToLabel">Kepada (Alamat Email Tujuan)</label>
                <input type="text" class="em-input" id="emToInput" name="email_to" required placeholder="contoh@fktp-bpjs.id">
            </div>
            <div class="em-field">
                <label for="emSubjectInput">Subjek Email</label>
                <input type="text" class="em-input" id="emSubjectInput" name="email_subject" required>
            </div>
            <div class="em-field">
                <label for="emBodyInput">Isi Pemberitahuan</label>
                <textarea class="em-input" id="emBodyInput" rows="8" style="resize: vertical; line-height: 1.5;" required></textarea>
            </div>
        </div>

        <div class="em-foot">
            <button type="button" class="em-btn em-btn-ghost" onclick="document.getElementById('modalEmail').close()">Tutup</button>
            <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                <button type="button" class="em-btn em-btn-gmail" onclick="salinTeksEmail(this)">Salin Draf</button>
                <button type="button" class="em-btn em-btn-gmail" onclick="bukaDiGmailWeb()">Buka di Gmail Web &rarr;</button>
                <button type="submit" class="em-btn em-btn-primary">Simpan &amp; Catat Terkirim</button>
            </div>
        </div>
    </form>
</dialog>
<?php endif; ?>

<script>
const fktpMarkersData = <?= json_encode($mapMarkersJson, JSON_UNESCAPED_UNICODE) ?>;
const tglAcuanLabel   = <?= json_encode($tglAcuanFormatted, JSON_UNESCAPED_UNICODE) ?>;
const bccEmailsMassal = <?= json_encode($listEmailsBelum, JSON_UNESCAPED_UNICODE) ?>;
const isModeFktp      = <?= isUserFktp() ? 'true' : 'false' ?>;
const myFktpId        = <?= (int)$myFktpIdActive ?>;

let puspitaMap;
let streetLayer, satLayer;
let markersById = {};
let allLayerGroup;
let isMassalMode = false;

/* FUNGSI POP-UP EMAIL (BPJS) */
function bukaModalEmailMassal() {
    isMassalMode = true;
    document.getElementById('emModalHeading').textContent = `Email Pengingat Pelaporan (${bccEmailsMassal.length} FKTP)`;
    document.getElementById('emToLabel').textContent = 'Penerima Massal (BCC)';
    document.getElementById('emToInput').value = bccEmailsMassal.join(', ');
    document.getElementById('emSubjectInput').value = `[PUSPITA BPJS] Pengingat Pelaporan Okupansi Rawat Inap - ${tglAcuanLabel}`;
    document.getElementById('emBodyInput').value =
        `Yth. Pimpinan / Penanggung Jawab Pelaporan FKTP,\n\n` +
        `Berdasarkan pemantauan Sistem Informasi Monitoring Rawat Inap (PUSPITA) BPJS Kesehatan Cabang Tasikmalaya, kami sampaikan bahwa laporan okupansi rawat inap untuk tanggal ${tglAcuanLabel} belum tercatat pada sistem.\n\n` +
        `Mohon kiranya dapat segera melakukan penginputan data okupansi harian melalui aplikasi PUSPITA guna menjaga akurasi pemantauan ketersediaan tempat tidur di wilayah kerja.\n\n` +
        `Atas perhatian dan kerja samanya, kami ucapkan terima kasih.\n\n` +
        `Hormat kami,\nBidang PMU - BPJS Kesehatan Cabang Tasikmalaya`;
    document.getElementById('modalEmail').showModal();
}

function bukaModalEmailIndividu(namaFktp, emailFktp) {
    isMassalMode = false;
    document.getElementById('emModalHeading').textContent = `Pengingat Pelaporan - ${namaFktp}`;
    document.getElementById('emToLabel').textContent = 'Kepada (Alamat Email FKTP)';
    document.getElementById('emToInput').value = emailFktp || '';
    document.getElementById('emSubjectInput').value = `[PUSPITA BPJS] Pengingat Pelaporan Okupansi - ${namaFktp} (${tglAcuanLabel})`;
    document.getElementById('emBodyInput').value =
        `Yth. Penanggung Jawab Pelaporan ${namaFktp},\n\n` +
        `Berdasarkan pemantauan Sistem PUSPITA BPJS Kesehatan, data okupansi rawat inap untuk tanggal ${tglAcuanLabel} belum tercatat pada sistem.\n\n` +
        `Mohon dapat segera melakukan penginputan data harian melalui aplikasi PUSPITA.\n\n` +
        `Terima kasih,\nBidang PMU - BPJS Kesehatan Tasikmalaya`;
    document.getElementById('modalEmail').showModal();
}

function bukaModalEmailIrisan(item) {
    isMassalMode = false;
    const isIrisan = item.irisan > 0;
    document.getElementById('emModalHeading').textContent = isIrisan
        ? `Koordinasi Over Kapasitas - ${item.nama}`
        : `Korespondensi Resmi - ${item.nama}`;
    document.getElementById('emToLabel').textContent = 'Kepada (Alamat Email FKTP)';
    document.getElementById('emToInput').value = item.email || '';
    document.getElementById('emSubjectInput').value = isIrisan
        ? `[PUSPITA BPJS] Koordinasi Over Kapasitas (Irisan) - ${item.nama} (${tglAcuanLabel})`
        : `[PUSPITA BPJS] Konfirmasi Data Okupansi - ${item.nama} (${tglAcuanLabel})`;
    document.getElementById('emBodyInput').value = isIrisan
        ? `Yth. Pimpinan / Penanggung Jawab ${item.nama},\n\n` +
          `Berdasarkan pemantauan Sistem PUSPITA BPJS Kesehatan pada tanggal ${tglAcuanLabel}, tercatat terdapat ${item.irisan} ruangan yang mengalami over kapasitas (status irisan) dengan total ${item.pasien} pasien dari ${item.bed} kapasitas tempat tidur.\n\n` +
          `Mohon koordinasinya terkait validasi data harian serta pengaturan alur rujukan pasien rawat inap ke FKTP terdekat yang memiliki ketersediaan tempat tidur.\n\n` +
          `Hormat kami,\nBidang PMU - BPJS Kesehatan Tasikmalaya`
        : `Yth. Penanggung Jawab ${item.nama},\n\n` +
          `Terima kasih atas ketepatan pelaporan data okupansi rawat inap tanggal ${tglAcuanLabel} pada Sistem PUSPITA BPJS Kesehatan.\n\n` +
          `Hormat kami,\nBidang PMU - BPJS Kesehatan Tasikmalaya`;
    document.getElementById('modalEmail').showModal();
}

function bukaDiGmailWeb() {
    const toVal   = document.getElementById('emToInput').value.trim();
    const subVal  = document.getElementById('emSubjectInput').value.trim();
    const bodyVal = document.getElementById('emBodyInput').value;
    const paramRecipient = isMassalMode ? `bcc=${encodeURIComponent(toVal)}` : `to=${encodeURIComponent(toVal)}`;
    const gmailUrl = `https://mail.google.com/mail/?view=cm&fs=1&${paramRecipient}&su=${encodeURIComponent(subVal)}&body=${encodeURIComponent(bodyVal)}`;
    window.open(gmailUrl, '_blank', 'noopener');
}

function salinTeksEmail(btn) {
    const toVal   = document.getElementById('emToInput').value.trim();
    const subVal  = document.getElementById('emSubjectInput').value.trim();
    const bodyVal = document.getElementById('emBodyInput').value;
    navigator.clipboard.writeText(`Kepada: ${toVal}\nSubjek: ${subVal}\n\n${bodyVal}`).then(() => {
        const ori = btn.textContent;
        btn.textContent = 'Tersalin!';
        setTimeout(() => { btn.textContent = ori; }, 1800);
    });
}

const modalEl = document.getElementById('modalEmail');
if (modalEl) {
    modalEl.addEventListener('click', function(e) { if (e.target === this) this.close(); });
}

/* PETA INTERAKTIF LEAFLET */
document.addEventListener("DOMContentLoaded", function() {
    const myNode = isModeFktp ? fktpMarkersData.find(x => x.id === myFktpId) : null;
    const initCenter = myNode ? [myNode.lat, myNode.lng] : [-7.3050, 108.0850];
    const initZoom   = myNode ? 13 : 10;

    puspitaMap = L.map('puspitaLeafletMap', {
        center: initCenter,
        zoom: initZoom,
        zoomControl: true
    });

    streetLayer = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Street_Map/MapServer/tile/{z}/{y}/{x}', {
        attribution: '&copy; Esri &mdash; Esri, HERE, Garmin, OpenStreetMap',
        maxZoom: 18
    }).addTo(puspitaMap);

    satLayer = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', {
        attribution: '&copy; Esri Satelit',
        maxZoom: 18
    });

    allLayerGroup = L.layerGroup().addTo(puspitaMap);

    fktpMarkersData.forEach(item => {
        if (isModeFktp && myNode && item.wilayah !== myNode.wilayah) return;

        const isIrisan = item.irisan > 0;
        const isSelf   = item.is_self === true;
        const pinColorClass = isSelf ? 'pin-blue' : (isIrisan ? 'pin-red' : 'pin-green');

        const pinHtml = `
            <div class="custom-pin-wrap">
                ${(isIrisan || isSelf) ? '<div class="pin-pulse" style="' + (isSelf ? 'background:rgba(2,132,199,0.4);' : '') + '"></div>' : ''}
                <div class="pin-drop ${pinColorClass}"></div>
            </div>
        `;

        const customIcon = L.divIcon({
            html: pinHtml,
            className: '',
            iconSize: [30, 30],
            iconAnchor: [15, 28],
            popupAnchor: [0, -28]
        });

        const marker = L.marker([item.lat, item.lng], { icon: customIcon });
        marker.bindPopup(`
            <div style="font-family: inherit; min-width: 170px;">
                <div style="font-size: 10px; font-weight: 800; color: #64748b; text-transform: uppercase;">${isSelf ? 'FKTP ANDA &middot; ' : ''}${item.wilayah}</div>
                <div style="font-size: 13.5px; font-weight: 800; color: #0f172a; margin: 2px 0 6px;">${item.nama}</div>
                <div style="font-size: 11.5px; font-weight: 700; color: ${isIrisan ? '#dc2626' : '#059669'};">
                    ${isIrisan ? 'Irisan (' + item.irisan + ' ruang)' : 'Tersedia ' + item.sisa_bed + ' bed kosong'}
                </div>
            </div>
        `);

        marker.on('click', function() {
            updateInspectorPanel(item);
        });

        marker.wilayah = item.wilayah;
        marker.addTo(allLayerGroup);
        markersById[item.id] = { marker: marker, data: item };
    });

    if (isModeFktp && myNode) {
        updateInspectorPanel(myNode);
    }
});

function focusMyOwnFktp() {
    const target = markersById[myFktpId];
    if (!target) return;
    puspitaMap.flyTo(target.marker.getLatLng(), 14, { duration: 1.0 });
    target.marker.openPopup();
    updateInspectorPanel(target.data);
}

function switchBaseMap(type) {
    const btnStreet = document.getElementById('btnLayerStreet');
    const btnSat = document.getElementById('btnLayerSat');
    if (type === 'satellite') {
        puspitaMap.removeLayer(streetLayer);
        satLayer.addTo(puspitaMap);
        btnSat.classList.add('active');
        btnStreet.classList.remove('active');
    } else {
        puspitaMap.removeLayer(satLayer);
        streetLayer.addTo(puspitaMap);
        btnStreet.classList.add('active');
        btnSat.classList.remove('active');
    }
}

function zoomWilayahMap(wilayah, btn) {
    document.querySelectorAll('#mapWilayahFilter .gmap-pill').forEach(p => p.classList.remove('active'));
    btn.classList.add('active');

    Object.values(markersById).forEach(obj => {
        if (wilayah === 'ALL' || obj.data.wilayah === wilayah) {
            if (!allLayerGroup.hasLayer(obj.marker)) allLayerGroup.addLayer(obj.marker);
        } else {
            if (allLayerGroup.hasLayer(obj.marker)) allLayerGroup.removeLayer(obj.marker);
        }
    });

    if (wilayah === 'Kota Tasikmalaya') {
        puspitaMap.flyTo([-7.3274, 108.2207], 13, { duration: 1.2 });
    } else if (wilayah === 'Kabupaten Tasikmalaya') {
        puspitaMap.flyTo([-7.3650, 108.1350], 11, { duration: 1.2 });
    } else if (wilayah === 'Kabupaten Garut') {
        puspitaMap.flyTo([-7.2279, 107.9087], 11, { duration: 1.2 });
    } else {
        puspitaMap.flyTo([-7.3050, 108.0850], 10, { duration: 1.2 });
    }
}

function focusMarkerById(id) {
    const target = markersById[id];
    if (!target) return;
    if (!allLayerGroup.hasLayer(target.marker)) {
        allLayerGroup.addLayer(target.marker);
    }
    puspitaMap.flyTo(target.marker.getLatLng(), 14, { duration: 1.2 });
    target.marker.openPopup();
    updateInspectorPanel(target.data);
}

function hitungJarakKm(lat1, lon1, lat2, lon2) {
    const R = 6371;
    const dLat = (lat2 - lat1) * Math.PI / 180;
    const dLon = (lon2 - lon1) * Math.PI / 180;
    const a = Math.sin(dLat/2) * Math.sin(dLat/2) +
              Math.cos(lat1 * Math.PI / 180) * Math.cos(lat2 * Math.PI / 180) *
              Math.sin(dLon/2) * Math.sin(dLon/2);
    const c = 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
    return R * c;
}

function cariRujukanTerdekat(asal) {
    return fktpMarkersData
        .filter(k => k.id !== asal.id && k.irisan === 0 && k.sisa_bed > 0 && k.wilayah === asal.wilayah)
        .map(k => ({
            ...k,
            jarak: hitungJarakKm(asal.lat, asal.lng, k.lat, k.lng)
        }))
        .sort((a, b) => a.jarak - b.jarak)
        .slice(0, 3);
}

function updateInspectorPanel(item) {
    const box = document.getElementById('petaInfoBox');
    const isIrisan = item.irisan > 0;
    const badgeBg = isIrisan ? '#fef2f2' : '#ecfdf5';
    const badgeColor = isIrisan ? '#dc2626' : '#059669';
    const badgeBorder = isIrisan ? '#fecaca' : '#a7f3d0';
    const statusText = isIrisan ? `Terdeteksi Irisan (${item.irisan} Ruangan)` : `Kapasitas Aman (${item.sisa_bed} Bed Tersedia)`;
    const gmapsSearchUrl = `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent('Puskesmas ' + item.nama + ' ' + item.wilayah)}`;

    let referralHtml = '';
    if (isIrisan || (isModeFktp && item.is_self)) {
        const kandidat = cariRujukanTerdekat(item);
        if (kandidat.length > 0) {
            const listRows = kandidat.map(k => {
                const routeUrl = `https://www.google.com/maps/dir/?api=1&origin=${item.lat},${item.lng}&destination=${k.lat},${k.lng}`;
                return `
                    <div class="referral-item">
                        <div>
                            <div style="font-weight: 700; color: var(--sp-text-main);">${k.nama}</div>
                            <div style="font-size: 11px; color: #059669; font-weight: 600;">Tersedia ${k.sisa_bed} bed &middot; ±${k.jarak.toFixed(1)} km</div>
                        </div>
                        <a href="${routeUrl}" target="_blank" rel="noopener" style="font-size: 11px; font-weight: 700; color: var(--sp-primary); text-decoration: none; padding: 4px 8px; border: 1px solid #bfdbfe; border-radius: 6px; background: #eff6ff;">
                            Rute &rarr;
                        </a>
                    </div>
                `;
            }).join('');

            referralHtml = `
                <div class="referral-box">
                    <div style="font-size: 11px; font-weight: 800; color: var(--sp-primary); text-transform: uppercase; letter-spacing: 0.4px; margin-bottom: 6px;">
                        ${isModeFktp ? 'Jejaring FKTP Rujukan Terdekat' : 'Rekomendasi Rujukan Terdekat'}
                    </div>
                    ${listRows}
                </div>
            `;
        }
    }

    const emailBtnHtml = !isModeFktp ? `
        <button type="button" onclick='bukaModalEmailIrisan(${JSON.stringify(item)})' style="width: 100%; text-align: center; background: var(--sp-bg-main); color: var(--sp-primary); border: 1px solid #bfdbfe; padding: 8px; border-radius: 9px; font-size: 12px; font-weight: 700; cursor: pointer;">
            Kirim Email Tindak Lanjut
        </button>
    ` : '';

    box.innerHTML = `
        <div>
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                <span style="font-size: 10.5px; font-weight: 800; text-transform: uppercase; color: var(--sp-primary); letter-spacing: 0.5px;">
                    ${item.is_self ? 'LOKASI FKTP ANDA' : item.wilayah}
                </span>
                <span style="font-size: 11px; color: var(--sp-text-muted); font-weight: 600; font-family: monospace;">${item.kode}</span>
            </div>
            <h4 style="font-size: 16px; font-weight: 800; color: var(--sp-text-main); margin: 0 0 10px; line-height: 1.3;">${item.nama}</h4>
            
            <div style="background: ${badgeBg}; border: 1px solid ${badgeBorder}; color: ${badgeColor}; padding: 9px 12px; border-radius: 9px; font-size: 12px; font-weight: 700; margin-bottom: 12px; display: flex; align-items: center; gap: 8px;">
                <span style="width: 8px; height: 8px; border-radius: 50%; background: ${badgeColor};"></span>
                ${statusText}
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-bottom: 12px;">
                <div style="background: var(--sp-bg-main); padding: 9px 12px; border-radius: 9px; border: 1px solid var(--sp-border-card);">
                    <div style="font-size: 11px; color: var(--sp-text-muted); font-weight: 600;">Pasien / Bed</div>
                    <div style="font-weight: 800; color: var(--sp-text-main); font-size: 14px; margin-top: 2px;">${item.pasien} <span style="font-size: 11.5px; font-weight: 500; color: var(--sp-text-muted);">/ ${item.bed}</span></div>
                </div>
                <div style="background: var(--sp-bg-main); padding: 9px 12px; border-radius: 9px; border: 1px solid var(--sp-border-card);">
                    <div style="font-size: 11px; color: var(--sp-text-muted); font-weight: 600;">BOR Harian</div>
                    <div style="font-weight: 800; color: var(--sp-text-main); font-size: 14px; margin-top: 2px;">${item.bor}%</div>
                </div>
            </div>

            ${referralHtml}

            <div style="display: flex; flex-direction: column; gap: 7px;">
                ${!isModeFktp ? `
                <a href="matriks-okupansi.php?fktp_id=${item.id}" style="display: block; text-align: center; background: var(--sp-primary); color: #fff; text-decoration: none; padding: 9px; border-radius: 9px; font-size: 12px; font-weight: 700;">
                    Buka Matriks Okupansi &rarr;
                </a>` : ''}
                ${emailBtnHtml}
                <a href="${gmapsSearchUrl}" target="_blank" rel="noopener" style="display: block; text-align: center; background: var(--sp-bg-main); color: var(--sp-text-main); border: 1px solid var(--sp-border-card); text-decoration: none; padding: 8px; border-radius: 9px; font-size: 12px; font-weight: 700;">
                    Buka Lokasi di Google Maps
                </a>
            </div>
        </div>
    `;
}
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>