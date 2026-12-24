<?php
require_once __DIR__ . '/template.php';
wajib_role(['ADMIN', 'KAPRODI']);

$user = user_saat_ini();
$is_admin = is_admin_user($user);
$tab_aktif = (string)($_GET['tab'] ?? $_POST['tab_back'] ?? 'antrean');
$daftar_tab = ['antrean', 'ruangan', 'jadwal', 'master', 'kalender', 'audit'];
if (!in_array($tab_aktif, $daftar_tab, true)) {
    $tab_aktif = 'antrean';
}

// Helper deteksi bentrok dasar pada CRUD jadwal_master
function cek_bentrok_master_crud(mysqli $conn, int $hari, string $jm, string $js, string $mulai, string $selesai, int $id_ruang, int $id_dosen, int $id_rombel, int $exclude_id = 0): ?string
{
    $m1 = menit_dari_jam($jm);
    $s1 = menit_dari_jam($js);
    if ($m1 >= $s1) {
        return 'Jam selesai harus lebih besar dari jam mulai.';
    }
    $rows = db_fetch_all(
        $conn,
        "SELECT jm.id, m.kode AS kode_matkul, r.kode AS kode_ruang, d.nama AS nama_dosen, rb.kode AS kode_rombel,
                jm.id_ruangan, jm.id_dosen, jm.id_rombel, jm.jam_mulai, jm.jam_selesai
         FROM jadwal_master jm
         INNER JOIN matkul m ON m.id = jm.id_matkul
         INNER JOIN ruangan r ON r.id = jm.id_ruangan
         INNER JOIN dosen d ON d.id = jm.id_dosen
         INNER JOIN rombel rb ON rb.id = jm.id_rombel
         WHERE jm.aktif = 1 AND jm.hari = ? AND jm.id != ?
           AND jm.berlaku_mulai <= ? AND jm.berlaku_selesai >= ?",
        'iiss',
        [$hari, $exclude_id, $selesai, $mulai]
    );
    foreach ($rows as $row) {
        $m2 = menit_dari_jam($row['jam_mulai']);
        $s2 = menit_dari_jam($row['jam_selesai']);
        if ((int)$row['id_ruangan'] === $id_ruang && $m1 < ($s2 + BUFFER_RUANG) && $m2 < ($s1 + BUFFER_RUANG)) {
            return 'Bentrok ruangan ' . $row['kode_ruang'] . ' dengan ' . $row['kode_matkul'] . ' (' . format_jam($row['jam_mulai']) . '–' . format_jam($row['jam_selesai']) . ', buffer ' . BUFFER_RUANG . ' mnt).';
        }
        if ((int)$row['id_dosen'] === $id_dosen && $m1 < $s2 && $m2 < $s1) {
            return 'Bentrok dosen ' . $row['nama_dosen'] . ' dengan ' . $row['kode_matkul'] . '.';
        }
        if ((int)$row['id_rombel'] === $id_rombel && $m1 < $s2 && $m2 < $s1) {
            return 'Bentrok rombel ' . $row['kode_rombel'] . ' dengan ' . $row['kode_matkul'] . '.';
        }
    }
    return null;
}

// =====================================================================
// PROSES POST (Khusus ADMIN — RBAC Server-Side Ketat)
// =====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$is_admin) {
        set_flash('error', 'Mode baca saja. Hanya peran ADMIN yang berwenang melakukan perubahan.');
        redirect_ke('admin.php?tab=' . urlencode($tab_aktif));
    }
    if (!cek_csrf(ambil_csrf_request())) {
        set_flash('error', 'Token keamanan CSRF tidak valid.');
        redirect_ke('admin.php?tab=' . urlencode($tab_aktif));
    }

    $aksi = (string)($_POST['aksi'] ?? '');
    $tab_back = (string)($_POST['tab_back'] ?? 'antrean');
    if (!in_array($tab_back, $daftar_tab, true)) {
        $tab_back = 'antrean';
    }

    try {
        if ($aksi === 'bersihkan_ttl') {
            $n = bersihkan_expired($conn);
            set_flash('success', $n > 0 ? ($n . ' soft lock kedaluwarsa berhasil dibersihkan secara atomik.') : 'Tidak ada soft lock kedaluwarsa yang perlu dibersihkan.');
        } elseif ($aksi === 'approve') {
            $hasil = approve_pengajuan_admin($conn, $user, (int)($_POST['id_pengajuan'] ?? 0), trim((string)($_POST['catatan'] ?? '')));
            set_flash($hasil['ok'] ? 'success' : 'error', $hasil['pesan']);
        } elseif ($aksi === 'reject') {
            $hasil = reject_pengajuan_admin($conn, $user, (int)($_POST['id_pengajuan'] ?? 0), trim((string)($_POST['catatan'] ?? '')));
            set_flash($hasil['ok'] ? 'success' : 'error', $hasil['pesan']);
        } elseif ($aksi === 'force_preempt') {
            $victim_ids = isset($_POST['victim_ids']) && is_array($_POST['victim_ids']) ? $_POST['victim_ids'] : [];
            $hasil = force_preempt_admin($conn, $user, (int)($_POST['id_pengajuan'] ?? 0), $victim_ids, trim((string)($_POST['catatan'] ?? '')));
            set_flash($hasil['ok'] ? 'success' : 'error', $hasil['pesan']);
        } elseif ($aksi === 'simpan_ruangan') {
            $id_r = (int)($_POST['id'] ?? 0);
            $kode = strtoupper(trim((string)($_POST['kode'] ?? '')));
            $nama = trim((string)($_POST['nama'] ?? ''));
            $gedung = trim((string)($_POST['gedung'] ?? ''));
            $lantai = max(1, (int)($_POST['lantai'] ?? 1));
            $kap = max(1, (int)($_POST['kapasitas'] ?? 30));
            $tipe = in_array($_POST['tipe'] ?? '', ['teori', 'lab', 'aula', 'rapat'], true) ? $_POST['tipe'] : 'teori';
            $fas = trim((string)($_POST['fasilitas'] ?? ''));
            $gambar = default_gambar_ruang($tipe, trim((string)($_POST['gambar_url'] ?? '')));
            $aktif = isset($_POST['status_aktif']) ? 1 : 0;
            $maint = trim((string)($_POST['catatan_maintenance'] ?? ''));
            $maint_val = $maint !== '' ? $maint : null;

            if ($kode === '' || $nama === '' || $gedung === '') {
                set_flash('error', 'Kode, nama, dan gedung ruangan wajib diisi.');
            } elseif ($id_r > 0) {
                db_exec(
                    $conn,
                    "UPDATE ruangan SET kode=?, nama=?, gedung=?, lantai=?, kapasitas=?, tipe=?, fasilitas=?, gambar_url=?, status_aktif=?, catatan_maintenance=? WHERE id=?",
                    'sssiisssisi',
                    [$kode, $nama, $gedung, $lantai, $kap, $tipe, $fas, $gambar, $aktif, $maint_val, $id_r]
                );
                catat_audit($conn, null, (int)$user['id'], 'UPDATE_RUANGAN', 'Memperbarui ruangan ' . $kode . ' (aktif=' . $aktif . ').');
                set_flash('success', 'Data ruangan ' . $kode . ' berhasil diperbarui.');
            } else {
                db_exec(
                    $conn,
                    "INSERT INTO ruangan (kode, nama, gedung, lantai, kapasitas, tipe, fasilitas, gambar_url, status_aktif, catatan_maintenance) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    'sssiisssis',
                    [$kode, $nama, $gedung, $lantai, $kap, $tipe, $fas, $gambar, $aktif, $maint_val]
                );
                catat_audit($conn, null, (int)$user['id'], 'CREATE_RUANGAN', 'Menambahkan ruangan baru ' . $kode . '.');
                set_flash('success', 'Ruangan baru ' . $kode . ' berhasil ditambahkan.');
            }
        } elseif ($aksi === 'toggle_ruangan') {
            $id_r = (int)($_POST['id'] ?? 0);
            $baru = (int)($_POST['status_baru'] ?? 0);
            $cat = trim((string)($_POST['catatan'] ?? ''));
            $cat_v = $baru === 1 ? null : ($cat !== '' ? $cat : 'Pemeliharaan berkala');
            db_exec($conn, "UPDATE ruangan SET status_aktif = ?, catatan_maintenance = ? WHERE id = ?", 'isi', [$baru, $cat_v, $id_r]);
            catat_audit($conn, null, (int)$user['id'], 'TOGGLE_RUANGAN', 'Ubah status aktif ruangan #' . $id_r . ' menjadi ' . $baru . '.');
            set_flash('success', 'Status operasional ruangan diperbarui.');
        } elseif ($aksi === 'simpan_jadwal') {
            $id_jm = (int)($_POST['id'] ?? 0);
            $id_mk = (int)($_POST['id_matkul'] ?? 0);
            $id_ds = (int)($_POST['id_dosen'] ?? 0);
            $id_rb = (int)($_POST['id_rombel'] ?? 0);
            $id_rg = (int)($_POST['id_ruangan'] ?? 0);
            $hari = (int)($_POST['hari'] ?? 1);
            $jm = normalisasi_jam((string)($_POST['jam_mulai'] ?? '08:00'));
            $js = normalisasi_jam((string)($_POST['jam_selesai'] ?? '10:00'));
            $mulai = trim((string)($_POST['berlaku_mulai'] ?? ''));
            $selesai = trim((string)($_POST['berlaku_selesai'] ?? ''));
            $err_jm = null;
            if ($id_mk <= 0 || $id_ds <= 0 || $id_rb <= 0 || $id_rg <= 0 || $hari < 1 || $hari > 7) {
                $err_jm = 'Seluruh kolom relasi mata kuliah, dosen, rombel, ruangan, dan hari wajib dipilih.';
            } elseif (!valid_format_tanggal($mulai) || !valid_format_tanggal($selesai) || $mulai > $selesai) {
                $err_jm = 'Rentang tanggal berlaku tidak valid.';
            } else {
                $err_jm = cek_bentrok_master_crud($conn, $hari, $jm, $js, $mulai, $selesai, $id_rg, $id_ds, $id_rb, $id_jm);
            }
            if ($err_jm !== null) {
                set_flash('error', $err_jm);
            } elseif ($id_jm > 0) {
                db_exec(
                    $conn,
                    "UPDATE jadwal_master SET id_matkul=?, id_dosen=?, id_rombel=?, id_ruangan=?, hari=?, jam_mulai=?, jam_selesai=?, berlaku_mulai=?, berlaku_selesai=? WHERE id=?",
                    'iiiiissssi',
                    [$id_mk, $id_ds, $id_rb, $id_rg, $hari, $jm, $js, $mulai, $selesai, $id_jm]
                );
                catat_audit($conn, null, (int)$user['id'], 'UPDATE_JADWAL_MASTER', 'Memperbarui jadwal master #' . $id_jm . '.');
                set_flash('success', 'Jadwal master berhasil diperbarui.');
            } else {
                db_exec(
                    $conn,
                    "INSERT INTO jadwal_master (id_matkul, id_dosen, id_rombel, id_ruangan, hari, jam_mulai, jam_selesai, berlaku_mulai, berlaku_selesai, aktif) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1)",
                    'iiiiissss',
                    [$id_mk, $id_ds, $id_rb, $id_rg, $hari, $jm, $js, $mulai, $selesai]
                );
                catat_audit($conn, null, (int)$user['id'], 'CREATE_JADWAL_MASTER', 'Menambahkan jadwal master baru.');
                set_flash('success', 'Jadwal master baru berhasil ditambahkan tanpa bentrok.');
            }
        } elseif ($aksi === 'toggle_jadwal') {
            $id_jm = (int)($_POST['id'] ?? 0);
            $baru = (int)($_POST['aktif_baru'] ?? 0);
            db_exec($conn, "UPDATE jadwal_master SET aktif = ? WHERE id = ?", 'ii', [$baru, $id_jm]);
            catat_audit($conn, null, (int)$user['id'], 'TOGGLE_JADWAL_MASTER', 'Ubah status aktif jadwal #' . $id_jm . ' menjadi ' . $baru . '.');
            set_flash('success', 'Status jadwal master diperbarui.');
        } elseif ($aksi === 'simpan_dosen') {
            $nidn = trim((string)($_POST['nidn'] ?? ''));
            $nama = trim((string)($_POST['nama'] ?? ''));
            $email = trim((string)($_POST['email'] ?? ''));
            $prodi = trim((string)($_POST['prodi'] ?? ''));
            db_exec($conn, "INSERT INTO dosen (nidn, nama, email, prodi) VALUES (?, ?, ?, ?)", 'ssss', [$nidn, $nama, $email, $prodi]);
            catat_audit($conn, null, (int)$user['id'], 'CREATE_DOSEN', 'Menambah dosen: ' . $nama);
            set_flash('success', 'Dosen ' . $nama . ' berhasil ditambahkan.');
        } elseif ($aksi === 'hapus_dosen') {
            db_exec($conn, "DELETE FROM dosen WHERE id = ?", 'i', [(int)($_POST['id'] ?? 0)]);
            set_flash('success', 'Data dosen dihapus.');
        } elseif ($aksi === 'simpan_rombel') {
            $kode = strtoupper(trim((string)($_POST['kode'] ?? '')));
            $nama = trim((string)($_POST['nama'] ?? ''));
            $angkatan = (int)($_POST['angkatan'] ?? date('Y'));
            $jml = max(1, (int)($_POST['jumlah_mahasiswa'] ?? 30));
            $prodi = trim((string)($_POST['prodi'] ?? ''));
            db_exec($conn, "INSERT INTO rombel (kode, nama, angkatan, jumlah_mahasiswa, prodi) VALUES (?, ?, ?, ?, ?)", 'ssiis', [$kode, $nama, $angkatan, $jml, $prodi]);
            catat_audit($conn, null, (int)$user['id'], 'CREATE_ROMBEL', 'Menambah rombel: ' . $kode);
            set_flash('success', 'Rombel ' . $kode . ' berhasil ditambahkan.');
        } elseif ($aksi === 'hapus_rombel') {
            db_exec($conn, "DELETE FROM rombel WHERE id = ?", 'i', [(int)($_POST['id'] ?? 0)]);
            set_flash('success', 'Data rombel dihapus.');
        } elseif ($aksi === 'simpan_matkul') {
            $kode = strtoupper(trim((string)($_POST['kode'] ?? '')));
            $nama = trim((string)($_POST['nama'] ?? ''));
            $sks = max(1, min(6, (int)($_POST['sks'] ?? 3)));
            db_exec($conn, "INSERT INTO matkul (kode, nama, sks) VALUES (?, ?, ?)", 'ssi', [$kode, $nama, $sks]);
            catat_audit($conn, null, (int)$user['id'], 'CREATE_MATKUL', 'Menambah mata kuliah: ' . $kode);
            set_flash('success', 'Mata kuliah ' . $kode . ' berhasil ditambahkan.');
        } elseif ($aksi === 'hapus_matkul') {
            db_exec($conn, "DELETE FROM matkul WHERE id = ?", 'i', [(int)($_POST['id'] ?? 0)]);
            set_flash('success', 'Data mata kuliah dihapus.');
        } elseif ($aksi === 'simpan_kalender') {
            $tgl = trim((string)($_POST['tanggal'] ?? ''));
            $jenis = in_array($_POST['jenis'] ?? '', ['AKTIF', 'LIBUR', 'UTS', 'UAS'], true) ? $_POST['jenis'] : 'LIBUR';
            $ket = trim((string)($_POST['keterangan'] ?? ''));
            if (!valid_format_tanggal($tgl)) {
                set_flash('error', 'Format tanggal kalender tidak valid.');
            } else {
                db_exec(
                    $conn,
                    "INSERT INTO kalender_akademik (tanggal, jenis, keterangan) VALUES (?, ?, ?)
                     ON DUPLICATE KEY UPDATE jenis = VALUES(jenis), keterangan = VALUES(keterangan)",
                    'sss',
                    [$tgl, $jenis, $ket]
                );
                catat_audit($conn, null, (int)$user['id'], 'UPSERT_KALENDER', 'Set kalender ' . $tgl . ' -> ' . $jenis . ' (' . $ket . ').');
                set_flash('success', 'Tanggal kalender ' . $tgl . ' berhasil disimpan.');
            }
        } elseif ($aksi === 'hapus_kalender') {
            $tgl = trim((string)($_POST['tanggal'] ?? ''));
            db_exec($conn, "DELETE FROM kalender_akademik WHERE tanggal = ?", 's', [$tgl]);
            catat_audit($conn, null, (int)$user['id'], 'DELETE_KALENDER', 'Hapus penanda kalender ' . $tgl . '.');
            set_flash('success', 'Penanda tanggal ' . $tgl . ' berhasil dihapus.');
        }
    } catch (Throwable $ex) {
        $pesan_ex = DEV_MODE ? $ex->getMessage() : 'Data sedang digunakan oleh relasi tabel lain atau terjadi kesalahan.';
        set_flash('error', 'Operasi gagal: ' . $pesan_ex);
    }

    redirect_ke('admin.php?tab=' . urlencode($tab_back));
}

// =====================================================================
// DATA DASHBOARD & TAB
// =====================================================================
$stat_pending = (int)(db_fetch_one($conn, "SELECT COUNT(*) AS c FROM pengajuan WHERE status = 'PENDING_ADMIN'")['c'] ?? 0);
$stat_approved = (int)(db_fetch_one($conn, "SELECT COUNT(*) AS c FROM pengajuan WHERE status = 'APPROVED' AND tipe_aksi NOT IN ('REVERT_SWAP','RELEASE')")['c'] ?? 0);
$stat_ruang = (int)(db_fetch_one($conn, "SELECT COUNT(*) AS c FROM ruangan WHERE status_aktif = 1")['c'] ?? 0);
$stat_expired = (int)(db_fetch_one($conn, "SELECT COUNT(*) AS c FROM pengajuan WHERE status IN ('EXPIRED','CANCELLED','REJECTED','PREEMPTED')")['c'] ?? 0);

// Antrean PENDING_ADMIN + pra-evaluasi konflik & victim preemptable
$antrean_rows = db_fetch_all(
    $conn,
    "SELECT p.*, u1.nama AS nama_pemohon, u2.nama AS nama_pihak
     FROM pengajuan p
     INNER JOIN users u1 ON u1.id = p.pemohon_id
     LEFT JOIN users u2 ON u2.id = p.pihak_terkait_id
     WHERE p.status = 'PENDING_ADMIN'
     ORDER BY p.prioritas ASC, p.created_at ASC"
);
foreach ($antrean_rows as &$ar) {
    $ar['slots'] = ambil_slot_pengajuan($conn, (int)$ar['id']);
    $kf = validasi_bentrok($conn, [
        'tipe_aksi'            => $ar['tipe_aksi'],
        'old_slots'            => $ar['slots']['old'],
        'new_slots'            => $ar['slots']['new'],
        'exclude_pengajuan_id' => (int)$ar['id'],
        'prioritas'            => (int)$ar['prioritas'],
        'fasilitas_wajib'      => $ar['fasilitas_wajib'],
        'jumlah_peserta'       => (int)$ar['jumlah_peserta'],
    ]);
    $ar['konflik'] = $kf;
    $victims = [];
    $all_preempt = count($kf) > 0;
    foreach ($kf as $item) {
        if (!empty($item['preemptable']) && !empty($item['conflict_pengajuan_id'])) {
            $vid = (int)$item['conflict_pengajuan_id'];
            if (!isset($victims[$vid])) {
                $victims[$vid] = [
                    'id'         => $vid,
                    'kode_tiket' => $item['conflict_kode_tiket'],
                    'prioritas'  => $item['conflict_prioritas'],
                    'pesan'      => $item['pesan'],
                ];
            }
        } else {
            $all_preempt = false;
        }
    }
    $ar['victims'] = array_values($victims);
    $ar['bisa_preempt'] = $all_preempt && count($victims) > 0;
}
unset($ar);

$ruangan_all = db_fetch_all($conn, "SELECT * FROM ruangan ORDER BY kode ASC");
$dosen_all = db_fetch_all($conn, "SELECT * FROM dosen ORDER BY nama ASC");
$rombel_all = db_fetch_all($conn, "SELECT * FROM rombel ORDER BY kode ASC");
$matkul_all = db_fetch_all($conn, "SELECT * FROM matkul ORDER BY kode ASC");
$kalender_all = db_fetch_all($conn, "SELECT * FROM kalender_akademik ORDER BY tanggal ASC");
$jadwal_all = db_fetch_all(
    $conn,
    "SELECT jm.*, m.kode AS kode_matkul, m.nama AS nama_matkul, d.nama AS nama_dosen, rb.kode AS kode_rombel, r.kode AS kode_ruangan
     FROM jadwal_master jm
     INNER JOIN matkul m ON m.id = jm.id_matkul
     INNER JOIN dosen d ON d.id = jm.id_dosen
     INNER JOIN rombel rb ON rb.id = jm.id_rombel
     INNER JOIN ruangan r ON r.id = jm.id_ruangan
     ORDER BY jm.aktif DESC, jm.hari ASC, jm.jam_mulai ASC"
);

// Edit mode ruangan / jadwal
$edit_ruang = null;
if (!empty($_GET['edit_ruang'])) {
    $edit_ruang = db_fetch_one($conn, "SELECT * FROM ruangan WHERE id = ?", 'i', [(int)$_GET['edit_ruang']]);
}

// Audit Log filter
$audit_aksi = trim((string)($_GET['audit_aksi'] ?? ''));
$audit_dari = trim((string)($_GET['audit_dari'] ?? ''));
$audit_sampai = trim((string)($_GET['audit_sampai'] ?? ''));
$audit_where = ['1=1'];
$audit_types = '';
$audit_params = [];
if ($audit_aksi !== '') {
    $audit_where[] = 'al.aksi LIKE ?';
    $audit_types .= 's';
    $audit_params[] = '%' . $audit_aksi . '%';
}
if ($audit_dari !== '' && valid_format_tanggal($audit_dari)) {
    $audit_where[] = 'DATE(al.created_at) >= ?';
    $audit_types .= 's';
    $audit_params[] = $audit_dari;
}
if ($audit_sampai !== '' && valid_format_tanggal($audit_sampai)) {
    $audit_where[] = 'DATE(al.created_at) <= ?';
    $audit_types .= 's';
    $audit_params[] = $audit_sampai;
}
$audit_sql = "SELECT al.*, u.nama AS nama_aktor, p.kode_tiket
              FROM audit_log al
              LEFT JOIN users u ON u.id = al.aktor_id
              LEFT JOIN pengajuan p ON p.id = al.id_pengajuan
              WHERE " . implode(' AND ', $audit_where) . "
              ORDER BY al.created_at DESC, al.id DESC LIMIT 60";
$audit_rows = db_fetch_all($conn, $audit_sql, $audit_types, $audit_params);

render_header('Panel Admin', 'admin');
?>

<section class="page-shell">
  <div class="container">
    <div class="page-header">
      <div>
        <span class="page-kicker"><?= svg_icon('shield', 14) ?> Pusat Kendali Akademia</span>
        <h1 class="page-title">Panel Administrasi &amp; Audit</h1>
        <p class="page-subtitle">Persetujuan atomik, Force Preempt prioritas, pengelolaan ruangan/master, dan riwayat audit.</p>
      </div>
      <?php if ($is_admin): ?>
        <form method="post" action="admin.php">
          <?= csrf_input() ?>
          <input type="hidden" name="aksi" value="bersihkan_ttl">
          <input type="hidden" name="tab_back" value="<?= e($tab_aktif) ?>">
          <button type="submit" class="btn btn-outline btn-sm"><?= svg_icon('refresh', 14) ?> Bersihkan Soft Lock Kedaluwarsa</button>
        </form>
      <?php endif; ?>
    </div>

    <?php if (!$is_admin): ?>
      <div class="callout callout-info">
        <?= svg_icon('shield', 18) ?>
        <div>Anda masuk sebagai <strong>KAPRODI</strong> (mode tinjauan baca saja). Tindakan approve, reject, Force Preempt, dan perubahan master data dibatasi khusus untuk peran <strong>ADMIN</strong>.</div>
      </div>
    <?php endif; ?>

    <!-- 4 Kartu Metrik Serif -->
    <div class="stats-grid">
      <div class="stat-card">
        <div class="stat-label">Antrean Menunggu</div>
        <div class="stat-value"><?= $stat_pending ?></div>
        <div class="stat-note">Tiket <code>PENDING_ADMIN</code></div>
      </div>
      <div class="stat-card">
        <div class="stat-label">Perubahan Aktif</div>
        <div class="stat-value"><?= $stat_approved ?></div>
        <div class="stat-note">Tiket berstatus <code>APPROVED</code></div>
      </div>
      <div class="stat-card">
        <div class="stat-label">Ruangan Aktif</div>
        <div class="stat-value"><?= $stat_ruang ?></div>
        <div class="stat-note">Dari total <?= count($ruangan_all) ?> ruangan</div>
      </div>
      <div class="stat-card">
        <div class="stat-label">Ditutup / Expired</div>
        <div class="stat-value"><?= $stat_expired ?></div>
        <div class="stat-note">Rejected, Cancelled, Preempted, TTL</div>
      </div>
    </div>

    <!-- Navigasi Tab Admin -->
    <div class="tabs">
      <a href="admin.php?tab=antrean" class="tab-btn<?= $tab_aktif === 'antrean' ? ' active' : '' ?>">Antrean Persetujuan <span class="tab-count"><?= $stat_pending ?></span></a>
      <a href="admin.php?tab=ruangan" class="tab-btn<?= $tab_aktif === 'ruangan' ? ' active' : '' ?>">Ruangan &amp; Maintenance</a>
      <a href="admin.php?tab=jadwal" class="tab-btn<?= $tab_aktif === 'jadwal' ? ' active' : '' ?>">Jadwal Master</a>
      <a href="admin.php?tab=master" class="tab-btn<?= $tab_aktif === 'master' ? ' active' : '' ?>">Dosen, Rombel &amp; Matkul</a>
      <a href="admin.php?tab=kalender" class="tab-btn<?= $tab_aktif === 'kalender' ? ' active' : '' ?>">Kalender Akademik</a>
      <a href="admin.php?tab=audit" class="tab-btn<?= $tab_aktif === 'audit' ? ' active' : '' ?>">Audit Log</a>
    </div>

    <!-- TAB 1: ANTREAN PERSETUJUAN -->
    <?php if ($tab_aktif === 'antrean'): ?>
      <?php if (count($antrean_rows) === 0): ?>
        <div class="card empty-state">
          <p class="empty-state-title">Antrean Persetujuan Kosong</p>
          <p>Seluruh pengajuan yang menunggu Admin telah diselesaikan.</p>
        </div>
      <?php else: ?>
        <?php foreach ($antrean_rows as $ar): ?>
          <article class="ticket-card">
            <div class="ticket-head">
              <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                <span class="ticket-code"><?= e($ar['kode_tiket']) ?></span>
                <span class="chip"><?= e(label_tipe_aksi($ar['tipe_aksi'])) ?></span>
                <?php if ($ar['cakupan'] === 'EFFECTIVE_FROM'): ?>
                  <span class="chip" style="color:var(--gold);border-color:var(--gold-soft);">EFFECTIVE_FROM</span>
                <?php endif; ?>
              </div>
              <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                <?= render_badge_prioritas((int)$ar['prioritas']) ?>
                <?= render_ttl_chip($ar['expires_at'], $ar['status']) ?>
              </div>
            </div>

            <div class="ticket-meta">
              <span>Pemohon: <strong><?= e($ar['nama_pemohon']) ?></strong></span>
              <?php if (!empty($ar['nama_pihak'])): ?><span>Pihak Kedua: <strong><?= e($ar['nama_pihak']) ?></strong></span><?php endif; ?>
              <span>Peserta: <strong><?= (int)$ar['jumlah_peserta'] ?></strong></span>
              <?php if ($ar['fasilitas_wajib'] !== ''): ?><span>Fasilitas wajib: <strong><?= e($ar['fasilitas_wajib']) ?></strong></span><?php endif; ?>
            </div>
            <p style="font-size:13.5px;"><?= e($ar['alasan']) ?></p>

            <?php if (count($ar['konflik']) === 0): ?>
              <div class="callout callout-ok" style="margin:12px 0 0;padding:10px 14px;">
                <?= svg_icon('check', 16) ?><div><strong>Siap Disetujui</strong> — Bebas bentrok 4 dimensi pada pengecekan saat ini.</div>
              </div>
            <?php elseif ($ar['bisa_preempt']): ?>
              <div class="callout callout-warn" style="margin:12px 0 0;padding:10px 14px;flex-direction:column;gap:4px;">
                <div><strong>Bentrok Prioritas Rendah (Tersedia Force Preempt)</strong></div>
                <?php foreach ($ar['konflik'] as $kf): ?>
                  <div style="font-size:12.5px;">• [<?= e($kf['dimensi']) ?>] <?= e($kf['pesan']) ?></div>
                <?php endforeach; ?>
              </div>
            <?php else: ?>
              <div class="callout callout-err" style="margin:12px 0 0;padding:10px 14px;flex-direction:column;gap:4px;">
                <div><strong>Bentrok Keras — Tidak Dapat Disetujui Langsung</strong></div>
                <?php foreach ($ar['konflik'] as $kf): ?>
                  <div style="font-size:12.5px;">• [<?= e($kf['dimensi']) ?>] <?= e($kf['pesan']) ?></div>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>

            <div class="diff-grid">
              <div class="diff-box old">
                <div class="diff-box-title">OLD_RELEASE</div>
                <?php if (count($ar['slots']['old']) === 0): ?>
                  <p class="muted italic" style="margin:0;font-size:12.5px;">—</p>
                <?php else: foreach ($ar['slots']['old'] as $s): ?>
                  <div class="diff-slot-row"><strong><?= e($s['kode_ruangan']) ?></strong> · <?= e(format_tanggal_id($s['tanggal'])) ?> · <?= e(format_jam($s['jam_mulai'])) ?>–<?= e(format_jam($s['jam_selesai'])) ?></div>
                <?php endforeach; endif; ?>
              </div>
              <div class="diff-box new">
                <div class="diff-box-title">NEW_OCCUPY</div>
                <?php foreach ($ar['slots']['new'] as $s): ?>
                  <div class="diff-slot-row"><strong><?= e($s['kode_ruangan']) ?></strong> · <?= e(format_tanggal_id($s['tanggal'])) ?> · <?= e(format_jam($s['jam_mulai'])) ?>–<?= e(format_jam($s['jam_selesai'])) ?></div>
                <?php endforeach; ?>
              </div>
            </div>

            <?php if ($is_admin): ?>
              <div class="ticket-actions">
                <?php if (count($ar['konflik']) === 0): ?>
                  <form method="post" action="admin.php" style="display:inline;"
                        data-confirm="Setujui secara atomik tiket <?= e($ar['kode_tiket']) ?>? Validasi bentrok akan dijalankan ulang di dalam transaksi."
                        data-confirm-title="Approve Atomik"
                        data-confirm-ok="Ya, Setujui"
                        data-confirm-class="btn-primary"
                        data-confirm-reason="Catatan persetujuan (opsional)..."
                        data-reason-field="catatan">
                    <?= csrf_input() ?>
                    <input type="hidden" name="aksi" value="approve">
                    <input type="hidden" name="tab_back" value="antrean">
                    <input type="hidden" name="id_pengajuan" value="<?= (int)$ar['id'] ?>">
                    <button type="submit" class="btn btn-success-soft btn-sm"><?= svg_icon('check', 14) ?> Approve Atomik</button>
                  </form>
                <?php elseif ($ar['bisa_preempt']): ?>
                  <button type="button" class="btn btn-preempt btn-sm"
                          data-open-preempt
                          data-preempt-id="<?= (int)$ar['id'] ?>"
                          data-preempt-kode="<?= e($ar['kode_tiket']) ?>"
                          data-preempt-victims="<?= e(json_encode($ar['victims'], JSON_UNESCAPED_UNICODE)) ?>">
                    <?= svg_icon('bolt', 14) ?> Force Preempt &amp; Approve
                  </button>
                <?php endif; ?>

                <form method="post" action="admin.php" style="display:inline;"
                      data-confirm="Tolak pengajuan <?= e($ar['kode_tiket']) ?>?"
                      data-confirm-title="Tolak Pengajuan"
                      data-confirm-ok="Tolak Tiket"
                      data-confirm-class="btn-danger-soft"
                      data-confirm-reason="Alasan penolakan..."
                      data-reason-field="catatan">
                  <?= csrf_input() ?>
                  <input type="hidden" name="aksi" value="reject">
                  <input type="hidden" name="tab_back" value="antrean">
                  <input type="hidden" name="id_pengajuan" value="<?= (int)$ar['id'] ?>">
                  <button type="submit" class="btn btn-danger-soft btn-sm">Reject</button>
                </form>
              </div>
            <?php endif; ?>
          </article>
        <?php endforeach; ?>
      <?php endif; ?>

    <!-- TAB 2: RUANGAN & MAINTENANCE -->
    <?php elseif ($tab_aktif === 'ruangan'): ?>
      <?php if ($is_admin): ?>
        <div class="card">
          <div class="card-header">
            <h2 class="card-title"><?= $edit_ruang ? ('Edit Ruangan: ' . e($edit_ruang['kode'])) : 'Tambah Ruangan Baru' ?></h2>
            <?php if ($edit_ruang): ?><a href="admin.php?tab=ruangan" class="btn btn-outline btn-xs">Batal Edit</a><?php endif; ?>
          </div>
          <form method="post" action="admin.php">
            <?= csrf_input() ?>
            <input type="hidden" name="aksi" value="simpan_ruangan">
            <input type="hidden" name="tab_back" value="ruangan">
            <input type="hidden" name="id" value="<?= (int)($edit_ruang['id'] ?? 0) ?>">
            <div class="form-grid-3">
              <div class="form-group"><label>Kode Ruangan</label><input type="text" name="kode" value="<?= e($edit_ruang['kode'] ?? '') ?>" placeholder="R-302" required></div>
              <div class="form-group"><label>Nama Ruangan</label><input type="text" name="nama" value="<?= e($edit_ruang['nama'] ?? '') ?>" placeholder="Ruang Teori..." required></div>
              <div class="form-group"><label>Gedung</label><input type="text" name="gedung" value="<?= e($edit_ruang['gedung'] ?? 'Gedung Barat') ?>" required></div>
              <div class="form-group"><label>Lantai</label><input type="number" name="lantai" min="1" value="<?= (int)($edit_ruang['lantai'] ?? 1) ?>" required></div>
              <div class="form-group"><label>Kapasitas</label><input type="number" name="kapasitas" min="1" value="<?= (int)($edit_ruang['kapasitas'] ?? 40) ?>" required></div>
              <div class="form-group">
                <label>Tipe</label>
                <select name="tipe">
                  <?php foreach (['teori', 'lab', 'aula', 'rapat'] as $tp): ?>
                    <option value="<?= $tp ?>"<?= ($edit_ruang['tipe'] ?? 'teori') === $tp ? ' selected' : '' ?>><?= strtoupper($tp) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="form-group" style="grid-column:span 2;"><label>Fasilitas (pisahkan koma)</label><input type="text" name="fasilitas" value="<?= e($edit_ruang['fasilitas'] ?? 'Proyektor, AC, Papan Tulis, WiFi') ?>"></div>
              <div class="form-group"><label>Catatan Maintenance</label><input type="text" name="catatan_maintenance" value="<?= e($edit_ruang['catatan_maintenance'] ?? '') ?>" placeholder="Opsional jika nonaktif"></div>
              <div class="form-group" style="grid-column:span 2;"><label>Path Gambar (SVG/Foto)</label><input type="text" name="gambar_url" value="<?= e($edit_ruang['gambar_url'] ?? '') ?>" placeholder="Otomatis sesuai tipe jika kosong"></div>
              <div class="form-group" style="justify-content:flex-end;">
                <label class="chip-check"><input type="checkbox" name="status_aktif" value="1"<?= (!isset($edit_ruang) || (int)$edit_ruang['status_aktif'] === 1) ? ' checked' : '' ?>><span>Ruangan Aktif</span></label>
              </div>
            </div>
            <div style="margin-top:16px;"><button type="submit" class="btn btn-primary btn-sm">Simpan Ruangan</button></div>
          </form>
        </div>
      <?php endif; ?>

      <div class="card" style="padding:0;overflow:hidden;">
        <div class="table-wrap">
          <table class="data-table">
            <thead><tr><th>Kode</th><th>Nama &amp; Lokasi</th><th>Tipe / Kap.</th><th>Fasilitas</th><th>Status</th><th>Aksi</th></tr></thead>
            <tbody>
              <?php foreach ($ruangan_all as $rk): $akt = (int)$rk['status_aktif'] === 1; ?>
                <tr>
                  <td><strong><?= e($rk['kode']) ?></strong></td>
                  <td><?= e($rk['nama']) ?><div class="muted" style="font-size:12px;"><?= e($rk['gedung']) ?> · Lt. <?= (int)$rk['lantai'] ?></div></td>
                  <td><?= strtoupper(e($rk['tipe'])) ?> · <?= (int)$rk['kapasitas'] ?></td>
                  <td style="font-size:12.5px;"><?= e($rk['fasilitas']) ?></td>
                  <td>
                    <?= $akt ? '<span class="badge badge-approved">Aktif</span>' : '<span class="badge badge-maintenance">Maintenance</span>' ?>
                    <?php if (!$akt && !empty($rk['catatan_maintenance'])): ?><div class="muted" style="font-size:11.5px;"><?= e($rk['catatan_maintenance']) ?></div><?php endif; ?>
                  </td>
                  <td>
                    <?php if ($is_admin): ?>
                      <div style="display:flex;gap:6px;flex-wrap:wrap;">
                        <a href="admin.php?tab=ruangan&amp;edit_ruang=<?= (int)$rk['id'] ?>" class="btn btn-outline btn-xs">Edit</a>
                        <form method="post" action="admin.php" style="display:inline;"
                              data-confirm="<?= $akt ? ('Nonaktifkan ' . e($rk['kode']) . ' untuk maintenance?') : ('Aktifkan kembali ' . e($rk['kode']) . '?') ?>"
                              data-confirm-title="Status Ruangan"
                              <?= $akt ? 'data-confirm-reason="Alasan maintenance (mis. perbaikan AC)..." data-reason-field="catatan"' : '' ?>>
                          <?= csrf_input() ?>
                          <input type="hidden" name="aksi" value="toggle_ruangan">
                          <input type="hidden" name="tab_back" value="ruangan">
                          <input type="hidden" name="id" value="<?= (int)$rk['id'] ?>">
                          <input type="hidden" name="status_baru" value="<?= $akt ? '0' : '1' ?>">
                          <button type="submit" class="btn <?= $akt ? 'btn-danger-soft' : 'btn-success-soft' ?> btn-xs"><?= $akt ? 'Maintenance' : 'Aktifkan' ?></button>
                        </form>
                      </div>
                    <?php else: ?>—<?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>

    <!-- TAB 3: JADWAL MASTER -->
    <?php elseif ($tab_aktif === 'jadwal'): ?>
      <?php if ($is_admin): ?>
        <div class="card">
          <div class="card-header"><h2 class="card-title">Tambah Jadwal Master Baru</h2></div>
          <form method="post" action="admin.php">
            <?= csrf_input() ?>
            <input type="hidden" name="aksi" value="simpan_jadwal">
            <input type="hidden" name="tab_back" value="jadwal">
            <div class="form-grid-3">
              <div class="form-group"><label>Mata Kuliah</label><select name="id_matkul" required><?php foreach ($matkul_all as $m): ?><option value="<?= (int)$m['id'] ?>"><?= e($m['kode']) ?> — <?= e($m['nama']) ?></option><?php endforeach; ?></select></div>
              <div class="form-group"><label>Dosen</label><select name="id_dosen" required><?php foreach ($dosen_all as $d): ?><option value="<?= (int)$d['id'] ?>"><?= e($d['nama']) ?></option><?php endforeach; ?></select></div>
              <div class="form-group"><label>Rombel</label><select name="id_rombel" required><?php foreach ($rombel_all as $rb): ?><option value="<?= (int)$rb['id'] ?>"><?= e($rb['kode']) ?> — <?= e($rb['nama']) ?></option><?php endforeach; ?></select></div>
              <div class="form-group"><label>Ruangan</label><select name="id_ruangan" required><?php foreach ($ruangan_all as $rg): ?><option value="<?= (int)$rg['id'] ?>"><?= e($rg['kode']) ?> — <?= e($rg['nama']) ?></option><?php endforeach; ?></select></div>
              <div class="form-group"><label>Hari</label><select name="hari"><?php for ($h = 1; $h <= 7; $h++): ?><option value="<?= $h ?>"><?= e(nama_hari_id($h)) ?></option><?php endfor; ?></select></div>
              <div class="form-grid" style="gap:8px;">
                <div class="form-group"><label>Mulai</label><input type="time" name="jam_mulai" value="08:00" required></div>
                <div class="form-group"><label>Selesai</label><input type="time" name="jam_selesai" value="10:00" required></div>
              </div>
              <div class="form-group"><label>Berlaku Mulai</label><input type="date" name="berlaku_mulai" value="<?= e(date('Y-m-d')) ?>" required></div>
              <div class="form-group"><label>Berlaku Selesai</label><input type="date" name="berlaku_selesai" value="<?= e(date('Y-m-d', strtotime('+120 days'))) ?>" required></div>
            </div>
            <div style="margin-top:16px;"><button type="submit" class="btn btn-primary btn-sm">Tambah Jadwal Master</button></div>
          </form>
        </div>
      <?php endif; ?>

      <div class="card" style="padding:0;overflow:hidden;">
        <div class="table-wrap">
          <table class="data-table">
            <thead><tr><th>Hari &amp; Jam</th><th>Ruang</th><th>Mata Kuliah</th><th>Dosen / Rombel</th><th>Masa Berlaku</th><th>Status</th></tr></thead>
            <tbody>
              <?php foreach ($jadwal_all as $jm): $akt = (int)$jm['aktif'] === 1; ?>
                <tr>
                  <td class="tabular"><strong><?= e(nama_hari_id((int)$jm['hari'])) ?></strong><div class="muted" style="font-size:12px;"><?= e(format_jam($jm['jam_mulai'])) ?>–<?= e(format_jam($jm['jam_selesai'])) ?></div></td>
                  <td><strong><?= e($jm['kode_ruangan']) ?></strong></td>
                  <td><strong><?= e($jm['kode_matkul']) ?></strong> — <?= e($jm['nama_matkul']) ?></td>
                  <td><?= e($jm['nama_dosen']) ?><div class="muted" style="font-size:12px;"><?= e($jm['kode_rombel']) ?></div></td>
                  <td style="font-size:12px;"><?= e($jm['berlaku_mulai']) ?> s.d.<br><?= e($jm['berlaku_selesai']) ?></td>
                  <td>
                    <?= $akt ? '<span class="badge badge-approved">Aktif</span>' : '<span class="badge badge-expired">Nonaktif</span>' ?>
                    <?php if ($is_admin): ?>
                      <form method="post" action="admin.php" style="margin-top:5px;">
                        <?= csrf_input() ?>
                        <input type="hidden" name="aksi" value="toggle_jadwal">
                        <input type="hidden" name="tab_back" value="jadwal">
                        <input type="hidden" name="id" value="<?= (int)$jm['id'] ?>">
                        <input type="hidden" name="aktif_baru" value="<?= $akt ? '0' : '1' ?>">
                        <button type="submit" class="btn btn-outline btn-xs"><?= $akt ? 'Nonaktifkan' : 'Aktifkan' ?></button>
                      </form>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>

    <!-- TAB 4: DOSEN, ROMBEL, MATKUL -->
    <?php elseif ($tab_aktif === 'master'): ?>
      <div class="form-grid" style="align-items:start;">
        <!-- DOSEN -->
        <div class="card">
          <div class="card-header"><h2 class="card-title">Dosen</h2></div>
          <?php if ($is_admin): ?>
            <form method="post" action="admin.php" style="margin-bottom:16px;">
              <?= csrf_input() ?>
              <input type="hidden" name="aksi" value="simpan_dosen">
              <input type="hidden" name="tab_back" value="master">
              <div class="form-grid">
                <div class="form-group"><label>NIDN</label><input type="text" name="nidn" required></div>
                <div class="form-group"><label>Nama Lengkap</label><input type="text" name="nama" required></div>
                <div class="form-group"><label>Email</label><input type="email" name="email"></div>
                <div class="form-group"><label>Prodi</label><input type="text" name="prodi"></div>
              </div>
              <button type="submit" class="btn btn-primary btn-xs" style="margin-top:10px;">+ Tambah Dosen</button>
            </form>
          <?php endif; ?>
          <table class="data-table">
            <thead><tr><th>Nama</th><th>Prodi</th><th></th></tr></thead>
            <tbody>
              <?php foreach ($dosen_all as $d): ?>
                <tr>
                  <td><strong><?= e($d['nama']) ?></strong><div class="muted" style="font-size:11.5px;"><?= e($d['nidn']) ?></div></td>
                  <td style="font-size:12.5px;"><?= e($d['prodi'] ?: '-') ?></td>
                  <td style="text-align:right;">
                    <?php if ($is_admin): ?>
                      <form method="post" action="admin.php" data-confirm="Hapus dosen <?= e($d['nama']) ?>?" data-confirm-class="btn-danger-soft">
                        <?= csrf_input() ?><input type="hidden" name="aksi" value="hapus_dosen"><input type="hidden" name="tab_back" value="master"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                        <button type="submit" class="btn btn-danger-soft btn-xs">Hapus</button>
                      </form>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>

        <!-- ROMBEL -->
        <div class="card">
          <div class="card-header"><h2 class="card-title">Rombel / Kelas</h2></div>
          <?php if ($is_admin): ?>
            <form method="post" action="admin.php" style="margin-bottom:16px;">
              <?= csrf_input() ?>
              <input type="hidden" name="aksi" value="simpan_rombel">
              <input type="hidden" name="tab_back" value="master">
              <div class="form-grid">
                <div class="form-group"><label>Kode</label><input type="text" name="kode" placeholder="TI-2A" required></div>
                <div class="form-group"><label>Nama Kelas</label><input type="text" name="nama" required></div>
                <div class="form-group"><label>Angkatan</label><input type="number" name="angkatan" value="2026" required></div>
                <div class="form-group"><label>Jml. Mahasiswa</label><input type="number" name="jumlah_mahasiswa" value="30" required></div>
                <div class="form-group full"><label>Prodi</label><input type="text" name="prodi"></div>
              </div>
              <button type="submit" class="btn btn-primary btn-xs" style="margin-top:10px;">+ Tambah Rombel</button>
            </form>
          <?php endif; ?>
          <table class="data-table">
            <thead><tr><th>Rombel</th><th>Mhs</th><th></th></tr></thead>
            <tbody>
              <?php foreach ($rombel_all as $rb): ?>
                <tr>
                  <td><strong><?= e($rb['kode']) ?></strong> — <?= e($rb['nama']) ?><div class="muted" style="font-size:11.5px;"><?= e($rb['angkatan']) ?> · <?= e($rb['prodi'] ?: '-') ?></div></td>
                  <td><?= (int)$rb['jumlah_mahasiswa'] ?></td>
                  <td style="text-align:right;">
                    <?php if ($is_admin): ?>
                      <form method="post" action="admin.php" data-confirm="Hapus rombel <?= e($rb['kode']) ?>?" data-confirm-class="btn-danger-soft">
                        <?= csrf_input() ?><input type="hidden" name="aksi" value="hapus_rombel"><input type="hidden" name="tab_back" value="master"><input type="hidden" name="id" value="<?= (int)$rb['id'] ?>">
                        <button type="submit" class="btn btn-danger-soft btn-xs">Hapus</button>
                      </form>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>

      <div class="card" style="margin-top:20px;">
        <div class="card-header"><h2 class="card-title">Mata Kuliah</h2></div>
        <?php if ($is_admin): ?>
          <form method="post" action="admin.php" style="margin-bottom:16px;">
            <?= csrf_input() ?>
            <input type="hidden" name="aksi" value="simpan_matkul">
            <input type="hidden" name="tab_back" value="master">
            <div class="form-grid-3">
              <div class="form-group"><label>Kode MK</label><input type="text" name="kode" placeholder="IF205" required></div>
              <div class="form-group"><label>Nama Mata Kuliah</label><input type="text" name="nama" required></div>
              <div class="form-group"><label>SKS</label><input type="number" name="sks" min="1" max="6" value="3" required></div>
            </div>
            <button type="submit" class="btn btn-primary btn-xs" style="margin-top:10px;">+ Tambah Mata Kuliah</button>
          </form>
        <?php endif; ?>
        <table class="data-table">
          <thead><tr><th>Kode</th><th>Nama Mata Kuliah</th><th>SKS</th><th></th></tr></thead>
          <tbody>
            <?php foreach ($matkul_all as $mk): ?>
              <tr>
                <td><strong><?= e($mk['kode']) ?></strong></td>
                <td><?= e($mk['nama']) ?></td>
                <td><?= (int)$mk['sks'] ?></td>
                <td style="text-align:right;">
                  <?php if ($is_admin): ?>
                    <form method="post" action="admin.php" data-confirm="Hapus mata kuliah <?= e($mk['kode']) ?>?" data-confirm-class="btn-danger-soft">
                      <?= csrf_input() ?><input type="hidden" name="aksi" value="hapus_matkul"><input type="hidden" name="tab_back" value="master"><input type="hidden" name="id" value="<?= (int)$mk['id'] ?>">
                      <button type="submit" class="btn btn-danger-soft btn-xs">Hapus</button>
                    </form>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

    <!-- TAB 5: KALENDER AKADEMIK -->
    <?php elseif ($tab_aktif === 'kalender'): ?>
      <?php if ($is_admin): ?>
        <div class="card">
          <div class="card-header"><h2 class="card-title">Atur Tanggal Kalender Akademik</h2></div>
          <form method="post" action="admin.php">
            <?= csrf_input() ?>
            <input type="hidden" name="aksi" value="simpan_kalender">
            <input type="hidden" name="tab_back" value="kalender">
            <div class="form-grid-3">
              <div class="form-group"><label>Tanggal</label><input type="date" name="tanggal" required></div>
              <div class="form-group">
                <label>Jenis Hari</label>
                <select name="jenis">
                  <option value="LIBUR">LIBUR</option>
                  <option value="UTS">UTS</option>
                  <option value="UAS">UAS</option>
                  <option value="AKTIF">AKTIF</option>
                </select>
              </div>
              <div class="form-group"><label>Keterangan</label><input type="text" name="keterangan" placeholder="Mis. Libur Nasional / Pekan UTS" required></div>
            </div>
            <button type="submit" class="btn btn-primary btn-sm" style="margin-top:14px;">Simpan Tanggal Kalender</button>
          </form>
        </div>
      <?php endif; ?>

      <div class="card" style="padding:0;overflow:hidden;">
        <div class="table-wrap">
          <table class="data-table">
            <thead><tr><th>Tanggal</th><th>Jenis</th><th>Keterangan</th><th></th></tr></thead>
            <tbody>
              <?php foreach ($kalender_all as $kl): ?>
                <tr>
                  <td><strong><?= e(format_tanggal_id($kl['tanggal'])) ?></strong></td>
                  <td><span class="badge badge-<?= e(strtolower($kl['jenis'])) ?>"><?= e($kl['jenis']) ?></span></td>
                  <td><?= e($kl['keterangan']) ?></td>
                  <td style="text-align:right;">
                    <?php if ($is_admin): ?>
                      <form method="post" action="admin.php" data-confirm="Hapus penanda kalender <?= e($kl['tanggal']) ?>?" data-confirm-class="btn-danger-soft">
                        <?= csrf_input() ?><input type="hidden" name="aksi" value="hapus_kalender"><input type="hidden" name="tab_back" value="kalender"><input type="hidden" name="tanggal" value="<?= e($kl['tanggal']) ?>">
                        <button type="submit" class="btn btn-danger-soft btn-xs">Hapus</button>
                      </form>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>

    <!-- TAB 6: AUDIT LOG VIEWER -->
    <?php elseif ($tab_aktif === 'audit'): ?>
      <form method="get" action="admin.php" class="filter-bar">
        <input type="hidden" name="tab" value="audit">
        <div class="filter-group"><label>Filter Aksi</label><input type="text" name="audit_aksi" value="<?= e($audit_aksi) ?>" placeholder="APPROVE, PREEMPT, EXPIRE..."></div>
        <div class="filter-group"><label>Dari Tanggal</label><input type="date" name="audit_dari" value="<?= e($audit_dari) ?>"></div>
        <div class="filter-group"><label>Sampai Tanggal</label><input type="date" name="audit_sampai" value="<?= e($audit_sampai) ?>"></div>
        <div class="filter-group auto" style="flex-direction:row;gap:8px;">
          <button type="submit" class="btn btn-primary btn-sm">Saring</button>
          <a href="admin.php?tab=audit" class="btn btn-outline btn-sm">Reset</a>
        </div>
      </form>

      <div class="card" style="padding:0;overflow:hidden;">
        <div class="table-wrap">
          <table class="data-table">
            <thead><tr><th>Waktu</th><th>Aksi &amp; Tiket</th><th>Aktor</th><th>Keterangan</th><th>Diff Sebelum / Sesudah</th></tr></thead>
            <tbody>
              <?php foreach ($audit_rows as $al): ?>
                <tr>
                  <td style="white-space:nowrap;font-size:12px;"><?= e(format_datetime_id($al['created_at'])) ?></td>
                  <td>
                    <span class="chip"><?= e($al['aksi']) ?></span>
                    <?php if (!empty($al['kode_tiket'])): ?><div class="muted" style="font-size:11.5px;"><?= e($al['kode_tiket']) ?></div><?php endif; ?>
                  </td>
                  <td style="font-size:12.5px;"><?= e($al['nama_aktor'] ?: 'Sistem / TTL') ?></td>
                  <td style="font-size:12.5px;"><?= e($al['keterangan']) ?></td>
                  <td style="min-width:240px;">
                    <?php if ($al['data_sebelum'] || $al['data_sesudah']): ?>
                      <details>
                        <summary class="btn-link" style="font-size:12px;">Lihat snapshot JSON</summary>
                        <div class="diff-box old" style="margin-top:6px;padding:8px;"><div class="diff-box-title">Sebelum</div><pre class="json-view"><?= e($al['data_sebelum'] ?: 'null') ?></pre></div>
                        <div class="diff-box new" style="margin-top:6px;padding:8px;"><div class="diff-box-title">Sesudah</div><pre class="json-view"><?= e($al['data_sesudah'] ?: 'null') ?></pre></div>
                      </details>
                    <?php else: ?>
                      <span class="muted">—</span>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    <?php endif; ?>
  </div>
</section>

<!-- Modal Force Preempt -->
<div class="modal-backdrop" id="preemptModal" role="dialog" aria-modal="true" aria-labelledby="preemptModalTitle">
  <div class="modal-box">
    <div class="modal-head">
      <h3 id="preemptModalTitle">Force Preempt · <span id="preemptMainKode"></span></h3>
      <button type="button" class="icon-btn" data-close-modal="preemptModal" aria-label="Tutup"><?= svg_icon('close', 18) ?></button>
    </div>
    <form method="post" action="admin.php">
      <?= csrf_input() ?>
      <input type="hidden" name="aksi" value="force_preempt">
      <input type="hidden" name="tab_back" value="antrean">
      <input type="hidden" name="id_pengajuan" id="preemptMainId" value="">
      <p style="font-size:13.5px;margin-bottom:12px;">Pilih tiket prioritas lebih rendah (<code>APPROVED</code>) yang akan diubah menjadi <strong>PREEMPTED</strong> dalam satu transaksi atomik:</p>
      <div id="preemptVictimsList" style="display:flex;flex-direction:column;gap:8px;margin-bottom:14px;"></div>
      <div class="form-group">
        <label for="preemptReason">Alasan Force Preempt (dikirim ke pemohon terdampak)</label>
        <textarea id="preemptReason" name="catatan" placeholder="Contoh: Ruang Aula dibutuhkan mendesak untuk pelaksanaan UTS/Seminar Resmi." required></textarea>
      </div>
      <div class="modal-foot">
        <button type="button" class="btn btn-outline btn-sm" data-close-modal="preemptModal">Batal</button>
        <button type="submit" class="btn btn-preempt btn-sm"><?= svg_icon('bolt', 14) ?> Eksekusi Force Preempt</button>
      </div>
    </form>
  </div>
</div>

<?php render_footer(); ?>
