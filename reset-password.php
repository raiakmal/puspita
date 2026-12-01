<?php
/**
 * Reset password — halaman tujuan tautan dari email.
 * Token divalidasi lewat hash SHA-256 di tabel password_resets: belum dipakai, belum kedaluwarsa, akun aktif.
 */
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/mail.php';
require_once __DIR__ . '/includes/auth_layout.php';

$pdo = getConnection();
$token = (string)($_POST['token'] ?? $_GET['token'] ?? '');
$token = preg_match('/^[a-f0-9]{64}$/', $token) ? $token : '';
$galat = [];
$baris = null;

try {
    if ($token !== '') {
        $st = $pdo->prepare('SELECT pr.id AS rid, u.id, u.username, u.nama_lengkap
                               FROM password_resets pr JOIN users u ON u.id = pr.user_id
                              WHERE pr.token_hash = ? AND pr.used_at IS NULL AND pr.expires_at > NOW() AND u.is_active = 1 LIMIT 1');
        $st->execute([hash('sha256', $token)]);
        $baris = $st->fetch() ?: null;
    }
} catch (PDOException $e) {
    error_log('PUSPITA reset-password: ' . $e->getMessage());
    $baris = null;
}

if ($baris && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrfVerify();
    $baru = (string)($_POST['password_baru'] ?? '');
    $ulang = (string)($_POST['password_ulang'] ?? '');
    if (strlen($baru) < 8) $galat[] = 'Password baru minimal 8 karakter.';
    if ($baru !== $ulang) $galat[] = 'Konfirmasi password tidak sama.';
    if (strcasecmp($baru, (string)$baris['username']) === 0) $galat[] = 'Password tidak boleh sama dengan username.';

    if (!$galat) {
        try {
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE users SET password = ? WHERE id = ?')->execute([password_hash($baru, PASSWORD_DEFAULT), (int)$baris['id']]);
            $pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL')->execute([(int)$baris['id']]);
            $pdo->commit();
            logAktivitas($pdo, (int)$baris['id'], 'Reset password via email', 'users', 'Username: ' . $baris['username']);
            session_regenerate_id(true);
            $_SESSION['login_info'] = 'Password berhasil diubah. Silakan masuk dengan password baru Anda.';
            header('Location: login.php');
            exit;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('PUSPITA reset-password simpan: ' . $e->getMessage());
            $galat[] = 'Terjadi kesalahan sistem saat menyimpan password. Silakan coba lagi.';
        }
    }
}

if (!$baris) {
    http_response_code(410);
    authLayoutAwal('Tautan Tidak Berlaku', 'Tautan Tidak Berlaku', 'Tautan reset password ini tidak valid, sudah dipakai, atau sudah kedaluwarsa.');
    ?>
        <p class="help" style="margin-top:0">Untuk keamanan, setiap tautan hanya berlaku sekali dan terbatas waktu. Silakan minta tautan baru.</p>
        <p class="linkback"><a href="lupa-password.php">Minta tautan reset baru</a> &middot; <a href="login.php">Halaman masuk</a></p>
    <?php
    authLayoutAkhir();
    exit;
}

authLayoutAwal('Buat Password Baru', 'Buat Password Baru', 'Akun: ' . $baris['username'] . '. Pilih password baru minimal 8 karakter.');
?>
        <?php if ($galat): ?><div class="alert" role="alert"><?php foreach ($galat as $g): ?><div><?= e($g) ?></div><?php endforeach; ?></div><?php endif; ?>
        <form method="post" autocomplete="off">
            <?= csrfField() ?>
            <input type="hidden" name="token" value="<?= e($token) ?>">
            <div class="field">
                <label for="password_baru">Password Baru</label>
                <div class="pw">
                    <input type="password" id="password_baru" name="password_baru" minlength="8" required autofocus>
                    <button type="button" id="tgl">Tampilkan</button>
                </div>
            </div>
            <div class="field">
                <label for="password_ulang">Ulangi Password Baru</label>
                <input class="input" type="password" id="password_ulang" name="password_ulang" minlength="8" required>
            </div>
            <button type="submit" class="submit">Simpan Password Baru</button>
        </form>
        <p class="linkback"><a href="login.php">&larr; Batal dan kembali ke halaman masuk</a></p>
        <script>
            document.getElementById('tgl').addEventListener('click', function () {
                var a = document.getElementById('password_baru'), b = document.getElementById('password_ulang');
                var sembunyi = a.type === 'password';
                a.type = b.type = sembunyi ? 'text' : 'password';
                this.textContent = sembunyi ? 'Sembunyikan' : 'Tampilkan';
            });
        </script>
<?php authLayoutAkhir();
