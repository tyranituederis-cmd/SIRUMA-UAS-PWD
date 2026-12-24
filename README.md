# Aula Akademia (`ruang_kampus`)

Sistem Peminjaman & Manajemen Perubahan Ruangan Kampus berbasis **PHP 8 prosedural murni + MySQLi prosedural murni** (kompatibel **MariaDB 10.4+ XAMPP** & **MySQL 8.0+**) dengan tampilan editorial **Light Fantasy** yang tenang, hangat, dan sepenuhnya *offline-ready* (tanpa CDN JS/framework).

---

## 1. Struktur Folder Proyek

```text
ruang_kampus/
├── assets/
│   ├── hero-kampus.svg     # Ilustrasi hero editorial (mudah diganti foto sendiri)
│   ├── ruang-teori.svg     # Banner ruangan teori / rapat
│   ├── ruang-lab.svg       # Banner laboratorium komputasi
│   ├── ruang-aula.svg      # Banner aula utama
│   ├── style.css           # Design system CSS3 (Light Fantasy tokens)
│   └── app.js              # Interaksi Vanilla ES6+ (Dry-Run AJAX, TTL, modal, search)
├── database.sql            # Skema dual-layer + seed dinamis relatif CURDATE()
├── koneksi.php             # Koneksi DB, keamanan CSRF/session, mesin validasi & transaksi
├── template.php            # Navbar glass-ivory, modal pencarian/konfirmasi, footer
├── index.php               # Landing page editorial
├── login.php               # Login, registrasi mahasiswa, tombol demo DEV_MODE
├── jadwal.php              # Papan jadwal harian/mingguan overlay + katalog ruangan
├── ajukan.php              # Formulir dinamis BOOK / MOVE / ADD / SWAP + live Dry-Run
├── cek_bentrok.php         # Endpoint JSON (Dry-Run, quick search, tandai notif dibaca)
├── tiket.php               # Konfirmasi SWAP, batal, check-in, revert swap, lepas dini
├── admin.php               # Panel Admin/Kaprodi, Force Preempt, CRUD master, Audit Log
└── README.md
```

---

## 2. Panduan Instalasi di XAMPP

1. Ekstrak folder `ruang_kampus/` ke dalam direktori web root XAMPP:
   - Windows: `C:\xampp\htdocs\ruang_kampus\`
   - macOS/Linux: `/Applications/XAMPP/htdocs/ruang_kampus/` atau `/opt/lampp/htdocs/ruang_kampus/`
2. Nyalakan layanan **Apache** dan **MySQL/MariaDB** di XAMPP Control Panel.
3. Import file `database.sql`:
   - **Via phpMyAdmin**: buka `http://localhost/phpmyadmin`, pilih tab **Import**, pilih `ruang_kampus/database.sql`, klik **Go**.
   - **Via CLI (opsional)**:
     ```bash
     mysql -u root < ruang_kampus/database.sql
     ```
4. Jika password `root` MySQL Anda tidak kosong atau port berbeda, sesuaikan konstanta di bagian atas `koneksi.php`:
   ```php
   define('DB_HOST', '127.0.0.1');
   define('DB_USER', 'root');
   define('DB_PASS', '');
   define('DB_NAME', 'ruang_kampus');
   ```
5. Buka aplikasi di peramban: `http://localhost/ruang_kampus/`

> **Catatan keamanan produksi:** Ubah `define('DEV_MODE', false);` di `koneksi.php` sebelum rilis ke lingkungan produksi agar tombol quick-fill akun demo di `login.php` serta detail error teknis tidak ditampilkan.

---

## 3. Daftar Akun Demo (Kata Sandi: `password`)

| Peran | Email | Keterangan |
| :--- | :--- | :--- |
| `ADMIN` | `admin@kampus.test` | Akses penuh approve, reject, Force Preempt, CRUD, & Audit Log |
| `KAPRODI` | `kaprodi@kampus.test` | Tinjauan baca panel admin & pengajuan prioritas P1–P5 |
| `DOSEN` | `hendra@kampus.test` | Dr. Hendra Wijaya (IF101, IF104, SI201) — pemohon `TK-2026-0002` |
| `DOSEN` | `rina@kampus.test` | Rina Kusuma, M.Kom. (IF102, IF104) — penerima konfirmasi `TK-2026-0002` |
| `DOSEN` | `budi@kampus.test` | Budi Santoso, M.T. (IF103, SI201) — pemohon `TK-2026-0003` |
| `PJ_KELAS` | `pj1a@kampus.test` | Arya Pratama (PJ TI-1A) — pemohon `TK-2026-0001` |
| `PJ_KELAS` | `pj1b@kampus.test` | Nadia Putri (PJ TI-1B) |
| `MAHASISWA` | `ormawa@kampus.test` | BEM & Ormawa — pemegang `TK-2026-0004` (P5, target uji Force Preempt) |

---

## 4. Ringkasan Arsitektur Teknis

- **Dual-Layer Overlay (`jadwal_master` + `pengajuan`/`detail_slot`)**: jadwal tetap mingguan tidak pernah ditimpa saat terjadi perubahan. Papan jadwal membaca hasil gabungan *real-time* (`UNION ALL`) antara jadwal master aktif (kecuali yang memiliki `OLD_RELEASE` berstatus `APPROVED` non-`REVERT_SWAP`) dengan baris `NEW_OCCUPY` yang `APPROVED` atau masih dalam *soft lock* aktif (`expires_at > NOW()`).
- **Validasi Bentrok 4 Dimensi (`validasi_bentrok()`)**: memakai perbandingan *half-open interval* `[mulai, selesai)`:
  1. **Ruangan** — termasuk jeda `BUFFER_RUANG` (15 menit) dan status aktif/maintenance.
  2. **Dosen** — buffer 0 menit, dikecualikan hanya untuk *Split Class* sah (`allow_parallel = 1` dan `id_jadwal_ref` sama persis).
  3. **Rombel** — buffer 0 menit, pengecualian *Split Class* sama.
  4. **Kapasitas & Fasilitas** — memvalidasi daya tampung kursi dan daftar fasilitas wajib.
- **Soft Lock TTL 3 Lapis**:
  1. Pasif (*read-time*): overlay dan validasi otomatis mengabaikan baris yang `expires_at <= NOW()`.
  2. Atomik (*state guard*): seluruh `UPDATE` transisi status wajib memeriksa kondisi status + `expires_at > NOW()` dan `mysqli_stmt_affected_rows() === 1`.
  3. Aktif (*cleanup*): `bersihkan_expired()` dijalankan otomatis per request dan dapat dipicu manual dari `admin.php` (memakai pembaruan kondisional atomik tanpa klausul penguncian eksklusif MySQL 8 sehingga mulus di MariaDB 10.4 XAMPP).
- **Anti Race Condition & Deadlock Retry**: setiap transaksi memakai `READ COMMITTED`, `innodb_lock_wait_timeout = 5`, penguncian `FOR UPDATE` berurutan deterministik (`pengajuan` → `ruangan` → `dosen` → `rombel` → `jadwal_master` terurut `ID ASC`), serta pengulangan otomatis error deadlock `1213` hingga 3 kali dengan *jitter backoff* 20–90 ms.

---

## 5. Cara Mengganti Ilustrasi SVG ke Foto Kampus Sendiri

1. Letakkan foto baru Anda (mis. `hero.jpg`, `teori.jpg`, `lab.jpg`, `aula.jpg`) di dalam folder `ruang_kampus/assets/`.
2. Untuk **gambar hero**, ubah baris `<img src="assets/hero-kampus.svg" ...>` di `index.php` menjadi `<img src="assets/hero.jpg" ...>`.
3. Untuk **foto masing-masing ruangan**, masuk ke **Admin → Ruangan & Maintenance → Edit**, lalu ubah kolom **Path Gambar** menjadi `assets/teori.jpg` (atau URL relatif gambar Anda).

---

## 6. Delapan Skenario Uji Manual

1. **BOOK Biasa (+ Uji Buffer 15 Menit & Kapasitas/Fasilitas)**
   - Masuk sebagai `pj1a@kampus.test` → **Ajukan → BOOK**.
   - Pilih ruangan `R-201` pada **Senin mendatang**, jam `10:05–11:30` (jarak hanya 5 menit dari jadwal `IF101` yang berakhir `10:00`). Klik **Cek Ketersediaan** → wajib ditolak (`ROOM_CONFLICT`, buffer 15 menit).
   - Ubah jam menjadi `10:15–12:00` → klik **Cek Ketersediaan** → bebas bentrok. Uji juga mengisi peserta `100` (melebihi kapasitas `45`) atau mencentang `Panggung` → wajib muncul `CAPACITY_EXCEEDED` / `FACILITY_MISSING`.
2. **MOVE `SINGLE_DATE` vs `EFFECTIVE_FROM` (Melewati LIBUR/UTS/UAS)**
   - Masuk sebagai `hendra@kampus.test` → **Ajukan → MOVE**.
   - Pilih jadwal `IF101` Senin `R-201`, pilih cakupan `EFFECTIVE_FROM`, tanggal mulai **Senin mendatang**, ruang tujuan `R-301`, jam `10:30–12:30`.
   - Klik **Cek Ketersediaan** → pastikan sistem mengekspansi seluruh Senin hingga masa berlaku berakhir dan otomatis melaporkan jumlah tanggal `LIBUR`/`UTS`/`UAS` yang dilewati.
3. **ADD Split Class Sah vs Beda Mata Kuliah**
   - Masuk sebagai `admin@kampus.test` → **Ajukan → ADD**.
   - Pilih jadwal `IF101` (Senin 08:00–10:00), centang **Split Class**, pilih ruang `R-301` pada tanggal **Senin mendatang** jam `08:00–10:00` → **Cek Ketersediaan** wajib **LOLOS** karena `allow_parallel = 1` dan `id_jadwal_ref` sama.
   - Hapus centang **Split Class** → wajib **DITOLAK** (`DOSEN_CONFLICT` & `ROMBEL_CONFLICT`).
   - Pilih `IF104` (Hendra / TI-1B, ID jadwal berbeda) pada **Senin mendatang** jam `08:00–10:00` walau **Split Class** dicentang → wajib **DITOLAK** (`DOSEN_CONFLICT` dengan `IF101` Hendra & `ROMBEL_CONFLICT` dengan `IF102` TI-1B).
4. **SWAP 2 Pihak → Konfirmasi → Approve → Revert Swap**
   - Tiket awal `TK-2026-0002` sudah berstatus `WAITING_COUNTERPARTY` dari `hendra@kampus.test` ke `rina@kampus.test`.
   - Masuk sebagai `rina@kampus.test` → **Tiket Saya → Menunggu Konfirmasi SWAP** → klik **Setujui Swap**.
   - Masuk sebagai `admin@kampus.test` → **Admin → Antrean Persetujuan** → klik **Approve Atomik** pada `TK-2026-0002`. Cek `jadwal.php` Senin mendatang: `R-201` dan `R-202` sudah bertukar.
   - Kembali ke **Tiket Saya → Aktif Saya** → klik **Revert Swap** pada `TK-2026-0002`. Kedua jadwal otomatis kembali ke posisi semula tanpa duplikasi baris.
5. **TTL Expired (3 Lapis Soft Lock)**
   - Di phpMyAdmin, jalankan:
     ```sql
     UPDATE pengajuan SET expires_at = DATE_SUB(NOW(), INTERVAL 5 MINUTE) WHERE kode_tiket = 'TK-2026-0001';
     ```
   - Buka `jadwal.php` atau klik **Bersihkan Soft Lock Kedaluwarsa** di `admin.php`. Tiket `TK-2026-0001` otomatis berubah menjadi `EXPIRED`, ruangan `R-301` langsung kosong, dan jejak `EXPIRE_TTL` tercatat di **Audit Log**.
6. **Race Condition 2 Tab Browser Bersamaan**
   - Buka 2 tab browser sebagai `pj1a@kampus.test` dan `pj1b@kampus.test` pada **Ajukan → BOOK** dengan ruangan, tanggal, dan jam identik (mis. `RPT-01` Selasa mendatang `13:00–15:00`).
   - Klik **Kirim Pengajuan** di kedua tab hampir bersamaan. Berkat penguncian deterministik `FOR UPDATE`, hanya **1 tab** yang berhasil masuk `PENDING_ADMIN`, sedangkan tab satunya mendapat pesan bentrok yang rapi.
7. **Force Preempt Prioritas Rendah**
   - Masuk sebagai `admin@kampus.test` → **Ajukan → BOOK**.
   - Pilih `AULA-01`, **Kamis mendatang**, jam `13:00–15:00`, prioritas **P1 · Ujian / Darurat**, peserta `100`, isi alasan.
   - Klik **Cek Ketersediaan** → muncul peringatan `Preemptable: TK-2026-0004 (P5)`. Kirim pengajuan.
   - Buka **Admin → Antrean Persetujuan** → klik **Force Preempt & Approve** → konfirmasi. `TK-2026-0004` berubah ke `PREEMPTED`, pengajuan baru menjadi `APPROVED`, dan kedua pihak tercatat di **Audit Log** & notifikasi.
8. **Lepas Dini (Jadwal Tetap & Tiket Disetujui)**
   - Masuk sebagai `budi@kampus.test` → buka **Jadwal Ruang** pada **Rabu mendatang** → klik **Lepas Dini** pada tiket `TK-2026-0003` (`LAB-01` langsung kosong kembali, sementara jadwal tetap `IF103` di `R-201` pulih), atau klik **Lepas Dini** pada jadwal tetap **Selasa mendatang** `SI201` (`R-201`) sehingga ruangan langsung terbuka dan dapat dipinjam pengguna lain pada jam yang sama.
