<?php
/**
 * Autentikasi & kontrol akses berbasis role — PUSPITA
 * Role: admin_bpjs, verifikator_bpjs, viewer_bpjs, admin_fktp, viewer_fktp
 */

if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_httponly', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

const ROLES_BPJS = ['admin_bpjs', 'verifikator_bpjs', 'viewer_bpjs'];
const ROLES_FKTP = ['admin_fktp', 'viewer_fktp'];

/* ---------- Helper role ---------- */
function currentRole(): string      { return $_SESSION['role'] ?? ''; }
function isAdminBpjs(): bool        { return currentRole() === 'admin_bpjs'; }
function isVerifikatorBpjs(): bool  { return currentRole() === 'verifikator_bpjs'; }
function isViewerBpjs(): bool       { return currentRole() === 'viewer_bpjs'; }
function isAdminFktp(): bool        { return currentRole() === 'admin_fktp'; }
function isViewerFktp(): bool       { return currentRole() === 'viewer_fktp'; }
function isUserBpjs(): bool         { return in_array(currentRole(), ROLES_BPJS, true); }
function isUserFktp(): bool         { return in_array(currentRole(), ROLES_FKTP, true); }

/** Hak akses per fitur (sesuai matriks hak akses) */
function canManageFktp(): bool      { return in_array(currentRole(), ['admin_bpjs', 'verifikator_bpjs'], true); }
function canManageRuangan(): bool   { return in_array(currentRole(), ['admin_bpjs', 'verifikator_bpjs', 'admin_fktp'], true); }
function canInputOkupansi(): bool   { return canManageRuangan(); }

function currentUser(): ?array
{
    if (empty($_SESSION['user_id'])) return null;
    return [
        'id'       => (int)$_SESSION['user_id'],
        'username' => $_SESSION['username'] ?? '',
        'nama'     => $_SESSION['nama_lengkap'] ?? ($_SESSION['username'] ?? ''),
        'role'     => $_SESSION['role'] ?? '',
        'fktp_id'  => isset($_SESSION['fktp_id']) ? (int)$_SESSION['fktp_id'] : null,
    ];
}

/** Cek apakah user sudah login, kalau belum redirect ke login.php */
function requireLogin(): void
{
    if (empty($_SESSION['user_id'])) {
        header('Location: login.php');
        exit;
    }
    // Sesi yang masih terbuka tidak boleh dipakai bila akunnya dinonaktifkan/dihapus (dicek tiap 60 detik)
    if (($_SESSION['_cek_aktif'] ?? 0) < time() - 60) {
        try {
            $st = getConnection()->prepare('SELECT is_active, role, fktp_id FROM users WHERE id = ? LIMIT 1');
            $st->execute([(int)$_SESSION['user_id']]);
            $u = $st->fetch();
        } catch (Throwable $e) { $u = ['is_active' => 1, 'role' => $_SESSION['role'] ?? '', 'fktp_id' => $_SESSION['fktp_id'] ?? null]; }
        if (!$u || (int)$u['is_active'] !== 1) {
            doLogout();
            header('Location: login.php');
            exit;
        }
        // Hak akses mengikuti data terbaru di database
        $_SESSION['role']    = $u['role'];
        $_SESSION['fktp_id'] = $u['fktp_id'] !== null ? (int)$u['fktp_id'] : null;
        $_SESSION['_cek_aktif'] = time();
    }
}

/** 
 * Cek apakah user memiliki role yang diizinkan
 * @param string|array $roles 
 */
function requireRole($roles): void
{
    requireLogin();
    $roles = (array)$roles;
    if (!in_array(currentRole(), $roles, true)) {
        http_response_code(403);
        die('<!DOCTYPE html><html lang="id"><head><meta charset="UTF-8"><title>403 Akses Ditolak</title></head>'
          . '<body style="font-family:sans-serif;padding:2rem;color:#0f172a">'
          . '<h3>403 — Akses ditolak</h3><p>Anda tidak memiliki izin untuk membuka halaman ini.</p>'
          . '<a href="dashboard.php">&larr; Kembali ke Dashboard</a></body></html>');
    }
}

/* ---------- Login / Logout ---------- */
/** @return true|string true bila berhasil, pesan error bila gagal */
function attemptLogin(PDO $pdo, string $username, string $password)
{
    require_once __DIR__ . '/functions.php';

    // 1) Batas percobaan per sesi: 5 gagal => kunci 5 menit
    $lockUntil = $_SESSION['login_lock_until'] ?? 0;
    if ($lockUntil > time()) {
        $sisa = (int)ceil(($lockUntil - time()) / 60);
        return "Terlalu banyak percobaan gagal. Coba lagi dalam {$sisa} menit.";
    }

    // 2) Batas percobaan per alamat IP (tidak bisa dilewati dengan menghapus cookie sesi)
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM log_aktivitas
                              WHERE aktivitas = 'Login gagal' AND ip_address = ?
                                AND created_at > (NOW() - INTERVAL 10 MINUTE)");
        $st->execute([clientIp()]);
        if ((int)$st->fetchColumn() >= 10) {
            return 'Terlalu banyak percobaan gagal dari jaringan Anda. Coba lagi dalam 10 menit.';
        }
    } catch (PDOException $e) { /* log tidak boleh menghalangi login */ }

    $stmt = $pdo->prepare('SELECT id, username, password, nama_lengkap, role, fktp_id, is_active FROM users WHERE username = ? LIMIT 1');
    $stmt->execute([$username]);
    $user = $stmt->fetch();

    $hash  = $user['password'] ?? '$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ012346';
    $valid = password_verify($password, $hash) && $user;

    if (!$valid) {
        $_SESSION['login_fail'] = ($_SESSION['login_fail'] ?? 0) + 1;
        if ($_SESSION['login_fail'] >= 5) {
            $_SESSION['login_lock_until'] = time() + 300;
            $_SESSION['login_fail'] = 0;
        }
        logAktivitas($pdo, $user ? (int)$user['id'] : null, 'Login gagal', 'users', 'Username: ' . mb_substr($username, 0, 50));
        return 'Username atau password salah.';
    }

    // Akun nonaktif ditolak (password benar tetapi akun dimatikan administrator)
    if ((int)($user['is_active'] ?? 1) !== 1) {
        logAktivitas($pdo, (int)$user['id'], 'Login ditolak (akun nonaktif)', 'users', 'Username: ' . $user['username']);
        return 'Akun Anda dinonaktifkan. Hubungi Administrator PMU.';
    }

    unset($_SESSION['login_fail'], $_SESSION['login_lock_until']);
    session_regenerate_id(true);

    $_SESSION['user_id']      = (int)$user['id'];
    $_SESSION['username']     = $user['username'];
    $_SESSION['nama_lengkap'] = $user['nama_lengkap'];
    $_SESSION['role']         = $user['role'];
    $_SESSION['fktp_id']      = $user['fktp_id'] !== null ? (int)$user['fktp_id'] : null;

    unset($_SESSION['filter_wilayah']); // Reset filter saat baru login

    $pdo->prepare('UPDATE users SET last_login = NOW() WHERE id = ?')->execute([$user['id']]);
    logAktivitas($pdo, (int)$user['id'], 'Login ke sistem', 'users', 'Username: ' . $user['username']);

    return true;
}

function doLogout(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}