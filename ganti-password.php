<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

requireLogin();
$pdo = getConnection();

$pesan_sukses = '';
$galat = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrfVerify();
    $uid = (int)$_SESSION['user_id'];
    $lama = $_POST['password_lama'] ?? '';
    $baru = $_POST['password_baru'] ?? '';
    $ulang = $_POST['password_ulang'] ?? '';

    // Ambil password saat ini dari DB
    $st = $pdo->prepare("SELECT password, username FROM users WHERE id = ?");
    $st->execute([$uid]);
    $user = $st->fetch();

    if (!$user) {
        $galat[] = 'User tidak ditemukan.';
    } else {
        if (!password_verify($lama, $user['password'])) {
            $galat[] = 'Password lama salah.';
        }
        if (strlen($baru) < 8) {
            $galat[] = 'Password baru minimal 8 karakter.';
        }
        if ($baru !== $ulang) {
            $galat[] = 'Konfirmasi password baru tidak cocok.';
        }
        if ($baru === $lama) {
            $galat[] = 'Password baru tidak boleh sama dengan password lama.';
        }

        if (!$galat) {
            try {
                $hash = password_hash($baru, PASSWORD_DEFAULT);
                $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([$hash, $uid]);
                logAktivitas($pdo, $uid, 'Ganti password', 'users', 'Username: ' . $user['username']);
                
                setFlash('success', 'Password berhasil diperbarui. Silakan gunakan password baru untuk login berikutnya.');
                header('Location: ganti-password.php');
                exit;
            } catch (PDOException $e) {
                error_log('PUSPITA ganti-password: ' . $e->getMessage());
                $galat[] = 'Terjadi kesalahan sistem saat menyimpan password.';
            }
        }
    }
}

$pageTitle = 'Ubah Password';
include __DIR__ . '/includes/header.php';
?>

<style>
    /* ==========================================
       CSS MODERN ENTERPRISE UBAH PASSWORD (CENTER)
       ========================================== */
    
    /* Wrapper untuk memusatkan kotak ke tengah layar */
    .center-wrapper {
        display: flex;
        justify-content: center;
        align-items: flex-start;
        width: 100%;
        padding-top: 20px; /* Jarak dari atas halaman */
        padding-bottom: 40px;
    }

    .password-wrapper {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.1), 0 8px 10px -6px rgba(0, 0, 0, 0.1);
        overflow: hidden;
        width: 100%;
        max-width: 550px; /* Lebar maksimal form */
    }

    .pw-header {
        background: linear-gradient(135deg, #1e293b 0%, #334155 100%);
        padding: 24px 32px;
        color: #ffffff;
    }
    .pw-header h3 {
        margin: 0 0 6px 0;
        font-size: 20px;
        font-weight: 800;
        letter-spacing: 0.5px;
    }
    .pw-header p {
        margin: 0;
        font-size: 14px;
        color: #cbd5e1;
    }
    .pw-header strong {
        color: #ffffff;
    }

    .pw-body {
        padding: 32px;
    }

    .form-group {
        margin-bottom: 24px;
    }
    .form-label {
        display: block;
        font-size: 13px;
        font-weight: 800;
        color: #475569;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        margin-bottom: 8px;
    }
    .form-control {
        width: 100%;
        padding: 14px 16px;
        border-radius: 8px;
        border: 1px solid #cbd5e1;
        background: #f8fafc;
        font-size: 15px;
        color: #0f172a;
        outline: none;
        transition: all 0.2s;
        box-sizing: border-box;
        font-weight: 600;
    }
    .form-control:focus {
        border-color: #0284c7;
        background: #ffffff;
        box-shadow: 0 0 0 3px rgba(2, 132, 199, 0.15);
    }
    
    .help-text {
        font-size: 12.5px;
        color: #64748b;
        margin-top: 8px;
        display: block;
        font-weight: 500;
    }

    .btn-submit {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 100%; /* Tombol penuh selebar form */
        padding: 14px 28px;
        border-radius: 8px;
        border: none;
        background: #1e293b;
        color: #ffffff;
        font-size: 16px;
        font-weight: 700;
        cursor: pointer;
        transition: all 0.2s;
        box-shadow: 0 4px 12px rgba(30, 41, 59, 0.2);
        margin-top: 8px;
    }
    .btn-submit:hover {
        background: #0f172a;
        transform: translateY(-2px);
        box-shadow: 0 6px 15px rgba(30, 41, 59, 0.3);
    }

    .alert-modern {
        background: #fef2f2;
        color: #991b1b;
        border: 1px solid #fecaca;
        padding: 16px 20px;
        border-radius: 8px;
        margin-bottom: 24px;
        font-size: 14px;
        font-weight: 500;
    }
</style>

<!-- WRAPPER UNTUK MEMBUAT KOTAK KE TENGAH -->
<div class="center-wrapper">
    <div class="password-wrapper">
        <div class="pw-header">
            <h3>Ubah Password Akun</h3>
            <p>Akun: <strong><?= e($_SESSION['username'] ?? '') ?></strong> &mdash; <?= e(ROLE_LABEL[$_SESSION['role']] ?? '') ?></p>
        </div>

        <div class="pw-body">
            <?php if ($galat): ?>
                <div class="alert-modern">
                    <?php foreach ($galat as $g): ?>
                        <div>&bull; <?= e($g) ?></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <form method="post" autocomplete="off">
                <?= csrfField() ?>
                
                <div class="form-group">
                    <label class="form-label" for="password_lama">Password Lama</label>
                    <input class="form-control" type="password" id="password_lama" name="password_lama" required autofocus>
                </div>

                <div class="form-group">
                    <label class="form-label" for="password_baru">Password Baru</label>
                    <input class="form-control" type="password" id="password_baru" name="password_baru" minlength="8" required>
                    <span class="help-text">Minimal 8 karakter. Sebaiknya gunakan kombinasi huruf, angka, dan simbol.</span>
                </div>

                <div class="form-group">
                    <label class="form-label" for="password_ulang">Ulangi Password Baru</label>
                    <input class="form-control" type="password" id="password_ulang" name="password_ulang" minlength="8" required>
                </div>

                <button type="submit" class="btn-submit">Simpan Password</button>
            </form>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>