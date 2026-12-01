<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

// Hanya Admin BPJS yang diizinkan melihat log aktivitas sistem
requireRole(['admin_bpjs']);
$pdo = getConnection();

const PER_PAGE_LOG = 50;
$page = inputInt($_GET, 'page', 1, 1, 1000000);

// Filter
$fUser = inputInt($_GET, 'user', 0, 0, PHP_INT_MAX);
$fCari = trim((string)($_GET['q'] ?? ''));
$fDari = tanggalValid((string)($_GET['dari'] ?? '')) ? (string)$_GET['dari'] : '';
$fSampai = tanggalValid((string)($_GET['sampai'] ?? '')) ? (string)$_GET['sampai'] : '';

// Kategori aktivitas
$KATEGORI = [
    'auth'    => ['Login / Logout',      "(l.aktivitas LIKE '%Login%' OR l.aktivitas LIKE '%Logout%' OR l.aktivitas LIKE '%password%' OR l.aktivitas LIKE '%Password%')"],
    'io'      => ['Impor / Ekspor',      "(l.aktivitas LIKE '%mpor%' OR l.aktivitas LIKE '%kspor%')"],
    'data'    => ['Perubahan data',      "(l.aktivitas LIKE '%Tambah%' OR l.aktivitas LIKE '%Ubah%' OR l.aktivitas LIKE '%Hapus%' OR l.aktivitas LIKE '%Input%' OR l.aktivitas LIKE '%Hitung ulang%')"],
    'setting' => ['Pengaturan & User',   "(l.aktivitas LIKE '%Profil%' OR l.aktivitas LIKE '%user%' OR l.aktivitas LIKE '%User%')"],
];
function kategoriLog(string $a): array {
    if (preg_match('/gagal|ditolak/i', $a)) return ['warn', 'Peringatan'];
    if (preg_match('/login|logout|password/i', $a)) return ['auth', 'Akses'];
    if (preg_match('/mpor|kspor/i', $a)) return ['io', 'Impor/Ekspor'];
    if (preg_match('/profil|user/i', $a)) return ['setting', 'Pengaturan'];
    return ['data', 'Data'];
}
$fKat = (string)($_GET['kat'] ?? '');
if (!isset($KATEGORI[$fKat])) $fKat = '';

$where = ' WHERE 1=1'; $param = [];
if ($fUser > 0)   { $where .= ' AND l.user_id = ?'; $param[] = $fUser; }
if ($fCari !== '') {
    $where .= ' AND (l.aktivitas LIKE ? OR l.detail LIKE ? OR l.ip_address LIKE ?)';
    $like = '%' . addcslashes(mb_substr($fCari, 0, 80), '%_\\') . '%';
    array_push($param, $like, $like, $like);
}
if ($fKat !== '') { $where .= ' AND ' . $KATEGORI[$fKat][1]; }
if ($fDari !== '')   { $where .= ' AND l.created_at >= ?'; $param[] = $fDari . ' 00:00:00'; }
if ($fSampai !== '') { $where .= ' AND l.created_at <= ?'; $param[] = $fSampai . ' 23:59:59'; }

$st = $pdo->prepare('SELECT COUNT(l.id) FROM log_aktivitas l' . $where);
$st->execute($param);
$total = (int)$st->fetchColumn();
$totalPages = max(1, (int)ceil($total / PER_PAGE_LOG));
$page = min($page, $totalPages);
$offset = ($page - 1) * PER_PAGE_LOG;

$st = $pdo->prepare('SELECT l.created_at, u.username, l.aktivitas, l.tabel_terkait, l.detail, l.ip_address
    FROM log_aktivitas l LEFT JOIN users u ON l.user_id = u.id' . $where . ' ORDER BY l.created_at DESC, l.id DESC LIMIT ' . PER_PAGE_LOG . ' OFFSET ' . $offset);
$st->execute($param);
$logs = $st->fetchAll();

$daftarUser = $pdo->query('SELECT id, username FROM users ORDER BY username')->fetchAll();
$qs = array_filter(['user' => $fUser ?: '', 'kat' => $fKat, 'q' => $fCari, 'dari' => $fDari, 'sampai' => $fSampai], function ($v) { return $v !== '' && $v !== null; });

$pageTitle = 'Log Aktivitas';
include __DIR__ . '/includes/header.php';
?>

<style>
    /* ==========================================
       CSS MODERN ENTERPRISE (DESAIN KOTAK TIMBUL)
       ========================================== */
    .page-wrap { width: 100%; max-width: 100%; margin: 0 auto; padding-bottom: 40px; }

    /* Filter Bar Elegan */
    .filter-card {
        background: #ffffff; border: 1px solid #cbd5e1; border-radius: 12px;
        padding: 20px 24px; margin-bottom: 24px; display: flex; flex-wrap: wrap;
        align-items: flex-end; gap: 16px; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05);
    }
    .filter-group { display: flex; flex-direction: column; gap: 8px; flex: 1; min-width: 150px; }
    .filter-group.wide { flex: 2; min-width: 250px; }
    .filter-label { font-size: 13px; font-weight: 800; color: #475569; text-transform: uppercase; letter-spacing: 0.5px; }
    .filter-control {
        padding: 12px 16px; border-radius: 8px; border: 1px solid #94a3b8; background: #f8fafc;
        font-size: 14.5px; font-weight: 600; color: #0f172a; outline: none; transition: all 0.2s; width: 100%;
    }
    .filter-control:focus { border-color: #0284c7; background: #ffffff; box-shadow: 0 0 0 3px rgba(2,132,199,0.1); }
    
    .btn-primary-modern {
        display: inline-flex; align-items: center; justify-content: center; gap: 8px;
        padding: 12px 24px; border-radius: 8px; font-size: 15px; font-weight: 700;
        background: #1e293b; color: #ffffff; border: none; cursor: pointer;
        transition: all 0.2s; height: 46px; box-shadow: 0 4px 12px rgba(30,41,59,0.2);
    }
    .btn-primary-modern:hover { background: #0f172a; transform: translateY(-1px); }

    .btn-outline-modern {
        display: inline-flex; align-items: center; justify-content: center; gap: 8px;
        padding: 12px 24px; border-radius: 8px; font-size: 15px; font-weight: 700;
        background: #ffffff; color: #475569; border: 2px solid #cbd5e1; text-decoration: none;
        transition: all 0.2s; height: 46px;
    }
    .btn-outline-modern:hover { background: #f8fafc; border-color: #94a3b8; }

    /* Desain List Kartu Timbul */
    .log-list { display: flex; flex-direction: column; gap: 16px; }

    .log-card {
        background: #ffffff; border: 1px solid #e2e8f0; border-radius: 12px;
        padding: 20px 24px; display: flex; align-items: center; gap: 24px;
        box-shadow: 0 4px 6px -1px rgba(0,0,0,0.04); transition: all 0.2s ease;
        position: relative; overflow: hidden;
    }
    /* Efek timbul saat di-hover */
    .log-card:hover { 
        transform: translateY(-2px); 
        box-shadow: 0 10px 15px -3px rgba(0,0,0,0.1); 
        border-color: #94a3b8;
    }
    
    /* Garis Warna di Kiri sebagai Indikator Kategori */
    .log-card::before {
        content: ''; position: absolute; left: 0; top: 0; bottom: 0; width: 4px;
    }
    .log-card.cat-auth::before { background: #0284c7; }
    .log-card.cat-io::before { background: #10b981; }
    .log-card.cat-data::before { background: #f59e0b; }
    .log-card.cat-setting::before { background: #8b5cf6; }
    .log-card.cat-warn::before { background: #ef4444; }

    /* Bagian Kiri (Waktu & User) */
    .log-meta { width: 180px; flex-shrink: 0; display: flex; flex-direction: column; gap: 6px; border-right: 1px solid #e2e8f0; padding-right: 20px;}
    .log-time { font-size: 14px; font-weight: 800; color: #1e293b; }
    .log-user { font-size: 13px; font-weight: 700; color: #0284c7; display: flex; align-items: center; gap: 6px; }
    
    /* Bagian Tengah (Aktivitas & Detail) */
    .log-content { flex: 1; display: flex; flex-direction: column; gap: 8px; }
    .log-title { display: flex; align-items: center; gap: 12px; }
    .log-activity { font-size: 16px; font-weight: 800; color: #0f172a; }
    .log-detail { font-size: 14px; color: #475569; line-height: 1.5; }
    
    /* Badge Kategori */
    .badge-cat {
        display: inline-flex; align-items: center; padding: 4px 10px; border-radius: 6px;
        font-size: 11px; font-weight: 800; letter-spacing: 0.5px; white-space: nowrap; text-transform: uppercase;
    }
    .badge-cat.cat-auth { background: #e0f2fe; color: #0369a1; }
    .badge-cat.cat-io { background: #dcfce7; color: #15803d; }
    .badge-cat.cat-data { background: #fef3c7; color: #b45309; }
    .badge-cat.cat-setting { background: #f3e8ff; color: #7e22ce; }
    .badge-cat.cat-warn { background: #fee2e2; color: #b91c1c; }

    /* Bagian Kanan (Tabel Terkait & IP) */
    .log-side { width: 200px; flex-shrink: 0; display: flex; flex-direction: column; gap: 8px; align-items: flex-end; text-align: right; }
    .log-table { font-size: 12px; font-weight: 800; color: #64748b; background: #f1f5f9; padding: 4px 10px; border-radius: 6px; font-family: monospace; }
    .log-ip { font-size: 13px; font-weight: 600; color: #94a3b8; display: flex; align-items: center; gap: 6px; }

    /* Pagination Container */
    .pagination-wrap {
        background: #ffffff; border: 1px solid #cbd5e1; border-radius: 12px;
        padding: 16px 24px; margin-top: 24px; display: flex; justify-content: space-between; align-items: center;
        box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05); font-size: 14px; color: #64748b; font-weight: 500;
    }
    
    @media (max-width: 900px) {
        .log-card { flex-direction: column; align-items: flex-start; gap: 16px; }
        .log-meta { width: 100%; border-right: none; border-bottom: 1px solid #e2e8f0; padding-bottom: 12px; padding-right: 0; flex-direction: row; justify-content: space-between;}
        .log-side { width: 100%; flex-direction: row; align-items: center; justify-content: space-between; text-align: left; }
    }
</style>

<div class="page-wrap">

    <!-- Filter -->
    <form method="get" class="filter-card">
        <div class="filter-group">
            <label class="filter-label" for="user">User</label>
            <select class="filter-control" id="user" name="user" data-autosubmit>
                <option value="0">Semua user</option>
                <?php foreach ($daftarUser as $du): ?><option value="<?= (int)$du['id'] ?>" <?= $fUser === (int)$du['id'] ? 'selected' : '' ?>><?= e($du['username']) ?></option><?php endforeach; ?>
            </select>
        </div>
        
        <div class="filter-group">
            <label class="filter-label" for="kat">Kategori</label>
            <select class="filter-control" id="kat" name="kat" data-autosubmit>
                <option value="">Semua kategori</option>
                <?php foreach ($KATEGORI as $kk => $kv): ?><option value="<?= e($kk) ?>" <?= $fKat === $kk ? 'selected' : '' ?>><?= e($kv[0]) ?></option><?php endforeach; ?>
            </select>
        </div>
        
        <div class="filter-group wide">
            <label class="filter-label" for="q">Pencarian (Aktivitas / Detail / IP)</label>
            <input class="filter-control" type="search" id="q" name="q" value="<?= e($fCari) ?>" placeholder="mis. Login gagal, Import, 192.168...">
        </div>
        
        <div class="filter-group">
            <label class="filter-label" for="dari">Dari Tanggal</label>
            <input class="filter-control" type="date" id="dari" name="dari" value="<?= e($fDari) ?>">
        </div>
        
        <div class="filter-group">
            <label class="filter-label" for="sampai">Sampai Tanggal</label>
            <input class="filter-control" type="date" id="sampai" name="sampai" value="<?= e($fSampai) ?>">
        </div>
        
        <div style="display:flex; gap:12px;">
            <button type="submit" class="btn-primary-modern">Terapkan</button>
            <?php if ($qs): ?>
                <a href="log-aktivitas.php" class="btn-outline-modern">Reset</a>
            <?php endif; ?>
        </div>
    </form>

    <!-- List Log (Kotak Timbul) -->
    <div class="log-list">
        <?php if (!$logs): ?>
            <div style="background:#ffffff; border:1px dashed #cbd5e1; padding:40px; text-align:center; color:#94a3b8; border-radius:12px;">
                Belum ada log aktivitas yang sesuai dengan filter.
            </div>
        <?php endif; ?>
        
        <?php foreach ($logs as $log): 
            $t = strtotime($log['created_at']);
            $bulanSingkat = mb_substr(namaBulan((int)date('n', $t)), 0, 3);
            $waktu = date('d', $t) . ' ' . $bulanSingkat . ' ' . date('Y', $t) . ', ' . date('H:i', $t);
            
            [$kc, $kl] = kategoriLog((string)$log['aktivitas']);
        ?>
            <div class="log-card cat-<?= e($kc) ?>">
                
                <!-- Kiri: Waktu & User -->
                <div class="log-meta">
                    <div class="log-time"><?= e($waktu) ?></div>
                    <div class="log-user">
                        <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg>
                        <?= e($log['username'] ?? 'Sistem') ?>
                    </div>
                </div>

                <!-- Tengah: Aktivitas & Detail -->
                <div class="log-content">
                    <div class="log-title">
                        <span class="badge-cat cat-<?= e($kc) ?>"><?= e($kl) ?></span>
                        <span class="log-activity"><?= e($log['aktivitas']) ?></span>
                    </div>
                    <div class="log-detail"><?= e($log['detail'] ?: '—') ?></div>
                </div>

                <!-- Kanan: Tabel Terkait & IP -->
                <div class="log-side">
                    <?php if($log['tabel_terkait']): ?>
                        <div class="log-table"><?= e($log['tabel_terkait']) ?></div>
                    <?php endif; ?>
                    <div class="log-ip">
                        <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M21 12a9 9 0 01-9 9m9-9a9 9 0 00-9-9m9 9H3m9 9a9 9 0 01-9-9m9 9c1.657 0 3-4.03 3-9s-1.343-9-3-9m0 18c-1.657 0-3-4.03-3-9s1.343-9 3-9m-9 9a9 9 0 019-9"></path></svg>
                        <?= e($log['ip_address'] ?: '—') ?>
                    </div>
                </div>
                
            </div>
        <?php endforeach; ?>
    </div>

    <!-- Pagination -->
    <div class="pagination-wrap">
        <span>Menampilkan <strong><?= $total === 0 ? 0 : $offset + 1 ?>–<?= min($offset + PER_PAGE_LOG, $total) ?></strong> dari <strong><?= fmtAngka($total) ?></strong> baris log</span>
        <div><?php renderPagination($page, $totalPages, $qs); ?></div>
    </div>

</div>

<?php include __DIR__ . '/includes/footer.php'; ?>