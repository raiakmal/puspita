<script>
document.addEventListener("DOMContentLoaded", function() {
    const btnBell = document.getElementById('notifBell');
    const dropdown = document.getElementById('notifDropdown');
    const badge = document.getElementById('notifBadge');
    const list = document.getElementById('notifList');

    // Jika elemen lonceng ada di halaman ini
    if (btnBell) {
        // 1. Ambil data dari file ajax-notif.php
        fetch('ajax-notif.php')
            .then(res => res.json())
            .then(res => {
                if (res.total > 0) {
                    // Tampilkan badge merah berisi angka
                    badge.textContent = res.total;
                    badge.style.display = 'flex';
                    
                    // Buat daftar list di dalam dropdown
                    let html = '';
                    res.data.forEach(f => {
                        html += `
                            <a href="input-okupansi.php?fktp_id=${f.id}" style="display:block; padding:12px; border-radius:8px; text-decoration:none; color:#1e293b; font-size:13px; border-bottom:1px solid #f1f5f9; transition:background 0.2s;" onmouseover="this.style.background='#f8fafc'" onmouseout="this.style.background='transparent'">
                                <div style="font-weight:800;">${f.nama_fktp}</div>
                                <div style="font-size:12px; color:#ef4444; font-weight:600; margin-top:4px;">Belum input data hari ini</div>
                            </a>
                        `;
                    });
                    list.innerHTML = html;
                } else {
                    // Jika tidak ada yang telat
                    list.innerHTML = '<div style="padding:20px; text-align:center; color:#10b981; font-weight:600; font-size:13px;">Semua FKTP sudah input data hari ini. Hebat!</div>';
                }
            })
            .catch(() => {
                list.innerHTML = '<div style="padding:20px; text-align:center; color:#64748b; font-size:13px;">Gagal memuat notifikasi.</div>';
            });

        // 2. Logika buka/tutup dropdown saat lonceng diklik
        btnBell.addEventListener('click', function(e) {
            e.stopPropagation(); // Mencegah klik menyebar ke document
            dropdown.style.display = dropdown.style.display === 'none' ? 'block' : 'none';
        });

        // 3. Tutup dropdown jika user klik di area luar dropdown
        document.addEventListener('click', function(e) {
            if (!dropdown.contains(e.target) && e.target !== btnBell) {
                dropdown.style.display = 'none';
            }
        });
    }
});
</script>