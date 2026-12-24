<?php
require_once __DIR__ . '/template.php';
wajib_login();

$user = user_saat_ini();
$next_monday = tanggal_senin_mendatang($conn);
$next_thursday = date('Y-m-d', strtotime('+3 days', strtotime($next_monday . ' 00:00:00')));

$ruangan_list = db_fetch_all($conn, "SELECT * FROM ruangan ORDER BY status_aktif DESC, kode ASC");
$dosen_list = db_fetch_all($conn, "SELECT * FROM dosen ORDER BY nama ASC");
$rombel_list = db_fetch_all($conn, "SELECT * FROM rombel ORDER BY kode ASC");

$jadwal_all = db_fetch_all(
    $conn,
    "SELECT jm.*, m.kode AS kode_matkul, m.nama AS nama_matkul,
            d.nama AS nama_dosen, rb.kode AS kode_rombel, rb.jumlah_mahasiswa,
            r.kode AS kode_ruangan, r.nama AS nama_ruangan
     FROM jadwal_master jm
     INNER JOIN matkul m ON m.id = jm.id_matkul
     INNER JOIN dosen d ON d.id = jm.id_dosen
     INNER JOIN rombel rb ON rb.id = jm.id_rombel
     INNER JOIN ruangan r ON r.id = jm.id_ruangan
     WHERE jm.aktif = 1
     ORDER BY jm.hari ASC, jm.jam_mulai ASC, r.kode ASC"
);

// Jadwal milik pengguna (untuk MOVE & SWAP A) — ADMIN/KAPRODI bisa pilih semua
$jadwal_milik = $jadwal_all;
if ($user['role'] === 'DOSEN' && !empty($user['id_dosen'])) {
    $jadwal_milik = array_values(array_filter($jadwal_all, fn($j) => (int)$j['id_dosen'] === (int)$user['id_dosen']));
} elseif ($user['role'] === 'PJ_KELAS' && !empty($user['id_rombel'])) {
    $jadwal_milik = array_values(array_filter($jadwal_all, fn($j) => (int)$j['id_rombel'] === (int)$user['id_rombel']));
}
if (count($jadwal_milik) === 0) {
    $jadwal_milik = $jadwal_all;
}

$mode_awal = strtoupper(trim((string)($_POST['tipe_aksi'] ?? $_GET['tipe'] ?? 'BOOK')));
if (!in_array($mode_awal, ['BOOK', 'MOVE', 'ADD', 'SWAP'], true)) {
    $mode_awal = 'BOOK';
}
$pre_ruang = (int)($_POST['id_ruangan'] ?? $_GET['ruangan'] ?? 0);
$pre_jadwal = (int)($_GET['jadwal_id'] ?? $_POST['id_jadwal_ref'] ?? $_POST['id_jadwal_a'] ?? 0);
$pre_tgl = (string)($_POST['tanggal'] ?? $_GET['tanggal'] ?? $next_monday);
if (!valid_format_tanggal($pre_tgl)) {
    $pre_tgl = $next_monday;
}

$opsi_prio = opsi_prioritas_role($user['role']);
$default_prio = in_array(3, $opsi_prio, true) ? 3 : $opsi_prio[0];
$error_pesan = '';
$konflik_list = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!cek_csrf(ambil_csrf_request())) {
        $error_pesan = 'Token keamanan CSRF tidak valid. Muat ulang halaman lalu coba kembali.';
    } else {
        $hasil = simpan_pengajuan($conn, $user, $_POST);
        if ($hasil['ok']) {
            set_flash('success', $hasil['pesan']);
            redirect_ke('tiket.php');
        } else {
            $error_pesan = $hasil['pesan'];
            $konflik_list = $hasil['konflik'] ?? [];
        }
    }
}

$fas_pilihan = daftar_fasilitas_populer();

render_header('Ajukan Perubahan Ruang', 'ajukan');
?>

<section class="page-shell">
  <div class="container">
    <div class="page-header">
      <div>
        <span class="page-kicker"><?= svg_crown(14) ?> Formulir Transaksi Atomik</span>
        <h1 class="page-title">Ajukan Peminjaman &amp; Perubahan</h1>
        <p class="page-subtitle">Gunakan Dry-Run <strong>Cek Ketersediaan</strong> sebelum mengirim agar bebas bentrok 4 dimensi.</p>
      </div>
      <a href="jadwal.php?tanggal=<?= e($pre_tgl) ?>" class="btn btn-outline btn-sm">Lihat Papan Jadwal</a>
    </div>

    <?php if (in_array($user['role'], ['ADMIN', 'KAPRODI', 'DOSEN'], true)): ?>
      <div class="callout callout-info">
        <?= svg_icon('bolt', 18) ?>
        <div style="font-size:13px;">
          <strong>Info Simulasi Force Preempt:</strong> Pada <strong><?= e(format_tanggal_id($next_thursday)) ?></strong> pukul <strong>13:00–15:00</strong>, <strong>AULA-01</strong> ditempati tiket <code>TK-2026-0004</code> (Ormawa, prioritas <strong>P5</strong>). Akun Admin/Kaprodi dapat mengajukan <code>BOOK</code> P1–P4 di slot tersebut untuk menguji alur <strong>Force Preempt</strong> di halaman Admin.
        </div>
      </div>
    <?php endif; ?>

    <?php if ($error_pesan !== ''): ?>
      <div class="callout callout-err" style="flex-direction:column;gap:8px;">
        <div style="display:flex;align-items:center;gap:10px;"><?= svg_icon('warning', 18) ?><strong><?= e($error_pesan) ?></strong></div>
        <?php if (count($konflik_list) > 0): ?>
          <ul style="margin:0;padding-left:20px;font-size:13px;">
            <?php foreach ($konflik_list as $kf): ?>
              <li><strong>[<?= e($kf['dimensi']) ?> · <?= e($kf['kode']) ?>]</strong> <?= e($kf['tanggal']) ?> — <?= e($kf['pesan']) ?></li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <div class="card">
      <!-- Mode Selector -->
      <div class="tabs" role="tablist" aria-label="Jenis pengajuan">
        <button type="button" class="tab-btn<?= $mode_awal === 'BOOK' ? ' active' : '' ?>" data-mode-btn="BOOK"><?= svg_icon('book', 15) ?> BOOK · Peminjaman Baru</button>
        <button type="button" class="tab-btn<?= $mode_awal === 'MOVE' ? ' active' : '' ?>" data-mode-btn="MOVE"><?= svg_icon('move', 15) ?> MOVE · Pindah Jadwal</button>
        <button type="button" class="tab-btn<?= $mode_awal === 'ADD' ? ' active' : '' ?>" data-mode-btn="ADD"><?= svg_icon('add', 15) ?> ADD · Ekstra / Split Class</button>
        <button type="button" class="tab-btn<?= $mode_awal === 'SWAP' ? ' active' : '' ?>" data-mode-btn="SWAP"><?= svg_icon('swap', 15) ?> SWAP · Tukar Jadwal</button>
      </div>

      <form method="post" action="ajukan.php" id="formAjukan">
        <?= csrf_input() ?>
        <input type="hidden" name="tipe_aksi" id="tipeAksiInput" value="<?= e($mode_awal) ?>">

        <!-- SECTION BOOK -->
        <div data-mode-section="BOOK" class="<?= $mode_awal === 'BOOK' ? '' : 'hidden' ?>">
          <div class="form-grid">
            <div class="form-group">
              <label for="bookRuangan">Ruangan Tujuan</label>
              <select id="bookRuangan" name="id_ruangan" required>
                <option value="">— Pilih Ruangan —</option>
                <?php foreach ($ruangan_list as $r): ?>
                  <option value="<?= (int)$r['id'] ?>"<?= $pre_ruang === (int)$r['id'] ? ' selected' : '' ?>>
                    <?= e($r['kode']) ?> — <?= e($r['nama']) ?> (Kap. <?= (int)$r['kapasitas'] ?><?= (int)$r['status_aktif'] !== 1 ? ', MAINTENANCE' : '' ?>)
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="form-group">
              <label for="bookTanggal">Tanggal Peminjaman</label>
              <input type="date" id="bookTanggal" name="tanggal" value="<?= e($pre_tgl) ?>" required>
            </div>
            <div class="form-group">
              <label for="bookJamMulai">Jam Mulai</label>
              <input type="time" id="bookJamMulai" name="jam_mulai" value="<?= e((string)($_POST['jam_mulai'] ?? '13:00')) ?>" required>
            </div>
            <div class="form-group">
              <label for="bookJamSelesai">Jam Selesai</label>
              <input type="time" id="bookJamSelesai" name="jam_selesai" value="<?= e((string)($_POST['jam_selesai'] ?? '15:00')) ?>" required>
            </div>
            <div class="form-group">
              <label for="bookDosen">Dosen Terkait (opsional)</label>
              <select id="bookDosen" name="id_dosen">
                <option value="">— Tidak spesifik —</option>
                <?php foreach ($dosen_list as $d): ?>
                  <option value="<?= (int)$d['id'] ?>"<?= (!empty($user['id_dosen']) && (int)$user['id_dosen'] === (int)$d['id']) ? ' selected' : '' ?>><?= e($d['nama']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="form-group">
              <label for="bookRombel">Rombel / Kelas (opsional)</label>
              <select id="bookRombel" name="id_rombel">
                <option value="">— Tidak spesifik —</option>
                <?php foreach ($rombel_list as $rb): ?>
                  <option value="<?= (int)$rb['id'] ?>"<?= (!empty($user['id_rombel']) && (int)$user['id_rombel'] === (int)$rb['id']) ? ' selected' : '' ?>><?= e($rb['kode']) ?> — <?= e($rb['nama']) ?> (<?= (int)$rb['jumlah_mahasiswa'] ?> mhs)</option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>
        </div>

        <!-- SECTION MOVE -->
        <div data-mode-section="MOVE" class="<?= $mode_awal === 'MOVE' ? '' : 'hidden' ?>">
          <div class="form-grid">
            <div class="form-group full">
              <label for="moveJadwalRef">Jadwal Kuliah Asal (OLD_RELEASE)</label>
              <select id="moveJadwalRef" name="id_jadwal_ref" required>
                <option value="">— Pilih Jadwal yang Akan Dipindahkan —</option>
                <?php foreach ($jadwal_milik as $jm): ?>
                  <option value="<?= (int)$jm['id'] ?>"
                          data-mulai="<?= e(format_jam($jm['jam_mulai'])) ?>"
                          data-selesai="<?= e(format_jam($jm['jam_selesai'])) ?>"
                          data-peserta="<?= (int)$jm['jumlah_mahasiswa'] ?>"
                          <?= $pre_jadwal === (int)$jm['id'] ? ' selected' : '' ?>>
                    <?= e(nama_hari_id((int)$jm['hari'])) ?> <?= e(format_jam($jm['jam_mulai'])) ?>–<?= e(format_jam($jm['jam_selesai'])) ?> · <?= e($jm['kode_matkul']) ?> (<?= e($jm['kode_rombel']) ?>) · <?= e($jm['nama_dosen']) ?> · <?= e($jm['kode_ruangan']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="form-group">
              <label for="cakupanSelect">Cakupan Pemindahan</label>
              <select id="cakupanSelect" name="cakupan">
                <option value="SINGLE_DATE">SINGLE_DATE — Hanya 1 tanggal</option>
                <option value="EFFECTIVE_FROM">EFFECTIVE_FROM — Permanen mulai tanggal</option>
              </select>
              <span class="form-hint" id="cakupanHint"></span>
            </div>
            <div class="form-group">
              <label for="moveTanggal">Tanggal Mulai</label>
              <input type="date" id="moveTanggal" name="tanggal" value="<?= e($pre_tgl) ?>" required>
            </div>
            <div class="form-group">
              <label for="moveRuangBaru">Ruangan Tujuan Baru</label>
              <select id="moveRuangBaru" name="id_ruangan" required>
                <option value="">— Pilih Ruangan Tujuan —</option>
                <?php foreach ($ruangan_list as $r): ?>
                  <option value="<?= (int)$r['id'] ?>"><?= e($r['kode']) ?> — <?= e($r['nama']) ?> (Kap. <?= (int)$r['kapasitas'] ?>)</option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="form-grid" style="gap:10px;">
              <div class="form-group">
                <label for="moveJamMulai">Jam Mulai Baru</label>
                <input type="time" id="moveJamMulai" name="jam_mulai" value="10:30" required>
              </div>
              <div class="form-group">
                <label for="moveJamSelesai">Jam Selesai Baru</label>
                <input type="time" id="moveJamSelesai" name="jam_selesai" value="12:30" required>
              </div>
            </div>
          </div>
        </div>

        <!-- SECTION ADD (EKSTRA / SPLIT CLASS) -->
        <div data-mode-section="ADD" class="<?= $mode_awal === 'ADD' ? '' : 'hidden' ?>">
          <div class="form-grid">
            <div class="form-group full">
              <label for="addJadwalRef">Mata Kuliah / Jadwal Acuan</label>
              <select id="addJadwalRef" name="id_jadwal_ref" required>
                <option value="">— Pilih Jadwal Acuan —</option>
                <?php foreach ($jadwal_all as $jm): ?>
                  <option value="<?= (int)$jm['id'] ?>"<?= $pre_jadwal === (int)$jm['id'] ? ' selected' : '' ?>>
                    #<?= (int)$jm['id'] ?> · <?= e($jm['kode_matkul']) ?> — <?= e($jm['nama_matkul']) ?> (<?= e($jm['kode_rombel']) ?> · <?= e($jm['nama_dosen']) ?> · <?= e(nama_hari_id((int)$jm['hari'])) ?> <?= e(format_jam($jm['jam_mulai'])) ?>–<?= e(format_jam($jm['jam_selesai'])) ?>)
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="form-group">
              <label for="addTanggal">Tanggal Sesi Ekstra / Paralel</label>
              <input type="date" id="addTanggal" name="tanggal" value="<?= e($pre_tgl) ?>" required>
            </div>
            <div class="form-grid" style="gap:10px;">
              <div class="form-group">
                <label for="addJamMulai">Jam Mulai</label>
                <input type="time" id="addJamMulai" name="jam_mulai" value="08:00" required>
              </div>
              <div class="form-group">
                <label for="addJamSelesai">Jam Selesai</label>
                <input type="time" id="addJamSelesai" name="jam_selesai" value="10:00" required>
              </div>
            </div>
            <div class="form-group">
              <label for="addRuang1">Ruangan Utama / Tambahan 1</label>
              <select id="addRuang1" name="id_ruangan" required>
                <option value="">— Pilih Ruangan 1 —</option>
                <?php foreach ($ruangan_list as $r): ?>
                  <option value="<?= (int)$r['id'] ?>"><?= e($r['kode']) ?> — <?= e($r['nama']) ?> (Kap. <?= (int)$r['kapasitas'] ?>)</option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="form-group" style="justify-content:flex-end;">
              <label class="chip-check" style="padding:10px 14px;border-radius:10px;">
                <input type="checkbox" id="splitClassToggle" name="allow_parallel" value="1">
                <span>Aktifkan <strong>Split Class</strong> (izinkan paralel dosen/rombel pada ID jadwal yang sama)</span>
              </label>
            </div>
          </div>

          <div id="splitRoom2Box" class="split-box hidden">
            <div class="form-group">
              <label for="addRuang2">Ruangan ke-2 Paralel (Opsional jika membagi 2 ruangan sekaligus)</label>
              <select id="addRuang2" name="id_ruangan_2" disabled>
                <option value="0">— Tidak menambah ruangan ke-2 —</option>
                <?php foreach ($ruangan_list as $r): ?>
                  <option value="<?= (int)$r['id'] ?>"><?= e($r['kode']) ?> — <?= e($r['nama']) ?> (Kap. <?= (int)$r['kapasitas'] ?>)</option>
                <?php endforeach; ?>
              </select>
              <span class="form-hint">Peserta dibagi rata ke kedua ruangan saat validasi kapasitas. Jika jadwal acuan berbeda mata kuliah, sistem tetap memblokir bentrok dosen/rombel.</span>
            </div>
          </div>
        </div>

        <!-- SECTION SWAP -->
        <div data-mode-section="SWAP" class="<?= $mode_awal === 'SWAP' ? '' : 'hidden' ?>">
          <div class="form-grid">
            <div class="form-group">
              <label for="swapJadwalA">Jadwal Pihak A (Milik Anda / Pemohon)</label>
              <select id="swapJadwalA" name="id_jadwal_a" required>
                <option value="">— Pilih Jadwal A —</option>
                <?php foreach ($jadwal_milik as $jm): ?>
                  <option value="<?= (int)$jm['id'] ?>"
                          data-label="<?= e($jm['kode_matkul'] . ' (' . $jm['kode_rombel'] . ')') ?>"
                          data-ruang="<?= e($jm['kode_ruangan']) ?>"
                          data-dosen="<?= e($jm['nama_dosen']) ?>"
                          <?= $pre_jadwal === (int)$jm['id'] ? ' selected' : '' ?>>
                    <?= e(nama_hari_id((int)$jm['hari'])) ?> <?= e(format_jam($jm['jam_mulai'])) ?>–<?= e(format_jam($jm['jam_selesai'])) ?> · <?= e($jm['kode_matkul']) ?> (<?= e($jm['kode_rombel']) ?>) · <?= e($jm['kode_ruangan']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="form-group">
              <label for="swapTglA">Tanggal Jadwal A</label>
              <input type="date" id="swapTglA" name="tanggal_a" value="<?= e($pre_tgl) ?>" required>
            </div>
            <div class="form-group">
              <label for="swapJadwalB">Jadwal Pihak B (Rekan Tukar)</label>
              <select id="swapJadwalB" name="id_jadwal_b" required>
                <option value="">— Pilih Jadwal B —</option>
                <?php foreach ($jadwal_all as $jm): ?>
                  <option value="<?= (int)$jm['id'] ?>"
                          data-label="<?= e($jm['kode_matkul'] . ' (' . $jm['kode_rombel'] . ')') ?>"
                          data-ruang="<?= e($jm['kode_ruangan']) ?>"
                          data-dosen="<?= e($jm['nama_dosen']) ?>">
                    <?= e(nama_hari_id((int)$jm['hari'])) ?> <?= e(format_jam($jm['jam_mulai'])) ?>–<?= e(format_jam($jm['jam_selesai'])) ?> · <?= e($jm['kode_matkul']) ?> (<?= e($jm['kode_rombel']) ?>) · <?= e($jm['nama_dosen']) ?> · <?= e($jm['kode_ruangan']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="form-group">
              <label for="swapTglB">Tanggal Jadwal B</label>
              <input type="date" id="swapTglB" name="tanggal_b" value="<?= e($pre_tgl) ?>" required>
            </div>
            <div class="form-group full">
              <label class="chip-check" style="padding:10px 14px;border-radius:10px;">
                <input type="checkbox" name="tukar_waktu" value="1">
                <span>Tukar <strong>Ruang + Waktu/Tanggal</strong> sekaligus (jika tidak dicentang, hanya bertukar ruangan)</span>
              </label>
            </div>
          </div>
          <div id="swapPreviewBox" class="split-box" style="margin-top:8px;">
            <p class="muted italic" style="margin:0;">Pilih Jadwal A dan Jadwal B untuk melihat pratinjau pertukaran.</p>
          </div>
        </div>

        <hr style="border:none;border-top:1px solid var(--border);margin:24px 0;">

        <!-- Atribut Umum -->
        <div class="form-grid">
          <div class="form-group">
            <label for="jumlahPesertaInput">Perkiraan Jumlah Peserta</label>
            <input type="number" id="jumlahPesertaInput" name="jumlah_peserta" min="1" max="500" value="<?= (int)($_POST['jumlah_peserta'] ?? 30) ?>" required>
          </div>
          <div class="form-group">
            <label for="prioritasSelect">Level Prioritas (berdasarkan peran: <?= e($user['role']) ?>)</label>
            <select id="prioritasSelect" name="prioritas">
              <?php foreach ($opsi_prio as $p): ?>
                <option value="<?= $p ?>"<?= $p === $default_prio ? ' selected' : '' ?>><?= e(label_prioritas($p)) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group full">
            <span class="field-label">Fasilitas Wajib (opsional)</span>
            <div class="checkbox-row">
              <?php foreach ($fas_pilihan as $fp): ?>
                <label class="chip-check">
                  <input type="checkbox" name="fasilitas_wajib[]" value="<?= e($fp) ?>">
                  <span><?= e($fp) ?></span>
                </label>
              <?php endforeach; ?>
            </div>
          </div>
          <div class="form-group full">
            <label for="alasanInput">Alasan / Deskripsi Kegiatan</label>
            <textarea id="alasanInput" name="alasan" placeholder="Jelaskan tujuan peminjaman atau alasan perubahan jadwal..." required minlength="5"><?= e((string)($_POST['alasan'] ?? '')) ?></textarea>
          </div>
        </div>

        <!-- Area hasil Live Dry-Run AJAX -->
        <div id="dryRunResult" style="margin-top:18px;"></div>

        <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:12px;margin-top:22px;">
          <button type="button" class="btn btn-outline" id="btnDryRun"><?= svg_icon('search', 15) ?> Cek Ketersediaan</button>
          <button type="submit" class="btn btn-primary"><?= svg_icon('check', 15) ?> Kirim Pengajuan</button>
        </div>
      </form>
    </div>
  </div>
</section>

<?php render_footer(); ?>
