<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

// Fitur ini hanya untuk Admin BPJS
requireRole(['admin_bpjs']);
$pdo = getConnection();

/* ==================================================================
 * INISIALISASI VARIABEL FORM
 * ================================================================== */
$errors = [];
$form = [
    'id' => 0, 
    'username' => '', 
    'nama_lengkap' => '', 
    'email' => '', 
    'password' => '', 
    'role' => 'admin_bpjs', 
    'fktp_id' => '',
    'is_active' => 1
];

// Opsi FKTP untuk dropdown
$stFktp = $pdo->query("SELECT id, nama_fktp FROM fktp ORDER BY nama_fktp");
$opsiFktp = $stFktp->fetchAll();

/* ==================================================================
 * PROSES POST (SIMPAN & HAPUS)
 * ================================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrfVerify();
    $aksi = $_POST['aksi'] ?? '';
    
    if ($aksi === 'simpan') {
        $form['id'] = inputInt($_POST, 'id', 0, 0, PHP_INT_MAX);
        $form['username'] = trim($_POST['username'] ?? '');
        $form['nama_lengkap'] = trim($_POST['nama_lengkap'] ?? '');
        $form['email'] = trim($_POST['email'] ?? '');
        $form['role'] = $_POST['role'] ?? 'admin_bpjs';
        $form['fktp_id'] = $_POST['fktp_id'] !== '' ? (int)$_POST['fktp_id'] : null;
        $form['is_active'] = isset($_POST['is_active']) ? (int)$_POST['is_active'] : 1;
        $password = $_POST['password'] ?? '';

        // Validasi
        if ($form['username'] === '' || !preg_match('/^[a-zA-Z0-9_.-]+$/', $form['username'])) {
            $errors[] = 'Username tidak valid (hanya huruf, angka, titik, strip, underscore).';
        }
        if ($form['nama_lengkap'] === '') {
            $errors[] = 'Nama lengkap wajib diisi.';
        }
        if (!array_key_exists($form['role'], ROLE_LABEL)) {
            $errors[] = 'Role tidak valid.';
        }
        if (in_array($form['role'], ['admin_fktp', 'viewer_fktp']) && !$form['fktp_id']) {
            $errors[] = 'User dengan role FKTP wajib memilih asal FKTP.';
        }
        if (!in_array($form['role'], ['admin_fktp', 'viewer_fktp'])) {
            $form['fktp_id'] = null;
        }

        if ($form['id'] === (int)$_SESSION['user_id'] && ((int)$form['is_active'] !== 1 || $form['role'] !== 'admin_bpjs')) {
            $errors[] = 'Anda tidak dapat menonaktifkan atau menurunkan role akun Anda sendiri.';
        }

        // Cek username duplikat
        if (!$errors) {
            $cek = $pdo->prepare("SELECT id FROM users WHERE username = ? AND id != ?");
            $cek->execute([$form['username'], $form['id']]);
            if ($cek->fetchColumn()) {
                $errors[] = 'Username sudah digunakan oleh pengguna lain.';
            }
        }

        if (!$errors) {
            try {
                if ($form['id'] > 0) {
                    // Update
                    if ($password !== '') {
                        if (strlen($password) < 8) throw new InvalidArgumentException('Password minimal 8 karakter.');
                        $hash = password_hash($password, PASSWORD_DEFAULT);
                        $st = $pdo->prepare("UPDATE users SET username=?, nama_lengkap=?, email=?, role=?, fktp_id=?, is_active=?, password=? WHERE id=?");
                        $st->execute([$form['username'], $form['nama_lengkap'], $form['email'], $form['role'], $form['fktp_id'], $form['is_active'], $hash, $form['id']]);
                    } else {
                        $st = $pdo->prepare("UPDATE users SET username=?, nama_lengkap=?, email=?, role=?, fktp_id=?, is_active=? WHERE id=?");
                        $st->execute([$form['username'], $form['nama_lengkap'], $form['email'], $form['role'], $form['fktp_id'], $form['is_active'], $form['id']]);
                    }
                    logAktivitas($pdo, (int)$_SESSION['user_id'], 'Ubah user', 'users', "Username: {$form['username']} | Role: {$form['role']} | Aktif: {$form['is_active']}" . ($password !== '' ? ' | password diganti' : ''));
                    setFlash('success', "User '{$form['username']}' berhasil diperbarui.");
                } else {
                    // Insert
                    $passwordAcak = false;
                    if ($password === '') { $password = buatPasswordAcak(); $passwordAcak = true; }
                    elseif (strlen($password) < 8) { throw new InvalidArgumentException('Password minimal 8 karakter.'); }
                    $hash = password_hash($password, PASSWORD_DEFAULT);
                    $st = $pdo->prepare("INSERT INTO users (username, nama_lengkap, email, role, fktp_id, is_active, password) VALUES (?, ?, ?, ?, ?, ?, ?)");
                    $st->execute([$form['username'], $form['nama_lengkap'], $form['email'], $form['role'], $form['fktp_id'], $form['is_active'], $hash]);
                    logAktivitas($pdo, (int)$_SESSION['user_id'], 'Tambah user', 'users', "Username: {$form['username']} | Role: {$form['role']}");
                    setFlash('success', "User '{$form['username']}' berhasil ditambahkan." . ($passwordAcak ? " Password sementara: {$password} — catat sekarang, tidak akan ditampilkan lagi." : ''));
                }
                header('Location: manajemen-user.php');
                exit;
            } catch (InvalidArgumentException $e) {
                $errors[] = $e->getMessage();
            } catch (PDOException $e) {
                error_log('PUSPITA user: ' . $e->getMessage());
                $errors[] = 'Terjadi kesalahan sistem saat menyimpan data.';
            }
        }
    }
    
    if ($aksi === 'reset_password') {
        $id = inputInt($_POST, 'id', 0, 0, PHP_INT_MAX);
        $st = $pdo->prepare('SELECT username FROM users WHERE id = ?');
        $st->execute([$id]);
        $uname = $st->fetchColumn();
        if ($uname === false) {
            setFlash('danger', 'User tidak ditemukan.');
        } else {
            $baru = buatPasswordAcak();
            $pdo->prepare('UPDATE users SET password = ? WHERE id = ?')->execute([password_hash($baru, PASSWORD_DEFAULT), $id]);
            logAktivitas($pdo, (int)$_SESSION['user_id'], 'Reset password user', 'users', "Username: {$uname}");
            setFlash('success', "Password '{$uname}' direset. Password sementara: {$baru} — sampaikan ke pengguna dan minta segera diganti lewat menu Ubah Password.");
        }
        header('Location: manajemen-user.php');
        exit;
    }

    if ($aksi === 'hapus') {
        $id = inputInt($_POST, 'id', 0, 0, PHP_INT_MAX);
        if ($id === (int)$_SESSION['user_id']) {
            setFlash('danger', 'Anda tidak dapat menghapus akun Anda sendiri yang sedang aktif.');
        } else {
            $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
            logAktivitas($pdo, (int)$_SESSION['user_id'], 'Hapus user', 'users', "ID user: {$id}");
            setFlash('success', 'User berhasil dihapus.');
        }
        header('Location: manajemen-user.php');
        exit;
    }
}

/* ==================================================================
 * MODE EDIT (GET)
 * ================================================================== */
if (!$errors && isset($_GET['edit'])) {
    $id = inputInt($_GET, 'edit', 0, 0, PHP_INT_MAX);
    $st = $pdo->prepare("SELECT id, username, nama_lengkap, email, role, fktp_id, is_active FROM users WHERE id = ?");
    $st->execute([$id]);
    $row = $st->fetch();
    if ($row) {
        $form = array_merge($form, $row);
    } else {
        setFlash('danger', 'Data user tidak ditemukan.');
        header('Location: manajemen-user.php');
        exit;
    }
}

/* ==================================================================
 * DAFTAR USER
 * ================================================================== */
$st = $pdo->query("
    SELECT u.id, u.username, u.nama_lengkap, u.email, u.role, u.is_active, u.last_login, f.nama_fktp 
    FROM users u 
    LEFT JOIN fktp f ON u.fktp_id = f.id 
    ORDER BY u.role ASC, u.username ASC
");
$users = $st->fetchAll();

$pageTitle = 'Manajemen User';
include __DIR__ . '/includes/header.php';
?>

<style>
    /* ==========================================
       CSS MODERN ENTERPRISE MANAJEMEN USER
       ========================================== */
    .page-wrap { width: 100%; max-width: 100%; margin: 0 auto; padding-bottom: 40px; }

    /* Header & Toolbar */
    .toolbar-header {
        display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px; margin-bottom: 24px;
    }
    .toolbar-title { font-size: 24px; font-weight: 800; color: #0f172a; margin: 0; }
    
    .btn-primary-modern {
        display: inline-flex; align-items: center; justify-content: center; gap: 8px;
        padding: 12px 24px; border-radius: 8px; font-size: 15px; font-weight: 700;
        background: #1e293b; color: #ffffff; border: none; cursor: pointer;
        transition: all 0.2s; box-shadow: 0 4px 12px rgba(30,41,59,0.2); text-decoration: none;
    }
    .btn-primary-modern:hover { background: #0f172a; transform: translateY(-1px); }

    /* Panel Card */
    .panel-card {
        background: #ffffff; border: 1px solid #cbd5e1; border-radius: 12px;
        box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05); margin-bottom: 24px; overflow: hidden;
    }
    .panel-header {
        padding: 20px 24px; border-bottom: 1px solid #e2e8f0; background: #f8fafc;
        display: flex; justify-content: space-between; align-items: center;
    }
    .panel-title { font-size: 16px; font-weight: 800; color: #0f172a; margin: 0; }

    /* Form di dalam panel */
    .form-body { padding: 24px; }
    .form-grid {
        display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 20px; margin-bottom: 20px;
    }
    .form-group { display: flex; flex-direction: column; gap: 8px; }
    .form-label { font-size: 13px; font-weight: 800; color: #475569; text-transform: uppercase; letter-spacing: 0.5px; }
    .form-control {
        padding: 12px 16px; border-radius: 8px; border: 1px solid #94a3b8; background: #ffffff;
        font-size: 15px; color: #0f172a; outline: none; transition: all 0.2s; font-weight: 600;
    }
    .form-control:focus { border-color: #0284c7; box-shadow: 0 0 0 3px rgba(2,132,199,0.15); }
    
    /* Filter Bar */
    .filter-bar {
        background: #ffffff; border: 1px solid #cbd5e1; border-radius: 12px;
        padding: 16px 24px; margin-bottom: 24px; display: flex; flex-wrap: wrap; gap: 16px; align-items: flex-end;
        box-shadow: 0 2px 4px rgba(0,0,0,0.02);
    }

    /* Tabel Modern */
    .table-wrap { overflow-x: auto; }
    .table-modern { width: 100%; border-collapse: collapse; text-align: left; }
    .table-modern th {
        padding: 16px 24px; font-size: 13px; font-weight: 800; color: #475569; text-transform: uppercase;
        border-bottom: 2px solid #e2e8f0; background: #f8fafc; white-space: nowrap;
    }
    .table-modern td { padding: 16px 24px; font-size: 14.5px; font-weight: 500; color: #334155; border-bottom: 1px solid #e2e8f0; vertical-align: middle; }
    .table-modern tr:hover { background-color: #f8fafc; }
    .table-modern tr:last-child td { border-bottom: none; }

    /* Badges */
    .badge-status {
        display: inline-flex; align-items: center; padding: 6px 12px; border-radius: 6px;
        font-size: 12px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.5px;
    }
    .badge-status.active { background: #dcfce7; color: #166534; border: 1px solid #bbf7d0; }
    .badge-status.inactive { background: #f1f5f9; color: #64748b; border: 1px solid #cbd5e1; }

    .badge-role {
        display: inline-block; padding: 4px 10px; border-radius: 6px; font-size: 12px; font-weight: 800;
        background: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd;
    }

    /* Tombol Aksi */
    .action-group { display: flex; gap: 8px; justify-content: flex-end; }
    .btn-action {
        padding: 8px 14px; border-radius: 6px; font-size: 13px; font-weight: 700; text-decoration: none;
        cursor: pointer; border: 1px solid transparent; transition: all 0.2s; display: inline-flex; align-items: center;
    }
    .btn-edit { background: #ffffff; color: #1e293b; border-color: #cbd5e1; }
    .btn-edit:hover { background: #f1f5f9; border-color: #94a3b8; }
    
    .btn-reset { background: #fffbeb; color: #b45309; border-color: #fde68a; }
    .btn-reset:hover { background: #fef3c7; border-color: #fcd34d; }

    .btn-delete { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
    .btn-delete:hover { background: #fee2e2; border-color: #fca5a5; }
</style>

<div class="page-wrap">

    <div class="toolbar-header">
        <h2 class="toolbar-title">Manajemen User</h2>
        <a href="#" class="btn-primary-modern" id="btnToggleForm">
            <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"></path></svg>
            Tambah User Baru
        </a>
    </div>

    <?php if ($errors): ?>
        <div style="background:#fef2f2; color:#991b1b; padding:20px; border-radius:8px; border:1px solid #fecaca; margin-bottom:24px;">
            <strong style="display:block; margin-bottom:8px;">Data gagal disimpan:</strong>
            <?php foreach ($errors as $err): ?><div style="font-size:14px; margin-top:4px;">&bull; <?= e($err) ?></div><?php endforeach; ?>
        </div>
    <?php endif; ?>

    <!-- ===== KARTU FORM TAMBAH / EDIT ===== -->
    <?php $formTerbuka = ($form['id'] > 0) || !empty($errors); ?>
    <div class="panel-card" id="formPanel" style="<?= $formTerbuka ? '' : 'display:none;' ?>">
        <div class="panel-header">
            <h3 class="panel-title"><?= $form['id'] > 0 ? 'Edit Data User' : 'Tambah User Baru' ?></h3>
            <?php if($form['id'] == 0): ?>
                <button type="button" onclick="document.getElementById('formPanel').style.display='none'" style="background:none; border:none; cursor:pointer; font-size:20px; color:#64748b;">&times;</button>
            <?php endif; ?>
        </div>
        
        <form method="post" action="manajemen-user.php" autocomplete="off" class="form-body">
            <?= csrfField() ?>
            <input type="hidden" name="aksi" value="simpan">
            <input type="hidden" name="id" value="<?= (int)$form['id'] ?>">
            
            <div class="form-grid">
                <div class="form-group">
                    <label class="form-label">Username</label>
                    <input class="form-control" type="text" name="username" value="<?= e($form['username']) ?>" required>
                </div>
                <div class="form-group">
                    <label class="form-label">Nama Lengkap</label>
                    <input class="form-control" type="text" name="nama_lengkap" value="<?= e($form['nama_lengkap']) ?>" required>
                </div>
                <div class="form-group">
                    <label class="form-label">Email (Opsional)</label>
                    <input class="form-control" type="email" name="email" value="<?= e($form['email']) ?>">
                </div>
                <div class="form-group">
                    <label class="form-label">Password</label>
                    <input class="form-control" type="password" name="password" placeholder="<?= $form['id'] > 0 ? 'Kosongkan jika tidak diubah' : 'Kosongkan = acak' ?>">
                </div>
            </div>
            
            <div class="form-grid" style="grid-template-columns: repeat(3, 1fr); margin-bottom: 24px;">
                <div class="form-group">
                    <label class="form-label">Role Akses</label>
                    <select class="form-control" name="role" id="roleSelect">
                        <?php foreach (ROLE_LABEL as $val => $label): ?>
                            <option value="<?= $val ?>" <?= $form['role'] === $val ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label">Asal FKTP</label>
                    <select class="form-control" name="fktp_id" id="fktpSelect" <?= in_array($form['role'], ['admin_fktp', 'viewer_fktp']) ? '' : 'disabled' ?>>
                        <option value="">— Pilih FKTP —</option>
                        <?php foreach ($opsiFktp as $o): ?>
                            <option value="<?= (int)$o['id'] ?>" <?= (int)$form['fktp_id'] === (int)$o['id'] ? 'selected' : '' ?>><?= e($o['nama_fktp']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label">Status Akun</label>
                    <select class="form-control" name="is_active">
                        <option value="1" <?= $form['is_active'] == 1 ? 'selected' : '' ?>>Aktif</option>
                        <option value="0" <?= $form['is_active'] == 0 ? 'selected' : '' ?>>Nonaktif</option>
                    </select>
                </div>
            </div>
            
            <div style="display:flex; gap:12px; padding-top:16px; border-top:1px solid #e2e8f0;">
                <button type="submit" class="btn-primary-modern">Simpan Data</button>
                <?php if ($form['id'] > 0): ?>
                    <a href="manajemen-user.php" class="btn-action btn-edit" style="padding:12px 24px;">Batalkan Edit</a>
                <?php endif; ?>
            </div>
        </form>
    </div>

    <!-- ===== FILTER BAR ===== -->
    <div class="filter-bar">
        <div class="form-group" style="flex:2; min-width: 250px;">
            <label class="form-label" for="fUserCari">Pencarian</label>
            <input type="search" class="form-control" id="fUserCari" placeholder="Cari username, nama, atau email..." autocomplete="off">
        </div>
        <div class="form-group" style="flex:1;">
            <label class="form-label" for="fUserRole">Filter Role</label>
            <select class="form-control" id="fUserRole">
                <option value="">Semua Role</option>
                <option>Admin BPJS</option>
                <option>Verifikator</option>
                <option>Viewer</option>
                <option>Admin FKTP</option>
                <option>Viewer FKTP</option>
            </select>
        </div>
        <div class="form-group" style="flex:1;">
            <label class="form-label" for="fUserStatus">Filter Status</label>
            <select class="form-control" id="fUserStatus">
                <option value="">Semua Status</option>
                <option>AKTIF</option>
                <option>NONAKTIF</option>
            </select>
        </div>
    </div>

    <!-- ===== TABEL DAFTAR USER ===== -->
    <div class="panel-card">
        <div class="table-wrap">
            <table class="table-modern" id="tabelUser">
                <thead>
                    <tr>
                        <th style="width: 50px; text-align:center;">NO</th>
                        <th>USERNAME</th>
                        <th>NAMA LENGKAP</th>
                        <th>EMAIL</th>
                        <th>ROLE</th>
                        <th>FKTP</th>
                        <th>STATUS</th>
                        <th>LOGIN TERAKHIR</th>
                        <th style="width: 220px; text-align:right;">AKSI</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$users): ?>
                        <tr><td colspan="9" style="text-align:center; padding:40px; color:#94a3b8;">Belum ada data user.</td></tr>
                    <?php endif; ?>
                    
                    <?php $no = 1; foreach ($users as $u): 
                        $roleLbl = ROLE_LABEL[$u['role']] ?? $u['role'];
                        $roleLbl = str_replace(' BPJS', '', $roleLbl); 
                        if ($u['role'] === 'admin_bpjs') $roleLbl = 'Admin BPJS';
                        
                        $badgeStatus = $u['is_active'] 
                            ? '<span class="badge-status active">Aktif</span>' 
                            : '<span class="badge-status inactive">Nonaktif</span>';
                            
                        $loginText = $u['last_login'] ? formatTanggalIndo(substr($u['last_login'], 0, 10), true) . ' ' . substr($u['last_login'], 11, 5) : '—';
                    ?>
                    <tr>
                        <td style="text-align:center; font-weight:700; color:#64748b;"><?= $no++ ?></td>
                        <td><strong style="color:#0f172a;"><?= e($u['username']) ?></strong></td>
                        <td><?= e($u['nama_lengkap']) ?></td>
                        <td style="color:#64748b;"><?= e($u['email']) ?: '—' ?></td>
                        <td><span class="badge-role"><?= e($roleLbl) ?></span></td>
                        <td style="font-weight:600; font-size:13px;"><?= $u['nama_fktp'] ? e($u['nama_fktp']) : '—' ?></td>
                        <td><?= $badgeStatus ?></td>
                        <td style="font-size: 13px; color:#64748b; font-weight:600;"><?= $loginText ?></td>
                        <td>
                            <div class="action-group">
                                <a href="?edit=<?= $u['id'] ?>" class="btn-action btn-edit">Edit</a>
                                <form method="post" style="margin:0;" onsubmit="return confirm('Buat password sementara baru untuk user ini?');">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="aksi" value="reset_password">
                                    <input type="hidden" name="id" value="<?= $u['id'] ?>">
                                    <button type="submit" class="btn-action btn-reset">Reset PW</button>
                                </form>
                                <?php if ((int)$u['id'] !== (int)$_SESSION['user_id']): ?>
                                <form method="post" style="margin:0;" onsubmit="return confirm('Yakin ingin menghapus user ini?');">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="aksi" value="hapus">
                                    <input type="hidden" name="id" value="<?= $u['id'] ?>">
                                    <button type="submit" class="btn-action btn-delete">Hapus</button>
                                </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

</div>

<script>
// Toggle Form Tambah
document.getElementById('btnToggleForm').addEventListener('click', function(e) {
    e.preventDefault();
    var panel = document.getElementById('formPanel');
    if(panel.style.display === 'none' || panel.style.display === '') {
        panel.style.display = 'block';
    } else {
        panel.style.display = 'none';
    }
});

// Logic Dropdown FKTP berdasarkan Role
document.getElementById('roleSelect').addEventListener('change', function() {
    const role = this.value;
    const fktpSelect = document.getElementById('fktpSelect');
    
    if (role === 'admin_fktp' || role === 'viewer_fktp') {
        fktpSelect.removeAttribute('disabled');
        fktpSelect.setAttribute('required', 'required');
    } else {
        fktpSelect.setAttribute('disabled', 'disabled');
        fktpSelect.removeAttribute('required');
        fktpSelect.value = '';
    }
});

// Filter Pencarian
(function () {
    var q = document.getElementById('fUserCari'), r = document.getElementById('fUserRole'), st = document.getElementById('fUserStatus');
    var rows = document.querySelectorAll('#tabelUser tbody tr');
    if (!q || !rows.length) return;
    
    function saring() {
        var kata = q.value.trim().toLowerCase(), role = r.value.toLowerCase(), stat = st.value.toLowerCase();
        rows.forEach(function (tr) {
            var td = tr.children; if (td.length < 8) return;
            var teks = (td[1].textContent + ' ' + td[2].textContent + ' ' + td[3].textContent).toLowerCase();
            var ok = (kata === '' || teks.indexOf(kata) !== -1)
                  && (role === '' || td[4].textContent.trim().toLowerCase() === role)
                  && (stat === '' || td[6].textContent.trim().toLowerCase() === stat);
            tr.style.display = ok ? '' : 'none';
        });
    }
    [q, r, st].forEach(function (el) { el.addEventListener('input', saring); el.addEventListener('change', saring); });
})();
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>