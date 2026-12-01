<?php
/**
 * Layout penutup: penutup area konten, script global (tema, menu mobile), dan penutup HTML.
 */
?>
        </main>
    </div>
</div>

<script>
(function () {
    // ==========================================
    // 1. SCRIPT GANTI TEMA (DARK/LIGHT MODE)
    // ==========================================
    var btnTheme = document.getElementById('themeToggleBtn');
    if (btnTheme) {
        btnTheme.addEventListener('click', function () {
            var currentTheme = document.documentElement.getAttribute('data-theme');
            var newTheme = currentTheme === 'dark' ? 'light' : 'dark';
            
            if (newTheme === 'dark') {
                document.documentElement.setAttribute('data-theme', 'dark');
                localStorage.setItem('sp-theme', 'dark');
            } else {
                document.documentElement.removeAttribute('data-theme');
                localStorage.setItem('sp-theme', 'light');
            }
        });
    }

    // ==========================================
    // 2. SCRIPT MENU MOBILE (SIDEBAR TOGGLE)
    // ==========================================
    var btnMenu = document.getElementById('spMenuBtn');
    var sidebar = document.getElementById('spSidebar');
    var overlay = document.getElementById('spOverlay');

    if (btnMenu && sidebar) {
        btnMenu.addEventListener('click', function() {
            sidebar.classList.toggle('sp-sidebar-open');
            if(overlay) overlay.classList.toggle('sp-overlay-open');
        });
    }
    if (overlay) {
        overlay.addEventListener('click', function() {
            sidebar.classList.remove('sp-sidebar-open');
            overlay.classList.remove('sp-overlay-open');
        });
    }

    // ==========================================
    // 3. SCRIPT LONCENG NOTIFIKASI (AJAX)
    // ==========================================
    var btnBell = document.getElementById('notifBell');
    var dropdown = document.getElementById('notifDropdown');
    var badge = document.getElementById('notifBadge');
    var list = document.getElementById('notifList');

    // Jika elemen lonceng ada di halaman ini
    if (btnBell) {
        // Ambil data dari file ajax-notif.php
        fetch('ajax-notif.php')
            .then(res => res.json())
            .then(res => {
                if (res.total > 0) {
                    // Tampilkan badge merah berisi angka
                    badge.textContent = res.total > 99 ? '99+' : res.total;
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
            .catch(err => {
                console.error('Gagal memuat notifikasi', err);
                list.innerHTML = '<div style="padding:20px; text-align:center; color:#64748b; font-size:13px;">Gagal memuat notifikasi.</div>';
            });

        // Logika buka/tutup dropdown saat lonceng diklik
        btnBell.addEventListener('click', function(e) {
            e.stopPropagation(); // Mencegah klik menyebar ke document
            dropdown.style.display = dropdown.style.display === 'none' ? 'block' : 'none';
        });

        // Tutup dropdown jika user klik di area luar dropdown
        document.addEventListener('click', function(e) {
            if (!dropdown.contains(e.target) && e.target !== btnBell) {
                dropdown.style.display = 'none';
            }
        });
    }
    
    // ==========================================
    // 4. SCRIPT KONFIRMASI HAPUS (DATA-CONFIRM)
    // ==========================================
    // Menambahkan konfirmasi pada form yang memiliki atribut data-confirm
    document.querySelectorAll('form[data-confirm]').forEach(function(form) {
        form.addEventListener('submit', function(e) {
            var msg = this.getAttribute('data-confirm');
            if (msg && !confirm(msg)) {
                e.preventDefault();
            }
        });
    });

    // Konfirmasi untuk tombol bulk action
    document.querySelectorAll('[data-bulk-btn]').forEach(function(btn) {
        btn.addEventListener('click', function(e) {
            var form = this.closest('form');
            if (form) {
                var msg = form.getAttribute('data-confirm') || 'Apakah Anda yakin ingin memproses data ini?';
                if (!confirm(msg)) {
                    e.preventDefault();
                }
            }
        });
    });

})();
</script>
</body>
</html>