<?php
/**
 * PUSPITA - penulis PDF ringan (tanpa library / Composer).
 * Mendukung: teks Helvetica (reguler & tebal, WinAnsi), garis, kotak, tabel dengan pembungkus teks
 * dan pengulangan judul kolom antarhalaman, gambar JPEG (dan PNG tanpa alpha), nomor halaman.
 * Kompatibel PHP 7.2+ (butuh ekstensi mbstring; zlib opsional untuk kompresi).
 */
class PuspitaPdf
{
    const W = 595.28;   // A4 portrait (pt)
    const H = 841.89;

    public $mL = 42, $mR = 42, $mT = 42, $mB = 54;

    private $pages = [];
    private $cur = -1;
    private $y = 0.0;
    private $images = [];
    private $footerKiri = '';
    private $judul = '';
    private $pengarang = '';
    private $lebar = [];

    private static $WH = [278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500,334,260,334,584,761,556,0,222,556,333,1000,556,556,333,1000,667,333,1000,0,611,0,0,222,222,333,333,350,556,1000,333,1000,500,333,944,0,500,667,278,333,556,556,556,556,260,556,333,737,370,556,584,333,737,333,400,584,333,333,333,556,537,278,333,333,365,556,834,834,834,611,667,667,667,667,667,667,1000,722,667,667,667,667,278,278,278,278,722,722,778,778,778,778,778,584,778,722,722,722,722,667,667,611,556,556,556,556,556,556,889,500,556,556,556,556,278,278,278,278,556,556,556,556,556,556,556,584,611,556,556,556,556,500,556,500];
    private static $WB = [278,333,474,556,556,889,722,238,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,333,333,584,584,584,611,975,722,722,722,722,667,611,778,722,278,556,722,611,833,722,778,667,778,722,667,611,722,667,944,667,667,611,333,278,333,584,556,333,556,611,556,611,556,333,611,611,278,278,556,278,889,611,611,611,611,389,556,333,611,556,778,556,556,500,389,280,389,584,761,556,0,278,556,500,1000,556,556,333,1000,667,333,1000,0,611,0,0,278,278,500,500,350,556,1000,333,1000,556,333,944,0,500,667,278,333,556,556,556,556,280,556,333,737,370,556,584,333,737,333,400,584,333,333,333,611,556,278,333,333,365,556,834,834,834,611,722,722,722,722,722,722,1000,722,667,667,667,667,278,278,278,278,722,722,778,778,778,778,778,584,778,722,722,722,722,667,667,611,556,556,556,556,556,556,889,556,556,556,556,556,278,278,278,278,611,611,611,611,611,611,611,584,611,611,611,611,611,556,611,556];

    public function __construct(string $judul = '', string $pengarang = '', string $footerKiri = '')
    {
        $this->judul = $judul;
        $this->pengarang = $pengarang;
        $this->footerKiri = $footerKiri;
        $this->addPage();
    }

    /* ---------- dasar ---------- */
    public static function enc(string $s): string
    {
        $s = str_replace(["\u{2013}", "\u{2014}", "\u{2018}", "\u{2019}", "\u{201C}", "\u{201D}", "\u{2022}", "\u{00A0}", "\u{2192}"],
                         ['-', "\u{2014}", "'", "'", '"', '"', "\u{2022}", ' ', '->'], $s);
        $r = @mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
        return $r === false ? $s : (string)$r;
    }

    private static function esc(string $s): string
    {
        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', '', ' '], $s);
    }

    private static function f(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.') ?: '0';
    }

    public function addPage(): void
    {
        $this->pages[] = '';
        $this->cur = count($this->pages) - 1;
        $this->y = $this->mT;
    }

    public function y(): float { return $this->y; }
    public function setY(float $y): void { $this->y = $y; }
    public function isiLebar(): float { return self::W - $this->mL - $this->mR; }

    /** Pastikan masih ada ruang $h pt; bila tidak, pindah halaman. true bila pindah halaman. */
    public function ensure(float $h): bool
    {
        if ($this->y + $h > self::H - $this->mB) {
            $this->addPage();
            return true;
        }
        return false;
    }

    public function textWidth(string $utf8, float $size, bool $bold = false): float
    {
        $t = self::enc($utf8);
        $tbl = $bold ? self::$WB : self::$WH;
        $w = 0;
        $n = strlen($t);
        for ($i = 0; $i < $n; $i++) {
            $c = ord($t[$i]) - 32;
            $w += ($c >= 0 && isset($tbl[$c])) ? $tbl[$c] : 556;
        }
        return $w * $size / 1000;
    }

    /** Pecah teks menjadi baris-baris selebar $maxW */
    public function wrap(string $utf8, float $size, bool $bold, float $maxW): array
    {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $utf8) as $para) {
            $kata = preg_split('/\s+/u', trim($para), -1, PREG_SPLIT_NO_EMPTY);
            if (!$kata) { $out[] = ''; continue; }
            $baris = '';
            foreach ($kata as $k) {
                // kata yang lebih panjang dari kolom dipotong paksa
                while ($this->textWidth($k, $size, $bold) > $maxW && mb_strlen($k) > 1) {
                    $potong = $k;
                    while (mb_strlen($potong) > 1 && $this->textWidth($potong, $size, $bold) > $maxW) $potong = mb_substr($potong, 0, -1);
                    if ($baris !== '') { $out[] = $baris; $baris = ''; }
                    $out[] = $potong;
                    $k = mb_substr($k, mb_strlen($potong));
                }
                $coba = $baris === '' ? $k : $baris . ' ' . $k;
                if ($baris !== '' && $this->textWidth($coba, $size, $bold) > $maxW) { $out[] = $baris; $baris = $k; }
                else $baris = $coba;
            }
            $out[] = $baris;
        }
        return $out;
    }

    private function warna(?array $c, bool $fill): string
    {
        if (!$c) return '';
        return self::f($c[0] / 255) . ' ' . self::f($c[1] / 255) . ' ' . self::f($c[2] / 255) . ($fill ? ' rg ' : ' RG ');
    }

    /** Teks satu baris pada koordinat (x, yAtas) dengan ratakan L/C/R dalam lebar $w */
    public function textAt(float $x, float $yAtas, string $s, float $size = 9, bool $bold = false, string $align = 'L', ?float $w = null, ?array $color = null): void
    {
        $tw = $this->textWidth($s, $size, $bold);
        if ($w !== null) {
            if ($align === 'R') $x += $w - $tw;
            elseif ($align === 'C') $x += ($w - $tw) / 2;
        }
        $py = self::H - $yAtas - $size * 0.80;
        $this->pages[$this->cur] .= 'BT ' . $this->warna($color ?: [0, 0, 0], true) . '/' . ($bold ? 'F2' : 'F1') . ' ' . self::f($size)
            . ' Tf ' . self::f($x) . ' ' . self::f($py) . ' Td (' . self::esc(self::enc($s)) . ') Tj ET' . "\n";
    }

    public function rect(float $x, float $yAtas, float $w, float $h, ?array $fill = null, ?array $stroke = null, float $lw = 0.5): void
    {
        $op = $fill && $stroke ? 'B' : ($fill ? 'f' : 'S');
        $this->pages[$this->cur] .= $this->warna($fill, true) . $this->warna($stroke, false) . self::f($lw) . ' w '
            . self::f($x) . ' ' . self::f(self::H - $yAtas - $h) . ' ' . self::f($w) . ' ' . self::f($h) . ' re ' . $op . "\n";
    }

    public function line(float $x1, float $y1, float $x2, float $y2, array $rgb = [0, 0, 0], float $lw = 0.5): void
    {
        $this->pages[$this->cur] .= $this->warna($rgb, false) . self::f($lw) . ' w '
            . self::f($x1) . ' ' . self::f(self::H - $y1) . ' m ' . self::f($x2) . ' ' . self::f(self::H - $y2) . " l S\n";
    }

    /* ---------- gambar ---------- */
    private function muatGambar(string $path): ?array
    {
        if (!is_file($path)) return null;
        $info = @getimagesize($path);
        if (!$info) return null;
        $data = (string)file_get_contents($path);
        if ($info[2] === IMAGETYPE_JPEG) {
            $ch = $info['channels'] ?? 3;
            return ['w' => $info[0], 'h' => $info[1], 'cs' => $ch == 1 ? '/DeviceGray' : ($ch == 4 ? '/DeviceCMYK' : '/DeviceRGB'),
                    'bpc' => 8, 'filter' => '/DCTDecode', 'data' => $data, 'parms' => '', 'cmyk' => $ch == 4];
        }
        if ($info[2] === IMAGETYPE_PNG && function_exists('imagecreatefrompng')) {   // PNG -> JPEG latar putih (butuh GD)
            $im = @imagecreatefrompng($path);
            if ($im) {
                $w = imagesx($im); $h = imagesy($im);
                $kanvas = imagecreatetruecolor($w, $h);
                imagefill($kanvas, 0, 0, imagecolorallocate($kanvas, 255, 255, 255));
                imagecopy($kanvas, $im, 0, 0, 0, 0, $w, $h);
                ob_start(); imagejpeg($kanvas, null, 90); $jpg = (string)ob_get_clean();
                return ['w' => $w, 'h' => $h, 'cs' => '/DeviceRGB', 'bpc' => 8, 'filter' => '/DCTDecode', 'data' => $jpg, 'parms' => '', 'cmyk' => false];
            }
        }
        if ($info[2] === IMAGETYPE_PNG) {                                              // PNG tanpa GD: hanya RGB/gray 8-bit tanpa alpha & interlace
            if (strlen($data) < 33 || ord($data[24]) !== 8 || ord($data[28]) !== 0) return null;
            $tipe = ord($data[25]);
            if ($tipe !== 2 && $tipe !== 0) return null;
            $idat = '';
            $pos = 8;
            while ($pos + 8 <= strlen($data)) {
                $len = unpack('N', substr($data, $pos, 4))[1];
                $nama = substr($data, $pos + 4, 4);
                if ($nama === 'IDAT') $idat .= substr($data, $pos + 8, $len);
                if ($nama === 'IEND') break;
                $pos += 12 + $len;
            }
            $kanal = $tipe === 2 ? 3 : 1;
            return ['w' => $info[0], 'h' => $info[1], 'cs' => $kanal === 3 ? '/DeviceRGB' : '/DeviceGray', 'bpc' => 8, 'filter' => '/FlateDecode',
                    'data' => $idat, 'parms' => '/DecodeParms << /Predictor 15 /Colors ' . $kanal . ' /BitsPerComponent 8 /Columns ' . $info[0] . ' >>', 'cmyk' => false];
        }
        return null;
    }

    /** Sisipkan gambar; kembalikan [lebar, tinggi] yang dipakai atau null bila gagal. Skala menjaga rasio dalam kotak $maxW x $maxH. */
    public function image(string $path, float $x, float $yAtas, float $maxW, float $maxH): ?array
    {
        $g = $this->muatGambar($path);
        if (!$g) return null;
        $skala = min($maxW / $g['w'], $maxH / $g['h']);
        $w = $g['w'] * $skala; $h = $g['h'] * $skala;
        $nama = 'Im' . (count($this->images) + 1);
        $this->images[$nama] = $g;
        $this->pages[$this->cur] .= 'q ' . self::f($w) . ' 0 0 ' . self::f($h) . ' ' . self::f($x) . ' ' . self::f(self::H - $yAtas - $h) . ' cm /' . $nama . " Do Q\n";
        return [$w, $h];
    }

    /* ---------- blok teks ---------- */
    public function paragraph(string $s, float $size = 9, bool $bold = false, string $align = 'L', float $gap = 6, ?array $color = null): void
    {
        $lh = $size * 1.35;
        $lines = $this->wrap($s, $size, $bold, $this->isiLebar());
        foreach ($lines as $ln) {
            $this->ensure($lh);
            $this->textAt($this->mL, $this->y, $ln, $size, $bold, $align, $this->isiLebar(), $color);
            $this->y += $lh;
        }
        $this->y += $gap;
    }

    public function heading(string $s, float $size = 10.5): void
    {
        $this->ensure($size * 1.35 + 70);   // jangan tinggalkan judul sendirian di dasar halaman
        $this->textAt($this->mL, $this->y, $s, $size, true, 'L', null, [31, 61, 115]);
        $this->y += $size * 1.35 + 2;
        $this->line($this->mL, $this->y, self::W - $this->mR, $this->y, [184, 137, 43], 0.8);
        $this->y += 6;
    }

    /**
     * Tabel. $head = [judul kolom]; $rows = [ ['cells'=>[...], 'type'=>'normal|grp|total'] atau array sel langsung ];
     * sel boleh string atau ['t'=>teks,'c'=>[r,g,b],'b'=>true]. $widths = bobot kolom (dinormalkan ke lebar halaman).
     */
    public function table(array $head, array $rows, array $widths, array $aligns = [], float $size = 8.5): void
    {
        $tot = array_sum($widths);
        $kolom = [];
        foreach ($widths as $w) $kolom[] = $w / $tot * $this->isiLebar();
        $pad = 4.0;
        $lh = $size * 1.3;
        $navy = [31, 61, 115];

        $gambarHead = function () use ($head, $kolom, $aligns, $size, $pad, $lh, $navy) {
            $maks = 1;
            $per = [];
            foreach ($head as $i => $t) { $per[$i] = $this->wrap((string)$t, $size, true, $kolom[$i] - 2 * $pad); $maks = max($maks, count($per[$i])); }
            $h = $maks * $lh + 2 * $pad - 1;
            $this->ensure($h + 24);
            $x = $this->mL;
            foreach ($head as $i => $t) {
                $this->rect($x, $this->y, $kolom[$i], $h, $navy, null);
                $al = $aligns[$i] ?? 'L';
                foreach ($per[$i] as $k => $ln) {
                    $this->textAt($x + $pad, $this->y + $pad - 1 + $k * $lh, $ln, $size, true, $al, $kolom[$i] - 2 * $pad, [255, 255, 255]);
                }
                $x += $kolom[$i];
            }
            $this->y += $h;
        };
        $gambarHead();

        $nomor = 0;
        foreach ($rows as $row) {
            $cells = isset($row['cells']) ? $row['cells'] : $row;
            $tipe = isset($row['cells']) ? ($row['type'] ?? 'normal') : 'normal';
            $tebalBaris = ($tipe === 'grp' || $tipe === 'total');
            $per = []; $maks = 1;
            foreach ($cells as $i => $c) {
                $teks = is_array($c) ? (string)$c['t'] : (string)$c;
                $tb = $tebalBaris || (is_array($c) && !empty($c['b']));
                $per[$i] = [$this->wrap($teks, $size, $tb, ($kolom[$i] ?? 40) - 2 * $pad), $tb, is_array($c) ? ($c['c'] ?? null) : null];
                $maks = max($maks, count($per[$i][0]));
            }
            $h = $maks * $lh + 2 * $pad - 1;
            if ($this->ensure($h)) $gambarHead();
            $latar = $tipe === 'total' ? [232, 237, 247] : ($tipe === 'grp' ? [253, 243, 220] : (($nomor % 2) ? [246, 248, 252] : null));
            $x = $this->mL;
            foreach ($cells as $i => $c) {
                if ($latar) $this->rect($x, $this->y, $kolom[$i], $h, $latar, null);
                $al = $aligns[$i] ?? 'L';
                foreach ($per[$i][0] as $k => $ln) {
                    $this->textAt($x + $pad, $this->y + $pad - 1 + $k * $lh, $ln, $size, $per[$i][1], $al, $kolom[$i] - 2 * $pad, $per[$i][2]);
                }
                $x += $kolom[$i];
            }
            $this->line($this->mL, $this->y + $h, self::W - $this->mR, $this->y + $h, $tipe === 'total' ? [31, 61, 115] : [214, 220, 232], $tipe === 'total' ? 0.8 : 0.4);
            $this->y += $h;
            $nomor++;
        }
        $this->y += 10;
    }

    /* ---------- keluaran ---------- */
    private function build(): string
    {
        $n = count($this->pages);
        // footer: garis, teks kiri, "Halaman x / n"
        foreach ($this->pages as $i => $isi) {
            $this->cur = $i;
            $yy = self::H - $this->mB + 14;
            $this->line($this->mL, $yy, self::W - $this->mR, $yy, [200, 205, 215], 0.5);
            $this->textAt($this->mL, $yy + 5, $this->footerKiri, 7.5, false, 'L', null, [110, 118, 135]);
            $this->textAt($this->mL, $yy + 5, 'Halaman ' . ($i + 1) . ' / ' . $n, 7.5, false, 'R', $this->isiLebar(), [110, 118, 135]);
        }
        $zlib = function_exists('gzcompress');
        $obj = [];                        // indeks 1.. => isi objek
        $obj[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $obj[2] = '';                     // diisi setelah halaman dibuat
        $obj[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $obj[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $next = 5;
        $imgRef = [];
        foreach ($this->images as $nama => $g) {
            $d = $g['data'];
            $dict = '<< /Type /XObject /Subtype /Image /Width ' . $g['w'] . ' /Height ' . $g['h'] . ' /ColorSpace ' . $g['cs']
                  . ' /BitsPerComponent ' . $g['bpc'] . ' /Filter ' . $g['filter'] . ' ' . $g['parms'] . ($g['cmyk'] ? ' /Decode [1 0 1 0 1 0 1 0]' : '') . ' /Length ' . strlen($d) . ' >>';
            $obj[$next] = $dict . "\nstream\n" . $d . "\nendstream";
            $imgRef[$nama] = $next;
            $next++;
        }
        $kids = [];
        foreach ($this->pages as $isi) {
            $stream = $zlib ? gzcompress($isi, 6) : $isi;
            $obj[$next] = '<< /Length ' . strlen($stream) . ($zlib ? ' /Filter /FlateDecode' : '') . " >>\nstream\n" . $stream . "\nendstream";
            $cid = $next++;
            $xo = '';
            foreach ($imgRef as $nama => $rid) $xo .= '/' . $nama . ' ' . $rid . ' 0 R ';
            $obj[$next] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::f(self::W) . ' ' . self::f(self::H) . '] /Contents ' . $cid
                        . ' 0 R /Resources << /Font << /F1 3 0 R /F2 4 0 R >>' . ($xo ? ' /XObject << ' . $xo . '>>' : '') . ' >> >>';
            $kids[] = $next . ' 0 R';
            $next++;
        }
        $obj[2] = '<< /Type /Pages /Count ' . count($kids) . ' /Kids [' . implode(' ', $kids) . '] >>';
        $utf16 = function ($s) { return '<FEFF' . strtoupper(bin2hex((string)mb_convert_encoding($s, 'UTF-16BE', 'UTF-8'))) . '>'; };
        $obj[$next] = '<< /Title ' . $utf16($this->judul) . ' /Author ' . $utf16($this->pengarang) . ' /Producer (PUSPITA) /CreationDate (D:' . date('YmdHis') . ') >>';
        $infoId = $next;

        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $off = [];
        ksort($obj);
        foreach ($obj as $id => $isi) {
            $off[$id] = strlen($out);
            $out .= $id . " 0 obj\n" . $isi . "\nendobj\n";
        }
        $xref = strlen($out);
        $maks = max(array_keys($obj));
        $out .= "xref\n0 " . ($maks + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= $maks; $i++) $out .= sprintf("%010d 00000 n \n", $off[$i] ?? 0);
        $out .= "trailer\n<< /Size " . ($maks + 1) . ' /Root 1 0 R /Info ' . $infoId . " 0 R >>\nstartxref\n" . $xref . "\n%%EOF";
        return $out;
    }

    /** Kirim sebagai unduhan dan hentikan skrip */
    public function download(string $namaFile): void
    {
        $bin = $this->build();
        while (ob_get_level() > 0) { @ob_end_clean(); }
        @ini_set('display_errors', '0');
        $namaFile = preg_replace('/[^A-Za-z0-9_\-]/', '_', $namaFile) . '.pdf';
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $namaFile . '"');
        header('Content-Length: ' . strlen($bin));
        header('Cache-Control: private, max-age=0, must-revalidate');
        echo $bin;
        exit;
    }

    public function toString(): string { return $this->build(); }
}
