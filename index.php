<?php
require_once __DIR__ . '/template.php';

// Ambil 3 ruangan unggulan (masing-masing 1 teori, lab, aula agar cocok dengan ilustrasi SVG)
$featured = [];
$tipe_urutan = ['teori', 'lab', 'aula'];
foreach ($tipe_urutan as $tp) {
    $row = db_fetch_one(
        $conn,
        "SELECT id, kode, nama, gedung, lantai, kapasitas, tipe, fasilitas, gambar_url
         FROM ruangan WHERE status_aktif = 1 AND tipe = ? ORDER BY id ASC LIMIT 1",
        's',
        [$tp]
    );
    if ($row) {
        $featured[] = $row;
    }
}
if (count($featured) < 3) {
    $extra = db_fetch_all($conn, "SELECT id, kode, nama, gedung, lantai, kapasitas, tipe, fasilitas, gambar_url FROM ruangan WHERE status_aktif = 1 ORDER BY id ASC LIMIT 3");
    foreach ($extra as $ex) {
        $ada = false;
        foreach ($featured as $fd) {
            if ((int)$fd['id'] === (int)$ex['id']) {
                $ada = true;
                break;
            }
        }
        if (!$ada && count($featured) < 3) {
            $featured[] = $ex;
        }
    }
}

render_header('Beranda', 'beranda');
?>

<!-- HERO EDITORIAL 2 KOLOM -->
<section class="hero">
  <div class="container hero-grid">
    <div class="hero-copy">
      <div class="kicker">Kelola Ruang &amp; Jadwal</div>
      <h1 class="hero-title">
        SI
        <span class="hero-title-accent">RUMA</span>
        <svg class="hero-flourish" viewBox="0 0 360 28" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
          <path d="M10 18 Q135 28 245 14 Q295 8 338 11" stroke="#B39053" stroke-width="1.35" stroke-linecap="round" opacity="0.85"/>
          <path d="M326 6 L328 11 L333 13 L328 15 L326 20 L324 15 L319 13 L324 11 Z" fill="#C9AB70"/>
        </svg>
      </h1>
      <p class="hero-subtitle">Sistem Informasi Ruangan Mahasiswa. <br> Penjadwalan harmonis, peminjaman presisi, dan manajemen perubahan ruang kampus tanpa bentrok.</p>
      <div class="hero-buttons">
        <a href="ajukan.php" class="btn btn-primary"><?= svg_icon('play', 14) ?> Ajukan Perubahan Jadwal</a>
        <a href="jadwal.php" class="btn btn-outline">Jelajahi Jadwal</a>
      </div>
    </div>
    <div class="hero-visual">
      <img src="assets/hero-kampus.jpg" alt="Ilustrasi Aula Akademia klasik di pagi berkabut">
    </div>
  </div>
</section>

<!-- PEMISAH LENGKUNG PUTIH DENGAN MAHKOTA EMAS -->
<div class="arch-divider" aria-hidden="true">
  <svg viewBox="0 0 1440 76" preserveAspectRatio="none" xmlns="http://www.w3.org/2000/svg">
    <path d="M0,76 L0,46 Q720,-28 1440,46 L1440,76 Z" fill="#FFFFFF"/>
    <path d="M0,46 Q720,-28 1440,46" fill="none" stroke="#E2D6C2" stroke-width="1.2"/>
  </svg>
  <span class="arch-crown"><?= svg_crown(24) ?></span>
</div>

<!-- SECTION PILAR OPERASI -->
<section class="section-white">
  <div class="container">
    <div class="section-header-center">
      <h2>PILAR OPERASI</h2>
      <p>Empat tata kelola utama perubahan &amp; peminjaman ruang dalam arsitektur dual-layer yang aman.</p>
    </div>

    <div class="pillars-grid">
      <a href="ajukan.php?tipe=BOOK" class="pillar-card">
        <span class="pillar-medal"><?= svg_icon('book', 28) ?></span>
        <span class="pillar-code">BOOK</span>
        <h3>Peminjaman Baru</h3>
        <p>Peminjaman ruangan untuk kuliah pengganti, seminar, maupun rapat</p>
      </a>

      <a href="ajukan.php?tipe=MOVE" class="pillar-card">
        <span class="pillar-medal"><?= svg_icon('move', 28) ?></span>
        <span class="pillar-code">MOVE</span>
        <h3>Pemindahan Ruang</h3>
        <p>Pindahkan ruang &amp; jam untuk satu tanggal atau efektif permanen</p>
      </a>

      <a href="ajukan.php?tipe=ADD" class="pillar-card">
        <span class="pillar-medal"><?= svg_icon('add', 28) ?></span>
        <span class="pillar-code">ADD</span>
        <h3>Sesi Ekstra &amp; Split</h3>
        <p>Tambahkan kelas paralel atau sesi ekstra tanpa bentrok jadwal</p>
      </a>

      <a href="ajukan.php?tipe=SWAP" class="pillar-card">
        <span class="pillar-medal"><?= svg_icon('swap', 28) ?></span>
        <span class="pillar-code">SWAP</span>
        <h3>Tukar Jadwal</h3>
        <p>Pertukaran ruang &amp; waktu dua kelas dengan konfirmasi atomik</p>
      </a>
    </div>
  </div>
</section>

<!-- SECTION RUANGAN UNGGULAN -->
<section class="section-ivory">
  <div class="container">
    <div class="section-header-line">
      <h2>RUANGAN</h2>
      <span class="line" aria-hidden="true"></span>
      <a href="jadwal.php#katalog-ruangan">Lihat Semua Ruangan <?= svg_icon('arrow', 15) ?></a>
    </div>

    <div class="rooms-grid">
      <?php foreach ($featured as $ruang): ?>
        <a href="jadwal.php?ruangan=<?= (int)$ruang['id'] ?>" class="room-card">
          <div class="room-card-media">
            <img src="<?= e(default_gambar_ruang($ruang['tipe'], $ruang['gambar_url'])) ?>" alt="<?= e($ruang['nama']) ?>">
            <span class="room-code-pill"><?= e($ruang['kode']) ?></span>
          </div>
          <div class="room-card-body">
            <div>
              <h3><?= e($ruang['nama']) ?></h3>
              <p class="room-card-meta"><?= e($ruang['gedung']) ?> · Lt. <?= (int)$ruang['lantai'] ?> · <?= (int)$ruang['kapasitas'] ?> Kursi</p>
              <p class="room-card-fac"><?= e($ruang['fasilitas']) ?></p>
            </div>
            <span class="btn-circle-arrow" aria-hidden="true"><?= svg_icon('arrow', 16) ?></span>
          </div>
        </a>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<?php render_footer(); ?>
