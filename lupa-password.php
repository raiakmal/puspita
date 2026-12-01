<?php
/**
 * Lupa password — meminta tautan reset lewat email.
 */
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/mail.php';
require_once __DIR__ . '/includes/mailer.php';
require_once __DIR__ . '/includes/auth_layout.php';

if (!empty($_SESSION['user_id'])) {
    header('Location: ganti-password.php');
    exit;
}

$pdo = getConnection();
$pesanOk = '';
$galat = '';
$input = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrfVerify();
    $input = trim((string)($_POST['identitas'] ?? ''));

    try {
        if (!PuspitaMailer::dikonfigurasi()) {
            $galat = 'Layanan email belum dikonfigurasi. Hubungi Administrator PMU untuk mengatur ulang password Anda.';
        } elseif ($input === '' || mb_strlen($input) > 100) {
            $galat = 'Masukkan username atau alamat email akun Anda.';
        } else {
            // Batas permintaan per IP: 5 permintaan / 15 menit
            $st = $pdo->prepare("SELECT COUNT(*) FROM log_aktivitas WHERE aktivitas = 'Permintaan reset password' AND ip_address = ? AND created_at > (NOW() - INTERVAL 15 MINUTE)");
            $st->execute([clientIp()]);
            if ((int)$st->fetchColumn() >= 5) {
                $galat = 'Terlalu banyak permintaan dari jaringan Anda. Coba lagi dalam 15 menit.';
            } else {
                // Cari akun: username persis, atau email (hanya bila tepat satu akun yang cocok)
                $user = null;
                $st = $pdo->prepare('SELECT id, username, nama_lengkap, email FROM users WHERE username = ? AND is_active = 1 LIMIT 1');
                $st->execute([$input]);
                $user = $st->fetch() ?: null;
                if (!$user && strpos($input, '@') !== false) {
                    $st = $pdo->prepare('SELECT id, username, nama_lengkap, email FROM users WHERE LOWER(email) = LOWER(?) AND is_active = 1 LIMIT 2');
                    $st->execute([$input]);
                    $hit = $st->fetchAll();
                    if (count($hit) === 1) $user = $hit[0];
                }

                $detail = 'Tidak ada akun yang cocok';
                if ($user && filter_var((string)$user['email'], FILTER_VALIDATE_EMAIL)) {
                    // Jeda 2 menit antar permintaan untuk akun yang sama
                    $st = $pdo->prepare('SELECT COUNT(*) FROM password_resets WHERE user_id = ? AND created_at > (NOW() - INTERVAL 2 MINUTE)');
                    $st->execute([$user['id']]);
                    if ((int)$st->fetchColumn() > 0) {
                        $detail = 'Username: ' . $user['username'] . ' (diabaikan: permintaan terlalu sering)';
                    } else {
                        $token = bin2hex(random_bytes(32));
                        $pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL')->execute([$user['id']]);
                        $pdo->prepare('INSERT INTO password_resets (user_id, token_hash, expires_at, ip_address) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL ? MINUTE), ?)')
                            ->execute([$user['id'], hash('sha256', $token), (int)RESET_TOKEN_MENIT, clientIp()]);
                        $profil = $pdo->query('SELECT nama_instansi FROM profil_instansi ORDER BY id LIMIT 1')->fetch();
                        [$ok, $err] = kirimEmailReset($user, $token, (string)($profil['nama_instansi'] ?? 'BPJS Kesehatan'));
                        $detail = 'Username: ' . $user['username'] . ($ok ? ' (email terkirim)' : ' (GAGAL kirim: ' . mb_substr($err, 0, 180) . ')');
                        if (!$ok) {
                            error_log('PUSPITA reset password email gagal: ' . $err);
                            // token yang tidak sempat terkirim dihapus agar pengguna bisa mencoba lagi tanpa menunggu jeda 2 menit
                            $pdo->prepare('DELETE FROM password_resets WHERE token_hash = ?')->execute([hash('sha256', $token)]);
                        }
                    }
                } elseif ($user) {
                    $detail = 'Username: ' . $user['username'] . ' (akun belum memiliki email)';
                }
                logAktivitas($pdo, $user ? (int)$user['id'] : null, 'Permintaan reset password', 'users', $detail);
                $pesanOk = 'Jika akun tersebut terdaftar dan memiliki alamat email, tautan untuk membuat password baru telah dikirim. '
                         . 'Periksa kotak masuk (dan folder spam) Anda. Tautan berlaku ' . (int)RESET_TOKEN_MENIT . ' menit.';
            }
        }
    } catch (PDOException $e) {
        error_log('PUSPITA lupa-password: ' . $e->getMessage());
        $galat = ($e->getCode() === '42S02')
            ? 'Fitur reset password belum aktif: tabel password_resets belum dibuat. Administrator perlu mengimpor database/migrasi_reset_password.sql.'
            : 'Terjadi kesalahan sistem. Silakan coba lagi nanti.';
    }
}

// Memanggil layout dengan judul dan subjudul yang diinginkan
authLayoutAwal('Lupa Password', 'Lupa Password', 'Masukkan username atau email akun Anda. Kami akan mengirim tautan untuk membuat password baru.');
?>

        <?php if ($galat !== ''): ?>
            <div class="alert" role="alert">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                <?= e($galat) ?>
            </div>
        <?php endif; ?>
        
        <?php if ($pesanOk !== ''): ?>
            <div class="notice" role="status"><?= e($pesanOk) ?></div>
        <?php else: ?>
        
        <form method="post" autocomplete="off">
            <?= csrfField() ?>
            <div class="field">
                <input class="input" type="text" id="identitas" name="identitas" value="<?= e($input) ?>" placeholder=" " maxlength="100" required autofocus>
                <label for="identitas">Username atau Email</label>
                <div class="hint">Email harus sudah tercatat pada akun Anda (diatur oleh Administrator).</div>
            </div>
            <button type="submit" class="submit">Kirim Tautan Reset</button>
        </form>
        
        <p class="help">Akun belum memiliki email? Hubungi Administrator PMU BPJS Kesehatan Cabang Tasikmalaya untuk mengatur ulang password Anda.</p>
        
        <?php endif; ?>
        
        <p class="linkback"><a href="login.php">&larr; Kembali ke halaman masuk</a></p>

<?php authLayoutAkhir(); ?>