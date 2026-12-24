<?php
require_once __DIR__ . '/template.php';

$user = user_saat_ini();
$srv = waktu_server($conn);

// Aksi inline POST: Check-in & Lepas Dini langsung dari papan jadwal
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    wajib_login();
    if (!cek_csrf(ambil_csrf_request())) {
        set_flash('error', 'Token keamanan CSRF tidak valid.');
        redirect_ke('jadwal.php');
    }
    $aksi = (string)($_POST['aksi'] ?? '');
    $tgl_back = (string)($_POST['tanggal_back'] ?? tanggal_senin_mendatang($conn));
    if (!valid_format_tanggal($tgl_back)) {
        $tgl_back = tanggal_senin_mendatang($conn);
    }

    if ($aksi === 'checkin') {
        $hasil = checkin_tiket($conn, $user, (int)($_POST['id_pengajuan'] ?? 0));
        set_flash($hasil['ok'] ? 'success' : 'error', $hasil['pesan']);
    } elseif ($aksi === 'lepas_dini_master') {
        $hasil = lepas_dini_master(
            $conn,
            $user,
            (int)($_POST['id_jadwal_ref'] ?? 0),
            (string)($_POST['tanggal'] ?? ''),
            trim((string)($_POST['catatan'] ?? ''))
        );
        set_flash($hasil['ok'] ? 'success' : 'error', $hasil['pesan']);
    } elseif ($aksi === 'lepas_dini_tiket') {
        $hasil = lepas_dini_tiket(
            $conn,
            $user,
            (int)($_POST['id_pengajuan'] ?? 0),
            trim((string)($_POST['catatan'] ?? ''))
        );
        set_flash($hasil['ok'] ? 'success' : 'error', $hasil['pesan']);
    }
    redirect_ke('jadwal.php?tanggal=' . urlencode($tgl_back));
}

// Parameter filter (default: Senin mendatang agar contoh jadwal & soft lock langsung terlihat)
$tgl_default = tanggal_senin_mendatang($conn);
$tanggal = trim((string)($_GET['tanggal'] ?? $tgl_default));
if (!valid_format_tanggal($tanggal)) {
    $tanggal = $tgl_default;
}
$mode = ($_GET['mode'] ?? 'harian') === 'mingguan' ? 'mingguan' : 'harian';
$filter_ruang = (int)($_GET['ruangan'] ?? 0);
$filter_tipe = trim((string)($_GET['tipe'] ?? ''));
$filter_q = trim((string)($_GET['q'] ?? ''));

$semua_ruangan = db_fetch_all($conn, "SELECT * FROM ruangan ORDER BY kode ASC");
$status_kal = ambil_status_kalender($conn, $tanggal);

// Filter helper untuk baris overlay
function lolos_filter_slot(array $slot, int $filter_ruang, string $filter_tipe, string $filter_q): bool
{
    if ($filter_ruang > 0 && (int)$slot['id_ruangan'] !== $filter_ruang) {
        return false;
    }
    if ($filter_tipe !== '' && $slot['tipe_ruangan'] !== $filter_tipe) {
        return false;
    }
    if ($filter_q !== '') {
        $needle = mb_strtolower($filter_q);
        $hay = mb_strtolower(implode(' ', [
            $slot['kode_ruangan'] ?? '',
            $slot['nama_ruangan'] ?? '',
            $slot['kode_matkul'] ?? '',
            $slot['nama_matkul'] ?? '',
            $slot['nama_dosen'] ?? '',
            $slot['kode_rombel'] ?? '',
            $slot['kode_tiket'] ?? '',
            $slot['alasan'] ?? '',
        ]));
        if (mb_strpos($hay, $needle) === false) {
            return false;
        }
    }
    return true;
}

$slot_harian = [];
$slot_mingguan = [];
$senin_minggu = tanggal_senin_minggu_ini($tanggal);

if ($mode === 'harian') {
    foreach (ambil_slot_aktif($conn, $tanggal) as $sl) {
        if (lolos_filter_slot($sl, $filter_ruang, $filter_tipe, $filter_q)) {
            $slot_harian[] = $sl;
        }
    }
} else {
    for ($i = 0; $i < 7; $i++) {
        $tgl_i = date('Y-m-d', strtotime('+' . $i . ' days', strtotime($senin_minggu . ' 00:00:00')));
        $kal_i = ambil_status_kalender($conn, $tgl_i);
        $items = [];
        foreach (ambil_slot_aktif($conn, $tgl_i) as $sl) {
            if (lolos_filter_slot($sl, $filter_ruang, $filter_tipe, $filter_q)) {
                $items[] = $sl;
            }
        }
        $slot_mingguan[] = [
            'tanggal'  => $tgl_i,
            'hari'     => nama_hari_id($i + 1),
            'kalender' => $kal_i,
            'items'    => $items,
        ];
    }
}

$ruangan_katalog = $semua_ruangan;
if ($filter_tipe !== '') {
    $ruangan_katalog = array_values(array_filter($ruangan_katalog, fn($r) => $r['tipe'] === $filter_tipe));
}

render_header('Jadwal Ruang', 'jadwal');
?>

<section class="page-shell">
  <div class="container">
    <div class="page-header">
      <div>
        <span class="page-kicker"><?= svg_icon('calendar', 14) ?> Papan Jadwal Dual-Layer</span>
        <h1 class="page-title">Jadwal &amp; Ketersediaan Ruang</h1>
        <p class="page-subtitle">Gabungan real-time jadwal tetap (Layer 1) dengan perubahan disetujui &amp; soft lock aktif (Layer 2).</p>
      </div>
      <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <a href="ajukan.php?tipe=BOOK&amp;tanggal=<?= e($tanggal) ?>" class="btn btn-primary btn-sm"><?= svg_icon('book', 14) ?> Pinjam Ruangan</a>
        <a href="ajukan.php?tipe=SWAP&amp;tanggal=<?= e($tanggal) ?>" class="btn btn-outline btn-sm"><?= svg_icon('swap', 14) ?> Tukar Jadwal</a>
      </div>
    </div>

    <!-- Filter Bar -->
    <form method="get" action="jadwal.php" class="filter-bar">
      <div class="filter-group">
        <label for="fTanggal">Tanggal Acuan</label>
        <input type="date" id="fTanggal" name="tanggal" value="<?= e($tanggal) ?>">
      </div>
      <div class="filter-group">
        <label for="fRuang">Ruangan</label>
        <select id="fRuang" name="ruangan">
          <option value="0">Semua Ruangan</option>
          <?php foreach ($semua_ruangan as $r): ?>
            <option value="<?= (int)$r['id'] ?>"<?= $filter_ruang === (int)$r['id'] ? ' selected' : '' ?>>
              <?= e($r['kode']) ?> — <?= e($r['nama']) ?> (<?= (int)$r['kapasitas'] ?>)
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="filter-group">
        <label for="fTipe">Tipe Ruang</label>
        <select id="fTipe" name="tipe">
          <option value="">Semua Tipe</option>
          <option value="teori"<?= $filter_tipe === 'teori' ? ' selected' : '' ?>>Teori</option>
          <option value="lab"<?= $filter_tipe === 'lab' ? ' selected' : '' ?>>Laboratorium</option>
          <option value="aula"<?= $filter_tipe === 'aula' ? ' selected' : '' ?>>Aula</option>
          <option value="rapat"<?= $filter_tipe === 'rapat' ? ' selected' : '' ?>>Rapat</option>
        </select>
      </div>
      <div class="filter-group">
        <label for="fCari">Kata Kunci</label>
        <input type="search" id="fCari" name="q" value="<?= e($filter_q) ?>" placeholder="Matkul, dosen, rombel, tiket...">
      </div>
      <input type="hidden" name="mode" value="<?= e($mode) ?>">
      <div class="filter-group auto" style="flex-direction:row;gap:8px;">
        <button type="submit" class="btn btn-primary btn-sm">Terapkan</button>
        <a href="jadwal.php" class="btn btn-outline btn-sm">Reset</a>
      </div>
    </form>

    <!-- Segmented Toggle Harian / Mingguan + Info Tanggal -->
    <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:14px;margin-bottom:18px;">
      <div class="tabs" style="margin-bottom:0;">
        <a href="jadwal.php?tanggal=<?= e($tanggal) ?>&amp;mode=harian&amp;ruangan=<?= $filter_ruang ?>&amp;tipe=<?= e($filter_tipe) ?>&amp;q=<?= urlencode($filter_q) ?>" class="tab-btn<?= $mode === 'harian' ? ' active' : '' ?>">Tampilan Harian</a>
        <a href="jadwal.php?tanggal=<?= e($tanggal) ?>&amp;mode=mingguan&amp;ruangan=<?= $filter_ruang ?>&amp;tipe=<?= e($filter_tipe) ?>&amp;q=<?= urlencode($filter_q) ?>" class="tab-btn<?= $mode === 'mingguan' ? ' active' : '' ?>">Tampilan Mingguan (7 Hari)</a>
      </div>
      <div class="muted" style="font-size:13px;">
        <?php if ($mode === 'harian'): ?>
          Menampilkan: <strong style="color:var(--ink);"><?= e(format_tanggal_id($tanggal)) ?></strong>
        <?php else: ?>
          Pekan: <strong style="color:var(--ink);"><?= e(format_tanggal_id($senin_minggu, false)) ?> — <?= e(format_tanggal_id(date('Y-m-d', strtotime('+6 days', strtotime($senin_minggu))), false)) ?></strong>
        <?php endif; ?>
        · Jeda buffer ruang: <strong><?= BUFFER_RUANG ?> menit</strong>
      </div>
    </div>

    <?php if ($status_kal['jenis'] !== 'AKTIF'): ?>
      <div class="callout callout-warn">
        <?= svg_icon('warning', 18) ?>
        <div>
          <strong>Status Kalender Akademik: <?= e($status_kal['jenis']) ?></strong> — <?= e($status_kal['keterangan']) ?> (<?= e(format_tanggal_id($tanggal)) ?>). Pengajuan baru pada tanggal ini akan ditolak otomatis oleh validasi kalender.
        </div>
      </div>
    <?php endif; ?>

    <!-- VIEW HARIAN -->
    <?php if ($mode === 'harian'): ?>
      <div class="card" style="padding:0;overflow:hidden;">
        <?php if (count($slot_harian) === 0): ?>
          <div class="empty-state">
            <?= svg_icon('calendar', 32) ?>
            <p class="empty-state-title">Tidak Ada Jadwal pada Tanggal Ini</p>
            <p>Seluruh ruangan sesuai filter tersedia untuk dipinjam.</p>
            <a href="ajukan.php?tipe=BOOK&amp;tanggal=<?= e($tanggal) ?>" class="btn btn-primary btn-sm" style="margin-top:10px;">Ajukan Peminjaman</a>
          </div>
        <?php else: ?>
          <div class="table-wrap">
            <table class="data-table">
              <thead>
                <tr>
                  <th>Waktu</th>
                  <th>Ruangan</th>
                  <th>Mata Kuliah / Kegiatan</th>
                  <th>Dosen &amp; Rombel</th>
                  <th>Status Layer</th>
                  <th>Aksi Cepat</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($slot_harian as $sl):
                  $is_master = $sl['sumber'] === 'MASTER';
                  $is_approved = $sl['sumber'] === 'APPROVED';
                  $is_soft = $sl['sumber'] === 'SOFT_LOCK';
                  $boleh_kelola_master = $user && $is_master && (
                      in_array($user['role'], ['ADMIN', 'KAPRODI'], true) ||
                      (!empty($user['id_dosen']) && (int)$user['id_dosen'] === (int)$sl['id_dosen']) ||
                      (!empty($user['id_rombel']) && (int)$user['id_rombel'] === (int)$sl['id_rombel'])
                  );
                  $boleh_kelola_tiket = $user && $is_approved && (
                      $user['role'] === 'ADMIN' ||
                      (int)$sl['pemohon_id'] === (int)$user['id']
                  );
                ?>
                  <tr>
                    <td class="tabular" style="white-space:nowrap;">
                      <strong><?= e(format_jam($sl['jam_mulai'])) ?> – <?= e(format_jam($sl['jam_selesai'])) ?></strong>
                      <?php if ((int)$sl['allow_parallel'] === 1): ?>
                        <div><span class="chip" style="color:var(--gold);border-color:var(--gold-soft);">Split Class</span></div>
                      <?php endif; ?>
                    </td>
                    <td>
                      <strong><?= e($sl['kode_ruangan']) ?></strong>
                      <div class="muted" style="font-size:12px;"><?= e($sl['nama_ruangan']) ?></div>
                    </td>
                    <td>
                      <strong><?= e($sl['kode_matkul']) ?></strong> — <?= e($sl['nama_matkul']) ?>
                      <?php if (!empty($sl['kode_tiket'])): ?>
                        <div class="muted" style="font-size:12px;">Tiket: <strong><?= e($sl['kode_tiket']) ?></strong> · <?= e(label_tipe_aksi($sl['tipe_aksi'])) ?></div>
                      <?php endif; ?>
                    </td>
                    <td>
                      <div><?= e($sl['nama_dosen']) ?></div>
                      <div class="muted" style="font-size:12px;">
                        <?= e($sl['kode_rombel']) ?> · <?= (int)$sl['jumlah_peserta'] ?> peserta
                      </div>
                    </td>
                    <td>
                      <div style="display:flex;flex-direction:column;gap:5px;align-items:flex-start;">
                        <div style="display:flex;gap:5px;flex-wrap:wrap;align-items:center;">
                          <?= render_badge_status($sl['sumber']) ?>
                          <?= render_badge_prioritas((int)$sl['prioritas']) ?>
                        </div>
                        <?php if ($is_soft): ?>
                          <?= render_ttl_chip($sl['expires_at'], $sl['status_tiket']) ?>
                        <?php elseif (!empty($sl['checkin_at'])): ?>
                          <span class="badge badge-approved"><?= svg_icon('check', 12) ?> Check-in <?= e(date('H:i', strtotime($sl['checkin_at']))) ?></span>
                        <?php endif; ?>
                      </div>
                    </td>
                    <td>
                      <div style="display:flex;gap:6px;flex-wrap:wrap;">
                        <?php if ($is_master && $user): ?>
                          <a href="ajukan.php?tipe=MOVE&amp;jadwal_id=<?= (int)$sl['id_jadwal_ref'] ?>&amp;tanggal=<?= e($tanggal) ?>" class="btn btn-outline btn-xs">Pindah</a>
                          <a href="ajukan.php?tipe=SWAP&amp;jadwal_id=<?= (int)$sl['id_jadwal_ref'] ?>&amp;tanggal=<?= e($tanggal) ?>" class="btn btn-outline btn-xs">Tukar</a>
                          <?php if ($boleh_kelola_master): ?>
                            <form method="post" action="jadwal.php" style="display:inline;"
                                  data-confirm="Lepas dini ruangan <?= e($sl['kode_ruangan']) ?> untuk <?= e($sl['kode_matkul']) ?> pada <?= e(format_tanggal_id($tanggal)) ?>? Ruangan akan langsung terbuka bagi peminjaman lain."
                                  data-confirm-title="Lepas Dini Jadwal Tetap"
                                  data-confirm-ok="Ya, Lepas Dini"
                                  data-confirm-class="btn-danger-soft"
                                  data-confirm-reason="Contoh: kelas dipindahkan daring / dosen berhalangan"
                                  data-reason-field="catatan">
                              <?= csrf_input() ?>
                              <input type="hidden" name="aksi" value="lepas_dini_master">
                              <input type="hidden" name="id_jadwal_ref" value="<?= (int)$sl['id_jadwal_ref'] ?>">
                              <input type="hidden" name="tanggal" value="<?= e($tanggal) ?>">
                              <input type="hidden" name="tanggal_back" value="<?= e($tanggal) ?>">
                              <button type="submit" class="btn btn-danger-soft btn-xs">Lepas Dini</button>
                            </form>
                          <?php endif; ?>
                        <?php elseif ($boleh_kelola_tiket): ?>
                          <?php if (empty($sl['checkin_at'])): ?>
                            <form method="post" action="jadwal.php" style="display:inline;">
                              <?= csrf_input() ?>
                              <input type="hidden" name="aksi" value="checkin">
                              <input type="hidden" name="id_pengajuan" value="<?= (int)$sl['id_pengajuan'] ?>">
                              <input type="hidden" name="tanggal_back" value="<?= e($tanggal) ?>">
                              <button type="submit" class="btn btn-success-soft btn-xs">Check-in</button>
                            </form>
                          <?php endif; ?>
                          <?php if (in_array($sl['tipe_aksi'], ['BOOK', 'ADD', 'MOVE'], true)): ?>
                            <form method="post" action="jadwal.php" style="display:inline;"
                                  data-confirm="Lepas dini tiket <?= e($sl['kode_tiket']) ?> sehingga ruangan <?= e($sl['kode_ruangan']) ?> kembali kosong?"
                                  data-confirm-title="Lepas Dini / No-Show"
                                  data-confirm-ok="Lepas Ruangan"
                                  data-confirm-class="btn-danger-soft"
                                  data-confirm-reason="Alasan pelepasan dini..."
                                  data-reason-field="catatan">
                              <?= csrf_input() ?>
                              <input type="hidden" name="aksi" value="lepas_dini_tiket">
                              <input type="hidden" name="id_pengajuan" value="<?= (int)$sl['id_pengajuan'] ?>">
                              <input type="hidden" name="tanggal_back" value="<?= e($tanggal) ?>">
                              <button type="submit" class="btn btn-danger-soft btn-xs">Lepas Dini</button>
                            </form>
                          <?php endif; ?>
                        <?php else: ?>
                          <span class="muted" style="font-size:12px;">—</span>
                        <?php endif; ?>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>

    <!-- VIEW MINGGUAN 7 KOLOM -->
    <?php else: ?>
      <div class="week-grid-scroll">
        <div class="week-grid">
          <?php foreach ($slot_mingguan as $col): ?>
            <div class="week-col<?= $col['tanggal'] === $tanggal ? ' is-today' : '' ?>">
              <div class="week-col-head">
                <strong><?= e($col['hari']) ?></strong>
                <span><?= e(format_tanggal_id($col['tanggal'], false)) ?></span>
                <?php if ($col['kalender']['jenis'] !== 'AKTIF'): ?>
                  <div style="margin-top:4px;"><span class="badge badge-<?= e(strtolower($col['kalender']['jenis'])) ?>"><?= e($col['kalender']['jenis']) ?></span></div>
                <?php endif; ?>
              </div>
              <div class="week-col-body">
                <?php if (count($col['items']) === 0): ?>
                  <p class="muted italic" style="font-size:12px;text-align:center;padding:16px 4px;">Kosong</p>
                <?php else: ?>
                  <?php foreach ($col['items'] as $sl):
                    $cls = $sl['sumber'] === 'SOFT_LOCK' ? 'soft-lock' : ($sl['sumber'] === 'APPROVED' ? 'approved-change' : '');
                  ?>
                    <div class="slot-mini <?= e($cls) ?>">
                      <div class="slot-mini-time"><?= e(format_jam($sl['jam_mulai'])) ?>–<?= e(format_jam($sl['jam_selesai'])) ?> · <?= e($sl['kode_ruangan']) ?></div>
                      <div class="slot-mini-title"><?= e($sl['kode_matkul']) ?></div>
                      <div class="slot-mini-meta"><?= e($sl['nama_dosen']) ?> · <?= e($sl['kode_rombel']) ?></div>
                      <div style="display:flex;flex-wrap:wrap;gap:4px;align-items:center;">
                        <?= render_badge_status($sl['sumber']) ?>
                        <?= render_badge_prioritas((int)$sl['prioritas']) ?>
                      </div>
                      <?php if ($sl['sumber'] === 'SOFT_LOCK'): ?>
                        <div style="margin-top:5px;"><?= render_ttl_chip($sl['expires_at'], $sl['status_tiket']) ?></div>
                      <?php endif; ?>
                    </div>
                  <?php endforeach; ?>
                <?php endif; ?>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endif; ?>

    <!-- KATALOG SELURUH RUANGAN -->
    <div id="katalog-ruangan" style="margin-top:56px;">
      <div class="section-header-line">
        <h2>KATALOG RUANGAN KAMPUS</h2>
        <span class="line" aria-hidden="true"></span>
        <span class="muted" style="font-size:13px;"><?= count($ruangan_katalog) ?> Ruangan Terdaftar</span>
      </div>

      <div class="catalog-grid">
        <?php foreach ($ruangan_katalog as $rk):
          $aktif_r = (int)$rk['status_aktif'] === 1;
        ?>
          <div class="room-card">
            <div class="room-card-media">
              <img src="<?= e(default_gambar_ruang($rk['tipe'], $rk['gambar_url'])) ?>" alt="<?= e($rk['nama']) ?>">
              <span class="room-code-pill"><?= e($rk['kode']) ?> · <?= strtoupper(e($rk['tipe'])) ?></span>
            </div>
            <div class="room-card-body" style="flex-direction:column;align-items:stretch;">
              <div>
                <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:4px;">
                  <h3><?= e($rk['nama']) ?></h3>
                  <?php if (!$aktif_r): ?>
                    <span class="badge badge-maintenance">Maintenance</span>
                  <?php else: ?>
                    <span class="badge badge-approved">Aktif</span>
                  <?php endif; ?>
                </div>
                <p class="room-card-meta"><?= e($rk['gedung']) ?> · Lantai <?= (int)$rk['lantai'] ?> · Kapasitas <?= (int)$rk['kapasitas'] ?> Kursi</p>
                <div style="margin-top:8px;">
                  <?php foreach (parse_csv_list($rk['fasilitas']) as $fas): ?>
                    <span class="chip"><?= e($fas) ?></span>
                  <?php endforeach; ?>
                </div>
                <?php if (!$aktif_r && !empty($rk['catatan_maintenance'])): ?>
                  <p style="font-size:12px;color:var(--st-rejected-fg);margin-top:8px;">Catatan: <?= e($rk['catatan_maintenance']) ?></p>
                <?php endif; ?>
              </div>
              <div style="display:flex;justify-content:space-between;align-items:center;margin-top:12px;padding-top:10px;border-top:1px solid rgba(226,214,194,0.6);">
                <a href="jadwal.php?tanggal=<?= e($tanggal) ?>&amp;ruangan=<?= (int)$rk['id'] ?>" class="btn-link" style="font-size:12.5px;">Lihat Jadwal</a>
                <?php if ($aktif_r): ?>
                  <a href="ajukan.php?tipe=BOOK&amp;ruangan=<?= (int)$rk['id'] ?>&amp;tanggal=<?= e($tanggal) ?>" class="btn btn-outline btn-xs">Pinjam →</a>
                <?php else: ?>
                  <span class="muted" style="font-size:12px;">Tidak tersedia</span>
                <?php endif; ?>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
</section>

<?php render_footer(); ?>
