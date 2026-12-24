<?php
require_once __DIR__ . '/template.php';
wajib_login();

$user = user_saat_ini();
$uid = (int)$user['id'];

// Aksi POST Transaksional
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!cek_csrf(ambil_csrf_request())) {
        set_flash('error', 'Token keamanan CSRF tidak valid.');
        redirect_ke('tiket.php');
    }
    $aksi = (string)($_POST['aksi'] ?? '');
    $id_pg = (int)($_POST['id_pengajuan'] ?? 0);
    $catatan = trim((string)($_POST['catatan'] ?? ''));

    try {
        if ($aksi === 'swap_setuju') {
            $hasil = konfirmasi_swap($conn, $user, $id_pg, 'SETUJU', $catatan);
        } elseif ($aksi === 'swap_tolak') {
            $hasil = konfirmasi_swap($conn, $user, $id_pg, 'TOLAK', $catatan);
        } elseif ($aksi === 'batalkan') {
            $hasil = batalkan_pengajuan($conn, $user, $id_pg, $catatan);
        } elseif ($aksi === 'revert_swap') {
            $hasil = revert_swap($conn, $user, $id_pg, $catatan);
        } elseif ($aksi === 'checkin') {
            $hasil = checkin_tiket($conn, $user, $id_pg);
        } elseif ($aksi === 'lepas_dini') {
            $hasil = lepas_dini_tiket($conn, $user, $id_pg, $catatan);
        } else {
            $hasil = ['ok' => false, 'pesan' => 'Aksi tiket tidak dikenali.'];
        }
        set_flash($hasil['ok'] ? 'success' : 'error', $hasil['pesan']);
    } catch (Throwable $ex) {
        set_flash('error', 'Terjadi kesalahan transaksi: ' . (DEV_MODE ? $ex->getMessage() : 'Silakan ulangi.'));
    }
    redirect_ke('tiket.php');
}

// Ambil seluruh tiket terkait user (ADMIN melihat semua tiket)
if ($user['role'] === 'ADMIN') {
    $rows = db_fetch_all(
        $conn,
        "SELECT p.*, u1.nama AS nama_pemohon, u2.nama AS nama_pihak,
                (SELECT MIN(TIMESTAMP(ds.tanggal, ds.jam_mulai)) FROM detail_slot ds WHERE ds.id_pengajuan = p.id) AS mulai_terawal,
                (SELECT kode_tiket FROM pengajuan pr WHERE pr.id = p.parent_pengajuan_id LIMIT 1) AS parent_kode,
                (SELECT COUNT(*) FROM pengajuan rv WHERE rv.parent_pengajuan_id = p.id AND rv.tipe_aksi = 'REVERT_SWAP' AND rv.status IN ('PENDING_ADMIN','APPROVED')) AS sudah_direvert
         FROM pengajuan p
         INNER JOIN users u1 ON u1.id = p.pemohon_id
         LEFT JOIN users u2 ON u2.id = p.pihak_terkait_id
         ORDER BY p.updated_at DESC, p.id DESC
         LIMIT 80"
    );
} else {
    $rows = db_fetch_all(
        $conn,
        "SELECT p.*, u1.nama AS nama_pemohon, u2.nama AS nama_pihak,
                (SELECT MIN(TIMESTAMP(ds.tanggal, ds.jam_mulai)) FROM detail_slot ds WHERE ds.id_pengajuan = p.id) AS mulai_terawal,
                (SELECT kode_tiket FROM pengajuan pr WHERE pr.id = p.parent_pengajuan_id LIMIT 1) AS parent_kode,
                (SELECT COUNT(*) FROM pengajuan rv WHERE rv.parent_pengajuan_id = p.id AND rv.tipe_aksi = 'REVERT_SWAP' AND rv.status IN ('PENDING_ADMIN','APPROVED')) AS sudah_direvert
         FROM pengajuan p
         INNER JOIN users u1 ON u1.id = p.pemohon_id
         LEFT JOIN users u2 ON u2.id = p.pihak_terkait_id
         WHERE p.pemohon_id = ? OR p.pihak_terkait_id = ?
         ORDER BY p.updated_at DESC, p.id DESC
         LIMIT 80",
        'ii',
        [$uid, $uid]
    );
}

$srv_now = waktu_server($conn)['datetime'];
$tab_swap = [];
$tab_aktif = [];
$tab_riwayat = [];

foreach ($rows as $row) {
    $row['slots'] = ambil_slot_pengajuan($conn, (int)$row['id']);
    if ($row['status'] === 'WAITING_COUNTERPARTY') {
        $tab_swap[] = $row;
    } elseif (
        $row['status'] === 'PENDING_ADMIN' ||
        ($row['status'] === 'APPROVED' && !in_array($row['tipe_aksi'], ['REVERT_SWAP', 'RELEASE'], true) && ($row['mulai_terawal'] === null || $row['mulai_terawal'] >= date('Y-m-d 00:00:00', strtotime($srv_now))))
    ) {
        $tab_aktif[] = $row;
    } else {
        $tab_riwayat[] = $row;
    }
}

function render_kartu_tiket(array $tk, array $user, string $srv_now): void
{
    $uid = (int)$user['id'];
    $is_cp = !empty($tk['pihak_terkait_id']) && (int)$tk['pihak_terkait_id'] === $uid;
    $is_owner = (int)$tk['pemohon_id'] === $uid;
    $is_admin = $user['role'] === 'ADMIN';
    $belum_mulai = $tk['mulai_terawal'] && strtotime($tk['mulai_terawal']) > strtotime($srv_now);
    ?>
    <article class="ticket-card">
      <div class="ticket-head">
        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
          <span class="ticket-code"><?= e($tk['kode_tiket']) ?></span>
          <span class="chip"><?= e(label_tipe_aksi($tk['tipe_aksi'])) ?></span>
          <?php if ($tk['cakupan'] === 'EFFECTIVE_FROM'): ?>
            <span class="chip" style="color:var(--gold);border-color:var(--gold-soft);">Permanen (EFFECTIVE_FROM)</span>
          <?php endif; ?>
        </div>
        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
          <?= render_badge_status($tk['status']) ?>
          <?= render_badge_prioritas((int)$tk['prioritas']) ?>
          <?= render_ttl_chip($tk['expires_at'], $tk['status']) ?>
          <?php if (!empty($tk['checkin_at'])): ?>
            <span class="badge badge-approved"><?= svg_icon('check', 12) ?> Check-in</span>
          <?php endif; ?>
        </div>
      </div>

      <div class="ticket-meta">
        <span>Pemohon: <strong><?= e($tk['nama_pemohon']) ?></strong></span>
        <?php if (!empty($tk['nama_pihak'])): ?>
          <span>Pihak Kedua: <strong><?= e($tk['nama_pihak']) ?></strong></span>
        <?php endif; ?>
        <span>Peserta: <strong><?= (int)$tk['jumlah_peserta'] ?></strong></span>
        <?php if (!empty($tk['parent_kode'])): ?>
          <span>Referensi: <strong><?= e($tk['parent_kode']) ?></strong></span>
        <?php endif; ?>
      </div>

      <p style="font-size:13.5px;margin-bottom:6px;"><?= e($tk['alasan']) ?></p>
      <?php if (!empty($tk['catatan_admin'])): ?>
        <p class="muted italic" style="font-size:12.5px;margin-bottom:4px;">Catatan: <?= e($tk['catatan_admin']) ?></p>
      <?php endif; ?>

      <div class="diff-grid">
        <div class="diff-box old">
          <div class="diff-box-title">OLD_RELEASE · Slot Dilepas</div>
          <?php if (count($tk['slots']['old']) === 0): ?>
            <p class="muted italic" style="font-size:12.5px;margin:0;">Tidak ada jadwal asal yang dilepas.</p>
          <?php else: ?>
            <?php foreach ($tk['slots']['old'] as $s): ?>
              <div class="diff-slot-row">
                <strong><?= e($s['kode_ruangan']) ?></strong> · <?= e(format_tanggal_id($s['tanggal'])) ?><br>
                <span class="tabular"><?= e(format_jam($s['jam_mulai'])) ?>–<?= e(format_jam($s['jam_selesai'])) ?></span>
                <?php if (!empty($s['kode_matkul'])): ?>
                  · <?= e($s['kode_matkul']) ?> (<?= e($s['kode_rombel'] ?? '-') ?>)
                <?php endif; ?>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>

        <div class="diff-box new">
          <div class="diff-box-title">NEW_OCCUPY · Slot Baru</div>
          <?php if (count($tk['slots']['new']) === 0): ?>
            <p class="muted italic" style="font-size:12.5px;margin:0;">Tidak ada slot baru yang ditempati (pelepasan / pembalikan).</p>
          <?php else: ?>
            <?php foreach ($tk['slots']['new'] as $s): ?>
              <div class="diff-slot-row">
                <strong><?= e($s['kode_ruangan']) ?></strong> · <?= e(format_tanggal_id($s['tanggal'])) ?><br>
                <span class="tabular"><?= e(format_jam($s['jam_mulai'])) ?>–<?= e(format_jam($s['jam_selesai'])) ?></span>
                <?php if (!empty($s['kode_matkul'])): ?>
                  · <?= e($s['kode_matkul']) ?> (<?= e($s['kode_rombel'] ?? '-') ?>)
                <?php endif; ?>
                <?php if ((int)$s['allow_parallel'] === 1): ?>
                  <span class="chip">Split</span>
                <?php endif; ?>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </div>

      <div class="ticket-actions">
        <?php if ($tk['status'] === 'WAITING_COUNTERPARTY' && ($is_cp || $is_admin)): ?>
          <form method="post" action="tiket.php" style="display:inline;"
                data-confirm="Setujui tukar jadwal <?= e($tk['kode_tiket']) ?>? Tiket akan diteruskan ke antrean Admin Akademik."
                data-confirm-title="Konfirmasi Setuju Swap"
                data-confirm-ok="Ya, Setujui Swap"
                data-confirm-class="btn-primary">
            <?= csrf_input() ?>
            <input type="hidden" name="aksi" value="swap_setuju">
            <input type="hidden" name="id_pengajuan" value="<?= (int)$tk['id'] ?>">
            <button type="submit" class="btn btn-success-soft btn-sm"><?= svg_icon('check', 14) ?> Setujui Swap</button>
          </form>
          <form method="post" action="tiket.php" style="display:inline;"
                data-confirm="Tolak permintaan tukar jadwal <?= e($tk['kode_tiket']) ?>?"
                data-confirm-title="Tolak Permintaan Swap"
                data-confirm-ok="Tolak Swap"
                data-confirm-class="btn-danger-soft"
                data-confirm-reason="Alasan penolakan (opsional)..."
                data-reason-field="catatan">
            <?= csrf_input() ?>
            <input type="hidden" name="aksi" value="swap_tolak">
            <input type="hidden" name="id_pengajuan" value="<?= (int)$tk['id'] ?>">
            <button type="submit" class="btn btn-danger-soft btn-sm">Tolak</button>
          </form>
        <?php endif; ?>

        <?php if (in_array($tk['status'], ['WAITING_COUNTERPARTY', 'PENDING_ADMIN'], true) && ($is_owner || $is_admin)): ?>
          <form method="post" action="tiket.php" style="display:inline;"
                data-confirm="Batalkan tiket <?= e($tk['kode_tiket']) ?> dan lepaskan soft lock ruangan?"
                data-confirm-title="Batalkan Pengajuan"
                data-confirm-ok="Ya, Batalkan"
                data-confirm-class="btn-danger-soft"
                data-confirm-reason="Alasan pembatalan..."
                data-reason-field="catatan">
            <?= csrf_input() ?>
            <input type="hidden" name="aksi" value="batalkan">
            <input type="hidden" name="id_pengajuan" value="<?= (int)$tk['id'] ?>">
            <button type="submit" class="btn btn-outline btn-sm">Batalkan</button>
          </form>
        <?php endif; ?>

        <?php if ($tk['status'] === 'APPROVED' && empty($tk['checkin_at']) && !in_array($tk['tipe_aksi'], ['REVERT_SWAP', 'RELEASE'], true) && ($is_owner || $is_cp || $is_admin)): ?>
          <form method="post" action="tiket.php" style="display:inline;">
            <?= csrf_input() ?>
            <input type="hidden" name="aksi" value="checkin">
            <input type="hidden" name="id_pengajuan" value="<?= (int)$tk['id'] ?>">
            <button type="submit" class="btn btn-success-soft btn-sm"><?= svg_icon('check', 14) ?> Check-in</button>
          </form>
        <?php endif; ?>

        <?php if ($tk['status'] === 'APPROVED' && $tk['tipe_aksi'] === 'SWAP' && $belum_mulai && (int)$tk['sudah_direvert'] === 0 && ($is_owner || $is_cp || $is_admin)): ?>
          <form method="post" action="tiket.php" style="display:inline;"
                data-confirm="Balik secara atomik tiket Swap <?= e($tk['kode_tiket']) ?> sehingga kedua kelas kembali ke jadwal semula?"
                data-confirm-title="Revert Swap"
                data-confirm-ok="Ya, Balik Swap"
                data-confirm-class="btn-gold"
                data-confirm-reason="Alasan pembalikan Swap..."
                data-reason-field="catatan">
            <?= csrf_input() ?>
            <input type="hidden" name="aksi" value="revert_swap">
            <input type="hidden" name="id_pengajuan" value="<?= (int)$tk['id'] ?>">
            <button type="submit" class="btn btn-outline btn-sm"><?= svg_icon('refresh', 14) ?> Revert Swap</button>
          </form>
        <?php endif; ?>

        <?php if ($tk['status'] === 'APPROVED' && in_array($tk['tipe_aksi'], ['BOOK', 'ADD', 'MOVE'], true) && ($is_owner || $is_admin)): ?>
          <form method="post" action="tiket.php" style="display:inline;"
                data-confirm="Lepas dini ruangan dari tiket <?= e($tk['kode_tiket']) ?> agar dapat segera digunakan pihak lain?"
                data-confirm-title="Lepas Dini / No-Show"
                data-confirm-ok="Lepas Dini"
                data-confirm-class="btn-danger-soft"
                data-confirm-reason="Alasan lepas dini..."
                data-reason-field="catatan">
            <?= csrf_input() ?>
            <input type="hidden" name="aksi" value="lepas_dini">
            <input type="hidden" name="id_pengajuan" value="<?= (int)$tk['id'] ?>">
            <button type="submit" class="btn btn-danger-soft btn-sm"><?= svg_icon('unlock', 14) ?> Lepas Dini</button>
          </form>
        <?php endif; ?>
      </div>
    </article>
    <?php
}

render_header('Tiket Saya', 'tiket');
?>

<section class="page-shell">
  <div class="container">
    <div class="page-header">
      <div>
        <span class="page-kicker"><?= svg_icon('swap', 14) ?> Pelacakan Tiket &amp; Konfirmasi</span>
        <h1 class="page-title">Tiket &amp; Konfirmasi Perubahan</h1>
        <p class="page-subtitle">Pantau batas waktu soft lock, konfirmasi tukar jadwal rekan, check-in, revert swap, dan lepas dini.</p>
      </div>
      <a href="ajukan.php" class="btn btn-primary btn-sm">+ Pengajuan Baru</a>
    </div>

    <div class="tabs">
      <button type="button" class="tab-btn active" data-tab-group="tiket" data-tab-target="panelSwap">
        Menunggu Konfirmasi SWAP <span class="tab-count"><?= count($tab_swap) ?></span>
      </button>
      <button type="button" class="tab-btn" data-tab-group="tiket" data-tab-target="panelAktif">
        Aktif Saya <span class="tab-count"><?= count($tab_aktif) ?></span>
      </button>
      <button type="button" class="tab-btn" data-tab-group="tiket" data-tab-target="panelRiwayat">
        Riwayat <span class="tab-count"><?= count($tab_riwayat) ?></span>
      </button>
    </div>

    <div id="panelSwap" data-tab-panel="tiket">
      <?php if (count($tab_swap) === 0): ?>
        <div class="card empty-state">
          <p class="empty-state-title">Tidak Ada Permintaan Swap yang Menunggu</p>
          <p>Semua permintaan tukar jadwal rekan sudah ditindaklanjuti atau belum ada pengajuan baru.</p>
        </div>
      <?php else: ?>
        <?php foreach ($tab_swap as $tk): render_kartu_tiket($tk, $user, $srv_now); endforeach; ?>
      <?php endif; ?>
    </div>

    <div id="panelAktif" data-tab-panel="tiket" class="hidden">
      <?php if (count($tab_aktif) === 0): ?>
        <div class="card empty-state">
          <p class="empty-state-title">Belum Ada Tiket Aktif</p>
          <p>Tiket dalam antrean admin atau jadwal disetujui mendatang akan tampil di sini.</p>
        </div>
      <?php else: ?>
        <?php foreach ($tab_aktif as $tk): render_kartu_tiket($tk, $user, $srv_now); endforeach; ?>
      <?php endif; ?>
    </div>

    <div id="panelRiwayat" data-tab-panel="tiket" class="hidden">
      <?php if (count($tab_riwayat) === 0): ?>
        <div class="card empty-state">
          <p class="empty-state-title">Riwayat Masih Kosong</p>
          <p>Tiket yang ditolak, dibatalkan, kedaluwarsa, di-preempt, atau dilepas dini tercatat rapi di sini.</p>
        </div>
      <?php else: ?>
        <?php foreach ($tab_riwayat as $tk): render_kartu_tiket($tk, $user, $srv_now); endforeach; ?>
      <?php endif; ?>
    </div>
  </div>
</section>

<?php render_footer(); ?>
