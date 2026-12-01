<?php
/**
 * PUSPITA — pengirim email SMTP ringan (tanpa library / Composer).
 * Mendukung SSL (port 465), STARTTLS (port 587), atau tanpa enkripsi; autentikasi AUTH LOGIN / PLAIN.
 * Konfigurasi ada di config/mail.php.
 */
class PuspitaMailer
{
    private $sock = null;

    /** true bila kredensial di config/mail.php sudah diganti dari nilai contoh */
    public static function dikonfigurasi(): bool
    {
        return defined('MAIL_USERNAME') && defined('MAIL_PASSWORD')
            && MAIL_USERNAME !== '' && MAIL_PASSWORD !== ''
            && stripos(MAIL_USERNAME, 'GANTI') === false && stripos(MAIL_PASSWORD, 'GANTI') === false;
    }

    private static function header(string $s): string
    {
        return trim(str_replace(["\r", "\n"], ' ', $s));
    }

    private static function encKepala(string $s): string
    {
        $s = self::header($s);
        return preg_match('/^[\x20-\x7E]*$/', $s) ? $s : '=?UTF-8?B?' . base64_encode($s) . '?=';
    }

    private function debug(string $arah, string $baris): void
    {
        if (defined('MAIL_DEBUG') && MAIL_DEBUG) error_log('PUSPITA SMTP ' . $arah . ' ' . rtrim($baris));
    }

    private function baca(): array
    {
        $kode = ''; $teks = '';
        while (($ln = fgets($this->sock, 1024)) !== false) {
            $this->debug('<', $ln);
            $teks .= $ln;
            $kode = substr($ln, 0, 3);
            if (strlen($ln) < 4 || $ln[3] === ' ') break;     // baris terakhir balasan
        }
        return [$kode, trim($teks)];
    }

    private function perintah(string $cmd, array $harap, bool $rahasia = false): string
    {
        fwrite($this->sock, $cmd . "\r\n");
        $this->debug('>', $rahasia ? '(rahasia)' : $cmd);
        [$kode, $teks] = $this->baca();
        if (!in_array($kode, $harap, true)) throw new RuntimeException('SMTP menolak "' . ($rahasia ? 'AUTH' : strtok($cmd, ' ')) . '": ' . $teks);
        return $teks;
    }

    /** Kirim email multipart (teks + HTML). Mengembalikan [bool berhasil, string pesan galat] */
    public function kirim(string $ke, string $namaKe, string $subjek, string $html, string $teks): array
    {
        try {
            if (!self::dikonfigurasi()) throw new RuntimeException('Email belum dikonfigurasi (config/mail.php).');
            if (!filter_var($ke, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Alamat tujuan tidak valid.');

            $secure = defined('MAIL_SECURE') ? strtolower((string)MAIL_SECURE) : 'tls';
            $verify = !defined('MAIL_VERIFY_TLS') || MAIL_VERIFY_TLS;
            $ctx = stream_context_create(['ssl' => ['verify_peer' => $verify, 'verify_peer_name' => $verify, 'allow_self_signed' => !$verify]]);
            $remote = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . MAIL_HOST . ':' . (int)MAIL_PORT;
            $this->sock = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
            if (!$this->sock) throw new RuntimeException("Tidak dapat terhubung ke {$remote}: {$errstr} ({$errno})");
            stream_set_timeout($this->sock, 20);

            [$kode, $teksSambut] = $this->baca();
            if ($kode !== '220') throw new RuntimeException('Sambutan SMTP tidak dikenal: ' . $teksSambut);

            $nama = preg_replace('/[^A-Za-z0-9.\-]/', '', (string)gethostname()) ?: 'localhost';
            $this->perintah('EHLO ' . $nama, ['250']);
            if ($secure === 'tls') {
                $this->perintah('STARTTLS', ['220']);
                $metode = STREAM_CRYPTO_METHOD_TLS_CLIENT;
                if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) $metode |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
                if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) $metode |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
                if (!@stream_socket_enable_crypto($this->sock, true, $metode)) throw new RuntimeException('Negosiasi TLS gagal (periksa MAIL_SECURE / MAIL_PORT / sertifikat).');
                $this->perintah('EHLO ' . $nama, ['250']);
            }

            $this->perintah('AUTH LOGIN', ['334']);
            $this->perintah(base64_encode(MAIL_USERNAME), ['334'], true);
            $this->perintah(base64_encode(MAIL_PASSWORD), ['235'], true);

            $dari = defined('MAIL_FROM_EMAIL') && filter_var(MAIL_FROM_EMAIL, FILTER_VALIDATE_EMAIL) ? MAIL_FROM_EMAIL : MAIL_USERNAME;
            $this->perintah('MAIL FROM:<' . $dari . '>', ['250']);
            $this->perintah('RCPT TO:<' . $ke . '>', ['250', '251']);
            $this->perintah('DATA', ['354']);

            $batas = 'puspita_' . bin2hex(random_bytes(8));
            $domain = substr(strrchr($dari, '@'), 1) ?: 'localhost';
            $pesan  = 'Date: ' . date('r') . "\r\n"
                    . 'From: ' . self::encKepala(defined('MAIL_FROM_NAME') ? MAIL_FROM_NAME : 'PUSPITA') . ' <' . $dari . ">\r\n"
                    . 'To: ' . ($namaKe !== '' ? self::encKepala($namaKe) . ' ' : '') . '<' . $ke . ">\r\n"
                    . 'Subject: ' . self::encKepala($subjek) . "\r\n"
                    . 'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $domain . ">\r\n"
                    . "MIME-Version: 1.0\r\n"
                    . 'Content-Type: multipart/alternative; boundary="' . $batas . "\"\r\n\r\n"
                    . '--' . $batas . "\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                    . chunk_split(base64_encode($teks), 76, "\r\n")
                    . '--' . $batas . "\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                    . chunk_split(base64_encode($html), 76, "\r\n")
                    . '--' . $batas . "--\r\n";
            $pesan = preg_replace('/^\./m', '..', $pesan);          // dot-stuffing
            fwrite($this->sock, $pesan . "\r\n.\r\n");
            [$kode, $balas] = $this->baca();
            if ($kode !== '250') throw new RuntimeException('Pesan ditolak server: ' . $balas);
            @fwrite($this->sock, "QUIT\r\n");
            fclose($this->sock);
            return [true, ''];
        } catch (Throwable $e) {
            if (is_resource($this->sock)) @fclose($this->sock);
            return [false, $e->getMessage()];
        }
    }
}

/** Alamat dasar aplikasi (tanpa garis miring akhir), untuk tautan di email */
function urlAplikasi(): string
{
    if (defined('APP_URL') && APP_URL !== '') return rtrim((string)APP_URL, '/');
    $skema = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    if (!preg_match('/^[A-Za-z0-9.\-\[\]:]+$/', $host)) $host = 'localhost';
    $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
    return $skema . '://' . $host . $dir;
}

/** Kirim email tautan reset password. Mengembalikan [bool, galat] */
function kirimEmailReset(array $user, string $token, string $namaInstansi): array
{
    $tautan = urlAplikasi() . '/reset-password.php?token=' . $token;
    $menit = defined('RESET_TOKEN_MENIT') ? (int)RESET_TOKEN_MENIT : 60;
    $sapa = $user['nama_lengkap'] !== '' ? $user['nama_lengkap'] : $user['username'];
    $h = static function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };

    $teks = "Yth. {$sapa},\n\nKami menerima permintaan untuk mengatur ulang password akun PUSPITA Anda (username: {$user['username']}).\n\n"
          . "Buka tautan berikut untuk membuat password baru (berlaku {$menit} menit, hanya dapat dipakai satu kali):\n{$tautan}\n\n"
          . "Jika Anda tidak merasa meminta ini, abaikan email ini; password Anda tidak berubah.\n\n{$namaInstansi}\nPUSPITA - Pusat Ukuran Statistik Pelayanan Informasi Tingkat Awal";
    $html = '<div style="font-family:Segoe UI,Arial,sans-serif;font-size:14px;color:#1a2433;max-width:520px">'
          . '<div style="border-top:4px solid #b8913a;background:#12284a;color:#fff;padding:16px 20px;font-size:16px;font-weight:700">PUSPITA</div>'
          . '<div style="border:1px solid #d5dbe4;border-top:0;padding:22px 20px">'
          . '<p>Yth. <strong>' . $h($sapa) . '</strong>,</p>'
          . '<p>Kami menerima permintaan untuk mengatur ulang password akun PUSPITA Anda (username: <strong>' . $h($user['username']) . '</strong>).</p>'
          . '<p style="margin:24px 0"><a href="' . $h($tautan) . '" style="background:#1c3f73;color:#fff;text-decoration:none;padding:12px 22px;border-radius:3px;font-weight:600;display:inline-block">Buat Password Baru</a></p>'
          . '<p style="font-size:12.5px;color:#5b6779">Tautan berlaku <strong>' . $menit . ' menit</strong> dan hanya dapat dipakai satu kali. Jika tombol tidak berfungsi, salin alamat ini ke browser:<br><span style="word-break:break-all">' . $h($tautan) . '</span></p>'
          . '<p style="font-size:12.5px;color:#5b6779">Jika Anda tidak merasa meminta ini, abaikan email ini. Password Anda tidak berubah.</p>'
          . '<hr style="border:0;border-top:1px solid #d5dbe4;margin:20px 0"><p style="font-size:12px;color:#8693a6">' . $h($namaInstansi) . '</p>'
          . '</div></div>';
    return (new PuspitaMailer())->kirim((string)$user['email'], (string)$sapa, 'Atur ulang password PUSPITA', $html, $teks);
}
