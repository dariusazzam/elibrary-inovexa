# Fitur Aplikasi eLibrary Inovexa

Dokumen ini merangkum seluruh fitur aplikasi perpustakaan **eLibrary Inovexa** (sistem perpustakaan digital berbasis web) yang ada di repository ini.

## Ringkasan Teknis

- **Framework:** Laravel 13 (PHP 8.3)
- **Frontend:** Blade + Tailwind CSS 4 + Vite 8
- **Basis data:** MySQL/relasional dengan 11 model Eloquent
- **Peran pengguna:** `member` (Anggota), `admin` (Admin/Petugas), `super` (Super Admin)
- **Proteksi akses:** middleware `EnsureRole` / `CheckRole` per grup route

---

## 1. Fitur Publik (tanpa login)

- **Beranda** (`/`) — pencarian cepat, filter topik, menampilkan 3 buku unggulan + jumlah hasil.
- **Katalog OPAC** (`/katalog`) — daftar seluruh koleksi buku dengan pencarian & filter topik.
- **Filter koleksi** berdasarkan kata kunci (judul/pengarang/penerbit/ISBN) dan topik/kategori.
- **Statistik katalog** — jumlah buku, eksemplar, dan buku populer.
- **Sampul buku** — dukungan file gambar sampul (folder `public/foto`).
- **Reservasi buku** (`POST /reservasi/{id}`) — khusus anggota yang sudah login; masuk antrean atau klaim ambil dalam 24 jam.

## 2. Autentikasi & Akun

- **Login multi-peran** (`/masuk/{role}`) untuk Anggota, Admin/Petugas, dan Super Admin.
- **Login fleksibel** memakai Nomor Anggota/NPM, NIK, atau email + kata sandi.
- **Pendaftaran mandiri anggota** (`/daftar`) — pembuatan nomor anggota & email otomatis.
- **Lupa kata sandi / reset sandi mandiri** (`/lupa-sandi`).
- **Keamanan sesi** — sesi terisolasi antar akun, akun nonaktif/suspend ditolak, pencatatan audit log saat login.
- **Logout** (`/keluar`).

## 3. Fitur Anggota (`member`)

- **Dashboard anggota** dengan ringkasan aktivitas.
- **Profil anggota** — perbarui data profil (`POST /dashboard/profil`).
- **Riwayat baca / E-Library** — koleksi buku digital (e-book) yang dapat diakses anggota (`/dashboard/elib/baca/{id}` reader dengan dukungan DRM).
- **Reservasi** — buat reservasi dan batalkan reservasi.
- **Perpanjangan pinjaman** — ajukan perpanjangan masa pinjam (`POST /peminjaman/{id}/perpanjang`).
- **Kartu anggota** — termasuk cetak kartu.

## 4. Fitur Admin / Petugas (`admin`)

- **Dashboard panel admin** yang memakai data nyata (bukan mockup).
- **Sirkulasi:**
  - Peminjaman buku (`/sirkulasi`).
  - Pengembalian buku (`/sirkulasi/{id}/kembali`).
  - Mode kiosk peminjaman mandiri (`/sirkulasi/kiosk`).
  - Perpanjangan pinjaman (`/sirkulasi/perpanjang`).
  - **Drop box** pengembalian + verifikasi (satuan atau semua sekaligus).
  - **Verifikasi denda** (`/sirkulasi/denda/verifikasi`).
- **Reservasi (petugas):** simpan/lokasi ambil, penugasan loker, tandai siap, serahkan ke anggota, pembatalan, kirim pengingat, dan **cetak daftar ambil**.
- **Kelola Anggota:**
  - Tambah, verifikasi, dan perpanjang keanggotaan.
  - **Impor anggota** (unduh template, pratinjau, simpan, batal, laporan galat).
  - Ekspor anggota ke CSV dan **cetak kartu anggota**.
- **Katalog & Stok:**
  - Tambah buku dan pengelolaan eksemplar (`/stok`, `/stok/{book}/eksemplar`).
  - Ekspor koleksi CSV dan **cetak label** koleksi.
  - **Impor katalog buku** (template, pratinjau, simpan, batal, laporan galat).
- **E-Library (admin):** tambah koleksi digital, impor koleksi digital, dan **broadcast notifikasi**.
- **Laporan:** pengaturan kop surat, jadwal laporan, laporan kustom, dan ekspor rekap sirkulasi CSV.

## 5. Fitur Super Admin (`super`)

Super Admin memiliki 9 modul lengkap:

1. **Dashboard Super Admin** — statistik & ringkasan sistem menyeluruh.
2. **Kelola & Hak Akses Pengguna (RBAC):** buat/ubah/hapus pengguna, aktif-nonaktifkan, reset sandi, cabut sesi (revoke), aksi massal, pengaturan RBAC, pembuatan role kustom, dan ekspor daftar pengguna.
3. **Kelola Data Anggota:** registrasi, ubah, aksi massal, pengaturan kuota pinjam, verifikasi, aktif-nonaktifkan, hapus, dan ekspor anggota.
4. **Kelola Eksemplar Buku:** buat/ubah/hapus buku, tambah/hapus eksemplar, dan ekspor data buku.
5. **Kelola Sirkulasi:** kebijakan sirkulasi, peminjaman & pengembalian langsung, persetujuan/penolakan **dispensasi denda**, dan ekspor sirkulasi.
6. **Kelola Reservasi & Notifikasi:** ubah status reservasi, buat reservasi, dan konfigurasi reservasi.
7. **Kelola E-Library:** buat/ubah/hapus e-book dan toggle proteksi **DRM**.
8. **Audit Log & Backup Sistem:** trigger backup, unduh & verifikasi backup, serta ekspor audit log.
9. **Laporan Keseluruhan:** ekspor laporan berdasarkan tipe (buku, anggota, peminjaman, pengembalian, dsb).

## 6. Fitur Teknis Pendukung

- **Pemindai barcode kamera** (`public/js/barcode-scanner.js`) untuk pemindaian ISBN/barcode buku.
- **Encoder Code 128 + cetak label/kartu** (barcode SVG) pada slip, label koleksi, dan kartu anggota.
- **Notifikasi & broadcast** ke anggota.
- **Audit log** setiap aktivitas penting (autentikasi, pengelolaan, keamanan).
- **Backup** data (trigger, unduh, verifikasi).
- **Impor/ekspor** CSV/Excel untuk anggota dan katalog buku.

## 7. Model & Tabel Data

- **Model Eloquent:** `User`, `Role`, `Book`, `BookCopy`, `Category`, `Ebook`, `Loan`, `LoanDetail`, `Reservation`, `ReturnBook`, `SystemSetting`.
- **Migrasi tabel:** `roles`, `users`, `categories`, `books`, `book_copies`, `ebooks`, `loans`, `loan_details`, `returns`, `reservations`, `system_settings`, plus indeks performa dan kolom profil/kebijakan pengguna.

## 8. Pengujian

Tersedia feature test: `LibraryCirculationTest`, `MembersImportTest`, `DigitalCollectionTest`, `MemberAccessTest`, `SuperAdminFeatureTest`, `RoleIntegrationRevisionTest`.

---

*Dibuat otomatis dari analisis kode pada repository `elibrary-inovexa`.*
