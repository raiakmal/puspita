<?php
/**
 * Fungsi global — PUSPITA (kompatibel PHP 7.4+)
 */

/* Fallback bila ekstensi mbstring tidak aktif di hosting (aplikasi tetap berjalan) */
if (!function_exists('mb_strlen')) {
    function mb_strlen($s) { return (int)preg_match_all('/./us', (string)$s); }
}
if (!function_exists('mb_substr')) {
    function mb_substr($s, $start, $len = null) {
        preg_match_all('/./us', (string)$s, $m);
        return implode('', $len === null ? array_slice($m[0], $start) : array_slice($m[0], $start, $len));
    }
}
if (!function_exists('mb_strtoupper')) {
    function mb_strtoupper($s) { return strtoupper((string)$s); }
}

const WILAYAH_LIST    = ['Kota Tasikmalaya', 'Kabupaten Tasikmalaya', 'Kabupaten Garut'];
const JENIS_FKTP_LIST = ['Puskesmas', 'Klinik Pratama', 'Dokter Keluarga', 'Lainnya'];
const ROLE_LABEL      = [
    'admin_bpjs'       => 'Admin BPJS',
    'verifikator_bpjs' => 'Verifikator BPJS',
    'viewer_bpjs'      => 'Viewer BPJS',
    'admin_fktp'       => 'Admin FKTP',
    'viewer_fktp'      => 'Viewer FKTP',
];
const BULAN_ID = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
                  'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

/* ---------------- Output & format ---------------- */

function e(?string $str): string
{
    return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
}

function namaBulan(int $m): string
{
    return BULAN_ID[$m] ?? '';
}

function formatTanggalIndo(?string $date, bool $bulanSingkat = false): string
{
    if (!$date) return '-';
    $t = strtotime($date);
    $bulan = namaBulan((int)date('n', $t));
    if ($bulanSingkat) $bulan = mb_substr($bulan, 0, 3);
    return date('j', $t) . ' ' . $bulan . ' ' . date('Y', $t);
}

function fmtAngka($n, int $desimal = 0): string
{
    return number_format((float)$n, $desimal, ',', '.');
}

function clientIp(): string
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

/** Password acak yang mudah diketik (tanpa karakter membingungkan) */
function buatPasswordAcak(int $panjang = 10): string
{
    $set = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
    $out = '';
    for ($i = 0; $i < $panjang; $i++) {
        $out .= $set[random_int(0, strlen($set) - 1)];
    }
    return $out;
}

/** Badge status okupansi (HTML) */
function badgeStatus(string $status, int $irisan = 0): string
{
    return $status === 'irisan'
        ? '<span class="sp-badge sp-badge-danger">Irisan' . ($irisan > 0 ? ' +' . $irisan : '') . '</span>'
        : '<span class="sp-badge sp-badge-info">Normal</span>';
}

/** Hitung ulang status & irisan seluruh data milik satu FKTP (atau semua bila null) */
function hitungUlangOkupansi(PDO $pdo, ?int $fktpId = null): int
{
    $sql = "UPDATE okupansi_harian o JOIN ruangan r ON r.id = o.ruangan_id
               SET o.irisan = GREATEST(0, o.jumlah_pasien - r.kapasitas_bed),
                   o.status = IF(o.jumlah_pasien > r.kapasitas_bed, 'irisan', 'normal')";
    if ($fktpId !== null) {
        $st = $pdo->prepare($sql . ' WHERE r.fktp_id = ?');
        $st->execute([$fktpId]);
    } else {
        $st = $pdo->prepare($sql);
        $st->execute();
    }
    return $st->rowCount();
}

/** Peta nama bulan (Indonesia & Inggris, singkatan umum) => nomor bulan */
function petaNamaBulan(): array
{
    return [
        'januari' => 1, 'jan' => 1, 'january' => 1,
        'februari' => 2, 'pebruari' => 2, 'feb' => 2, 'february' => 2,
        'maret' => 3, 'mar' => 3, 'march' => 3,
        'april' => 4, 'apr' => 4,
        'mei' => 5, 'may' => 5,
        'juni' => 6, 'jun' => 6, 'june' => 6,
        'juli' => 7, 'jul' => 7, 'july' => 7,
        'agustus' => 8, 'agu' => 8, 'agt' => 8, 'ags' => 8, 'aug' => 8, 'august' => 8,
        'september' => 9, 'sep' => 9, 'sept' => 9,
        'oktober' => 10, 'okt' => 10, 'oct' => 10, 'october' => 10,
        'november' => 11, 'nopember' => 11, 'nov' => 11, 'nop' => 11,
        'desember' => 12, 'des' => 12, 'dec' => 12, 'december' => 12,
    ];
}

/** Bersihkan karakter tak terlihat (spasi non-breaking, zero-width, BOM) dari teks sel */
function bersihkanSel(string $v): string
{
    $v = preg_replace('/[\x{00A0}\x{200B}\x{200C}\x{200D}\x{FEFF}]/u', ' ', $v);
    return trim((string)$v);
}

/**
 * Parse tanggal dari berbagai format. Null bila gagal.
 * Didukung: Y-m-d, Y/m/d, d/m/Y, d-m-Y, d.m.Y, d/m/yy, serial Excel, tanggal+jam,
 * nama bulan Indonesia/Inggris ("10 November 2026", "10-Nov-26", "Nov 10, 2026", "Senin, 10 Nov 2026").
 * Urutan angka dianggap HARI/BULAN/TAHUN; bila bulan > 12 dan hari <= 12 keduanya ditukar.
 */
function parseTanggalFleksibel(string $v): ?string
{
    $v = bersihkanSel($v);
    $v = ltrim($v, "'`");
    if ($v === '') return null;

    // Serial tanggal Excel (mis. 46336 atau 46336.5)
    if (preg_match('/^\d{5}(\.\d+)?$/', $v) && function_exists('xlsxSerialKeTanggal')) {
        return xlsxSerialKeTanggal((float)$v);
    }

    // Buang bagian jam: "2026-11-10 00:00:00", "10/11/2026 13:45", "2026-11-10T00:00:00Z"
    $v = preg_replace('/[ T]+\d{1,2}[:.]\d{2}([:.]\d{2})?(\.\d+)?\s*(AM|PM|WIB|WITA|WIT|Z)?([+-]\d{2}:?\d{2})?$/i', '', $v);
    // Buang nama hari di depan: "Senin, 10 November 2026"
    $v = preg_replace('/^(senin|selasa|rabu|kamis|jum\'?at|sabtu|minggu|ahad|mon|tue|wed|thu|fri|sat|sun)[a-z]*\.?,?\s+/i', '', $v);
    $v = trim((string)$v);

    $bulanMap = petaNamaBulan();
    $y = $m = $d = null;

    if (preg_match('/^(\d{4})[\/\-.](\d{1,2})[\/\-.](\d{1,2})$/', $v, $x)) {                 // 2026-11-10 | 2026/11/10
        [$y, $m, $d] = [(int)$x[1], (int)$x[2], (int)$x[3]];
    } elseif (preg_match('/^(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{2}|\d{4})$/', $v, $x)) {        // 10/11/2026 | 10-11-26
        [$d, $m, $y] = [(int)$x[1], (int)$x[2], (int)$x[3]];
        if ($y < 100) $y += 2000;
        if ($m > 12 && $d <= 12) { $t = $m; $m = $d; $d = $t; }                                  // 11/25/2026 -> 25 Nov
    } elseif (preg_match('/^(\d{1,2})[\s\-\/.]*([A-Za-z]+)\.?[\s\-\/.,]*(\d{2}|\d{4})$/', $v, $x)) { // 10 Nov 2026 | 10-Nov-26
        $nm = strtolower($x[2]);
        if (!isset($bulanMap[$nm])) return null;
        [$d, $m, $y] = [(int)$x[1], $bulanMap[$nm], (int)$x[3]];
        if ($y < 100) $y += 2000;
    } elseif (preg_match('/^([A-Za-z]+)\.?\s+(\d{1,2}),?\s+(\d{4})$/', $v, $x)) {                // Nov 10, 2026
        $nm = strtolower($x[1]);
        if (!isset($bulanMap[$nm])) return null;
        [$m, $d, $y] = [$bulanMap[$nm], (int)$x[2], (int)$x[3]];
    } else {
        return null;
    }

    $t = sprintf('%04d-%02d-%02d', $y, $m, $d);
    return tanggalValid($t) ? $t : null;
}

/**
 * Jumlah pasien => int 0-9999, atau null bila bukan bilangan bulat.
 * Menerima "5", " 5 ", "5.0", "5,0" dan hasil rumus Excel seperti 4.9999999999.
 */
function parseJumlahPasien(string $v): ?int
{
    $v = bersihkanSel($v);
    if ($v === '') return null;
    if (preg_match('/^\d{1,4}$/', $v)) return (int)$v;
    $n = str_replace(',', '.', $v);
    if (!preg_match('/^-?\d+(\.\d+)?([eE][+-]?\d+)?$/', $n)) return null;
    $f = (float)$n;
    $r = round($f);
    if (abs($f - $r) > 0.000001 || $r < 0 || $r > 9999) return null;
    return (int)$r;
}

/** Kunci pencocokan nama ruangan: huruf kecil, tanpa tanda baca, spasi dirapikan */
function kunciNamaRuangan(string $s): string
{
    $s = mb_strtolower(bersihkanSel($s), 'UTF-8');
    $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s);
    return trim((string)preg_replace('/\s+/', ' ', (string)$s));
}

/**
 * Cocokkan nama ruangan dari file dengan daftar ruangan [id => ['nama_ruangan'=>..]].
 * Urutan: nama persis (abaikan besar/kecil) -> tanpa tanda baca/spasi ganda -> tanpa spasi sama sekali.
 * Mengembalikan [id|null, saran|null]. Saran = nama ruangan paling mirip (>= 70%).
 */
function cocokkanRuangan(string $nama, array $ruangan): array
{
    $k1 = kunciNamaRuangan($nama);
    if ($k1 === '') return [null, null];
    $k2 = str_replace(' ', '', $k1);
    $hit1 = $hit2 = [];
    foreach ($ruangan as $rid => $r) {
        $kr = kunciNamaRuangan((string)$r['nama_ruangan']);
        if ($kr === $k1) $hit1[] = $rid;
        if (str_replace(' ', '', $kr) === $k2) $hit2[] = $rid;
    }
    if (count($hit1) === 1) return [$hit1[0], null];
    if (!$hit1 && count($hit2) === 1) return [$hit2[0], null];

    $saran = null; $terbaik = 0.0;
    foreach ($ruangan as $r) {
        similar_text($k1, kunciNamaRuangan((string)$r['nama_ruangan']), $persen);
        if ($persen > $terbaik) { $terbaik = $persen; $saran = $r['nama_ruangan']; }
    }
    return [null, $terbaik >= 70 ? $saran : null];
}

/** Pesan galat unggahan yang spesifik (kode UPLOAD_ERR_*) */
function pesanGalatUnggah(int $kode): string
{
    switch ($kode) {
        case UPLOAD_ERR_INI_SIZE:
            return 'Ukuran file melebihi batas upload server (upload_max_filesize = ' . ini_get('upload_max_filesize') . ' di php.ini).';
        case UPLOAD_ERR_FORM_SIZE:
            return 'Ukuran file melebihi batas yang diizinkan formulir.';
        case UPLOAD_ERR_PARTIAL:
            return 'File hanya terunggah sebagian (koneksi terputus). Silakan unggah ulang.';
        case UPLOAD_ERR_NO_FILE:
            return 'Belum ada file yang dipilih. Pilih file .xlsx atau .csv terlebih dahulu.';
        case UPLOAD_ERR_NO_TMP_DIR:
            return 'Folder sementara PHP tidak ditemukan (periksa upload_tmp_dir / sys_temp_dir di php.ini).';
        case UPLOAD_ERR_CANT_WRITE:
            return 'Server gagal menulis file ke disk (periksa izin folder sementara PHP).';
        case UPLOAD_ERR_EXTENSION:
            return 'Unggahan dihentikan oleh ekstensi PHP di server.';
        default:
            return 'File gagal diunggah. Pilih file .xlsx atau .csv lalu coba lagi.';
    }
}

/**
 * Baca CSV/TXT unggahan => [nomorBaris => [sel, ...]] (baris kosong dilewati).
 * Menangani BOM UTF-8, UTF-16 (BOM/tanpa BOM), Windows-1252, pemisah , ; atau tab, dan sel bertanda kutip.
 */
function bacaCsvUnggahan(string $path): array
{
    $isi = (string)file_get_contents($path);
    if (strncmp($isi, "\xFF\xFE", 2) === 0 || strncmp($isi, "\xFE\xFF", 2) === 0) {
        $isi = mb_convert_encoding($isi, 'UTF-8', 'UTF-16');
    } elseif (strpos(substr($isi, 0, 200), "\0") !== false) {
        $isi = mb_convert_encoding($isi, 'UTF-8', 'UTF-16LE');
    } elseif (!mb_check_encoding($isi, 'UTF-8')) {
        $isi = mb_convert_encoding($isi, 'UTF-8', 'Windows-1252');
    }
    $isi = preg_replace('/^\xEF\xBB\xBF/', '', $isi);

    // Pemisah: yang paling sering muncul pada beberapa baris pertama
    $cuplikan = implode("\n", array_slice(preg_split('/\r\n|\r|\n/', $isi), 0, 6));
    $hitung = [',' => substr_count($cuplikan, ','), ';' => substr_count($cuplikan, ';'), "\t" => substr_count($cuplikan, "\t")];
    arsort($hitung);
    $pemisah = (string)key($hitung);
    if (current($hitung) === 0) $pemisah = ',';

    $h = fopen('php://temp', 'r+');
    fwrite($h, $isi);
    rewind($h);
    $hasil = [];
    $no = 0;
    while (($r = fgetcsv($h, 0, $pemisah, '"', '\\')) !== false) {
        $no++;
        $sel = array_map(function ($c) { return bersihkanSel((string)$c); }, $r);
        if (!array_filter($sel, function ($c) { return $c !== ''; })) continue;
        $hasil[$no] = $sel;
    }
    fclose($h);
    return $hasil;
}

/** Deteksi kolom dari baris judul: [kolomTanggal, kolomRuangan, kolomJumlah] (bawaan 0,1,2) */
function petaKolomImpor(array $barisJudul): array
{
    foreach ($barisJudul as $sel) {
        $t = $r = $j = null;
        foreach ($sel as $i => $c) {
            $k = kunciNamaRuangan((string)$c);
            if ($k === '') continue;
            if ($t === null && preg_match('/\b(tanggal|tgl|date)\b/', $k)) $t = $i;
            elseif ($r === null && preg_match('/\b(ruang|ruangan|bangsal|kamar|unit)\b/', $k)) $r = $i;
            elseif ($j === null && preg_match('/\b(jumlah|jml|pasien|terisi|okupansi)\b/', $k)) $j = $i;
        }
        if ($t !== null && $r !== null && $j !== null) return [$t, $r, $j];
    }
    return [0, 1, 2];
}


/* ---------------- Flash message ---------------- */

function setFlash(string $type, string $msg): void
{
    $_SESSION['flash'][] = ['type' => $type, 'msg' => $msg];
}

function renderFlash(): void
{
    if (empty($_SESSION['flash'])) return;
    foreach ($_SESSION['flash'] as $f) {
        $cls = in_array($f['type'], ['success', 'danger', 'warning', 'info'], true) ? $f['type'] : 'info';
        echo '<div class="sp-alert sp-alert-' . $cls . '" role="alert">'
           . '<span>' . e($f['msg']) . '</span>'
           . '<button type="button" class="sp-alert-close" data-dismiss="alert" aria-label="Tutup">&times;</button></div>';
    }
    unset($_SESSION['flash']);
}

/* ---------------- Log aktivitas ---------------- */

function logAktivitas(PDO $pdo, ?int $userId, string $aktivitas, ?string $tabel = null, ?string $detail = null): void
{
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO log_aktivitas (user_id, aktivitas, tabel_terkait, detail, ip_address) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$userId, $aktivitas, $tabel, $detail, $_SERVER['REMOTE_ADDR'] ?? null]);
    } catch (PDOException $e) {
        error_log('PUSPITA log error: ' . $e->getMessage()); // log gagal tidak boleh menghentikan proses utama
    }
}

/* ---------------- Perhitungan okupansi ---------------- */

/**
 * Irisan = jumlah_pasien - kapasitas_bed. Status 'irisan' bila pasien melebihi kapasitas.
 * Dihitung di backend; nilai dari browser tidak pernah dipercaya.
 */
function hitungOkupansi(int $jumlahPasien, int $kapasitasBed): array
{
    return [
        'irisan' => max(0, $jumlahPasien - $kapasitasBed),
        'status' => $jumlahPasien > $kapasitasBed ? 'irisan' : 'normal',
    ];
}

/** BOR (%) = pasien-hari / bed-hari x 100 */
function hitungBOR(int $pasienHari, int $bedHari): float
{
    return $bedHari > 0 ? round(((float)$pasienHari / (float)$bedHari) * 100, 1) : 0.0;
}

/* ---------------- Cakupan data berdasarkan role & wilayah ---------------- */

/**
 * Mengambil wilayah aktif dari GET parameter, atau fallback ke Session.
 * Prioritaskan GET parameter agar filter selalu akurat sesuai URL saat ini.
 */
function wilayahAktif(): ?string
{
    // 1. Cek parameter GET langsung
    $w = $_GET['wilayah'] ?? null;
    
    // 2. Jika tidak ada di GET, cek Session
    if ($w === null) {
        $w = $_SESSION['filter_wilayah'] ?? 'Semua Wilayah';
    }
    
    // 3. Simpan state terbaru ke Session
    $_SESSION['filter_wilayah'] = $w;
    
    return $w === 'Semua Wilayah' || $w === '' ? null : $w;
}

/**
 * Kondisi SQL pembatas data FKTP.
 * - Role FKTP: dipaksa hanya FKTP miliknya (dari session)
 * - Role BPJS: mengikuti filter wilayah aktif (diprioritaskan dari parameter URL GET 'wilayah')
 *
 * Mengabaikan filter wilayah jika parameter URL eksplisit mengirim '?wilayah=' kosong
 *
 * @return array [string $sqlTambahan, array $params]  contoh: [" AND f.wilayah = ?", ['Kabupaten Garut']]
 */
function fktpScope(string $alias = 'f'): array
{
    if (isUserFktp()) {
        return [" AND {$alias}.id = ?", [(int)($_SESSION['fktp_id'] ?? 0)]];
    }
    
    // Pengecekan spesifik: jika URL dengan tegas mengirim ?wilayah= (kosong)
    // maka kita paksa reset filter wilayah
    if (isset($_GET['wilayah']) && $_GET['wilayah'] === '') {
        $_SESSION['filter_wilayah'] = 'Semua Wilayah';
        return ['', []];
    }

    $w = wilayahAktif();
    if ($w !== null) {
        return [" AND {$alias}.wilayah = ?", [$w]];
    }
    
    return ['', []];
}

/** Daftar FKTP yang boleh dipilih user saat ini (untuk dropdown) */
function getFktpOptions(PDO $pdo): array
{
    [$sc, $p] = fktpScope('f');
    $stmt = $pdo->prepare("SELECT f.id, f.kode_fktp, f.nama_fktp, f.wilayah FROM fktp f WHERE 1=1 {$sc} ORDER BY f.nama_fktp");
    $stmt->execute($p);
    return $stmt->fetchAll();
}

/** Boleh mengakses/mengubah data milik FKTP tertentu? */
function bolehAksesFktp(int $fktpId): bool
{
    if (isUserFktp()) {
        return $fktpId > 0 && $fktpId === (int)($_SESSION['fktp_id'] ?? 0);
    }
    return isUserBpjs();
}

/** Ambil nilai integer dari GET/POST dengan batas aman */
function inputInt(array $src, string $key, int $default, int $min, int $max): int
{
    if (!isset($src[$key]) || !is_scalar($src[$key]) || !preg_match('/^-?\d+$/', (string)$src[$key])) {
        return $default;
    }
    return max($min, min($max, (int)$src[$key]));
}

/** Validasi tanggal Y-m-d */
function tanggalValid(string $s): bool
{
    $d = DateTime::createFromFormat('Y-m-d', $s);
    return $d && $d->format('Y-m-d') === $s;
}

/* ---------------- Keamanan (CSRF) ---------------- */
function csrfField(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return '<input type="hidden" name="csrf_token" value="' . $_SESSION['csrf_token'] . '">';
}

function csrfVerify(): void {
    $token = $_POST['csrf_token'] ?? '';
    if (empty($_SESSION['csrf_token']) || !is_string($token) || !hash_equals($_SESSION['csrf_token'], $token)) {
        http_response_code(403);
        die('<!DOCTYPE html><html lang="id"><head><meta charset="UTF-8"><title>403 Validasi Gagal</title></head>'
          . '<body style="font-family:sans-serif;padding:2rem;color:#0f172a"><h3>403 — Validasi keamanan gagal</h3>'
          . '<p>Permintaan tidak dapat diverifikasi (token CSRF tidak valid atau sesi berakhir). Silakan muat ulang halaman lalu coba lagi.</p>'
          . '<a href="dashboard.php">&larr; Kembali ke Dashboard</a></body></html>');
    }
}

/* ---------------- Pagination ---------------- */

function renderPagination(int $page, int $totalPages, array $query = []): void
{
    if ($totalPages <= 1) return;
    unset($query['page']);

    $link = function (int $p, string $label, string $cls = '') use ($query) {
        $qs = http_build_query($query + ['page' => $p]);
        return '<a class="sp-page ' . $cls . '" href="?' . e($qs) . '">' . $label . '</a>';
    };

    echo '<nav class="sp-pagination" aria-label="Halaman">';
    if ($page > 1) echo $link($page - 1, '&laquo;');

    $start = max(1, $page - 2);
    $end   = min($totalPages, $page + 2);
    
    if ($start > 1) {
        echo $link(1, '1');
        if ($start > 2) echo '<span class="sp-page sp-page-gap">…</span>';
    }
    
    for ($i = $start; $i <= $end; $i++) {
        echo $link($i, (string)$i, $i === $page ? 'active' : '');
    }
    
    if ($end < $totalPages) {
        if ($end < $totalPages - 1) echo '<span class="sp-page sp-page-gap">…</span>';
        echo $link($totalPages, (string)$totalPages);
    }
    
    if ($page < $totalPages) echo $link($page + 1, '&raquo;');
    echo '</nav>';
}

/* ---------------- Ikon SVG inline (tanpa library) ---------------- */

function svgIcon(string $name, int $size = 18): string
{
    static $paths = [
        'dashboard' => '<rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/>',
        'fktp'      => '<path d="M3 21h18"/><path d="M5 21V5a1 1 0 0 1 1-1h8a1 1 0 0 1 1 1v16"/><path d="M15 9h3a1 1 0 0 1 1 1v11"/><path d="M9 8v4M7 10h4"/>',
        'ruangan'   => '<path d="M3 20V6"/><path d="M3 14h18v6"/><path d="M21 14v-2a3 3 0 0 0-3-3h-7v5"/><circle cx="7" cy="11" r="1.5"/>',
        'input'     => '<rect x="5" y="4" width="14" height="17" rx="2"/><path d="M9 4h6v3H9z"/><path d="M9 12h6M9 16h4"/>',
        'matriks'   => '<rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18M3 15h18M9 3v18M15 3v18"/>',
        'gantt'     => '<path d="M4 6h8M8 12h10M6 18h6"/><path d="M3 3v18"/>',
        'pending'   => '<path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/>',
        'laporan'   => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M16 13H8M16 17H8"/>',
        'profil'    => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
        'user'      => '<path d="M17 21v-2a4 4 0 0 0-4-4H7a4 4 0 0 0-4 4v2"/><circle cx="10" cy="7" r="4"/><path d="M21 21v-2a4 4 0 0 0-3-3.9M16 3.1a4 4 0 0 1 0 7.8"/>',
        'log'       => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'logout'    => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>',
        'menu'      => '<path d="M3 6h18M3 12h18M3 18h18"/>',
        'sun'       => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M6.3 17.7l-1.4 1.4M19.1 4.9l-1.4 1.4"/>',
        'moon'      => '<path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/>',
        'alert'     => '<path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 2-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/>',
        'percent'   => '<path d="M19 5 5 19"/><circle cx="6.5" cy="6.5" r="2.5"/><circle cx="17.5" cy="17.5" r="2.5"/>',
        'person'    => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        'plus'      => '<path d="M12 5v14M5 12h14"/>',
        'edit'      => '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/>',
        'trash'     => '<path d="M3 6h18M8 6V4a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v2M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/>',
        'search'    => '<circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/>',
        'diamond'   => '<path d="M6 3h12l4 6-10 12L2 9z"/><path d="M2 9h20M12 21 8 9l4-6 4 6z"/>',
    ];
    $p = $paths[$name] ?? '';
    return '<svg class="sp-icon" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" '
         . 'stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
}