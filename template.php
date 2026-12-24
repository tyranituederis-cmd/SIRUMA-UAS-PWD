<?php
/**
 * AULA AKADEMIA — Komponen Layout Editorial Light Fantasy
 */

if (!isset($conn)) {
    require_once __DIR__ . '/koneksi.php';
}

function svg_crown(int $size = 22, string $kelas = ''): string
{
    $cls = $kelas !== '' ? ' class="' . e($kelas) . '"' : '';
    return '<img' . $cls . ' src="assets/logo.png" width="' . $size . '" height="' . $size . '" alt="Logo SI RUMA" style="object-fit:contain;display:inline-block;vertical-align:middle;">';
}


function svg_icon(string $nama, int $size = 18): string
{
    $paths = [
        'search'   => '<circle cx="11" cy="11" r="6.8"/><line x1="16.2" y1="16.2" x2="21" y2="21"/>',
        'bell'     => '<path d="M18 8a6 6 0 0 0-12 0c0 7-3 8.5-3 8.5h18s-3-1.5-3-8.5"/><path d="M13.7 20a2 2 0 0 1-3.4 0"/>',
        'arrow'    => '<line x1="5" y1="12" x2="19" y2="12"/><polyline points="13 6 19 12 13 18"/>',
        'play'     => '<polygon points="7 5 19 12 7 19 7 5" fill="currentColor" stroke="none"/>',
        'book'     => '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/><line x1="12" y1="7" x2="12" y2="13"/><line x1="9" y1="10" x2="15" y2="10"/>',
        'move'     => '<path d="M4 12h14"/><polyline points="13 7 18 12 13 17"/><path d="M4 6v12"/>',
        'add'      => '<rect x="3" y="4" width="8" height="7" rx="1.5"/><rect x="13" y="13" width="8" height="7" rx="1.5"/><path d="M13 7.5h8M17 3.5v8"/><path d="M3 16.5h7"/>',
        'swap'     => '<polyline points="17 3 21 7 17 11"/><line x1="3" y1="7" x2="21" y2="7"/><polyline points="7 21 3 17 7 13"/><line x1="21" y1="17" x2="3" y2="17"/>',
        'check'    => '<polyline points="20 6 9 17 4 12"/>',
        'clock'    => '<circle cx="12" cy="12" r="9"/><polyline points="12 7 12 12 15.5 14"/>',
        'warning'  => '<path d="M12 3L2.8 19h18.4L12 3z"/><line x1="12" y1="9" x2="12" y2="13"/><circle cx="12" cy="16.2" r="0.6" fill="currentColor"/>',
        'shield'   => '<path d="M12 3l8 3.6V12c0 4.8-3.4 8.2-8 9.6-4.6-1.4-8-4.8-8-9.6V6.6L12 3z"/><polyline points="9 12 11 14 15 10"/>',
        'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><line x1="3" y1="10" x2="21" y2="10"/><line x1="8" y1="3" x2="8" y2="7"/><line x1="16" y1="3" x2="16" y2="7"/>',
        'close'    => '<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>',
        'menu'     => '<line x1="4" y1="7" x2="20" y2="7"/><line x1="4" y1="12" x2="20" y2="12"/><line x1="4" y1="17" x2="20" y2="17"/>',
        'logout'   => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>',
        'refresh'  => '<polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/>',
        'bolt'     => '<polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/>',
        'unlock'   => '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 7.6-1.7"/>',
        'sparkle'  => '<path d="M12 3l1.6 5.4L19 10l-5.4 1.6L12 17l-1.6-5.4L5 10l5.4-1.6L12 3z"/>',
    ];
    $isi = $paths[$nama] ?? $paths['sparkle'];
    return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $isi . '</svg>';
}

function render_badge_status(string $status): string
{
    return '<span class="badge ' . e(kelas_badge_status($status)) . '">' . e(label_status($status)) . '</span>';
}

function render_badge_prioritas(int $prio): string
{
    $cls = $prio <= 2 ? 'badge-prio badge-prio-' . $prio : 'badge-prio';
    return '<span class="badge ' . e($cls) . '" title="' . e(label_prioritas($prio)) . '">P' . $prio . '</span>';
}

function render_ttl_chip(?string $expires_at, string $status): string
{
    if (!$expires_at || !in_array($status, ['WAITING_COUNTERPARTY', 'PENDING_ADMIN', 'SOFT_LOCK'], true)) {
        return '';
    }
    $ts = strtotime($expires_at);
    if ($ts === false) {
        return '';
    }
    return '<span class="ttl-chip" data-expires-at="' . e(date('Y-m-d\TH:i:sP', $ts)) . '">'
        . svg_icon('clock', 12) . ' <span data-ttl-text>menghitung...</span></span>';
}

function render_header(string $judul, string $aktif = 'beranda'): void
{
    global $conn;
    // Pembersihan aktif TTL setiap request (atomic conditional UPDATE)
    bersihkan_expired($conn);

    $srv = waktu_server($conn);
    $server_iso = date('Y-m-d\TH:i:sP', strtotime($srv['datetime']));
    $user = user_saat_ini();
    $unread = $user ? hitung_notif_unread($conn, (int)$user['id']) : 0;
    $notifs = $user ? ambil_notifikasi_terbaru($conn, (int)$user['id'], 8) : [];
    $flash = ambil_flash();

    $menu = [
        'beranda' => ['label' => 'Beranda',      'href' => 'index.php'],
        'jadwal'  => ['label' => 'Jadwal Ruang', 'href' => 'jadwal.php'],
        'ajukan'  => ['label' => 'Ajukan',       'href' => 'ajukan.php'],
        'tiket'   => ['label' => 'Tiket Saya',   'href' => 'tiket.php'],
    ];
    if ($user && in_array($user['role'], ['ADMIN', 'KAPRODI'], true)) {
        $menu['admin'] = ['label' => 'Admin', 'href' => 'admin.php'];
    } else {
        $menu['admin'] = ['label' => 'Admin', 'href' => 'admin.php'];
    }
    ?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= e($judul) ?> — <?= e(APP_NAME) ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Cinzel:wght@500;600&family=Cormorant+Garamond:ital,wght@0,500;0,600;1,400;1,500&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="assets/style.css">
</head>
<body data-server-now="<?= e($server_iso) ?>" data-csrf="<?= e(csrf_token()) ?>" data-logged-in="<?= $user ? '1' : '0' ?>">

<header class="navbar">
  <div class="container navbar-inner">
    <div class="brand-wrap">
      <a href="index.php" class="brand" aria-label="Beranda Aula Akademia">
        <?= svg_crown(85, 'brand-crown') ?>
        <span class="brand-text">
          <strong>SI</strong>
          <span>RUMA</span>
        </span>
      </a>
      <span class="nav-divider" aria-hidden="true"></span>
    </div>

    <nav class="nav-menu" id="navMenu" aria-label="Navigasi utama">
      <?php foreach ($menu as $kode => $item): ?>
        <a href="<?= e($item['href']) ?>" class="nav-link<?= $aktif === $kode ? ' active' : '' ?>"><?= e($item['label']) ?></a>
      <?php endforeach; ?>
    </nav>

    <div class="nav-actions">
      <button type="button" class="icon-btn" id="btnOpenSearch" aria-label="Pencarian cepat" title="Pencarian Cepat (Ctrl+K)">
        <?= svg_icon('search', 18) ?>
      </button>

      <?php if ($user): ?>
      <div class="notif-wrap">
        <button type="button" class="icon-btn" id="btnNotifToggle" aria-label="Notifikasi" aria-expanded="false">
          <?= svg_icon('bell', 18) ?>
          <span class="notif-badge<?= $unread > 0 ? '' : ' hidden' ?>" id="notifBadge"><?= (int)$unread ?></span>
        </button>
        <div class="notif-dropdown" id="notifDropdown" role="region" aria-label="Daftar notifikasi">
          <div class="notif-head">
            <strong>Notifikasi</strong>
            <button type="button" class="btn-link" id="btnMarkAllRead">Tandai semua dibaca</button>
          </div>
          <div class="notif-list" id="notifList">
            <?php if (count($notifs) === 0): ?>
              <div class="notif-item"><p>Belum ada notifikasi baru.</p></div>
            <?php else: ?>
              <?php foreach ($notifs as $nf): ?>
                <div class="notif-item<?= (int)$nf['dibaca'] === 0 ? ' unread' : '' ?>" data-notif-id="<?= (int)$nf['id'] ?>">
                  <strong><?= e($nf['judul']) ?></strong>
                  <p><?= e($nf['pesan']) ?></p>
                  <time><?= e(format_datetime_id($nf['created_at'])) ?></time>
                </div>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
        </div>
      </div>
      <?php endif; ?>

      <?php if ($user): ?>
        <span class="user-pill" title="<?= e($user['email']) ?>">
          <span class="user-pill-name"><?= e($user['nama']) ?></span>
          <span class="role-tag"><?= e($user['role']) ?></span>
        </span>
        <form method="post" action="login.php?aksi=logout" style="display:inline;">
          <?= csrf_input() ?>
          <button type="submit" class="btn btn-outline btn-sm" title="Keluar dari sistem">
            <?= svg_icon('logout', 14) ?> Keluar
          </button>
        </form>
      <?php else: ?>
        <a href="login.php" class="btn btn-outline btn-sm">Masuk Sistem <?= svg_icon('arrow', 14) ?></a>
      <?php endif; ?>

      <button type="button" class="icon-btn nav-toggle" id="btnNavToggle" data-nav-toggle aria-label="Buka menu navigasi">
        <?= svg_icon('menu', 20) ?>
      </button>
    </div>
  </div>
</header>

<?php if ($flash): ?>
  <div class="sr-only" data-flash-msg="<?= e($flash['pesan']) ?>" data-flash-type="<?= e($flash['tipe']) ?>"></div>
<?php endif; ?>

<main>
<?php
}

function render_footer(): void
{
    ?>
</main>

<footer class="footer">
  <div class="container">
    <div class="footer-ornament" aria-hidden="true">— ✦ —</div>
    <p class="footer-title">AULA AKADEMIA</p>
    <p class="muted italic text-serif" style="font-size:16px;">Sistem Peminjaman &amp; Manajemen Perubahan Ruangan Kampus · Arsitektur Dual-Layer</p>
  </div>
</footer>

<!-- Modal Pencarian Cepat Navbar -->
<div class="modal-backdrop" id="searchModal" role="dialog" aria-modal="true" aria-labelledby="searchModalTitle">
  <div class="modal-box">
    <div class="modal-head">
      <h3 id="searchModalTitle">Pencarian Cepat</h3>
      <button type="button" class="icon-btn" data-close-modal="searchModal" aria-label="Tutup"><?= svg_icon('close', 18) ?></button>
    </div>
    <div class="form-group">
      <label for="quickSearchInput">Cari ruangan, mata kuliah, dosen, atau kode tiket</label>
      <input type="search" id="quickSearchInput" placeholder="Contoh: LAB-01, Algoritma, Hendra, TK-2026..." autocomplete="off">
    </div>
    <div class="search-results" id="quickSearchResults">
      <p class="muted italic" style="font-size:13px;padding:10px 4px;">Ketik minimal 2 karakter untuk menelusuri data kampus.</p>
    </div>
  </div>
</div>

<!-- Modal Konfirmasi Custom Ivory-Gold (Pengganti alert()/confirm()) -->
<div class="modal-backdrop" id="confirmModal" role="dialog" aria-modal="true" aria-labelledby="confirmModalTitle">
  <div class="modal-box">
    <div class="modal-head">
      <h3 id="confirmModalTitle">Konfirmasi Tindakan</h3>
      <button type="button" class="icon-btn" id="confirmCloseBtn" aria-label="Tutup"><?= svg_icon('close', 18) ?></button>
    </div>
    <p id="confirmModalMessage" style="margin-bottom:14px;"></p>
    <div class="form-group hidden" id="confirmReasonWrap">
      <label for="confirmReasonInput" id="confirmReasonLabel">Catatan / Alasan</label>
      <textarea id="confirmReasonInput" placeholder="Tuliskan keterangan singkat..."></textarea>
    </div>
    <div class="modal-foot">
      <button type="button" class="btn btn-outline btn-sm" id="confirmCancelBtn">Batal</button>
      <button type="button" class="btn btn-primary btn-sm" id="confirmOkBtn">Lanjutkan</button>
    </div>
  </div>
</div>

<!-- Container Toast Notification -->
<div class="toast-root" id="toastRoot" aria-live="polite" aria-atomic="true"></div>

<script src="assets/app.js"></script>
</body>
</html>
<?php
}
