# PUSPITA — Pusat Ukuran Statistik Pelayanan Informasi Tingkat Awal

**PUSPITA** adalah sistem informasi berbasis web untuk monitoring, pencatatan, dan verifikasi okupansi rawat inap pada Fasilitas Kesehatan Tingkat Pertama (FKTP) di wilayah kerja **BPJS Kesehatan Cabang Tasikmalaya** (Kota Tasikmalaya, Kabupaten Tasikmalaya, dan Kabupaten Garut).

Aplikasi ini dibangun menggunakan **PHP Native** dan **MySQL/MariaDB** tanpa ketergantungan framework eksternal maupun Composer, sehingga ringan, mudah di-deploy, dan cepat dijalankan pada lingkungan server standar.

---

## ✨ Fitur Utama

### 1. Dashboard & Analitik Okupansi

- Ringkasan statistik real-time: Total FKTP, Total Ruangan, Total Tempat Tidur (Bed), Total Pasien Harian, Hari Irisan (Over Kapasitas), dan Rata-rata **BOR (_Bed Occupancy Rate_)**.
- Grafik peringkat BOR tertinggi per FKTP dengan indikator warna status (Normal $\le 85\%$, Waspada $> 85\%$, dan Over Kapasitas $> 100\%$).
- Grafik proporsi distribusi FKTP berdasarkan wilayah kerja.
- Filter dinamis berdasarkan wilayah kerja, bulan, dan tahun.

### 2. Manajemen Master Data

- **Data FKTP**: Pengelolaan data Puskesmas dan Klinik Pratama beserta fitur pencarian, filter jenis FKTP, detail modal, dan import data massal via CSV.
- **Data Ruangan**: Pengelolaan kapasitas tempat tidur (_bed_) pada masing-masing ruangan di setiap FKTP.

### 3. Pencatatan & Monitoring Okupansi

- **Input Okupansi Harian**: Input jumlah pasien rawat inap harian secara manual maupun unggah massal menggunakan format CSV lengkap dengan fitur pratinjau (_preview_) data.
- **Matriks Okupansi**: Tampilan tabel kalender harian per ruangan dalam satu bulan penuh untuk memantau tingkat keterisian tempat tidur setiap tanggal.
- **Gantt Chart Okupansi**: Visualisasi jadwal dan alokasi pasien rawat inap per ruangan untuk mendeteksi potensi penumpukan atau irisan pasien.
- **Pending / Irisan**: Deteksi otomatis hari rawat inap yang melebihi kapasitas tempat tidur ruangan (_over capacity_) untuk keperluan verifikasi klaim.

### 4. Pelaporan & Ekspor Dokumen

- **Laporan & Berita Acara**: Pembuatan rekapitulasi okupansi bulanan dan Berita Acara Verifikasi Klaim siap cetak (mendukung tampilan kertas putih otomatis saat mencetak/PDF maupun ekspor dokumen).

### 5. Administrasi & Keamanan Sistem

- **Role-Based Access Control (RBAC)**: Pembagian hak akses untuk `admin_bpjs`, `verifikator_bpjs`, `viewer_bpjs`, `admin_fktp`, dan `viewer_fktp` dengan pembatasan cakupan data (_data scoping_) otomatis sesuai wilayah/FKTP.
- **Autentikasi Lengkap**: Login, Ganti Password, serta fitur Lupa Password & Reset Password berbasis email.
- **Log Aktivitas**: Pencatatan riwayat aktivitas pengguna untuk kebutuhan audit trail.
- **Profil Instansi & Tema**: Pengaturan identitas instansi/kop laporan dan dukungan mode tampilan **Light Mode** serta **Dark Mode**.

---

## 🛠️ Teknologi yang Digunakan

- **Backend**: PHP Native (PHP 7.4 / 8.x, PDO MySQL)
- **Database**: MySQL / MariaDB
- **Frontend**: HTML5, CSS3 (Custom CSS Variables & Dark Mode Theme), Vanilla JavaScript
- **Utilitas Bawaan**: Generator PDF (`includes/pdf.php`), XLSX (`includes/xlsx.php`), dan Mailer (`includes/mailer.php`) bawaan tanpa library eksternal.

---

## 📁 Struktur Direktori

```text
puspita/
├── assets/
│   ├── css/                # Stylesheet utama, auth, dan tema formal
│   ├── img/                # Aset gambar & logo instansi
│   └── js/                 # Interaktivitas UI, modal AJAX, dan theme switcher
├── config/
│   ├── database.php        # Konfigurasi koneksi database PDO
│   └── mail.php            # Konfigurasi SMTP untuk fitur reset password
├── includes/
│   ├── auth.php            # Middleware autentikasi & otorisasi role
│   ├── auth_layout.php     # Layout halaman autentikasi
│   ├── footer.php          # Komponen footer global
│   ├── functions.php       # Helper functions (perhitungan BOR, format tanggal, pagination)
│   ├── header.php          # Komponen sidebar, topbar, dan notifikasi
│   ├── mailer.php          # Pengirim email bawaan
│   ├── pdf.php             # Utilitas ekspor PDF
│   └── xlsx.php            # Utilitas ekspor Excel (XLSX)
├── dashboard.php           # Halaman utama ringkasan statistik
├── data-fktp.php           # Manajemen data FKTP
├── data-ruangan.php        # Manajemen data ruangan & kapasitas bed
├── input-okupansi.php      # Form input & import CSV okupansi harian
├── matriks-okupansi.php    # Tabel matriks okupansi bulanan
├── gantt-chart.php         # Visualisasi Gantt chart pasien
├── pending.php             # Monitoring data irisan / over kapasitas
├── laporan.php             # Laporan rekapitulasi & berita acara
├── profil-instansi.php     # Pengaturan profil instansi & kop surat
├── manajemen-user.php      # Pengelolaan akun & hak akses pengguna
├── log-aktivitas.php       # Riwayat aktivitas sistem
├── login.php               # Halaman masuk sistem
├── lupa-password.php       # Permintaan reset password
├── reset-password.php      # Pembaruan password via token
├── ganti-password.php      # Ubah password akun aktif
└── index.php               # Entry point & redirect otomatis
```

---

## 🚀 Panduan Instalasi & Konfigurasi

### 1. Prasyarat Server

- Web Server (Apache / Nginx / Laragon / XAMPP)
- PHP versi 7.4 atau 8.0+ (dengan ekstensi `pdo_mysql`, `mbstring`, `openssl`)
- MySQL 5.7+ atau MariaDB 10.3+

### 2. Clone Repository

```bash
git clone https://github.com/raiakmal/puspita.git
cd puspita
```

### 3. Konfigurasi Database & Email

1. Buat database baru di MySQL/MariaDB (misalnya `puspita_db`) dan impor struktur tabel/data awal Anda.
2. Sesuaikan konfigurasi koneksi pada file `config/database.php`:
   ```php
   // Contoh konfigurasi di config/database.php
   $host = 'localhost';
   $db   = 'puspita_db';
   $user = 'root';
   $pass = '';
   ```
3. _(Opsional)_ Sesuaikan konfigurasi SMTP pada file `config/mail.php` apabila ingin mengaktifkan pengiriman email untuk fitur **Lupa Password**.

### 4. Jalankan Aplikasi

Letakkan folder proyek di dalam direktori web server (`htdocs` pada XAMPP atau `www` pada Laragon), lalu akses melalui browser:

```text
http://localhost/puspita
```

---

## 🔒 Catatan Keamanan

- Pastikan file `config/database.php` dan `config/mail.php` telah dimasukkan ke dalam `.gitignore` sebelum melakukan _push_ ke repository publik agar kredensial server dan SMTP tetap aman.
- Segera ubah password akun administrator bawaan setelah proses instalasi selesai.

---

## 📄 Lisensi

Dikembangkan oleh Haifa Celeryn dan Muhammad Rai Akmal untuk tugas capstone project tentang kebutuhan internal monitoring pelayanan rawat inap FKTP yang bekerja sama dengan **BPJS Kesehatan Cabang Tasikmalaya — Bidang PMU**.
