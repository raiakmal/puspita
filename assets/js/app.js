/**
 * PUSPITA — JavaScript murni (tanpa library).
 * Fitur: tema gelap/terang, sidebar mobile, alert, auto-submit filter, konfirmasi hapus.
 */
(function () {
    'use strict';

    var ICON_SUN  = '<svg class="sp-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M6.3 17.7l-1.4 1.4M19.1 4.9l-1.4 1.4"/></svg>';
    var ICON_MOON = '<svg class="sp-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg>';

    /* ---------- 1. Tema gelap / terang ---------- */
    var themeBtn = document.getElementById('themeToggleBtn');
    function renderThemeIcon() {
        if (!themeBtn) return;
        var dark = document.documentElement.getAttribute('data-theme') === 'dark';
        themeBtn.innerHTML = dark ? ICON_SUN : ICON_MOON;
    }
    if (themeBtn) {
        themeBtn.addEventListener('click', function () {
            var html = document.documentElement;
            var dark = html.getAttribute('data-theme') === 'dark';
            if (dark) { html.removeAttribute('data-theme'); } else { html.setAttribute('data-theme', 'dark'); }
            try { localStorage.setItem('sp-theme', dark ? 'light' : 'dark'); } catch (e) {}
            renderThemeIcon();
        });
        renderThemeIcon();
    }

    /* ---------- 2. Sidebar (mobile) ---------- */
    var menuBtn = document.getElementById('spMenuBtn');
    var overlay = document.getElementById('spOverlay');
    function toggleSidebar(open) {
        document.body.classList.toggle('sp-sidebar-open', open);
    }
    if (menuBtn) menuBtn.addEventListener('click', function () {
        toggleSidebar(!document.body.classList.contains('sp-sidebar-open'));
    });
    if (overlay) overlay.addEventListener('click', function () { toggleSidebar(false); });

    /* ---------- 3. Tutup alert ---------- */
    document.addEventListener('click', function (ev) {
        var btn = ev.target.closest('[data-dismiss="alert"]');
        if (btn && btn.parentNode) btn.parentNode.remove();
    });

    /* ---------- 4. Auto-submit form ---------- */
    document.querySelectorAll('select[data-autosubmit], input[data-autosubmit]').forEach(function (el) {
        el.addEventListener('change', function () { if (el.form) el.form.submit(); });
    });

    /* ---------- 5. Konfirmasi Hapus ---------- */
    document.addEventListener('submit', function (ev) {
        var form = ev.target;
        var msg = form.getAttribute && form.getAttribute('data-confirm');
        if (msg && !window.confirm(msg)) ev.preventDefault();
    });

    /* ---------- 6. Tampilkan/sembunyikan password di login ---------- */
    var togglePw = document.getElementById('togglePassword');
    var pwInput = document.getElementById('password');
    if (togglePw && pwInput) {
        togglePw.addEventListener('click', function () {
            var show = pwInput.type === 'password';
            pwInput.type = show ? 'text' : 'password';
            togglePw.textContent = show ? 'Sembunyikan' : 'Tampilkan';
        });
    }
})();