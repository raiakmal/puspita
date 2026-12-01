<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

// Fitur ini hanya untuk Admin BPJS
requireRole(['admin_bpjs']);
$pdo = getConnection();

/* ==================================================================
 * AMBIL DATA PROFIL
 * ================================================================== */
$st = $pdo->query("SELECT * FROM profil_instansi ORDER BY id ASC LIMIT 1");
$profil = $st->fetch(PDO::FETCH_ASSOC);

if (!$profil) {
    $profil = [
        'id' => 0, 'nama_instansi' => '', 'alamat' => '', 'kelurahan' => '', 'kecamatan' => '', 
        'kabupaten_kota' => '', 'provinsi' => '', 'telepon' => '', 'email' => '', 'website' => '', 'logo' => ''
    ];
}

/* ==================================================================
 * PROSES SIMPAN (POST)
 * ================================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrfVerify();
    $uid = (int)$_SESSION['user_id'];
    
    $nama      = trim($_POST['nama_instansi'] ?? '');
    $alamat    = trim($_POST['alamat'] ?? '');
    $kelurahan = trim($_POST['kelurahan'] ?? '');
    $kecamatan = trim($_POST['kecamatan'] ?? '');
    $kabkot    = trim($_POST['kabupaten_kota'] ?? '');
    $provinsi  = trim($_POST['provinsi'] ?? '');
    $telp      = trim($_POST['telepon'] ?? '');
    $email     = trim($_POST['email'] ?? '');
    $web       = trim($_POST['website'] ?? '');
    
    // Proses Upload Logo
    $logo = $profil['logo'];
    if (isset($_FILES['logo']) && $_FILES['logo']['error'] === UPLOAD_ERR_OK) {
        $ext = strtolower(pathinfo($_FILES['logo']['name'], PATHINFO_EXTENSION));
        if (in_array($ext, ['png', 'jpg', 'jpeg'])) {
            $namaFile = 'logo_' . time() . '.' . $ext;
            $tujuan = __DIR__ . '/assets/img/' . $namaFile;
            
            if (!is_dir(__DIR__ . '/assets/img/')) {
                mkdir(__DIR__ . '/assets/img/', 0777, true);
            }
            
            if (move_uploaded_file($_FILES['logo']['tmp_name'], $tujuan)) {
                $logo = $namaFile;
            }
        } else {
            setFlash('danger', 'Format logo harus PNG atau JPG.');
        }
    }

    try {
        if ($profil['id'] > 0) {
            $sql = "UPDATE profil_instansi SET 
                    nama_instansi = ?, alamat = ?, kelurahan = ?, kecamatan = ?, 
                    kabupaten_kota = ?, provinsi = ?, telepon = ?, email = ?, website = ?, logo = ? 
                    WHERE id = ?";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$nama, $alamat, $kelurahan, $kecamatan, $kabkot, $provinsi, $telp, $email, $web, $logo, $profil['id']]);
        } else {
            $sql = "INSERT INTO profil_instansi (nama_instansi, alamat, kelurahan, kecamatan, kabupaten_kota, provinsi, telepon, email, website, logo) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$nama, $alamat, $kelurahan, $kecamatan, $kabkot, $provinsi, $telp, $email, $web, $logo]);
        }
        
        logAktivitas($pdo, $uid, 'Mengubah Profil Instansi', 'profil_instansi', 'Memperbarui data profil BPJS Kesehatan');
        setFlash('success', 'Profil Instansi berhasil diperbarui.');
    } catch (PDOException $e) {
        setFlash('danger', 'Terjadi kesalahan sistem saat menyimpan profil.');
    }
    
    header('Location: profil-instansi.php');
    exit;
}

$pageTitle = 'Profil Instansi';
include __DIR__ . '/includes/header.php';
?>

<style>
    /* ==========================================
       CSS MODERN ENTERPRISE PROFIL INSTANSI
       ========================================== */
    .page-wrap { width: 100%; max-width: 100%; margin: 0 auto; padding-bottom: 40px; }

    .profile-card {
        background: #ffffff; border: 1px solid #cbd5e1; border-radius: 12px;
        box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05); overflow: hidden; margin-bottom: 24px;
    }
    
    /* Header Berwarna (Navy Gradient) */
    .profile-header {
        background: linear-gradient(135deg, #1e293b 0%, #334155 100%);
        padding: 24px 32px; color: #ffffff; display: flex; align-items: center; gap: 16px;
    }
    .profile-header-icon {
        width: 48px; height: 48px; background: rgba(255,255,255,0.1); border-radius: 10px;
        display: flex; align-items: center; justify-content: center; font-size: 24px;
    }
    .profile-header h3 { margin: 0; font-size: 20px; font-weight: 800; letter-spacing: 0.5px; }
    .profile-header p { margin: 4px 0 0 0; font-size: 14px; color: #cbd5e1; }

    /* Form Body */
    .profile-body { padding: 32px; }
    
    .form-grid {
        display: grid; grid-template-columns: repeat(2, 1fr); gap: 24px; margin-bottom: 24px;
    }
    @media (max-width: 900px) { .form-grid { grid-template-columns: 1fr; } }

    .form-group { display: flex; flex-direction: column; gap: 8px; }
    .form-group.full-width { grid-column: span 2; }
    @media (max-width: 900px) { .form-group.full-width { grid-column: span 1; } }

    .form-label { font-size: 13px; font-weight: 800; color: #475569; text-transform: uppercase; letter-spacing: 0.5px; }
    
    .form-control {
        padding: 12px 16px; border-radius: 8px; border: 1px solid #94a3b8; background: #ffffff;
        font-size: 15px; color: #0f172a; outline: none; transition: all 0.2s; font-weight: 600;
    }
    .form-control:focus { border-color: #0284c7; box-shadow: 0 0 0 3px rgba(2,132,199,0.15); }
    .form-control:read-only { background: #f8fafc; border-color: #e2e8f0; color: #64748b; cursor: not-allowed; }

    /* Area Upload Logo */
    .upload-box {
        border: 2px dashed #cbd5e1; border-radius: 12px; padding: 24px; background: #f8fafc;
        display: flex; align-items: center; gap: 24px; transition: all 0.2s; cursor: pointer;
        position: relative;
    }
    .upload-box:hover { border-color: #0284c7; background: #f0f9ff; }
    .upload-box input[type="file"] { position: absolute; inset: 0; opacity: 0; cursor: pointer; }
    
    .logo-preview {
        width: 120px; height: 120px; object-fit: contain; background: #ffffff;
        border: 1px solid #cbd5e1; border-radius: 8px; padding: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05);
    }
    
    .upload-text h4 { margin: 0 0 6px 0; font-size: 16px; font-weight: 800; color: #1e293b; }
    .upload-text p { margin: 0; font-size: 13px; color: #64748b; line-height: 1.5; }

    /* Tombol Aksi */
    .action-bar {
        display: flex; gap: 12px; padding-top: 24px; border-top: 1px solid #e2e8f0; margin-top: 24px;
    }
    .btn-modern {
        display: inline-flex; align-items: center; justify-content: center; gap: 8px;
        padding: 12px 28px; border-radius: 8px; font-size: 15px; font-weight: 700;
        cursor: pointer; transition: all 0.2s; border: 2px solid transparent;
    }
    .btn-primary { background: #0f172a; color: #ffffff; box-shadow: 0 4px 12px rgba(15,23,42,0.3); }
    .btn-primary:hover { background: #1e293b; transform: translateY(-2px); }
    .btn-primary:disabled { background: #94a3b8; box-shadow: none; cursor: not-allowed; transform: none; }
    
    .btn-outline { background: #ffffff; color: #1e293b; border-color: #cbd5e1; }
    .btn-outline:hover { background: #f8fafc; border-color: #94a3b8; }
</style>

<div class="page-wrap">
    
    <div class="profile-card">
        <div class="profile-header">
            <div class="profile-header-icon">
                <svg width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"></path></svg>
            </div>
            <div>
                <h3>Data Instansi</h3>
                <p>Tampil pada kop laporan & berita acara resmi</p>
            </div>
        </div>

        <div class="profile-body">
            <form method="post" action="profil-instansi.php" enctype="multipart/form-data" id="formProfil">
                <?= csrfField() ?>
                
                <div class="form-grid">
                    <div class="form-group full-width">
                        <label class="form-label">Nama Instansi</label>
                        <input type="text" class="form-control" name="nama_instansi" value="<?= e($profil['nama_instansi']) ?>" readonly required>
                    </div>
                    
                    <div class="form-group full-width">
                        <label class="form-label">Alamat Jalan</label>
                        <input type="text" class="form-control" name="alamat" value="<?= e($profil['alamat']) ?>" readonly required>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Kelurahan</label>
                        <input type="text" class="form-control" name="kelurahan" value="<?= e($profil['kelurahan']) ?>" readonly>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Kecamatan</label>
                        <input type="text" class="form-control" name="kecamatan" value="<?= e($profil['kecamatan']) ?>" readonly>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Kabupaten/Kota</label>
                        <input type="text" class="form-control" name="kabupaten_kota" value="<?= e($profil['kabupaten_kota']) ?>" readonly>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Provinsi</label>
                        <input type="text" class="form-control" name="provinsi" value="<?= e($profil['provinsi']) ?>" readonly>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Telepon</label>
                        <input type="text" class="form-control" name="telepon" value="<?= e($profil['telepon']) ?>" readonly>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Email</label>
                        <input type="email" class="form-control" name="email" value="<?= e($profil['email']) ?>" readonly>
                    </div>
                    
                    <div class="form-group full-width">
                        <label class="form-label">Website</label>
                        <input type="text" class="form-control" name="website" value="<?= e($profil['website']) ?>" readonly>
                    </div>

                    <div class="form-group full-width">
                        <label class="form-label">Logo Instansi</label>
                        <div class="upload-box" id="uploadBox">
                            <input type="file" name="logo" id="logoInput" accept=".png, .jpg, .jpeg" disabled>
                            <?php if(!empty($profil['logo'])): ?>
                                <img id="logoPreview" src="assets/img/<?= e($profil['logo']) ?>" alt="Logo" class="logo-preview">
                            <?php else: ?>
                                <img id="logoPreview" src="" alt="Preview Logo" class="logo-preview" style="display: none;">
                                <div style="width: 120px; height: 120px; background: #e2e8f0; border-radius: 8px; display: flex; align-items: center; justify-content: center; color: #94a3b8; font-size: 32px;" id="logoPlaceholder">?</div>
                            <?php endif; ?>
                            
                            <div class="upload-text" id="uploadText">
                                <h4 id="fileName"><?= !empty($profil['logo']) ? e($profil['logo']) : 'Pilih File Logo' ?></h4>
                                <p>Format yang didukung: JPG atau PNG. <br>Gunakan gambar landscape dengan latar putih/transparan agar rapi di kop laporan.</p>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="action-bar">
                    <button type="button" class="btn-modern btn-outline" id="btnEdit">Aktifkan Mode Edit</button>
                    <button type="submit" class="btn-modern btn-primary" id="btnSimpan" disabled>Simpan Perubahan</button>
                    <button type="button" class="btn-modern btn-outline" id="btnBatal" style="display: none;" onclick="window.location.reload()">Batalkan</button>
                </div>
            </form>
        </div>
    </div>

</div>

<script>
document.getElementById('btnEdit').addEventListener('click', function() {
    const form = document.getElementById('formProfil');
    const inputs = form.querySelectorAll('.form-control');
    
    // Buka kunci semua input
    inputs.forEach(input => {
        input.removeAttribute('readonly');
    });
    
    // Buka kunci file input
    const fileInput = document.getElementById('logoInput');
    fileInput.removeAttribute('disabled');
    
    // Aktifkan tombol simpan, tampilkan Batal
    document.getElementById('btnSimpan').removeAttribute('disabled');
    document.getElementById('btnBatal').style.display = '';
    
    // Ubah visual tombol edit
    this.setAttribute('disabled', 'true');
    this.textContent = 'Mode Edit Aktif';
    this.style.background = '#e2e8f0';
    this.style.color = '#64748b';
    
    // Fokus ke field pertama
    inputs[0].focus();
});

// Live Preview untuk Upload Logo
document.getElementById('logoInput').addEventListener('change', function(e) {
    const file = e.target.files[0];
    if (file) {
        const reader = new FileReader();
        reader.onload = function(e) {
            const img = document.getElementById('logoPreview');
            img.src = e.target.result;
            img.style.display = 'block';
            
            const placeholder = document.getElementById('logoPlaceholder');
            if (placeholder) placeholder.style.display = 'none';
            
            document.getElementById('fileName').textContent = file.name;
        }
        reader.readAsDataURL(file);
    }
});
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>