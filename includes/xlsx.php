<?php
/**
 * Pembaca & penulis XLSX minimal — PHP murni (ZipArchive + SimpleXML), tanpa Composer.
 * - xlsxTersedia()            : true bila ekstensi zip tersedia di server
 * - xlsxBaca($path)           : baca sheet pertama => [nomorBaris => array sel string] (baris kosong dilewati)
 * - xlsxTulis($sheets)        : kembalikan isi file .xlsx (string biner)
 * - kirimTabel($nama,$sheets) : unduh .xlsx; bila zip tidak ada otomatis jatuh ke .csv
 *
 * Format $sheets: [ ['nama' => 'Rekap', 'lebar' => [30,12,...],
 *                    'baris' => [ [sel,sel,...], ... ],
 *                    'gaya'  => [ indeksBaris => 'judul'|'kepala'|'total'|'tebal' ] ] ]
 * Sel angka dikirim sebagai int/float, selain itu dianggap teks.
 */

function xlsxTersedia(): bool
{
    return class_exists('ZipArchive');
}

/** Huruf kolom (0 => A) */
function xlsxKolom(int $i): string
{
    $s = '';
    for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
        $s = chr(65 + ($i - 1) % 26) . $s;
    }
    return $s;
}

function xlsxEsc($v): string
{
    $v = preg_replace('/[^\x09\x0A\x0D\x20-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', (string)$v);
    return htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

/** Serial tanggal Excel => Y-m-d (batas wajar 1990–2100) */
function xlsxSerialKeTanggal(float $serial): ?string
{
    if ($serial < 32874 || $serial > 73415) return null;
    $ts = (int)round(($serial - 25569) * 86400);
    return gmdate('Y-m-d', $ts);
}

function xlsxBaca(string $path): array
{
    if (!xlsxTersedia()) {
        throw new RuntimeException('Ekstensi zip PHP tidak aktif; gunakan file CSV.');
    }
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        throw new RuntimeException('File Excel tidak dapat dibuka (bukan .xlsx yang valid).');
    }

    // Shared strings
    $shared = [];
    $ss = $zip->getFromName('xl/sharedStrings.xml');
    if ($ss !== false) {
        $x = @simplexml_load_string($ss);
        if ($x) {
            foreach ($x->si as $si) {
                if (isset($si->t)) {
                    $shared[] = (string)$si->t;
                } else {
                    $t = '';
                    foreach ($si->r as $r) $t .= (string)$r->t;
                    $shared[] = $t;
                }
            }
        }
    }

    // Cari sheet pertama lewat workbook.xml + rels
    $target = 'xl/worksheets/sheet1.xml';
    $wb = $zip->getFromName('xl/workbook.xml');
    $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');
    if ($wb !== false && $rels !== false) {
        $w = @simplexml_load_string($wb);
        $r = @simplexml_load_string($rels);
        if ($w && $r && isset($w->sheets->sheet[0])) {
            $rid = (string)$w->sheets->sheet[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')->id;
            foreach ($r->Relationship as $rel) {
                if ((string)$rel['Id'] === $rid) {
                    $t = (string)$rel['Target'];
                    $target = 'xl/' . ltrim(preg_replace('#^/?xl/#', '', $t), '/');
                    break;
                }
            }
        }
    }
    $sheetXml = $zip->getFromName($target);
    $zip->close();
    if ($sheetXml === false) {
        throw new RuntimeException('Sheet pertama pada file Excel tidak ditemukan.');
    }
    $sx = @simplexml_load_string($sheetXml);
    if (!$sx || !isset($sx->sheetData)) {
        throw new RuntimeException('Isi sheet Excel tidak dapat dibaca.');
    }

    $rows = [];
    foreach ($sx->sheetData->row as $row) {
        $baris = [];
        foreach ($row->c as $c) {
            $ref = (string)$c['r'];
            $huruf = preg_replace('/\d+/', '', $ref);
            $idx = 0;
            for ($k = 0, $n = strlen($huruf); $k < $n; $k++) $idx = $idx * 26 + (ord($huruf[$k]) - 64);
            $idx--;
            $tipe = (string)$c['t'];
            if ($tipe === 's') {
                $val = $shared[(int)$c->v] ?? '';
            } elseif ($tipe === 'inlineStr') {
                $val = isset($c->is->t) ? (string)$c->is->t : '';
                if ($val === '' && isset($c->is->r)) {
                    foreach ($c->is->r as $rr) $val .= (string)$rr->t;
                }
            } elseif ($tipe === 'd') {
                $val = substr((string)$c->v, 0, 10);   // tanggal ISO 8601
            } else {
                $val = (string)$c->v;
            }
            // Penanda tanggal: sel bergaya tanggal diberi awalan agar bisa dikonversi
            $baris[$idx] = $val;
        }
        if ($baris) {
            $maks = max(array_keys($baris));
            $lengkap = [];
            for ($i = 0; $i <= $maks; $i++) $lengkap[] = isset($baris[$i]) ? trim($baris[$i]) : '';
            if (!array_filter($lengkap, function ($c) { return $c !== ''; })) continue;   // baris kosong
            $noBaris = (int)$row['r'];
            if ($noBaris < 1) $noBaris = count($rows) + 1;
            $rows[$noBaris] = $lengkap;                                                    // kunci = nomor baris di Excel
        }
    }
    return $rows;
}

function xlsxTulis(array $sheets): string
{
    if (!xlsxTersedia()) {
        throw new RuntimeException('Ekstensi zip PHP tidak aktif.');
    }
    $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::OVERWRITE);

    $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
    $wbSheets = '';
    $wbRels = '';
    foreach ($sheets as $i => $sh) {
        $n = $i + 1;
        $ct .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        $nama = mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', $sh['nama'] ?? 'Sheet' . $n), 0, 31);
        $wbSheets .= '<sheet name="' . xlsxEsc($nama) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
        $wbRels .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
    }
    $ct .= '</Types>';
    $wbRels .= '<Relationship Id="rId' . (count($sheets) + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

    $zip->addFromString('[Content_Types].xml', $ct);
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $wbSheets . '</sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $wbRels . '</Relationships>');

    // Gaya: 0 biasa, 1 judul, 2 kepala tabel, 3 total/tebal, 4 teks tebal tanpa isi
    $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<fonts count="4"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="14"/><color rgb="FF12284A"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
        . '<fills count="4"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF1C3F73"/><bgColor indexed="64"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFE8EDF4"/><bgColor indexed="64"/></patternFill></fill></fills>'
        . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left style="thin"><color rgb="FFBFC8D6"/></left><right style="thin"><color rgb="FFBFC8D6"/></right><top style="thin"><color rgb="FFBFC8D6"/></top><bottom style="thin"><color rgb="FFBFC8D6"/></bottom><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="5"><xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1"/>'
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        . '<xf numFmtId="0" fontId="2" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
        . '<xf numFmtId="0" fontId="3" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>'
        . '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
        . '</styleSheet>');

    $peta = ['biasa' => 0, 'judul' => 1, 'kepala' => 2, 'total' => 3, 'tebal' => 4];
    foreach ($sheets as $i => $sh) {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
        if (!empty($sh['lebar'])) {
            $xml .= '<cols>';
            foreach ($sh['lebar'] as $k => $w) {
                $xml .= '<col min="' . ($k + 1) . '" max="' . ($k + 1) . '" width="' . (float)$w . '" customWidth="1"/>';
            }
            $xml .= '</cols>';
        }
        $xml .= '<sheetData>';
        foreach ($sh['baris'] as $r => $baris) {
            $gaya = $peta[$sh['gaya'][$r] ?? 'biasa'] ?? 0;
            $xml .= '<row r="' . ($r + 1) . '">';
            foreach ($baris as $c => $v) {
                $ref = xlsxKolom($c) . ($r + 1);
                if ($v === null || $v === '') {
                    $xml .= '<c r="' . $ref . '" s="' . ($gaya === 1 || $gaya === 4 ? $gaya : $gaya) . '"/>';
                } elseif ((is_int($v) || is_float($v)) && is_finite((float)$v)) {
                    $xml .= '<c r="' . $ref . '" s="' . $gaya . '"><v>' . $v . '</v></c>';
                } else {
                    $xml .= '<c r="' . $ref . '" s="' . $gaya . '" t="inlineStr"><is><t xml:space="preserve">' . xlsxEsc($v) . '</t></is></c>';
                }
            }
            $xml .= '</row>';
        }
        $xml .= '</sheetData></worksheet>';
        $zip->addFromString('xl/worksheets/sheet' . ($i + 1) . '.xml', $xml);
    }
    $zip->close();
    $isi = (string)file_get_contents($tmp);
    @unlink($tmp);
    return $isi;
}

/** Unduh tabel: .xlsx bila memungkinkan, jika tidak .csv (UTF-8 BOM) */
function kirimTabel(string $namaFile, array $sheets): void
{
    $namaFile = preg_replace('/[^A-Za-z0-9_\-]/', '_', $namaFile);
    // Buang keluaran yang sudah tertampung (notice/warning PHP, spasi, BOM) agar berkas unduhan tidak rusak
    while (ob_get_level() > 0) { @ob_end_clean(); }
    @ini_set('display_errors', '0');
    if (xlsxTersedia()) {
        $bin = xlsxTulis($sheets);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $namaFile . '.xlsx"');
        header('Content-Length: ' . strlen($bin));
        header('Cache-Control: private, max-age=0');
        echo $bin;
        exit;
    }
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $namaFile . '.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    foreach ($sheets[0]['baris'] as $b) fputcsv($out, array_map('strval', $b), ';');
    fclose($out);
    exit;
}
