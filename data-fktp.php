<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

requireRole(['admin_bpjs', 'verifikator_bpjs']);
$pdo = getConnection();

/* ==================================================================
- AJAX ENDPOINT: Mengambil detail FKTP untuk Modal
- ================================================================== */
if (isset($_GET['ajax_detail'])) {
    $id = (int)$_GET['ajax_detail'];
    
    $st = $pdo->prepare("SELECT kode_fktp, jenis_fktp, wilayah FROM fktp WHERE id = ?");
    $st->execute([$id]);
    $fInfo = $st->fetch();
    
    if (!$fInfo) {
        echo '<div style="padding: 20px; color: #dc2626; text-align: center;">Data FKTP tidak ditemukan.</div>';
        exit;
    }

    $stTgl = $pdo->prepare("SELECT MAX(o.tanggal) FROM okupansi_harian o JOIN ruangan r ON o.ruangan_id = r.id WHERE r.fktp_id = ?");
    $stTgl->execute([$id]);
    $tglTerakhir = $stTgl->fetchColumn();
    
    $tglLabel = $tglTerakhir ? strtoupper(date('d M', strtotime($tglTerakhir))) : '-';

    // Hitung Skor Kepatuhan Bulan Terakhir di Modal Detail
    $skorModal = 0;
    $hariInputModal = 0;
    $pembagiModal = 30;
    $periodeLabelModal = '-';
    if ($tglTerakhir) {
        $refTs = strtotime($tglTerakhir);
        $awalM = date('Y-m-01', $refTs);
        $akhirM = date('Y-m-t', $refTs);
        $pembagiModal = (date('Y-m', $refTs) === date('Y-m')) ? max(1, (int)date('j')) : (int)date('t', $refTs);
        $periodeLabelModal = namaBulan((int)date('n', $refTs)) . ' ' . date('Y', $refTs);

        $stSkorM = $pdo->prepare("SELECT COUNT(DISTINCT o.tanggal) FROM okupansi_harian o JOIN ruangan r ON o.ruangan_id = r.id WHERE r.fktp_id = ? AND o.tanggal BETWEEN ? AND ?");
        $stSkorM->execute([$id, $awalM, $akhirM]);
        $hariInputModal = (int)$stSkorM->fetchColumn();
        $skorModal = (int)min(100, round(($hariInputModal / $pembagiModal) * 100));
    }

    $stR = $pdo->prepare("
        SELECT r.nama_ruangan, r.kapasitas_bed, o.jumlah_pasien, o.status
        FROM ruangan r
        LEFT JOIN okupansi_harian o ON o.ruangan_id = r.id AND o.tanggal = ?
        WHERE r.fktp_id = ?
        ORDER BY r.nama_ruangan
    ");
    $stR->execute([$tglTerakhir, $id]);
    $ruangan = $stR->fetchAll();

    $totalBed = 0;
    $irisanCount = 0;
    $htmlRows = '';

    foreach ($ruangan as $r) {
        $totalBed += (int)$r['kapasitas_bed'];
        if (($r['status'] ?? '') === 'irisan') $irisanCount++;
        $pasien = $r['jumlah_pasien'] !== null ? (int)$r['jumlah_pasien'] : '—';
        $htmlRows .= '<tr>
                        <td style="padding:12px; border-bottom:1px solid #e2e8f0; font-size:14px;">' . e($r['nama_ruangan']) . '</td>
                        <td style="padding:12px; border-bottom:1px solid #e2e8f0; font-size:14px;">' . (int)$r['kapasitas_bed'] . '</td>
                        <td style="padding:12px; border-bottom:1px solid #e2e8f0; font-size:14px;">' . $pasien . '</td>
                      </tr>';
    }

    echo '<div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 12px; margin-bottom: 16px; font-size: 14px; color: #64748b;">';
    echo '<div>';
    echo e($fInfo['kode_fktp']) . ' &middot; ' . e($fInfo['jenis_fktp']) . ' &middot; ' . e($fInfo['wilayah']) . '<br>';
    echo 'Total bed: <strong style="color:#0f172a">' . $totalBed . '</strong>';
    echo '</div>';
    echo '<div style="background: #f8fafc; border: 1px solid #e2e8f0; padding: 8px 14px; border-radius: 8px; text-align: right;">';
    echo '<div style="font-size: 11px; font-weight: 700; text-transform: uppercase; color: #64748b;">Skor Kepatuhan (' . e($periodeLabelModal) . ')</div>';
    echo '<div style="font-size: 16px; font-weight: 800; color: #1e3a8a;">' . $skorModal . ' / 100 <span style="font-size: 12px; font-weight: 500; color: #64748b;">(' . $hariInputModal . '/' . $pembagiModal . ' hari)</span></div>';
    echo '</div>';
    echo '</div>';

    echo '<div style="overflow-x: auto; border: 1px solid #e2e8f0; border-radius: 8px;">';
    echo '<table style="width: 100%; border-collapse: collapse; font-size: 14px;">';
    echo '<thead><tr style="background: #f8fafc; border-bottom: 1px solid #e2e8f0;">
            <th style="padding: 12px; text-align: left; color: #64748b; font-weight: 700; font-size: 12px;">RUANGAN</th>
            <th style="padding: 12px; text-align: left; color: #64748b; font-weight: 700; font-size: 12px;">BED</th>
            <th style="padding: 12px; text-align: left; color: #64748b; font-weight: 700; font-size: 12px;">PASIEN ' . e($tglLabel) . '</th>
          </tr></thead>';
    echo '<tbody style="background: #ffffff;">';
    echo $htmlRows ?: '<tr><td colspan="3" style="padding: 20px; text-align: center; color: #64748b;">Belum ada data ruangan.</td></tr>';
    echo '</tbody>';
    echo '</table>';
    echo '</div>';

    echo '<div style="margin-top: 16px; font-size: 14px; color: #64748b;">Ruangan dengan irisan: <strong style="color:#dc2626">' . $irisanCount . '</strong></div>';
    exit;
}

const PER_PAGE_FKTP = 25;

$errors = [];
$form   = ['id' => 0, 'kode_fktp' => '', 'nama_fktp' => '', 'alamat' => '', 'jenis_fktp' => 'Puskesmas',
           'wilayah' => WILAYAH_LIST[0], 'telepon' => '', 'email' => ''];
$showForm = false;
$showImport = false;

/* PROSES POST */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireRole(['admin_bpjs']); 
    if (!isset($_POST['aksi']) || $_POST['aksi'] !== 'import_csv') { csrfVerify(); }
    $aksi = (string)($_POST['aksi'] ?? '');
    $uid  = (int)$_SESSION['user_id'];

    if ($aksi === 'simpan') {
        $form['id']         = inputInt($_POST, 'id', 0, 0, PHP_INT_MAX);
        $form['kode_fktp']  = trim((string)($_POST['kode_fktp'] ?? ''));
        $form['nama_fktp']  = trim((string)($_POST['nama_fktp'] ?? ''));
        $form['alamat']     = trim((string)($_POST['alamat'] ?? ''));
        $form['jenis_fktp'] = (string)($_POST['jenis_fktp'] ?? '');
        $form['wilayah']    = (string)($_POST['wilayah'] ?? '');
        $form['telepon']    = trim((string)($_POST['telepon'] ?? ''));
        $form['email']      = trim((string)($_POST['email'] ?? ''));

        if ($form['kode_fktp'] === '' || mb_strlen($form['kode_fktp']) > 20 || !preg_match('/^[A-Za-z0-9._\/-]+$/', $form['kode_fktp'])) { $errors[] = 'Kode FKTP wajib diisi (maks. 20 karakter).'; }
        if ($form['nama_fktp'] === '' || mb_strlen($form['nama_fktp']) > 100) { $errors[] = 'Nama FKTP wajib diisi (maks. 100 karakter).'; }
        if ($form['alamat'] === '') { $errors[] = 'Alamat wajib diisi.'; }
        if (!in_array($form['jenis_fktp'], JENIS_FKTP_LIST, true)) { $errors[] = 'Jenis FKTP tidak valid.'; }
        if (!in_array($form['wilayah'], WILAYAH_LIST, true)) { $errors[] = 'Wilayah tidak valid.'; }
        if ($form['telepon'] === '') { $form['telepon'] = '-'; }
        if ($form['email'] !== '' && (mb_strlen($form['email']) > 100 || !filter_var($form['email'], FILTER_VALIDATE_EMAIL))) { $errors[] = 'Format email tidak valid.'; }

        if (!$errors) {
            $cek = $pdo->prepare('SELECT id FROM fktp WHERE kode_fktp = ? AND id <> ? LIMIT 1');
            $cek->execute([$form['kode_fktp'], $form['id']]);
            if ($cek->fetchColumn()) { $errors[] = 'Kode FKTP sudah digunakan.'; }
        }

        if (!$errors) {
            $emailDb = $form['email'] === '' ? null : $form['email'];
            if ($form['id'] > 0) {
                $stmt = $pdo->prepare('UPDATE fktp SET kode_fktp = ?, nama_fktp = ?, alamat = ?, jenis_fktp = ?, wilayah = ?, telepon = ?, email = ? WHERE id = ?');
                $stmt->execute([$form['kode_fktp'], $form['nama_fktp'], $form['alamat'], $form['jenis_fktp'], $form['wilayah'], $form['telepon'], $emailDb, $form['id']]);
                logAktivitas($pdo, $uid, 'Mengubah data FKTP', 'fktp', "ID {$form['id']}: {$form['nama_fktp']}");
                setFlash('success', 'Data FKTP berhasil diperbarui.');
            } else {
                $stmt = $pdo->prepare('INSERT INTO fktp (kode_fktp, nama_fktp, alamat, jenis_fktp, wilayah, telepon, email) VALUES (?, ?, ?, ?, ?, ?, ?)');
                $stmt->execute([$form['kode_fktp'], $form['nama_fktp'], $form['alamat'], $form['jenis_fktp'], $form['wilayah'], $form['telepon'], $emailDb]);
                logAktivitas($pdo, $uid, 'Menambah data FKTP', 'fktp', "ID " . $pdo->lastInsertId() . ": {$form['nama_fktp']}");
                setFlash('success', 'FKTP berhasil ditambahkan.');
            }
            header('Location: data-fktp.php');
            exit;
        }
        $showForm = true; 
    }
    
    if ($aksi === 'import_csv') {
        if (!isset($_FILES['file_csv']) || $_FILES['file_csv']['error'] !== UPLOAD_ERR_OK) {
            $errors[] = 'Terjadi kesalahan saat mengunggah file CSV.';
        } else {
            $file = $_FILES['file_csv']['tmp_name'];
            $handle = fopen($file, "r");
            if ($handle !== FALSE) {
                fgetcsv($handle, 1000, ",");
                $berhasil = 0; $gagal = 0;
                $pdo->beginTransaction();
                $stmt = $pdo->prepare('INSERT INTO fktp (kode_fktp, nama_fktp, jenis_fktp, wilayah, alamat, telepon) VALUES (?, ?, ?, ?, ?, ?)');
                $cek = $pdo->prepare('SELECT id FROM fktp WHERE kode_fktp = ? LIMIT 1');
                
                while (($data = fgetcsv($handle, 1000, ",")) !== FALSE) {
                    if (count($data) >= 6) {
                        $kode = trim($data[0]); $nama = trim($data[1]); $jenis = trim($data[2]);
                        $wilayah = trim($data[3]); $alamat = trim($data[4]); $telepon = trim($data[5]);
                        if($alamat === '') $alamat = '-'; if($telepon === '') $telepon = '-';
                        if (!in_array($jenis, JENIS_FKTP_LIST, true)) $jenis = 'Lainnya';
                        if (!in_array($wilayah, WILAYAH_LIST, true)) $wilayah = WILAYAH_LIST[0];
                        if ($kode !== '' && $nama !== '') {
                            $cek->execute([$kode]);
                            if (!$cek->fetchColumn()) {
                                try { $stmt->execute([$kode, $nama, $jenis, $wilayah, $alamat, $telepon]); $berhasil++; } catch (PDOException $e) { $gagal++; }
                            } else { $gagal++; }
                        } else { $gagal++; }
                    }
                }
                fclose($handle);
                $pdo->commit();
                logAktivitas($pdo, $uid, 'Import CSV FKTP', 'fktp', "Berhasil: $berhasil, Gagal: $gagal.");
                setFlash('success', "Import Selesai. $berhasil ditambahkan, $gagal dilewati.");
                header('Location: data-fktp.php');
                exit;
            } else { $errors[] = 'Gagal membaca isi file CSV.'; }
        }
        $showImport = true;
    }

    if ($aksi === 'hapus') {
        $id = inputInt($_POST, 'id', 0, 0, PHP_INT_MAX);
        $st = $pdo->prepare('SELECT f.nama_fktp, f.kode_fktp, (SELECT COUNT(*) FROM users u WHERE u.fktp_id = f.id) AS jml_user, (SELECT COUNT(*) FROM ruangan r WHERE r.fktp_id = f.id) AS jml_ruangan FROM fktp f WHERE f.id = ?');
        $st->execute([$id]);
        $row = $st->fetch();
        if (!$row) { setFlash('danger', 'Data tidak ditemukan.'); }
        elseif ((int)$row['jml_user'] > 0) { setFlash('danger', 'FKTP masih memiliki akun pengguna.'); }
        else {
            $pdo->prepare('DELETE FROM fktp WHERE id = ?')->execute([$id]);
            logAktivitas($pdo, $uid, 'Menghapus data FKTP', 'fktp', "ID {$id}: {$row['nama_fktp']}");
            setFlash('success', 'FKTP telah dihapus.');
        }
        header('Location: data-fktp.php');
        exit;
    }
}

/* MODE FORM */
if (!$errors && $_SERVER['REQUEST_METHOD'] === 'GET' && isAdminBpjs()) {
    if (isset($_GET['edit'])) {
        $st = $pdo->prepare('SELECT id, kode_fktp, nama_fktp, alamat, jenis_fktp, wilayah, telepon, email FROM fktp WHERE id = ?');
        $st->execute([inputInt($_GET, 'edit', 0, 0, PHP_INT_MAX)]);
        $row = $st->fetch();
        if ($row) { $form = array_merge($form, array_map(fn($v) => $v === null ? '' : $v, $row)); $showForm = true; }
        else { setFlash('danger', 'Data tidak ditemukan.'); header('Location: data-fktp.php'); exit; }
    } elseif (isset($_GET['tambah'])) { $showForm = true; } 
    elseif (isset($_GET['import'])) { $showImport = true; }
}

/* PENENTUAN PERIODE ACUAN SKOR KEPATUHAN */
$tglMaxData = $pdo->query("SELECT MAX(tanggal) FROM okupansi_harian")->fetchColumn();
$refTime    = $tglMaxData ? strtotime($tglMaxData) : time();
$skorAwal   = date('Y-m-01', $refTime);
$skorAkhir  = date('Y-m-t', $refTime);
$skorPembagi = (date('Y-m', $refTime) === date('Y-m'))
    ? max(1, (int)date('j'))
    : (int)date('t', $refTime);
$labelPeriodeSkor = namaBulan((int)date('n', $refTime)) . ' ' . date('Y', $refTime);

/* DAFTAR FKTP */
$q     = trim((string)($_GET['q'] ?? ''));
$jenis = (string)($_GET['jenis'] ?? '');
$sort  = (string)($_GET['sort'] ?? 'nama');
$page  = inputInt($_GET, 'page', 1, 1, 100000);

[$sc, $sp] = fktpScope('f');
$where  = "WHERE 1=1 {$sc}";
$params = $sp;
if ($q !== '') {
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $where .= ' AND (f.nama_fktp LIKE ? OR f.kode_fktp LIKE ? OR f.alamat LIKE ?)';
    array_push($params, $like, $like, $like);
}
if (in_array($jenis, JENIS_FKTP_LIST, true)) {
    $where .= ' AND f.jenis_fktp = ?';
    $params[] = $jenis;
}

$st = $pdo->prepare("SELECT COUNT(*) FROM fktp f {$where}");
$st->execute($params);
$total      = (int)$st->fetchColumn();
$totalPages = max(1, (int)ceil($total / PER_PAGE_FKTP));
$page       = min($page, $totalPages);
$offset     = ($page - 1) * PER_PAGE_FKTP;
$limit      = PER_PAGE_FKTP;

$orderBy = ($sort === 'skor_desc')
    ? 'hari_input DESC, f.nama_fktp ASC'
    : (($sort === 'skor_asc') ? 'hari_input ASC, f.nama_fktp ASC' : 'f.nama_fktp ASC');

$sqlDaftar = "
    SELECT 
        f.*, 
        (SELECT COUNT(*) FROM ruangan r WHERE r.fktp_id = f.id) AS jml_ruangan, 
        (SELECT COALESCE(SUM(r.kapasitas_bed), 0) FROM ruangan r WHERE r.fktp_id = f.id) AS jml_bed,
        (
            SELECT COUNT(DISTINCT o.tanggal) 
            FROM okupansi_harian o 
            JOIN ruangan r2 ON r2.id = o.ruangan_id 
            WHERE r2.fktp_id = f.id AND o.tanggal BETWEEN ? AND ?
        ) AS hari_input
    FROM fktp f 
    {$where} 
    ORDER BY {$orderBy} 
    LIMIT {$limit} OFFSET {$offset}
";
$st = $pdo->prepare($sqlDaftar);
$st->execute(array_merge([$skorAwal, $skorAkhir], $params));
$daftar = $st->fetchAll();

$queryAktif = array_filter(['q' => $q, 'jenis' => $jenis, 'sort' => ($sort !== 'nama' ? $sort : '')], fn($v) => $v !== '');
$wilayahAktif = wilayahAktif();
$urlSemuaWilayah = 'data-fktp.php?' . http_build_query($queryAktif + ['wilayah' => '']);

$pageTitle = 'Data FKTP';
include __DIR__ . '/includes/header.php';
?>

<style>
    /* Gaya Khusus Halaman Data FKTP */
    .page-actions { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 24px; }
    .period-pill {
        display: inline-flex; align-items: center; gap: 8px;
        background: #eff6ff; color: #1e3a8a; border: 1px solid #bfdbfe;
        padding: 8px 14px; border-radius: 8px; font-size: 13px; font-weight: 600;
    }
    
    /* Tombol Atas */
    .btn-modern { display: inline-flex; align-items: center; gap: 8px; padding: 10px 20px; border-radius: 8px; font-size: 14px; font-weight: 600; text-decoration: none; cursor: pointer; transition: all 0.2s; border: none; outline: none; }
    .btn-primary { background: #1e3a8a; color: #ffffff; box-shadow: 0 4px 12px rgba(30, 58, 138, 0.2); }
    .btn-primary:hover { background: #0f172a; transform: translateY(-1px); }
    .btn-outline { background: #ffffff; color: #475569; border: 1px solid #e2e8f0; }
    .btn-outline:hover { background: #f8fafc; border-color: #cbd5e1; color: #0f172a; }

    .glass-card { background: #ffffff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 24px; box-shadow: 0 2px 10px rgba(0,0,0,0.02); margin-bottom: 24px; }
    .glass-card h3 { font-size: 18px; font-weight: 800; color: #0f172a; margin-top: 0; margin-bottom: 20px; }
    
    .form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 24px; }
    .form-full { grid-column: span 2; }
    .form-group label { display: block; font-size: 12px; font-weight: 700; color: #64748b; margin-bottom: 8px; text-transform: uppercase; letter-spacing: 0.5px; }
    .form-control { width: 100%; padding: 12px 16px; border-radius: 8px; border: 1px solid #e2e8f0; background: #f8fafc; font-size: 14px; color: #0f172a; outline: none; transition: all 0.2s; box-sizing: border-box; }
    .form-control:focus { border-color: #1e3a8a; background: #ffffff; box-shadow: 0 0 0 3px rgba(30, 58, 138, 0.1); }
    textarea.form-control { resize: vertical; min-height: 100px; }

    /* TABEL MODERN */
    .table-container { overflow-x: auto; margin: 0 -24px; padding: 0 24px; }
    .table-modern { width: 100%; border-collapse: collapse; text-align: left; }
    .table-modern th { 
        padding: 16px 12px; font-size: 12px; font-weight: 700; color: #64748b; 
        text-transform: uppercase; letter-spacing: 0.5px;
        border-bottom: 2px solid #f1f5f9; background: transparent; white-space: nowrap; 
    }
    .table-modern td { 
        padding: 18px 12px; font-size: 14px;
        font-weight: 500; color: #334155; 
        border-bottom: 1px solid #f1f5f9; 
        vertical-align: middle;
    }
    .table-modern tr:hover { background-color: #f8fafc; }
    .table-modern tr:last-child td { border-bottom: none; }

    /* KOMPONEN SKOR KEPATUHAN */
    .skor-wrap { min-width: 145px; }
    .skor-top { display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px; gap: 8px; }
    .skor-num { font-size: 14px; font-weight: 800; color: #0f172a; }
    .skor-badge { font-size: 10.5px; font-weight: 700; padding: 2px 7px; border-radius: 5px; white-space: nowrap; }
    .skor-badge.high { background: #ecfdf5; color: #059669; border: 1px solid #a7f3d0; }
    .skor-badge.mid  { background: #fffbeb; color: #d97706; border: 1px solid #fde68a; }
    .skor-badge.low  { background: #fef2f2; color: #dc2626; border: 1px solid #fecaca; }
    .skor-track { width: 100%; height: 6px; background: #e2e8f0; border-radius: 99px; overflow: hidden; }
    .skor-fill { height: 100%; border-radius: 99px; transition: width 0.4s ease; }
    .skor-fill.high { background: #10b981; }
    .skor-fill.mid  { background: #f59e0b; }
    .skor-fill.low  { background: #ef4444; }
    .skor-sub { font-size: 11px; color: #64748b; margin-top: 4px; }
    
    /* Tombol Aksi Minimalis */
    .action-group { display: flex; gap: 6px; justify-content: flex-end; }
    .btn-action { 
        padding: 6px 12px; border-radius: 6px; font-size: 13px; font-weight: 600; 
        text-decoration: none; transition: all 0.2s; cursor: pointer; 
        display: inline-flex; align-items: center; gap: 4px;
    }
    .btn-edit { background: transparent; color: #475569; }
    .btn-edit:hover { background: #f1f5f9; color: #1e3a8a; }
    .btn-delete { background: transparent; color: #ef4444; border: none; }
    .btn-delete:hover { background: #fef2f2; }

    .alert-modern { padding: 16px 20px; border-radius: 8px; margin-bottom: 24px; font-size: 14px; font-weight: 500; }
    .alert-danger { background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; }
    .alert-info { background: #f0f9ff; color: #075985; border: 1px solid #bae6fd; }

    /* NATIVE DIALOG STYLING */
    dialog#modalFktp {
        border: none; border-radius: 16px; padding: 0; max-width: 600px; width: 90%;
        box-shadow: 0 25px 50px -12px rgba(0,0,0,0.5); background: #ffffff;
        color: #0f172a; margin: auto;
    }
    dialog#modalFktp::backdrop {
        background: rgba(15, 23, 42, 0.6); backdrop-filter: blur(4px);
    }
    .modal-header { padding: 20px 24px; border-bottom: 1px solid #e2e8f0; }
    .modal-body { padding: 24px; max-height: 60vh; overflow-y: auto; }
    .modal-footer { padding: 16px 24px; border-top: 1px solid #e2e8f0; text-align: right; }
</style>

<div class="page-actions">
    <div class="period-pill">
        <span>&#128202; Acuan Skor Kepatuhan: <strong><?= e($labelPeriodeSkor) ?></strong> (<?= $skorPembagi ?> hari)</span>
    </div>

    <?php if (isAdminBpjs() && !$showForm && !$showImport): ?>
        <div style="display: flex; gap: 10px;">
            <a href="data-fktp.php?tambah=1" class="btn-modern btn-primary">Tambah FKTP</a>
            <a href="data-fktp.php?import=1" class="btn-modern btn-outline">Import CSV</a>
        </div>
    <?php endif; ?>
</div>

<?php if ($wilayahAktif !== null): ?>
    <div class="alert-modern alert-info" style="display:flex; justify-content:space-between; align-items:center;">
        <span>Data sedang difilter berdasarkan wilayah <strong><?= e($wilayahAktif) ?></strong>.</span>
        <a href="<?= e($urlSemuaWilayah) ?>" class="btn-action btn-edit">Tampilkan Semua</a>
    </div>
<?php endif; ?>

<?php if ($errors): ?>
    <div class="alert-modern alert-danger">
        <strong>Terdapat masalah:</strong>
        <?php foreach ($errors as $err): ?><div style="margin-top:4px;">• <?= e($err) ?></div><?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if ($showImport && isAdminBpjs()): ?>
<div class="glass-card" id="formImport">
    <h3>Import Data FKTP (CSV)</h3>
    <div class="alert-modern alert-info" style="margin-bottom:20px; font-size:13px;">
        Pastikan file CSV memiliki susunan kolom: <strong>Kode_FKTP, Nama_FKTP, Jenis, Wilayah, Alamat, Telepon</strong>. Baris pertama (header) akan diabaikan.
    </div>
    <form method="post" action="data-fktp.php" enctype="multipart/form-data">
        <input type="hidden" name="aksi" value="import_csv">
        <div class="form-grid">
            <div class="form-group form-full">
                <label for="file_csv">Pilih File CSV <span style="color:red">*</span></label>
                <input class="form-control" type="file" id="file_csv" name="file_csv" accept=".csv" required>
            </div>
        </div>
        <div style="display:flex; gap:12px;">
            <button type="submit" class="btn-modern btn-primary">Upload & Import</button>
            <a href="data-fktp.php" class="btn-modern btn-outline">Batal</a>
        </div>
    </form>
</div>
<?php endif; ?>

<?php if ($showForm && isAdminBpjs()): ?>
<div class="glass-card" id="formFktp">
    <h3><?= $form['id'] ? 'Ubah Data FKTP' : 'Tambah FKTP Baru' ?></h3>
    <form method="post" action="data-fktp.php" autocomplete="off">
        <?= csrfField() ?>
        <input type="hidden" name="aksi" value="simpan">
        <input type="hidden" name="id" value="<?= (int)$form['id'] ?>">

        <div class="form-grid">
            <div class="form-group">
                <label for="kode_fktp">Kode FKTP <span style="color:red">*</span></label>
                <input class="form-control" id="kode_fktp" name="kode_fktp" maxlength="20" required value="<?= e($form['kode_fktp']) ?>">
            </div>
            <div class="form-group">
                <label for="nama_fktp">Nama FKTP <span style="color:red">*</span></label>
                <input class="form-control" id="nama_fktp" name="nama_fktp" maxlength="100" required value="<?= e($form['nama_fktp']) ?>">
            </div>
            <div class="form-group">
                <label for="jenis_fktp">Jenis FKTP <span style="color:red">*</span></label>
                <select class="form-control" id="jenis_fktp" name="jenis_fktp" required>
                    <?php foreach (JENIS_FKTP_LIST as $j): ?>
                        <option value="<?= e($j) ?>" <?= $form['jenis_fktp'] === $j ? 'selected' : '' ?>><?= e($j) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="wilayah_form">Wilayah <span style="color:red">*</span></label>
                <select class="form-control" id="wilayah_form" name="wilayah" required>
                    <?php foreach (WILAYAH_LIST as $w): ?>
                        <option value="<?= e($w) ?>" <?= $form['wilayah'] === $w ? 'selected' : '' ?>><?= e($w) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="telepon">Telepon</label>
                <input class="form-control" id="telepon" name="telepon" maxlength="20" value="<?= e($form['telepon'] === '-' ? '' : $form['telepon']) ?>" placeholder="Kosongkan bila tidak ada">
            </div>
            <div class="form-group">
                <label for="email">Email</label>
                <input class="form-control" type="email" id="email" name="email" maxlength="100" value="<?= e($form['email']) ?>">
            </div>
            <div class="form-group form-full">
                <label for="alamat">Alamat <span style="color:red">*</span></label>
                <textarea class="form-control" id="alamat" name="alamat" required><?= e($form['alamat']) ?></textarea>
            </div>
        </div>
        <div style="display:flex; gap:12px;">
            <button type="submit" class="btn-modern btn-primary">Simpan</button>
            <a href="data-fktp.php" class="btn-modern btn-outline">Batal</a>
        </div>
    </form>
</div>
<?php endif; ?>

<div class="glass-card">
    <form method="get" style="display:flex; gap:12px; margin-bottom:24px; flex-wrap:wrap;">
        <div style="flex:1; min-width: 220px;">
            <input class="form-control" type="search" id="q" name="q" value="<?= e($q) ?>" placeholder="Cari nama / kode FKTP...">
        </div>
        <div style="width:180px;">
            <select class="form-control" id="jenis" name="jenis" data-autosubmit>
                <option value="">Semua Jenis</option>
                <?php foreach (JENIS_FKTP_LIST as $j): ?>
                    <option value="<?= e($j) ?>" <?= $jenis === $j ? 'selected' : '' ?>><?= e($j) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div style="width:210px;">
            <select class="form-control" id="sort" name="sort" data-autosubmit>
                <option value="nama" <?= $sort === 'nama' ? 'selected' : '' ?>>Urutkan: Nama (A-Z)</option>
                <option value="skor_desc" <?= $sort === 'skor_desc' ? 'selected' : '' ?>>Skor Tertinggi (Patuh)</option>
                <option value="skor_asc" <?= $sort === 'skor_asc' ? 'selected' : '' ?>>Skor Terendah</option>
            </select>
        </div>
    </form>

    <div class="table-container">
        <table class="table-modern">
            <thead>
                <tr>
                    <th style="width:50px">NO</th>
                    <th>KODE FKTP</th>
                    <th>NAMA FKTP</th>
                    <th>JENIS</th>
                    <th>WILAYAH</th>
                    <th>BED</th>
                    <th>RUANGAN</th>
                    <th>SKOR KEPATUHAN</th>
                    <?php if (isAdminBpjs()): ?><th style="text-align:right">AKSI</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
            <?php if (!$daftar): ?>
                <tr><td colspan="<?= isAdminBpjs() ? '9' : '8' ?>" style="text-align:center; padding:40px; color:#64748b;">Tidak ada data FKTP yang cocok.</td></tr>
            <?php endif; ?>
            <?php $no = $offset + 1; foreach ($daftar as $f): 
                $hariInput = (int)$f['hari_input'];
                $skor = (int)min(100, round(($hariInput / $skorPembagi) * 100));
                if ($skor >= 80) {
                    $skorTier = 'high';
                    $skorLabel = 'Sangat Patuh';
                } elseif ($skor >= 50) {
                    $skorTier = 'mid';
                    $skorLabel = 'Cukup';
                } else {
                    $skorTier = 'low';
                    $skorLabel = 'Rendah';
                }
            ?>
                <tr>
                    <td><?= $no++ ?></td>
                    <td style="font-weight:600;"><?= e($f['kode_fktp']) ?></td>
                    <td>
                        <a href="javascript:void(0)" onclick="bukaModal(<?= $f['id'] ?>, '<?= e(addslashes($f['nama_fktp'])) ?>')" style="font-weight:700; color:#1e3a8a; text-decoration:none;">
                            <?= e($f['nama_fktp']) ?>
                        </a>
                    </td>
                    <td><?= e($f['jenis_fktp']) ?></td>
                    <td><?= e($f['wilayah']) ?></td>
                    <td style="font-weight:700;"><?= (int)$f['jml_bed'] ?></td>
                    <td><?= (int)$f['jml_ruangan'] ?></td>
                    <td>
                        <div class="skor-wrap">
                            <div class="skor-top">
                                <span class="skor-num"><?= $skor ?>/100</span>
                                <span class="skor-badge <?= $skorTier ?>"><?= $skorLabel ?></span>
                            </div>
                            <div class="skor-track">
                                <div class="skor-fill <?= $skorTier ?>" style="width: <?= $skor ?>%"></div>
                            </div>
                            <div class="skor-sub"><?= $hariInput ?> dari <?= $skorPembagi ?> hari input</div>
                        </div>
                    </td>
                    
                    <?php if (isAdminBpjs()): ?>
                    <td style="text-align:right;">
                        <div class="action-group">
                            <a class="btn-action btn-edit" href="?<?= e(http_build_query($queryAktif + ['page' => $page, 'edit' => $f['id']])) ?>">Edit</a>
                            <form method="post" action="data-fktp.php" style="margin:0;" data-confirm="Hapus FKTP &quot;<?= e($f['nama_fktp']) ?>&quot;?">
                                <?= csrfField() ?>
                                <input type="hidden" name="aksi" value="hapus">
                                <input type="hidden" name="id" value="<?= (int)$f['id'] ?>">
                                <button type="submit" class="btn-action btn-delete">Hapus</button>
                            </form>
                        </div>
                    </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <div style="display:flex; justify-content:space-between; align-items:center; margin-top:24px; font-size:13px; color:#64748b;">
        <span><strong><?= $total ?></strong> FKTP &middot; <?= array_sum(array_column($daftar, 'jml_bed')) ?> bed (di halaman ini)</span>
        <div><?php renderPagination($page, $totalPages, $queryAktif); ?></div>
    </div>
</div>

<!-- NATIVE HTML DIALOG -->
<dialog id="modalFktp">
    <div class="modal-header">
        <h3 id="modalTitle" style="margin:0; font-size:18px; color:#0f172a; font-weight:800;">Nama FKTP</h3>
    </div>
    <div class="modal-body" id="modalBody">
        <div style="text-align:center; padding: 20px; color:#64748b;">Memuat data...</div>
    </div>
    <div class="modal-footer">
        <button type="button" class="btn-modern btn-outline" onclick="document.getElementById('modalFktp').close()">Tutup</button>
    </div>
</dialog>

<script>
function bukaModal(id, nama) {
    const modal = document.getElementById('modalFktp');
    const title = document.getElementById('modalTitle');
    const body  = document.getElementById('modalBody');
    
    title.textContent = nama;
    body.innerHTML = '<div style="text-align:center; padding:20px; color:#64748b;">Memuat data...</div>';
    
    modal.showModal();

    fetch('data-fktp.php?ajax_detail=' + id)
        .then(res => res.text())
        .then(html => { 
            body.innerHTML = html; 
        })
        .catch(err => { 
            body.innerHTML = '<div style="color:#dc2626; text-align:center;">Gagal memuat data dari server.</div>'; 
        });
}

document.getElementById('modalFktp').addEventListener('click', function(e) {
    if (e.target === this) this.close();
});
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>