-- =====================================================================
-- AULA AKADEMIA — Sistem Peminjaman & Manajemen Perubahan Ruangan Kampus
-- Arsitektur Database Dual-Layer (MariaDB 10.4+ / MySQL 8.0+ Compatible)
-- =====================================================================

SET NAMES utf8mb4;
SET time_zone = '+07:00';

CREATE DATABASE IF NOT EXISTS ruang_kampus
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE ruang_kampus;

-- Hapus tabel lama dalam urutan FK terbalik (aman untuk re-import bersih)
SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS notifikasi;
DROP TABLE IF EXISTS audit_log;
DROP TABLE IF EXISTS detail_slot;
DROP TABLE IF EXISTS pengajuan;
DROP TABLE IF EXISTS kalender_akademik;
DROP TABLE IF EXISTS jadwal_master;
DROP TABLE IF EXISTS users;
DROP TABLE IF EXISTS matkul;
DROP TABLE IF EXISTS rombel;
DROP TABLE IF EXISTS dosen;
DROP TABLE IF EXISTS ruangan;
SET FOREIGN_KEY_CHECKS = 1;

-- 1. ruangan
CREATE TABLE ruangan (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  kode VARCHAR(20) NOT NULL,
  nama VARCHAR(120) NOT NULL,
  gedung VARCHAR(80) NOT NULL,
  lantai TINYINT UNSIGNED NOT NULL DEFAULT 1,
  kapasitas SMALLINT UNSIGNED NOT NULL DEFAULT 30,
  tipe ENUM('teori','lab','aula','rapat') NOT NULL DEFAULT 'teori',
  fasilitas VARCHAR(255) NOT NULL DEFAULT '',
  gambar_url VARCHAR(255) NULL DEFAULT NULL,
  status_aktif TINYINT(1) NOT NULL DEFAULT 1,
  catatan_maintenance VARCHAR(255) NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ruangan_kode (kode)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. dosen
CREATE TABLE dosen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  nidn VARCHAR(30) NOT NULL,
  nama VARCHAR(120) NOT NULL,
  email VARCHAR(120) NULL DEFAULT NULL,
  prodi VARCHAR(100) NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_dosen_nidn (nidn)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. rombel
CREATE TABLE rombel (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  kode VARCHAR(30) NOT NULL,
  nama VARCHAR(120) NOT NULL,
  angkatan INT NOT NULL,
  jumlah_mahasiswa SMALLINT UNSIGNED NOT NULL DEFAULT 30,
  prodi VARCHAR(100) NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_rombel_kode (kode)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. matkul
CREATE TABLE matkul (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  kode VARCHAR(30) NOT NULL,
  nama VARCHAR(120) NOT NULL,
  sks TINYINT UNSIGNED NOT NULL DEFAULT 3,
  PRIMARY KEY (id),
  UNIQUE KEY uq_matkul_kode (kode)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. users
CREATE TABLE users (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  nama VARCHAR(120) NOT NULL,
  email VARCHAR(120) NOT NULL,
  password VARCHAR(255) NOT NULL,
  role ENUM('ADMIN','KAPRODI','DOSEN','PJ_KELAS','MAHASISWA') NOT NULL DEFAULT 'MAHASISWA',
  id_dosen INT UNSIGNED NULL DEFAULT NULL,
  id_rombel INT UNSIGNED NULL DEFAULT NULL,
  aktif TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_email (email),
  KEY idx_users_dosen (id_dosen),
  KEY idx_users_rombel (id_rombel),
  CONSTRAINT fk_users_dosen FOREIGN KEY (id_dosen) REFERENCES dosen (id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_users_rombel FOREIGN KEY (id_rombel) REFERENCES rombel (id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. jadwal_master (Layer 1 — jadwal tetap mingguan)
CREATE TABLE jadwal_master (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  id_matkul INT UNSIGNED NOT NULL,
  id_dosen INT UNSIGNED NOT NULL,
  id_rombel INT UNSIGNED NOT NULL,
  id_ruangan INT UNSIGNED NOT NULL,
  hari TINYINT UNSIGNED NOT NULL COMMENT 'ISO: 1=Senin .. 7=Minggu',
  jam_mulai TIME NOT NULL,
  jam_selesai TIME NOT NULL,
  berlaku_mulai DATE NOT NULL,
  berlaku_selesai DATE NOT NULL,
  aktif TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  KEY idx_jm_hari_rentang (hari, berlaku_mulai, berlaku_selesai),
  KEY idx_jm_ruangan (id_ruangan),
  KEY idx_jm_dosen (id_dosen),
  KEY idx_jm_rombel (id_rombel),
  KEY idx_jm_matkul (id_matkul),
  CONSTRAINT fk_jm_matkul FOREIGN KEY (id_matkul) REFERENCES matkul (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_jm_dosen FOREIGN KEY (id_dosen) REFERENCES dosen (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_jm_rombel FOREIGN KEY (id_rombel) REFERENCES rombel (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_jm_ruangan FOREIGN KEY (id_ruangan) REFERENCES ruangan (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. kalender_akademik
CREATE TABLE kalender_akademik (
  tanggal DATE NOT NULL,
  jenis ENUM('AKTIF','LIBUR','UTS','UAS') NOT NULL DEFAULT 'AKTIF',
  keterangan VARCHAR(255) NOT NULL DEFAULT '',
  PRIMARY KEY (tanggal)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. pengajuan (Layer 2 — Header transaksi perubahan & peminjaman)
CREATE TABLE pengajuan (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  kode_tiket VARCHAR(30) NOT NULL,
  tipe_aksi ENUM('BOOK','MOVE','ADD','SWAP','REVERT_SWAP','RELEASE') NOT NULL,
  cakupan ENUM('SINGLE_DATE','EFFECTIVE_FROM') NOT NULL DEFAULT 'SINGLE_DATE',
  pemohon_id INT UNSIGNED NOT NULL,
  pihak_terkait_id INT UNSIGNED NULL DEFAULT NULL,
  parent_pengajuan_id INT UNSIGNED NULL DEFAULT NULL,
  status ENUM('WAITING_COUNTERPARTY','PENDING_ADMIN','APPROVED','REJECTED','EXPIRED','CANCELLED','PREEMPTED') NOT NULL DEFAULT 'PENDING_ADMIN',
  prioritas TINYINT UNSIGNED NOT NULL DEFAULT 3,
  expires_at DATETIME NULL DEFAULT NULL,
  jumlah_peserta SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  fasilitas_wajib VARCHAR(255) NOT NULL DEFAULT '',
  alasan TEXT NOT NULL,
  catatan_admin TEXT NULL DEFAULT NULL,
  approved_by INT UNSIGNED NULL DEFAULT NULL,
  checkin_at DATETIME NULL DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_pengajuan_kode (kode_tiket),
  KEY idx_pg_status_exp (status, expires_at),
  KEY idx_pg_pemohon (pemohon_id),
  KEY idx_pg_pihak (pihak_terkait_id),
  KEY idx_pg_parent (parent_pengajuan_id),
  CONSTRAINT fk_pg_pemohon FOREIGN KEY (pemohon_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_pg_pihak FOREIGN KEY (pihak_terkait_id) REFERENCES users (id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_pg_parent FOREIGN KEY (parent_pengajuan_id) REFERENCES pengajuan (id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_pg_approved_by FOREIGN KEY (approved_by) REFERENCES users (id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. detail_slot (Layer 2 — Baris OLD_RELEASE & NEW_OCCUPY)
CREATE TABLE detail_slot (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  id_pengajuan INT UNSIGNED NOT NULL,
  peran_slot ENUM('OLD_RELEASE','NEW_OCCUPY') NOT NULL,
  id_jadwal_ref INT UNSIGNED NULL DEFAULT NULL,
  id_ruangan INT UNSIGNED NOT NULL,
  id_dosen INT UNSIGNED NULL DEFAULT NULL,
  id_rombel INT UNSIGNED NULL DEFAULT NULL,
  tanggal DATE NOT NULL,
  jam_mulai TIME NOT NULL,
  jam_selesai TIME NOT NULL,
  allow_parallel TINYINT(1) NOT NULL DEFAULT 0,
  jumlah_peserta SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY idx_ds_tgl_ruang (tanggal, id_ruangan),
  KEY idx_ds_jref_tgl (id_jadwal_ref, tanggal),
  KEY idx_ds_pengajuan (id_pengajuan),
  CONSTRAINT fk_ds_pengajuan FOREIGN KEY (id_pengajuan) REFERENCES pengajuan (id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_ds_jadwal FOREIGN KEY (id_jadwal_ref) REFERENCES jadwal_master (id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_ds_ruangan FOREIGN KEY (id_ruangan) REFERENCES ruangan (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_ds_dosen FOREIGN KEY (id_dosen) REFERENCES dosen (id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_ds_rombel FOREIGN KEY (id_rombel) REFERENCES rombel (id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. audit_log (snapshot memakai TEXT agar mulus di MariaDB 10.4 & MySQL 8)
CREATE TABLE audit_log (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  id_pengajuan INT UNSIGNED NULL DEFAULT NULL,
  aktor_id INT UNSIGNED NULL DEFAULT NULL,
  aksi VARCHAR(50) NOT NULL,
  keterangan VARCHAR(255) NOT NULL,
  data_sebelum TEXT NULL DEFAULT NULL,
  data_sesudah TEXT NULL DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_audit_pengajuan (id_pengajuan),
  KEY idx_audit_aksi_tgl (aksi, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11. notifikasi
CREATE TABLE notifikasi (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NOT NULL,
  id_pengajuan INT UNSIGNED NULL DEFAULT NULL,
  judul VARCHAR(100) NOT NULL,
  pesan VARCHAR(255) NOT NULL,
  dibaca TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_notif_user_baca (user_id, dibaca),
  CONSTRAINT fk_notif_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_notif_pengajuan FOREIGN KEY (id_pengajuan) REFERENCES pengajuan (id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- SEED DATA DINAMIS (Selalu Aktif & Valid Kapan Pun Di-import)
-- =====================================================================

-- 7 Ruangan Kampus
INSERT INTO ruangan (kode, nama, gedung, lantai, kapasitas, tipe, fasilitas, gambar_url, status_aktif, catatan_maintenance) VALUES
('R-201',   'Ruang Teori Aurelia',               'Gedung Barat',   2, 45,  'teori', 'Proyektor, AC, Papan Tulis, Audio, WiFi',                          'assets/ruang-teori.svg', 1, NULL),
('LAB-01',  'Laboratorium Komputasi Cendekia',   'Gedung Timur',   1, 36,  'lab',   'PC 36 Unit, Proyektor, AC, LAN, Papan Tulis, WiFi',                'assets/ruang-lab.svg',   1, NULL),
('AULA-01', 'Aula Utama Akademia',               'Gedung Sentral', 1, 250, 'aula',  'Panggung, Audio, Proyektor, AC, Mikrofon, WiFi, Lighting',         'assets/ruang-aula.svg',  1, NULL),
('R-202',   'Ruang Teori Veridia',               'Gedung Barat',   2, 40,  'teori', 'Proyektor, AC, Papan Tulis, WiFi',                                 'assets/ruang-teori.svg', 1, NULL),
('LAB-02',  'Laboratorium Jaringan Astera',      'Gedung Timur',   2, 30,  'lab',   'PC 30 Unit, Router Lab, Proyektor, AC, LAN, WiFi',                 'assets/ruang-lab.svg',   1, NULL),
('RPT-01',  'Ruang Rapat Senat',                 'Gedung Sentral', 3, 20,  'rapat', 'TV LED, AC, Konferensi Video, Papan Tulis, WiFi',                  'assets/ruang-teori.svg', 1, NULL),
('R-301',   'Ruang Teori Solaria',               'Gedung Barat',   3, 50,  'teori', 'Proyektor, AC, Papan Tulis, Audio, WiFi',                          'assets/ruang-teori.svg', 1, NULL);

-- 3 Dosen
INSERT INTO dosen (nidn, nama, email, prodi) VALUES
('0412058001', 'Dr. Hendra Wijaya',    'hendra@kampus.test', 'Teknik Informatika'),
('0418098502', 'Rina Kusuma, M.Kom.',  'rina@kampus.test',   'Teknik Informatika'),
('0421037903', 'Budi Santoso, M.T.',   'budi@kampus.test',   'Sistem Informasi');

-- 3 Rombel
INSERT INTO rombel (kode, nama, angkatan, jumlah_mahasiswa, prodi) VALUES
('TI-1A', 'Teknik Informatika 1A', 2026, 32, 'Teknik Informatika'),
('TI-1B', 'Teknik Informatika 1B', 2026, 30, 'Teknik Informatika'),
('SI-2A', 'Sistem Informasi 2A',   2025, 28, 'Sistem Informasi');

-- 5 Mata Kuliah
INSERT INTO matkul (kode, nama, sks) VALUES
('IF101', 'Algoritma & Pemrograman',       3),
('IF102', 'Struktur Data',                 3),
('IF103', 'Basis Data Lanjut',             3),
('IF104', 'Pemrograman Web Dasar',         3),
('SI201', 'Sistem Informasi Manajemen',    2);

-- 8 Akun Demo (seluruh password: "password")
INSERT INTO users (nama, email, password, role, id_dosen, id_rombel, aktif) VALUES
('Admin Akademik',           'admin@kampus.test',   '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'ADMIN',     NULL, NULL, 1),
('Dr. Ratna Dewi (Kaprodi)', 'kaprodi@kampus.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'KAPRODI',   NULL, NULL, 1),
('Dr. Hendra Wijaya',        'hendra@kampus.test',  '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'DOSEN',     1,    NULL, 1),
('Rina Kusuma, M.Kom.',      'rina@kampus.test',    '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'DOSEN',     2,    NULL, 1),
('Budi Santoso, M.T.',       'budi@kampus.test',    '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'DOSEN',     3,    NULL, 1),
('Arya Pratama (PJ TI-1A)',  'pj1a@kampus.test',    '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'PJ_KELAS',  NULL, 1,    1),
('Nadia Putri (PJ TI-1B)',   'pj1b@kampus.test',    '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'PJ_KELAS',  NULL, 2,    1),
('BEM & Ormawa Akademia',    'ormawa@kampus.test',  '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'MAHASISWA', NULL, NULL, 1);

-- 10 Jadwal Master (bebas bentrok ruangan/dosen/rombel, jeda >= 15 menit antar sesi ruang sama)
INSERT INTO jadwal_master (id_matkul, id_dosen, id_rombel, id_ruangan, hari, jam_mulai, jam_selesai, berlaku_mulai, berlaku_selesai, aktif) VALUES
(1, 1, 1, 1, 1, '08:00:00', '10:00:00', DATE_SUB(CURDATE(), INTERVAL 60 DAY), DATE_ADD(CURDATE(), INTERVAL 180 DAY), 1),
(2, 2, 2, 4, 1, '08:00:00', '10:00:00', DATE_SUB(CURDATE(), INTERVAL 60 DAY), DATE_ADD(CURDATE(), INTERVAL 180 DAY), 1),
(3, 3, 3, 2, 1, '10:30:00', '12:30:00', DATE_SUB(CURDATE(), INTERVAL 60 DAY), DATE_ADD(CURDATE(), INTERVAL 180 DAY), 1),
(4, 1, 2, 2, 1, '13:00:00', '15:00:00', DATE_SUB(CURDATE(), INTERVAL 60 DAY), DATE_ADD(CURDATE(), INTERVAL 180 DAY), 1),
(4, 2, 1, 2, 2, '08:00:00', '10:00:00', DATE_SUB(CURDATE(), INTERVAL 60 DAY), DATE_ADD(CURDATE(), INTERVAL 180 DAY), 1),
(5, 3, 3, 1, 2, '08:00:00', '09:40:00', DATE_SUB(CURDATE(), INTERVAL 60 DAY), DATE_ADD(CURDATE(), INTERVAL 180 DAY), 1),
(1, 1, 1, 4, 2, '10:30:00', '12:10:00', DATE_SUB(CURDATE(), INTERVAL 60 DAY), DATE_ADD(CURDATE(), INTERVAL 180 DAY), 1),
(2, 2, 2, 5, 3, '08:30:00', '10:30:00', DATE_SUB(CURDATE(), INTERVAL 60 DAY), DATE_ADD(CURDATE(), INTERVAL 180 DAY), 1),
(3, 3, 3, 1, 3, '13:00:00', '15:00:00', DATE_SUB(CURDATE(), INTERVAL 60 DAY), DATE_ADD(CURDATE(), INTERVAL 180 DAY), 1),
(5, 1, 3, 7, 4, '09:00:00', '11:00:00', DATE_SUB(CURDATE(), INTERVAL 60 DAY), DATE_ADD(CURDATE(), INTERVAL 180 DAY), 1);

-- Kalender Akademik (ditempatkan jauh agar tidak menabrak contoh Senin-Kamis mendatang)
INSERT INTO kalender_akademik (tanggal, jenis, keterangan) VALUES
(DATE_ADD(CURDATE(), INTERVAL 21 DAY), 'LIBUR', 'Hari Libur Nasional (Simulasi Kalender)'),
(DATE_ADD(CURDATE(), INTERVAL 35 DAY), 'UTS',   'Pekan Ujian Tengah Semester — Hari 1'),
(DATE_ADD(CURDATE(), INTERVAL 36 DAY), 'UTS',   'Pekan Ujian Tengah Semester — Hari 2'),
(DATE_ADD(CURDATE(), INTERVAL 37 DAY), 'UTS',   'Pekan Ujian Tengah Semester — Hari 3'),
(DATE_ADD(CURDATE(), INTERVAL 63 DAY), 'UAS',   'Pekan Ujian Akhir Semester — Hari 1'),
(DATE_ADD(CURDATE(), INTERVAL 64 DAY), 'UAS',   'Pekan Ujian Akhir Semester — Hari 2');

-- 4 Contoh Pengajuan Hidup (menggunakan Senin/Rabu/Kamis mendatang relatif CURDATE())
INSERT INTO pengajuan (id, kode_tiket, tipe_aksi, cakupan, pemohon_id, pihak_terkait_id, parent_pengajuan_id, status, prioritas, expires_at, jumlah_peserta, fasilitas_wajib, alasan, catatan_admin, approved_by, checkin_at) VALUES
(1, 'TK-2026-0001', 'BOOK', 'SINGLE_DATE', 6, NULL, NULL, 'PENDING_ADMIN',        3, DATE_ADD(NOW(), INTERVAL 24 HOUR), 32, 'Proyektor, AC', 'Kelas tambahan persiapan kuis Algoritma & Pemrograman TI-1A.', NULL, NULL, NULL),
(2, 'TK-2026-0002', 'SWAP', 'SINGLE_DATE', 3, 4,    NULL, 'WAITING_COUNTERPARTY', 3, DATE_ADD(NOW(), INTERVAL 12 HOUR), 32, 'Proyektor',     'Tukar ruang R-201 dan R-202 agar TI-1A menggunakan papan tulis lebih lebar.', NULL, NULL, NULL),
(3, 'TK-2026-0003', 'MOVE', 'SINGLE_DATE', 5, NULL, NULL, 'APPROVED',             3, NULL,                              28, 'PC 30 Unit',    'Memindahkan sesi Basis Data Lanjut ke LAB-01 untuk praktik indexing.', 'Disetujui otomatis dalam simulasi awal.', 1, NULL),
(4, 'TK-2026-0004', 'BOOK', 'SINGLE_DATE', 8, NULL, NULL, 'APPROVED',             5, NULL,                              60, 'Audio, AC',     'Rapat koordinasi bulanan BEM & perwakilan organisasi mahasiswa.', 'Disetujui dengan prioritas 5 (dapat di-preempt kegiatan akademik).', 1, NULL);

-- Detail Slot untuk 4 Pengajuan Contoh
-- Tiket 1: BOOK R-301 pada Senin mendatang 13:30-15:30
INSERT INTO detail_slot (id_pengajuan, peran_slot, id_jadwal_ref, id_ruangan, id_dosen, id_rombel, tanggal, jam_mulai, jam_selesai, allow_parallel, jumlah_peserta) VALUES
(1, 'NEW_OCCUPY', NULL, 7, NULL, 1, DATE_ADD(CURDATE(), INTERVAL (7 - WEEKDAY(CURDATE())) DAY), '13:30:00', '15:30:00', 0, 32);

-- Tiket 2: SWAP R-201 (Hendra/TI-1A) <-> R-202 (Rina/TI-1B) pada Senin mendatang 08:00-10:00
INSERT INTO detail_slot (id_pengajuan, peran_slot, id_jadwal_ref, id_ruangan, id_dosen, id_rombel, tanggal, jam_mulai, jam_selesai, allow_parallel, jumlah_peserta) VALUES
(2, 'OLD_RELEASE', 1, 1, 1, 1, DATE_ADD(CURDATE(), INTERVAL (7 - WEEKDAY(CURDATE())) DAY), '08:00:00', '10:00:00', 0, 32),
(2, 'OLD_RELEASE', 2, 4, 2, 2, DATE_ADD(CURDATE(), INTERVAL (7 - WEEKDAY(CURDATE())) DAY), '08:00:00', '10:00:00', 0, 30),
(2, 'NEW_OCCUPY',  1, 4, 1, 1, DATE_ADD(CURDATE(), INTERVAL (7 - WEEKDAY(CURDATE())) DAY), '08:00:00', '10:00:00', 0, 32),
(2, 'NEW_OCCUPY',  2, 1, 2, 2, DATE_ADD(CURDATE(), INTERVAL (7 - WEEKDAY(CURDATE())) DAY), '08:00:00', '10:00:00', 0, 30);

-- Tiket 3: MOVE IF103 Budi/SI-2A dari R-201 ke LAB-01 pada Rabu mendatang 13:00-15:00
INSERT INTO detail_slot (id_pengajuan, peran_slot, id_jadwal_ref, id_ruangan, id_dosen, id_rombel, tanggal, jam_mulai, jam_selesai, allow_parallel, jumlah_peserta) VALUES
(3, 'OLD_RELEASE', 9, 1, 3, 3, DATE_ADD(CURDATE(), INTERVAL (7 - WEEKDAY(CURDATE()) + 2) DAY), '13:00:00', '15:00:00', 0, 28),
(3, 'NEW_OCCUPY',  9, 2, 3, 3, DATE_ADD(CURDATE(), INTERVAL (7 - WEEKDAY(CURDATE()) + 2) DAY), '13:00:00', '15:00:00', 0, 28);

-- Tiket 4: BOOK AULA-01 Prioritas 5 (Ormawa) pada Kamis mendatang 13:00-15:00 (Target uji Force Preempt)
INSERT INTO detail_slot (id_pengajuan, peran_slot, id_jadwal_ref, id_ruangan, id_dosen, id_rombel, tanggal, jam_mulai, jam_selesai, allow_parallel, jumlah_peserta) VALUES
(4, 'NEW_OCCUPY', NULL, 3, NULL, NULL, DATE_ADD(CURDATE(), INTERVAL (7 - WEEKDAY(CURDATE()) + 3) DAY), '13:00:00', '15:00:00', 0, 60);

-- Audit Log Awal
INSERT INTO audit_log (id_pengajuan, aktor_id, aksi, keterangan, data_sebelum, data_sesudah) VALUES
(1, 6, 'CREATE_BOOK',   'Pengajuan peminjaman R-301 oleh PJ TI-1A (menunggu Admin).', NULL, '{"kode_tiket":"TK-2026-0001","status":"PENDING_ADMIN","prioritas":3}'),
(2, 3, 'CREATE_SWAP',   'Pengajuan tukar ruang R-201 <-> R-202 ke Bu Rina (soft lock 12 jam).', NULL, '{"kode_tiket":"TK-2026-0002","status":"WAITING_COUNTERPARTY","prioritas":3}'),
(3, 1, 'APPROVE_MOVE',  'Admin menyetujui pemindahan IF103 ke LAB-01.', '{"status":"PENDING_ADMIN","ruangan":"R-201"}', '{"status":"APPROVED","ruangan":"LAB-01"}'),
(4, 1, 'APPROVE_BOOK',  'Admin menyetujui peminjaman AULA-01 prioritas 5 untuk Ormawa.', '{"status":"PENDING_ADMIN"}', '{"status":"APPROVED","prioritas":5,"ruangan":"AULA-01"}');

-- Notifikasi Awal
INSERT INTO notifikasi (user_id, id_pengajuan, judul, pesan, dibaca) VALUES
(1, 1, 'Antrean Baru: TK-2026-0001', 'Arya Pratama (PJ TI-1A) mengajukan peminjaman R-301 untuk Senin mendatang.', 0),
(4, 2, 'Konfirmasi Tukar Jadwal', 'Dr. Hendra Wijaya meminta konfirmasi tukar ruang R-201 dengan R-202 (batas 12 jam).', 0),
(5, 3, 'Pemindahan Disetujui', 'Tiket TK-2026-0003 (IF103 ke LAB-01) telah disetujui Admin.', 0),
(8, 4, 'Peminjaman Aula Disetujui', 'Tiket TK-2026-0004 (AULA-01) disetujui dengan prioritas 5.', 0);
