<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/xlsx.php';

// Admin BPJS & Verifikator BPJS: semua FKTP | Admin FKTP: hanya FKTP sendiri
requireRole(['admin_bpjs', 'verifikator_bpjs', 'admin_fktp']);
$pdo   = getConnection();
$today = date('Y-m-d');

/* ==================================================================
 * AUTO-MIGRASI TABEL & KOLOM PENDUKUNG
 * ================================================================== */
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS pasien_rawat_inap (
            id INT AUTO_INCREMENT PRIMARY KEY,
            fktp_id INT NOT NULL,
            ruangan_id INT NOT NULL,
            nomor_bed VARCHAR(30) NOT NULL,
            no_kartu_bpjs VARCHAR(30) DEFAULT NULL,
            nama_pasien VARCHAR(120) NOT NULL,
            nama_penyakit VARCHAR(200) NOT NULL,
            tanggal_masuk DATE NOT NULL,
            tanggal_keluar DATE DEFAULT NULL,
            status_rawat ENUM('dirawat', 'pulang', 'dirujuk') NOT NULL DEFAULT 'dirawat',
            keterangan TEXT DEFAULT NULL,
            created_by INT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_fktp_tgl (fktp_id, tanggal_masuk, tanggal_keluar),
            INDEX idx_ruangan (ruangan_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
} catch (Throwable $e) {
    error_log('PUSPITA auto-table pasien_rawat_inap: ' . $e->getMessage());
}

try {
    $cekCol = $pdo->query("SHOW COLUMNS FROM okupansi_harian LIKE 'klarifikasi_irisan'")->fetch();
    if (!$cekCol) {
        $pdo->exec("ALTER TABLE okupansi_harian ADD COLUMN klarifikasi_irisan TEXT DEFAULT NULL AFTER status");
    }
} catch (Throwable $e) {
    error_log('PUSPITA auto-col klarifikasi_irisan: ' . $e->getMessage());
}

/**
 * Sinkronisasi otomatis tabel okupansi_harian dari log pasien_rawat_inap
 */
function sinkronOkupansiDariPasien(PDO $pdo, int $ruanganId, int $kapasitasBed, string $tglMulai, string $tglSelesai): void
{
    $startTs = strtotime($tglMulai);
    $endTs   = strtotime($tglSelesai);
    if (!$startTs || !$endTs || $startTs > $endTs) return;

    if (($endTs - $startTs) > 90 * 86400) {
        $startTs = $endTs - (90 * 86400);
    }

    $stCount = $pdo->prepare("
        SELECT COUNT(*) FROM pasien_rawat_inap
        WHERE ruangan_id = ?
          AND tanggal_masuk <= ?
          AND (tanggal_keluar IS NULL OR tanggal_keluar >= ?)
    ");
    $stCek = $pdo->prepare("SELECT id FROM okupansi_harian WHERE ruangan_id = ? AND tanggal = ?");
    $stUpd = $pdo->prepare("UPDATE okupansi_harian SET jumlah_pasien = ?, irisan = ?, status = ? WHERE id = ?");
    $stIns = $pdo->prepare("INSERT INTO okupansi_harian (ruangan_id, tanggal, jumlah_pasien, irisan, status) VALUES (?, ?, ?, ?, ?)");

    for ($cur = $startTs; $cur <= $endTs; $cur += 86400) {
        $dStr = date('Y-m-d', $cur);
        $stCount->execute([$ruanganId, $dStr, $dStr]);
        $jml = (int)$stCount->fetchColumn();

        $hit = hitungOkupansi($jml, $kapasitasBed);
        $stCek->execute([$ruanganId, $dStr]);
        $adaId = $stCek->fetchColumn();
        if ($adaId) {
            $stUpd->execute([$jml, $hit['irisan'], $hit['status'], $adaId]);
        } else {
            $stIns->execute([$ruanganId, $dStr, $jml, $hit['irisan'], $hit['status']]);
        }
    }
}

/**
 * Normalisasi label nomor bed dari Excel (misal "1", "bed 1", "BED-01" -> "Bed 01")
 */
function normalisasiNomorBed(string $raw, int $kapasitas): string
{
    $s = trim($raw);
    if ($s === '') return '';
    if (stripos($s, 'extra') !== false || stripos($s, 'titipan') !== false) {
        return 'Extra Bed (Titipan)';
    }
    if (preg_match('/(\d+)/', $s, $m)) {
        $num = (int)$m[1];
        if ($num >= 1 && $num <= max(99, $kapasitas)) {
            return 'Bed ' . str_pad((string)$num, 2, '0', STR_PAD_LEFT);
        }
    }
    return $s;
}

const IMPORT_MAKS_BARIS = 5000;
const IMPORT_MAKS_UKURAN = 2097152; // 2 MB

$errors   = [];
$opsiFktp = getFktpOptions($pdo);
$opsiIds  = array_map('intval', array_column($opsiFktp, 'id'));

$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$src    = $isPost ? $_POST : $_GET;

if (isUserFktp()) {
    $fktpId = (int)($_SESSION['fktp_id'] ?? 0);
} else {
    $fktpId = inputInt($src, 'fktp_id', 0, 0, PHP_INT_MAX);
    if (!in_array($fktpId, $opsiIds, true)) {
        $fktpId = $opsiIds[0] ?? 0;
    }
}

$tanggal = (string)($src['tanggal'] ?? $today);
if (!tanggalValid($tanggal) || $tanggal > $today) {
    $tanggal = $today;
}

$fktp = null;
if ($fktpId > 0) {
    $st = $pdo->prepare('SELECT id, kode_fktp, nama_fktp, wilayah FROM fktp WHERE id = ?');
    $st->execute([$fktpId]);
    $fktp = $st->fetch() ?: null;
}

$ruangan = [];
if ($fktp) {
    $st = $pdo->prepare('SELECT id, nama_ruangan, kapasitas_bed FROM ruangan WHERE fktp_id = ? ORDER BY nama_ruangan');
    $st->execute([$fktp['id']]);
    foreach ($st->fetchAll() as $r) {
        $ruangan[(int)$r['id']] = $r;
    }
}

/* ==================================================================
 * UNDUH TEMPLATE EXCEL (REKAP ATAU RINCIAN PASIEN)
 * ================================================================== */
if (!$isPost && isset($_GET['template']) && $fktp) {
    $jenisTpl = (string)($_GET['jenis'] ?? 'rekap');
    $firstRuang = reset($ruangan);
    $nmRuangContoh = $firstRuang ? $firstRuang['nama_ruangan'] : 'Ruang Perawatan Umum';

    if ($jenisTpl === 'pasien') {
        $contohPasien = [
            [$nmRuangContoh, 'Bed 01', 'Ny. Siti Aminah', '0001234567890', 'Demam Berdarah Dengue (A91)', date('Y-m-d', strtotime('-2 days')), '', 'Dirawat reguler BPJS'],
            [$nmRuangContoh, 'Bed 02', 'Tn. Ahmad Fauzi', '0009876543210', 'Demam Tifoid (A01.0)', date('Y-m-d', strtotime('-3 days')), date('Y-m-d', strtotime('-1 day')), 'Pulang sembuh'],
        ];
        $petunjukPasien = [
            ['Petunjuk Pengisian Template Rincian Pasien Rawat Inap'],
            ['1. Isi sheet "Data Pasien": satu baris untuk satu episode rawat inap pasien.'],
            ['2. Nama Ruangan: harus sesuai dengan nama ruangan di menu Data Ruangan.'],
            ['3. Nomor Bed: tulis nomor kasur (contoh: Bed 01, Bed 02, atau angka 1, 2).'],
            ['4. Tanggal Masuk & Tanggal Keluar: format YYYY-MM-DD (2026-11-29) atau DD/MM/YYYY (29/11/2026).'],
            ['5. Tanggal Keluar dikosongkan jika pasien masih dirawat.'],
            ['6. Setelah diimpor, rekap jumlah pasien harian di Dashboard & Matriks Okupansi otomatis terhitung.'],
            ['FKTP: ' . $fktp['nama_fktp']],
        ];
        kirimTabel('template-pasien-rawat-inap-' . $fktp['kode_fktp'], [
            [
                'nama'  => 'Data Pasien',
                'lebar' => [26, 12, 24, 18, 30, 15, 15, 26],
                'baris' => array_merge([['Nama Ruangan', 'Nomor Bed', 'Nama Pasien', 'No Kartu BPJS', 'Diagnosa Penyakit', 'Tanggal Masuk', 'Tanggal Keluar', 'Keterangan']], $contohPasien),
                'gaya'  => [0 => 'kepala'],
            ],
            [
                'nama'  => 'Petunjuk',
                'lebar' => [110],
                'baris' => $petunjukPasien,
                'gaya'  => [0 => 'judul'],
            ],
        ]);
    } else {
        $contoh = [];
        $i = 0;
        foreach ($ruangan as $r) {
            if ($i++ >= 3) break;
            $contoh[] = [date('Y-m-d', strtotime('-1 day')), $r['nama_ruangan'], max(0, (int)$r['kapasitas_bed'] - 2)];
        }
        if (!$contoh) $contoh[] = [date('Y-m-d'), 'Nama Ruangan', 5];
        $petunjuk = [
            ['Petunjuk pengisian'],
            ['1. Isi sheet "Okupansi": satu baris untuk satu ruangan pada satu tanggal.'],
            ['2. Kolom Tanggal: YYYY-MM-DD (2026-10-25), DD/MM/YYYY (25/10/2026). Tidak boleh tanggal masa depan.'],
            ['3. Kolom Nama Ruangan: sama dengan nama ruangan di menu Data Ruangan.'],
            ['4. Kolom Jumlah Pasien: angka bulat 0-9999.'],
            ['FKTP: ' . $fktp['nama_fktp']],
        ];
        kirimTabel('template-okupansi-' . $fktp['kode_fktp'], [
            ['nama' => 'Okupansi', 'lebar' => [14, 34, 16],
             'baris' => array_merge([['Tanggal', 'Nama Ruangan', 'Jumlah Pasien']], $contoh), 'gaya' => [0 => 'kepala']],
            ['nama' => 'Petunjuk', 'lebar' => [110], 'baris' => $petunjuk, 'gaya' => [0 => 'judul']],
        ]);
    }
}

/* ==================================================================
 * AKSI CEPAT 1: PULANGKAN PASIEN (QUICK DISCHARGE)
 * ================================================================== */
if ($isPost && ($_POST['aksi'] ?? '') === 'pulangkan_pasien') {
    csrfVerify();
    if (!$fktp || !bolehAksesFktp((int)$fktp['id'])) {
        $errors[] = 'Anda tidak berhak mengubah data untuk FKTP ini.';
    } else {
        $pasienId    = inputInt($_POST, 'pasien_id', 0, 0, PHP_INT_MAX);
        $tglKeluar   = trim((string)($_POST['tanggal_keluar'] ?? $tanggal));
        $statusAkhir = (string)($_POST['status_rawat'] ?? 'pulang');
        $catatanPlg  = trim((string)($_POST['keterangan_pulang'] ?? ''));

        if (!in_array($statusAkhir, ['pulang', 'dirujuk'], true)) $statusAkhir = 'pulang';

        $stOld = $pdo->prepare("SELECT * FROM pasien_rawat_inap WHERE id = ? AND fktp_id = ?");
        $stOld->execute([$pasienId, $fktp['id']]);
        $rowP = $stOld->fetch(PDO::FETCH_ASSOC);

        if (!$rowP) {
            $errors[] = 'Data pasien tidak ditemukan.';
        } elseif (!tanggalValid($tglKeluar) || $tglKeluar < $rowP['tanggal_masuk'] || $tglKeluar > $today) {
            $errors[] = 'Tanggal keluar tidak valid (harus antara tanggal masuk dan hari ini).';
        } else {
            $pdo->beginTransaction();
            try {
                $ketBaru = $rowP['keterangan'];
                if ($catatanPlg !== '') {
                    $ketBaru = $ketBaru ? ($ketBaru . ' | ' . $catatanPlg) : $catatanPlg;
                }
                $pdo->prepare("UPDATE pasien_rawat_inap SET tanggal_keluar = ?, status_rawat = ?, keterangan = ? WHERE id = ? AND fktp_id = ?")
                    ->execute([$tglKeluar, $statusAkhir, $ketBaru, $pasienId, $fktp['id']]);

                $ridP = (int)$rowP['ruangan_id'];
                if (isset($ruangan[$ridP])) {
                    sinkronOkupansiDariPasien($pdo, $ridP, (int)$ruangan[$ridP]['kapasitas_bed'], $rowP['tanggal_masuk'], max($tanggal, $tglKeluar, $today));
                }
                $pdo->commit();
                setFlash('success', "Pasien \"{$rowP['nama_pasien']}\" berhasil dipulangkan/dirujuk (tgl {$tglKeluar}).");
                header('Location: input-okupansi.php?' . http_build_query(['fktp_id' => $fktpId, 'tanggal' => $tanggal]));
                exit;
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $errors[] = 'Gagal memproses kepulangan pasien.';
            }
        }
    }
}

/* ==================================================================
 * AKSI CEPAT 2: PINDAH BED / RUANGAN (BED TRANSFER)
 * ================================================================== */
if ($isPost && ($_POST['aksi'] ?? '') === 'pindah_bed') {
    csrfVerify();
    if (!$fktp || !bolehAksesFktp((int)$fktp['id'])) {
        $errors[] = 'Anda tidak berhak mengubah data untuk FKTP ini.';
    } else {
        $pasienId     = inputInt($_POST, 'pasien_id', 0, 0, PHP_INT_MAX);
        $ruanganBaru  = inputInt($_POST, 'ruangan_id_baru', 0, 0, PHP_INT_MAX);
        $nomorBedBaru = trim((string)($_POST['nomor_bed_baru'] ?? ''));
        $alasanPindah = trim((string)($_POST['alasan_pindah'] ?? ''));

        $stOld = $pdo->prepare("SELECT * FROM pasien_rawat_inap WHERE id = ? AND fktp_id = ?");
        $stOld->execute([$pasienId, $fktp['id']]);
        $rowP = $stOld->fetch(PDO::FETCH_ASSOC);

        if (!$rowP) {
            $errors[] = 'Data pasien tidak ditemukan.';
        } elseif (!isset($ruangan[$ruanganBaru]) || $nomorBedBaru === '') {
            $errors[] = 'Ruangan atau nomor bed tujuan tidak valid.';
        } else {
            $pdo->beginTransaction();
            try {
                $ridLama = (int)$rowP['ruangan_id'];
                $bedLama = $rowP['nomor_bed'];
                $nmRLama = $ruangan[$ridLama]['nama_ruangan'] ?? 'Ruang Lama';
                $nmRBaru = $ruangan[$ruanganBaru]['nama_ruangan'];

                $logTransfer = "Pindah dari {$nmRLama} ({$bedLama}) ke {$nmRBaru} ({$nomorBedBaru}) tgl {$tanggal}" . ($alasanPindah ? ": {$alasanPindah}" : '');
                $ketBaru = $rowP['keterangan'] ? ($rowP['keterangan'] . ' | ' . $logTransfer) : $logTransfer;

                $pdo->prepare("UPDATE pasien_rawat_inap SET ruangan_id = ?, nomor_bed = ?, keterangan = ? WHERE id = ? AND fktp_id = ?")
                    ->execute([$ruanganBaru, $nomorBedBaru, $ketBaru, $pasienId, $fktp['id']]);

                $syncEnd = max($tanggal, $rowP['tanggal_keluar'] ?: $today);
                if (isset($ruangan[$ridLama])) {
                    sinkronOkupansiDariPasien($pdo, $ridLama, (int)$ruangan[$ridLama]['kapasitas_bed'], $rowP['tanggal_masuk'], $syncEnd);
                }
                sinkronOkupansiDariPasien($pdo, $ruanganBaru, (int)$ruangan[$ruanganBaru]['kapasitas_bed'], $rowP['tanggal_masuk'], $syncEnd);

                $pdo->commit();
                setFlash('success', "Pasien \"{$rowP['nama_pasien']}\" dipindahkan ke {$nmRBaru} ({$nomorBedBaru}).");
                header('Location: input-okupansi.php?' . http_build_query(['fktp_id' => $fktpId, 'tanggal' => $tanggal]));
                exit;
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $errors[] = 'Gagal memindahkan bed pasien.';
            }
        }
    }
}

/* ==================================================================
 * SIMPAN KLARIFIKASI IRISAN
 * ================================================================== */
if ($isPost && ($_POST['aksi'] ?? '') === 'simpan_klarifikasi') {
    csrfVerify();
    if (!$fktp || !bolehAksesFktp((int)$fktp['id'])) {
        $errors[] = 'Anda tidak berhak mengubah data untuk FKTP ini.';
    } else {
        $klarifikasiMap = (isset($_POST['klarifikasi']) && is_array($_POST['klarifikasi'])) ? $_POST['klarifikasi'] : [];
        $stUpd = $pdo->prepare("UPDATE okupansi_harian SET klarifikasi_irisan = ? WHERE ruangan_id = ? AND tanggal = ?");
        $stIns = $pdo->prepare("INSERT INTO okupansi_harian (ruangan_id, tanggal, jumlah_pasien, irisan, status, klarifikasi_irisan) VALUES (?, ?, 0, 0, 'irisan', ?)");
        $stCek = $pdo->prepare("SELECT id FROM okupansi_harian WHERE ruangan_id = ? AND tanggal = ?");

        foreach ($klarifikasiMap as $rid => $teks) {
            $rid = (int)$rid;
            if (!isset($ruangan[$rid])) continue;
            $teksClean = trim((string)$teks);
            $valDb = $teksClean !== '' ? $teksClean : null;
            $stCek->execute([$rid, $tanggal]);
            if ($stCek->fetchColumn()) {
                $stUpd->execute([$valDb, $rid, $tanggal]);
            } elseif ($valDb !== null) {
                $stIns->execute([$rid, $tanggal, $valDb]);
            }
        }
        setFlash('success', 'Berita acara klarifikasi irisan berhasil disimpan.');
        header('Location: input-okupansi.php?' . http_build_query(['fktp_id' => $fktpId, 'tanggal' => $tanggal]));
        exit;
    }
}

/* ==================================================================
 * SIMPAN / EDIT DATA PASIEN LENGKAP (POP-UP MODAL)
 * ================================================================== */
if ($isPost && ($_POST['aksi'] ?? '') === 'simpan_pasien') {
    csrfVerify();
    if (!$fktp || !bolehAksesFktp((int)$fktp['id'])) {
        $errors[] = 'Anda tidak berhak menginput data untuk FKTP ini.';
    } else {
        $pasienId     = inputInt($_POST, 'pasien_id', 0, 0, PHP_INT_MAX);
        $ruanganId    = inputInt($_POST, 'ruangan_id', 0, 0, PHP_INT_MAX);
        $nomorBed     = trim((string)($_POST['nomor_bed'] ?? ''));
        $noKartu      = trim((string)($_POST['no_kartu_bpjs'] ?? ''));
        $namaPasien   = trim((string)($_POST['nama_pasien'] ?? ''));
        $namaPenyakit = trim((string)($_POST['nama_penyakit'] ?? ''));
        $tglMasuk     = trim((string)($_POST['tanggal_masuk'] ?? $tanggal));
        $tglKeluar    = trim((string)($_POST['tanggal_keluar'] ?? ''));
        $statusRawat  = (string)($_POST['status_rawat'] ?? 'dirawat');
        $keterangan   = trim((string)($_POST['keterangan'] ?? ''));

        if (!isset($ruangan[$ruanganId])) $errors[] = 'Ruangan rawat inap tidak valid.';
        if ($nomorBed === '') $errors[] = 'Nomor bed / tempat tidur wajib dipilih.';
        if ($namaPasien === '') $errors[] = 'Nama lengkap pasien wajib diisi.';
        if ($namaPenyakit === '') $errors[] = 'Diagnosa / nama penyakit wajib diisi.';
        if (!tanggalValid($tglMasuk) || $tglMasuk > $today) $errors[] = 'Tanggal masuk tidak valid atau melebihi hari ini.';

        if ($tglKeluar !== '') {
            if (!tanggalValid($tglKeluar)) $errors[] = 'Format tanggal keluar tidak valid.';
            elseif ($tglKeluar < $tglMasuk) $errors[] = 'Tanggal keluar tidak boleh lebih awal dari tanggal masuk.';
            if ($statusRawat === 'dirawat') $statusRawat = 'pulang';
        } else {
            $tglKeluar = null;
            if ($statusRawat !== 'dirawat') $tglKeluar = $tanggal;
        }

        if (!in_array($statusRawat, ['dirawat', 'pulang', 'dirujuk'], true)) $statusRawat = 'dirawat';

        if (!$errors) {
            $pdo->beginTransaction();
            try {
                $lamaRow = null;
                if ($pasienId > 0) {
                    $stOld = $pdo->prepare("SELECT * FROM pasien_rawat_inap WHERE id = ? AND fktp_id = ?");
                    $stOld->execute([$pasienId, $fktp['id']]);
                    $lamaRow = $stOld->fetch(PDO::FETCH_ASSOC);
                    if (!$lamaRow) throw new RuntimeException('Data pasien tidak ditemukan.');

                    $pdo->prepare("
                        UPDATE pasien_rawat_inap
                        SET ruangan_id = ?, nomor_bed = ?, no_kartu_bpjs = ?, nama_pasien = ?,
                            nama_penyakit = ?, tanggal_masuk = ?, tanggal_keluar = ?,
                            status_rawat = ?, keterangan = ?
                        WHERE id = ? AND fktp_id = ?
                    ")->execute([
                        $ruanganId, $nomorBed, $noKartu !== '' ? $noKartu : null, $namaPasien,
                        $namaPenyakit, $tglMasuk, $tglKeluar, $statusRawat,
                        $keterangan !== '' ? $keterangan : null, $pasienId, $fktp['id']
                    ]);
                } else {
                    $pdo->prepare("
                        INSERT INTO pasien_rawat_inap
                        (fktp_id, ruangan_id, nomor_bed, no_kartu_bpjs, nama_pasien, nama_penyakit, tanggal_masuk, tanggal_keluar, status_rawat, keterangan, created_by)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ")->execute([
                        $fktp['id'], $ruanganId, $nomorBed, $noKartu !== '' ? $noKartu : null,
                        $namaPasien, $namaPenyakit, $tglMasuk, $tglKeluar, $statusRawat,
                        $keterangan !== '' ? $keterangan : null, (int)($_SESSION['user_id'] ?? 0)
                    ]);
                }

                $syncStart = $tglMasuk;
                $syncEnd   = max($tanggal, $tglKeluar ?: $today);
                if ($lamaRow) {
                    $syncStart = min($syncStart, $lamaRow['tanggal_masuk']);
                    $syncEnd   = max($syncEnd, $lamaRow['tanggal_keluar'] ?: $today);
                    if ((int)$lamaRow['ruangan_id'] !== $ruanganId && isset($ruangan[(int)$lamaRow['ruangan_id']])) {
                        sinkronOkupansiDariPasien($pdo, (int)$lamaRow['ruangan_id'], (int)$ruangan[(int)$lamaRow['ruangan_id']]['kapasitas_bed'], $syncStart, $syncEnd);
                    }
                }
                sinkronOkupansiDariPasien($pdo, $ruanganId, (int)$ruangan[$ruanganId]['kapasitas_bed'], $syncStart, $syncEnd);

                $pdo->commit();
                setFlash('success', "Data pasien \"{$namaPasien}\" ({$nomorBed}) berhasil disimpan.");
                header('Location: input-okupansi.php?' . http_build_query(['fktp_id' => $fktpId, 'tanggal' => $tanggal]));
                exit;
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $errors[] = 'Gagal menyimpan data pasien: ' . $ex->getMessage();
            }
        }
    }
}

/* ==================================================================
 * HAPUS DATA PASIEN RAWAT INAP
 * ================================================================== */
if ($isPost && ($_POST['aksi'] ?? '') === 'hapus_pasien') {
    csrfVerify();
    if ($fktp && bolehAksesFktp((int)$fktp['id'])) {
        $pasienId = inputInt($_POST, 'pasien_id', 0, 0, PHP_INT_MAX);
        $stOld = $pdo->prepare("SELECT * FROM pasien_rawat_inap WHERE id = ? AND fktp_id = ?");
        $stOld->execute([$pasienId, $fktp['id']]);
        $rowDel = $stOld->fetch(PDO::FETCH_ASSOC);

        if ($rowDel) {
            $pdo->beginTransaction();
            try {
                $pdo->prepare("DELETE FROM pasien_rawat_inap WHERE id = ? AND fktp_id = ?")->execute([$pasienId, $fktp['id']]);
                $ridDel = (int)$rowDel['ruangan_id'];
                if (isset($ruangan[$ridDel])) {
                    sinkronOkupansiDariPasien($pdo, $ridDel, (int)$ruangan[$ridDel]['kapasitas_bed'], $rowDel['tanggal_masuk'], max($tanggal, $rowDel['tanggal_keluar'] ?: $today));
                }
                $pdo->commit();
                setFlash('success', "Data pasien \"{$rowDel['nama_pasien']}\" dihapus.");
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $errors[] = 'Gagal menghapus data pasien.';
            }
        }
        header('Location: input-okupansi.php?' . http_build_query(['fktp_id' => $fktpId, 'tanggal' => $tanggal]));
        exit;
    }
}

/* ==================================================================
 * SIMPAN GRID MANUAL (semua ruangan pada satu tanggal)
 * ================================================================== */
if ($isPost && ($_POST['aksi'] ?? '') === 'simpan_grid') {
    csrfVerify();
    if ($fktp && bolehAksesFktp((int)$fktp['id'])) {
        $input = (isset($_POST['pasien']) && is_array($_POST['pasien'])) ? $_POST['pasien'] : [];
        $simpan = [];
        foreach ($input as $rid => $nilai) {
            $rid = (int)$rid;
            $nilai = trim((string)$nilai);
            if (!isset($ruangan[$rid]) || $nilai === '') continue;
            if (!preg_match('/^\d{1,4}$/', $nilai)) {
                $errors[] = 'Jumlah pasien harus berupa angka bulat 0-9999.';
                continue;
            }
            $simpan[$rid] = (int)$nilai;
        }
        if (!$errors && $simpan) {
            $pdo->beginTransaction();
            try {
                $cek = $pdo->prepare('SELECT id FROM okupansi_harian WHERE ruangan_id = ? AND tanggal = ?');
                $upd = $pdo->prepare('UPDATE okupansi_harian SET jumlah_pasien = ?, irisan = ?, status = ? WHERE id = ?');
                $ins = $pdo->prepare('INSERT INTO okupansi_harian (ruangan_id, tanggal, jumlah_pasien, irisan, status) VALUES (?, ?, ?, ?, ?)');
                foreach ($simpan as $rid => $jml) {
                    $hit = hitungOkupansi($jml, (int)$ruangan[$rid]['kapasitas_bed']);
                    $cek->execute([$rid, $tanggal]);
                    $ada = $cek->fetchColumn();
                    if ($ada) $upd->execute([$jml, $hit['irisan'], $hit['status'], $ada]);
                    else      $ins->execute([$rid, $tanggal, $jml, $hit['irisan'], $hit['status']]);
                }
                $pdo->commit();
                setFlash('success', count($simpan) . ' ruangan tersimpan.');
                header('Location: input-okupansi.php?' . http_build_query(['fktp_id' => $fktpId, 'tanggal' => $tanggal]));
                exit;
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $errors[] = 'Terjadi kesalahan saat menyimpan rekap.';
            }
        }
    }
}

/* ==================================================================
 * PRATINJAU & SIMPAN IMPORT EXCEL (MENDUKUNG MODE REKAP & MODE PASIEN)
 * ================================================================== */
$pratinjau = null;
$pratinjauPasien = null;

if ($isPost && ($_POST['aksi'] ?? '') === 'pratinjau_import') {
    csrfVerify();
    unset($_SESSION['import_okupansi'], $_SESSION['import_pasien_rawat']);
    $modeImpor = (string)($_POST['mode_impor'] ?? 'rekap');
    $f = $_FILES['file_data'] ?? null;

    if (!$fktp || !bolehAksesFktp((int)$fktp['id'])) {
        $errors[] = 'Anda tidak berhak menginput data untuk FKTP ini.';
    } elseif (!$ruangan) {
        $errors[] = 'FKTP ini belum memiliki ruangan.';
    } elseif (!$f || $f['error'] !== UPLOAD_ERR_OK) {
        $errors[] = pesanGalatUnggah($f ? (int)$f['error'] : UPLOAD_ERR_NO_FILE);
    } elseif ($f['size'] > IMPORT_MAKS_UKURAN) {
        $errors[] = 'Ukuran file melebihi 2 MB.';
    } else {
        $ext = strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION));
        $baris = [];
        try {
            if ($ext === 'xlsx') {
                $awalFile = (string)file_get_contents($f['tmp_name'], false, null, 0, 2);
                $baris = ($awalFile === 'PK') ? xlsxBaca($f['tmp_name']) : bacaCsvUnggahan($f['tmp_name']);
            } elseif ($ext === 'csv' || $ext === 'txt') {
                $baris = bacaCsvUnggahan($f['tmp_name']);
            } else {
                $errors[] = 'Format file tidak didukung. Gunakan .xlsx atau .csv.';
            }
        } catch (Throwable $ex) {
            $errors[] = $ex->getMessage();
        }

        if (!$errors && !$baris) {
            $errors[] = 'File tidak berisi data.';
        } elseif (!$errors && $modeImpor === 'pasien') {
            /* ---------- PARSER MODE RINCIAN PASIEN PER BED ---------- */
            $tampilP = [];
            $validP  = [];
            $nValid = $nGalat = 0;

            foreach ($baris as $no => $b) {
                $c0 = trim((string)($b[0] ?? ''));
                $c1 = trim((string)($b[1] ?? ''));
                $c2 = trim((string)($b[2] ?? ''));
                $c3 = trim((string)($b[3] ?? ''));
                $c4 = trim((string)($b[4] ?? ''));
                $c5 = trim((string)($b[5] ?? ''));
                $c6 = trim((string)($b[6] ?? ''));
                $c7 = trim((string)($b[7] ?? ''));

                // Lewati baris header atau baris kosong total
                if ($c0 === '' && $c2 === '') continue;
                if ($no === 1 && (stripos($c0, 'ruang') !== false || stripos($c2, 'pasien') !== false)) {
                    continue;
                }

                [$rid, $saran] = cocokkanRuangan($c0, $ruangan);
                $tglMsk = parseTanggalFleksibel($c5);
                $tglKlr = $c6 !== '' ? parseTanggalFleksibel($c6) : null;

                $pesan = '';
                if ($rid === null) {
                    $pesan = 'Ruangan "' . $c0 . '" tidak ditemukan';
                } elseif ($c1 === '') {
                    $pesan = 'Nomor bed kosong';
                } elseif ($c2 === '') {
                    $pesan = 'Nama pasien kosong';
                } elseif ($c4 === '') {
                    $pesan = 'Diagnosa penyakit kosong';
                } elseif ($tglMsk === null) {
                    $pesan = 'Format tanggal masuk tidak valid';
                } elseif ($tglMsk > $today) {
                    $pesan = 'Tanggal masuk di masa depan';
                } elseif ($c6 !== '' && $tglKlr === null) {
                    $pesan = 'Format tanggal keluar tidak valid';
                } elseif ($tglKlr !== null && $tglKlr < $tglMsk) {
                    $pesan = 'Tanggal keluar lebih awal dari masuk';
                }

                if ($pesan !== '') {
                    $nGalat++;
                    $tampilP[] = [
                        'no' => $no, 'ruang' => $c0, 'bed' => $c1, 'nama' => $c2,
                        'bpjs' => $c3, 'penyakit' => $c4, 'masuk' => $c5, 'keluar' => $c6,
                        'valid' => false, 'pesan' => $pesan
                    ];
                    continue;
                }

                $kap = (int)$ruangan[$rid]['kapasitas_bed'];
                $bedNorm = normalisasiNomorBed($c1, $kap);
                $statusRwt = $tglKlr !== null ? 'pulang' : 'dirawat';

                $nValid++;
                $validP[] = [
                    'ruangan_id'     => $rid,
                    'nomor_bed'      => $bedNorm,
                    'nama_pasien'    => $c2,
                    'no_kartu_bpjs'  => $c3 !== '' ? $c3 : null,
                    'nama_penyakit'  => $c4,
                    'tanggal_masuk'  => $tglMsk,
                    'tanggal_keluar' => $tglKlr,
                    'status_rawat'   => $statusRwt,
                    'keterangan'     => $c7 !== '' ? $c7 : null,
                ];
                $tampilP[] = [
                    'no' => $no, 'ruang' => $ruangan[$rid]['nama_ruangan'], 'bed' => $bedNorm,
                    'nama' => $c2, 'bpjs' => $c3 ?: '-', 'penyakit' => $c4,
                    'masuk' => $tglMsk, 'keluar' => $tglKlr ?: 'Masih Dirawat',
                    'valid' => true, 'pesan' => 'Siap disimpan'
                ];
            }

            if (!$tampilP) {
                $errors[] = 'Tidak ditemukan baris data pasien di dalam file.';
            } else {
                $token = bin2hex(random_bytes(16));
                $_SESSION['import_pasien_rawat'] = [
                    'token'   => $token,
                    'fktp_id' => (int)$fktp['id'],
                    'rows'    => $validP,
                    'waktu'   => time(),
                ];
                $pratinjauPasien = [
                    'token'  => $token,
                    'nama'   => (string)$f['name'],
                    'tampil' => $tampilP,
                    'nValid' => $nValid,
                    'nGalat' => $nGalat,
                ];
            }
        } elseif (!$errors) {
            /* ---------- PARSER MODE REKAP HARIAN (LAMA) ---------- */
            $kol = petaKolomImpor(array_slice($baris, 0, 15, true));
            $mulai = null; $urut = 0;
            foreach ($baris as $no => $b) {
                if (++$urut > 15) break;
                if (parseTanggalFleksibel((string)($b[$kol[0]] ?? '')) !== null) { $mulai = $no; break; }
            }
            if ($mulai === null) {
                $errors[] = 'Tidak ada tanggal yang dikenali pada kolom Tanggal di 15 baris pertama.';
            } else {
                $dataBaris = [];
                foreach ($baris as $no => $b) {
                    if ($no >= $mulai) $dataBaris[$no] = $b;
                }
                $sudahAda = [];
                $st = $pdo->prepare('SELECT o.ruangan_id, o.tanggal FROM okupansi_harian o JOIN ruangan r ON r.id = o.ruangan_id WHERE r.fktp_id = ?');
                $st->execute([$fktp['id']]);
                foreach ($st->fetchAll() as $row) $sudahAda[$row['ruangan_id'] . '|' . $row['tanggal']] = true;

                $tampil = []; $valid = [];
                $nBaru = $nUbah = $nIrisan = $nGalat = 0;
                foreach ($dataBaris as $no => $b) {
                    $tglR = (string)($b[$kol[0]] ?? '');
                    $nmR  = (string)($b[$kol[1]] ?? '');
                    $jmlR = (string)($b[$kol[2]] ?? '');
                    $tgl  = parseTanggalFleksibel($tglR);
                    [$rid, $saran] = cocokkanRuangan($nmR, $ruangan);
                    $jml  = parseJumlahPasien($jmlR);
                    $pesan = '';
                    if ($tgl === null) $pesan = 'Format tanggal tidak dikenali';
                    elseif ($tgl > $today) $pesan = 'Tanggal di masa depan';
                    elseif ($rid === null) $pesan = 'Ruangan tidak ditemukan';
                    elseif ($jml === null) $pesan = 'Jumlah pasien harus 0-9999';

                    if ($pesan !== '') {
                        $nGalat++;
                        $tampil[] = ['no' => $no, 'tgl' => ($tgl ?? $tglR), 'ruang' => $nmR, 'pasien' => $jmlR, 'kap' => null, 'status' => 'galat', 'pesan' => $pesan];
                        continue;
                    }
                    $kap = (int)$ruangan[$rid]['kapasitas_bed'];
                    $hit = hitungOkupansi($jml, $kap);
                    $kunci = $rid . '|' . $tgl;
                    $mode = isset($sudahAda[$kunci]) ? 'ubah' : 'baru';
                    if (!isset($valid[$kunci])) {
                        if ($mode === 'baru') $nBaru++; else $nUbah++;
                        if ($hit['status'] === 'irisan') $nIrisan++;
                    }
                    $valid[$kunci] = ['rid' => $rid, 'tgl' => $tgl, 'jml' => $jml, 'irisan' => $hit['irisan'], 'status' => $hit['status'], 'mode' => $mode];
                    $tampil[] = ['no' => $no, 'tgl' => $tgl, 'ruang' => $ruangan[$rid]['nama_ruangan'], 'pasien' => $jml, 'kap' => $kap,
                                 'status' => $hit['status'], 'irisan' => $hit['irisan'], 'pesan' => $mode === 'ubah' ? 'Memperbarui data lama' : 'Data baru'];
                }
                $token = bin2hex(random_bytes(16));
                $_SESSION['import_okupansi'] = ['token' => $token, 'fktp_id' => (int)$fktp['id'], 'rows' => array_values($valid), 'waktu' => time()];
                $pratinjau = ['token' => $token, 'tampil' => $tampil, 'nBaru' => $nBaru, 'nUbah' => $nUbah, 'nIrisan' => $nIrisan, 'nGalat' => $nGalat,
                              'nama' => (string)$f['name'], 'total' => count($valid)];
            }
        }
    }
}

/* ==================================================================
 * SIMPAN HASIL PRATINJAU IMPOR PASIEN PER BED
 * ================================================================== */
if ($isPost && ($_POST['aksi'] ?? '') === 'simpan_import_pasien') {
    csrfVerify();
    $stg = $_SESSION['import_pasien_rawat'] ?? null;
    if (!$stg || !hash_equals((string)$stg['token'], (string)($_POST['token'] ?? ''))) {
        $errors[] = 'Sesi pratinjau impor pasien sudah berakhir.';
    } elseif (!$fktp || (int)$stg['fktp_id'] !== (int)$fktp['id']) {
        $errors[] = 'FKTP tidak sesuai.';
    } else {
        $pdo->beginTransaction();
        try {
            $stIns = $pdo->prepare("
                INSERT INTO pasien_rawat_inap
                (fktp_id, ruangan_id, nomor_bed, no_kartu_bpjs, nama_pasien, nama_penyakit, tanggal_masuk, tanggal_keluar, status_rawat, keterangan, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $syncRanges = []; // [rid] => ['min' => ..., 'max' => ...]
            $nSaved = 0;

            foreach ($stg['rows'] as $row) {
                $rid = (int)$row['ruangan_id'];
                if (!isset($ruangan[$rid])) continue;

                $stIns->execute([
                    $fktp['id'], $rid, $row['nomor_bed'], $row['no_kartu_bpjs'],
                    $row['nama_pasien'], $row['nama_penyakit'], $row['tanggal_masuk'],
                    $row['tanggal_keluar'], $row['status_rawat'], $row['keterangan'],
                    (int)($_SESSION['user_id'] ?? 0)
                ]);
                $nSaved++;

                $endRow = max($tanggal, $row['tanggal_keluar'] ?: $today);
                if (!isset($syncRanges[$rid])) {
                    $syncRanges[$rid] = ['min' => $row['tanggal_masuk'], 'max' => $endRow];
                } else {
                    if ($row['tanggal_masuk'] < $syncRanges[$rid]['min']) $syncRanges[$rid]['min'] = $row['tanggal_masuk'];
                    if ($endRow > $syncRanges[$rid]['max']) $syncRanges[$rid]['max'] = $endRow;
                }
            }

            foreach ($syncRanges as $rid => $rng) {
                sinkronOkupansiDariPasien($pdo, $rid, (int)$ruangan[$rid]['kapasitas_bed'], $rng['min'], $rng['max']);
            }

            $pdo->commit();
            unset($_SESSION['import_pasien_rawat']);
            logAktivitas($pdo, (int)$_SESSION['user_id'], 'Import rincian pasien (Excel/CSV)', 'pasien_rawat_inap', "{$fktp['nama_fktp']} | {$nSaved} pasien");
            setFlash('success', "{$nSaved} data pasien rawat inap berhasil diimpor dan rekap harian otomatis disinkronkan.");
            header('Location: input-okupansi.php?' . http_build_query(['fktp_id' => $fktpId, 'tanggal' => $tanggal]));
            exit;
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $errors[] = 'Gagal menyimpan impor pasien: ' . $ex->getMessage();
        }
    }
}

/* ==================================================================
 * SIMPAN HASIL PRATINJAU REKAP HARIAN
 * ================================================================== */
if ($isPost && ($_POST['aksi'] ?? '') === 'simpan_import') {
    csrfVerify();
    $stg = $_SESSION['import_okupansi'] ?? null;
    if ($stg && hash_equals((string)$stg['token'], (string)($_POST['token'] ?? ''))) {
        $pdo->beginTransaction();
        try {
            $cek = $pdo->prepare('SELECT id FROM okupansi_harian WHERE ruangan_id = ? AND tanggal = ?');
            $upd = $pdo->prepare('UPDATE okupansi_harian SET jumlah_pasien = ?, irisan = ?, status = ? WHERE id = ?');
            $ins = $pdo->prepare('INSERT INTO okupansi_harian (ruangan_id, tanggal, jumlah_pasien, irisan, status) VALUES (?, ?, ?, ?, ?)');
            $n = 0; $nIris = 0;
            foreach ($stg['rows'] as $b) {
                if (!isset($ruangan[$b['rid']])) continue;
                $hit = hitungOkupansi((int)$b['jml'], (int)$ruangan[$b['rid']]['kapasitas_bed']);
                $cek->execute([$b['rid'], $b['tgl']]);
                $ada = $cek->fetchColumn();
                if ($ada) $upd->execute([(int)$b['jml'], $hit['irisan'], $hit['status'], $ada]);
                else      $ins->execute([$b['rid'], $b['tgl'], (int)$b['jml'], $hit['irisan'], $hit['status']]);
                $n++;
                if ($hit['status'] === 'irisan') $nIris++;
            }
            $pdo->commit();
            unset($_SESSION['import_okupansi']);
            setFlash('success', "{$n} baris okupansi berhasil disimpan ({$nIris} berstatus irisan).");
            header('Location: input-okupansi.php?' . http_build_query(['fktp_id' => $fktpId, 'tanggal' => $tanggal]));
            exit;
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $errors[] = 'Gagal menyimpan data impor.';
        }
    }
}

if ($isPost && ($_POST['aksi'] ?? '') === 'batal_import') {
    csrfVerify();
    unset($_SESSION['import_okupansi'], $_SESSION['import_pasien_rawat']);
    header('Location: input-okupansi.php?' . http_build_query(['fktp_id' => $fktpId, 'tanggal' => $tanggal]));
    exit;
}

/* ==================================================================
 * AMBIL DATA PASIEN AKTIF & DETEKSI IRISAN PADA TANGGAL DIPILIH
 * ================================================================== */
$tersimpan = [];
$daftarPasienAktif = [];
$bedTerisiMap = [];
$adaIrisanHariIni = false;

if ($fktp && $ruangan) {
    $st = $pdo->prepare('SELECT o.ruangan_id, o.jumlah_pasien, o.status, o.irisan, o.klarifikasi_irisan FROM okupansi_harian o JOIN ruangan r ON r.id = o.ruangan_id WHERE r.fktp_id = ? AND o.tanggal = ?');
    $st->execute([$fktp['id'], $tanggal]);
    foreach ($st->fetchAll() as $row) {
        $rid = (int)$row['ruangan_id'];
        $tersimpan[$rid] = $row;
        if ($row['status'] === 'irisan') $adaIrisanHariIni = true;
    }

    $stPas = $pdo->prepare("
        SELECT p.*, r.nama_ruangan, r.kapasitas_bed
        FROM pasien_rawat_inap p
        JOIN ruangan r ON r.id = p.ruangan_id
        WHERE p.fktp_id = ?
          AND p.tanggal_masuk <= ?
          AND (p.tanggal_keluar IS NULL OR p.tanggal_keluar >= ?)
        ORDER BY r.nama_ruangan ASC, p.nomor_bed ASC, p.tanggal_masuk ASC
    ");
    $stPas->execute([$fktp['id'], $tanggal, $tanggal]);
    $daftarPasienAktif = $stPas->fetchAll(PDO::FETCH_ASSOC);

    foreach ($daftarPasienAktif as $pRow) {
        $ridKey = (int)$pRow['ruangan_id'];
        $bedKey = (string)$pRow['nomor_bed'];
        $bedTerisiMap[$ridKey][$bedKey] = ($bedTerisiMap[$ridKey][$bedKey] ?? 0) + 1;
        if ($bedTerisiMap[$ridKey][$bedKey] > 1 || $bedKey === 'Extra Bed (Titipan)') {
            $adaIrisanHariIni = true;
        }
    }
}
$totBed = array_sum(array_map(function ($r) { return (int)$r['kapasitas_bed']; }, $ruangan));

$pageTitle = 'Input Okupansi Harian';
include __DIR__ . '/includes/header.php';
?>

<style>
    .page-wrap { width: 100%; max-width: 100%; margin: 0 auto; padding-bottom: 40px; }
    .filter-card {
        background: #ffffff; border: 1px solid #cbd5e1; border-radius: 12px;
        padding: 20px 28px; margin-bottom: 24px; display: flex; flex-wrap: wrap;
        align-items: flex-end; justify-content: space-between; gap: 20px;
        box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05);
    }
    .filter-left { display: flex; flex-wrap: wrap; gap: 20px; flex: 1; }
    .filter-group { display: flex; flex-direction: column; gap: 8px; flex: 1; min-width: 220px; }
    .filter-label { font-size: 12px; font-weight: 800; color: #475569; text-transform: uppercase; letter-spacing: 0.5px; }
    .filter-control {
        padding: 11px 14px; border-radius: 8px; border: 1px solid #94a3b8; background: #f8fafc;
        font-size: 14.5px; font-weight: 600; color: #0f172a; outline: none; width: 100%;
    }
    .static-val {
        padding: 11px 14px; border-radius: 8px; border: 1px solid #e2e8f0; background: #f1f5f9;
        font-size: 14.5px; font-weight: 700; color: #1e293b;
    }

    .mod-card {
        background: #ffffff; border: 1px solid #cbd5e1; border-radius: 12px;
        box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05); margin-bottom: 24px; overflow: hidden;
    }
    .mod-card-header {
        padding: 18px 28px; background: linear-gradient(135deg, #1e293b 0%, #334155 100%);
        display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px;
    }
    .mod-card-header.irisan-head { background: linear-gradient(135deg, #7f1d1d 0%, #991b1b 100%); }
    .mod-card-title { font-size: 18px; font-weight: 800; color: #ffffff; margin: 0; }
    .mod-card-sub { font-size: 13px; color: #cbd5e1; font-weight: 500; margin-top: 3px; }
    .header-badge {
        background: rgba(255,255,255,0.15); border: 1px solid rgba(255,255,255,0.25);
        padding: 7px 14px; border-radius: 8px; font-size: 13px; font-weight: 700; color: #ffffff;
    }

    .mod-table { width: 100%; border-collapse: collapse; text-align: left; }
    .mod-table th {
        padding: 14px 20px; font-size: 12px; font-weight: 800; color: #475569; text-transform: uppercase;
        border-bottom: 2px solid #cbd5e1; background: #f1f5f9; white-space: nowrap;
    }
    .mod-table td { padding: 14px 20px; font-size: 14px; color: #334155; border-bottom: 1px solid #e2e8f0; vertical-align: middle; }
    .mod-table tr:hover { background: #f8fafc; }

    .input-pasien {
        width: 100%; max-width: 120px; padding: 10px 14px; border-radius: 8px;
        border: 2px solid #cbd5e1; font-size: 15px; font-weight: 800; color: #0f172a;
        text-align: right; background: #ffffff;
    }

    .status-badge {
        display: inline-flex; align-items: center; padding: 5px 11px; border-radius: 20px;
        font-size: 11px; font-weight: 800; text-transform: uppercase;
    }
    .status-normal { background: #d1fae5; color: #065f46; border: 1px solid #a7f3d0; }
    .status-irisan { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }
    .status-info   { background: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd; }

    .bed-pill {
        display: inline-block; padding: 4px 10px; border-radius: 6px;
        background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe;
        font-weight: 800; font-size: 12px; font-family: monospace;
    }
    .bed-pill.conflict { background: #fef2f2; color: #dc2626; border-color: #fecaca; }

    .btn-action-modern {
        display: inline-flex; align-items: center; justify-content: center; gap: 8px;
        padding: 11px 20px; border-radius: 8px; font-size: 14px; font-weight: 700;
        cursor: pointer; transition: all 0.2s; border: none; text-decoration: none;
    }
    .btn-primary-modern { background: #0f172a; color: #ffffff; }
    .btn-blue-modern { background: #0284c7; color: #ffffff; }
    .btn-outline-modern { background: #ffffff; color: #1e293b; border: 1.5px solid #cbd5e1; }

    .btn-mini {
        padding: 6px 10px; border-radius: 6px; font-size: 11.5px; font-weight: 700;
        cursor: pointer; border: 1px solid #cbd5e1; background: #fff; color: #1e293b;
        transition: all 0.15s; white-space: nowrap;
    }
    .btn-mini:hover { background: #f1f5f9; }
    .btn-mini.success { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
    .btn-mini.amber { background: #fffbeb; color: #b45309; border-color: #fde68a; }
    .btn-mini.danger { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }

    /* MODAL POP-UP */
    dialog.puspita-dialog {
        border: none; border-radius: 16px; padding: 0; max-width: 660px; width: 94%;
        box-shadow: 0 25px 50px -12px rgba(0,0,0,0.45); background: #ffffff;
        color: #0f172a; margin: auto;
    }
    dialog.puspita-dialog::backdrop { background: rgba(15, 23, 42, 0.65); backdrop-filter: blur(4px); }
    .mp-head {
        padding: 18px 24px; background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
        color: #fff; display: flex; justify-content: space-between; align-items: center;
    }
    .mp-body { padding: 22px 24px; display: flex; flex-direction: column; gap: 15px; }
    .mp-grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; }
    @media (max-width: 640px) { .mp-grid-2 { grid-template-columns: 1fr; } }

    .mp-field label {
        display: block; font-size: 11.5px; font-weight: 800; text-transform: uppercase;
        color: #475569; margin-bottom: 6px;
    }
    .mp-input {
        width: 100%; padding: 10px 12px; border-radius: 8px; border: 1.5px solid #cbd5e1;
        background: #f8fafc; color: #0f172a; font-size: 14px; font-weight: 600;
        font-family: inherit; box-sizing: border-box;
    }
    .mp-input:focus { outline: none; border-color: #0284c7; background: #ffffff; }
    .mp-foot {
        padding: 14px 24px; border-top: 1px solid #e2e8f0; background: #f8fafc;
        display: flex; justify-content: space-between; align-items: center; gap: 12px;
    }
    .bed-warning-box {
        background: #fef2f2; border: 1px solid #fecaca; border-left: 4px solid #dc2626;
        color: #991b1b; padding: 10px 14px; border-radius: 8px; font-size: 12.5px; font-weight: 600;
        display: none;
    }

    .dropzone-modern {
        border: 2px dashed #94a3b8; border-radius: 12px; padding: 32px 20px; text-align: center;
        background: #f0f9ff; cursor: pointer; margin: 20px 28px;
        display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 8px;
    }
    .dropzone-modern input[type="file"] { display: none; }
    .alert-danger { padding: 18px 22px; border-radius: 8px; margin-bottom: 24px; background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; }
</style>

<div class="page-wrap">

    <?php if ($errors): ?>
        <div class="alert-danger">
            <strong style="display:block; margin-bottom:6px; font-size:15px;">Terdapat masalah:</strong>
            <?php foreach ($errors as $err): ?>
                <div style="font-size:14px; margin-top:4px;">&bull; <?= e($err) ?></div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <!-- ===== PEMILIH FKTP & TANGGAL ===== -->
    <div class="filter-card">
        <form method="get" class="filter-left" id="formPilih">
            <?php if (isUserBpjs()): ?>
            <div class="filter-group">
                <label class="filter-label" for="fktp_id">Pilih FKTP</label>
                <select class="filter-control" id="fktp_id" name="fktp_id" data-autosubmit>
                    <?php foreach ($opsiFktp as $o): ?>
                        <option value="<?= (int)$o['id'] ?>" <?= $fktpId === (int)$o['id'] ? 'selected' : '' ?>><?= e($o['nama_fktp']) ?> &mdash; <?= e($o['wilayah']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php else: ?>
            <div class="filter-group">
                <span class="filter-label">Unit FKTP</span>
                <div class="static-val"><?= e($fktp['nama_fktp'] ?? '—') ?></div>
            </div>
            <?php endif; ?>
            
            <div class="filter-group" style="flex: 0 0 220px;">
                <label class="filter-label" for="tanggal">Tanggal Pemantauan</label>
                <input class="filter-control" type="date" id="tanggal" name="tanggal" value="<?= e($tanggal) ?>" max="<?= e($today) ?>" data-autosubmit>
            </div>
        </form>

        <?php if ($fktp && $ruangan): ?>
        <div>
            <button type="button" class="btn-action-modern btn-blue-modern" onclick="bukaModalTambahPasien()">
                + Input Data Pasien Rawat Inap
            </button>
        </div>
        <?php endif; ?>
    </div>

    <?php if (!$fktp || !$ruangan): ?>
        <div style="background:#fffbeb; color:#b45309; padding:24px; border-radius:12px; border:1px solid #fde68a; font-weight:600;">Pastikan FKTP dan Data Ruangan sudah tersedia.</div>
    <?php else: ?>

    <!-- ==================================================================
         PRATINJAU IMPOR PASIEN PER BED (JIKA BARU DIUNGGAH)
         ================================================================== -->
    <?php if ($pratinjauPasien): ?>
    <section class="mod-card" style="border-color: #0284c7;">
        <div class="mod-card-header" style="background: linear-gradient(135deg, #0369a1 0%, #0284c7 100%);">
            <div>
                <h3 class="mod-card-title">Pratinjau Impor Rincian Pasien Rawat Inap</h3>
                <div class="mod-card-sub"><?= e($pratinjauPasien['nama']) ?> &middot; <?= (int)$pratinjauPasien['nValid'] ?> baris valid, <?= (int)$pratinjauPasien['nGalat'] ?> bermasalah</div>
            </div>
            <span class="header-badge"><?= (int)$pratinjauPasien['nValid'] ?> Pasien Siap Disimpan</span>
        </div>
        <div style="max-height: 360px; overflow: auto;">
            <table class="mod-table">
                <thead>
                    <tr>
                        <th>Baris</th>
                        <th>Ruangan</th>
                        <th>No. Bed</th>
                        <th>Nama Pasien</th>
                        <th>No. BPJS</th>
                        <th>Diagnosa</th>
                        <th>Tgl Masuk</th>
                        <th>Tgl Keluar</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pratinjauPasien['tampil'] as $tp): ?>
                    <tr style="<?= !$tp['valid'] ? 'background:#fef2f2;' : '' ?>">
                        <td><?= (int)$tp['no'] ?></td>
                        <td style="font-weight:700;"><?= e($tp['ruang']) ?></td>
                        <td><span class="bed-pill"><?= e($tp['bed']) ?></span></td>
                        <td style="font-weight:800;"><?= e($tp['nama']) ?></td>
                        <td style="font-family:monospace; font-size:12px;"><?= e($tp['bpjs']) ?></td>
                        <td><?= e($tp['penyakit']) ?></td>
                        <td><?= e($tp['masuk']) ?></td>
                        <td><?= e($tp['keluar']) ?></td>
                        <td>
                            <span class="status-badge <?= $tp['valid'] ? 'status-normal' : 'status-irisan' ?>">
                                <?= e($tp['pesan']) ?>
                            </span>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div style="padding: 18px 28px; background: #f8fafc; border-top: 1px solid #e2e8f0; display: flex; gap: 12px;">
            <form method="post">
                <?= csrfField() ?>
                <input type="hidden" name="aksi" value="simpan_import_pasien">
                <input type="hidden" name="token" value="<?= e($pratinjauPasien['token']) ?>">
                <input type="hidden" name="fktp_id" value="<?= (int)$fktp['id'] ?>">
                <input type="hidden" name="tanggal" value="<?= e($tanggal) ?>">
                <button type="submit" class="btn-action-modern btn-blue-modern" <?= $pratinjauPasien['nValid'] === 0 ? 'disabled' : '' ?>>
                    Simpan <?= (int)$pratinjauPasien['nValid'] ?> Data Pasien
                </button>
            </form>
            <form method="post">
                <?= csrfField() ?>
                <input type="hidden" name="aksi" value="batal_import">
                <input type="hidden" name="fktp_id" value="<?= (int)$fktp['id'] ?>">
                <input type="hidden" name="tanggal" value="<?= e($tanggal) ?>">
                <button type="submit" class="btn-action-modern btn-outline-modern">Batalkan</button>
            </form>
        </div>
    </section>
    <?php endif; ?>

    <!-- ==================================================================
         KARTU KLARIFIKASI IRISAN (OTOMATIS MUNCUL BILA ADA IRISAN HARI INI)
         ================================================================== -->
    <?php if ($adaIrisanHariIni): ?>
    <section class="mod-card" style="border-color: #fca5a5;">
        <div class="mod-card-header irisan-head">
            <div>
                <h3 class="mod-card-title">Berita Acara Klarifikasi Irisan (Verifikasi BPJS)</h3>
                <div class="mod-card-sub">Terdeteksi kondisi over kapasitas atau bentrok nomor kasur pada tanggal <?= e(formatTanggalIndo($tanggal)) ?>.</div>
            </div>
            <span class="header-badge">Wajib Klarifikasi Audit</span>
        </div>
        <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="aksi" value="simpan_klarifikasi">
            <input type="hidden" name="fktp_id" value="<?= (int)$fktp['id'] ?>">
            <input type="hidden" name="tanggal" value="<?= e($tanggal) ?>">
            <div style="padding: 20px 28px; display: flex; flex-direction: column; gap: 14px;">
                <?php foreach ($ruangan as $rid => $r): 
                    $tRow = $tersimpan[$rid] ?? null;
                    $valKlarifikasi = $tRow['klarifikasi_irisan'] ?? '';
                ?>
                <div>
                    <label style="display:block; font-size:12px; font-weight:800; color:#991b1b; margin-bottom:6px; text-transform:uppercase;">
                        Alasan Irisan &mdash; <?= e($r['nama_ruangan']) ?> (Kapasitas <?= (int)$r['kapasitas_bed'] ?> Bed)
                    </label>
                    <input type="text" class="mp-input" name="klarifikasi[<?= (int)$rid ?>]" value="<?= e($valKlarifikasi) ?>"
                           placeholder="Contoh: Lonjakan kasus DBD, 1 pasien menggunakan extra bed IGD sementara menunggu rujukan ke RSUD...">
                </div>
                <?php endforeach; ?>
            </div>
            <div style="padding: 14px 28px; background: #fef2f2; border-top: 1px solid #fecaca; display: flex; justify-content: flex-end;">
                <button type="submit" class="btn-action-modern" style="background:#991b1b; color:#fff;">Simpan Klarifikasi BPJS</button>
            </div>
        </form>
    </section>
    <?php endif; ?>

    <!-- ==================================================================
         SECTION 1: LOG RINCIAN PASIEN RAWAT INAP PER BED + QUICK ACTIONS
         ================================================================== -->
    <section class="mod-card">
        <div class="mod-card-header">
            <div>
                <h3 class="mod-card-title">Daftar Pasien Rawat Inap per Bed</h3>
                <div class="mod-card-sub">Tanggal <strong><?= e(formatTanggalIndo($tanggal)) ?></strong> &middot; Gunakan tombol <strong>Pulangkan</strong> atau <strong>Pindah Bed</strong> untuk mutasi harian cepat</div>
            </div>
            <div style="display: flex; align-items: center; gap: 10px;">
                <span class="header-badge"><?= count($daftarPasienAktif) ?> Pasien Aktif</span>
                <button type="button" class="btn-action-modern btn-blue-modern" style="padding: 8px 14px; font-size: 13px;" onclick="bukaModalTambahPasien()">
                    + Tambah Pasien
                </button>
            </div>
        </div>

        <div style="overflow-x: auto;">
            <table class="mod-table">
                <thead>
                    <tr>
                        <th style="width: 45px; text-align:center;">NO</th>
                        <th>RUANGAN &amp; KASUR</th>
                        <th>NAMA PASIEN &amp; NO. BPJS</th>
                        <th>DIAGNOSA / PENYAKIT</th>
                        <th>TGL MASUK &amp; KELUAR</th>
                        <th>STATUS</th>
                        <th style="text-align: right; width: 270px;">MUTASI &amp; AKSI</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($daftarPasienAktif)): ?>
                        <tr>
                            <td colspan="7" style="text-align: center; padding: 40px 20px; color: #64748b;">
                                Belum ada pasien rawat inap yang tercatat pada tanggal <strong><?= e(formatTanggalIndo($tanggal)) ?></strong>.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php $noP = 1; foreach ($daftarPasienAktif as $p): 
                            $ridCur = (int)$p['ruangan_id'];
                            $bedCur = (string)$p['nomor_bed'];
                            $isBedDouble = (($bedTerisiMap[$ridCur][$bedCur] ?? 0) > 1) || ($bedCur === 'Extra Bed (Titipan)');
                            $tglMskFmt = formatTanggalIndo($p['tanggal_masuk'], true);
                            $tglKlrFmt = $p['tanggal_keluar'] ? formatTanggalIndo($p['tanggal_keluar'], true) : 'Masih Dirawat';
                            $endHitung = $p['tanggal_keluar'] ?: $tanggal;
                            $losHari = max(1, (int)round((strtotime($endHitung) - strtotime($p['tanggal_masuk'])) / 86400) + 1);
                            $pJson = htmlspecialchars(json_encode($p, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                        ?>
                        <tr>
                            <td style="text-align:center; font-weight:700; color:#64748b;"><?= $noP++ ?></td>
                            <td>
                                <div style="font-weight: 800; color: #0f172a; margin-bottom: 4px;"><?= e($p['nama_ruangan']) ?></div>
                                <span class="bed-pill <?= $isBedDouble ? 'conflict' : '' ?>">
                                    <?= e($bedCur) ?><?= $isBedDouble ? ' (IRISAN)' : '' ?>
                                </span>
                            </td>
                            <td>
                                <div style="font-weight: 800; color: #0f172a;"><?= e($p['nama_pasien']) ?></div>
                                <div style="font-size: 12px; color: #64748b; font-family: monospace;">
                                    <?= $p['no_kartu_bpjs'] ? e($p['no_kartu_bpjs']) : 'No. Kartu —' ?>
                                </div>
                            </td>
                            <td>
                                <div style="font-weight: 700; color: #1e293b;"><?= e($p['nama_penyakit']) ?></div>
                                <?php if ($p['keterangan']): ?>
                                    <div style="font-size: 11.5px; color: #64748b; margin-top: 2px;"><?= e($p['keterangan']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div style="font-size: 13px; font-weight: 700;">Masuk: <?= e($tglMskFmt) ?></div>
                                <div style="font-size: 12px; color: <?= $p['tanggal_keluar'] ? '#475569' : '#0284c7' ?>; font-weight: 600;">
                                    Keluar: <?= e($tglKlrFmt) ?> (<?= $losHari ?> hr)
                                </div>
                            </td>
                            <td>
                                <?php if ($isBedDouble): ?>
                                    <span class="status-badge status-irisan">Irisan Bed</span>
                                <?php elseif ($p['status_rawat'] === 'pulang'): ?>
                                    <span class="status-badge status-normal">Pulang</span>
                                <?php elseif ($p['status_rawat'] === 'dirujuk'): ?>
                                    <span class="status-badge status-info">Dirujuk</span>
                                <?php else: ?>
                                    <span class="status-badge status-normal">Dirawat</span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align: right; white-space: nowrap;">
                                <div style="display: inline-flex; gap: 5px; flex-wrap: wrap; justify-content: flex-end;">
                                    <?php if (!$p['tanggal_keluar']): ?>
                                        <button type="button" class="btn-mini success" onclick="bukaModalPulang(<?= $pJson ?>)">Pulangkan</button>
                                        <button type="button" class="btn-mini amber" onclick="bukaModalPindah(<?= $pJson ?>)">Pindah Bed</button>
                                    <?php endif; ?>
                                    <button type="button" class="btn-mini" onclick="bukaModalEditPasien(<?= $pJson ?>)">Edit</button>
                                    <form method="post" style="margin:0;" onsubmit="return confirm('Hapus data pasien <?= e(addslashes($p['nama_pasien'])) ?>?');">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="aksi" value="hapus_pasien">
                                        <input type="hidden" name="fktp_id" value="<?= (int)$fktp['id'] ?>">
                                        <input type="hidden" name="tanggal" value="<?= e($tanggal) ?>">
                                        <input type="hidden" name="pasien_id" value="<?= (int)$p['id'] ?>">
                                        <button type="submit" class="btn-mini danger">Hapus</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- ==================================================================
         SECTION 2: REKAPITULASI OKUPANSI PER RUANGAN
         ================================================================== -->
    <section class="mod-card">
        <div class="mod-card-header">
            <div>
                <h3 class="mod-card-title">Rekap Okupansi Harian per Ruangan</h3>
                <div class="mod-card-sub"><?= e(formatTanggalIndo($tanggal)) ?> &middot; Tersinkronisasi otomatis dari log pasien di atas</div>
            </div>
            <div class="header-badge"><?= count($ruangan) ?> Ruangan &middot; <?= (int)$totBed ?> Bed</div>
        </div>
        <form method="post" autocomplete="off">
            <?= csrfField() ?>
            <input type="hidden" name="aksi" value="simpan_grid">
            <input type="hidden" name="fktp_id" value="<?= (int)$fktp['id'] ?>">
            <input type="hidden" name="tanggal" value="<?= e($tanggal) ?>">
            <div style="overflow-x:auto;">
                <table class="mod-table">
                    <thead>
                        <tr>
                            <th style="width:60px; text-align:center;">NO</th>
                            <th>NAMA RUANGAN</th>
                            <th style="text-align:right; width:130px;">KAPASITAS</th>
                            <th style="width:160px;">JUMLAH PASIEN</th>
                            <th style="width:150px;">STATUS</th>
                            <th style="text-align:right; width:170px;">INPUT PER BED</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php $no = 1; foreach ($ruangan as $rid => $r): $t = $tersimpan[$rid] ?? null; ?>
                        <tr>
                            <td style="text-align:center; font-weight:700; color:#64748b;"><?= $no++ ?></td>
                            <td style="font-weight:800; color:#1e293b;"><?= e($r['nama_ruangan']) ?></td>
                            <td style="text-align:right; font-weight:700; color:#475569;"><?= (int)$r['kapasitas_bed'] ?> bed</td>
                            <td>
                                <input class="input-pasien js-pasien" type="number" min="0" max="9999"
                                       name="pasien[<?= $rid ?>]" data-kap="<?= (int)$r['kapasitas_bed'] ?>"
                                       value="<?= $t ? (int)$t['jumlah_pasien'] : '' ?>" placeholder="0">
                            </td>
                            <td class="js-status">
                                <?php if($t): ?>
                                    <span class="status-badge <?= $t['status'] === 'irisan' ? 'status-irisan' : 'status-normal' ?>">
                                        <?= $t['status'] === 'irisan' ? 'Irisan' : 'Normal' ?>
                                    </span>
                                <?php else: ?>
                                    <span style="color:#94a3b8;">—</span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align:right;">
                                <button type="button" class="btn-mini" style="border-color:#0284c7; color:#0284c7;" onclick="bukaModalTambahPasien(<?= (int)$rid ?>)">
                                    + Input Pasien
                                </button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div style="padding: 18px 28px; background: #f8fafc; border-top: 1px solid #e2e8f0; display: flex; justify-content: flex-end;">
                <button type="submit" class="btn-action-modern btn-primary-modern">Simpan Rekap Harian</button>
            </div>
        </form>
    </section>

    <!-- ==================================================================
         SECTION 3: UNGGAH EXCEL / CSV (PILIH MODE: RINCIAN PASIEN / REKAP)
         ================================================================== -->
    <section class="mod-card">
        <div class="mod-card-header">
            <div>
                <h3 class="mod-card-title">Unggah Excel / CSV (Rincian Pasien atau Rekap)</h3>
                <div class="mod-card-sub">Impor puluhan data pasien per bed sekaligus atau impor rekap harian</div>
            </div>
            <div style="display: flex; gap: 10px; flex-wrap: wrap;">
                <a class="btn-action-modern btn-blue-modern" style="padding:8px 14px; font-size:13px;" href="input-okupansi.php?<?= e(http_build_query(['fktp_id' => $fktpId, 'tanggal' => $tanggal, 'template' => 1, 'jenis' => 'pasien'])) ?>">
                    Unduh Template Pasien
                </a>
                <a class="btn-action-modern btn-outline-modern" style="padding:8px 14px; font-size:13px; background:transparent; color:#fff; border-color:rgba(255,255,255,0.3);" href="input-okupansi.php?<?= e(http_build_query(['fktp_id' => $fktpId, 'tanggal' => $tanggal, 'template' => 1, 'jenis' => 'rekap'])) ?>">
                    Unduh Template Rekap
                </a>
            </div>
        </div>
        <form method="post" enctype="multipart/form-data">
            <?= csrfField() ?>
            <input type="hidden" name="aksi" value="pratinjau_import">
            <input type="hidden" name="fktp_id" value="<?= (int)$fktp['id'] ?>">
            <input type="hidden" name="tanggal" value="<?= e($tanggal) ?>">

            <div style="padding: 20px 28px 0 28px; display: flex; gap: 20px; flex-wrap: wrap;">
                <label style="display:flex; align-items:center; gap:8px; font-weight:700; font-size:14px; cursor:pointer; background:#eff6ff; padding:10px 16px; border-radius:8px; border:1px solid #bfdbfe; color:#1e3a8a;">
                    <input type="radio" name="mode_impor" value="pasien" checked>
                    Impor Rincian Pasien per Bed (8 Kolom)
                </label>
                <label style="display:flex; align-items:center; gap:8px; font-weight:700; font-size:14px; cursor:pointer; background:#f8fafc; padding:10px 16px; border-radius:8px; border:1px solid #cbd5e1; color:#334155;">
                    <input type="radio" name="mode_impor" value="rekap">
                    Impor Rekap Harian (3 Kolom)
                </label>
            </div>

            <label class="dropzone-modern" data-dropzone>
                <input type="file" name="file_data" accept=".xlsx,.csv" required>
                <strong>Tarik file ke sini atau klik untuk memilih (.xlsx / .csv, maks 2 MB)</strong>
                <span data-dropzone-name style="font-weight:800; color:#0284c7;"></span>
            </label>
            <div style="padding: 0 28px 24px 28px;">
                <button type="submit" class="btn-action-modern btn-primary-modern">Unggah &amp; Pratinjau</button>
            </div>
        </form>
    </section>

    <?php endif; ?>
</div>

<!-- MODAL 1, 2, 3 (SAMA SEPERTI TAHAP 1) -->
<?php if ($fktp && $ruangan): ?>
<dialog id="modalPasien" class="puspita-dialog">
    <form method="post" action="input-okupansi.php" autocomplete="off" style="margin:0;">
        <?= csrfField() ?>
        <input type="hidden" name="aksi" value="simpan_pasien">
        <input type="hidden" name="fktp_id" value="<?= (int)$fktp['id'] ?>">
        <input type="hidden" name="tanggal" value="<?= e($tanggal) ?>">
        <input type="hidden" name="pasien_id" id="mpPasienId" value="0">

        <div class="mp-head">
            <div>
                <h3 id="mpModalTitle" style="margin:0; font-size:17px; font-weight:800;">Input Data Pasien Rawat Inap</h3>
                <div style="font-size:12px; color:#94a3b8; margin-top:2px;"><?= e($fktp['nama_fktp']) ?></div>
            </div>
            <button type="button" onclick="document.getElementById('modalPasien').close()" style="background:none; border:none; font-size:22px; color:#cbd5e1; cursor:pointer;">&times;</button>
        </div>

        <div class="mp-body">
            <div class="bed-warning-box" id="mpBedWarning">
                Perhatian: Nomor kasur ini sudah ditempati pasien lain. Menyimpan data ini akan tercatat sebagai <strong>Irisan Bed</strong>.
            </div>
            <div class="mp-grid-2">
                <div class="mp-field">
                    <label for="mpRuangan">Ruangan Rawat Inap *</label>
                    <select class="mp-input" name="ruangan_id" id="mpRuangan" required onchange="renderOpsiBed()">
                        <?php foreach ($ruangan as $rid => $r): ?>
                            <option value="<?= (int)$rid ?>" data-kap="<?= (int)$r['kapasitas_bed'] ?>">
                                <?= e($r['nama_ruangan']) ?> (<?= (int)$r['kapasitas_bed'] ?> Bed)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mp-field">
                    <label for="mpNomorBed">Nomor Kasur / Bed *</label>
                    <select class="mp-input" name="nomor_bed" id="mpNomorBed" required onchange="cekBentrokBed()"></select>
                </div>
            </div>
            <div class="mp-grid-2">
                <div class="mp-field">
                    <label for="mpNamaPasien">Nama Lengkap Pasien *</label>
                    <input type="text" class="mp-input" name="nama_pasien" id="mpNamaPasien" required placeholder="Contoh: Ny. Siti Aminah">
                </div>
                <div class="mp-field">
                    <label for="mpNoKartu">No. Kartu BPJS / No. RM</label>
                    <input type="text" class="mp-input" name="no_kartu_bpjs" id="mpNoKartu" placeholder="0001234567890">
                </div>
            </div>
            <div class="mp-field">
                <label for="mpPenyakit">Diagnosa / Nama Penyakit (ICD-10) *</label>
                <input type="text" class="mp-input" name="nama_penyakit" id="mpPenyakit" required placeholder="Contoh: Demam Berdarah Dengue (DBD)">
            </div>
            <div class="mp-grid-2">
                <div class="mp-field">
                    <label for="mpTglMasuk">Tanggal Masuk *</label>
                    <input type="date" class="mp-input" name="tanggal_masuk" id="mpTglMasuk" value="<?= e($tanggal) ?>" max="<?= e($today) ?>" required>
                </div>
                <div class="mp-field">
                    <label for="mpTglKeluar">Tanggal Keluar (Kosongkan jika dirawat)</label>
                    <input type="date" class="mp-input" name="tanggal_keluar" id="mpTglKeluar" max="<?= e($today) ?>">
                </div>
            </div>
            <div class="mp-grid-2">
                <div class="mp-field">
                    <label for="mpStatusRawat">Status Perawatan *</label>
                    <select class="mp-input" name="status_rawat" id="mpStatusRawat">
                        <option value="dirawat">Masih Dirawat</option>
                        <option value="pulang">Pulang Sembuh</option>
                        <option value="dirujuk">Dirujuk ke RS</option>
                    </select>
                </div>
                <div class="mp-field">
                    <label for="mpKeterangan">Keterangan Tambahan</label>
                    <input type="text" class="mp-input" name="keterangan" id="mpKeterangan" placeholder="Catatan medis / administratif">
                </div>
            </div>
        </div>
        <div class="mp-foot">
            <button type="button" class="btn-action-modern btn-outline-modern" onclick="document.getElementById('modalPasien').close()">Batal</button>
            <button type="submit" class="btn-action-modern btn-blue-modern">Simpan Data Pasien</button>
        </div>
    </form>
</dialog>

<dialog id="modalPulang" class="puspita-dialog" style="max-width: 480px;">
    <form method="post" action="input-okupansi.php" style="margin:0;">
        <?= csrfField() ?>
        <input type="hidden" name="aksi" value="pulangkan_pasien">
        <input type="hidden" name="fktp_id" value="<?= (int)$fktp['id'] ?>">
        <input type="hidden" name="tanggal" value="<?= e($tanggal) ?>">
        <input type="hidden" name="pasien_id" id="plPasienId" value="0">

        <div class="mp-head" style="background: linear-gradient(135deg, #065f46 0%, #047857 100%);">
            <div>
                <h3 style="margin:0; font-size:16px; font-weight:800;">Pulangkan / Rujuk Pasien</h3>
                <div id="plSubInfo" style="font-size:12px; color:#d1fae5; margin-top:2px;"></div>
            </div>
            <button type="button" onclick="document.getElementById('modalPulang').close()" style="background:none; border:none; font-size:22px; color:#d1fae5; cursor:pointer;">&times;</button>
        </div>

        <div class="mp-body">
            <div class="mp-field">
                <label for="plTglKeluar">Tanggal Keluar / Pulang *</label>
                <input type="date" class="mp-input" name="tanggal_keluar" id="plTglKeluar" value="<?= e($tanggal) ?>" max="<?= e($today) ?>" required>
            </div>
            <div class="mp-field">
                <label for="plStatus">Kondisi / Status Keluar *</label>
                <select class="mp-input" name="status_rawat" id="plStatus">
                    <option value="pulang">Pulang Sembuh / Atas Persetujuan Dokter</option>
                    <option value="dirujuk">Dirujuk ke FKRTL / Rumah Sakit</option>
                </select>
            </div>
            <div class="mp-field">
                <label for="plKet">Catatan Kepulangan / RS Tujuan Rujukan</label>
                <input type="text" class="mp-input" name="keterangan_pulang" id="plKet" placeholder="Misal: Kondisi membaik / Dirujuk ke RSUD">
            </div>
        </div>
        <div class="mp-foot">
            <button type="button" class="btn-action-modern btn-outline-modern" onclick="document.getElementById('modalPulang').close()">Batal</button>
            <button type="submit" class="btn-action-modern" style="background:#047857; color:#fff;">Konfirmasi Keluar</button>
        </div>
    </form>
</dialog>

<dialog id="modalPindah" class="puspita-dialog" style="max-width: 480px;">
    <form method="post" action="input-okupansi.php" style="margin:0;">
        <?= csrfField() ?>
        <input type="hidden" name="aksi" value="pindah_bed">
        <input type="hidden" name="fktp_id" value="<?= (int)$fktp['id'] ?>">
        <input type="hidden" name="tanggal" value="<?= e($tanggal) ?>">
        <input type="hidden" name="pasien_id" id="pbPasienId" value="0">

        <div class="mp-head" style="background: linear-gradient(135deg, #92400e 0%, #b45309 100%);">
            <div>
                <h3 style="margin:0; font-size:16px; font-weight:800;">Pindah Nomor Kasur / Ruangan</h3>
                <div id="pbSubInfo" style="font-size:12px; color:#fef3c7; margin-top:2px;"></div>
            </div>
            <button type="button" onclick="document.getElementById('modalPindah').close()" style="background:none; border:none; font-size:22px; color:#fef3c7; cursor:pointer;">&times;</button>
        </div>

        <div class="mp-body">
            <div class="mp-field">
                <label for="pbRuangan">Ruangan Tujuan *</label>
                <select class="mp-input" name="ruangan_id_baru" id="pbRuangan" required onchange="renderOpsiBedPindah()">
                    <?php foreach ($ruangan as $rid => $r): ?>
                        <option value="<?= (int)$rid ?>" data-kap="<?= (int)$r['kapasitas_bed'] ?>">
                            <?= e($r['nama_ruangan']) ?> (<?= (int)$r['kapasitas_bed'] ?> Bed)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="mp-field">
                <label for="pbNomorBed">Nomor Kasur Tujuan *</label>
                <select class="mp-input" name="nomor_bed_baru" id="pbNomorBed" required></select>
            </div>
            <div class="mp-field">
                <label for="pbAlasan">Alasan Pemindahan (Opsional)</label>
                <input type="text" class="mp-input" name="alasan_pindah" id="pbAlasan" placeholder="Misal: Penyesuaian ruang isolasi">
            </div>
        </div>
        <div class="mp-foot">
            <button type="button" class="btn-action-modern btn-outline-modern" onclick="document.getElementById('modalPindah').close()">Batal</button>
            <button type="submit" class="btn-action-modern" style="background:#b45309; color:#fff;">Simpan Pemindahan</button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<script>
const bedTerisiData = <?= json_encode($bedTerisiMap, JSON_UNESCAPED_UNICODE) ?>;
const defaultTanggal = <?= json_encode($tanggal, JSON_UNESCAPED_UNICODE) ?>;
let editingPasienBed = null;

function isiDropdownBed(selectEl, rid, kap, selectedBed = null) {
    const terisiRid = bedTerisiData[rid] || {};
    selectEl.innerHTML = '';
    for (let i = 1; i <= kap; i++) {
        const labelBed = 'Bed ' + String(i).padStart(2, '0');
        const jmlIsi = terisiRid[labelBed] || 0;
        const o = document.createElement('option');
        o.value = labelBed;
        o.textContent = jmlIsi > 0 ? `${labelBed} (Terisi ${jmlIsi} pasien)` : `${labelBed} (Kosong)`;
        if (selectedBed === labelBed) o.selected = true;
        selectEl.appendChild(o);
    }
    const extraOpt = document.createElement('option');
    extraOpt.value = 'Extra Bed (Titipan)';
    extraOpt.textContent = 'Extra Bed (Pasien Titipan / Over Kapasitas)';
    if (selectedBed === 'Extra Bed (Titipan)') extraOpt.selected = true;
    selectEl.appendChild(extraOpt);

    if (!selectedBed) {
        for (let i = 0; i < selectEl.options.length - 1; i++) {
            if (!terisiRid[selectEl.options[i].value]) {
                selectEl.selectedIndex = i;
                break;
            }
        }
    }
}

function renderOpsiBed(selectedBed = null) {
    const selRuang = document.getElementById('mpRuangan');
    const selBed   = document.getElementById('mpNomorBed');
    if (!selRuang || !selBed) return;
    const opt = selRuang.options[selRuang.selectedIndex];
    isiDropdownBed(selBed, parseInt(selRuang.value || '0'), parseInt(opt?.getAttribute('data-kap') || '10'), selectedBed);
    cekBentrokBed();
}

function renderOpsiBedPindah() {
    const selRuang = document.getElementById('pbRuangan');
    const selBed   = document.getElementById('pbNomorBed');
    if (!selRuang || !selBed) return;
    const opt = selRuang.options[selRuang.selectedIndex];
    isiDropdownBed(selBed, parseInt(selRuang.value || '0'), parseInt(opt?.getAttribute('data-kap') || '10'), null);
}

function cekBentrokBed() {
    const selRuang = document.getElementById('mpRuangan');
    const selBed   = document.getElementById('mpNomorBed');
    const warnBox  = document.getElementById('mpBedWarning');
    if (!selRuang || !selBed || !warnBox) return;
    const rid = parseInt(selRuang.value || '0');
    const bedVal = selBed.value;
    const jmlIsi = (bedTerisiData[rid] || {})[bedVal] || 0;
    const pasienId = parseInt(document.getElementById('mpPasienId').value || '0');
    const adaBentrok = (bedVal === 'Extra Bed (Titipan)') || (pasienId === 0 && jmlIsi > 0) || (pasienId > 0 && bedVal !== editingPasienBed && jmlIsi > 0);
    warnBox.style.display = adaBentrok ? 'block' : 'none';
}

function bukaModalTambahPasien(ruanganId = null) {
    editingPasienBed = null;
    document.getElementById('mpModalTitle').textContent = 'Input Data Pasien Rawat Inap';
    document.getElementById('mpPasienId').value = '0';
    if (ruanganId) document.getElementById('mpRuangan').value = String(ruanganId);
    document.getElementById('mpNamaPasien').value = '';
    document.getElementById('mpNoKartu').value = '';
    document.getElementById('mpPenyakit').value = '';
    document.getElementById('mpTglMasuk').value = defaultTanggal;
    document.getElementById('mpTglKeluar').value = '';
    document.getElementById('mpStatusRawat').value = 'dirawat';
    document.getElementById('mpKeterangan').value = '';
    renderOpsiBed(null);
    document.getElementById('modalPasien').showModal();
}

function bukaModalEditPasien(data) {
    editingPasienBed = data.nomor_bed;
    document.getElementById('mpModalTitle').textContent = 'Edit Data Pasien Rawat Inap';
    document.getElementById('mpPasienId').value = data.id;
    document.getElementById('mpRuangan').value = String(data.ruangan_id);
    renderOpsiBed(data.nomor_bed);
    document.getElementById('mpNamaPasien').value = data.nama_pasien || '';
    document.getElementById('mpNoKartu').value = data.no_kartu_bpjs || '';
    document.getElementById('mpPenyakit').value = data.nama_penyakit || '';
    document.getElementById('mpTglMasuk').value = data.tanggal_masuk || defaultTanggal;
    document.getElementById('mpTglKeluar').value = data.tanggal_keluar || '';
    document.getElementById('mpStatusRawat').value = data.status_rawat || 'dirawat';
    document.getElementById('mpKeterangan').value = data.keterangan || '';
    cekBentrokBed();
    document.getElementById('modalPasien').showModal();
}

function bukaModalPulang(data) {
    document.getElementById('plPasienId').value = data.id;
    document.getElementById('plSubInfo').textContent = `${data.nama_pasien} (${data.nama_ruangan} - ${data.nomor_bed})`;
    document.getElementById('plTglKeluar').min = data.tanggal_masuk;
    document.getElementById('plTglKeluar').value = defaultTanggal;
    document.getElementById('plKet').value = '';
    document.getElementById('modalPulang').showModal();
}

function bukaModalPindah(data) {
    document.getElementById('pbPasienId').value = data.id;
    document.getElementById('pbSubInfo').textContent = `${data.nama_pasien} · Posisi saat ini: ${data.nama_ruangan} (${data.nomor_bed})`;
    document.getElementById('pbRuangan').value = String(data.ruangan_id);
    document.getElementById('pbAlasan').value = '';
    renderOpsiBedPindah();
    document.getElementById('modalPindah').showModal();
}

document.querySelectorAll('dialog.puspita-dialog').forEach(dlg => {
    dlg.addEventListener('click', function(e) { if (e.target === this) this.close(); });
});

const dropzone = document.querySelector('[data-dropzone]');
if (dropzone) {
    const fileInput = dropzone.querySelector('input[type="file"]');
    const dropName = dropzone.querySelector('[data-dropzone-name]');
    fileInput.addEventListener('change', function() {
        if (this.files.length > 0) dropName.textContent = 'Terpilih: ' + this.files[0].name;
    });
}
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>